using System.Text.RegularExpressions;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Exclusions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;

namespace Dms.Freeze.Core.Engine;

public sealed partial class FreezeEngine
{
    private const string FastStartupKey = @"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Power";
    private const string FastStartupPolicyKey = @"HKLM\SOFTWARE\Policies\Microsoft\Windows\System";

    // ------------------------------------------------------------------------------------------------------------
    // set_mode
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// Requests a mode. Success means the request was accepted AND the next session configuration was read back from the provider
    /// and verified; it does not mean "protected now" (that is the effective state, reported separately).
    /// </summary>
    public Task<SetModeResult> SetModeAsync(SetModeRequest request, CancellationToken cancellationToken)
    {
        EnsureInitialised();
        RestartRequest restart = ValidateRestart(request.Restart);
        ValidateSetMode(request);

        return ExecuteAsync("set_mode", request.CommandId, request.RecoverFromCorruptState, async context =>
        {
            EngineState working = context.State;
            TransitionDecision decision = StateMachine.Validate(working.RequestedMode, TransitionTrigger.SetMode, request.Mode);
            if (!decision.Allowed)
            {
                throw new FreezeException(decision.ErrorCode!, decision.Message!);
            }

            ProtectionConfiguration configuration = working.Configuration ?? await DefaultConfigurationAsync(cancellationToken).ConfigureAwait(false);
            ProviderSelection selection = await _selector.SelectAsync(configuration.Provider, cancellationToken).ConfigureAwait(false);
            await HealProvidersAsync(cancellationToken).ConfigureAwait(false);
            if (selection.Active is null && selection.PrimaryCapability is { } primaryCap && BehaviorOf(primaryCap.Id).InstallOnModeChange)
            {
                selection = await TryInstallFeatureAsync(selection, configuration, request.Mode == RequestedMode.Frozen, cancellationToken).ConfigureAwait(false);
            }

            IProtectionProvider provider = ProviderForRequest(selection, wouldProtect: request.Mode == RequestedMode.Frozen);

            ProviderState verified = await ApplyModeAsync(provider, request.Mode, configuration, working, ensureExclusions: true, cancellationToken, request.Restarts)
                .ConfigureAwait(false);

            RequestedMode? previous = working.RequestedMode;
            working.RequestedMode = request.Mode;
            working.ThawRestartsRemaining = request.Mode == RequestedMode.ThawedRestarts ? request.Restarts : null;
            working.EmergencyRecovery = false;
            working.Configuration ??= configuration;

            Emit("mode_requested", EventSeverity.Info, new Dictionary<string, object?>
            {
                ["from"] = previous?.ToWire(),
                ["to"] = request.Mode.ToWire(),
                ["restarts"] = working.ThawRestartsRemaining,
                ["reason"] = request.Reason,
            });

            var outcome = new RestartOutcome { Requested = restart.When };
            QueueRestart(context, restart, "set_mode", $"mode change to {request.Mode.ToWire()}", outcome);

            bool restartRequired = ProviderStateAnalysis.RestartRequired(verified) == true;
            return new SetModeResult
            {
                RequestedMode = request.Mode,
                ThawRestartsRemaining = working.ThawRestartsRemaining,
                StateRevision = _stateStore.NextSequence,
                NextSessionVerified = true,
                RestartRequired = restartRequired,
                Pending = restartRequired ? new PendingInfo { Mode = request.Mode, Reason = PendingReasonFor(request.Mode, working.ThawRestartsRemaining) } : null,
                Restart = outcome,
            };
        }, cancellationToken);
    }

