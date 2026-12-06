using System.Text.Json;
using System.Text.RegularExpressions;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Exclusions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Platform;

namespace Dms.Freeze.Core.Providers.Uwf;

/// <summary>Timeouts for the UWF provider. The read-only probe uses shorter ones.</summary>
public sealed class UwfProviderOptions
{
    public TimeSpan ReadTimeout { get; init; } = TimeSpan.FromSeconds(45);

    public TimeSpan WriteTimeout { get; init; } = TimeSpan.FromSeconds(90);

    public TimeSpan FeatureQueryTimeout { get; init; } = TimeSpan.FromSeconds(60);

    public TimeSpan FeatureInstallTimeout { get; init; } = TimeSpan.FromMinutes(15);

    /// <summary>How long a capability detection result is reused.</summary>
    public TimeSpan CapabilityCacheDuration { get; init; } = TimeSpan.FromSeconds(30);

    public static UwfProviderOptions Probe { get; } = new()
    {
        ReadTimeout = TimeSpan.FromSeconds(20),
        WriteTimeout = TimeSpan.FromSeconds(20),
        FeatureQueryTimeout = TimeSpan.FromSeconds(20),
        FeatureInstallTimeout = TimeSpan.FromSeconds(20),
        CapabilityCacheDuration = TimeSpan.FromSeconds(5),
    };
}

/// <summary>State of the optional Windows feature <c>Client-UnifiedWriteFilter</c>.</summary>
public enum UwfFeatureState
{
    Enabled,
    Disabled,
    EnablePending,
    DisablePending,
    UnknownFeature,
    ElevationRequired,
    Failed,
}

/// <summary>
/// Windows Unified Write Filter provider. Structured reads and writes go through the UWF WMI classes
/// (<c>root\standardcimv2\embedded</c>) via PowerShell CIM cmdlets; <c>uwfmgr.exe</c> is the fallback. Availability needs
/// BOTH an allowlisted edition (<see cref="UwfEditionPolicy"/>) AND positive evidence that the filter exists (a readable
/// UWF_Filter instance, or uwfmgr output that can be understood). Reads are tri-state; nothing here ever turns a failed
/// probe into "unprotected".
/// </summary>
public sealed class UwfProtectionProvider : IProtectionProvider
{
    public const string ProviderId = "uwf";
    public const string FeatureName = "Client-UnifiedWriteFilter";
    private const string CurrentVersionKey = @"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion";

    private readonly IProcessRunner _runner;
    private readonly IRegistryAccess _registry;
    private readonly IPlatform _platform;
    private readonly IFileSystem _fileSystem;
    private readonly IClock _clock;
    private readonly UwfProviderOptions _options;
    private readonly PowerShellRunner _powerShell;
    private readonly UwfmgrFallback _uwfmgr;

    private readonly object _cacheLock = new();
    private ProviderCapability? _cachedCapability;
    private DateTimeOffset _cachedCapabilityAt;

    public UwfProtectionProvider(
        IProcessRunner runner,
        IRegistryAccess registry,
        IPlatform platform,
        IFileSystem fileSystem,
        IClock? clock = null,
        UwfProviderOptions? options = null)
    {
        _runner = runner;
        _registry = registry;
        _platform = platform;
        _fileSystem = fileSystem;
        _clock = clock ?? SystemClock.Instance;
        _options = options ?? new UwfProviderOptions();
        _powerShell = new PowerShellRunner(runner, platform);
        _uwfmgr = new UwfmgrFallback(runner, platform);
    }

    public string Id => ProviderId;

    // ------------------------------------------------------------------------------------------------------------
    // Capability detection
    // ------------------------------------------------------------------------------------------------------------

    public async Task<ProviderCapability> DetectAsync(CancellationToken cancellationToken)
    {
        lock (_cacheLock)
        {
            if (_cachedCapability is not null && _clock.UtcNow - _cachedCapabilityAt < _options.CapabilityCacheDuration)
            {
                return _cachedCapability;
            }
        }

        ProviderCapability capability = await DetectCoreAsync(cancellationToken).ConfigureAwait(false);
        lock (_cacheLock)
        {
            _cachedCapability = capability;
            _cachedCapabilityAt = _clock.UtcNow;
        }

        return capability;
    }

    private void InvalidateCapability()
    {
        lock (_cacheLock)
        {
            _cachedCapability = null;
        }
    }

