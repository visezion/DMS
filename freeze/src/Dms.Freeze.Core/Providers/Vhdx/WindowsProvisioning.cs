using System.Text.RegularExpressions;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Platform;
using Dms.Freeze.Core.Providers.Native;

namespace Dms.Freeze.Core.Providers.Vhdx;

/// <summary>The real <see cref="IProvisionHost"/>. Never run by unit tests.</summary>
public sealed class WindowsProvisionHost : IProvisionHost
{
    private readonly PowerShellRunner _powerShell;

    public WindowsProvisionHost(IProcessRunner runner, IPlatform platform) => _powerShell = new PowerShellRunner(runner, platform);

    public async Task<string?> GetVolumeGuidPathAsync(string driveLetter, CancellationToken cancellationToken)
    {
        PowerShellResult result = await _powerShell.RunAsync(
            "$v = Get-Volume -DriveLetter ($in.letter.TrimEnd(':')) -ErrorAction Stop; [ordered]@{ ok = $true; path = [string]$v.Path }",
            new { letter = driveLetter }, TimeSpan.FromSeconds(30), cancellationToken).ConfigureAwait(false);
        if (!result.Ok || !result.Json!.Value.TryGetProperty("path", out var path) || path.GetString() is not { Length: > 0 } text)
        {
            return null;
        }

        return text.EndsWith('\\') ? text : text + "\\";
    }

    public bool IsFileInUse(string path)
    {
        try
        {
            using var stream = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.None);
            return false;
        }
        catch (IOException)
        {
            return true;
        }
        catch (UnauthorizedAccessException)
        {
            return true;
        }
    }

    public IReadOnlyList<string> ListVhdx(string directory) =>
        Directory.Exists(directory) ? Directory.GetFiles(directory, "*.vhdx") : Array.Empty<string>();
}

/// <summary>
/// The real <see cref="IOfflineImage"/>: attaches the baseline with VirtDisk (never booted), mounts its Windows partition at a temporary folder with the Storage
/// module, edits the SYSTEM hive with <c>reg.exe load / add / unload</c> (unload is retried: the hive handle can linger for a moment) and detaches again.
/// Never run by unit tests; verified on the lab VM.
/// </summary>
public sealed class WindowsOfflineImage : IOfflineImage
{
    private const string HiveName = "DMSOFFLINE";

    private readonly IVirtualDiskService _disks;
    private readonly IProcessRunner _runner;
    private readonly IPlatform _platform;
    private readonly PowerShellRunner _powerShell;

    public WindowsOfflineImage(IVirtualDiskService disks, IProcessRunner runner, IPlatform platform)
    {
        _disks = disks;
        _runner = runner;
        _platform = platform;
        _powerShell = new PowerShellRunner(runner, platform);
    }

    public async Task<OfflineSession> OpenAsync(string vhdPath, CancellationToken cancellationToken)
    {
        VirtualDiskStatus attached = _disks.Attach(vhdPath);
        if (!attached.IsAttached)
        {
            return new OfflineSession(null, $"the baseline could not be attached: {attached.Detail}");
        }

        string mount = Path.Combine(_platform.ProgramDataDirectory, "DMS", "mnt-" + Guid.NewGuid().ToString("N")[..8]);
        const string Script = """
            $image = Get-DiskImage -ImagePath $in.path
            if (-not $image.Attached) { throw 'the disk image is not attached' }
            $disk = $image | Get-Disk
            New-Item -ItemType Directory -Force -Path $in.mount | Out-Null
            $found = $false
            foreach ($p in @(Get-Partition -DiskNumber $disk.Number | Where-Object { $_.Type -eq 'Basic' -or $_.Type -eq 'IFS' })) {
              Add-PartitionAccessPath -DiskNumber $disk.Number -PartitionNumber $p.PartitionNumber -AccessPath $in.mount
              if (Test-Path -LiteralPath (Join-Path $in.mount 'Windows\System32\config\SYSTEM')) { $found = $true; break }
              Remove-PartitionAccessPath -DiskNumber $disk.Number -PartitionNumber $p.PartitionNumber -AccessPath $in.mount
            }
            if (-not $found) { throw 'no partition with a Windows installation was found in the baseline' }
            [ordered]@{ ok = $true; root = $in.mount }
            """;
        PowerShellResult result = await _powerShell.RunAsync(Script, new { path = vhdPath, mount }, TimeSpan.FromMinutes(2), cancellationToken).ConfigureAwait(false);
        return result.Ok ? new OfflineSession(mount, null) : new OfflineSession(null, "the baseline could not be mounted: " + result.Describe());
    }

