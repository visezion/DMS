using System.Globalization;
using System.Text;
using System.Text.RegularExpressions;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Platform;
using Dms.Freeze.Core.Providers.Native;

namespace Dms.Freeze.Core.Providers.Vhdx.Install;

/// <summary>The real <see cref="IInstallHost"/>: PowerShell for the read-only facts, <c>System.IO</c> for the file operations. Never run by unit tests.</summary>
public sealed class WindowsInstallHost : IInstallHost
{
    private readonly PowerShellRunner _powerShell;

    public WindowsInstallHost(IProcessRunner runner, IPlatform platform) => _powerShell = new PowerShellRunner(runner, platform);

    public async Task<InstallFacts> ReadFactsAsync(string systemVolume, CancellationToken cancellationToken)
    {
        const string Script = """
            $pending = $false
            foreach ($k in 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Component Based Servicing\RebootPending', 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\WindowsUpdate\Auto Update\RebootRequired') {
              if (Test-Path -LiteralPath $k) { $pending = $true }
            }
            $letter = $in.letter.TrimEnd(':')
            $dynamic = $null
            $health = $null
            try {
              $p = Get-Partition -DriveLetter $letter -ErrorAction Stop
              $dynamic = $false
              $pd = Get-Disk -Number $p.DiskNumber | Get-PhysicalDisk -ErrorAction SilentlyContinue | Select-Object -First 1
              if ($null -ne $pd) { $health = [string]$pd.HealthStatus }
            } catch {
              # a dynamic volume has no partition object: confirm through the partition type before saying so
              try { if (@(Get-CimInstance -ClassName Win32_DiskPartition | Where-Object { $_.Type -like '*Logical Disk Manager*' }).Count -gt 0) { $dynamic = $true } } catch { }
            }
            $tpm = $null
            try { $tpm = [bool](Get-Tpm -ErrorAction Stop).TpmPresent } catch { }
            $pageMb = $null
            try { $pageMb = [int64]((Get-CimInstance -ClassName Win32_PageFileUsage | Measure-Object -Property AllocatedBaseSize -Sum).Sum) } catch { }
            # pagefile.sys, hiberfil.sys and swapfile.sys at the root of the system volume: the DISM capture excludes them, so they are not part of the baseline
            $sysFilesMb = 0
            foreach ($n in 'pagefile.sys', 'hiberfil.sys', 'swapfile.sys') {
              try { $sysFilesMb += [int64]((Get-Item -LiteralPath ($letter + ':' + [char]92 + $n) -Force -ErrorAction Stop).Length / 1MB) } catch { }
            }
            [ordered]@{ ok = $true; pending = $pending; dynamic = $dynamic; health = $health; tpm = $tpm; page_mb = $pageMb; system_files_mb = $sysFilesMb }
            """;
        PowerShellResult result = await _powerShell.RunAsync(Script, new { letter = systemVolume }, TimeSpan.FromSeconds(90), cancellationToken).ConfigureAwait(false);
        if (!result.Ok)
        {
            return new InstallFacts { Error = result.Describe() };
        }

        var json = result.Json!.Value;
        bool? Bool(string name) => json.TryGetProperty(name, out var v) && v.ValueKind is System.Text.Json.JsonValueKind.True or System.Text.Json.JsonValueKind.False ? v.GetBoolean() : null;
        return new InstallFacts
        {
            PendingReboot = Bool("pending"),
            DynamicDisk = Bool("dynamic"),
            TpmPresent = Bool("tpm"),
            DiskHealth = json.TryGetProperty("health", out var health) && health.ValueKind == System.Text.Json.JsonValueKind.String ? health.GetString() : null,
            PageFileMb = json.TryGetProperty("page_mb", out var page) && page.ValueKind == System.Text.Json.JsonValueKind.Number ? page.GetInt64() : null,
            SystemFilesMb = json.TryGetProperty("system_files_mb", out var sysFiles) && sysFiles.ValueKind == System.Text.Json.JsonValueKind.Number ? sysFiles.GetInt64() : null,
        };
    }

    public bool DirectoryExists(string path) => Directory.Exists(path);

    public string? CreateDirectory(string path)
    {
        try
        {
            Directory.CreateDirectory(path);
            return null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return $"{path} could not be created: {ex.Message}";
        }
    }