    private async Task<ProviderCapability> DetectCoreAsync(CancellationToken cancellationToken)
    {
        var details = new Dictionary<string, object?>();

        if (!_platform.IsWindows)
        {
            return Unavailable(ProviderReason.NotWindows, details);
        }

        string? edition = _registry.GetString(CurrentVersionKey, "EditionID");
        details["edition_id"] = string.IsNullOrWhiteSpace(edition) ? null : edition.Trim();

        if (string.IsNullOrWhiteSpace(edition))
        {
            details["error"] = "the Windows EditionID could not be read; availability cannot be claimed";
            return Unavailable(ProviderReason.ProbeFailed, details);
        }

        if (!UwfEditionPolicy.IsSupported(edition))
        {
            details["supported_edition_ids"] = UwfEditionPolicy.SupportedEditionIds.OrderBy(e => e, StringComparer.OrdinalIgnoreCase).ToArray();
            details["note"] = "Microsoft documents UWF for Enterprise, Education and IoT Enterprise only";
            return Unavailable(ProviderReason.EditionUnsupported, details);
        }

        // What enabling UWF changes on the machine (Microsoft documented), and which of those features are on right now.
        details["first_enable_side_effects"] = UwfSideEffects.Describe(_registry);

        // Positive evidence 1: the UWF WMI classes answer.
        UwfReadResult? cim = await ReadCimAsync(Array.Empty<string>(), cancellationToken).ConfigureAwait(false);
        if (cim is not null && cim.State.Outcome != ProbeOutcome.Failed)
        {
            details["source"] = "cim";
            details["feature_state"] = "enabled";
            details["filter_current"] = cim.State.FilterCurrent;
            details["filter_next"] = cim.State.FilterNext;
            return new ProviderCapability(ProviderId, true, ProviderReason.Ok, details, AllFeatures);
        }

        if (cim is { AccessDenied: true })
        {
            details["error"] = cim.State.Error;
            return Unavailable(ProviderReason.NotElevated, details);
        }

        if (cim is { ClassesAbsent: true })
        {
            // The classes do not exist: tell "not installed" from "pending restart" from a broken WMI repository.
            UwfFeatureState feature = await GetFeatureStateAsync(cancellationToken).ConfigureAwait(false);
            details["feature_state"] = feature.ToString();
            return feature switch
            {
                UwfFeatureState.Disabled or UwfFeatureState.UnknownFeature => Unavailable(ProviderReason.FeatureNotInstalled, details),
                UwfFeatureState.EnablePending or UwfFeatureState.DisablePending => Unavailable(ProviderReason.FeaturePendingRestart, details),
                UwfFeatureState.ElevationRequired => Unavailable(ProviderReason.NotElevated, details),
                UwfFeatureState.Enabled => WithError(details, "the feature is enabled but the UWF WMI classes are missing (restart or WMI repository problem)"),
                _ => WithError(details, "the feature state could not be determined"),
            };
        }

        // CIM could not be used at all (PowerShell missing, blocked or timed out): try uwfmgr.exe.
        details["cim_error"] = cim?.State.Error ?? "PowerShell could not be used";
        string uwfmgrPath = _uwfmgr.ExecutablePath;
        bool present = _fileSystem.FileExists(uwfmgrPath);
        details["uwfmgr_present"] = present;
        if (!present)
        {
            return Unavailable(ProviderReason.ToolMissing, details);
        }

        ProviderState viaTool = await _uwfmgr.ReadAsync(Array.Empty<string>(), cancellationToken).ConfigureAwait(false);
        if (viaTool.Outcome != ProbeOutcome.Failed)
        {
            details["source"] = "uwfmgr";
            details["feature_state"] = "enabled";
            return new ProviderCapability(ProviderId, true, ProviderReason.Ok, details,
                AllFeatures & ~ProviderFeatures.DomainSecretPersistence);
        }

        details["uwfmgr_error"] = viaTool.Error;
        return Unavailable(ProviderReason.ProbeFailed, details);
    }

    private static ProviderFeatures AllFeatures =>
        ProviderFeatures.VolumeProtection | ProviderFeatures.Overlay | ProviderFeatures.FileExclusions
        | ProviderFeatures.RegistryExclusions | ProviderFeatures.CommitFile | ProviderFeatures.CommitRegistry
        | ProviderFeatures.ServicingMode | ProviderFeatures.SafeRestart | ProviderFeatures.DomainSecretPersistence;

    private static ProviderCapability Unavailable(ProviderReason reason, Dictionary<string, object?> details) =>
        new(ProviderId, false, reason, details);