    public Task<string?> SetSystemDwordAsync(OfflineSession session, string keyBelowControlSet, string name, int value, CancellationToken cancellationToken) =>
        WithSystemHiveAsync(session, async () =>
        {
            ProcessResult select = await RunRegAsync(["query", $@"HKLM\{HiveName}\Select", "/v", "Current"], cancellationToken).ConfigureAwait(false);
            Match match = Regex.Match(select.StandardOutput, @"Current\s+REG_DWORD\s+0x([0-9a-fA-F]+)");
            int controlSet = match.Success ? Convert.ToInt32(match.Groups[1].Value, 16) : 1;
            string key = $@"HKLM\{HiveName}\ControlSet{controlSet:D3}\{keyBelowControlSet}";
            string? error = await RegAsync(["add", key, "/v", name, "/t", "REG_DWORD", "/d", value.ToString(System.Globalization.CultureInfo.InvariantCulture), "/f"], cancellationToken).ConfigureAwait(false);
            if (error is not null)
            {
                return error;
            }

            // Parsed, not text-matched (E-lab-5: a control character had slipped into the old pattern and no read-back ever matched); the
            // message carries what reg printed.
            ProcessResult back = await RunRegAsync(["query", key, "/v", name], cancellationToken).ConfigureAwait(false);
            if (ReadDword(back.StandardOutput, name) == value)
            {
                return null;
            }

            string printed = $"{back.StandardOutput} {back.StandardError}".Trim();
            return $"{name} could not be read back after it was written (reg query exit {back.ExitCode}: {(printed.Length > 300 ? printed[..300] : printed)})";
        }, cancellationToken);

    /// <summary>The value of a REG_DWORD line of <c>reg query</c> output (<c>    name    REG_DWORD    0x1f</c>), or null.</summary>
    internal static int? ReadDword(string? output, string name)
    {
        Match m = Regex.Match(output ?? string.Empty, $@"^\s*{Regex.Escape(name)}\s+REG_DWORD\s+0x([0-9a-fA-F]+)\s*$", RegexOptions.IgnoreCase | RegexOptions.Multiline);
        return m.Success && int.TryParse(m.Groups[1].Value, System.Globalization.NumberStyles.HexNumber, System.Globalization.CultureInfo.InvariantCulture, out int v) ? v : null;
    }

    public Task<string?> ClearMountedDevicesAsync(OfflineSession session, CancellationToken cancellationToken) =>
        WithSystemHiveAsync(session, async () =>
        {
            // MountedDevices is a top-level key of SYSTEM (not under a control set). Every value goes, the key stays; a missing key has nothing to clear.
            string key = $@"HKLM\{HiveName}\MountedDevices";
            ProcessResult exists = await RunRegAsync(["query", key], cancellationToken).ConfigureAwait(false);
            if (!exists.Succeeded)
            {
                return null;
            }

            string? error = await RegAsync(["delete", key, "/va", "/f"], cancellationToken).ConfigureAwait(false);
            if (error is null)
            {
                ProcessResult back = await RunRegAsync(["query", key], cancellationToken).ConfigureAwait(false);
                if (!back.Succeeded || Regex.IsMatch(back.StandardOutput, @"^\s+\S.*\sREG_\w+\s", RegexOptions.Multiline))
                {
                    error = "MountedDevices still has values after they were deleted";
                }
            }

            return error;
        }, cancellationToken);