    public string? DeleteDirectoryIfEmpty(string path)
    {
        try
        {
            // Never walk through a link: a directory link (the shadow copy) is removed as the link it is, never followed.
            if (!Directory.Exists(path))
            {
                return null;
            }

            var info = new DirectoryInfo(path);
            if (info.Attributes.HasFlag(FileAttributes.ReparsePoint))
            {
                info.Delete(false);
                return null;
            }

            if (!Directory.EnumerateFileSystemEntries(path).Any())
            {
                Directory.Delete(path, false);
                return null;
            }

            return $"{path} is not empty and was left in place";
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return $"{path} could not be removed: {ex.Message}";
        }
    }

    public bool FileExists(string path) => File.Exists(path);

    public string? CopyFile(string source, string target)
    {
        try
        {
            Directory.CreateDirectory(Path.GetDirectoryName(target)!);
            File.Copy(source, target, overwrite: true);
            return null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return ex.Message;
        }
    }
}

/// <summary>
/// The real <see cref="IShadowCopyService"/>: WMI <c>Win32_ShadowCopy.Create</c> (works on client Windows, unlike <c>vssadmin create shadow</c>), the snapshot's device
/// object exposed through a directory symbolic link. The snapshot is crash consistent (no application writers are asked to quiesce). Never run by unit tests.
/// </summary>
public sealed class WindowsShadowCopyService : IShadowCopyService
{
    private readonly PowerShellRunner _powerShell;

    public WindowsShadowCopyService(IProcessRunner runner, IPlatform platform) => _powerShell = new PowerShellRunner(runner, platform);

    public async Task<(ShadowCopy? Copy, string? Error)> CreateAsync(string volume, string linkPath, CancellationToken cancellationToken)
    {
        const string Script = """
            $r = Invoke-CimMethod -ClassName Win32_ShadowCopy -MethodName Create -Arguments @{ Volume = $in.volume; Context = 'ClientAccessible' }
            if ($r.ReturnValue -ne 0) { throw "Win32_ShadowCopy.Create returned $($r.ReturnValue)" }
            $sc = Get-CimInstance -ClassName Win32_ShadowCopy | Where-Object { $_.ID -eq $r.ShadowID } | Select-Object -First 1
            if ($null -eq $sc -or -not $sc.DeviceObject) { throw 'the shadow copy was created but its device path could not be read' }
            [ordered]@{ ok = $true; id = [string]$r.ShadowID; device = [string]$sc.DeviceObject }
            """;
        PowerShellResult result = await _powerShell.RunAsync(Script, new { volume }, TimeSpan.FromMinutes(5), cancellationToken).ConfigureAwait(false);
        if (!result.Ok)
        {
            return (null, result.Describe());
        }

        string id = result.Json!.Value.GetProperty("id").GetString()!;
        string device = result.Json!.Value.GetProperty("device").GetString()!.TrimEnd('\\') + "\\";
        try
        {
            if (Directory.Exists(linkPath))
            {
                Directory.Delete(linkPath, false);
            }

            Directory.CreateSymbolicLink(linkPath, device);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            await DeleteAsync(id, null, CancellationToken.None).ConfigureAwait(false);
            return (null, $"the snapshot could not be exposed at {linkPath}: {ex.Message}");
        }

        return (new ShadowCopy(id, device, linkPath), null);
    }

    public async Task<string?> DeleteAsync(string shadowId, string? linkPath, CancellationToken cancellationToken)
    {
        string? device = null;
        if (linkPath is not null)
        {
            try
            {
                var info = new DirectoryInfo(linkPath);
                if (info.Exists && info.Attributes.HasFlag(FileAttributes.ReparsePoint))
                {
                    device = info.LinkTarget?.TrimEnd('\\');
                    info.Delete(false); // only the link, never what it points to
                }
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                return $"the snapshot link {linkPath} could not be removed: {ex.Message}";
            }
        }

        if (shadowId.Length == 0 && device is null)
        {
            return null; // nothing recorded and no link: no snapshot of ours is known
        }

        const string Script = """
            $found = @(Get-CimInstance -ClassName Win32_ShadowCopy | Where-Object { ($in.id -and $_.ID -eq $in.id) -or ((-not $in.id) -and $in.device -and $_.DeviceObject.TrimEnd('\') -eq $in.device) })
            foreach ($s in $found) { Remove-CimInstance -InputObject $s }
            [ordered]@{ ok = $true; removed = $found.Count }
            """;
        PowerShellResult result = await _powerShell.RunAsync(Script, new { id = shadowId, device }, TimeSpan.FromMinutes(2), cancellationToken).ConfigureAwait(false);
        return result.Ok ? null : result.Describe();
    }
}

