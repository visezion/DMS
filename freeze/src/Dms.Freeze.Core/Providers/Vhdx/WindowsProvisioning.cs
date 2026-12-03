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
            string key = await ControlSetKeyAsync(keyBelowControlSet, cancellationToken).ConfigureAwait(false);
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

    /// <summary>The loaded SYSTEM hive's current control set, below <paramref name="keyBelowControlSet"/> (call inside <see cref="WithSystemHiveAsync"/>).</summary>
    private async Task<string> ControlSetKeyAsync(string keyBelowControlSet, CancellationToken cancellationToken)
    {
        ProcessResult select = await RunRegAsync(["query", $@"HKLM\{HiveName}\Select", "/v", "Current"], cancellationToken).ConfigureAwait(false);
        Match match = Regex.Match(select.StandardOutput, @"Current\s+REG_DWORD\s+0x([0-9a-fA-F]+)");
        int controlSet = match.Success ? Convert.ToInt32(match.Groups[1].Value, 16) : 1;
        return $@"HKLM\{HiveName}\ControlSet{controlSet:D3}\{keyBelowControlSet}";
    }

    public async Task<(int? Value, string? Error)> ReadSystemDwordAsync(OfflineSession session, string keyBelowControlSet, string name, CancellationToken cancellationToken)
    {
        int? value = null;
        string? error = await WithSystemHiveAsync(session, async () =>
        {
            string key = await ControlSetKeyAsync(keyBelowControlSet, cancellationToken).ConfigureAwait(false);
            ProcessResult query = await RunRegAsync(["query", key, "/v", name], cancellationToken).ConfigureAwait(false);
            if (!query.Succeeded)
            {
                return null; // reg query exits 1 for a key or value that does not exist
            }

            value = ReadDword(query.StandardOutput, name);
            return value is null ? $"{name} exists but is not a DWORD ({query.StandardOutput.Trim()})" : null;
        }, cancellationToken).ConfigureAwait(false);
        return (error is null ? value : null, error);
    }

    public Task<string?> DeleteSystemValueAsync(OfflineSession session, string keyBelowControlSet, string name, CancellationToken cancellationToken) =>
        WithSystemHiveAsync(session, async () =>
        {
            string key = await ControlSetKeyAsync(keyBelowControlSet, cancellationToken).ConfigureAwait(false);
            if (!(await RunRegAsync(["query", key, "/v", name], cancellationToken).ConfigureAwait(false)).Succeeded)
            {
                return null; // already absent
            }

            if (await RegAsync(["delete", key, "/v", name, "/f"], cancellationToken).ConfigureAwait(false) is { } deleteError)
            {
                return deleteError;
            }

            return (await RunRegAsync(["query", key, "/v", name], cancellationToken).ConfigureAwait(false)).Succeeded ? $"{name} could not be removed (it is still there after reg delete)" : null;
        }, cancellationToken);

    /// <summary>The value of a REG_DWORD line of <c>reg query</c> output (<c>    name    REG_DWORD    0x1f</c>), or null.</summary>
    internal static int? ReadDword(string? output, string name)
    {
        Match m = Regex.Match(output ?? string.Empty, $@"^\s*{Regex.Escape(name)}\s+REG_DWORD\s+0x([0-9a-fA-F]+)\s*$", RegexOptions.IgnoreCase | RegexOptions.Multiline);
        return m.Success && int.TryParse(m.Groups[1].Value, System.Globalization.NumberStyles.HexNumber, System.Globalization.CultureInfo.InvariantCulture, out int v) ? v : null;
    }

    /// <summary>The drive letter the baseline's own Windows partition gets, and the one the host partition gets, in the protected Windows.</summary>
    internal const string BaselineLetter = "C:";
    internal const string HostLetter = "D:";

    public async Task<string?> SetMountedDevicesAsync(OfflineSession session, string hostVolumeRoot, CancellationToken cancellationToken)
    {
        // Both partitions are found by their access paths: the baseline by the folder it is mounted at, the host by its volume GUID path.
        const string Script = """
            $mount = $in.mount.TrimEnd('\') + '\'
            $hostRoot = $in.host_root.TrimEnd('\') + '\'
            $parts = @(Get-Partition)
            $vhd = $parts | Where-Object { $_.AccessPaths -contains $mount } | Select-Object -First 1
            $hp = $parts | Where-Object { $_.AccessPaths -contains $hostRoot } | Select-Object -First 1
            if (-not $vhd) { throw 'the baseline partition was not found' }
            if (-not $hp) { throw 'the host partition was not found' }
            [ordered]@{ ok = $true
              vhd = [string]$vhd.Guid; vhd_style = [string](Get-Disk -Number $vhd.DiskNumber).PartitionStyle
              host = [string]$hp.Guid; host_style = [string](Get-Disk -Number $hp.DiskNumber).PartitionStyle }
            """;
        PowerShellResult found = await _powerShell.RunAsync(Script, new { mount = session.WindowsRoot, host_root = hostVolumeRoot }, TimeSpan.FromMinutes(1), cancellationToken).ConfigureAwait(false);
        if (!found.Ok)
        {
            return "the partitions could not be identified: " + found.Describe();
        }

        System.Text.Json.JsonElement json = found.Json!.Value;
        string? Text(string name) => json.TryGetProperty(name, out System.Text.Json.JsonElement v) ? v.GetString() : null;
        if (!string.Equals(Text("vhd_style"), "GPT", StringComparison.OrdinalIgnoreCase) || !string.Equals(Text("host_style"), "GPT", StringComparison.OrdinalIgnoreCase))
        {
            return $"only GPT disks are supported (baseline {Text("vhd_style") ?? "?"}, host {Text("host_style") ?? "?"})";
        }

        if (!Guid.TryParse(Text("vhd"), out Guid baseline) || !Guid.TryParse(Text("host"), out Guid host))
        {
            return "the partition ids could not be read";
        }

        (string Name, string Data)[] wanted = [($@"\DosDevices\{BaselineLetter}", MountedDeviceValue(baseline)), ($@"\DosDevices\{HostLetter}", MountedDeviceValue(host))];
        return await WithSystemHiveAsync(session, async () =>
        {
            // MountedDevices is a top-level key of SYSTEM (not under a control set). Every old value goes; Windows adds the other volumes at boot.
            string key = $@"HKLM\{HiveName}\MountedDevices";
            if ((await RunRegAsync(["query", key], cancellationToken).ConfigureAwait(false)).Succeeded
                && await RegAsync(["delete", key, "/va", "/f"], cancellationToken).ConfigureAwait(false) is { } deleteError)
            {
                return deleteError;
            }

            foreach ((string name, string data) in wanted)
            {
                if (await RegAsync(["add", key, "/v", name, "/t", "REG_BINARY", "/d", data, "/f"], cancellationToken).ConfigureAwait(false) is { } addError)
                {
                    return addError;
                }
            }

            ProcessResult back = await RunRegAsync(["query", key], cancellationToken).ConfigureAwait(false);
            foreach ((string name, string data) in wanted)
            {
                if (!Regex.IsMatch(back.StandardOutput, $@"^\s*{Regex.Escape(name)}\s+REG_BINARY\s+{data}\s*$", RegexOptions.IgnoreCase | RegexOptions.Multiline))
                {
                    string printed = $"{back.StandardOutput} {back.StandardError}".Trim();
                    return $"{name} could not be read back after it was written (reg query exit {back.ExitCode}: {(printed.Length > 300 ? printed[..300] : printed)})";
                }
            }

            return null;
        }, cancellationToken).ConfigureAwait(false);
    }

    /// <summary>Explorer policy values that hide a drive (<c>NoDrives</c>) and refuse to open it from Explorer and file dialogs (<c>NoViewOnDrive</c>).</summary>
    internal static readonly string[] HideDriveValues = ["NoDrives", "NoViewOnDrive"];

    public Task<string?> HideHostDriveAsync(OfflineSession session, CancellationToken cancellationToken) =>
        WithHiveAsync(session, "SOFTWARE", HiveName + "SW", async () =>
        {
            // The host partition is D: in the protected Windows (SetMountedDevicesAsync). The system keeps the letter (engine, paging file); users stop
            // seeing it from the first frozen session on, instead of only after a thaw/refreeze cycle. Bits already set for other drives are kept.
            string key = $@"HKLM\{HiveName}SW\Microsoft\Windows\CurrentVersion\Policies\Explorer";
            int bit = 1 << (HostLetter[0] - 'A');
            foreach (string name in HideDriveValues)
            {
                int current = ReadDword((await RunRegAsync(["query", key, "/v", name], cancellationToken).ConfigureAwait(false)).StandardOutput, name) ?? 0;
                int wanted = current | bit;
                if (await RegAsync(["add", key, "/v", name, "/t", "REG_DWORD", "/d", wanted.ToString(System.Globalization.CultureInfo.InvariantCulture), "/f"], cancellationToken).ConfigureAwait(false) is { } addError)
                {
                    return addError;
                }

                ProcessResult back = await RunRegAsync(["query", key, "/v", name], cancellationToken).ConfigureAwait(false);
                if (ReadDword(back.StandardOutput, name) != wanted)
                {
                    return $"{name} could not be read back after it was written";
                }
            }

            return null;
        }, cancellationToken);

    /// <summary>The <c>MountedDevices</c> value of a GPT partition: the ASCII bytes <c>DMIO:ID:</c> followed by the partition GUID, as hex.</summary>
    internal static string MountedDeviceValue(Guid partition) =>
        Convert.ToHexString([.. System.Text.Encoding.ASCII.GetBytes("DMIO:ID:"), .. partition.ToByteArray()]);

    /// <summary>Loads the baseline's SYSTEM hive, runs <paramref name="body"/>, and unloads it again (retried: the handle can linger). Returns the first error.</summary>
    private Task<string?> WithSystemHiveAsync(OfflineSession session, Func<Task<string?>> body, CancellationToken cancellationToken) =>
        WithHiveAsync(session, "SYSTEM", HiveName, body, cancellationToken);

    /// <summary>Loads the baseline's <paramref name="hive"/> hive file as <c>HKLM\<paramref name="mountName"/></c>, runs <paramref name="body"/>, unloads it (retried).</summary>
    private async Task<string?> WithHiveAsync(OfflineSession session, string hive, string mountName, Func<Task<string?>> body, CancellationToken cancellationToken)
    {
        string hiveFile = Path.Combine(session.WindowsRoot!, "Windows", "System32", "config", hive);
        string? load = await RegAsync(["load", @"HKLM\" + mountName, hiveFile], cancellationToken).ConfigureAwait(false);
        if (load is not null)
        {
            return $"the {hive} hive could not be loaded: " + load;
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
                unload = await RegAsync(["unload", @"HKLM\" + mountName], cancellationToken).ConfigureAwait(false);
                if (unload is null)
                {
                    break;
                }

                await Task.Delay(TimeSpan.FromSeconds(1), cancellationToken).ConfigureAwait(false);
            }

            if (unload is not null && error is null)
            {
                error = $"the {hive} hive could not be unloaded: " + unload;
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
