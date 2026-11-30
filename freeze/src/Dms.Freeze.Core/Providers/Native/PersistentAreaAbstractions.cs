namespace Dms.Freeze.Core.Providers.Native;

/// <summary>How a fixed size file got its full valid data length (PHASE6_DESIGN.md section 2: no lazily zeroed tail).</summary>
public enum FillMethod
{
    /// <summary><c>SetFileValidData</c> (needs SE_MANAGE_VOLUME_NAME): instant for gigabyte files; the clusters keep whatever was on the disk.</summary>
    ValidDataLength,

    /// <summary>Sequential write of zeros with write-through: slow, never exposes old disk contents.</summary>
    ZeroFill,
}

/// <summary>Cluster and sector geometry of a volume, the numbers an extent is converted with.</summary>
public sealed record VolumeGeometry(string Volume, uint ClusterBytes, uint SectorBytes, ulong TotalBytes, ulong FreeBytes, string? FileSystem);

/// <summary>A byte range of the volume (an LCN run of a file converted with the cluster size).</summary>
public sealed record FileExtent(ulong VolumeOffset, ulong Length);

/// <summary>What the engine checks about a persistent area file after creating it.</summary>
public sealed record AreaFileState(long Length, bool Hidden, bool System, bool Sparse, bool Compressed, bool Encrypted);

/// <summary>
/// The file system side of the persistent area (<c>&lt;volume&gt;\DMSFreeze\</c>): creation of the fixed size files, their extents, the handle that
/// protects their clusters from being moved, and small reads and writes. The real implementation uses Win32 (<c>SetFileValidData</c>,
/// <c>FSCTL_GET_RETRIEVAL_POINTERS</c>, <c>FSCTL_MARK_HANDLE</c>); tests use an in-memory fake. Implementations throw <see cref="IOException"/>
/// with a readable message for failures.
/// </summary>
public interface IPersistentAreaFiles
{
    /// <summary>Cluster size, sector size and capacity of <c>C:</c>; <c>null</c> when the volume cannot be read.</summary>
    VolumeGeometry? GetGeometry(string volume);

    /// <summary>Drive letters (<c>D:</c>) of the fixed, ready volumes (where a paging file can go).</summary>
    IReadOnlyList<string> ListFixedVolumes();

    /// <summary>Creates the directory (and its parents) hidden + system with an ACL for SYSTEM and Administrators only.</summary>
    void EnsureHiddenDirectory(string path);

    bool FileExists(string path);

    /// <summary>Attributes and length; <c>null</c> when the file does not exist.</summary>
    AreaFileState? Inspect(string path);

    /// <summary>
    /// Creates a new file of <paramref name="length"/> bytes whose valid data length equals its size, not sparse and not compressed; hidden and
    /// system. Throws when the file already exists. Returns the method that gave it its valid data length.
    /// </summary>
    FillMethod CreateFixedFile(string path, long length, FillMethod preferred);

    /// <summary>The allocated byte ranges of a file in file order (adjacent runs merged). Throws for a file with holes (sparse) or a resident file.</summary>
    IReadOnlyList<FileExtent> GetExtents(string path);

    /// <summary>
    /// <c>FSCTL_MARK_HANDLE</c> with <c>MARK_HANDLE_PROTECT_CLUSTERS</c>: the returned handle keeps the file's clusters from being moved (defragmentation)
    /// for as long as it is open. The caller holds it for the life of the engine process.
    /// </summary>
    IDisposable ProtectClusters(string path);

    byte[] ReadAt(string path, long offset, int count);

    /// <summary>Writes through the file system and flushes to the device.</summary>
    void WriteAt(string path, long offset, byte[] data);

    /// <summary>The whole (small) file, or <c>null</c> when it does not exist.</summary>
    byte[]? ReadAll(string path);

    /// <summary>Replaces a small file (written next to it and renamed, so a failure never leaves half a file).</summary>
    void WriteAll(string path, byte[] data);

    void Delete(string path);

    /// <summary>File names (not paths) in a directory matching a simple pattern; empty when the directory does not exist.</summary>
    IReadOnlyList<string> ListFiles(string directory, string pattern);
}

/// <summary>Whether a virtual disk is attached right now.</summary>
public enum VirtualDiskAttachState
{
    Attached,
    NotAttached,
    Unknown,
}

public sealed record VirtualDiskStatus(VirtualDiskAttachState State, string? Detail = null)
{
    public bool IsAttached => State == VirtualDiskAttachState.Attached;
}

/// <summary>Where a virtual disk's volume is reachable: a drive letter, a folder, or nowhere (hidden: no access path at all).</summary>
public sealed record MountSpec(string? DriveLetter, string? FolderPath)
{
    public static MountSpec Hidden { get; } = new(null, null);
}

/// <summary>
/// Fixed VHDX files as the engine uses them (state space, persistent spaces): created through VirtDisk, attached with a permanent lifetime,
/// formatted and given their access path. The real implementation is VirtDisk plus the Windows Storage PowerShell module; tests use a fake.
/// </summary>
public interface IVirtualDiskService
{
    /// <summary>Creates a fixed VHDX of <paramref name="sizeBytes"/>. Returns an error text, or <c>null</c> on success.</summary>
    string? CreateFixed(string path, long sizeBytes);

    /// <summary>Attaches the disk with a permanent lifetime. Idempotent: an already attached disk is a success. Returns the state read back.</summary>
    VirtualDiskStatus Attach(string path);

    VirtualDiskStatus Query(string path);

    /// <summary>Initialises a blank attached disk (GPT) and formats one NTFS volume spanning it. Returns an error text, or <c>null</c>.</summary>
    Task<string?> FormatNewAsync(string path, string label, CancellationToken cancellationToken);

    /// <summary>Makes the disk's volume reachable exactly at <paramref name="mount"/> (adds the access path; removes automatically assigned letters). Idempotent.</summary>
    Task<string?> MountAsync(string path, MountSpec mount, CancellationToken cancellationToken);

    /// <summary>Detaches the disk (and ends a permanent attachment). Returns an error text, or <c>null</c>.</summary>
    string? Detach(string path);
}
