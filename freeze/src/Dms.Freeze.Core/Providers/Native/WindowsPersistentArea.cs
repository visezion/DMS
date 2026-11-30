using System.Buffers.Binary;
using System.ComponentModel;
using System.Runtime.InteropServices;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Platform;
using Microsoft.Win32.SafeHandles;

namespace Dms.Freeze.Core.Providers.Native;

/// <summary>
/// The real <see cref="IPersistentAreaFiles"/>. Win32 only; never constructed by unit tests (they use a fake) and never run on a development host.
/// <para>
/// <b>Valid data length:</b> <see cref="FillMethod.ValidDataLength"/> (<c>SetFileValidData</c> after enabling SE_MANAGE_VOLUME_NAME, held by
/// Administrators and SYSTEM) is the method for the large files: it is instant, and the overlay (encrypted, written before it is read), the
/// VHDX files (the guest file system tracks its own valid data) and the control file (written in full at creation) never expose the stale disk
/// contents it leaves in the clusters. When the privilege is not usable or the call fails, the file is zero filled instead. Either way the file
/// ends with valid data length = size: a VDL change made in a frozen session would be reverted and expose zeros.
/// </para>
/// </summary>
public sealed class WindowsPersistentAreaFiles : IPersistentAreaFiles
{
    private readonly IFileSecurity _security;

    public WindowsPersistentAreaFiles(IFileSecurity security) => _security = security;

    public VolumeGeometry? GetGeometry(string volume)
    {
        string root = volume.TrimEnd('\\') + "\\";
        if (!AreaNative.GetDiskFreeSpaceW(root, out uint sectorsPerCluster, out uint bytesPerSector, out _, out _)
            || !AreaNative.GetDiskFreeSpaceExW(root, out _, out ulong total, out ulong free))
        {
            return null;
        }

        string? fileSystem = null;
        try
        {
            fileSystem = new DriveInfo(root).DriveFormat;
        }
        catch (Exception ex) when (ex is IOException or ArgumentException or UnauthorizedAccessException)
        {
        }

        return new VolumeGeometry(volume.TrimEnd('\\').ToUpperInvariant(), sectorsPerCluster * bytesPerSector, bytesPerSector, total, free, fileSystem);
    }

    public IReadOnlyList<string> ListFixedVolumes()
    {
        try
        {
            return DriveInfo.GetDrives()
                .Where(d => d.DriveType == DriveType.Fixed && d.IsReady)
                .Select(d => d.Name.TrimEnd('\\').ToUpperInvariant())
                .ToList();
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return Array.Empty<string>();
        }
    }

    public void EnsureHiddenDirectory(string path)
    {
        Directory.CreateDirectory(path);
        _security.RestrictToSystemAndAdministrators(path, isDirectory: true);
        var info = new DirectoryInfo(path);
        info.Attributes |= FileAttributes.Hidden | FileAttributes.System;
    }

    public bool FileExists(string path) => File.Exists(path);

    public AreaFileState? Inspect(string path)
    {
        var info = new FileInfo(path);
        if (!info.Exists)
        {
            return null;
        }

        FileAttributes a = info.Attributes;
        return new AreaFileState(
            info.Length,
            (a & FileAttributes.Hidden) != 0,
            (a & FileAttributes.System) != 0,
            (a & FileAttributes.SparseFile) != 0,
            (a & FileAttributes.Compressed) != 0,
            (a & FileAttributes.Encrypted) != 0);
    }

    public FillMethod CreateFixedFile(string path, long length, FillMethod preferred)
    {
        FillMethod used = preferred;
        using (var stream = new FileStream(path, FileMode.CreateNew, FileAccess.ReadWrite, FileShare.None, 1, FileOptions.WriteThrough))
        {
            // Allocate everything first (one request, so the file system can pick the best run), then give it its valid data length.
            stream.SetLength(length);
            bool done = false;
            if (preferred == FillMethod.ValidDataLength)
            {
                done = AreaNative.EnablePrivilege("SeManageVolumePrivilege") && AreaNative.SetFileValidData(stream.SafeFileHandle, length);
                if (!done)
                {
                    used = FillMethod.ZeroFill;
                }
            }

            if (!done)
            {
                ZeroFill(stream, length);
            }

            stream.Flush(flushToDisk: true);
        }

        File.SetAttributes(path, File.GetAttributes(path) | FileAttributes.Hidden | FileAttributes.System);
        return used;
    }