    /// <summary>Loads the baseline's SYSTEM hive, runs <paramref name="body"/>, and unloads it again (retried: the handle can linger). Returns the first error.</summary>
    private async Task<string?> WithSystemHiveAsync(OfflineSession session, Func<Task<string?>> body, CancellationToken cancellationToken)
    {
        string hiveFile = Path.Combine(session.WindowsRoot!, "Windows", "System32", "config", "SYSTEM");
        string? load = await RegAsync(["load", @"HKLM\" + HiveName, hiveFile], cancellationToken).ConfigureAwait(false);
        if (load is not null)
        {
            return "the SYSTEM hive could not be loaded: " + load;
        }

        string? error = null;
        try
        {
            error = await body().ConfigureAwait(false);
        }
        finally
        {
            string? unload = null;
            for (int attempt = 0; attempt < 6; attempt++)
            {
                GC.Collect();
                GC.WaitForPendingFinalizers();
                unload = await RegAsync(["unload", @"HKLM\" + HiveName], cancellationToken).ConfigureAwait(false);
                if (unload is null)
                {
                    break;
                }

                await Task.Delay(TimeSpan.FromSeconds(1), cancellationToken).ConfigureAwait(false);
            }

            if (unload is not null && error is null)
            {
                error = "the SYSTEM hive could not be unloaded: " + unload;
            }
        }

        return error;
    }

    public async Task<string?> CloseAsync(OfflineSession session, string vhdPath, CancellationToken cancellationToken)
    {
        if (session.WindowsRoot is not null)
        {
            const string Script = """
                $image = Get-DiskImage -ImagePath $in.path
                $disk = $image | Get-Disk
                foreach ($p in @(Get-Partition -DiskNumber $disk.Number)) {
                  if ($p.AccessPaths -contains ($in.mount.TrimEnd('\') + '\')) { Remove-PartitionAccessPath -DiskNumber $disk.Number -PartitionNumber $p.PartitionNumber -AccessPath $in.mount }
                }
                if (Test-Path -LiteralPath $in.mount) { Remove-Item -LiteralPath $in.mount -Force -ErrorAction SilentlyContinue }
                [ordered]@{ ok = $true }
                """;
            await _powerShell.RunAsync(Script, new { path = vhdPath, mount = session.WindowsRoot }, TimeSpan.FromMinutes(1), cancellationToken).ConfigureAwait(false);
        }

        string? detach = _disks.Detach(vhdPath);
        VirtualDiskStatus after = _disks.Query(vhdPath);
        return after.IsAttached ? "the baseline is still attached after detaching" + (detach is null ? string.Empty : ": " + detach) : null;
    }

    private async Task<string?> RegAsync(IReadOnlyList<string> arguments, CancellationToken cancellationToken)
    {
        ProcessResult result = await RunRegAsync(arguments, cancellationToken).ConfigureAwait(false);
        return result.Succeeded ? null : $"reg {arguments[0]} failed (exit {result.ExitCode}): {(result.StandardError + " " + result.StandardOutput).Trim()}";
    }

    private Task<ProcessResult> RunRegAsync(IReadOnlyList<string> arguments, CancellationToken cancellationToken) =>
        _runner.RunAsync(new ProcessRequest(Path.Combine(_platform.SystemDirectory, "reg.exe"), arguments, TimeSpan.FromSeconds(60)), cancellationToken);
}

/// <summary>Wires the real provisioning for <c>dmsfreeze vhdx</c>.</summary>
public static class VhdxProvisioning
{
    public static VhdxProvisioner CreateDefault()
    {
        var runner = new SystemProcessRunner();
        var registry = new WindowsRegistryAccess();
        var platform = new WindowsPlatform();
        var systemInfo = new WindowsSystemInfo(registry, runner, platform);
        var virtualDisks = new WindowsVirtualDiskService(runner, platform);
        var differencing = new FallbackDifferencingDiskService(virtualDisks, new DiskpartDifferencingDiskService(runner, platform));
        var host = new WindowsVhdxHost(runner, platform);
        var bcd = new BcdEditBootConfigurationStore(runner, platform);
        var directories = new WindowsStateDirectoryOps(runner, platform);
        var options = new VhdxOptions();
        var hostSecurity = new WindowsHostSecurity(runner, platform);
        var manager = new VhdxSessionManager(bcd, differencing, host, systemInfo, registry, platform, SystemClock.Instance,
            new VhdxStateLinks(directories, Path.Combine(platform.ProgramDataDirectory, "DMS", "Freeze"), Path.Combine(platform.ProgramDataDirectory, "DMS", "Agent", "state")), options, hostSecurity);
        return new VhdxProvisioner(bcd, differencing, virtualDisks, host, new WindowsProvisionHost(runner, platform),
            new WindowsOfflineImage(virtualDisks, runner, platform), directories, systemInfo, SystemClock.Instance, options, manager, hostSecurity);
    }
}
