using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Platform;

namespace Dms.Freeze.Core.Providers.Native;

/// <summary>Outcome of <see cref="SystemVolumePreparer.PrepareAsync"/>.</summary>
/// <param name="PagingTarget">The volume the paging file was moved to; <c>null</c> when paging was disabled (no unprotected volume to take it).</param>
public sealed record PreparationResult(bool Success, string? Error, bool Changed, string? PagingTarget, IReadOnlyList<ProviderStep> Steps);

/// <summary>
/// Prepares the system volume for native protection and reads whether the CURRENT session is ready (PHASE6_DESIGN.md section 8).
/// <para>
/// Preparation changes the CONFIGURATION (registry, power settings, tasks), so the facts it creates only hold after the next restart:
/// <see cref="ReadReadinessAsync"/> therefore reads what is in force in this session (the paging files Windows actually opened at boot, a
/// <c>hiberfil.sys</c> that exists, the fast startup value that was read at boot) and the engine refuses to freeze until they all read "off".
/// Every step looks first and changes only what is not already as wanted, so applying a configuration again touches nothing.
/// </para>
/// </summary>
public sealed class SystemVolumePreparer
{
    public const string MemoryManagementKey = @"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Memory Management";
    public const string CrashControlKey = @"HKLM\SYSTEM\CurrentControlSet\Control\CrashControl";
    public const string PowerControlKey = @"HKLM\SYSTEM\CurrentControlSet\Control\Power";
    public const string FastStartupKey = @"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Power";
    public const string FastStartupPolicyKey = @"HKLM\SOFTWARE\Policies\Microsoft\Windows\System";
    public const string SystemRestoreKey = @"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\SystemRestore";
    public const string SystemRestorePolicyKey = @"HKLM\SOFTWARE\Policies\Microsoft\Windows NT\SystemRestore";
    public const string SppClientsKey = @"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\SPP\Clients";
    public const string SppSystemRestoreClient = "{09F7EDC5-294E-4180-AF6A-FB0E6A0E9513}";
    public const string DefragTask = @"\Microsoft\Windows\Defrag\ScheduledDefrag";
    public const string DriverServiceKey = NativeProtectionProvider.DriverServiceKey;
    public const string AgentServiceKey = @"HKLM\SYSTEM\CurrentControlSet\Services\DMSAgent";
    public const string EngineServiceName = "DmsFreeze";

    /// <summary>The smallest free space a volume must have to take the paging file.</summary>
    public const long MinPagingVolumeFreeBytes = 4L * 1024 * 1024 * 1024;

    private readonly IRegistryAccess _registry;
    private readonly IProcessRunner _runner;
    private readonly IPlatform _platform;
    private readonly IPersistentAreaFiles _files;
    private readonly PowerShellRunner _powerShell;

