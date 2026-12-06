using System.Text.Json;
using System.Text.RegularExpressions;
using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Providers.Native;

public sealed partial class NativeProtectionProvider
{
    /// <summary>The version of the driver that is installed (the running one, else the last one recorded), as text such as <c>0.3.2-phase6</c>.</summary>
    public const string DriverVersionInstalledValue = "DriverVersionInstalled";

    /// <summary>The bundled version the engine staged with pnputil; it is loaded at the next restart.</summary>
    public const string DriverVersionStagedValue = "DriverVersionStaged";

    private string? _runningDriverVersion;
    private (string? Version, uint Protocol)? _bundledManifest;

    /// <summary>Bundled package facts, from <c>driver.json</c> next to the engine: version and protocol (null when there is no package or manifest).</summary>
    private (string? Version, uint Protocol)? ReadBundledManifest()
    {
        if (_bundledManifest is not null)
        {
            return _bundledManifest;
        }

        string? directory = ResolvePackageDirectory();
        if (_persistence is null || directory is null || !PackageBundled(directory))
        {
            return null;
        }

        try
        {
            byte[]? manifest = _persistence.Files.ReadAll(Path.Combine(directory, "driver.json"));
            if (manifest is null)
            {
                return null;
            }

            using JsonDocument document = JsonDocument.Parse(manifest);
            JsonElement root = document.RootElement;
            string? version = root.TryGetProperty("version", out JsonElement v) && v.ValueKind == JsonValueKind.String ? v.GetString() : null;
            uint protocol = root.TryGetProperty("protocol_version", out JsonElement p) && p.TryGetUInt32(out uint value) ? value : NativeDriverProtocol.MinProtocolVersion;
            _bundledManifest = (version, protocol);
            return _bundledManifest;
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    /// <summary>The numeric <c>major.minor.patch</c> of a driver version string; the suffix (<c>-phase6</c>) is ignored.</summary>
    public static Version? ParseDriverVersion(string? text)
    {
        Match match = Regex.Match(text ?? string.Empty, @"^\s*(\d+)\.(\d+)\.(\d+)", RegexOptions.CultureInvariant);
        return match.Success ? new Version(int.Parse(match.Groups[1].Value), int.Parse(match.Groups[2].Value), int.Parse(match.Groups[3].Value)) : null;
    }

    private string? InstalledDriverVersion() => _runningDriverVersion ?? _registry.GetString(EngineSettingsKey, DriverVersionInstalledValue);

    /// <summary>What the report says about driver versions: installed, bundled, staged, and whether an update is waiting.</summary>
    private sealed record DriverUpdateView(string? Installed, string? Bundled, bool Staged, bool Newer);

    private DriverUpdateView DriverUpdate()
    {
        string? installed = InstalledDriverVersion();
        string? bundled = ReadBundledManifest()?.Version;
        Version? i = ParseDriverVersion(installed);
        Version? b = ParseDriverVersion(bundled);
        bool newer = i is not null && b is not null && b > i; // never a downgrade, never a guess when a version is unknown
        string? staged = _registry.GetString(EngineSettingsKey, DriverVersionStagedValue);
        bool isStaged = newer && ParseDriverVersion(staged) is { } s && b is not null && s >= b;
        return new DriverUpdateView(installed, bundled, isStaged, newer);
    }

    private void AddDriverUpdateDetails(Dictionary<string, object?> details)
    {
        DriverUpdateView view = DriverUpdate();
        details["driver_version_installed"] = view.Installed;
        details["driver_version_bundled"] = view.Bundled;
        details["driver_update_pending"] = view.Newer && !view.Staged;
        if (view.Staged)
        {
            details["driver_update"] = new Dictionary<string, object?> { ["installed"] = view.Installed, ["bundled"] = view.Bundled, ["staged"] = true };
        }
    }

    /// <summary>Report problems for the driver update: a warning while it waits for a thaw.</summary>
    private IEnumerable<ProviderProblem> DriverUpdateProblems(IReadOnlyList<NativeVolumeStatus> driverVolumes)
    {
        DriverUpdateView view = DriverUpdate();
        bool systemFrozen = driverVolumes.Any(v => v.IsSystemVolume && v.State == (uint)NativeVolumeState.Protected);
        if (view.Newer && !view.Staged && systemFrozen)
        {
            yield return new ProviderProblem(ErrorCodes.DriverUpdatePending,
                $"The bundled driver {view.Bundled} is newer than the installed {view.Installed}, but the system volume is frozen: thaw the system volume to update the driver "
                + "(the driver store and service changes of a frozen volume would be reverted at the restart).", false);
        }
    }

    /// <summary>True when a staged driver update waits for a restart (the running driver is older than the staged one).</summary>
    private bool DriverUpdateAwaitsRestart()
    {
        Version? staged = ParseDriverVersion(_registry.GetString(EngineSettingsKey, DriverVersionStagedValue));
        Version? running = ParseDriverVersion(InstalledDriverVersion());
        return staged is not null && running is not null && staged > running;
    }

    /// <summary>
    /// Stages the bundled driver with <c>pnputil /add-driver &lt;inf&gt; /install</c> when it is newer than the installed one (<c>driver_update_pending</c> otherwise).
    /// Never a downgrade; never while the system volume is frozen (the driver store and the service key are on it and the change would be reverted); never a
    /// bundled driver whose protocol is lower than the layouts in use or than the installed driver's (it could not read them). The result is a restart requirement
    /// and <c>details.driver_update</c>. Failures are recorded as steps and never block the request that triggered the check.
    /// </summary>
    private async Task TryUpdateDriverAsync(List<ProviderStep>? steps, CancellationToken cancellationToken)
    {
        if (_runner is null || _persistence is null || !_platform.IsWindows || !CheckInstalled().Installed)
        {
            return;
        }

        DriverUpdateView view = DriverUpdate();
        if (!view.Newer || view.Staged)
        {
            return;
        }

        (string? bundledVersion, uint bundledProtocol) = ReadBundledManifest() ?? (null, 0);
        DriverCaps? caps = CachedCaps();
        uint needed = Math.Max(LayoutIds().Count > 0 ? NativeDriverProtocol.ProtocolVersion : 0, caps?.Protocol ?? 0);
        if (bundledProtocol < needed)
        {
            steps?.Add(new ProviderStep("driver_update_refused", false,
                $"bundled driver {bundledVersion} speaks protocol {bundledProtocol}, lower than the {needed} the installed driver and the layouts in use need"));
            return;
        }

        string? systemId = _devices.ResolveInstanceId(_platform.SystemDrive).InstanceId;
        if (systemId is not null && await InUseAsync(systemId, cancellationToken).ConfigureAwait(false))
        {
            steps?.Add(new ProviderStep("driver_update_pending", true, "thaw the system volume to update the driver"));
            return;
        }

        if (ReadTestSigning() == false)
        {
            steps?.Add(new ProviderStep("driver_update_pending", false, "the bundled driver is test-signed and this computer is not started with test signing"));
            return;
        }

        string? directory = ResolvePackageDirectory();
        if (directory is null)
        {
            return;
        }

        ProcessResult result = await _runner.RunAsync(
            new ProcessRequest(Path.Combine(_platform.SystemDirectory, "pnputil.exe"), ["/add-driver", Path.Combine(directory, DriverInfName), "/install"], TimeSpan.FromMinutes(2)),
            cancellationToken).ConfigureAwait(false);
        bool staged = result.Started && !result.TimedOut && result.ExitCode is 0 or 3010;
        steps?.Add(new ProviderStep("driver_update", staged, staged
            ? $"staged {bundledVersion} over {view.Installed}; it loads at the next restart"
            : $"pnputil failed (exit code {result.ExitCode}): {Tail(result.StandardOutput + " " + result.StandardError + " " + result.StartError)}"));
        if (staged && bundledVersion is not null)
        {
            try
            {
                _registry.SetValue(EngineSettingsKey, DriverVersionStagedValue, bundledVersion, RegistryValueType.String);
            }
            catch (Exception ex) when (ex is UnauthorizedAccessException or System.Security.SecurityException or IOException)
            {
                steps?.Add(new ProviderStep("driver_update_record", false, ex.Message));
            }
        }
    }

    /// <summary>Remembers the installed version in the registry and forgets a staged one that is now running. Engine paths only.</summary>
    private void PersistInstalledDriverVersion()
    {
        if (_runningDriverVersion is null)
        {
            return;
        }

        try
        {
            if (_registry.GetString(EngineSettingsKey, DriverVersionInstalledValue) != _runningDriverVersion)
            {
                _registry.SetValue(EngineSettingsKey, DriverVersionInstalledValue, _runningDriverVersion, RegistryValueType.String);
            }

            Version? staged = ParseDriverVersion(_registry.GetString(EngineSettingsKey, DriverVersionStagedValue));
            if (staged is not null && ParseDriverVersion(_runningDriverVersion) is { } running && running >= staged)
            {
                _registry.DeleteValue(EngineSettingsKey, DriverVersionStagedValue);
            }
        }
        catch (Exception ex) when (ex is UnauthorizedAccessException or System.Security.SecurityException or IOException)
        {
            // Cached again at the next start.
        }
    }
}