    private static void ZeroFill(FileStream stream, long length)
    {
        stream.Position = 0;
        var chunk = new byte[1024 * 1024];
        long left = length;
        while (left > 0)
        {
            int count = (int)Math.Min(chunk.Length, left);
            stream.Write(chunk, 0, count);
            left -= count;
        }
    }

    public IReadOnlyList<FileExtent> GetExtents(string path)
    {
        string volume = (Path.GetPathRoot(Path.GetFullPath(path)) ?? throw new IOException("no volume root")).TrimEnd('\\');
        VolumeGeometry geometry = GetGeometry(volume) ?? throw new IOException($"the geometry of {volume} could not be read");
        using SafeFileHandle handle = Open(path, AreaNative.FileReadAttributes | AreaNative.Synchronize);

        var extents = new List<FileExtent>();
        long startVcn = 0;
        var buffer = new byte[64 * 1024];
        while (true)
        {
            long input = startVcn;
            bool ok = AreaNative.DeviceIoControl(handle, AreaNative.FsctlGetRetrievalPointers, ref input, 8, buffer, (uint)buffer.Length, out _, IntPtr.Zero);
            int error = ok ? 0 : Marshal.GetLastWin32Error();
            if (!ok && error != AreaNative.ErrorMoreData)
            {
                throw new IOException($"FSCTL_GET_RETRIEVAL_POINTERS failed for {path}: {new Win32Exception(error).Message} (Win32 error {error})");
            }

            // RETRIEVAL_POINTERS_BUFFER (x64): DWORD ExtentCount; LARGE_INTEGER StartingVcn at 8; then { NextVcn, Lcn } pairs at 16.
            uint count = BinaryPrimitives.ReadUInt32LittleEndian(buffer);
            long previous = BinaryPrimitives.ReadInt64LittleEndian(buffer.AsSpan(8));
            for (int i = 0; i < count; i++)
            {
                long next = BinaryPrimitives.ReadInt64LittleEndian(buffer.AsSpan(16 + i * 16));
                long lcn = BinaryPrimitives.ReadInt64LittleEndian(buffer.AsSpan(24 + i * 16));
                if (lcn < 0)
                {
                    throw new IOException($"{path} has an unallocated (sparse) range, so it cannot be a pass-through extent");
                }

                extents.Add(new FileExtent((ulong)lcn * geometry.ClusterBytes, (ulong)(next - previous) * geometry.ClusterBytes));
                previous = next;
            }

            if (ok)
            {
                break;
            }

            startVcn = previous;
        }

        return Merge(extents);
    }

    internal static IReadOnlyList<FileExtent> Merge(IReadOnlyList<FileExtent> extents)
    {
        var merged = new List<FileExtent>();
        foreach (FileExtent e in extents)
        {
            if (merged.Count > 0 && merged[^1].VolumeOffset + merged[^1].Length == e.VolumeOffset)
            {
                merged[^1] = merged[^1] with { Length = merged[^1].Length + e.Length };
            }
            else
            {
                merged.Add(e);
            }
        }

        return merged;
    }

    public IDisposable ProtectClusters(string path)
    {
        // The handle asks for attribute access only, so it does not conflict with the sharing mode of the virtual disk driver on an attached VHDX.
        // MARK_HANDLE_INFO (x64): union { UsnSourceInfo, CopyNumber } at 0, VolumeHandle at 8, HandleInfo at 16 (24 bytes).
        var info = new byte[24];
        BinaryPrimitives.WriteUInt32LittleEndian(info.AsSpan(16), AreaNative.MarkHandleProtectClusters);
        string lastError = "no access mask worked";

        // The privilege and a volume handle are what the documentation of MARK_HANDLE_INFO leaves open (VolumeHandle is named for the copy/protect
        // variants); both are offered. The caller treats a failure as "no protection", never as a failed provisioning.
        AreaNative.EnablePrivilege("SeManageVolumePrivilege");
        string root = Path.GetPathRoot(Path.GetFullPath(path))!.TrimEnd('\\');
        using SafeFileHandle volume = AreaNative.CreateFileW(@"\\.\" + root, AreaNative.GenericRead, AreaNative.ShareAll, IntPtr.Zero, AreaNative.OpenExisting, 0, IntPtr.Zero);
        foreach ((uint access, bool withVolume) in new[]
        {
            (AreaNative.FileReadAttributes | AreaNative.Synchronize, false),
            (AreaNative.FileReadAttributes | AreaNative.Synchronize, true),
            (AreaNative.FileReadAttributes | AreaNative.FileWriteAttributes | AreaNative.Synchronize, true),
            (AreaNative.GenericRead, true),
            (AreaNative.GenericRead | AreaNative.GenericWrite, true),
        })
        {
            if (withVolume && volume.IsInvalid)
            {
                continue;
            }

            BinaryPrimitives.WriteInt64LittleEndian(info.AsSpan(8), withVolume ? volume.DangerousGetHandle().ToInt64() : 0);
            SafeFileHandle handle = AreaNative.CreateFileW(path, access, AreaNative.ShareAll, IntPtr.Zero, AreaNative.OpenExisting, AreaNative.FileFlagBackupSemantics, IntPtr.Zero);
            if (handle.IsInvalid)
            {
                lastError = $"cannot open {path}: Win32 error {Marshal.GetLastWin32Error()}";
                handle.Dispose();
                continue;
            }

            if (AreaNative.DeviceIoControl(handle, AreaNative.FsctlMarkHandle, info, (uint)info.Length, null, 0, out _, IntPtr.Zero))
            {
                return handle;
            }

            lastError = $"FSCTL_MARK_HANDLE failed for {path}: Win32 error {Marshal.GetLastWin32Error()}";
            handle.Dispose();
        }

        throw new IOException(lastError);
    }

    public byte[] ReadAt(string path, long offset, int count)
    {
        using var stream = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete);
        stream.Position = offset;
        var buffer = new byte[count];
        stream.ReadExactly(buffer);
        return buffer;
    }

