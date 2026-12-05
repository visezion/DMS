using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;

namespace Dms.Freeze.Core.Engine;

/// <summary>What <see cref="FreezeEngine.ReconcileBootAsync"/> did (diagnostics and tests).</summary>
public sealed class ReconcileResult
{
    public bool NewBoot { get; init; }

    public long BootCount { get; init; }

    public bool ThawRestartsDecremented { get; init; }

    public bool RefrozenAfterThawRestarts { get; init; }

    public bool MaintenanceDeadlineEnforced { get; init; }

    public bool DriftCorrected { get; init; }

    public bool Skipped { get; init; }
}

public sealed partial class FreezeEngine
{
    // ------------------------------------------------------------------------------------------------------------
    // Boot reconciliation and the periodic loops. All of these run under the same mutation lock as the operations.
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// New boot detection: the persisted boot identity (boot time and uptime) is compared with the current one. A different boot time
    /// (beyond clock jitter) or an uptime that went backwards is a new boot; the engine restarting inside the same boot is not.
    /// When in doubt the answer is "new boot": that direction only ever re-freezes sooner.
    /// </summary>
    internal bool IsNewBoot(BootRecord? saved, BootInfo current)
    {
        if (saved is null)
        {
            return true;
        }

        if (current.Uptime.TotalSeconds + 5 < saved.UptimeSeconds)
        {
            return true;
        }

        return Math.Abs((current.BootTime - saved.BootTime).TotalSeconds) > _options.BootTimeTolerance.TotalSeconds;
    }

