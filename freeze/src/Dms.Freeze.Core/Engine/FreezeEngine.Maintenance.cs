using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Reporting;

namespace Dms.Freeze.Core.Engine;

public sealed partial class FreezeEngine
{
    // ------------------------------------------------------------------------------------------------------------
    // Maintenance sessions (contract 4.1). The engine owns the deadline: it re-requests the prior mode on its own.
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// True when the provider confirms the CURRENT session is thawed (filter off, or every configured volume unprotected);
    /// false when it confirms protection; <c>null</c> when it cannot tell.
    /// </summary>
    internal static bool? IsCurrentSessionThawed(ProviderState state, IReadOnlyCollection<string> volumes)
    {
        if (state.Outcome == ProbeOutcome.Failed)
        {
            return null;
        }

        if (state.FilterCurrent == false)
        {
            return true;
        }

        if (state.FilterCurrent is null)
        {
            return null;
        }

        var statuses = volumes.Select(v => state.FindVolume(v)?.ProtectedCurrent).ToList();
        if (statuses.Count > 0 && statuses.All(s => s == false))
        {
            return true;
        }

        return statuses.Any(s => s is null) && statuses.All(s => s != true) ? null : false;
    }

    private IReadOnlyList<string> ProtectedVolumeNames(ProtectionConfiguration? configuration) =>
        EffectiveVolumes(configuration).Where(v => v.Protect).Select(v => v.Volume).ToList();

