using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Providers.Native;

/// <summary>What the provisioner is asked to make true for one volume.</summary>
/// <param name="Volume">The drive letter, for example <c>C:</c>.</param>
/// <param name="InstanceId">The volume's device instance id (the name of its layout value).</param>
/// <param name="OverlayType">1 RAM, 2 disk.</param>
/// <param name="OverlayMb">RAM budget, or the capacity of <c>overlay.bin</c> for a disk overlay.</param>
/// <param name="StateMountFolder">The folder the state space is mounted at (<c>C:\ProgramData\DMS\Persist</c>); <c>null</c> for no state space on this volume.</param>
/// <param name="Spaces">The persistent spaces of this volume.</param>
/// <param name="InitialControl">The first control record, written only when <c>control.bin</c> is created.</param>
/// <param name="InUse">The driver runs this volume from a layout in the current session (frozen): nothing may change, the plan may only be verified.</param>
public sealed record ProvisionRequest(
    string Volume,
    string InstanceId,
    bool IsSystemVolume,
    uint OverlayType,
    int OverlayMb,
    string? StateMountFolder,
    IReadOnlyList<PersistentSpaceDefinition> Spaces,
    ControlState InitialControl,
    bool InUse);

/// <summary>Outcome of <see cref="PersistentAreaProvisioner.ProvisionAsync"/>.</summary>
/// <param name="Reason">A refusal reason for <c>details.reason</c>: <c>persistent_space_requires_thawed</c>, <c>provisioning_requires_thawed</c>, <c>insufficient_space</c>, <c>layout_moved</c>, <c>provisioning_failed</c>, <c>filesystem_not_supported</c>, <c>volume_not_readable</c>.</param>
/// <param name="Changed">Files were created or the layout was (re)published.</param>
public sealed record ProvisionOutcome(bool Success, string? Reason, string? Message, bool Changed, NativeLayout? Layout, IReadOnlyList<ProviderStep> Steps)
{
    public static ProvisionOutcome Failed(string reason, string message, List<ProviderStep> steps) => new(false, reason, message, false, null, steps);
}

/// <summary>Result of re-reading the extents against the published layout.</summary>
public enum LayoutVerificationState
{
    /// <summary>No layout is published for the volume.</summary>
    None,

    Ok,

    /// <summary>The published blob does not parse (or does not validate): the driver ignores it and passes the volume through.</summary>
    Invalid,

    /// <summary>A file's extents differ from the layout, or a file is missing: <c>layout_moved</c>.</summary>
    Moved,

    /// <summary>The files could not be read.</summary>
    Unreadable,
}

public sealed record LayoutVerification(LayoutVerificationState State, string? Message, NativeLayout? Layout)
{
    public bool IsOk => State == LayoutVerificationState.Ok;
}

/// <summary>
/// Creates, verifies and publishes the persistent area of a volume (PHASE6_DESIGN.md sections 2 and 3). Only ever called with the volume
/// thawed when something has to change: a change made in a frozen session would be reverted at the restart and leave the driver with extents
/// that no longer match the baseline.
/// <para>
/// Order, and why: the fixed size files first (allocation is part of the baseline); their clusters protected while the engine holds the handles;
/// the extents read; the first control record written through the file; and only then the layout blob published to the registry (a layout that
/// points at files that do not hold a valid control block must never exist, because the driver would treat the garbage as the fail-safe frozen
/// state). The legacy <c>Volumes</c> value of the volume is removed last.
/// </para>
/// </summary>
public sealed class PersistentAreaProvisioner
{
    private readonly IPersistentAreaFiles _files;
    private readonly IVirtualDiskService _disks;
    private readonly IRegistryAccess _registry;
    private readonly Dictionary<string, IDisposable> _protection = new(StringComparer.OrdinalIgnoreCase);
    private readonly object _gate = new();

    public PersistentAreaProvisioner(IPersistentAreaFiles files, IVirtualDiskService disks, IRegistryAccess registry)
    {
        _files = files;
        _disks = disks;
        _registry = registry;
    }