    /// <summary>
    /// Runs at service start: on a new boot it decrements the thaw-restart counter (re-freezing when it reaches zero), enforces an
    /// expired maintenance deadline, advances a maintenance session whose thawed session is now confirmed, and verifies that the
    /// provider still matches the requested mode (correcting drift).
    /// </summary>
    public async Task<ReconcileResult> ReconcileBootAsync(CancellationToken cancellationToken)
    {
        EnsureInitialised();
        if (_stateCorrupt)
        {
            return new ReconcileResult { Skipped = true };
        }

        bool newBoot = false;
        long bootCount = 0;
        bool decremented = false;
        bool refrozen = false;
        bool deadline = false;
        bool drift = false;
        var afterCommit = new List<Func<CancellationToken, Task>>();

        await RunInternalMutationAsync("reconcile_boot", async working =>
        {
            // First thing at every start: a volume filter entry without its driver would keep a volume from starting at the next boot.
            await HealProvidersAsync(cancellationToken).ConfigureAwait(false);

            // Then the providers' own start: the native provider verifies its persistent area against the layout and attaches the persistent spaces.
            ApplyProviderTunables(working.Configuration);
            await StartProvidersAsync(cancellationToken).ConfigureAwait(false);

            BootInfo boot = _deps.SystemInfo.GetBootInfo();
            newBoot = IsNewBoot(working.LastBoot, boot);
            if (newBoot)
            {
                long count = (working.LastBoot?.BootCount ?? 0) + 1;
                working.LastBoot = new BootRecord { BootTime = boot.BootTime, UptimeSeconds = boot.Uptime.TotalSeconds, SeenAt = _clock.UtcNow, BootCount = count };
                working.PendingRestart = null;
                working.BlockedRestart = null; // the machine restarted: whatever was waiting for it is over
                Emit("boot_detected", EventSeverity.Info, new Dictionary<string, object?> { ["boot_count"] = count });
            }
            else if (working.LastBoot is { } last)
            {
                last.UptimeSeconds = boot.Uptime.TotalSeconds;
                last.SeenAt = _clock.UtcNow;
            }

            bootCount = working.LastBoot?.BootCount ?? 0;

            // A provider that needs a restart right now (the second refreeze step of the vhdx provider, an exhausted host volume).
            await RunProviderMaintenanceAsync(working, cancellationToken).ConfigureAwait(false);

            if (newBoot && working.RequestedMode == RequestedMode.ThawedRestarts && working.ThawRestartsRemaining is { } remaining)
            {
                decremented = true;

                // A volume with a layout is counted by the DRIVER (it commits N - 1 to the control block at every boot): the engine adopts that number
                // and never counts those boots itself, so a boot is never counted twice. Volumes without a layout are counted here, as before.
                DriverCountdown? driver = await ReadDriverCountdownAsync(working, cancellationToken).ConfigureAwait(false);
                int left = driver?.Remaining ?? Math.Max(0, remaining - 1);
                bool alreadyFrozen = driver is { Frozen: true };
                Emit("thaw_restarts_decremented", EventSeverity.Info, new Dictionary<string, object?>
                {
                    ["remaining"] = left,
                    ["counted_by"] = driver is null ? "engine" : "driver",
                });
                if (left == 0)
                {
                    // Boots 1..N after the command were thawed; this one (boot N+1 is next) re-freezes.
                    working.RequestedMode = RequestedMode.Frozen;
                    working.ThawRestartsRemaining = null;
                    refrozen = true;
                    Emit("thaw_restarts_completed", EventSeverity.Info, new Dictionary<string, object?>
                    {
                        ["mode"] = "frozen",
                        ["note"] = "the next restart will be protected",
                    });
                    if (!alreadyFrozen)
                    {
                        await TryApplyRequestedModeAsync(working, "thaw restarts exhausted", cancellationToken).ConfigureAwait(false);
                    }
                }
                else
                {
                    working.ThawRestartsRemaining = left;
                }
            }

            if (working.Maintenance is not null)
            {
                await AdvanceMaintenanceIfThawedAsync(working, cancellationToken).ConfigureAwait(false);
                deadline = await EnforceDeadlineCoreAsync(working, afterCommit, cancellationToken).ConfigureAwait(false) == DeadlineOutcome.Enforced;
            }

            drift = await VerifyDriftCoreAsync(working, cancellationToken).ConfigureAwait(false);
            return true;
        }, cancellationToken, afterCommit).ConfigureAwait(false);

        return new ReconcileResult
        {
            NewBoot = newBoot,
            BootCount = bootCount,
            ThawRestartsDecremented = decremented,
            RefrozenAfterThawRestarts = refrozen,
            MaintenanceDeadlineEnforced = deadline,
            DriftCorrected = drift,
        };
    }

    /// <summary>What the driver's control block says about a thaw-N countdown: <c>Frozen</c> (it reached zero and the next boot is frozen) or the restarts left.</summary>
    private sealed record DriverCountdown(bool Frozen, int? Remaining);

    /// <summary>
    /// The countdown of the volumes that have a control block (the native provider reports <c>next_mode</c> and <c>thaw_restarts_remaining</c> for them).
    /// <c>null</c> when no configured volume has one, or the answer is not conclusive (the engine then counts itself).
    /// </summary>
    private async Task<DriverCountdown?> ReadDriverCountdownAsync(EngineState working, CancellationToken cancellationToken)
    {
        try
        {
            ProtectionConfiguration configuration = working.Configuration ?? await DefaultConfigurationAsync(cancellationToken).ConfigureAwait(false);
            ProviderSelection selection = await _selector.SelectAsync(configuration.Provider, cancellationToken).ConfigureAwait(false);
            if (selection.Active is null)
            {
                return null;
            }

            IReadOnlyList<VolumeConfig> volumes = EffectiveVolumes(configuration).Where(v => v.Protect).ToList();
            ProviderState state = await ReadFreshAsync(selection.Active, VolumesToRead(configuration).Concat(volumes.Select(v => v.Volume)).Distinct().ToList(), cancellationToken).ConfigureAwait(false);
            if (state.Outcome == ProbeOutcome.Failed)
            {
                return null;
            }

            var details = volumes.Select(v => state.FindVolume(v.Volume)?.Driver).Where(d => d?.NextMode is not null).Select(d => d!).ToList();
            if (details.Count == 0)
            {
                return null;
            }

            if (details.All(d => d.NextMode == "frozen"))
            {
                return new DriverCountdown(true, 0);
            }

            var counting = details.Where(d => d.NextMode == "thawed_restarts" && d.ThawRestartsRemaining is >= 1).ToList();
            return counting.Count > 0 ? new DriverCountdown(false, counting.Min(d => d.ThawRestartsRemaining!.Value)) : null;
        }
        catch (FreezeException)
        {
            return null;
        }
    }