/// <summary>The real <see cref="IImagingService"/> over <c>dism.exe</c>. Never run by unit tests.</summary>
public sealed class DismImagingService : IImagingService
{
    private static readonly TimeSpan LongTimeout = TimeSpan.FromHours(6);
    private static readonly Regex Percent = new(@"(?<p>\d{1,3}(?:[.,]\d+)?)\s*%", RegexOptions.Compiled | RegexOptions.CultureInvariant);

    /// <summary>The DISM capture exclusions. <c>native-install</c> is the agent's running install-job record: carried into the protected Windows it would look like an unfinished job there.</summary>
    public const string ExclusionList = "[ExclusionList]\r\n\\DMSNative\r\n\\DMSRecovery\r\n\\ProgramData\\DMS\\Agent\\state\\native-install\r\n\\pagefile.sys\r\n\\hiberfil.sys\r\n\\swapfile.sys\r\n\\System Volume Information\r\n\\$Recycle.Bin\r\n\r\n[CompressionExclusionList]\r\n*.mp3\r\n*.zip\r\n*.cab\r\n";

    private readonly IProcessRunner _runner;
    private readonly IPlatform _platform;

    public DismImagingService(IProcessRunner runner, IPlatform platform)
    {
        _runner = runner;
        _platform = platform;
    }

    private string Dism => Path.Combine(_platform.SystemDirectory, "dism.exe");

    public async Task<string?> CaptureAsync(string sourceDirectory, string wimPath, string imageName, Action<int> percent, CancellationToken cancellationToken)
    {
        string ini = Path.ChangeExtension(wimPath, ".ini");
        try
        {
            Directory.CreateDirectory(Path.GetDirectoryName(wimPath)!);
            if (File.Exists(wimPath))
            {
                File.Delete(wimPath);
            }

            await File.WriteAllTextAsync(ini, ExclusionList, Encoding.ASCII, cancellationToken).ConfigureAwait(false);
            return await RunDismAsync(
                [ "/Capture-Image", "/ImageFile:" + wimPath, "/CaptureDir:" + sourceDirectory.TrimEnd('\\') + "\\", "/Name:" + imageName.Replace(' ', '-'), "/Compress:fast", "/ConfigFile:" + ini, "/CheckIntegrity" ],
                percent, cancellationToken).ConfigureAwait(false);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return ex.Message;
        }
        finally
        {
            try
            {
                File.Delete(ini);
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                // best effort: the file is a few lines
            }
        }
    }

    public Task<string?> ApplyAsync(string wimPath, int index, string targetDirectory, Action<int> percent, CancellationToken cancellationToken) =>
        RunDismAsync(["/Apply-Image", "/ImageFile:" + wimPath, "/Index:" + index.ToString(CultureInfo.InvariantCulture), "/ApplyDir:" + targetDirectory.TrimEnd('\\') + "\\"], percent, cancellationToken);

    public async Task<(IReadOnlyList<WimImageInfo>? Images, string? Error)> GetInfoAsync(string wimPath, CancellationToken cancellationToken)
    {
        ProcessResult result = await _runner.RunAsync(new ProcessRequest(Dism, ["/Get-WimInfo", "/WimFile:" + wimPath], TimeSpan.FromMinutes(5)), cancellationToken).ConfigureAwait(false);
        if (!result.Succeeded)
        {
            return (null, Describe(result));
        }

        var images = new List<WimImageInfo>();
        foreach (Match block in Regex.Matches(result.StandardOutput, @"Index\s*:\s*(?<i>\d+)\s*[\r\n]+\s*Name\s*:\s*(?<n>[^\r\n]*)[\r\n]+(?:.*[\r\n]+)*?\s*Size\s*:\s*(?<s>[\d.,]+)\s*bytes", RegexOptions.CultureInvariant))
        {
            long size = long.TryParse(block.Groups["s"].Value.Replace(",", string.Empty).Replace(".", string.Empty), NumberStyles.None, CultureInfo.InvariantCulture, out long parsed) ? parsed : 0;
            images.Add(new WimImageInfo(int.Parse(block.Groups["i"].Value, CultureInfo.InvariantCulture), block.Groups["n"].Value.Trim(), size));
        }

        return images.Count == 0 ? (null, "dism listed no images (unexpected output)") : (images, null);
    }