    public Task<BeginMaintenanceResult> BeginMaintenanceAsync(BeginMaintenanceRequest request, CancellationToken cancellationToken)
    {
        EnsureInitialised();
        if (request.DurationMinutes < _options.MinMaintenanceMinutes || request.DurationMinutes > _options.MaxMaintenanceMinutes)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest,
                $"duration_minutes must be between {_options.MinMaintenanceMinutes} and {_options.MaxMaintenanceMinutes}.");
        }

        if (request.TasksTotal is < 0 or > 10_000)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "tasks_total must be between 0 and 10000.");
        }

        if (request.MaintenanceId is not null && !Guid.TryParse(request.MaintenanceId, out _))
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "maintenance_id must be a uuid.");
        }

        RestartRequest restart = ValidateRestart(request.Restart);
        RestartRequest onDeadline = request.OnDeadline is null
            ? new RestartRequest { When = RestartWhen.IfNoUsers, DelaySeconds = 120 }
            : ValidateRestart(request.OnDeadline);
        if (request.OnDeadline is { When: RestartWhen.None })
        {
            onDeadline = RestartRequest.None;
        }

        if (request.LockUsers && _deps.SessionRestrictor is null)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "lock_users is not supported in this build.");
        }

        return ExecuteAsync("begin_maintenance", request.CommandId, false, async context =>
        {
            EngineState working = context.State;
            TransitionDecision decision = StateMachine.Validate(working.RequestedMode, TransitionTrigger.BeginMaintenance, RequestedMode.Maintenance);
            if (!decision.Allowed)
            {
                throw new FreezeException(decision.ErrorCode!, decision.Message!);
            }

            if (request.RequireNoUsers && HasUsersSignedIn())
            {
                throw new FreezeException(ErrorCodes.StateConflict, "require_no_users is set but a user is signed in.");
            }

            ProtectionConfiguration configuration = working.Configuration ?? await DefaultConfigurationAsync(cancellationToken).ConfigureAwait(false);
            ProviderSelection selection = await _selector.SelectAsync(configuration.Provider, cancellationToken).ConfigureAwait(false);
            IProtectionProvider provider = ProviderForRequest(selection, wouldProtect: false);

            ProviderState before = await ReadFreshAsync(provider, VolumesToRead(configuration), cancellationToken).ConfigureAwait(false);
            bool alreadyThawed = IsCurrentSessionThawed(before, ProtectedVolumeNames(configuration)) == true;

            // The next session must be thawed too: a restart during maintenance must not revert what the tasks installed.
            ProviderState verified = await ApplyModeAsync(provider, RequestedMode.Maintenance, configuration, working, ensureExclusions: false, cancellationToken)
                .ConfigureAwait(false);

            DateTimeOffset now = _clock.UtcNow;
            var session = new MaintenanceSession
            {
                Id = request.MaintenanceId ?? Guid.NewGuid().ToString(),
                Phase = alreadyThawed ? MaintenancePhase.ThawedVerified : MaintenancePhase.ThawRequested,
                StartedAt = now,
                DeadlineAt = now.AddMinutes(request.DurationMinutes),
                TasksTotal = request.TasksTotal,
                PriorMode = working.RequestedMode!.Value,
                PriorThawRestartsRemaining = working.ThawRestartsRemaining,
                LockUsers = request.LockUsers,
                AlreadyThawedAtStart = alreadyThawed,
                OnDeadline = onDeadline,
            };

            working.Maintenance = session;
            working.RequestedMode = RequestedMode.Maintenance;
            working.ThawRestartsRemaining = null;
            working.Configuration ??= configuration;

            Emit("maintenance_started", EventSeverity.Info, new Dictionary<string, object?>
            {
                ["maintenance_id"] = session.Id,
                ["prior_mode"] = session.PriorMode.ToWire(),
                ["deadline_at"] = FreezeJson.FormatTimestamp(session.DeadlineAt),
                ["already_thawed"] = alreadyThawed,
                ["lock_users"] = session.LockUsers,
            });

            var outcome = new RestartOutcome { Requested = restart.When };
            if (alreadyThawed)
            {
                outcome.DeferredReason = restart.When == RestartWhen.None ? "none_requested" : "already_thawed";
            }
            else
            {
                QueueRestart(context, restart, "maintenance", "maintenance thaw", outcome);
            }

            return new BeginMaintenanceResult
            {
                Maintenance = ReportBuilder.ToReport(session),
                AlreadyThawed = alreadyThawed,
                NextSessionVerified = true,
                RestartRequired = ProviderStateAnalysis.RestartRequired(verified) == true,
                StateRevision = _stateStore.NextSequence,
                Restart = outcome,
            };
        }, cancellationToken);
    }

    public Task<UpdateMaintenanceResult> UpdateMaintenanceAsync(UpdateMaintenanceRequest request, CancellationToken cancellationToken)
    {
        EnsureInitialised();
        if (request.Phase is null && request.TasksTotal is null && request.TasksCompleted is null && request.LastError is null)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "Nothing to update: give phase, tasks_total, tasks_completed or last_error.");
        }

        if (request.TasksTotal is < 0 or > 10_000 || request.TasksCompleted is < 0 or > 10_000)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "tasks_total and tasks_completed must be between 0 and 10000.");
        }

        if (request.LastError is { Length: > 512 })
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "last_error is too long (512 characters at most).");
        }

        return ExecuteAsync("update_maintenance", request.CommandId, false, async context =>
        {
            MaintenanceSession session = RequireSession(context.State, request.MaintenanceId);

            if (request.Phase is { } phase)
            {
                if (!StateMachine.IsAllowedPhaseChange(session.Phase, phase))
                {
                    throw new FreezeException(ErrorCodes.StateConflict,
                        $"A maintenance session cannot move from {session.Phase.ToString().ToLowerInvariant()} to {phase.ToString().ToLowerInvariant()} this way. "
                        + "Finish the session with end_maintenance.");
                }

                if (phase is MaintenancePhase.ThawedVerified or MaintenancePhase.Executing && session.Phase is MaintenancePhase.Preflight or MaintenancePhase.ThawRequested)
                {
                    await RequireCurrentSessionThawedAsync(context.State, cancellationToken).ConfigureAwait(false);
                }

                session.Phase = phase;
                Emit("maintenance_phase_changed", EventSeverity.Info, new Dictionary<string, object?>
                {
                    ["maintenance_id"] = session.Id,
                    ["phase"] = phase.ToString(),
                });
            }

            if (request.TasksTotal is { } total)
            {
                session.TasksTotal = total;
            }

            if (request.TasksCompleted is { } completed)
            {
                session.TasksCompleted = completed;
            }

            if (request.LastError is { } error)
            {
                session.LastError = error.Length == 0 ? null : error;
            }

            return new UpdateMaintenanceResult { Maintenance = ReportBuilder.ToReport(session), StateRevision = _stateStore.NextSequence };
        }, cancellationToken);
    }

    private async Task RequireCurrentSessionThawedAsync(EngineState working, CancellationToken cancellationToken)
    {
        ProtectionConfiguration configuration = working.Configuration ?? await DefaultConfigurationAsync(cancellationToken).ConfigureAwait(false);
        ProviderSelection selection = await _selector.SelectAsync(configuration.Provider, cancellationToken).ConfigureAwait(false);
        IProtectionProvider provider = ProviderForRequest(selection, wouldProtect: false);
        ProviderState state = await ReadFreshAsync(provider, VolumesToRead(configuration), cancellationToken).ConfigureAwait(false);
        if (IsCurrentSessionThawed(state, ProtectedVolumeNames(configuration)) != true)
        {
            throw new FreezeException(ErrorCodes.VerificationFailed,
                "The provider does not confirm that the current session is thawed; restart the device into the thawed session first.");
        }
    }

    private static MaintenanceSession RequireSession(EngineState working, string? maintenanceId)
    {
        TransitionDecision decision = StateMachine.Validate(working.RequestedMode, TransitionTrigger.EndMaintenance);
        if (!decision.Allowed || working.Maintenance is null)
        {
            throw new FreezeException(ErrorCodes.MaintenanceNotFound, "No maintenance session is active.");
        }

        if (maintenanceId is not null && !string.Equals(maintenanceId, working.Maintenance.Id, StringComparison.OrdinalIgnoreCase))
        {
            throw new FreezeException(ErrorCodes.MaintenanceNotFound, $"Maintenance session '{maintenanceId}' is not the active one.");
        }

        return working.Maintenance;
    }

    public Task<EndMaintenanceResult> EndMaintenanceAsync(EndMaintenanceRequest request, CancellationToken cancellationToken)
    {
        EnsureInitialised();
        MaintenancePhase finalPhase = (request.Outcome ?? "completed").Trim().ToLowerInvariant() switch
        {
            "completed" => MaintenancePhase.Completed,
            "failed" => MaintenancePhase.Failed,
            "cancelled" => MaintenancePhase.Cancelled,
            _ => throw new FreezeException(ErrorCodes.InvalidRequest, "outcome must be completed, failed or cancelled."),
        };
        RestartRequest restart = ValidateRestart(request.Restart);

        return ExecuteAsync("end_maintenance", request.CommandId, false, async context =>
        {
            EngineState working = context.State;
            MaintenanceSession session = RequireSession(working, request.MaintenanceId);

            (RequestedMode prior, ProviderState verified) = await RestorePriorModeAsync(working, session, cancellationToken).ConfigureAwait(false);

            Emit("maintenance_ended", finalPhase == MaintenancePhase.Failed ? EventSeverity.Warning : EventSeverity.Info, new Dictionary<string, object?>
            {
                ["maintenance_id"] = session.Id,
                ["outcome"] = finalPhase.ToString().ToLowerInvariant(),
                ["prior_mode"] = prior.ToWire(),
                ["tasks_completed"] = session.TasksCompleted,
                ["tasks_total"] = session.TasksTotal,
                ["error"] = request.Error ?? session.LastError,
            });

            var outcome = new RestartOutcome { Requested = restart.When };
            QueueRestart(context, restart, "maintenance", "end of maintenance", outcome);

            return new EndMaintenanceResult
            {
                MaintenanceId = session.Id,
                FinalPhase = finalPhase,
                RequestedMode = prior,
                ThawRestartsRemaining = working.ThawRestartsRemaining,
                NextSessionVerified = true,
                RestartRequired = ProviderStateAnalysis.RestartRequired(verified) == true,
                StateRevision = _stateStore.NextSequence,
                Restart = outcome,
            };
        }, cancellationToken);
    }

    /// <summary>
    /// <c>discard_maintenance</c>: forgets everything done in the thawed (maintenance) session and returns to the protected baseline. Only a
    /// provider that can do it (<see cref="IProviderDiscardThaw"/>, the vhdx provider) is accepted; any other provider is refused before
    /// anything changes. It ends the maintenance session without its tasks' results: the caller (the agent) reports it as discarded.
    /// </summary>
    public Task<DiscardMaintenanceResult> DiscardMaintenanceAsync(DiscardMaintenanceRequest request, CancellationToken cancellationToken)
    {
        EnsureInitialised();
        if (request.MaintenanceId is not null && !Guid.TryParse(request.MaintenanceId, out _))
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "maintenance_id must be a uuid.");
        }

        RestartRequest restart = ValidateRestart(request.Restart);

        return ExecuteAsync("discard_maintenance", request.CommandId, false, async context =>
        {
            EngineState working = context.State;
            MaintenanceSession? session = working.Maintenance;
            if (request.MaintenanceId is not null)
            {
                session = RequireSession(working, request.MaintenanceId);
            }

            ProtectionConfiguration configuration = working.Configuration ?? await DefaultConfigurationAsync(cancellationToken).ConfigureAwait(false);
            ProviderSelection selection = await _selector.SelectAsync(configuration.Provider, cancellationToken).ConfigureAwait(false);
            IProtectionProvider provider = selection.RequireProvider();
            if (provider is not IProviderDiscardThaw discard)
            {
                throw new FreezeException(ErrorCodes.ProviderUnavailable,
                    $"The {provider.Id} provider cannot discard maintenance changes. Only the vhdx (reboot to restore) provider can.");
            }

            // A session, a thawed requested mode, or a current session the provider confirms as thawed (a window that was already
            // cancelled but whose thawed session still runs) all have something to discard.
            bool thawedMode = working.RequestedMode is RequestedMode.Maintenance or RequestedMode.Thawed or RequestedMode.ThawedLocked or RequestedMode.ThawedRestarts;
            if (session is null && !thawedMode)
            {
                ProviderState current = await ReadFreshAsync(provider, VolumesToRead(configuration), cancellationToken).ConfigureAwait(false);
                if (IsCurrentSessionThawed(current, ProtectedVolumeNames(configuration)) != true)
                {
                    throw new FreezeException(ErrorCodes.StateConflict, "There is nothing to discard: the device is not in a thawed or maintenance session.",
                        new Dictionary<string, object?> { ["reason"] = "not_thawed" });
                }
            }

            ProviderOpResult result = await discard.DiscardThawAsync(cancellationToken).ConfigureAwait(false);
            if (!result.Success)
            {
                throw ProviderFailure(result);
            }

            working.RequestedMode = RequestedMode.Frozen;
            working.ThawRestartsRemaining = null;
            working.Maintenance = null;

            Emit("maintenance_discarded", EventSeverity.Warning, new Dictionary<string, object?>
            {
                ["maintenance_id"] = session?.Id,
                ["prior_mode"] = session?.PriorMode.ToWire(),
                ["tasks_completed"] = session?.TasksCompleted,
            });

            ProviderState verified = await ReadFreshAsync(provider, VolumesToRead(configuration), cancellationToken).ConfigureAwait(false);
            var outcome = new RestartOutcome { Requested = restart.When };
            QueueRestart(context, restart, "maintenance", "maintenance changes discarded", outcome);

            return new DiscardMaintenanceResult
            {
                MaintenanceId = session?.Id,
                RequestedMode = RequestedMode.Frozen,
                NextSessionVerified = true,
                RestartRequired = ProviderStateAnalysis.RestartRequired(verified) == true,
                StateRevision = _stateStore.NextSequence,
                Restart = outcome,
            };
        }, cancellationToken);
    }

    /// <summary>
    /// Re-requests the mode that was active before the maintenance session and clears the session. Used by <c>end_maintenance</c>
    /// and by deadline enforcement. Throws when the provider cannot be configured/verified (the session then stays active).
    /// </summary>
    private async Task<(RequestedMode Prior, ProviderState Verified)> RestorePriorModeAsync(EngineState working, MaintenanceSession session, CancellationToken cancellationToken)
    {
        RequestedMode prior = session.PriorMode;
        if (prior == RequestedMode.Maintenance)
        {
            prior = RequestedMode.Frozen;
        }

        ProtectionConfiguration configuration = working.Configuration ?? await DefaultConfigurationAsync(cancellationToken).ConfigureAwait(false);
        ProviderSelection selection = await _selector.SelectAsync(configuration.Provider, cancellationToken).ConfigureAwait(false);
        IProtectionProvider provider = ProviderForRequest(selection, wouldProtect: prior == RequestedMode.Frozen);

        ProviderState verified = await ApplyModeAsync(
            provider, prior, configuration, working, ensureExclusions: true, cancellationToken,
            thawRestarts: prior == RequestedMode.ThawedRestarts ? session.PriorThawRestartsRemaining ?? 1 : null).ConfigureAwait(false);

        working.RequestedMode = prior;
        working.ThawRestartsRemaining = prior == RequestedMode.ThawedRestarts ? session.PriorThawRestartsRemaining ?? 1 : null;
        working.Maintenance = null;
        return (prior, verified);
    }
}