    public SystemVolumePreparer(IRegistryAccess registry, IProcessRunner runner, IPlatform platform, IPersistentAreaFiles files)
    {
        _registry = registry;
        _runner = runner;
        _platform = platform;
        _files = files;
        _powerShell = new PowerShellRunner(runner, platform);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Readiness: the CURRENT session
    // ------------------------------------------------------------------------------------------------------------

    public async Task<SystemVolumeReadiness> ReadReadinessAsync(string volume, CancellationToken cancellationToken)
    {
        volume = volume.ToUpperInvariant();
        return new SystemVolumeReadiness(
            PagingFileInUse(volume),
            HibernationOn(volume),
            FastStartupOn(),
            SystemRestoreOn(volume),
            DedicatedDumpOn(volume),
            await DefragTaskEnabledAsync(cancellationToken).ConfigureAwait(false));
    }

    /// <summary>A paging file on the volume in THIS session: <c>ExistingPageFiles</c> (what the memory manager opened at boot) or a file that exists.</summary>
    private bool? PagingFileInUse(string volume)
    {
        if (_files.FileExists(volume + "\\pagefile.sys") || _files.FileExists(volume + "\\swapfile.sys"))
        {
            return true;
        }

        object? existing = _registry.GetValue(MemoryManagementKey, "ExistingPageFiles");
        if (existing is string[] list)
        {
            return list.Any(entry => DriveOf(entry) is { } drive && string.Equals(drive, volume, StringComparison.OrdinalIgnoreCase));
        }

        if (existing is string single)
        {
            return DriveOf(single) is { } one && string.Equals(one, volume, StringComparison.OrdinalIgnoreCase);
        }

        // Windows writes ExistingPageFiles at boot when a paging file exists; with no value and the key readable there is none.
        return _registry.KeyExists(MemoryManagementKey) ? false : null;
    }

    private bool? HibernationOn(string volume)
    {
        if (_files.FileExists(volume + "\\hiberfil.sys"))
        {
            return true;
        }

        int? enabled = _registry.GetDword(PowerControlKey, "HibernateEnabled");
        return enabled is null ? null : enabled != 0;
    }

    private bool? FastStartupOn()
    {
        if (_registry.GetDword(FastStartupPolicyKey, "HiberbootEnabled") == 1)
        {
            return true; // a Group Policy forces it on
        }

        int? value = _registry.GetDword(FastStartupKey, "HiberbootEnabled");
        return value is null ? null : value != 0;
    }

    private bool? SystemRestoreOn(string volume)
    {
        if (_registry.GetDword(SystemRestorePolicyKey, "DisableSR") == 1 || _registry.GetDword(SystemRestoreKey, "DisableSR") == 1)
        {
            return false;
        }

        // The System Protection client lists the drives it protects as "...:(C%3A)"; Disable-ComputerRestore removes the drive.
        string marker = "(" + Uri.EscapeDataString(volume) + ")";
        return _registry.GetValue(SppClientsKey, SppSystemRestoreClient) switch
        {
            string[] entries => entries.Any(e => e.Contains(marker, StringComparison.OrdinalIgnoreCase)),
            string entry => entry.Contains(marker, StringComparison.OrdinalIgnoreCase),
            _ => null,
        };
    }

    private bool? DedicatedDumpOn(string volume)
    {
        if (!_registry.KeyExists(CrashControlKey))
        {
            return null;
        }

        string? file = _registry.GetString(CrashControlKey, "DedicatedDumpFile");
        return file is { Length: > 0 } && DriveOf(ExpandSystemRoot(file)) is { } drive && string.Equals(drive, volume, StringComparison.OrdinalIgnoreCase);
    }

    private async Task<bool?> DefragTaskEnabledAsync(CancellationToken cancellationToken)
    {
        string schtasks = Path.Combine(_platform.SystemDirectory, "schtasks.exe");
        ProcessResult result = await _runner.RunAsync(
            new ProcessRequest(schtasks, ["/Query", "/TN", DefragTask, "/FO", "CSV", "/NH"], TimeSpan.FromSeconds(30)), CancellationToken.None).ConfigureAwait(false);
        if (!result.Started || result.TimedOut)
        {
            return null;
        }

        if (result.ExitCode != 0)
        {
            // schtasks exits 1 and says the file was not found when the task does not exist: a task that does not exist cannot run.
            string text = result.StandardOutput + " " + result.StandardError;
            return text.Contains("cannot find", StringComparison.OrdinalIgnoreCase) || text.Contains("does not exist", StringComparison.OrdinalIgnoreCase) ? false : null;
        }

        // "\Microsoft\Windows\Defrag\ScheduledDefrag","N/A","Disabled"
        string? line = result.StandardOutput.Split('\n').Select(l => l.Trim()).FirstOrDefault(l => l.Length > 0);
        if (line is null)
        {
            return null;
        }

        string[] fields = line.Split("\",\"", StringSplitOptions.None).Select(f => f.Trim('"')).ToArray();
        return fields.Length >= 3 ? !string.Equals(fields[2], "Disabled", StringComparison.OrdinalIgnoreCase) : null;
    }

    // ------------------------------------------------------------------------------------------------------------
    // Preparation: the next session
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// Applies every preparation step (thawed session only; the caller checks). <paramref name="protectedVolumes"/> are the volumes that will be
    /// frozen: none of them may take the paging file.
    /// </summary>
    public async Task<PreparationResult> PrepareAsync(string volume, IReadOnlyCollection<string> protectedVolumes, CancellationToken cancellationToken)
    {
        volume = volume.ToUpperInvariant();
        var steps = new List<ProviderStep>();
        bool changed = false;
        string? pagingTarget = null;

        try
        {
            // 1. Paging file: off the system volume, onto an unprotected volume when there is one, otherwise none.
            bool pagingOnVolume = PagingConfiguredOn(volume);
            if (pagingOnVolume)
            {
                pagingTarget = ChoosePagingVolume(volume, protectedVolumes);
                PowerShellResult manual = await _powerShell.RunAsync(
                    "Get-CimInstance Win32_ComputerSystem | Set-CimInstance -Property @{ AutomaticManagedPagefile = $false }; [ordered]@{ ok = $true }",
                    null, TimeSpan.FromMinutes(1), cancellationToken).ConfigureAwait(false);
                if (!manual.Ok)
                {
                    return Fail("The automatic paging file management could not be turned off: " + manual.Describe(), steps, changed);
                }

                string[] entries = pagingTarget is null ? [] : [pagingTarget + "\\pagefile.sys 0 0"];
                _registry.SetValue(MemoryManagementKey, "PagingFiles", entries, RegistryValueType.MultiString);
                if (PagingConfiguredOn(volume))
                {
                    return Fail($"The paging file is still configured on {volume} after the change.", steps, changed);
                }

                steps.Add(new ProviderStep("paging_file", true, pagingTarget is null ? $"paging disabled (no unprotected volume to take it)" : $"moved to {pagingTarget}"));
                changed = true;
            }

            // 2. Hibernation (hiberfil.sys).
            if (_registry.GetDword(PowerControlKey, "HibernateEnabled") != 0)
            {
                ProcessResult off = await RunAsync(Path.Combine(_platform.SystemDirectory, "powercfg.exe"), ["/h", "off"], cancellationToken).ConfigureAwait(false);
                if (!off.Succeeded)
                {
                    return Fail($"powercfg /h off failed (exit code {off.ExitCode}): {Tail(off)}", steps, changed);
                }

                if (_registry.GetDword(PowerControlKey, "HibernateEnabled") != 0)
                {
                    return Fail("Hibernation is still enabled after powercfg /h off.", steps, changed);
                }

                steps.Add(new ProviderStep("hibernation", true, "powercfg /h off"));
                changed = true;
            }

            // 3. Fast startup.
            if (_registry.GetDword(FastStartupKey, "HiberbootEnabled") != 0)
            {
                _registry.SetValue(FastStartupKey, "HiberbootEnabled", 0, RegistryValueType.DWord);
                if (_registry.GetDword(FastStartupKey, "HiberbootEnabled") != 0)
                {
                    return Fail("Fast startup could not be turned off.", steps, changed);
                }

                steps.Add(new ProviderStep("fast_startup", true, "HiberbootEnabled = 0"));
                changed = true;
            }

            // 4. System Restore for the volume.
            if (SystemRestoreOn(volume) != false)
            {
                PowerShellResult restore = await _powerShell.RunAsync(
                    "Disable-ComputerRestore -Drive $in.drive; [ordered]@{ ok = $true }", new { drive = volume + "\\" }, TimeSpan.FromMinutes(2), cancellationToken).ConfigureAwait(false);
                if (!restore.Ok)
                {
                    return Fail("System Restore could not be turned off for " + volume + ": " + restore.Describe(), steps, changed);
                }

                steps.Add(new ProviderStep("system_restore", true, $"Disable-ComputerRestore {volume}\\"));
                changed = true;
            }

            // 5. Scheduled defragmentation.
            if (await DefragTaskEnabledAsync(cancellationToken).ConfigureAwait(false) != false)
            {
                ProcessResult disable = await RunAsync(Path.Combine(_platform.SystemDirectory, "schtasks.exe"), ["/Change", "/TN", DefragTask, "/Disable"], cancellationToken).ConfigureAwait(false);
                if (!disable.Succeeded)
                {
                    return Fail($"The scheduled defragmentation could not be disabled (exit code {disable.ExitCode}): {Tail(disable)}", steps, changed);
                }

                steps.Add(new ProviderStep("defrag_task", true, "schtasks /Change /Disable"));
                changed = true;
            }

            // 6. No dedicated dump file on the volume.
            if (DedicatedDumpOn(volume) == true)
            {
                _registry.DeleteValue(CrashControlKey, "DedicatedDumpFile");
                if (DedicatedDumpOn(volume) == true)
                {
                    return Fail("The dedicated dump file setting could not be removed.", steps, changed);
                }

                steps.Add(new ProviderStep("dump_file", true, "DedicatedDumpFile removed"));
                changed = true;
            }

            // 7. The driver loads at boot.
            if (_registry.KeyExists(DriverServiceKey) && _registry.GetDword(DriverServiceKey, "Start") != 0)
            {
                _registry.SetValue(DriverServiceKey, "Start", 0, RegistryValueType.DWord);
                if (_registry.GetDword(DriverServiceKey, "Start") != 0)
                {
                    return Fail("The driver service Start value could not be set to 0 (boot).", steps, changed);
                }

                steps.Add(new ProviderStep("driver_boot_start", true, "Start = 0"));
                changed = true;
            }

            // 8. The agent service starts after the engine (the state space it writes to is attached by the engine).
            if (_registry.KeyExists(AgentServiceKey) && EnsureDependency(AgentServiceKey, EngineServiceName))
            {
                steps.Add(new ProviderStep("agent_dependency", true, $"DMSAgent depends on {EngineServiceName}"));
                changed = true;
            }

            return new PreparationResult(true, null, changed, pagingTarget, steps);
        }
        catch (Exception ex) when (ex is UnauthorizedAccessException or System.Security.SecurityException or IOException)
        {
            return Fail("The system volume could not be prepared (administrator rights are needed): " + ex.Message, steps, changed);
        }
    }

    /// <summary>Whether the CONFIGURED paging files include the volume (or the system managed <c>?:</c> entry, which means the system volume).</summary>
    public bool PagingConfiguredOn(string volume)
    {
        object? configured = _registry.GetValue(MemoryManagementKey, "PagingFiles");
        IEnumerable<string> entries = configured switch
        {
            string[] list => list,
            string single => [single],
            _ => [],
        };
        return entries.Any(entry => DriveOf(entry) is { } drive && string.Equals(drive, volume, StringComparison.OrdinalIgnoreCase));
    }

    /// <summary>The first fixed volume that is not protected, not the system volume, and has at least <see cref="MinPagingVolumeFreeBytes"/> free; else <c>null</c>.</summary>
    private string? ChoosePagingVolume(string systemVolume, IReadOnlyCollection<string> protectedVolumes)
    {
        foreach (string candidate in _files.ListFixedVolumes().OrderBy(v => v, StringComparer.Ordinal))
        {
            if (string.Equals(candidate, systemVolume, StringComparison.OrdinalIgnoreCase)
                || protectedVolumes.Contains(candidate, StringComparer.OrdinalIgnoreCase))
            {
                continue;
            }

            VolumeGeometry? geometry = _files.GetGeometry(candidate);
            if (geometry is { FreeBytes: var free } && free >= (ulong)MinPagingVolumeFreeBytes
                && string.Equals(geometry.FileSystem, "NTFS", StringComparison.OrdinalIgnoreCase))
            {
                return candidate;
            }
        }

        return null;
    }

    /// <summary>Adds <paramref name="dependency"/> to the service's <c>DependOnService</c> (keeping the others). <c>true</c> when it had to be added.</summary>
    private bool EnsureDependency(string serviceKey, string dependency)
    {
        string[] current = _registry.GetValue(serviceKey, "DependOnService") switch
        {
            string[] list => list,
            string single => [single],
            _ => [],
        };
        if (current.Contains(dependency, StringComparer.OrdinalIgnoreCase))
        {
            return false;
        }

        _registry.SetValue(serviceKey, "DependOnService", current.Append(dependency).ToArray(), RegistryValueType.MultiString);
        string[] after = _registry.GetValue(serviceKey, "DependOnService") as string[] ?? [];
        if (!after.Contains(dependency, StringComparer.OrdinalIgnoreCase))
        {
            throw new IOException($"the dependency on {dependency} did not read back");
        }

        return true;
    }

    /// <summary>Removes <paramref name="dependency"/> from the service's <c>DependOnService</c> (uninstall of native protection).</summary>
    public void RemoveDependency(string serviceKey, string dependency)
    {
        if (_registry.GetValue(serviceKey, "DependOnService") is string[] current && current.Contains(dependency, StringComparer.OrdinalIgnoreCase))
        {
            string[] kept = current.Where(d => !string.Equals(d, dependency, StringComparison.OrdinalIgnoreCase)).ToArray();
            if (kept.Length == 0)
            {
                _registry.DeleteValue(serviceKey, "DependOnService");
            }
            else
            {
                _registry.SetValue(serviceKey, "DependOnService", kept, RegistryValueType.MultiString);
            }
        }
    }

    private Task<ProcessResult> RunAsync(string file, IReadOnlyList<string> arguments, CancellationToken cancellationToken) =>
        _runner.RunAsync(new ProcessRequest(file, arguments, TimeSpan.FromMinutes(2)), cancellationToken);

    private static PreparationResult Fail(string message, List<ProviderStep> steps, bool changed) =>
        new(false, message, changed, null, steps);

    private static string Tail(ProcessResult result)
    {
        string flat = string.Join(' ', (result.StandardOutput + " " + result.StandardError + " " + result.StartError).Split(['\r', '\n'], StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries));
        return flat.Length <= 300 ? flat : flat[^300..];
    }

    private string ExpandSystemRoot(string path) =>
        path.Replace("%SystemRoot%", _platform.WindowsDirectory, StringComparison.OrdinalIgnoreCase)
            .Replace("%windir%", _platform.WindowsDirectory, StringComparison.OrdinalIgnoreCase);

    /// <summary>The drive letter of <c>D:\pagefile.sys 1024 2048</c>, <c>\??\D:\x</c>; the system drive for <c>?:</c>; else <c>null</c>.</summary>
    private string? DriveOf(string entry)
    {
        string text = entry.Trim();
        if (text.StartsWith(@"\??\", StringComparison.Ordinal))
        {
            text = text[4..];
        }

        if (text.Length >= 2 && text[1] == ':')
        {
            if (text[0] == '?')
            {
                return _platform.SystemDrive.ToUpperInvariant();
            }

            if (char.IsAsciiLetter(text[0]))
            {
                return char.ToUpperInvariant(text[0]) + ":";
            }
        }

        return null;
    }
}