    public const string LayoutKey = NativeProtectionProvider.ParametersKey + @"\Layout";

    /// <summary>The published layout of a volume, or <c>null</c> when none exists (or it is not a byte array).</summary>
    public byte[]? ReadBlob(string instanceId) => _registry.GetValue(LayoutKey, instanceId) as byte[];

    public async Task<ProvisionOutcome> ProvisionAsync(ProvisionRequest request, CancellationToken cancellationToken)
    {
        var steps = new List<ProviderStep>();
        string volume = request.Volume.ToUpperInvariant();

        VolumeGeometry? geometry = _files.GetGeometry(volume);
        if (geometry is null)
        {
            return ProvisionOutcome.Failed("volume_not_readable", $"The size and cluster geometry of {volume} could not be read.", steps);
        }

        if (!string.Equals(geometry.FileSystem, "NTFS", StringComparison.OrdinalIgnoreCase))
        {
            return ProvisionOutcome.Failed("filesystem_not_supported", $"{volume} is {geometry.FileSystem ?? "of an unknown file system"}; the persistent area needs NTFS.", steps);
        }

        if (request.Spaces.Count > PersistentAreaPaths.MaxSpacesPerVolume)
        {
            return ProvisionOutcome.Failed("provisioning_failed", $"At most {PersistentAreaPaths.MaxSpacesPerVolume} persistent spaces per volume.", steps);
        }

        bool disk = request.OverlayType == NativeLayout.OverlayDisk;
        long overlayBytes = (long)request.OverlayMb * PersistentAreaPaths.Mib;

        // ---- what exists, what has to be made ----
        var toCreate = new List<(string Path, long Bytes, string What)>();
        string control = PersistentAreaPaths.Control(volume);
        string overlay = PersistentAreaPaths.Overlay(volume);
        string state = PersistentAreaPaths.State(volume);

        AreaFileState? controlFile = _files.Inspect(control);
        if (controlFile is null)
        {
            toCreate.Add((control, PersistentAreaPaths.ControlFileBytes, "control"));
        }
        else if (controlFile.Length != PersistentAreaPaths.ControlFileBytes)
        {
            return ProvisionOutcome.Failed("provisioning_failed", $"{control} has an unexpected size ({controlFile.Length} bytes); remove the persistent area in a thawed session and create it again.", steps);
        }

        bool recreateOverlay = false;
        if (disk)
        {
            AreaFileState? overlayFile = _files.Inspect(overlay);
            if (overlayFile is null)
            {
                toCreate.Add((overlay, overlayBytes, "overlay"));
            }
            else if (overlayFile.Length != overlayBytes)
            {
                recreateOverlay = true;
                toCreate.Add((overlay, overlayBytes, "overlay"));
            }
        }

        if (request.StateMountFolder is not null && _files.Inspect(state) is null)
        {
            toCreate.Add((state, PersistentAreaPaths.StateSpaceBytes, "state space"));
        }

        var newSpaces = new List<PersistentSpaceDefinition>();
        foreach (PersistentSpaceDefinition space in request.Spaces)
        {
            string path = PersistentAreaPaths.Space(volume, space.Id);
            AreaFileState? file = _files.Inspect(path);
            if (file is null)
            {
                newSpaces.Add(space);
                toCreate.Add((path, (long)space.SizeMb * PersistentAreaPaths.Mib, "persistent space " + space.Id));
            }
            else if (file.Length < (long)space.SizeMb * PersistentAreaPaths.Mib)
            {
                return ProvisionOutcome.Failed("provisioning_failed",
                    $"The persistent space '{space.Id}' exists with {file.Length / PersistentAreaPaths.Mib} MiB; resizing a space is not supported (delete it in a thawed session and create it again).", steps);
            }
        }

        // ---- the volume is in use: only verification is possible ----
        if (toCreate.Count > 0 && request.InUse)
        {
            string reason = newSpaces.Count > 0 ? "persistent_space_requires_thawed" : "provisioning_requires_thawed";
            return ProvisionOutcome.Failed(reason,
                $"The persistent area of {volume} has to change ({string.Join(", ", toCreate.Select(c => c.What))}) but {volume} is frozen in this session. "
                + "The allocation is part of the baseline and can only be made while the volume is thawed.", steps);
        }

        long needed = toCreate.Sum(c => c.Bytes);
        long margin = Math.Max(512L * PersistentAreaPaths.Mib, (long)(geometry.TotalBytes / 100));
        if (needed > 0 && (ulong)(needed + margin) > geometry.FreeBytes)
        {
            return ProvisionOutcome.Failed("insufficient_space",
                $"{volume} has {geometry.FreeBytes / (ulong)PersistentAreaPaths.Mib} MiB free; the persistent area needs {needed / PersistentAreaPaths.Mib} MiB plus a safety margin of {margin / PersistentAreaPaths.Mib} MiB.", steps);
        }

        bool changed = false;
        try
        {
            _files.EnsureHiddenDirectory(PersistentAreaPaths.Directory(volume));
            if (request.Spaces.Count > 0 || request.StateMountFolder is not null)
            {
                _files.EnsureHiddenDirectory(PersistentAreaPaths.SpacesDirectory(volume));
            }

            // ---- create ----
            foreach ((string path, long bytes, string what) in toCreate)
            {
                if (recreateOverlay && path == overlay)
                {
                    ReleaseProtection(path);
                    _files.Delete(path);
                }

                if (what == "control")
                {
                    FillMethod method = _files.CreateFixedFile(path, bytes, FillMethod.ZeroFill);
                    _files.WriteAt(path, 0, ControlBlock.InitialRegion(request.InitialControl));
                    steps.Add(new ProviderStep("create_control", true, $"{path} ({bytes / PersistentAreaPaths.Mib} MiB, {method}); first record: {request.InitialControl.ModeName}"));
                }
                else if (what == "overlay")
                {
                    FillMethod method = _files.CreateFixedFile(path, bytes, FillMethod.ValidDataLength);
                    steps.Add(new ProviderStep("create_overlay", true, $"{path} ({request.OverlayMb} MiB, valid data length by {method})"));
                }
                else
                {
                    string? error = _disks.CreateFixed(path, bytes);
                    if (error is not null)
                    {
                        return ProvisionOutcome.Failed("provisioning_failed", $"Creating {path} failed: {error}", steps);
                    }

                    steps.Add(new ProviderStep("create_virtual_disk", true, $"{path} ({bytes / PersistentAreaPaths.Mib} MiB fixed VHDX)"));
                }

                AreaFileState? created = _files.Inspect(path);
                bool virtualDisk = what is not ("control" or "overlay");

                // A fixed VHDX is a little larger than its virtual size (header, log, metadata); the raw files are exactly their size.
                if (created is null || created.Sparse || created.Compressed || (virtualDisk ? created.Length < bytes : created.Length != bytes))
                {
                    return ProvisionOutcome.Failed("provisioning_failed",
                        $"{path} was created but is {(created is null ? "missing" : created.Sparse ? "sparse" : created.Compressed ? "compressed" : "the wrong size")}; the persistent area needs plain allocated files.", steps);
                }

                changed = true;
            }

            // ---- protect clusters (every start, every file), then read the extents ----
            var present = new List<(string Path, LayoutExtentKind Kind)> { (control, LayoutExtentKind.Control) };
            if (disk)
            {
                present.Add((overlay, LayoutExtentKind.Overlay));
            }

            if (request.StateMountFolder is not null || _files.FileExists(state))
            {
                present.Add((state, LayoutExtentKind.StateSpace));
            }

            present.AddRange(request.Spaces.OrderBy(s => s.Id, StringComparer.OrdinalIgnoreCase)
                .Select(s => (PersistentAreaPaths.Space(volume, s.Id), LayoutExtentKind.PersistentSpace)));

            int protectedCount = 0;
            string? protectError = null;
            foreach ((string path, _) in present)
            {
                if (Protect(path, out string? error))
                {
                    protectedCount++;
                }
                else
                {
                    protectError ??= error;
                }
            }

            // Best effort: the scheduled defragmentation is off and the extents are verified at every start (layout_moved), so a file system that
            // refuses MARK_HANDLE_PROTECT_CLUSTERS (ERROR_ACCESS_DENIED on the Windows 11 lab VM, 2026-11-30) does not stop provisioning.
            steps.Add(new ProviderStep("protect_clusters", true, protectError is null
                ? $"{protectedCount} file(s)"
                : $"{protectedCount} of {present.Count} file(s); relying on defragmentation off and the extent check at start ({protectError})"));

            // ---- virtual disks (state space, persistent spaces): attach, format when blank, mount ----
            // Every present one, not only those created now: a file left by an interrupted earlier attempt is attached but blank (seen on the
            // lab VM, 2026-11-30), and formatting refuses any disk that is not RAW, so this never touches data.
            foreach (string path in present.Where(p => p.Kind is LayoutExtentKind.StateSpace or LayoutExtentKind.PersistentSpace).Select(p => p.Path))
            {
                string label = path == state ? "DMS state" : request.Spaces.First(s => PersistentAreaPaths.Space(volume, s.Id) == path).Label;
                MountSpec mount = path == state
                    ? new MountSpec(null, request.StateMountFolder)
                    : request.Spaces.First(s => PersistentAreaPaths.Space(volume, s.Id) == path).Mount;
                string? problem = await AttachFormatMountAsync(path, label, mount, steps, cancellationToken).ConfigureAwait(false);
                if (problem is not null)
                {
                    return ProvisionOutcome.Failed("provisioning_failed", problem, steps);
                }
            }

            // ---- the layout ----
            IReadOnlyList<LayoutExtent> extents = ComputeExtents(present, geometry);
            var layout = new NativeLayout(
                request.OverlayType,
                (uint)request.OverlayMb,
                NativeLayout.FlagEncryptOverlay | (request.IsSystemVolume ? NativeLayout.FlagSystemVolume : 0),
                geometry.SectorBytes,
                extents);
            string? invalid = layout.Validate(geometry.TotalBytes);
            if (invalid is not null)
            {
                return ProvisionOutcome.Failed("provisioning_failed", "The extents do not make a valid layout: " + invalid, steps);
            }

            byte[] blob = layout.Encode(geometry.TotalBytes);
            byte[]? published = ReadBlob(request.InstanceId);
            bool same = published is not null && published.AsSpan().SequenceEqual(blob);
            if (!same)
            {
                if (request.InUse)
                {
                    return ProvisionOutcome.Failed("layout_moved",
                        $"The files of the persistent area of {volume} are not where the published layout says, and {volume} is frozen in this session, so the layout cannot be rebuilt now.", steps);
                }

                _registry.SetValue(LayoutKey, request.InstanceId, blob, RegistryValueType.Binary);
                byte[]? readBack = ReadBlob(request.InstanceId);
                if (readBack is null || !readBack.AsSpan().SequenceEqual(blob) || !NativeLayout.TryParse(readBack, out _, out _, geometry.TotalBytes))
                {
                    return ProvisionOutcome.Failed("provisioning_failed", "The layout did not read back from the registry.", steps);
                }

                steps.Add(new ProviderStep("publish_layout", true, $"{extents.Count} extent(s), {layout.PassThroughBytes / (ulong)PersistentAreaPaths.Mib} MiB pass-through"));
                changed = true;
            }
            else
            {
                steps.Add(new ProviderStep("layout_current", true, $"{extents.Count} extent(s) unchanged"));
            }

            if (_registry.GetValue(NativeProtectionProvider.VolumesKey, request.InstanceId) is not null)
            {
                _registry.DeleteValue(NativeProtectionProvider.VolumesKey, request.InstanceId);
                steps.Add(new ProviderStep("remove_legacy_value", true, request.InstanceId));
                changed = true;
            }

            // ---- the manifest of the spaces ----
            var manifest = new PersistentSpaceManifest { Spaces = request.Spaces.OrderBy(s => s.Id, StringComparer.OrdinalIgnoreCase).ToList() };
            byte[] manifestBytes = manifest.ToBytes();
            string manifestPath = PersistentAreaPaths.Manifest(volume);
            if ((request.Spaces.Count > 0 || _files.FileExists(manifestPath)) && !(_files.ReadAll(manifestPath) is { } old && old.AsSpan().SequenceEqual(manifestBytes)))
            {
                if (request.InUse)
                {
                    return ProvisionOutcome.Failed("persistent_space_requires_thawed", "The persistent space list of " + volume + " cannot change while the volume is frozen.", steps);
                }

                _files.WriteAll(manifestPath, manifestBytes);
                steps.Add(new ProviderStep("write_manifest", true, $"{request.Spaces.Count} space(s)"));
                changed = true;
            }

            return new ProvisionOutcome(true, null, null, changed, layout, steps);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or ArgumentException)
        {
            return ProvisionOutcome.Failed("provisioning_failed", "The persistent area of " + volume + " could not be prepared: " + ex.Message, steps);
        }
    }