    private async Task<string?> RunDismAsync(IReadOnlyList<string> arguments, Action<int> percent, CancellationToken cancellationToken)
    {
        var request = new ProcessRequest(Dism, arguments, LongTimeout)
        {
            OnOutput = line =>
            {
                Match match = Percent.Match(line);
                if (match.Success && double.TryParse(match.Groups["p"].Value.Replace(',', '.'), NumberStyles.Float, CultureInfo.InvariantCulture, out double value))
                {
                    percent((int)Math.Clamp(Math.Floor(value), 0, 100));
                }
            },
        };
        ProcessResult result = await _runner.RunAsync(request, cancellationToken).ConfigureAwait(false);
        return result.Succeeded ? null : Describe(result);
    }

    private static string Describe(ProcessResult result)
    {
        if (!result.Started)
        {
            return "dism.exe could not be started: " + result.StartError;
        }

        if (result.TimedOut)
        {
            return "dism.exe timed out";
        }

        string tail = string.Join(" | ", result.StandardOutput.Split(['\r', '\n'], StringSplitOptions.RemoveEmptyEntries).TakeLast(4));
        return $"dism.exe exit {result.ExitCode}: {(tail.Length > 400 ? tail[^400..] : tail)}";
    }
}

/// <summary>The real <see cref="IVhdxBuilder"/>. Never run by unit tests.</summary>
public sealed class WindowsVhdxBuilder : IVhdxBuilder
{
    private readonly IVirtualDiskService _disks;
    private readonly IProcessRunner _runner;
    private readonly IPlatform _platform;
    private readonly PowerShellRunner _powerShell;

    public WindowsVhdxBuilder(IVirtualDiskService disks, IProcessRunner runner, IPlatform platform)
    {
        _disks = disks;
        _runner = runner;
        _platform = platform;
        _powerShell = new PowerShellRunner(runner, platform);
    }

    public async Task<BuilderMount> CreateAndMountAsync(string vhdxPath, long sizeBytes, bool fixedSize, string mountFolder, CancellationToken cancellationToken)
    {
        if (File.Exists(vhdxPath))
        {
            return new BuilderMount(null, $"{vhdxPath} already exists");
        }

        string? create = fixedSize ? _disks.CreateFixed(vhdxPath, sizeBytes) : await CreateDynamicAsync(vhdxPath, sizeBytes, cancellationToken).ConfigureAwait(false);
        if (create is not null)
        {
            return new BuilderMount(null, create);
        }

        VirtualDiskStatus attached = _disks.Attach(vhdxPath);
        if (!attached.IsAttached)
        {
            return new BuilderMount(null, "the new disk could not be attached: " + attached.Detail);
        }

        if (await _disks.FormatNewAsync(vhdxPath, "DMS Baseline", cancellationToken).ConfigureAwait(false) is { } format)
        {
            return new BuilderMount(null, format);
        }

        if (await _disks.MountAsync(vhdxPath, new MountSpec(null, mountFolder), cancellationToken).ConfigureAwait(false) is { } mount)
        {
            return new BuilderMount(null, mount);
        }

        return new BuilderMount(mountFolder, null);
    }

    private async Task<string?> CreateDynamicAsync(string vhdxPath, long sizeBytes, CancellationToken cancellationToken)
    {
        if (vhdxPath.Contains('"') || vhdxPath.Contains('\n'))
        {
            return "a path with a quote or a line break cannot be passed to diskpart";
        }

        long megabytes = Math.Max(1, sizeBytes / (1024 * 1024));
        var request = new ProcessRequest(Path.Combine(_platform.SystemDirectory, "diskpart.exe"), Array.Empty<string>(), TimeSpan.FromMinutes(5))
        {
            StandardInput = $"create vdisk file=\"{vhdxPath}\" maximum={megabytes.ToString(CultureInfo.InvariantCulture)} type=expandable\r\nexit\r\n",
        };
        ProcessResult result = await _runner.RunAsync(request, cancellationToken).ConfigureAwait(false);
        if (!result.Started || result.TimedOut || result.ExitCode != 0 || !File.Exists(vhdxPath))
        {
            string text = (result.StandardOutput + " " + result.StandardError + " " + result.StartError).Trim();
            return $"diskpart could not create {vhdxPath} (exit {result.ExitCode}): {(text.Length > 300 ? text[..300] : text)}";
        }

        return null;
    }