    private static ProviderCapability WithError(Dictionary<string, object?> details, string error)
    {
        details["error"] = error;
        return Unavailable(ProviderReason.ProbeFailed, details);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Feature state
    // ------------------------------------------------------------------------------------------------------------

    internal async Task<UwfFeatureState> GetFeatureStateAsync(CancellationToken cancellationToken)
    {
        PowerShellResult ps = await _powerShell
            .RunAsync(UwfScripts.FeatureState, null, _options.FeatureQueryTimeout, cancellationToken)
            .ConfigureAwait(false);

        if (ps.Ok && ps.Json is { ValueKind: JsonValueKind.Object } root
            && root.TryGetProperty("state", out JsonElement state) && state.ValueKind == JsonValueKind.String)
        {
            return MapFeatureState(state.GetString());
        }

        if (ps.FatalMessage is not null)
        {
            if (ps.FatalMessage.Contains("elevat", StringComparison.OrdinalIgnoreCase)
                || ps.FatalMessage.Contains("Access is denied", StringComparison.OrdinalIgnoreCase))
            {
                return UwfFeatureState.ElevationRequired;
            }

            if (ps.FatalMessage.Contains("unknown", StringComparison.OrdinalIgnoreCase)
                || ps.FatalMessage.Contains("0x800f080c", StringComparison.OrdinalIgnoreCase))
            {
                return UwfFeatureState.UnknownFeature;
            }
        }

        // PowerShell is not usable: ask DISM (text output, English only; anything else is "failed", never guessed).
        ProcessResult dism = await _runner.RunAsync(
            new ProcessRequest(Path.Combine(_platform.SystemDirectory, "dism.exe"),
                ["/online", "/Get-FeatureInfo", $"/FeatureName:{FeatureName}"], _options.FeatureQueryTimeout),
            cancellationToken).ConfigureAwait(false);
        return ParseDismFeatureInfo(dism);
    }

    internal static UwfFeatureState MapFeatureState(string? state) => (state ?? string.Empty).Trim().ToLowerInvariant() switch
    {
        "enabled" => UwfFeatureState.Enabled,
        "disabled" or "absent" => UwfFeatureState.Disabled,
        "enablepending" => UwfFeatureState.EnablePending,
        "disablepending" => UwfFeatureState.DisablePending,
        _ => UwfFeatureState.Failed,
    };

    /// <summary>Parses <c>dism /online /Get-FeatureInfo</c> output. Exit code 740 means "elevation required".</summary>
    internal static UwfFeatureState ParseDismFeatureInfo(ProcessResult result)
    {
        if (!result.Started || result.TimedOut)
        {
            return UwfFeatureState.Failed;
        }

        if (result.ExitCode == 740)
        {
            return UwfFeatureState.ElevationRequired;
        }

        string text = result.StandardOutput + "\n" + result.StandardError;
        if (text.Contains("0x800f080c", StringComparison.OrdinalIgnoreCase)
            || Regex.IsMatch(text, @"Feature name .* is unknown", RegexOptions.IgnoreCase | RegexOptions.CultureInvariant))
        {
            return UwfFeatureState.UnknownFeature;
        }

        Match match = Regex.Match(text, @"^\s*State\s*:\s*(Enabled|Disabled|Enable Pending|Disable Pending)\s*$",
            RegexOptions.IgnoreCase | RegexOptions.Multiline | RegexOptions.CultureInvariant);
        if (!match.Success || result.ExitCode != 0)
        {
            return UwfFeatureState.Failed;
        }

        return match.Groups[1].Value.ToLowerInvariant() switch
        {
            "enabled" => UwfFeatureState.Enabled,
            "disabled" => UwfFeatureState.Disabled,
            "enable pending" => UwfFeatureState.EnablePending,
            _ => UwfFeatureState.DisablePending,
        };
    }

    public async Task<ProviderOpResult> EnsureFeatureInstalledAsync(CancellationToken cancellationToken)
    {
        ProviderCapability capability = await DetectAsync(cancellationToken).ConfigureAwait(false);
        if (capability.Available)
        {
            return ProviderOpResult.Ok([new ProviderStep("feature", true, "already installed and working")]);
        }

        switch (capability.Reason)
        {
            case ProviderReason.NotWindows:
            case ProviderReason.EditionUnsupported:
            case ProviderReason.NotElevated:
            case ProviderReason.ToolMissing:
            case ProviderReason.ProbeFailed:
                return ProviderOpResult.Fail(capability.Reason.ToErrorCode(),
                    $"UWF cannot be installed: {capability.Reason.ToWire()}.");
            case ProviderReason.FeaturePendingRestart:
                return ProviderOpResult.Fail(ErrorCodes.RestartRequired,
                    "The UWF feature change is pending a restart; restart before configuring protection.");
        }

        // feature_not_installed on an allowlisted edition: enable the optional feature (needs a restart to finish).
        ProcessResult dism = await _runner.RunAsync(
            new ProcessRequest(Path.Combine(_platform.SystemDirectory, "dism.exe"),
                ["/online", "/Enable-Feature", $"/FeatureName:{FeatureName}", "/All", "/NoRestart"], _options.FeatureInstallTimeout),
            cancellationToken).ConfigureAwait(false);
        InvalidateCapability();

        if (!dism.Started || dism.TimedOut || dism.ExitCode is not (0 or 3010))
        {
            string detail = !dism.Started ? dism.StartError ?? "not started" : dism.TimedOut ? "timeout" : $"exit {dism.ExitCode}: {UwfmgrFallback.Summarize(dism)}";
            return ProviderOpResult.Fail(dism.ExitCode == 740 ? ErrorCodes.NotElevated : ErrorCodes.InstallFailed,
                $"Enabling the UWF feature failed ({detail}).", [new ProviderStep("dism.enable-feature", false, detail)]);
        }

        ProviderCapability after = await DetectAsync(cancellationToken).ConfigureAwait(false);
        if (after.Available && dism.ExitCode == 0)
        {
            return ProviderOpResult.Ok([new ProviderStep("dism.enable-feature", true, "enabled")]);
        }

        return ProviderOpResult.Fail(ErrorCodes.RestartRequired,
            "The UWF feature was enabled; a restart is required before it can be configured.",
            [new ProviderStep("dism.enable-feature", true, $"exit {dism.ExitCode}; restart required")]);
    }

    // ------------------------------------------------------------------------------------------------------------
    // State read
    // ------------------------------------------------------------------------------------------------------------

    public async Task<ProviderState> ReadStateAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken)
    {
        ProviderCapability capability = await DetectAsync(cancellationToken).ConfigureAwait(false);
        if (!capability.Available)
        {
            return ProviderState.Failure(ProviderId, $"UWF is not available ({capability.Reason.ToWire()})");
        }

        UwfReadResult? cim = await ReadCimAsync(volumes, cancellationToken).ConfigureAwait(false);
        ProviderState state;
        if (cim is not null && cim.State.Outcome != ProbeOutcome.Failed)
        {
            state = cim.State;
        }
        else
        {
            string cimError = cim?.State.Error ?? "PowerShell could not be used";
            ProviderState viaTool = await _uwfmgr.ReadAsync(volumes, cancellationToken).ConfigureAwait(false);
            if (viaTool.Outcome == ProbeOutcome.Failed)
            {
                return ProviderState.Failure(ProviderId, $"CIM read failed ({cimError}); uwfmgr fallback failed ({viaTool.Error})", "cim");
            }

            var issues = new List<string> { $"CIM read failed, used uwfmgr fallback: {cimError}" };
            issues.AddRange(viaTool.Issues);
            state = new ProviderState
            {
                ProviderId = ProviderId,
                Outcome = viaTool.Outcome,
                Source = viaTool.Source,
                FilterCurrent = viaTool.FilterCurrent,
                FilterNext = viaTool.FilterNext,
                Volumes = viaTool.Volumes,
                Overlay = viaTool.Overlay,
                Exclusions = viaTool.Exclusions,
                Servicing = viaTool.Servicing,
                Issues = issues,
            };
        }

        return state;
    }