    public void WriteAt(string path, long offset, byte[] data)
    {
        using var stream = new FileStream(path, FileMode.Open, FileAccess.Write, FileShare.ReadWrite | FileShare.Delete, 1, FileOptions.WriteThrough);
        stream.Position = offset;
        stream.Write(data, 0, data.Length);
        stream.Flush(flushToDisk: true);
    }

    public byte[]? ReadAll(string path)
    {
        try
        {
            return File.ReadAllBytes(path);
        }
        catch (FileNotFoundException)
        {
            return null;
        }
        catch (DirectoryNotFoundException)
        {
            return null;
        }
    }

    public void WriteAll(string path, byte[] data)
    {
        string temp = path + ".tmp";
        using (var stream = new FileStream(temp, FileMode.Create, FileAccess.Write, FileShare.None, 1, FileOptions.WriteThrough))
        {
            stream.Write(data, 0, data.Length);
            stream.Flush(flushToDisk: true);
        }

        File.Move(temp, path, overwrite: true);
    }

    public void Delete(string path)
    {
        if (File.Exists(path))
        {
            File.SetAttributes(path, FileAttributes.Normal);
            File.Delete(path);
        }
    }

    public IReadOnlyList<string> ListFiles(string directory, string pattern) =>
        Directory.Exists(directory) ? Directory.EnumerateFiles(directory, pattern).Select(f => Path.GetFileName(f)!).ToList() : Array.Empty<string>();

    private static SafeFileHandle Open(string path, uint access)
    {
        SafeFileHandle handle = AreaNative.CreateFileW(path, access, AreaNative.ShareAll, IntPtr.Zero, AreaNative.OpenExisting, AreaNative.FileFlagBackupSemantics, IntPtr.Zero);
        if (handle.IsInvalid)
        {
            int error = Marshal.GetLastWin32Error();
            handle.Dispose();
            throw new IOException($"cannot open {path}: {new Win32Exception(error).Message} (Win32 error {error})");
        }

        return handle;
    }
}

/// <summary>
/// The real <see cref="IVirtualDiskService"/>: <c>CreateVirtualDisk</c>, <c>OpenVirtualDisk</c>, <c>AttachVirtualDisk</c> with
/// <c>ATTACH_VIRTUAL_DISK_FLAG_PERMANENT_LIFETIME</c> from virtdisk.dll; partitioning, formatting and access paths through the Windows Storage
/// PowerShell module (Windows PowerShell 5.1). Never run by unit tests.
/// </summary>
public sealed class WindowsVirtualDiskService : IVirtualDiskService, Vhdx.IDifferencingDiskService
{
    private readonly PowerShellRunner _powerShell;

    public WindowsVirtualDiskService(IProcessRunner runner, IPlatform platform) => _powerShell = new PowerShellRunner(runner, platform);