    private void ValidateSetMode(SetModeRequest request)
    {
        if (!request.Mode.IsSetModeTarget())
        {
            throw new FreezeException(ErrorCodes.InvalidRequest,
                $"'{request.Mode.ToWire()}' cannot be requested with set_mode. Use frozen, thawed, thawed_locked, thawed_restarts or audit_only.");
        }

        if (request.Mode == RequestedMode.ThawedRestarts)
        {
            if (request.Restarts is not { } n || n < 1 || n > _options.MaxThawRestarts)
            {
                throw new FreezeException(ErrorCodes.InvalidRequest, $"thawed_restarts needs restarts between 1 and {_options.MaxThawRestarts}.");
            }
        }
        else if (request.Restarts is not null)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "restarts is only valid with mode thawed_restarts.");
        }

        if (request.Mode == RequestedMode.ThawedLocked && _deps.SessionRestrictor is null)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "thawed_locked is not supported in this build.");
        }

        if (request.Mode == RequestedMode.AuditOnly && _deps.ChangeAuditor is null)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "audit_only is not supported in this build.");
        }

        if (request.Reason is { Length: > 256 })
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "reason is too long (256 characters at most).");
        }
    }

    private static string PendingReasonFor(RequestedMode mode, int? remaining) => mode switch
    {
        RequestedMode.Frozen => "write protection will be applied at the next restart",
        RequestedMode.ThawedRestarts => $"write protection will be lifted for the next {remaining} restart(s), then re-applied",
        RequestedMode.AuditOnly => "write protection will be lifted at the next restart (changes are audited)",
        RequestedMode.ThawedLocked => "write protection will be lifted at the next restart (ordinary users restricted)",
        RequestedMode.Maintenance => "the maintenance thaw takes effect at the next restart",
        RequestedMode.EmergencyRecovery => "emergency recovery: protection is disabled at the next restart",
        _ => "write protection will be lifted at the next restart",
    };

    // ------------------------------------------------------------------------------------------------------------
    // configure
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// Applies a <c>workstation_protection</c> configuration: exclusions (engine directories first, verified), overlay, fast startup,
    /// servicing and - only for an engine that never had a mode - the initial mode. It never changes an existing requested mode.
    /// <para>
    /// Overlay type and size can only change while the write filter is off in the current session. While it is on, the overlay is
    /// decided BEFORE anything is changed (<see cref="PlanOverlayAsync"/>): a type or size that already is what the next session uses
    /// is not sent to the provider (the rest of the configuration, thresholds included, still applies); a different one, or one that
    /// cannot be compared, is refused with <c>state_conflict</c> while fast startup, exclusions and servicing are still untouched.
    /// So pushing the same rule again to a protected device works, and a refused rule never leaves a half applied configuration.
    /// </para>
    /// </summary>
    public Task<ConfigureResult> ConfigureAsync(ConfigureRequest request, CancellationToken cancellationToken)
    {
        EnsureInitialised();
        RestartRequest restart = ValidateRestart(request.Restart);
        ProtectionConfiguration configuration = ValidateConfiguration(request);

        return ExecuteAsync("configure", request.CommandId, request.RecoverFromCorruptState, async context =>
        {
            EngineState working = context.State;
            var applied = new List<string>();
            var warnings = new List<string>();

            // Reject denied exclusions before touching anything.
            bool? domainJoined = (await GetFactsAsync(cancellationToken).ConfigureAwait(false)).DomainJoined;
            _planner.Plan(configuration, domainJoined, _deps.Layout);

            ProviderSelection selection = await _selector.SelectAsync(configuration.Provider, cancellationToken).ConfigureAwait(false);
            await HealProvidersAsync(cancellationToken).ConfigureAwait(false);

            // Only a configuration that will protect a volume needs the driver. Anything else (every volume protect=false, or a thawed mode) is
            // always possible: without the native driver nothing is protected now or next session.
            bool wouldProtect = (working.RequestedMode ?? configuration.InitialMode) == RequestedMode.Frozen && configuration.Volumes.Any(v => v.Protect);
            if (selection.Active is null)
            {
                selection = await TryInstallFeatureAsync(selection, configuration, wouldProtect, cancellationToken).ConfigureAwait(false);
            }

            IProtectionProvider provider = ProviderForRequest(selection, wouldProtect);

            // A provider that can refuse volumes (the native driver: system volume, paging file) does so before anything is changed.
            if ((working.RequestedMode ?? configuration.InitialMode) == RequestedMode.Frozen)
            {
                var toProtect = configuration.Volumes.Where(v => v.Protect).Select(v => v.Volume.ToUpperInvariant()).ToList();
                if (toProtect.Count > 0)
                {
                    ProviderOpResult preflight = await provider.PreflightProtectionAsync(toProtect, cancellationToken).ConfigureAwait(false);
                    if (!preflight.Success)
                    {
                        throw ProviderFailure(preflight);
                    }
                }
            }

            // Persistent spaces (native): the complete list; a space that is not in it is deleted. Only possible while the host volume is thawed.
            var spaceHosts = configuration.Volumes.Where(v => v.Protect).Select(v => v.Volume.ToUpperInvariant()).ToList();
            if (configuration.PersistentSpaces.Count > 0 && !provider.SupportsPersistentSpaces)
            {
                throw new FreezeException(ErrorCodes.ProviderUnavailable,
                    $"Persistent spaces are not supported by the {provider.Id} provider (they need the native driver with the pass_through_ranges capability).",
                    new Dictionary<string, object?> { ["reason"] = "persistent_spaces_not_supported", ["provider"] = provider.Id });
            }

            if (provider.SupportsPersistentSpaces && (configuration.PersistentSpaces.Count > 0 || working.Configuration?.PersistentSpaces.Count > 0))
            {
                ProviderOpResult spaces = await provider.ConfigurePersistentSpacesAsync(
                    new PersistentSpacesRequest(
                        configuration.PersistentSpaces.Select(s => new PersistentSpaceRequest(s.Id, s.Label, s.SizeMb, s.DriveLetter, s.Hidden, s.HostVolume)).ToList(),
                        spaceHosts),
                    cancellationToken).ConfigureAwait(false);
                if (!spaces.Success)
                {
                    throw ProviderFailure(spaces);
                }

                applied.Add($"persistent spaces ({configuration.PersistentSpaces.Count})");
            }

            foreach (VolumeConfig release in configuration.Volumes.Where(v => !v.Protect && v.RemoveLayout))
            {
                ProviderOpResult released = await provider.ReleaseVolumeAsync(release.Volume, cancellationToken).ConfigureAwait(false);
                if (!released.Success)
                {
                    throw ProviderFailure(released);
                }

                applied.Add($"native protection of {release.Volume} removed (files are deleted at the next start)");
            }

            // What the provider will be asked about the overlay is decided BEFORE anything is changed: a refusal (type or size that
            // cannot change while the write filter is on) must leave fast startup, exclusions and servicing as they were.
            OverlayPlan? overlayPlan = configuration.Overlay is { } requestedOverlay
                ? await PlanOverlayAsync(provider, configuration, requestedOverlay, cancellationToken).ConfigureAwait(false)
                : null;

            if (configuration.DisableFastStartup)
            {
                DisableFastStartup(applied, warnings);
            }

            warnings.AddRange(await EnsureExclusionsAsync(provider, configuration, working, cancellationToken).ConfigureAwait(false));
            applied.Add("exclusions (engine directories first)");

            if (overlayPlan is not null)
            {
                await ApplyOverlayAsync(provider, overlayPlan, warnings, cancellationToken).ConfigureAwait(false);
                applied.Add("overlay");
                if (overlayPlan.TypeAndSizeUnchanged)
                {
                    applied.Add("overlay type and size already as requested (not changed: the write filter is on in this session)");
                }
            }

            if (configuration.ServicingMode is { } servicing)
            {
                ProviderOpResult r = await provider.SetServicingModeAsync(servicing, cancellationToken).ConfigureAwait(false);
                if (!r.Success)
                {
                    throw ProviderFailure(r);
                }

                applied.Add(servicing ? "servicing mode enabled for the next session" : "servicing mode disabled for the next session");
            }

            working.Configuration = configuration;
            ApplyProviderTunables(configuration);

            ProviderState? finalState = null;
            RequestedMode? mode = working.RequestedMode;
            if (mode is null && configuration.InitialMode is { } initial)
            {
                finalState = await ApplyModeAsync(provider, initial, configuration, working, ensureExclusions: false, cancellationToken).ConfigureAwait(false);
                working.RequestedMode = initial;
                mode = initial;
                Emit("mode_requested", EventSeverity.Info, new Dictionary<string, object?>
                {
                    ["from"] = null,
                    ["to"] = initial.ToWire(),
                    ["reason"] = "initial_mode from configuration",
                });
                applied.Add($"initial mode {initial.ToWire()}");
            }
            else if (mode is { } current)
            {
                // Same mode, new volumes/exclusions: re-assert it. This never changes which mode is requested.
                finalState = await ApplyModeAsync(provider, current, configuration, working, ensureExclusions: false, cancellationToken).ConfigureAwait(false);
                applied.Add($"re-asserted mode {current.ToWire()}");
            }

            finalState ??= await ReadFreshAsync(provider, VolumesToRead(configuration), cancellationToken).ConfigureAwait(false);

            Emit("configuration_applied", EventSeverity.Info, new Dictionary<string, object?>
            {
                ["provider"] = provider.Id,
                ["applied"] = applied.ToArray(),
                ["warnings"] = warnings.ToArray(),
            });

            var outcome = new RestartOutcome { Requested = restart.When };
            QueueRestart(context, restart, "configure", "configuration change", outcome);

            return new ConfigureResult
            {
                Provider = provider.Id,
                Applied = applied,
                Warnings = warnings,
                RequestedMode = mode,
                StateRevision = _stateStore.NextSequence,
                NextSessionVerified = true,
                RestartRequired = ProviderStateAnalysis.RestartRequired(finalState) == true,
                Restart = outcome,
            };
        }, cancellationToken);
    }

    /// <summary>Validates and normalises a configuration (clone). Throws <c>invalid_request</c> / <c>provider_unavailable</c>.</summary>
    private ProtectionConfiguration ValidateConfiguration(ProtectionConfiguration input)
    {
        var configuration = new ProtectionConfiguration
        {
            Provider = (input.Provider ?? ProviderSelector.Auto).Trim().ToLowerInvariant(),
            DisableFastStartup = input.DisableFastStartup,
            InitialMode = input.InitialMode,
            ServicingMode = input.ServicingMode,
            ExclusionPresets = input.ExclusionPresets?.Select(p => p.Trim()).ToList(),
            FileExclusions = (input.FileExclusions ?? new List<string>()).ToList(),
            RegistryExclusions = (input.RegistryExclusions ?? new List<string>()).ToList(),
        };

        if (!ProviderSelector.IsValidPreference(configuration.Provider))
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, $"provider must be auto, uwf or native (got '{input.Provider}').");
        }

        var seen = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
        foreach (VolumeConfig volume in input.Volumes ?? new List<VolumeConfig>())
        {
            string? drive = NormalizeVolume(volume.Volume);
            if (drive is null)
            {
                throw new FreezeException(ErrorCodes.InvalidRequest, $"'{volume.Volume}' is not a drive letter such as C:.");
            }

            if (!seen.Add(drive))
            {
                throw new FreezeException(ErrorCodes.InvalidRequest, $"volume {drive} is listed twice.");
            }

            configuration.Volumes.Add(new VolumeConfig { Volume = drive, Protect = volume.Protect, RemoveLayout = volume.RemoveLayout && !volume.Protect });
        }

        if (input.Overlay is { } overlay)
        {
            configuration.Overlay = ValidateOverlay(overlay);
        }

        if (configuration.FileExclusions.Count > 256 || configuration.RegistryExclusions.Count > 256)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "At most 256 file and 256 registry exclusions are accepted.");
        }

        if (configuration.FileExclusions.Concat(configuration.RegistryExclusions).Any(e => string.IsNullOrWhiteSpace(e) || e.Length > 1024))
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "Exclusions must be non-empty strings of at most 1024 characters.");
        }

        foreach (string preset in configuration.ExclusionPresets ?? new List<string>())
        {
            if (!ExclusionPresets.IsKnown(preset))
            {
                throw new FreezeException(ErrorCodes.InvalidRequest,
                    $"Unknown exclusion preset '{preset}'. Known presets: {string.Join(", ", ExclusionPresets.Names)}.");
            }
        }

        configuration.PersistentSpaces = ValidatePersistentSpaces(input.PersistentSpaces);
        configuration.HostSpace = ValidateHostSpace(input.HostSpace);
        configuration.Baseline = ValidateBaseline(input.Baseline);

        if (configuration.InitialMode is { } initial)
        {
            if (initial is not (RequestedMode.Frozen or RequestedMode.Thawed or RequestedMode.ThawedLocked or RequestedMode.AuditOnly))
            {
                throw new FreezeException(ErrorCodes.InvalidRequest, "initial_mode must be frozen, thawed, thawed_locked or audit_only.");
            }

            if (initial == RequestedMode.ThawedLocked && _deps.SessionRestrictor is null)
            {
                throw new FreezeException(ErrorCodes.InvalidRequest, "thawed_locked is not supported in this build.");
            }

            if (initial == RequestedMode.AuditOnly && _deps.ChangeAuditor is null)
            {
                throw new FreezeException(ErrorCodes.InvalidRequest, "audit_only is not supported in this build.");
            }

            if (initial == RequestedMode.Frozen && configuration.Volumes.Count > 0 && !configuration.Volumes.Any(v => v.Protect))
            {
                throw new FreezeException(ErrorCodes.InvalidRequest, "initial_mode frozen needs at least one volume with protect=true.");
            }
        }

        return configuration;
    }

    private static HostSpaceConfig? ValidateHostSpace(HostSpaceConfig? input)
    {
        if (input is null)
        {
            return null;
        }

        if (input.CriticalFreeMb < 1024 || input.CriticalFreeMb >= input.WarningFreeMb)
        {
            throw new FreezeException(ErrorCodes.InvalidConfig,
                $"host_space: critical_free_mb must be at least 1024 and below warning_free_mb (got critical {input.CriticalFreeMb}, warning {input.WarningFreeMb}).");
        }

        if (input.ReserveMb != 0 && (input.ReserveMb < 256 || input.ReserveMb > 1_048_576))
        {
            throw new FreezeException(ErrorCodes.InvalidConfig, $"host_space: reserve_mb must be 0 (off) or 256 to 1048576 (got {input.ReserveMb}).");
        }

        return new HostSpaceConfig { WarningFreeMb = input.WarningFreeMb, CriticalFreeMb = input.CriticalFreeMb, ReserveMb = input.ReserveMb };
    }

    private static BaselineConfig? ValidateBaseline(BaselineConfig? input)
    {
        if (input is null)
        {
            return null;
        }

        if (input.KeepVersions is < 1 or > 5)
        {
            throw new FreezeException(ErrorCodes.InvalidConfig, $"baseline: keep_versions must be 1 to 5 (got {input.KeepVersions}).");
        }

        return new BaselineConfig { KeepVersions = input.KeepVersions };
    }

    /// <summary>Gives the providers that take tunables from the policy the configuration's <c>host_space</c> and <c>baseline</c>.</summary>
    private void ApplyProviderTunables(ProtectionConfiguration? configuration)
    {
        foreach (IProviderTunables provider in _deps.Providers.OfType<IProviderTunables>())
        {
            provider.ApplyTunables(configuration?.HostSpace, configuration?.Baseline);
        }
    }

    /// <summary>Normalises and validates <c>persistent_spaces</c>: ids, sizes (64 MiB to 1 TiB), letters, at most 8 per host volume, no duplicates.</summary>
    private static List<PersistentSpaceConfig> ValidatePersistentSpaces(List<PersistentSpaceConfig>? input)
    {
        var result = new List<PersistentSpaceConfig>();
        var ids = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
        var letters = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
        foreach (PersistentSpaceConfig space in input ?? new List<PersistentSpaceConfig>())
        {
            string id = (space.Id ?? string.Empty).Trim();
            if (!Providers.Native.PersistentAreaPaths.IsValidSpaceId(id))
            {
                throw new FreezeException(ErrorCodes.InvalidRequest,
                    $"persistent_spaces: '{space.Id}' is not a valid id (1 to 32 letters, digits, dash or underscore; 'state' is reserved).");
            }

            if (!ids.Add(id))
            {
                throw new FreezeException(ErrorCodes.InvalidRequest, $"persistent_spaces: id '{id}' is listed twice.");
            }

            if (space.SizeMb < Providers.Native.PersistentAreaPaths.MinSpaceMb || space.SizeMb > Providers.Native.PersistentAreaPaths.MaxSpaceMb)
            {
                throw new FreezeException(ErrorCodes.InvalidRequest,
                    $"persistent_spaces: size_mb of '{id}' must be between {Providers.Native.PersistentAreaPaths.MinSpaceMb} and {Providers.Native.PersistentAreaPaths.MaxSpaceMb} (1 TiB).");
            }

            string? letter = null;
            if (!string.IsNullOrWhiteSpace(space.DriveLetter))
            {
                letter = NormalizeVolume(space.DriveLetter) ?? throw new FreezeException(ErrorCodes.InvalidRequest, $"persistent_spaces: '{space.DriveLetter}' is not a drive letter such as P:.");
                if (!letters.Add(letter))
                {
                    throw new FreezeException(ErrorCodes.InvalidRequest, $"persistent_spaces: drive letter {letter} is used twice.");
                }
            }

            string? host = null;
            if (!string.IsNullOrWhiteSpace(space.HostVolume))
            {
                host = NormalizeVolume(space.HostVolume) ?? throw new FreezeException(ErrorCodes.InvalidRequest, $"persistent_spaces: host_volume '{space.HostVolume}' is not a drive letter.");
            }

            if (space.Label is { Length: > 32 })
            {
                throw new FreezeException(ErrorCodes.InvalidRequest, $"persistent_spaces: the label of '{id}' is too long (32 characters at most).");
            }

            result.Add(new PersistentSpaceConfig
            {
                Id = id,
                Label = string.IsNullOrWhiteSpace(space.Label) ? null : space.Label.Trim(),
                SizeMb = space.SizeMb,
                DriveLetter = letter,
                Hidden = space.Hidden || letter is null,
                HostVolume = host,
            });
        }

        if (result.GroupBy(s => s.HostVolume ?? string.Empty, StringComparer.OrdinalIgnoreCase).Any(g => g.Count() > Providers.Native.PersistentAreaPaths.MaxSpacesPerVolume))
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, $"persistent_spaces: at most {Providers.Native.PersistentAreaPaths.MaxSpacesPerVolume} spaces per volume.");
        }

        return result;
    }

    private static OverlayConfig ValidateOverlay(OverlayConfig overlay)
    {
        const int MinSize = 128;
        const int MaxSize = 1_048_576;
        const int MinThreshold = 64;

        if (overlay.MaxSizeMb is { } size && (size < MinSize || size > MaxSize))
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, $"overlay.max_size_mb must be between {MinSize} and {MaxSize}.");
        }

        if (overlay.WarningThresholdMb is { } warning && (warning < MinThreshold || warning > MaxSize))
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, $"overlay.warning_threshold_mb must be between {MinThreshold} and {MaxSize}.");
        }

        if (overlay.CriticalThresholdMb is { } critical && (critical < MinThreshold || critical > MaxSize))
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, $"overlay.critical_threshold_mb must be between {MinThreshold} and {MaxSize}.");
        }

        if (overlay.WarningThresholdMb is { } w && overlay.CriticalThresholdMb is { } c && c <= w)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "overlay.critical_threshold_mb must be greater than overlay.warning_threshold_mb.");
        }

        if (overlay.MaxSizeMb is { } max)
        {
            if (overlay.CriticalThresholdMb is { } crit && crit > max)
            {
                throw new FreezeException(ErrorCodes.InvalidRequest, "overlay.critical_threshold_mb cannot exceed overlay.max_size_mb.");
            }

            if (overlay.WarningThresholdMb is { } warn && warn > max)
            {
                throw new FreezeException(ErrorCodes.InvalidRequest, "overlay.warning_threshold_mb cannot exceed overlay.max_size_mb.");
            }
        }

        return new OverlayConfig
        {
            Type = overlay.Type,
            MaxSizeMb = overlay.MaxSizeMb,
            WarningThresholdMb = overlay.WarningThresholdMb,
            CriticalThresholdMb = overlay.CriticalThresholdMb,
        };
    }

    private async Task<ProtectionConfiguration> DefaultConfigurationAsync(CancellationToken cancellationToken)
    {
        await Task.CompletedTask.ConfigureAwait(false);
        return new ProtectionConfiguration
        {
            Provider = ProviderSelector.Auto,
            Volumes = [new VolumeConfig { Volume = _deps.Platform.SystemDrive.ToUpperInvariant(), Protect = true }],
        };
    }

    /// <summary>
    /// The provider for a request. A thaw (nothing is protected afterwards) must always be possible: when the NATIVE driver is not installed nothing can be
    /// protected now or next session, so the native provider serves the request as a verified no-op (it removes leftover volume values; the dangling filter
    /// heal has already run). A request that would protect a volume still needs an available provider.
    /// </summary>
    private IProtectionProvider ProviderForRequest(ProviderSelection selection, bool wouldProtect)
    {
        if (selection.Active is null && !wouldProtect
            && selection.PrimaryCapability is { } unavailable
            && BehaviorOf(unavailable.Id).ThawServedWhenReason is { } thawReason && unavailable.Reason == thawReason
            && selection.Requested == unavailable.Id
            && _deps.Providers.FirstOrDefault(p => p.Id == unavailable.Id) is { } native)
        {
            Emit("driver_not_installed_thaw", EventSeverity.Info, new Dictionary<string, object?>
            {
                ["note"] = "the native driver is not installed, so nothing is protected now or next session; the thaw is a verified no-op",
            });
            return native;
        }

        return selection.RequireProvider();
    }

    /// <summary>
    /// Lets each provider repair what could do harm without it (native: a volume filter entry whose driver is missing keeps the volume from starting).
    /// Runs at start and before a configuration. Never throws.
    /// </summary>
    private async Task HealProvidersAsync(CancellationToken cancellationToken)
    {
        foreach (IProtectionProvider provider in _deps.Providers)
        {
            try
            {
                ProviderRepairResult repair = await provider.RepairAsync(cancellationToken).ConfigureAwait(false);
                if (repair.Removed.Count > 0)
                {
                    Emit("driver_filter_removed", EventSeverity.Warning, new Dictionary<string, object?>
                    {
                        ["provider"] = provider.Id,
                        ["devices"] = repair.Removed.ToArray(),
                        ["note"] = "the driver is not installed; its filter entry was removed from these volume devices so they can start",
                    });
                }

                if (repair.Failed.Count > 0)
                {
                    Emit("provider_error", EventSeverity.Critical, new Dictionary<string, object?>
                    {
                        ["message"] = $"the {provider.Id} filter entry could not be removed from: {string.Join(", ", repair.Failed)}",
                    });
                }
            }
            catch (Exception ex) when (ex is not OperationCanceledException)
            {
                Emit("provider_error", EventSeverity.Warning, new Dictionary<string, object?> { ["message"] = $"{provider.Id} repair failed: {ex.Message}" });
            }
        }
    }

    /// <summary>The behaviours of a provider: the registered instance's, else the catalog's (never keyed on an id in the engine).</summary>
    private ProviderBehavior BehaviorOf(string providerId) =>
        _deps.Providers.FirstOrDefault(p => p.Id == providerId)?.Behavior ?? ProviderCatalog.BehaviorFor(providerId);

    private async Task<ProviderSelection> TryInstallFeatureAsync(ProviderSelection selection, ProtectionConfiguration configuration, bool wouldProtect, CancellationToken cancellationToken)
    {
        ProviderCapability? primary = selection.PrimaryCapability;
        IProtectionProvider? candidate = primary is null ? null : _deps.Providers.FirstOrDefault(p => p.Id == primary.Id);
        if (primary is null || candidate is null)
        {
            return selection;
        }

        ProviderBehavior behavior = candidate.Behavior;
        bool requestMatches = behavior.InstallRequiresExplicitSelection
            ? selection.Requested == primary.Id
            : selection.Requested == ProviderSelector.Auto || selection.Requested == primary.Id;
        if (behavior.PrerequisiteReason is { } reason && primary.Reason == reason && requestMatches
            && (!behavior.InstallOnlyWhenProtecting || wouldProtect)
            && (!behavior.InstallRequiresBundledPackage
                || (primary.Details.TryGetValue("driver_package_bundled", out object? bundled) && bundled is true)))
        {
            Emit("feature_install_requested", EventSeverity.Info, new Dictionary<string, object?> { ["feature"] = behavior.PrerequisiteName ?? primary.Id });
            ProviderOpResult install = await candidate.EnsureFeatureInstalledAsync(cancellationToken).ConfigureAwait(false);
            if (!install.Success)
            {
                throw ProviderFailure(install);
            }

            return await _selector.SelectAsync(configuration.Provider, cancellationToken).ConfigureAwait(false);
        }

        return selection;
    }

    private void DisableFastStartup(List<string> applied, List<string> warnings)
    {
        try
        {
            int? current = _deps.Registry.GetDword(FastStartupKey, "HiberbootEnabled");
            if (current != 0)
            {
                _deps.Registry.SetValue(FastStartupKey, "HiberbootEnabled", 0, RegistryValueType.DWord);
            }

            int? readBack = _deps.Registry.GetDword(FastStartupKey, "HiberbootEnabled");
            if (readBack != 0)
            {
                warnings.Add("fast startup could not be confirmed as disabled");
                return;
            }

            applied.Add(current == 0 ? "fast startup already disabled" : "fast startup disabled");
            if (_deps.Registry.GetDword(FastStartupPolicyKey, "HiberbootEnabled") == 1)
            {
                warnings.Add("a Group Policy forces fast startup on and overrides this setting");
            }
        }
        catch (Exception ex) when (ex is UnauthorizedAccessException or System.Security.SecurityException or IOException)
        {
            throw new FreezeException(ErrorCodes.NotElevated, $"Fast startup could not be disabled: {ex.Message}");
        }
    }

    /// <summary>What a configuration does to the overlay: what was requested (verified by readback) and what the provider is asked to change.</summary>
    /// <param name="Requested">The overlay of the configuration, as validated. The readback verifies all of it.</param>
    /// <param name="Change">What the provider is asked to change; <c>null</c> when nothing is left to ask.</param>
    /// <param name="TypeAndSizeUnchanged">
    /// The request carried a type and/or a size that already is what the next session uses, so they were left out of
    /// <paramref name="Change"/> (the write filter is on in this session and would refuse to set them again).
    /// </param>
    private sealed record OverlayPlan(OverlayConfig Requested, OverlayRequest? Change, bool TypeAndSizeUnchanged);

    /// <summary>
    /// Plans the overlay part of a configuration. Overlay type and size can only change while the write filter is off in the current
    /// session, so when the request carries one of them the provider is read first:
    /// <list type="bullet">
    /// <item>the filter is on in the current session and the requested value equals the next-session value: the value is left out of
    /// the provider request (it already is what was asked for); thresholds still apply;</item>
    /// <item>the filter is on and a requested value differs from the next-session value, or that value cannot be read: refused with
    /// <c>state_conflict</c>, before the caller has changed anything;</item>
    /// <item>the filter is off in the current session (or the provider could not say): the request goes to the provider as it is.
    /// The provider checks the filter itself, and the readback afterwards verifies the result.</item>
    /// </list>
    /// </summary>
    private async Task<OverlayPlan> PlanOverlayAsync(
        IProtectionProvider provider, ProtectionConfiguration configuration, OverlayConfig requested, CancellationToken cancellationToken)
    {
        OverlayType? type = requested.Type;
        int? size = requested.MaxSizeMb;
        bool unchanged = false;

        if (type is not null || size is not null)
        {
            ProviderState state = await ReadFreshAsync(provider, VolumesToRead(configuration), cancellationToken).ConfigureAwait(false);
            if (state.FilterCurrent == true && provider.OverlayChangeNeedsFilterOff)
            {
                OverlayProviderState? next = state.Overlay;
                string? nextTypeName = next?.NextType is { } nextType ? OverlayName(nextType) : null;
                string? nextSizeName = next?.NextMaxSizeMb is { } nextSize ? $"{nextSize} MB" : null;
                var conflicts = new List<(string Setting, string Requested, string? NextSession)>();

                if (requested.Type is { } wantedType)
                {
                    if (next?.NextType == wantedType)
                    {
                        type = null;
                    }
                    else
                    {
                        conflicts.Add(("type", OverlayName(wantedType), nextTypeName));
                    }
                }

                if (requested.MaxSizeMb is { } wantedSize)
                {
                    if (next?.NextMaxSizeMb == wantedSize)
                    {
                        size = null;
                    }
                    else
                    {
                        conflicts.Add(("size", $"{wantedSize} MB", nextSizeName));
                    }
                }

                if (conflicts.Count > 0)
                {
                    string list = string.Join("; ", conflicts.Select(c => c.NextSession is null
                        ? $"{c.Setting} {c.Requested} (the {c.Setting} configured for the next session could not be read)"
                        : $"{c.Setting} {c.Requested} (the next session has {c.NextSession})"));
                    throw new FreezeException(ErrorCodes.StateConflict,
                        "The overlay type and size can only be changed while the write filter is off in the current session (for example during a maintenance window), "
                        + $"and it is on now. Requested: {list}. Nothing was changed; leave type and size out of the configuration, or send the values that are already configured.",
                        new Dictionary<string, object?>
                        {
                            ["filter_enabled_in_current_session"] = true,
                            ["conflicts"] = conflicts.Select(c => new { setting = c.Setting, requested = c.Requested, next_session = c.NextSession }).ToArray(),
                        });
                }

                // Nothing differs: whatever was requested is already configured for the next session.
                unchanged = true;
            }
        }

        var change = new OverlayRequest(type, size, requested.WarningThresholdMb, requested.CriticalThresholdMb);
        bool nothingToChange = change.Type is null && change.MaxSizeMb is null && change.WarningThresholdMb is null && change.CriticalThresholdMb is null;
        return new OverlayPlan(requested, nothingToChange ? null : change, unchanged);
    }

    private static string OverlayName(OverlayType type) => type switch
    {
        OverlayType.Ram => "ram",
        OverlayType.Disk => "disk",
        _ => type.ToString().ToLowerInvariant(),
    };

    private async Task ApplyOverlayAsync(IProtectionProvider provider, OverlayPlan plan, List<string> warnings, CancellationToken cancellationToken)
    {
        OverlayConfig overlay = plan.Requested;
        if (plan.Change is { } change)
        {
            ProviderOpResult result = await provider.ConfigureOverlayAsync(change, cancellationToken).ConfigureAwait(false);
            if (!result.Success)
            {
                throw ProviderFailure(result);
            }
        }

        // Everything that was requested is verified, including a type or size that was left out of the provider request.
        ProviderState state = await ReadFreshAsync(provider, VolumesToRead(_state.Configuration), cancellationToken).ConfigureAwait(false);
        OverlayProviderState? actual = state.Overlay;
        if (actual is null)
        {
            throw new FreezeException(ErrorCodes.VerificationFailed, "The overlay settings could not be read back from the provider.");
        }

        if (overlay.Type is { } type && actual.NextType != type)
        {
            throw new FreezeException(ErrorCodes.VerificationFailed, $"The overlay type was not applied (next session: {actual.NextType?.ToString() ?? "unknown"}).");
        }

        if (overlay.MaxSizeMb is { } size && actual.NextMaxSizeMb != size)
        {
            throw new FreezeException(ErrorCodes.VerificationFailed, $"The overlay size was not applied (next session: {actual.NextMaxSizeMb?.ToString() ?? "unknown"} MB).");
        }

        // Thresholds are readable for the current session only; a difference means they apply from the next session.
        if (overlay.WarningThresholdMb is { } warning && actual.WarningThresholdMb != warning)
        {
            warnings.Add($"warning threshold reads back as {actual.WarningThresholdMb?.ToString() ?? "unknown"} MB (expected {warning}); it applies from the next session");
        }

        if (overlay.CriticalThresholdMb is { } critical && actual.CriticalThresholdMb != critical)
        {
            warnings.Add($"critical threshold reads back as {actual.CriticalThresholdMb?.ToString() ?? "unknown"} MB (expected {critical}); it applies from the next session");
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Applying a mode to the provider (next session) with readback verification
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>The volumes a mode change touches: configured ones, or the system drive when nothing is configured.</summary>
    private IReadOnlyList<VolumeConfig> EffectiveVolumes(ProtectionConfiguration? configuration)
    {
        var list = configuration?.Volumes.Select(v => new VolumeConfig { Volume = v.Volume.ToUpperInvariant(), Protect = v.Protect }).ToList()
            ?? new List<VolumeConfig>();
        if (list.Count == 0)
        {
            list.Add(new VolumeConfig { Volume = _deps.Platform.SystemDrive.ToUpperInvariant(), Protect = true });
        }

        return list;
    }

    /// <summary>
    /// Configures the NEXT session for <paramref name="mode"/> and reads it back. <c>frozen</c>: exclusions ensured and verified first,
    /// then volumes protected and the filter enabled. Every other mode: filter disabled and the configured volumes unprotected.
    /// Throws <c>verification_failed</c> unless the provider confirms the result (unknown is a failure, never a pass).
    /// </summary>
    private async Task<ProviderState> ApplyModeAsync(
        IProtectionProvider provider,
        RequestedMode mode,
        ProtectionConfiguration configuration,
        EngineState working,
        bool ensureExclusions,
        CancellationToken cancellationToken,
        int? thawRestarts = null)
    {
        bool frozen = mode == RequestedMode.Frozen;
        IReadOnlyList<VolumeConfig> volumes = EffectiveVolumes(configuration);
        if (frozen && !volumes.Any(v => v.Protect))
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "No volume is configured for protection (protect=true).");
        }

        if (frozen && ensureExclusions)
        {
            await EnsureExclusionsAsync(provider, configuration, working, cancellationToken).ConfigureAwait(false);
        }

        Dictionary<string, bool> protection = volumes.ToDictionary(v => v.Volume, v => frozen && v.Protect, StringComparer.OrdinalIgnoreCase);
        // The mode and the restart count travel with the request: the native provider writes them into the control block of each volume.
        int? restarts = mode == RequestedMode.ThawedRestarts ? thawRestarts ?? working.ThawRestartsRemaining : null;
        ProviderOpResult result = await provider.ConfigureNextSessionAsync(
            new NextSessionRequest(frozen, protection) { Mode = mode, ThawRestarts = restarts }, cancellationToken).ConfigureAwait(false);
        if (!result.Success)
        {
            throw ProviderFailure(result);
        }

        var toRead = VolumesToRead(configuration).Concat(protection.Keys).Distinct(StringComparer.OrdinalIgnoreCase).ToList();
        ProviderState state = await ReadFreshAsync(provider, toRead, cancellationToken).ConfigureAwait(false);
        VerifyNextSession(state, frozen, protection);
        return state;
    }

    private static void VerifyNextSession(ProviderState state, bool frozen, IReadOnlyDictionary<string, bool> protection)
    {
        if (state.Outcome == ProbeOutcome.Failed)
        {
            throw new FreezeException(ErrorCodes.VerificationFailed, $"The next session configuration could not be read back: {state.Error}");
        }

        if (state.FilterNext is null)
        {
            throw new FreezeException(ErrorCodes.VerificationFailed, "The next session state of the write filter could not be read back.");
        }

        if (state.FilterNext != frozen)
        {
            throw new FreezeException(ErrorCodes.VerificationFailed,
                $"The write filter is configured {(state.FilterNext == true ? "on" : "off")} for the next session but {(frozen ? "on" : "off")} was requested.");
        }

        foreach ((string volume, bool expected) in protection)
        {
            bool? actual = state.FindVolume(volume)?.ProtectedNext;
            if (actual is null)
            {
                throw new FreezeException(ErrorCodes.VerificationFailed, $"The next session protection of {volume} could not be read back.");
            }

            if (actual != expected)
            {
                throw new FreezeException(ErrorCodes.VerificationFailed,
                    $"Volume {volume} is {(actual == true ? "protected" : "unprotected")} for the next session but {(expected ? "protected" : "unprotected")} was requested.");
            }
        }
    }

    /// <summary>
    /// Makes the provider's NEXT session exclusion set contain everything the configuration needs - the engine's own state, events,
    /// logs and secrets directories first - and verifies it by readback. Only exclusions the engine added earlier are ever removed.
    /// Returns warnings (entries skipped because their directory does not exist and is not DMS owned).
    /// </summary>
    private async Task<IReadOnlyList<string>> EnsureExclusionsAsync(
        IProtectionProvider provider,
        ProtectionConfiguration configuration,
        EngineState working,
        CancellationToken cancellationToken)
    {
        bool? domainJoined = (await GetFactsAsync(cancellationToken).ConfigureAwait(false)).DomainJoined;
        ExclusionPlan plan = _planner.Plan(configuration, domainJoined, _deps.Layout);

        if (!provider.SupportsExclusions)
        {
            return EnsureExclusionsWithoutProvider(provider, configuration, working, plan);
        }

        foreach (string directory in plan.DirectoriesToCreate)
        {
            try
            {
                if (!_deps.FileSystem.DirectoryExists(directory))
                {
                    _deps.FileSystem.CreateDirectory(directory);
                }
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                throw new FreezeException(ErrorCodes.InternalError, $"Cannot create the exclusion directory '{directory}': {ex.Message}");
            }
        }

        var drives = VolumesToRead(configuration)
            .Concat(plan.Files.Select(f => f.Path[..2].ToUpperInvariant()))
            .Distinct(StringComparer.OrdinalIgnoreCase)
            .ToList();

        ProviderState before = await ReadFreshAsync(provider, drives, cancellationToken).ConfigureAwait(false);
        var addFiles = plan.Files.Where(f => !ProviderStateAnalysis.ContainsPath(before.Exclusions.FilesNext, f.Path)).ToList();
        var addRegistry = plan.Registry.Where(r => !ProviderStateAnalysis.ContainsPath(before.Exclusions.RegistryNext, r.Path)).ToList();

        if (addFiles.Count + addRegistry.Count > 0)
        {
            ProviderOpResult added = await provider.AddExclusionsAsync(addFiles.Concat(addRegistry).ToList(), cancellationToken).ConfigureAwait(false);
            if (!added.Success)
            {
                throw ProviderFailure(added);
            }
        }

        // Remove exclusions this engine added earlier that the configuration no longer wants (never foreign ones).
        var staleFiles = working.ManagedFileExclusions
            .Where(path => !plan.Files.Any(f => string.Equals(f.Path, path, StringComparison.OrdinalIgnoreCase))).ToList();
        var staleRegistry = working.ManagedRegistryExclusions
            .Where(path => !plan.Registry.Any(r => string.Equals(r.Path, path, StringComparison.OrdinalIgnoreCase))).ToList();
        if (staleFiles.Count + staleRegistry.Count > 0)
        {
            ProviderOpResult removed = await provider.RemoveExclusionsAsync(
                staleFiles.Select(p => new ExclusionEntry(ExclusionKind.File, p)).Concat(staleRegistry.Select(p => new ExclusionEntry(ExclusionKind.Registry, p))).ToList(),
                cancellationToken).ConfigureAwait(false);
            if (!removed.Success)
            {
                throw ProviderFailure(removed);
            }
        }

        ProviderState after = await ReadFreshAsync(provider, drives, cancellationToken).ConfigureAwait(false);
        if (after.Outcome == ProbeOutcome.Failed)
        {
            throw new FreezeException(ErrorCodes.VerificationFailed, $"The exclusions could not be read back: {after.Error}");
        }

        foreach (ExclusionEntry entry in plan.Files)
        {
            if (!ProviderStateAnalysis.ContainsPath(after.Exclusions.FilesNext, entry.Path))
            {
                throw new FreezeException(ErrorCodes.VerificationFailed,
                    $"The exclusion '{entry.Path}' is not in place for the next session{(entry.EngineRequired ? " (the engine's own data directory: protection is not enabled without it)" : string.Empty)}.");
            }
        }

        foreach (ExclusionEntry entry in plan.Registry)
        {
            if (!ProviderStateAnalysis.ContainsPath(after.Exclusions.RegistryNext, entry.Path))
            {
                throw new FreezeException(ErrorCodes.VerificationFailed, $"The registry exclusion '{entry.Path}' is not in place for the next session.");
            }
        }

        working.ManagedFileExclusions = plan.Files.Select(f => f.Path).ToList();
        working.ManagedRegistryExclusions = plan.Registry.Select(r => r.Path).ToList();
        return plan.Skipped;
    }

    /// <summary>
    /// The exclusion step for a block level provider (native) that cannot exclude anything. An exclusion only matters on a volume that is
    /// write-protected, so entries on volumes that are not protected (the system volume, where the engine keeps its state, is never protected
    /// by the native provider) are already persistent and need nothing. An entry on a volume the configuration protects is refused: it could not
    /// be honoured and the data would be lost at the next restart. Registry exclusions live on the system volume and are likewise moot.
    /// </summary>
    private IReadOnlyList<string> EnsureExclusionsWithoutProvider(
        IProtectionProvider provider, ProtectionConfiguration configuration, EngineState working, ExclusionPlan plan)
    {
        foreach (string directory in plan.DirectoriesToCreate)
        {
            try
            {
                if (!_deps.FileSystem.DirectoryExists(directory))
                {
                    _deps.FileSystem.CreateDirectory(directory);
                }
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                throw new FreezeException(ErrorCodes.InternalError, $"Cannot create the directory '{directory}': {ex.Message}");
            }
        }

        var protectedDrives = configuration.Volumes.Where(v => v.Protect).Select(v => v.Volume.ToUpperInvariant()).ToHashSet(StringComparer.OrdinalIgnoreCase);

        // The engine's own directories on a volume the provider protects are kept durable by the provider itself (the native state space), and a
        // preset entry on such a volume is volatile but not a reason to refuse: the preset is a default, not something the operator asked for.
        // Anything the operator listed explicitly is still refused.
        var onProtected = plan.Files
            .Where(f => protectedDrives.Contains(f.Path[..2]))
            .Where(f => !(f.EngineRequired && provider.CanPersistEngineData(f.Path)))
            .Where(f => !f.Source.StartsWith("preset:", StringComparison.Ordinal))
            .ToList();
        var volatilePresets = plan.Files
            .Where(f => protectedDrives.Contains(f.Path[..2]) && f.Source.StartsWith("preset:", StringComparison.Ordinal))
            .Where(f => !provider.CanPersistEngineData(f.Path)) // a preset directory the provider keeps durable (vhdx: junction into the host volume) is not volatile
            .Select(f => f.Path)
            .ToList();
        if (onProtected.Count > 0)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest,
                $"The {provider.Id} provider cannot exclude paths from protection, and these exclusions are on volumes the configuration protects: "
                + string.Join("; ", onProtected.Select(f => f.Path))
                + ". Anything written there is lost at the next restart. Remove the exclusions, or do not protect that volume.",
                new Dictionary<string, object?>
                {
                    ["reason"] = "exclusion_on_protected_volume",
                    ["paths"] = onProtected.Select(f => f.Path).ToArray(),
                });
        }

        var warnings = new List<string>(plan.Skipped);
        if (volatilePresets.Count > 0)
        {
            warnings.Add($"the {provider.Id} provider has no exclusions: these preset directories are on a protected volume and do not survive a restart: {string.Join("; ", volatilePresets)}");
        }

        if (plan.Files.Count + plan.Registry.Count > 0)
        {
            warnings.Add($"the {provider.Id} provider has no exclusions: {plan.Files.Count} file and {plan.Registry.Count} registry exclusion(s) are on volumes that are not protected "
                + "(or in the registry, which is on the unprotected system volume), so they persist without being excluded");
        }

        // Nothing was added to the provider, so nothing is managed by the engine.
        working.ManagedFileExclusions = new List<string>();
        working.ManagedRegistryExclusions = new List<string>();
        return warnings;
    }

    private static FreezeException ProviderFailure(ProviderOpResult result)
    {
        var details = new Dictionary<string, object?> { ["steps"] = result.Steps.Select(s => new { step = s.Name, ok = s.Ok, detail = s.Detail }).ToArray() };
        if (result.Details is not null)
        {
            foreach (var pair in result.Details)
            {
                details[pair.Key] = pair.Value;
            }
        }

        return new FreezeException(result.ErrorCode ?? ErrorCodes.InternalError, result.Message ?? "The provider operation failed.", details);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Validation helpers
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>Normalises <c>C</c>, <c>c:</c> and <c>C:\</c> to <c>C:</c>; returns <c>null</c> for anything else.</summary>
    internal static string? NormalizeVolume(string? value)
    {
        if (string.IsNullOrWhiteSpace(value))
        {
            return null;
        }

        string text = value.Trim().TrimEnd('\\');
        if (text.Length == 1 && char.IsAsciiLetter(text[0]))
        {
            return char.ToUpperInvariant(text[0]) + ":";
        }

        return Regex.IsMatch(text, "^[A-Za-z]:$", RegexOptions.CultureInvariant) ? text.ToUpperInvariant() : null;
    }

    private RestartRequest ValidateRestart(RestartRequest? restart)
    {
        if (restart is null || restart.When == RestartWhen.None)
        {
            return RestartRequest.None;
        }

        if (restart.DelaySeconds < 0 || restart.DelaySeconds > 3600)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "restart.delay_seconds must be between 0 and 3600.");
        }

        if (restart.Message is { Length: > ShutdownRestartExecutor.MaxMessageLength })
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, $"restart.message is too long ({ShutdownRestartExecutor.MaxMessageLength} characters at most).");
        }

        return restart;
    }
}