    public async Task<string?> UnmountAsync(string vhdxPath, string mountFolder, CancellationToken cancellationToken)
    {
        if (!File.Exists(vhdxPath))
        {
            return null;
        }

        VirtualDiskStatus state = _disks.Query(vhdxPath);
        if (state.State == VirtualDiskAttachState.NotAttached)
        {
            return null;
        }

        const string Script = """
            $image = Get-DiskImage -ImagePath $in.path
            if ($image.Attached) {
              $disk = $image | Get-Disk
              foreach ($p in @(Get-Partition -DiskNumber $disk.Number)) {
                if ($p.AccessPaths -contains ($in.mount.TrimEnd('\') + '\')) { Remove-PartitionAccessPath -DiskNumber $disk.Number -PartitionNumber $p.PartitionNumber -AccessPath $in.mount }
              }
            }
            [ordered]@{ ok = $true }
            """;
        await _powerShell.RunAsync(Script, new { path = vhdxPath, mount = mountFolder }, TimeSpan.FromMinutes(1), cancellationToken).ConfigureAwait(false);
        string? detach = _disks.Detach(vhdxPath);
        VirtualDiskStatus after = _disks.Query(vhdxPath);
        return after.IsAttached ? "the disk is still attached after detaching" + (detach is null ? string.Empty : ": " + detach) : null;
    }
}

/// <summary>The real <see cref="IServiceOsHost"/>: <c>schtasks.exe</c>, <c>sc.exe</c> with a registry read-back, <c>shutdown.exe</c>. Never run by unit tests.</summary>
public sealed class WindowsServiceOsHost : IServiceOsHost
{
    public const string TaskName = "DMS Native Service OS Helper";

    private readonly IProcessRunner _runner;
    private readonly IPlatform _platform;
    private readonly IRegistryAccess _registry;

    public WindowsServiceOsHost(IProcessRunner runner, IPlatform platform, IRegistryAccess registry)
    {
        _runner = runner;
        _platform = platform;
        _registry = registry;
    }

    private Task<ProcessResult> RunAsync(string exe, IReadOnlyList<string> arguments, CancellationToken cancellationToken) =>
        _runner.RunAsync(new ProcessRequest(Path.Combine(_platform.SystemDirectory, exe), arguments, TimeSpan.FromSeconds(60)), cancellationToken);

    private static string Describe(string what, ProcessResult result) =>
        !result.Started ? $"{what} could not be started: {result.StartError}" : result.TimedOut ? $"{what} timed out" : $"{what} failed (exit {result.ExitCode}): {(result.StandardError + " " + result.StandardOutput).Trim()}";

    public async Task<string?> InstallHelperTaskAsync(string consolePath, CancellationToken cancellationToken)
    {
        if (consolePath.Contains('"') || !File.Exists(consolePath))
        {
            return $"{consolePath} does not exist (the helper runs the console from there)";
        }

        ProcessResult create = await RunAsync("schtasks.exe",
            ["/Create", "/TN", TaskName, "/TR", $"\"{consolePath}\" vhdx service-op", "/SC", "ONSTART", "/RU", "SYSTEM", "/RL", "HIGHEST", "/F"], cancellationToken).ConfigureAwait(false);
        if (!create.Succeeded)
        {
            return Describe("schtasks /Create", create);
        }

        ProcessResult query = await RunAsync("schtasks.exe", ["/Query", "/TN", TaskName], cancellationToken).ConfigureAwait(false);
        return query.Succeeded ? null : "the helper task was created but could not be read back: " + Describe("schtasks /Query", query);
    }

    public async Task<string?> RemoveHelperTaskAsync(CancellationToken cancellationToken)
    {
        ProcessResult query = await RunAsync("schtasks.exe", ["/Query", "/TN", TaskName], cancellationToken).ConfigureAwait(false);
        if (!query.Succeeded)
        {
            return null; // not there
        }

        ProcessResult delete = await RunAsync("schtasks.exe", ["/Delete", "/TN", TaskName, "/F"], cancellationToken).ConfigureAwait(false);
        return delete.Succeeded ? null : Describe("schtasks /Delete", delete);
    }