    public string? CreateFixed(string path, long sizeBytes)
    {
        var type = VirtDiskNative.VhdxType();
        // CREATE_VIRTUAL_DISK_PARAMETERS version 2 (x64): Version at 0, then the union at 8: UniqueId 8, MaximumSize 24, BlockSizeInBytes 32,
        // SectorSizeInBytes 36, PhysicalSectorSizeInBytes 40, ParentPath 48, SourcePath 56, ... (zero = defaults). A VHDX needs version 2
        // with VIRTUAL_DISK_ACCESS_NONE; version 1 with access mask 0 failed with ERROR_ACCESS_DENIED on the lab VM (2026-11-30). The buffer
        // is larger than the version 2 member so later SDK layouts read zeros.
        byte[] parameters = VirtDiskNative.CreateParametersV2(sizeBytes);
        int result = VirtDiskNative.CreateVirtualDisk(ref type, path, VirtDiskNative.AccessNone, IntPtr.Zero, VirtDiskNative.CreateFlagFullPhysicalAllocation, 0, parameters, IntPtr.Zero, out IntPtr handle);
        if (result != 0)
        {
            return $"CreateVirtualDisk failed for {path}: {new Win32Exception(result).Message} (Win32 error {result})";
        }

        VirtDiskNative.CloseHandle(handle);
        return null;
    }

    public VirtualDiskStatus Attach(string path)
    {
        VirtualDiskStatus current = Query(path);
        if (current.IsAttached)
        {
            return current;
        }

        int open = VirtDiskNative.OpenVhdx(path, infoOnly: false, out IntPtr handle);
        if (open != 0)
        {
            return new VirtualDiskStatus(VirtualDiskAttachState.NotAttached, $"OpenVirtualDisk failed for {path}: {new Win32Exception(open).Message} (Win32 error {open})");
        }

        try
        {
            // ATTACH_VIRTUAL_DISK_PARAMETERS version 1: Version (1), Reserved (0).
            var parameters = new byte[8];
            BinaryPrimitives.WriteUInt32LittleEndian(parameters, 1);
            int attach = VirtDiskNative.AttachVirtualDisk(handle, IntPtr.Zero, VirtDiskNative.AttachFlagPermanentLifetime | VirtDiskNative.AttachFlagNoDriveLetter, 0, parameters, IntPtr.Zero);
            if (attach != 0)
            {
                // Somebody else (the previous boot's permanent attachment, an earlier start of this service) may hold it: the read back decides.
                VirtualDiskStatus after = Query(path);
                return after.IsAttached
                    ? after
                    : new VirtualDiskStatus(VirtualDiskAttachState.NotAttached, $"AttachVirtualDisk failed for {path}: {new Win32Exception(attach).Message} (Win32 error {attach})");
            }
        }
        finally
        {
            VirtDiskNative.CloseHandle(handle);
        }

        return Query(path);
    }

    public VirtualDiskStatus Query(string path)
    {
        int open = VirtDiskNative.OpenVhdx(path, infoOnly: true, out IntPtr handle);
        if (open != 0)
        {
            return new VirtualDiskStatus(VirtualDiskAttachState.Unknown, $"OpenVirtualDisk failed for {path}: {new Win32Exception(open).Message} (Win32 error {open})");
        }

        try
        {
            uint size = 520;
            var buffer = new char[260];
            int result = VirtDiskNative.GetVirtualDiskPhysicalPath(handle, ref size, buffer);
            if (result == 0)
            {
                return new VirtualDiskStatus(VirtualDiskAttachState.Attached, new string(buffer).TrimEnd('\0'));
            }

            // ERROR_NOT_READY / ERROR_VIRTDISK_NOT_VIRTUAL_DISK style answers: the disk exists but is not attached.
            return new VirtualDiskStatus(VirtualDiskAttachState.NotAttached, $"GetVirtualDiskPhysicalPath: Win32 error {result}");
        }
        finally
        {
            VirtDiskNative.CloseHandle(handle);
        }
    }

    public async Task<string?> FormatNewAsync(string path, string label, CancellationToken cancellationToken)
    {
        const string Script = """
            $image = Get-DiskImage -ImagePath $in.path
            if (-not $image.Attached) { throw 'the disk image is not attached' }
            $disk = $image | Get-Disk
            if ($disk.PartitionStyle -ne 'RAW') { return [ordered]@{ ok = $true; disk = $disk.Number; formatted = $false } }
            Initialize-Disk -Number $disk.Number -PartitionStyle GPT
            $partition = New-Partition -DiskNumber $disk.Number -UseMaximumSize
            Format-Volume -Partition $partition -FileSystem NTFS -NewFileSystemLabel $in.label -Confirm:$false -Force | Out-Null
            [ordered]@{ ok = $true; disk = $disk.Number }
            """;
        PowerShellResult result = await _powerShell.RunAsync(Script, new { path, label }, TimeSpan.FromMinutes(3), cancellationToken).ConfigureAwait(false);
        return result.Ok ? null : "formatting the virtual disk failed: " + result.Describe();
    }