    private async Task<string?> AttachFormatMountAsync(string path, string label, MountSpec mount, List<ProviderStep> steps, CancellationToken cancellationToken)
    {
        VirtualDiskStatus attached = _disks.Attach(path);
        if (!attached.IsAttached)
        {
            return $"{path} could not be attached: {attached.Detail}";
        }

        steps.Add(new ProviderStep("attach_virtual_disk", true, path));
        string? formatError = await _disks.FormatNewAsync(path, label, cancellationToken).ConfigureAwait(false);
        if (formatError is not null)
        {
            return formatError;
        }

        string? mountError = await _disks.MountAsync(path, mount, cancellationToken).ConfigureAwait(false);
        if (mountError is not null)
        {
            return mountError;
        }

        steps.Add(new ProviderStep("format_and_mount", true, $"{path} -> {(mount.FolderPath ?? mount.DriveLetter ?? "hidden")}"));
        return null;
    }

    /// <summary>
    /// Re-reads the extents of a volume's files and compares them with the published layout (every engine start, PHASE6_DESIGN.md section 2).
    /// <paramref name="protect"/>: also hold the cluster protection handles again (the engine does at start; a status read, which the read-only agent
    /// probe shares, only reads).
    /// </summary>
    public LayoutVerification Verify(string volume, string instanceId, bool protect = false)
    {
        volume = volume.ToUpperInvariant();
        byte[]? blob = ReadBlob(instanceId);
        if (blob is null)
        {
            return new LayoutVerification(LayoutVerificationState.None, null, null);
        }

        VolumeGeometry? geometry = _files.GetGeometry(volume);
        if (geometry is null)
        {
            return new LayoutVerification(LayoutVerificationState.Unreadable, $"the geometry of {volume} could not be read", null);
        }

        if (!NativeLayout.TryParse(blob, out NativeLayout? layout, out string? error, geometry.TotalBytes))
        {
            return new LayoutVerification(LayoutVerificationState.Invalid, error, null);
        }

        var present = new List<(string Path, LayoutExtentKind Kind)> { (PersistentAreaPaths.Control(volume), LayoutExtentKind.Control) };
        if (layout!.IsDiskOverlay)
        {
            present.Add((PersistentAreaPaths.Overlay(volume), LayoutExtentKind.Overlay));
        }

        string state = PersistentAreaPaths.State(volume);
        if (layout.Extents.Any(e => e.Kind == LayoutExtentKind.StateSpace))
        {
            present.Add((state, LayoutExtentKind.StateSpace));
        }

        foreach (PersistentSpaceDefinition space in ReadManifest(volume).Spaces.OrderBy(s => s.Id, StringComparer.OrdinalIgnoreCase))
        {
            present.Add((PersistentAreaPaths.Space(volume, space.Id), LayoutExtentKind.PersistentSpace));
        }

        try
        {
            foreach ((string path, _) in present)
            {
                if (!_files.FileExists(path))
                {
                    return new LayoutVerification(LayoutVerificationState.Moved, $"{path} is missing", layout);
                }

                if (protect)
                {
                    Protect(path, out _);
                }
            }

            IReadOnlyList<LayoutExtent> actual = ComputeExtents(present, geometry);
            LayoutExtent[] expected = layout.Extents.OrderBy(e => e.Offset).ToArray();
            LayoutExtent[] now = actual.OrderBy(e => e.Offset).ToArray();
            if (!expected.SequenceEqual(now))
            {
                return new LayoutVerification(LayoutVerificationState.Moved, "the extents of the persistent area files differ from the published layout", layout);
            }

            return new LayoutVerification(LayoutVerificationState.Ok, null, layout);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or ArgumentException)
        {
            return new LayoutVerification(LayoutVerificationState.Unreadable, ex.Message, layout);
        }
    }

