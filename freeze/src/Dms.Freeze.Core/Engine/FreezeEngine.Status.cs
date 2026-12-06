using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Exclusions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Reporting;

namespace Dms.Freeze.Core.Engine;

public sealed partial class FreezeEngine
{
    // ------------------------------------------------------------------------------------------------------------
    // Status report (source=engine) and diagnostics (preflight checklist)
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>Builds the contract section 2 report from the engine state and a provider readback.</summary>
    public async Task<ProtectionReport> GetStatusAsync(StatusRequest request, CancellationToken cancellationToken)
    {
        EnsureInitialised();
        EngineState state = _state;

        ProviderSelection selection = await _selector.SelectAsync(PreferredProvider(state), cancellationToken).ConfigureAwait(false);
        ProviderState? providerState = null;
        if (selection.Active is not null && !_stateCorrupt)
        {
            providerState = await GetCachedProviderStateAsync(selection.Active, request.Refresh, cancellationToken).ConfigureAwait(false);
        }

        SystemFacts facts = await GetFactsAsync(cancellationToken).ConfigureAwait(false);
        IReadOnlyList<string> volumes = VolumesToRead(state.Configuration);
        IReadOnlyDictionary<string, string>? bitlocker = await GetBitLockerAsync(volumes, cancellationToken).ConfigureAwait(false);

        int maxEvents = Math.Clamp(request.MaxEvents, 0, Events.EventStore.MaxEventsPerReport);
        IReadOnlyList<EngineEvent> events = request.IncludeEvents ? _events.GetUnacked(maxEvents) : Array.Empty<EngineEvent>();

        var extra = new List<ReportError>();
        if (state.Maintenance?.LastError is { Length: > 0 } maintenanceError)
        {
            extra.Add(new ReportError { Code = ErrorCodes.InternalError, Message = $"maintenance: {maintenanceError}", Severity = EventSeverity.Warning });
        }

        if (selection.OverriddenRequest is { } overridden)
        {
            extra.Add(new ReportError
            {
                Code = ErrorCodes.ProviderConflict,
                Message = $"The configured provider '{overridden}' conflicts with the DMS native layout Windows is running from. The {selection.Active!.Id} provider is authoritative and '{overridden}' is not acted on; fix the configuration.",
                Severity = EventSeverity.Warning,
            });
        }

        foreach (ProviderProblem problem in providerState?.Problems ?? Array.Empty<ProviderProblem>())
        {
            extra.Add(new ReportError { Code = problem.Code, Message = problem.Message, Severity = problem.Critical ? EventSeverity.Critical : EventSeverity.Warning });
        }

        // A restart the engine wants and has not made (blocked by the loop guard, or waiting for the users to sign out) is said out loud, never dropped silently.
        object? pendingRestart = PendingRestartReport(state, out string? pendingText);
        if (pendingText is not null)
        {
            extra.Add(new ReportError { Code = ErrorCodes.RestartPending, Message = pendingText, Severity = EventSeverity.Warning });
        }

        // C-2/C-5: when the filter is active in this session, the engine's directories must be excluded in THIS session.
        if (selection.Active is not null && !_stateCorrupt)
        {
            ReportError? notDurable = DurabilityError(StateDurability.Evaluate(providerState, EngineDirectories()), providerState);
            if (notDurable is not null)
            {
                extra.Add(notDurable);
            }
        }

        ProtectionReport built = ReportBuilder.Build(new ReportInputs
        {
            Now = _clock.UtcNow,
            Source = ReportSource.Engine,
            Engine = new EngineInfo
            {
                Installed = true,
                Reachable = true,
                Version = _deps.Version,
                ApiVersion = ApiVersion,
                InstallId = state.InstallId,
                OperatingMode = state.OperatingMode,
            },
            State = state,
            StateCorrupt = _stateCorrupt,
            Capabilities = selection.Capabilities,
            ActiveCapability = selection.ActiveCapability,
            ProviderState = providerState,
            Facts = facts,
            BitLocker = bitlocker,
            VolumeFacts = _deps.SystemInfo.GetVolumeFacts,
            SystemDrive = _deps.Platform.SystemDrive,
            Events = events,
            RecoveryKey = request.IncludeRecoveryKey ? _secrets?.GetDelivery() : null,
            ExtraErrors = extra,
        });

        if (pendingRestart is not null && selection.Active is not null && built.Providers.FirstOrDefault(p => p.Id == selection.Active.Id) is { } activeProvider)
        {
            activeProvider.Details["pending_restart"] = pendingRestart;
        }

        if (_stateSpaceUnavailable)
        {
            // Not "the state file is corrupt": the state is fine, it is just not reachable. Say so, once, as the critical error the contract defines.
            built.Errors.RemoveAll(e => e.Message.StartsWith("The engine state file is corrupt", StringComparison.Ordinal));
            built.Errors.Insert(0, new ReportError
            {
                Code = ErrorCodes.StateSpaceUnavailable,
                Message = "The state space could not be attached, so the engine's and the agent's state are not reachable and every change is refused: " + string.Join("; ", _stateProblems),
                Severity = EventSeverity.Critical,
            });
        }

        return built;
    }