    /// <summary>Gives every provider its start hook (the native provider: layout verification, persistent spaces). Never throws.</summary>
    private async Task StartProvidersAsync(CancellationToken cancellationToken)
    {
        foreach (IProtectionProvider provider in _deps.Providers)
        {
            try
            {
                await provider.OnEngineStartAsync(cancellationToken).ConfigureAwait(false);
                if (provider is IProviderEventSource source)
                {
                    foreach (ProviderEventNote note in await source.TakeEventsAsync(cancellationToken).ConfigureAwait(false))
                    {
                        Emit(note.Type, note.Severity, new Dictionary<string, object?>(note.Details) { ["provider"] = provider.Id });
                    }
                }
            }
            catch (Exception ex) when (ex is not OperationCanceledException)
            {
                Emit("provider_error", EventSeverity.Warning, new Dictionary<string, object?> { ["message"] = $"{provider.Id} start failed: {ex.Message}" });
            }
        }
    }


    /// <summary>
    /// Gives every provider its periodic upkeep (<see cref="IProtectionProvider.MaintainAsync"/>). A provider that needs the machine restarted
    /// (the vhdx provider after the second refreeze step, or when the host volume is exhausted) gets an immediate restart intent, carried out by
    /// <see cref="ProcessPendingRestartAsync"/> behind the loop guard. Returns true when the intent was recorded. Never throws.
    /// </summary>
    private async Task<bool> RunProviderMaintenanceAsync(EngineState working, CancellationToken cancellationToken)
    {
        bool recorded = false;
        foreach (IProtectionProvider provider in _deps.Providers)
        {
            try
            {
                string? reason = await provider.MaintainAsync(cancellationToken).ConfigureAwait(false);
                if (provider is IProviderEventSource source)
                {
                    foreach (ProviderEventNote note in await source.TakeEventsAsync(cancellationToken).ConfigureAwait(false))
                    {
                        Emit(note.Type, note.Severity, new Dictionary<string, object?>(note.Details) { ["provider"] = provider.Id });
                    }
                }

                if (reason is not null && working.PendingRestart is null)
                {
                    working.PendingRestart = new PendingRestartIntent
                    {
                        RequestedAt = _clock.UtcNow,
                        DelaySeconds = 5,
                        Message = $"DMS Freeze: this computer will restart ({reason}).",
                        Reason = $"{provider.Id}: {reason}",
                        Immediate = true,
                        Exempt = provider is IProviderRestartExemption exemption && exemption.IsRestartGuardExempt(reason),
                    };
                    Emit("provider_restart_requested", EventSeverity.Warning, new Dictionary<string, object?> { ["provider"] = provider.Id, ["reason"] = reason });
                    recorded = true;
                }
            }
            catch (Exception ex) when (ex is not OperationCanceledException)
            {
                Emit("provider_error", EventSeverity.Warning, new Dictionary<string, object?> { ["message"] = $"{provider.Id} maintenance failed: {ex.Message}" });
            }
        }

        return recorded;
    }