    public PersistentSpaceManifest ReadManifest(string volume) =>
        PersistentSpaceManifest.TryParse(_files.ReadAll(PersistentAreaPaths.Manifest(volume.ToUpperInvariant()))) ?? new PersistentSpaceManifest();

    /// <summary>
    /// The extents of the files in file order. The control file contributes only its FIRST run (the driver needs exactly one control extent, and
    /// only reads the first 8 KiB); the others contribute every run.
    /// </summary>
    private IReadOnlyList<LayoutExtent> ComputeExtents(IReadOnlyList<(string Path, LayoutExtentKind Kind)> files, VolumeGeometry geometry)
    {
        var all = new List<LayoutExtent>();
        foreach ((string path, LayoutExtentKind kind) in files)
        {
            IReadOnlyList<FileExtent> runs = _files.GetExtents(path);
            if (runs.Count == 0)
            {
                throw new IOException($"{path} has no allocated extents");
            }

            if (kind == LayoutExtentKind.Control)
            {
                FileExtent first = runs[0];
                ulong length = Math.Min(first.Length, (ulong)PersistentAreaPaths.ControlFileBytes);
                if (length < NativeLayout.MinControlExtentBytes)
                {
                    throw new IOException($"the first {length} bytes of {path} are not contiguous (at least {NativeLayout.MinControlExtentBytes} are needed); remove the persistent area and create it again");
                }

                all.Add(new LayoutExtent(first.VolumeOffset, length, kind));
                continue;
            }

            foreach (FileExtent run in runs)
            {
                all.Add(new LayoutExtent(run.VolumeOffset, run.Length, kind));
            }
        }

        if (all.Count > NativeLayout.MaxExtents)
        {
            throw new IOException($"the persistent area is in {all.Count} pieces (at most {NativeLayout.MaxExtents} are allowed); free up space and create it again");
        }

        return all;
    }

    private bool Protect(string path, out string? error)
    {
        lock (_gate)
        {
            ReleaseProtection(path);
            try
            {
                _protection[path] = _files.ProtectClusters(path);
                error = null;
                return true;
            }
            catch (IOException ex)
            {
                error = ex.Message;
                return false;
            }
        }
    }

    /// <summary>Closes the cluster protection handle of a file that is about to be deleted.</summary>
    public void ReleaseProtection(string path)
    {
        lock (_gate)
        {
            if (_protection.Remove(path, out IDisposable? handle))
            {
                handle.Dispose();
            }
        }
    }

    /// <summary>Number of files whose clusters are currently protected by a handle of this process (diagnostics).</summary>
    public int ProtectedFileCount
    {
        get
        {
            lock (_gate)
            {
                return _protection.Count;
            }
        }
    }
}