    public Task<string?> GetServiceStartAsync(string serviceName, CancellationToken cancellationToken)
    {
        string key = $@"HKLM\SYSTEM\CurrentControlSet\Services\{serviceName}";
        if (!_registry.KeyExists(key))
        {
            return Task.FromResult<string?>(null);
        }

        return Task.FromResult<string?>(_registry.GetDword(key, "Start") switch { 2 => "auto", 3 => "manual", 4 => "disabled", _ => "other" });
    }

    public async Task<string?> SetServiceEnabledAsync(string serviceName, bool enabled, CancellationToken cancellationToken)
    {
        if (await GetServiceStartAsync(serviceName, cancellationToken).ConfigureAwait(false) is null)
        {
            return null; // the service is not installed: nothing to keep apart
        }

        ProcessResult config = await RunAsync("sc.exe", ["config", serviceName, "start=", enabled ? "auto" : "disabled"], cancellationToken).ConfigureAwait(false);
        if (!config.Succeeded)
        {
            return Describe("sc config", config);
        }

        string? now = await GetServiceStartAsync(serviceName, cancellationToken).ConfigureAwait(false);
        string wanted = enabled ? "auto" : "disabled";
        return now == wanted ? null : $"the start type of {serviceName} reads {now ?? "missing"} after the change (wanted {wanted})";
    }

    public async Task<string?> RestartAsync(int delaySeconds, string message, CancellationToken cancellationToken)
    {
        ProcessResult result = await RunAsync("shutdown.exe",
            ["/r", "/t", Math.Clamp(delaySeconds, 0, 3600).ToString(CultureInfo.InvariantCulture), "/c", message, "/d", "p:4:1"], cancellationToken).ConfigureAwait(false);
        return result.Succeeded ? null : Describe("shutdown", result);
    }
}

/// <summary>The wiring of <c>dmsfreeze vhdx preflight|convert|build-baseline|uninstall|service-op</c> for the real machine.</summary>
public sealed class NativeInstallation
{
    public required NativeInstaller Installer { get; init; }

    public required ServiceOsHelper Helper { get; init; }

    /// <summary>Takes the machine-wide installation lock (a named semaphore, so that the agent resuming an install after its own restart never runs a second console beside one that is still going). <c>null</c> result: another installation holds it. The default instance has it; tests leave it <c>null</c>.</summary>
    public Func<IDisposable?>? InstallLock { get; init; }

    private sealed class SemaphoreLock(Semaphore semaphore) : IDisposable
    {
        public void Dispose()
        {
            semaphore.Release();
            semaphore.Dispose();
        }
    }

    private static IDisposable? AcquireNamedLock()
    {
        var semaphore = new Semaphore(1, 1, @"Global\DmsFreezeNativeInstall");
        if (semaphore.WaitOne(0))
        {
            return new SemaphoreLock(semaphore);
        }

        semaphore.Dispose();
        return null;
    }

    public static NativeInstallation CreateDefault(VhdxOptions? vhdxOptions = null)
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
        VhdxOptions options = vhdxOptions ?? new VhdxOptions();
        var hostSecurity = new WindowsHostSecurity(runner, platform);
        var manager = new VhdxSessionManager(bcd, differencing, host, systemInfo, registry, platform, SystemClock.Instance,
            new VhdxStateLinks(directories, Path.Combine(platform.ProgramDataDirectory, "DMS", "Freeze"), Path.Combine(platform.ProgramDataDirectory, "DMS", "Agent", "state")), options, hostSecurity);
        var offline = new WindowsOfflineImage(virtualDisks, runner, platform);
        var provisioner = new VhdxProvisioner(bcd, differencing, virtualDisks, host, new WindowsProvisionHost(runner, platform), offline, directories, systemInfo, SystemClock.Instance, options, manager, hostSecurity);
        var installHost = new WindowsInstallHost(runner, platform);
        var serviceOs = new WindowsServiceOsHost(runner, platform, registry);
        var installer = new NativeInstaller(
            new NativePreflight(systemInfo, platform, installHost, host, options), provisioner, host, installHost, new WindowsShadowCopyService(runner, platform),
            new DismImagingService(runner, platform), new WindowsVhdxBuilder(virtualDisks, runner, platform), offline, serviceOs, systemInfo, platform, SystemClock.Instance, hostSecurity);
        return new NativeInstallation { Installer = installer, Helper = new ServiceOsHelper(host, provisioner, serviceOs, systemInfo, SystemClock.Instance), InstallLock = AcquireNamedLock };
    }
}
