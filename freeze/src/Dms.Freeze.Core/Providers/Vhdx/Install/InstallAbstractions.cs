namespace Dms.Freeze.Core.Providers.Vhdx.Install;

/// <summary>Machine facts and a few file system operations the installation needs beyond <see cref="IVhdxHost"/>. Real: PowerShell; tests: a script.</summary>
public interface IInstallHost
{
    Task<InstallFacts> ReadFactsAsync(string systemVolume, CancellationToken cancellationToken);

    bool DirectoryExists(string path);

    /// <summary>Creates a folder (and its parents).</summary>
    string? CreateDirectory(string path);

    /// <summary>Removes the folder only when it is empty; a missing or non-empty folder is not an error. Returns an error text, or <c>null</c>.</summary>
    string? DeleteDirectoryIfEmpty(string path);

    /// <summary>True when the file exists (any file, not only disks).</summary>
    bool FileExists(string path);

    /// <summary>Copies a file, creating the target's folder. Returns an error text, or <c>null</c>.</summary>
    string? CopyFile(string source, string target);
}

/// <summary>VSS: a crash-consistent snapshot of the system volume, exposed at a folder DISM can capture. Real: WMI <c>Win32_ShadowCopy.Create</c>; tests: a fake.</summary>
public interface IShadowCopyService
{
    /// <summary>Creates the snapshot of <paramref name="volume"/> and a directory link at <paramref name="linkPath"/> to its root.</summary>
    Task<(ShadowCopy? Copy, string? Error)> CreateAsync(string volume, string linkPath, CancellationToken cancellationToken);

    /// <summary>Removes the link and the snapshot. A missing snapshot is not an error. Returns an error text, or <c>null</c>.</summary>
    Task<string?> DeleteAsync(string shadowId, string? linkPath, CancellationToken cancellationToken);
}

/// <summary>DISM. Real: <c>dism.exe /Capture-Image /Apply-Image /Get-WimInfo</c> with its percentages parsed; tests: a fake.</summary>
public interface IImagingService
{
    /// <summary>Captures <paramref name="sourceDirectory"/> into a new WIM, excluding <c>\DMSNative</c>, the page file, the hibernation file and the other volatile files. Reports 0-100.</summary>
    Task<string?> CaptureAsync(string sourceDirectory, string wimPath, string imageName, Action<int> percent, CancellationToken cancellationToken);

    Task<string?> ApplyAsync(string wimPath, int index, string targetDirectory, Action<int> percent, CancellationToken cancellationToken);

    Task<(IReadOnlyList<WimImageInfo>? Images, string? Error)> GetInfoAsync(string wimPath, CancellationToken cancellationToken);
}

/// <summary>
/// The new baseline disk: create (fixed through VirtDisk, dynamic through diskpart), attach, partition (GPT), format (NTFS) and mount at a folder; unmount and
/// detach. Real: <see cref="Dms.Freeze.Core.Providers.Native.IVirtualDiskService"/> plus diskpart; tests: a fake over the same world as the provisioner.
/// </summary>
public interface IVhdxBuilder
{
    Task<BuilderMount> CreateAndMountAsync(string vhdxPath, long sizeBytes, bool fixedSize, string mountFolder, CancellationToken cancellationToken);

    /// <summary>Unmounts the folder and detaches the disk, and verifies it is detached. Safe to call when nothing is mounted. Returns an error text, or <c>null</c>.</summary>
    Task<string?> UnmountAsync(string vhdxPath, string mountFolder, CancellationToken cancellationToken);
}

/// <summary>What the service OS needs: the helper task, the services that must not run in two copies, the restart. Real: schtasks, sc.exe, shutdown.exe.</summary>
public interface IServiceOsHost
{
    /// <summary>Registers (or replaces) the startup task, running as SYSTEM, that runs <c>"<paramref name="consolePath"/>" vhdx service-op</c>.</summary>
    Task<string?> InstallHelperTaskAsync(string consolePath, CancellationToken cancellationToken);

    Task<string?> RemoveHelperTaskAsync(CancellationToken cancellationToken);

    /// <summary>Sets a service's start type (disabled or automatic) and, when disabling, leaves it running until the restart. A missing service is not an error. Returns an error text, or <c>null</c>.</summary>
    Task<string?> SetServiceEnabledAsync(string serviceName, bool enabled, CancellationToken cancellationToken);

    /// <summary>The start type as Windows reports it: <c>disabled</c>, <c>auto</c>, <c>manual</c>, or <c>null</c> when the service does not exist.</summary>
    Task<string?> GetServiceStartAsync(string serviceName, CancellationToken cancellationToken);

    Task<string?> RestartAsync(int delaySeconds, string message, CancellationToken cancellationToken);
}