    public async Task<string?> MountAsync(string path, MountSpec mount, CancellationToken cancellationToken)
    {
        const string Script = """
            $image = Get-DiskImage -ImagePath $in.path
            if (-not $image.Attached) { throw 'the disk image is not attached' }
            $disk = $image | Get-Disk
            $partition = Get-Partition -DiskNumber $disk.Number | Where-Object { $_.Type -eq 'Basic' -or $_.Type -eq 'IFS' } | Select-Object -First 1
            if ($null -eq $partition) { throw 'the disk has no data partition' }
            $wanted = @()
            if ($in.letter) { $wanted += ($in.letter.TrimEnd(':') + ':\') }
            if ($in.folder) { $wanted += ($in.folder.TrimEnd('\') + '\') }
            if ($in.folder -and -not (Test-Path -LiteralPath $in.folder)) { New-Item -ItemType Directory -Path $in.folder -Force | Out-Null }
            $have = @($partition.AccessPaths | Where-Object { $_ -and $_ -notlike '\\?\Volume*' })
            foreach ($p in $wanted) { if ($have -notcontains $p) { Add-PartitionAccessPath -DiskNumber $disk.Number -PartitionNumber $partition.PartitionNumber -AccessPath $p } }
            foreach ($p in $have) { if ($wanted -notcontains $p) { Remove-PartitionAccessPath -DiskNumber $disk.Number -PartitionNumber $partition.PartitionNumber -AccessPath $p } }
            $after = @((Get-Partition -DiskNumber $disk.Number -PartitionNumber $partition.PartitionNumber).AccessPaths | Where-Object { $_ -and $_ -notlike '\\?\Volume*' })
            [ordered]@{ ok = $true; paths = $after }
            """;
        PowerShellResult result = await _powerShell.RunAsync(
            Script, new { path, letter = mount.DriveLetter, folder = mount.FolderPath }, TimeSpan.FromMinutes(2), cancellationToken).ConfigureAwait(false);
        return result.Ok ? null : "mounting the virtual disk failed: " + result.Describe();
    }

    /// <inheritdoc />
    public string? CreateDifferencing(string childPath, string parentPath)
    {
        if (string.IsNullOrWhiteSpace(childPath) || string.IsNullOrWhiteSpace(parentPath))
        {
            return "a differencing disk needs a child path and a parent path";
        }

        if (File.Exists(childPath))
        {
            return $"{childPath} already exists; a differencing child is never created over an existing file";
        }

        if (!File.Exists(parentPath))
        {
            return $"the parent disk {parentPath} does not exist";
        }

        var type = VirtDiskNative.VhdxType();
        // ParentPath (offset 48) is a PCWSTR: the string is pinned for the duration of the call and its address goes into the parameter block.
        GCHandle pinned = GCHandle.Alloc(parentPath + "\0", GCHandleType.Pinned);
        try
        {
            byte[] parameters = VirtDiskNative.CreateDifferencingParametersV2(pinned.AddrOfPinnedObject());
            int result = VirtDiskNative.CreateVirtualDisk(ref type, childPath, VirtDiskNative.AccessNone, IntPtr.Zero, 0, 0, parameters, IntPtr.Zero, out IntPtr handle);
            if (result != 0)
            {
                return $"CreateVirtualDisk (differencing) failed for {childPath} over {parentPath}: {new Win32Exception(result).Message} (Win32 error {result})";
            }

            VirtDiskNative.CloseHandle(handle);
            return null;
        }
        finally
        {
            pinned.Free();
        }
    }