    /// <summary>
    /// <c>details.pending_restart</c> of the active provider: <c>{ reason, blocked_by, since }</c> for a restart the engine wants and has not made (a deferred intent, or one the loop guard blocked),
    /// with the plain text of the <c>restart_pending</c> warning. <c>null</c> when no restart is waiting.
    /// </summary>
    private static object? PendingRestartReport(EngineState state, out string? text)
    {
        text = null;
        string? reason = state.PendingRestart?.Reason ?? state.BlockedRestart?.Reason;
        if (reason is null)
        {
            return null;
        }

        string blockedBy = state.PendingRestart?.BlockedBy ?? state.BlockedRestart?.BlockedBy ?? "pending";
        DateTimeOffset since = state.BlockedRestart?.Since ?? state.PendingRestart!.RequestedAt;
        string why = blockedBy switch
        {
            "restart_loop_guard" => " The automatic restart was held back by the restart-loop guard; restart the PC now (or ask the dashboard to).",
            "users_signed_in" => " It happens when nobody is signed in; restart the PC now (or ask the dashboard to) to do it sooner.",
            _ => " It is about to happen; restart the PC now to do it sooner.",
        };
        text = $"The PC must restart to finish {reason}.{why}";
        return new Dictionary<string, object?> { ["reason"] = reason, ["blocked_by"] = blockedBy, ["since"] = FreezeJson.FormatTimestamp(since) };
    }

    /// <summary>The preflight checklist plus events and a log tail (<c>protection_diagnostics</c>).</summary>
    public async Task<DiagnosticsResult> DiagnosticsAsync(DiagnosticsRequest request, CancellationToken cancellationToken)
    {
        EnsureInitialised();
        EngineState state = _state;
        var result = new DiagnosticsResult();

        ProviderSelection selection = await _selector.SelectAsync(PreferredProvider(state), cancellationToken).ConfigureAwait(false);
        ProviderState? provider = selection.Active is not null && !_stateCorrupt
            ? await GetCachedProviderStateAsync(selection.Active, refresh: true, cancellationToken).ConfigureAwait(false)
            : null;
        SystemFacts facts = await GetFactsAsync(cancellationToken).ConfigureAwait(false);

        result.Preflight = BuildPreflight(state, selection, provider, facts);
        if (request.IncludeEvents)
        {
            result.Events = _events.GetRecent(Math.Clamp(request.MaxEvents, 1, 1000), includeAcked: true).ToList();
        }

        if (request.IncludeLogTail && _deps.LogTail is { } tail)
        {
            result.EngineLogTail = tail(Math.Clamp(request.LogTailLines, 1, 1000)).ToList();
        }

        return result;
    }