    /// <summary>Takes the mutation lock, runs <paramref name="body"/> on a clone of the state and commits it when the body returns true.</summary>
    private async Task RunInternalMutationAsync(string op, Func<EngineState, Task<bool>> body, CancellationToken cancellationToken, List<Func<CancellationToken, Task>>? afterCommit = null)
    {
        await _mutex.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            if (_stateCorrupt)
            {
                return;
            }

            EngineState working = _state.Clone();
            bool changed;
            try
            {
                changed = await body(working).ConfigureAwait(false);
            }
            catch (FreezeException ex)
            {
                Emit("error", EventSeverity.Warning, new Dictionary<string, object?> { ["operation"] = op, ["code"] = ex.Code, ["message"] = ex.Message });
                changed = false;
            }

            if (changed)
            {
                await CommitAsync(working, cancellationToken).ConfigureAwait(false);
                InvalidateProviderCache();
            }

            if (afterCommit is not null)
            {
                foreach (var after in afterCommit)
                {
                    await after(cancellationToken).ConfigureAwait(false);
                }
            }

            await FlushDurabilityAsync(cancellationToken).ConfigureAwait(false);
        }
        finally
        {
            _mutex.Release();
        }
    }

    /// <summary>Applies the requested mode to the provider; failures are recorded, not thrown (the drift loop retries).</summary>
    private async Task TryApplyRequestedModeAsync(EngineState working, string why, CancellationToken cancellationToken)
    {
        if (working.RequestedMode is not { } mode)
        {
            return;
        }

        try
        {
            ProtectionConfiguration configuration = working.Configuration ?? await DefaultConfigurationAsync(cancellationToken).ConfigureAwait(false);
            ProviderSelection selection = await _selector.SelectAsync(configuration.Provider, cancellationToken).ConfigureAwait(false);
            IProtectionProvider provider = ProviderForRequest(selection, wouldProtect: mode == RequestedMode.Frozen);
            await ApplyModeAsync(provider, mode, configuration, working, ensureExclusions: true, cancellationToken).ConfigureAwait(false);
            Emit("mode_applied", EventSeverity.Info, new Dictionary<string, object?> { ["mode"] = mode.ToWire(), ["why"] = why });
        }
        catch (FreezeException ex)
        {
            Emit("provider_error", EventSeverity.Critical, new Dictionary<string, object?>
            {
                ["mode"] = mode.ToWire(),
                ["why"] = why,
                ["code"] = ex.Code,
                ["message"] = ex.Message,
            });
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Maintenance deadline
    // ------------------------------------------------------------------------------------------------------------

    private async Task AdvanceMaintenanceIfThawedAsync(EngineState working, CancellationToken cancellationToken)
    {
        MaintenanceSession? session = working.Maintenance;
        if (session is null || session.Phase is not (MaintenancePhase.Preflight or MaintenancePhase.ThawRequested))
        {
            return;
        }

        try
        {
            ProtectionConfiguration configuration = working.Configuration ?? await DefaultConfigurationAsync(cancellationToken).ConfigureAwait(false);
            ProviderSelection selection = await _selector.SelectAsync(configuration.Provider, cancellationToken).ConfigureAwait(false);
            if (selection.Active is null)
            {
                return;
            }

            ProviderState state = await ReadFreshAsync(selection.Active, VolumesToRead(configuration), cancellationToken).ConfigureAwait(false);
            if (IsCurrentSessionThawed(state, ProtectedVolumeNames(configuration)) == true)
            {
                session.Phase = MaintenancePhase.ThawedVerified;
                Emit("maintenance_phase_changed", EventSeverity.Info, new Dictionary<string, object?>
                {
                    ["maintenance_id"] = session.Id,
                    ["phase"] = "ThawedVerified",
                    ["note"] = "the provider confirmed that the current session is thawed",
                });
            }
        }
        catch (FreezeException)
        {
            // Not being able to confirm is not an error here; the phase stays thaw_requested.
        }
    }

    /// <summary>
    /// If the maintenance deadline has passed, re-requests the prior mode for the next boot (the engine does this on its own, even if
    /// the agent and the server are gone), records <c>maintenance_deadline_enforced</c> and queues the restart the session's policy
    /// asks for (default: when nobody is signed in). Returns true when enforcement happened.
    /// </summary>
    private async Task<DeadlineOutcome> EnforceDeadlineCoreAsync(EngineState working, List<Func<CancellationToken, Task>>? afterCommit, CancellationToken cancellationToken)
    {
        MaintenanceSession? session = working.Maintenance;
        if (session is null || _clock.UtcNow < session.DeadlineAt)
        {
            return DeadlineOutcome.NotDue;
        }

        TransitionDecision decision = StateMachine.Validate(working.RequestedMode, TransitionTrigger.DeadlineEnforced);
        if (!decision.Allowed)
        {
            return DeadlineOutcome.NotDue;
        }

        RequestedMode prior;
        ProviderState verified;
        try
        {
            (prior, verified) = await RestorePriorModeAsync(working, session, cancellationToken).ConfigureAwait(false);
        }
        catch (FreezeException ex)
        {
            session.LastError = $"deadline enforcement failed: {ex.Message}";
            EmitThrottled("maintenance_deadline_failed", EventSeverity.Critical, TimeSpan.FromMinutes(5), new Dictionary<string, object?>
            {
                ["maintenance_id"] = session.Id,
                ["code"] = ex.Code,
                ["message"] = ex.Message,
            });
            return DeadlineOutcome.Failed;
        }

        Emit("maintenance_deadline_enforced", EventSeverity.Warning, new Dictionary<string, object?>
        {
            ["maintenance_id"] = session.Id,
            ["deadline_at"] = FreezeJson.FormatTimestamp(session.DeadlineAt),
            ["prior_mode"] = prior.ToWire(),
            ["tasks_completed"] = session.TasksCompleted,
            ["tasks_total"] = session.TasksTotal,
            ["next_session_restored"] = true,
            ["restart_required"] = ProviderStateAnalysis.RestartRequired(verified) == true,
        });

        RestartRequest policy = session.OnDeadline ?? RestartRequest.None;
        if (policy.When != RestartWhen.None && afterCommit is not null)
        {
            var outcome = new RestartOutcome { Requested = policy.When };
            afterCommit.Add(ct => ExecuteRestartAsync(policy, "maintenance_deadline", "maintenance deadline reached", outcome, ct));
        }

        return DeadlineOutcome.Enforced;
    }

    private enum DeadlineOutcome
    {
        NotDue,
        Enforced,

        /// <summary>The deadline passed but the prior mode could not be applied; the session stays and the loop retries.</summary>
        Failed,
    }

    /// <summary>Loop step: enforces an expired maintenance deadline while the service is running.</summary>
    public async Task<bool> EnforceMaintenanceDeadlineAsync(CancellationToken cancellationToken)
    {
        EnsureInitialised();
        if (_stateCorrupt || _state.Maintenance is null || _clock.UtcNow < _state.Maintenance.DeadlineAt)
        {
            return false;
        }

        bool enforced = false;
        var afterCommit = new List<Func<CancellationToken, Task>>();
        await RunInternalMutationAsync("enforce_maintenance_deadline", async working =>
        {
            DeadlineOutcome outcome = await EnforceDeadlineCoreAsync(working, afterCommit, cancellationToken).ConfigureAwait(false);
            enforced = outcome == DeadlineOutcome.Enforced;
            return outcome != DeadlineOutcome.NotDue;
        }, cancellationToken, afterCommit).ConfigureAwait(false);
        return enforced;
    }

    // ------------------------------------------------------------------------------------------------------------
    // Periodic verification (drift) and overlay monitoring
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// Compares the provider's NEXT session configuration with the requested mode and corrects drift (somebody ran
    /// <c>uwfmgr filter disable</c> by hand, a restore removed an exclusion, ...). Unknown readbacks are never "corrected" blindly:
    /// they are reported. Returns true when drift was found and corrected.
    /// </summary>
    private async Task<bool> VerifyDriftCoreAsync(EngineState working, CancellationToken cancellationToken)
    {
        RequestedMode? requested = working.RequestedMode;
        ProtectionConfiguration configuration = working.Configuration ?? await DefaultConfigurationAsync(cancellationToken).ConfigureAwait(false);
        ProviderSelection selection = await _selector.SelectAsync(configuration.Provider, cancellationToken).ConfigureAwait(false);
        if (selection.Active is null)
        {
            if (requested is not null)
            {
                EmitThrottled("verification_failed", EventSeverity.Critical, TimeSpan.FromMinutes(30), new Dictionary<string, object?>
                {
                    ["reason"] = "no protection provider is available",
                    ["providers"] = selection.Capabilities.Select(c => $"{c.Id}:{c.Reason.ToWire()}").ToArray(),
                });
            }

            return false;
        }

        IReadOnlyList<VolumeConfig> volumes = EffectiveVolumes(configuration);
        ProviderState state = await ReadFreshAsync(selection.Active, VolumesToRead(configuration).Concat(volumes.Select(v => v.Volume)).Distinct().ToList(), cancellationToken)
            .ConfigureAwait(false);
        if (state.Outcome == ProbeOutcome.Failed)
        {
            if (requested is not null)
            {
                EmitThrottled("verification_failed", EventSeverity.Critical, TimeSpan.FromMinutes(30), new Dictionary<string, object?>
                {
                    ["reason"] = "the provider state could not be read",
                    ["error"] = state.Error,
                });
            }

            return false;
        }

        // C-2/C-5: with the filter active in THIS session the engine's directories must be excluded in this session. When they are
        // not, say so loudly and queue the exclusions for the next boot (UWF exclusions only take effect at the next restart).
        bool queued = false;
        StateDurabilityResult durability = StateDurability.Evaluate(state, EngineDirectories());
        if (durability.Durable == false)
        {
            EmitThrottled("state_not_durable", EventSeverity.Critical, TimeSpan.FromMinutes(30), new Dictionary<string, object?>
            {
                ["directories"] = durability.NotExcluded.ToArray(),
                ["detail"] = durability.Detail,
                ["action"] = "exclusions queued for the next boot; state files are committed until then",
            });
            queued = await QueueEngineExclusionsAsync(working, cancellationToken).ConfigureAwait(false);
        }

        if (requested is not { } mode)
        {
            return queued;
        }

        bool expectFrozen = mode == RequestedMode.Frozen;
        bool conclusive = state.FilterNext is not null
            && (!expectFrozen || volumes.Where(v => v.Protect).All(v => state.FindVolume(v.Volume)?.ProtectedNext is not null));
        if (!conclusive)
        {
            EmitThrottled("verification_failed", EventSeverity.Warning, TimeSpan.FromMinutes(30), new Dictionary<string, object?>
            {
                ["reason"] = "the next session configuration could not be fully read; nothing was changed",
            });
            return queued;
        }

        bool drift = state.FilterNext != expectFrozen
            || (expectFrozen && volumes.Where(v => v.Protect).Any(v => state.FindVolume(v.Volume)?.ProtectedNext != true));
        if (!drift)
        {
            return queued;
        }

        EmitThrottled("configuration_drift_detected", EventSeverity.Warning, TimeSpan.FromMinutes(10), new Dictionary<string, object?>
        {
            ["requested_mode"] = mode.ToWire(),
            ["filter_next"] = state.FilterNext,
        });

        try
        {
            await ApplyModeAsync(selection.Active, mode, configuration, working, ensureExclusions: true, cancellationToken).ConfigureAwait(false);
            Emit("configuration_drift_corrected", EventSeverity.Warning, new Dictionary<string, object?> { ["requested_mode"] = mode.ToWire() });
            return true;
        }
        catch (FreezeException ex)
        {
            EmitThrottled("verification_failed", EventSeverity.Critical, TimeSpan.FromMinutes(10), new Dictionary<string, object?>
            {
                ["reason"] = "configuration drift could not be corrected",
                ["code"] = ex.Code,
                ["message"] = ex.Message,
            });
            return queued;
        }
    }

    /// <summary>Loop step: periodic state verification (drift correction) and boot identity refresh.</summary>
    public async Task<bool> VerifyStateAsync(CancellationToken cancellationToken)
    {
        EnsureInitialised();
        if (_stateCorrupt)
        {
            return false;
        }

        bool corrected = false;
        await RunInternalMutationAsync("verify_state", async working =>
        {
            BootInfo boot = _deps.SystemInfo.GetBootInfo();
            bool changed = false;
            if (working.LastBoot is { } last && !IsNewBoot(last, boot) && boot.Uptime.TotalSeconds - last.UptimeSeconds > 600)
            {
                last.UptimeSeconds = boot.Uptime.TotalSeconds;
                last.SeenAt = _clock.UtcNow;
                changed = true;
            }

            if (working.Maintenance is not null)
            {
                MaintenancePhase before = working.Maintenance.Phase;
                await AdvanceMaintenanceIfThawedAsync(working, cancellationToken).ConfigureAwait(false);
                changed |= working.Maintenance.Phase != before;
            }

            bool restartRecorded = await RunProviderMaintenanceAsync(working, cancellationToken).ConfigureAwait(false);
            corrected = await VerifyDriftCoreAsync(working, cancellationToken).ConfigureAwait(false);
            return changed || corrected || restartRecorded;
        }, cancellationToken).ConfigureAwait(false);
        return corrected;
    }

    /// <summary>
    /// Loop step: turns overlay consumption into events. A change of the overlay status (normal, warning, critical, exhausted) is
    /// recorded once; the status is persisted so a restart of the service does not repeat it.
    /// </summary>
    public async Task<OverlayStatus> MonitorOverlayAsync(CancellationToken cancellationToken)
    {
        EnsureInitialised();
        if (_stateCorrupt)
        {
            return OverlayStatus.Unknown;
        }

        ProviderSelection selection = await _selector.SelectAsync(PreferredProvider(_state), cancellationToken).ConfigureAwait(false);
        if (selection.Active is null)
        {
            return OverlayStatus.Unknown;
        }

        ProviderState? state = await GetCachedProviderStateAsync(selection.Active, refresh: true, cancellationToken).ConfigureAwait(false);
        if (state is null || state.Outcome == ProbeOutcome.Failed)
        {
            return OverlayStatus.Unknown;
        }

        OverlayStatus status = OverlayAnalysis.Status(state.Overlay);
        if (status == OverlayStatus.Unknown || status == _state.LastOverlayStatus)
        {
            return status;
        }

        await RunInternalMutationAsync("monitor_overlay", working =>
        {
            OverlayStatus previous = working.LastOverlayStatus;
            working.LastOverlayStatus = status;
            (string type, EventSeverity severity) = status switch
            {
                OverlayStatus.Warning => ("overlay_warning", EventSeverity.Warning),
                OverlayStatus.Critical => ("overlay_critical", EventSeverity.Critical),
                OverlayStatus.Exhausted => ("overlay_exhausted", EventSeverity.Critical),
                _ => ("overlay_normal", EventSeverity.Info),
            };
            Emit(type, severity, new Dictionary<string, object?>
            {
                ["previous"] = previous.ToString().ToLowerInvariant(),
                ["used_mb"] = state.Overlay?.ConsumptionMb,
                ["available_mb"] = state.Overlay?.AvailableMb,
                ["max_size_mb"] = state.Overlay?.CurrentMaxSizeMb,
                ["warning_threshold_mb"] = state.Overlay?.WarningThresholdMb,
                ["critical_threshold_mb"] = state.Overlay?.CriticalThresholdMb,
            });
            return Task.FromResult(true);
        }, cancellationToken).ConfigureAwait(false);

        return status;
    }
}