    /// <inheritdoc />
    public Vhdx.VirtualDiskParentInfo GetParentInfo(string path)
    {
        int open = VirtDiskNative.OpenVhdx(path, infoOnly: true, out IntPtr handle);
        if (open != 0)
        {
            return Vhdx.VirtualDiskParentInfo.Unknown($"OpenVirtualDisk failed for {path}: {new Win32Exception(open).Message} (Win32 error {open})");
        }

        try
        {
            var errors = new List<string>();
            uint? subtype = ReadInfo(handle, Vhdx.VirtDiskInfoCodec.InfoProviderSubtype, 32, errors, out _) is { } sub ? Vhdx.VirtDiskInfoCodec.DecodeUInt32(sub) : null;
            bool? isDifferencing = subtype is null ? null : subtype == Vhdx.VirtualDiskSubtype.Differencing;
            if (isDifferencing == false)
            {
                return new Vhdx.VirtualDiskParentInfo(false, null, Array.Empty<string>(), null, null, errors);
            }

            bool? resolved = null;
            IReadOnlyList<string> paths = Array.Empty<string>();
            if (ReadInfo(handle, Vhdx.VirtDiskInfoCodec.InfoParentLocation, 1024, errors, out int used) is { } location
                && Vhdx.VirtDiskInfoCodec.DecodeParentLocation(location, used) is { } decoded)
            {
                resolved = decoded.Resolved;
                paths = decoded.Paths;
            }

            Guid? parentId = ReadInfo(handle, Vhdx.VirtDiskInfoCodec.InfoParentIdentifier, 32, errors, out _) is { } pid ? Vhdx.VirtDiskInfoCodec.DecodeGuid(pid) : null;
            uint? stamp = ReadInfo(handle, Vhdx.VirtDiskInfoCodec.InfoParentTimestamp, 32, errors, out _) is { } ts ? Vhdx.VirtDiskInfoCodec.DecodeUInt32(ts) : null;
            return new Vhdx.VirtualDiskParentInfo(isDifferencing, resolved, paths, parentId, stamp, errors);
        }
        finally
        {
            VirtDiskNative.CloseHandle(handle);
        }
    }

    /// <inheritdoc />
    public Vhdx.VirtualDiskIdentifiers GetIdentifiers(string path)
    {
        int open = VirtDiskNative.OpenVhdx(path, infoOnly: true, out IntPtr handle);
        if (open != 0)
        {
            return Vhdx.VirtualDiskIdentifiers.Unknown($"OpenVirtualDisk failed for {path}: {new Win32Exception(open).Message} (Win32 error {open})");
        }

        try
        {
            var errors = new List<string>();
            Guid? id = ReadInfo(handle, Vhdx.VirtDiskInfoCodec.InfoIdentifier, 32, errors, out _) is { } idBuffer ? Vhdx.VirtDiskInfoCodec.DecodeGuid(idBuffer) : null;
            uint? subtype = ReadInfo(handle, Vhdx.VirtDiskInfoCodec.InfoProviderSubtype, 32, errors, out _) is { } sub ? Vhdx.VirtDiskInfoCodec.DecodeUInt32(sub) : null;
            return new Vhdx.VirtualDiskIdentifiers(id, subtype, errors);
        }
        finally
        {
            VirtDiskNative.CloseHandle(handle);
        }
    }

    /// <summary>One <c>GetVirtualDiskInformation</c> call (grows the buffer once on ERROR_INSUFFICIENT_BUFFER); <c>null</c> + an error text on failure.</summary>
    private static byte[]? ReadInfo(IntPtr handle, uint version, int initialSize, List<string> errors, out int used)
    {
        used = 0;
        int size = initialSize;
        for (int attempt = 0; attempt < 2; attempt++)
        {
            byte[] buffer = Vhdx.VirtDiskInfoCodec.InfoRequest(version, size);
            uint bufferSize = (uint)size;
            uint sizeUsed = 0;
            int result = VirtDiskNative.GetVirtualDiskInformation(handle, ref bufferSize, buffer, ref sizeUsed);
            if (result == 0)
            {
                used = (int)sizeUsed;
                return buffer;
            }

            if (result == 122 && bufferSize > size) // ERROR_INSUFFICIENT_BUFFER: bufferSize now holds what is needed
            {
                size = (int)bufferSize;
                continue;
            }

            errors.Add($"GetVirtualDiskInformation(version {version}) failed: {new Win32Exception(result).Message} (Win32 error {result})");
            return null;
        }

        errors.Add($"GetVirtualDiskInformation(version {version}) needed a larger buffer than offered");
        return null;
    }

    public string? Detach(string path)
    {
        int open = VirtDiskNative.OpenVhdx(path, infoOnly: false, out IntPtr handle);
        if (open != 0)
        {
            return $"OpenVirtualDisk failed for {path}: {new Win32Exception(open).Message} (Win32 error {open})";
        }

        try
        {
            int result = VirtDiskNative.DetachVirtualDisk(handle, 0, 0);
            return result == 0 ? null : $"DetachVirtualDisk failed for {path}: {new Win32Exception(result).Message} (Win32 error {result})";
        }
        finally
        {
            VirtDiskNative.CloseHandle(handle);
        }
    }
}