    private List<PreflightCheck> BuildPreflight(EngineState state, ProviderSelection selection, ProviderState? provider, SystemFacts facts)
    {
        var checks = new List<PreflightCheck>();
        bool frozenIntent = state.RequestedMode == RequestedMode.Frozen
            || provider?.FilterNext == true
            || state.Configuration?.InitialMode == RequestedMode.Frozen;

        checks.Add(_deps.Platform.IsWindows
            ? PreflightCheck.Pass("windows", "running on Windows")
            : PreflightCheck.Fail("windows", "not a Windows host"));

        checks.Add(_deps.SystemInfo.IsProcessElevated()
            ? PreflightCheck.Pass("elevation", $"running as {_deps.SystemInfo.CurrentIdentityName()} with administrative rights")
            : PreflightCheck.Fail("elevation", $"{_deps.SystemInfo.CurrentIdentityName()} is not elevated; the engine must run as SYSTEM"));

        foreach (ProviderCapability capability in selection.Capabilities)
        {
            if (capability.Available)
            {
                checks.Add(PreflightCheck.Pass($"provider_{capability.Id}", "available"));
            }
            else if (BehaviorOf(capability.Id).AdvisoryInPreflight)
            {
                checks.Add(PreflightCheck.Warn($"provider_{capability.Id}", $"{capability.Reason.ToWire()}{DetailSuffix(capability)}"));
            }
            else
            {
                checks.Add(PreflightCheck.Fail($"provider_{capability.Id}", $"{capability.Reason.ToWire()}{DetailSuffix(capability)}"));
            }
        }

        checks.Add(selection.HasProvider
            ? PreflightCheck.Pass("provider_selected", $"{selection.Active!.Id} (requested: {selection.Requested})")
            : PreflightCheck.Fail("provider_selected", "no protection provider can protect this device"));

        if (facts.EditionId is not null)
        {
            checks.Add(Providers.Uwf.UwfEditionPolicy.IsSupported(facts.EditionId)
                ? PreflightCheck.Pass("edition", $"{facts.EditionId} is a documented UWF edition")
                : PreflightCheck.Warn("edition", $"{facts.EditionId} is not a documented UWF edition (Enterprise, Education, IoT Enterprise)"));
        }
        else
        {
            checks.Add(PreflightCheck.Warn("edition", "the Windows edition could not be read"));
        }

        checks.Add(facts.FastStartupEnabled switch
        {
            true when frozenIntent => PreflightCheck.Fail("fast_startup",
                "fast startup is on: a shutdown does not clear the overlay and reboot-to-restore semantics break. Apply a configuration with disable_fast_startup=true."),
            true => PreflightCheck.Warn("fast_startup", "fast startup is on (it must be off before protection is enabled)"),
            false => PreflightCheck.Pass("fast_startup", "fast startup is off"),
            _ => PreflightCheck.Warn("fast_startup", "fast startup state could not be read"),
        });

        checks.Add(facts.HibernationEnabled switch
        {
            true => PreflightCheck.Warn("hibernation", "hibernation is enabled; a hibernated session resumes without being restored"),
            false => PreflightCheck.Pass("hibernation", "hibernation is disabled"),
            _ => PreflightCheck.Warn("hibernation", "hibernation state could not be read"),
        });

        foreach (VolumeConfig volume in EffectiveVolumes(state.Configuration))
        {
            VolumeFacts v = _deps.SystemInfo.GetVolumeFacts(volume.Volume);
            if (!v.Exists)
            {
                checks.Add(PreflightCheck.Fail($"volume_{volume.Volume}", "the volume does not exist or is not ready"));
                continue;
            }

            if (v.IsFixed == false)
            {
                checks.Add(PreflightCheck.Fail($"volume_{volume.Volume}", "removable or external volumes cannot be protected"));
                continue;
            }

            bool supportedFs = string.Equals(v.FileSystem, "NTFS", StringComparison.OrdinalIgnoreCase)
                || (v.FileSystem?.StartsWith("FAT", StringComparison.OrdinalIgnoreCase) ?? false);
            checks.Add(supportedFs
                ? PreflightCheck.Pass($"volume_{volume.Volume}", $"{v.FileSystem}, {FormatGiB(v.FreeBytes)} free")
                : PreflightCheck.Warn($"volume_{volume.Volume}", $"{v.FileSystem ?? "unknown"} file system: exclusions and file commits are not available on it"));
        }

        if (provider is { Outcome: not ProbeOutcome.Failed, Overlay: { } overlay })
        {
            if (overlay.NextType == OverlayType.Disk && overlay.NextMaxSizeMb is { } nextSize)
            {
                VolumeFacts system = _deps.SystemInfo.GetVolumeFacts(_deps.Platform.SystemDrive);
                if (system.FreeBytes is { } free && free < (long)nextSize * 1024 * 1024)
                {
                    checks.Add(PreflightCheck.Warn("overlay_headroom", $"the disk overlay ({nextSize} MB) is larger than the free space on the system volume ({FormatGiB(free)})"));
                }
                else
                {
                    checks.Add(PreflightCheck.Pass("overlay_headroom", $"disk overlay {nextSize} MB fits the free space"));
                }
            }

            OverlayStatus status = OverlayAnalysis.Status(overlay);
            checks.Add(status switch
            {
                OverlayStatus.Exhausted => PreflightCheck.Fail("overlay", "the overlay is exhausted"),
                OverlayStatus.Critical => PreflightCheck.Warn("overlay", "the overlay is above its critical threshold"),
                OverlayStatus.Warning => PreflightCheck.Warn("overlay", "the overlay is above its warning threshold"),
                OverlayStatus.Normal => PreflightCheck.Pass("overlay", $"{overlay.ConsumptionMb} MB used"),
                _ => PreflightCheck.Warn("overlay", "overlay consumption could not be read"),
            });
        }

        if (provider is { Outcome: not ProbeOutcome.Failed })
        {
            var required = _planner.EngineRequired(_deps.Layout).Select(e => e.Path).ToList();
            if (selection.Active is { SupportsExclusions: false } noExclusions)
            {
                var protectedNext = (state.Configuration?.Volumes ?? new List<VolumeConfig>()).Where(v => v.Protect).Select(v => v.Volume.ToUpperInvariant()).ToList();
                var exposed = required.Where(p => protectedNext.Contains(p[..2].ToUpperInvariant()) && !noExclusions.CanPersistEngineData(p)).ToList();
                checks.Add(exposed.Count == 0
                    ? PreflightCheck.Pass("engine_exclusions", $"the {noExclusions.Id} provider has no exclusions; the engine's data directories are not on a protected volume")
                    : PreflightCheck.Fail("engine_exclusions", $"the engine's data directories are on a volume the {noExclusions.Id} provider protects and it cannot exclude them: " + string.Join("; ", exposed)));
            }
            else
            {
                bool allNext = required.All(p => ProviderStateAnalysis.ContainsPath(provider.Exclusions.FilesNext, p));
                bool allCurrent = required.All(p => ProviderStateAnalysis.ContainsPath(provider.Exclusions.FilesCurrent, p));
                checks.Add(allNext
                    ? PreflightCheck.Pass("engine_exclusions", allCurrent ? "the engine data directories are excluded (in force now)" : "the engine data directories are excluded from the next session (not yet in force)")
                    : frozenIntent
                        ? PreflightCheck.Fail("engine_exclusions", "the engine's own state, events, logs and secrets directories are not excluded; protection must not be enabled without them")
                        : PreflightCheck.Warn("engine_exclusions", "the engine's data directories are not excluded yet (they are added before protection is enabled)"));
            }

            if (facts.DomainJoined == true && provider.Exclusions.PersistDomainSecretNext != true)
            {
                checks.Add(PreflightCheck.Warn("domain_trust", "the device is domain joined but the machine account secret is not persisted; domain trust can break after a restore (use the domain_trust preset)"));
            }

            bool? restart = ProviderStateAnalysis.RestartRequired(provider);
            checks.Add(restart == true
                ? PreflightCheck.Warn("pending_restart", "a restart is required to apply the configured state")
                : PreflightCheck.Pass("pending_restart", restart == false ? "no restart pending" : "restart need unknown"));
        }
        else if (selection.HasProvider)
        {
            checks.Add(PreflightCheck.Fail("provider_state", $"the provider state could not be read: {provider?.Error ?? "no data"}"));
        }

        checks.Add(_stateCorrupt
            ? PreflightCheck.Fail("state_store", "the state file is corrupt: " + string.Join("; ", _stateProblems))
            : _stateProblems.Count > 0
                ? PreflightCheck.Warn("state_store", "one state slot was damaged and the other was used: " + string.Join("; ", _stateProblems))
                : PreflightCheck.Pass("state_store", $"healthy (revision {state.StateRevision})"));

        // C-2/C-5: is the engine's own data durable in THIS session?
        if (selection.HasProvider && !_stateCorrupt)
        {
            StateDurabilityResult durability = StateDurability.Evaluate(provider, EngineDirectories());
            checks.Add(durability.Durable switch
            {
                true => PreflightCheck.Pass("state_durability", durability.Detail),
                false => PreflightCheck.Fail("state_durability", durability.Detail + ". Exclusions are queued for the next boot; recovery codes are refused until then."),
                _ => PreflightCheck.Warn("state_durability", durability.Detail),
            });
        }

        // C-8: what enabling the write filter turns off for good (Microsoft documented), and which of it is on right now.
        bool uwfRelevant = Providers.Uwf.UwfEditionPolicy.IsSupported(facts.EditionId)
            || selection.Capabilities.Any(c => BehaviorOf(c.Id).ProbesWriteFilterSideEffects && c.Reason is not (ProviderReason.NotWindows or ProviderReason.EditionUnsupported));
        if (uwfRelevant)
        {
            List<Providers.Uwf.SideEffectState> enabled = Providers.Uwf.UwfSideEffects.Probe(_deps.Registry).Where(p => p.Enabled == true).ToList();
            checks.Add(enabled.Count == 0
                ? PreflightCheck.Pass("uwf_side_effects", "none of the features that the write filter turns off is currently on")
                : PreflightCheck.Warn("uwf_side_effects",
                    "enabling the write filter turns these off and does NOT restore them when it is disabled: "
                    + string.Join(", ", enabled.Select(e => e.Description))
                    + ". Windows Update, Store updates and the maintenance hour are also blocked outside servicing mode."));
        }

        DateTimeOffset windowStart = _clock.UtcNow - _options.RestartGuardWindow;
        int recent = state.RestartAttempts.Count(a => a.At >= windowStart);
        checks.Add(recent >= _options.MaxRestartsPerWindow
            ? PreflightCheck.Warn("restart_guard", $"{recent} restarts in the last {(int)_options.RestartGuardWindow.TotalMinutes} minutes: further automatic restarts are blocked")
            : PreflightCheck.Pass("restart_guard", $"{recent} of {_options.MaxRestartsPerWindow} restarts used in the window"));

        if (state.Maintenance is { } maintenance)
        {
            TimeSpan left = maintenance.DeadlineAt - _clock.UtcNow;
            checks.Add(left < TimeSpan.Zero
                ? PreflightCheck.Warn("maintenance", $"session {maintenance.Id} passed its deadline; the engine is restoring the prior mode")
                : PreflightCheck.Pass("maintenance", $"session {maintenance.Id} in phase {maintenance.Phase.ToString().ToLowerInvariant()}, {(int)left.TotalMinutes} minute(s) left"));
        }

        checks.Add(_auth is null
            ? PreflightCheck.Fail("local_password", "the state space is unavailable, so the local password record cannot be read")
            : _auth.IsPasswordConfigured
            ? PreflightCheck.Pass("local_password", "a local console password is configured")
            : PreflightCheck.Warn("local_password", "no local console password is configured; any local administrator can change the mode"));

        return checks;
    }

    private static string DetailSuffix(ProviderCapability capability) =>
        capability.Details.TryGetValue("error", out object? error) && error is string text && text.Length > 0 ? $" ({text})" : string.Empty;

    private static string FormatGiB(long? bytes) => bytes is null ? "unknown" : $"{bytes.Value / 1024.0 / 1024.0 / 1024.0:0.0} GiB";
}