    private async Task<UwfReadResult?> ReadCimAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken)
    {
        PowerShellResult ps = await _powerShell
            .RunAsync(UwfScripts.Read, null, _options.ReadTimeout, cancellationToken)
            .ConfigureAwait(false);

        if (ps.Ok && ps.Json is { } root)
        {
            return UwfCimParser.Parse(root, volumes);
        }

        // A failure to run the script is not evidence about UWF either way.
        return new UwfReadResult
        {
            State = ProviderState.Failure(ProviderId, ps.Describe(), "cim"),
            AccessDenied = ps.FatalMessage?.Contains("Access is denied", StringComparison.OrdinalIgnoreCase) == true,
        };
    }

    // ------------------------------------------------------------------------------------------------------------
    // Mutations
    // ------------------------------------------------------------------------------------------------------------

    public async Task<ProviderOpResult> ConfigureNextSessionAsync(NextSessionRequest request, CancellationToken cancellationToken)
    {
        foreach (string drive in request.VolumeProtection.Keys)
        {
            if (UwfCimParser.NormalizeDrive(drive) is null)
            {
                return ProviderOpResult.Fail(ErrorCodes.InvalidRequest, $"'{drive}' is not a drive letter such as C:.");
            }
        }

        var input = new
        {
            Filter = request.FilterEnabled,
            Volumes = request.VolumeProtection
                .Select(pair => new { Drive = UwfCimParser.NormalizeDrive(pair.Key), Protect = pair.Value })
                .ToArray(),
        };

        ProviderOpResult cim = await RunStepsAsync(UwfScripts.ConfigureNextSession, input, _options.WriteTimeout, cancellationToken)
            .ConfigureAwait(false);
        if (cim.Success || !CanFallBack(cim))
        {
            return cim;
        }

        // CIM failed for a reason that is not "no permission"/"no UWF": repeat the same changes with uwfmgr.exe.
        var steps = new List<ProviderStep>(cim.Steps);
        foreach ((string drive, bool protect) in request.VolumeProtection)
        {
            string normalized = UwfCimParser.NormalizeDrive(drive)!;
            ProviderOpResult r = await _uwfmgr.RunAsync($"volume {(protect ? "protect" : "unprotect")} {normalized}",
                ["volume", protect ? "protect" : "unprotect", normalized], cancellationToken).ConfigureAwait(false);
            steps.AddRange(r.Steps.Select(s => s with { Name = "uwfmgr " + s.Name }));
            if (!r.Success)
            {
                return ProviderOpResult.Fail(r.ErrorCode ?? ErrorCodes.InternalError, r.Message ?? "uwfmgr failed", steps);
            }
        }

        if (request.FilterEnabled is { } enable)
        {
            ProviderOpResult r = await _uwfmgr.RunAsync($"filter {(enable ? "enable" : "disable")}",
                ["filter", enable ? "enable" : "disable"], cancellationToken).ConfigureAwait(false);
            steps.AddRange(r.Steps.Select(s => s with { Name = "uwfmgr " + s.Name }));
            if (!r.Success)
            {
                return ProviderOpResult.Fail(r.ErrorCode ?? ErrorCodes.InternalError, r.Message ?? "uwfmgr failed", steps);
            }
        }

        return ProviderOpResult.Ok(steps);
    }

    public async Task<ProviderOpResult> ConfigureOverlayAsync(OverlayRequest request, CancellationToken cancellationToken)
    {
        if (request.Type is null && request.MaxSizeMb is null && request.WarningThresholdMb is null && request.CriticalThresholdMb is null)
        {
            return ProviderOpResult.Ok();
        }

        var input = new
        {
            Type = request.Type switch { OverlayType.Ram => 0, OverlayType.Disk => 1, _ => (int?)null },
            MaxSizeMb = request.MaxSizeMb,
            WarningMb = request.WarningThresholdMb,
            CriticalMb = request.CriticalThresholdMb,
        };

        ProviderOpResult cim = await RunStepsAsync(UwfScripts.Overlay, input, _options.WriteTimeout, cancellationToken).ConfigureAwait(false);
        if (cim.Success || !CanFallBack(cim))
        {
            return cim;
        }

        var steps = new List<ProviderStep>(cim.Steps);
        var commands = new List<(string Name, string[] Args)>();
        if (request.MaxSizeMb is { } size)
        {
            commands.Add(("overlay set-size", ["overlay", "set-size", size.ToString()]));
        }

        if (request.Type is { } type)
        {
            commands.Add(("overlay set-type", ["overlay", "set-type", type == OverlayType.Disk ? "DISK" : "RAM"]));
        }

        if (request.WarningThresholdMb is { } warning)
        {
            commands.Add(("overlay set-warningthreshold", ["overlay", "set-warningthreshold", warning.ToString()]));
        }

        if (request.CriticalThresholdMb is { } critical)
        {
            commands.Add(("overlay set-criticalthreshold", ["overlay", "set-criticalthreshold", critical.ToString()]));
        }

        foreach ((string name, string[] args) in commands)
        {
            ProviderOpResult r = await _uwfmgr.RunAsync(name, args, cancellationToken).ConfigureAwait(false);
            steps.AddRange(r.Steps.Select(s => s with { Name = "uwfmgr " + s.Name }));
            if (!r.Success)
            {
                return ProviderOpResult.Fail(r.ErrorCode ?? ErrorCodes.InternalError, r.Message ?? "uwfmgr failed", steps);
            }
        }

        return ProviderOpResult.Ok(steps);
    }

    public async Task<ProviderOpResult> AddExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, CancellationToken cancellationToken) =>
        await ChangeExclusionsAsync(entries, remove: false, cancellationToken).ConfigureAwait(false);

    public async Task<ProviderOpResult> RemoveExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, CancellationToken cancellationToken) =>
        await ChangeExclusionsAsync(entries, remove: true, cancellationToken).ConfigureAwait(false);

    private async Task<ProviderOpResult> ChangeExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, bool remove, CancellationToken cancellationToken)
    {
        var files = new List<(string Drive, string Path, string Full)>();
        var keys = new List<(string Wmi, string Canonical)>();
        bool? persistDomainSecret = null;

        foreach (ExclusionEntry entry in entries)
        {
            if (entry.Kind == ExclusionKind.File)
            {
                string? drive = UwfCimParser.NormalizeDrive(entry.Path.Length >= 2 ? entry.Path[..2] : null);
                string relative = entry.Path.Length > 2 ? entry.Path[2..] : string.Empty;
                if (drive is null || relative.Length < 2 || relative[0] != '\\')
                {
                    return ProviderOpResult.Fail(ErrorCodes.InvalidRequest, $"'{entry.Path}' is not a canonical file exclusion path.");
                }

                files.Add((drive, relative, entry.Path));
            }
            else
            {
                NormalizedPath key;
                try
                {
                    key = PathNormalizer.NormalizeRegistry(entry.Path);
                }
                catch (FreezeException ex)
                {
                    return ProviderOpResult.Fail(ex.Code, ex.Message);
                }

                if (ExclusionPolicy.IsDomainSecretKey(key))
                {
                    // Microsoft: never exclude the key path itself; the dedicated setting persists it.
                    persistDomainSecret = !remove;
                    continue;
                }

                keys.Add(("HKEY_LOCAL_MACHINE\\" + string.Join('\\', key.Segments.Skip(1)), key.Text));
            }
        }

        var steps = new List<ProviderStep>();

        if (files.Count > 0)
        {
            var input = new { Remove = remove, Items = files.Select(f => new { f.Drive, f.Path }).ToArray() };
            ProviderOpResult cim = await RunStepsAsync(UwfScripts.FileExclusions, input, _options.WriteTimeout, cancellationToken).ConfigureAwait(false);
            steps.AddRange(cim.Steps);
            if (!cim.Success)
            {
                if (!CanFallBack(cim))
                {
                    return ProviderOpResult.Fail(cim.ErrorCode ?? ErrorCodes.InternalError, cim.Message ?? "failed", steps);
                }

                foreach ((_, _, string full) in files)
                {
                    string verb = remove ? "remove-exclusion" : "add-exclusion";
                    ProviderOpResult r = await _uwfmgr.RunAsync($"file {verb} {full}", ["file", verb, full], cancellationToken).ConfigureAwait(false);
                    steps.AddRange(r.Steps.Select(s => s with { Name = "uwfmgr " + s.Name }));
                    if (!r.Success)
                    {
                        return ProviderOpResult.Fail(r.ErrorCode ?? ErrorCodes.InternalError, r.Message ?? "uwfmgr failed", steps);
                    }
                }
            }
        }

        if (keys.Count > 0 || persistDomainSecret is not null)
        {
            var input = new { Remove = remove, Keys = keys.Select(k => k.Wmi).ToArray(), PersistDomainSecret = persistDomainSecret };
            ProviderOpResult cim = await RunStepsAsync(UwfScripts.RegistryExclusions, input, _options.WriteTimeout, cancellationToken).ConfigureAwait(false);
            steps.AddRange(cim.Steps);
            if (!cim.Success)
            {
                if (!CanFallBack(cim) || persistDomainSecret is not null)
                {
                    // There is no uwfmgr command for PersistDomainSecretKey, so no fallback exists for it.
                    return ProviderOpResult.Fail(cim.ErrorCode ?? ErrorCodes.InternalError, cim.Message ?? "failed", steps);
                }

                foreach ((string wmi, _) in keys)
                {
                    string verb = remove ? "remove-exclusion" : "add-exclusion";
                    ProviderOpResult r = await _uwfmgr.RunAsync($"registry {verb} {wmi}", ["registry", verb, wmi], cancellationToken).ConfigureAwait(false);
                    steps.AddRange(r.Steps.Select(s => s with { Name = "uwfmgr " + s.Name }));
                    if (!r.Success)
                    {
                        return ProviderOpResult.Fail(r.ErrorCode ?? ErrorCodes.InternalError, r.Message ?? "uwfmgr failed", steps);
                    }
                }
            }
        }

        return ProviderOpResult.Ok(steps);
    }

    public async Task<ProviderOpResult> CommitFileAsync(string path, CancellationToken cancellationToken)
    {
        string? drive = UwfCimParser.NormalizeDrive(path.Length >= 2 ? path[..2] : null);
        string relative = path.Length > 2 ? path[2..] : string.Empty;
        if (drive is null || relative.Length < 2 || relative[0] != '\\')
        {
            return ProviderOpResult.Fail(ErrorCodes.InvalidRequest, $"'{path}' is not a canonical file path.");
        }

        ProviderOpResult cim = await RunStepsAsync(UwfScripts.CommitFile, new { Drive = drive, Path = relative }, _options.WriteTimeout, cancellationToken)
            .ConfigureAwait(false);
        if (cim.Success || !CanFallBack(cim))
        {
            return cim;
        }

        ProviderOpResult viaTool = await _uwfmgr.RunAsync($"file commit {path}", ["file", "commit", path], cancellationToken).ConfigureAwait(false);
        return viaTool.Success ? viaTool : ProviderOpResult.Fail(viaTool.ErrorCode ?? cim.ErrorCode ?? ErrorCodes.InternalError,
            $"{cim.Message}; {viaTool.Message}", cim.Steps.Concat(viaTool.Steps).ToList());
    }

    public async Task<ProviderOpResult> CommitRegistryAsync(string registryKey, string? valueName, CancellationToken cancellationToken)
    {
        NormalizedPath key;
        try
        {
            key = PathNormalizer.NormalizeRegistry(registryKey);
        }
        catch (FreezeException ex)
        {
            return ProviderOpResult.Fail(ex.Code, ex.Message);
        }

        string wmiKey = "HKEY_LOCAL_MACHINE\\" + string.Join('\\', key.Segments.Skip(1));
        ProviderOpResult cim = await RunStepsAsync(UwfScripts.CommitRegistry, new { Key = wmiKey, Value = valueName }, _options.WriteTimeout, cancellationToken)
            .ConfigureAwait(false);
        if (cim.Success || !CanFallBack(cim))
        {
            return cim;
        }

        string[] args = string.IsNullOrEmpty(valueName) ? ["registry", "commit", wmiKey] : ["registry", "commit", wmiKey, valueName];
        ProviderOpResult viaTool = await _uwfmgr.RunAsync("registry commit " + wmiKey, args, cancellationToken).ConfigureAwait(false);
        return viaTool.Success ? viaTool : ProviderOpResult.Fail(viaTool.ErrorCode ?? cim.ErrorCode ?? ErrorCodes.InternalError,
            $"{cim.Message}; {viaTool.Message}", cim.Steps.Concat(viaTool.Steps).ToList());
    }

    public async Task<ProviderOpResult> SetServicingModeAsync(bool enabled, CancellationToken cancellationToken)
    {
        ProviderOpResult cim = await RunStepsAsync(UwfScripts.Servicing, new { Enabled = enabled }, _options.WriteTimeout, cancellationToken).ConfigureAwait(false);
        if (cim.Success || !CanFallBack(cim))
        {
            return cim;
        }

        string verb = enabled ? "enable" : "disable";
        ProviderOpResult viaTool = await _uwfmgr.RunAsync($"servicing {verb}", ["servicing", verb], cancellationToken).ConfigureAwait(false);
        return viaTool.Success ? viaTool : ProviderOpResult.Fail(viaTool.ErrorCode ?? cim.ErrorCode ?? ErrorCodes.InternalError,
            $"{cim.Message}; {viaTool.Message}", cim.Steps.Concat(viaTool.Steps).ToList());
    }

    public async Task<ProviderOpResult> SafeRestartAsync(CancellationToken cancellationToken)
    {
        ProviderOpResult cim = await RunStepsAsync(UwfScripts.SafeRestart, new { }, _options.WriteTimeout, cancellationToken).ConfigureAwait(false);
        if (cim.Success || !CanFallBack(cim))
        {
            return cim;
        }

        ProviderOpResult viaTool = await _uwfmgr.RunAsync("restart", ["restart"], cancellationToken).ConfigureAwait(false);
        return viaTool.Success ? viaTool : ProviderOpResult.Fail(viaTool.ErrorCode ?? cim.ErrorCode ?? ErrorCodes.InternalError,
            $"{cim.Message}; {viaTool.Message}", cim.Steps.Concat(viaTool.Steps).ToList());
    }

    // ------------------------------------------------------------------------------------------------------------
    // Script step plumbing
    // ------------------------------------------------------------------------------------------------------------

    private async Task<ProviderOpResult> RunStepsAsync(string script, object input, TimeSpan timeout, CancellationToken cancellationToken)
    {
        PowerShellResult ps = await _powerShell.RunAsync(script, input, timeout, cancellationToken).ConfigureAwait(false);
        return InterpretSteps(ps);
    }

    /// <summary>Turns the <c>{ steps: [{ step, ok, detail }] }</c> script result into a <see cref="ProviderOpResult"/>.</summary>
    internal static ProviderOpResult InterpretSteps(PowerShellResult ps)
    {
        if (!ps.Started)
        {
            // Not evidence about UWF: the uwfmgr.exe fallback may still work.
            return ProviderOpResult.Fail(ErrorCodes.InternalError, $"PowerShell could not be started: {ps.StartError}",
                [new ProviderStep("powershell", false, ps.StartError)]);
        }

        if (ps.TimedOut)
        {
            return ProviderOpResult.Fail(ErrorCodes.Timeout, "the UWF operation timed out", [new ProviderStep("powershell", false, "timeout")]);
        }

        if (ps.FatalMessage is not null)
        {
            return ProviderOpResult.Fail(MapFailureCode(ps.FatalMessage), $"UWF operation failed: {ps.FatalMessage}");
        }

        if (ps.Json is not { ValueKind: JsonValueKind.Object } root || !root.TryGetProperty("steps", out JsonElement stepsElement))
        {
            return ProviderOpResult.Fail(ErrorCodes.InternalError, $"the UWF script returned no step results ({ps.Describe()})");
        }

        var steps = new List<ProviderStep>();
        IEnumerable<JsonElement> items = stepsElement.ValueKind switch
        {
            JsonValueKind.Array => stepsElement.EnumerateArray(),
            JsonValueKind.Object => [stepsElement],
            _ => Array.Empty<JsonElement>(),
        };

        foreach (JsonElement item in items)
        {
            string name = item.TryGetProperty("step", out JsonElement n) && n.ValueKind == JsonValueKind.String ? n.GetString()! : "?";
            bool ok = item.TryGetProperty("ok", out JsonElement o) && o.ValueKind == JsonValueKind.True;
            string? detail = item.TryGetProperty("detail", out JsonElement d) && d.ValueKind == JsonValueKind.String ? d.GetString() : null;
            steps.Add(new ProviderStep(name, ok, detail));
        }

        ProviderStep? failed = steps.FirstOrDefault(s => !s.Ok);
        if (failed is null)
        {
            return ProviderOpResult.Ok(steps);
        }

        string message = $"{failed.Name} failed: {failed.Detail}";
        return ProviderOpResult.Fail(MapFailureCode(failed.Detail ?? string.Empty), message, steps);
    }

    /// <summary>
    /// A failed CIM attempt may be repeated with uwfmgr.exe only when the failure says nothing about permissions, about UWF being
    /// absent or about a precondition: that is a generic failure or a timeout (PowerShell missing, blocked or misbehaving).
    /// </summary>
    private static bool CanFallBack(ProviderOpResult cim) => cim.ErrorCode is ErrorCodes.InternalError or ErrorCodes.Timeout;

    internal static string MapFailureCode(string detail)
    {
        if (detail.StartsWith("filter_enabled_in_current_session", StringComparison.Ordinal))
        {
            return ErrorCodes.StateConflict;
        }

        if (detail.Contains("Access is denied", StringComparison.OrdinalIgnoreCase)
            || detail.Contains("0x80070005", StringComparison.OrdinalIgnoreCase)
            || detail.Contains("access denied", StringComparison.OrdinalIgnoreCase))
        {
            return ErrorCodes.NotElevated;
        }

        if (detail.Contains("Invalid class", StringComparison.OrdinalIgnoreCase)
            || detail.Contains("Invalid namespace", StringComparison.OrdinalIgnoreCase)
            || detail.Contains("instance not found", StringComparison.OrdinalIgnoreCase)
            || detail.Contains("not found", StringComparison.OrdinalIgnoreCase) && detail.Contains("UWF_", StringComparison.Ordinal))
        {
            return ErrorCodes.ProviderUnavailable;
        }

        return ErrorCodes.InternalError;
    }
}