/// <summary>P/Invoke surface of the persistent area (kernel32 file calls).</summary>
internal static class AreaNative
{
    internal const uint FileReadAttributes = 0x80;
    internal const uint FileWriteAttributes = 0x100;
    internal const uint Synchronize = 0x100000;
    internal const uint GenericRead = 0x80000000;
    internal const uint GenericWrite = 0x40000000;
    internal const uint ShareAll = 7;
    internal const uint OpenExisting = 3;
    internal const uint FileFlagBackupSemantics = 0x02000000;
    internal const uint FsctlGetRetrievalPointers = 0x00090073;
    internal const uint FsctlMarkHandle = 0x000900FC;
    internal const uint MarkHandleProtectClusters = 0x1;
    internal const int ErrorMoreData = 234;

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    internal static extern SafeFileHandle CreateFileW(string fileName, uint desiredAccess, uint shareMode, IntPtr securityAttributes, uint creationDisposition, uint flags, IntPtr template);

    [DllImport("kernel32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    internal static extern bool DeviceIoControl(SafeFileHandle device, uint code, ref long inBuffer, uint inSize, byte[] outBuffer, uint outSize, out uint returned, IntPtr overlapped);

    [DllImport("kernel32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    internal static extern bool DeviceIoControl(SafeFileHandle device, uint code, byte[] inBuffer, uint inSize, byte[]? outBuffer, uint outSize, out uint returned, IntPtr overlapped);

    [DllImport("kernel32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    internal static extern bool SetFileValidData(SafeFileHandle file, long validDataLength);

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    internal static extern bool GetDiskFreeSpaceW(string root, out uint sectorsPerCluster, out uint bytesPerSector, out uint freeClusters, out uint totalClusters);

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    internal static extern bool GetDiskFreeSpaceExW(string root, out ulong freeToCaller, out ulong total, out ulong free);

    [DllImport("advapi32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool OpenProcessToken(IntPtr process, uint access, out IntPtr token);

    [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool LookupPrivilegeValueW(string? system, string name, out long luid);

    [DllImport("advapi32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool AdjustTokenPrivileges(IntPtr token, [MarshalAs(UnmanagedType.Bool)] bool disableAll, byte[] newState, uint bufferLength, IntPtr previous, IntPtr returnLength);

    [DllImport("kernel32.dll")]
    private static extern IntPtr GetCurrentProcess();

    [DllImport("kernel32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool CloseHandle(IntPtr handle);

    /// <summary>Enables a privilege in the process token. <c>true</c> only when Windows confirms it is now enabled (<c>ERROR_NOT_ALL_ASSIGNED</c> is a failure).</summary>
    internal static bool EnablePrivilege(string name)
    {
        const uint TokenAdjustPrivileges = 0x20;
        const uint TokenQuery = 0x8;
        const uint SePrivilegeEnabled = 0x2;
        const int ErrorNotAllAssigned = 1300;
        if (!OpenProcessToken(GetCurrentProcess(), TokenAdjustPrivileges | TokenQuery, out IntPtr token))
        {
            return false;
        }

        try
        {
            if (!LookupPrivilegeValueW(null, name, out long luid))
            {
                return false;
            }

            // TOKEN_PRIVILEGES with one entry: DWORD count, LUID (8), DWORD attributes.
            var state = new byte[16];
            BinaryPrimitives.WriteUInt32LittleEndian(state, 1);
            BinaryPrimitives.WriteInt64LittleEndian(state.AsSpan(4), luid);
            BinaryPrimitives.WriteUInt32LittleEndian(state.AsSpan(12), SePrivilegeEnabled);
            return AdjustTokenPrivileges(token, false, state, (uint)state.Length, IntPtr.Zero, IntPtr.Zero) && Marshal.GetLastWin32Error() != ErrorNotAllAssigned;
        }
        finally
        {
            CloseHandle(token);
        }
    }
}

/// <summary>P/Invoke surface of virtdisk.dll.</summary>
internal static class VirtDiskNative
{
    internal const uint CreateFlagFullPhysicalAllocation = 0x1;
    internal const uint AttachFlagNoDriveLetter = 0x2;
    internal const uint AttachFlagPermanentLifetime = 0x4;
    internal const uint AccessNone = 0;
    internal const uint AccessAttachRw = 0x00020000;
    internal const uint AccessDetach = 0x00040000;
    internal const uint AccessGetInfo = 0x00080000;

    /// <summary>VIRTUAL_STORAGE_TYPE: DeviceId (VHDX = 3) and the Microsoft vendor id {EC984AEC-A0F9-47E9-901F-71415A66345B}.</summary>
    [StructLayout(LayoutKind.Sequential)]
    internal struct VirtualStorageType
    {
        public uint DeviceId;
        public Guid VendorId;
    }

    /// <summary>CREATE_VIRTUAL_DISK_PARAMETERS version 2: 256 bytes, Version at 0, MaximumSize at 24 (everything else zero = defaults).</summary>
    internal static byte[] CreateParametersV2(long sizeBytes)
    {
        var parameters = new byte[256];
        BinaryPrimitives.WriteUInt32LittleEndian(parameters, 2);
        BinaryPrimitives.WriteInt64LittleEndian(parameters.AsSpan(24), sizeBytes);
        return parameters;
    }

    /// <summary>
    /// CREATE_VIRTUAL_DISK_PARAMETERS version 2 for a differencing child: <c>MaximumSize</c> 0 (the child takes the parent's size) and
    /// <c>ParentPath</c> (a <c>PCWSTR</c>, x64 offset 48) set to <paramref name="parentPathPointer"/>, which the caller keeps pinned during the call.
    /// With <paramref name="explicitParentType"/> the <c>ParentVirtualStorageType</c> (offset 68: DeviceId 3 = VHDX plus the Microsoft vendor id) is
    /// filled in too; by default it stays zero (unknown) and VirtDisk reads the parent's format itself.
    /// </summary>
    internal static byte[] CreateDifferencingParametersV2(IntPtr parentPathPointer, bool explicitParentType = false)
    {
        var parameters = new byte[256];
        BinaryPrimitives.WriteUInt32LittleEndian(parameters, 2);
        BinaryPrimitives.WriteInt64LittleEndian(parameters.AsSpan(48), parentPathPointer.ToInt64());
        if (explicitParentType)
        {
            BinaryPrimitives.WriteUInt32LittleEndian(parameters.AsSpan(68), 3);
            VhdxType().VendorId.TryWriteBytes(parameters.AsSpan(72));
        }

        return parameters;
    }

    [DllImport("virtdisk.dll")]
    internal static extern int GetVirtualDiskInformation(IntPtr handle, ref uint sizeInBytes, byte[] info, ref uint sizeUsed);

    /// <summary>OPEN_VIRTUAL_DISK_PARAMETERS version 2: Version at 0, GetInfoOnly at 4.</summary>
    internal static byte[] OpenParametersV2(bool infoOnly)
    {
        var parameters = new byte[64];
        BinaryPrimitives.WriteUInt32LittleEndian(parameters, 2);
        BinaryPrimitives.WriteUInt32LittleEndian(parameters.AsSpan(4), infoOnly ? 1u : 0u);
        return parameters;
    }

    internal static VirtualStorageType VhdxType() => new() { DeviceId = 3, VendorId = new Guid("EC984AEC-A0F9-47E9-901F-71415A66345B") };

    [DllImport("virtdisk.dll", CharSet = CharSet.Unicode)]
    internal static extern int CreateVirtualDisk(
        ref VirtualStorageType type, string path, uint accessMask, IntPtr securityDescriptor, uint flags, uint providerSpecificFlags,
        byte[] parameters, IntPtr overlapped, out IntPtr handle);

    [DllImport("virtdisk.dll", CharSet = CharSet.Unicode)]
    internal static extern int OpenVirtualDisk(ref VirtualStorageType type, string path, uint accessMask, uint flags, byte[] parameters, out IntPtr handle);

    /// <summary>
    /// Opens a VHDX the way the API requires for that format: OPEN_VIRTUAL_DISK_PARAMETERS version 2 (Version at 0, GetInfoOnly at 4,
    /// ReadOnly at 8, ResiliencyGuid at 12) with <see cref="AccessNone"/>. A handle opened with <paramref name="infoOnly"/> can only query.
    /// </summary>
    internal static int OpenVhdx(string path, bool infoOnly, out IntPtr handle)
    {
        var type = VhdxType();
        byte[] parameters = OpenParametersV2(infoOnly);
        return OpenVirtualDisk(ref type, path, AccessNone, 0, parameters, out handle);
    }

    [DllImport("virtdisk.dll")]
    internal static extern int AttachVirtualDisk(IntPtr handle, IntPtr securityDescriptor, uint flags, uint providerSpecificFlags, byte[] parameters, IntPtr overlapped);

    [DllImport("virtdisk.dll")]
    internal static extern int DetachVirtualDisk(IntPtr handle, uint flags, uint providerSpecificFlags);

    [DllImport("virtdisk.dll", CharSet = CharSet.Unicode)]
    internal static extern int GetVirtualDiskPhysicalPath(IntPtr handle, ref uint sizeInBytes, [Out] char[] path);

    [DllImport("kernel32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    internal static extern bool CloseHandle(IntPtr handle);
}
