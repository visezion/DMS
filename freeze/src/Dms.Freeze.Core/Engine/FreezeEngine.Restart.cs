using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;

namespace Dms.Freeze.Core.Engine;

public sealed partial class FreezeEngine
{
    // ------------------------------------------------------------------------------------------------------------
    // Restart scheduling (reboot-loop guard, if_no_users, safe restart when the overlay is nearly full)
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// Registers a restart to be carried out right AFTER the state commit (never before, so the state is durable first).
    /// The <paramref name="outcome"/> object is filled in when the restart runs.
    /// </summary>
    private void QueueRestart(MutationContext context, RestartRequest request, string source, string reason, RestartOutcome outcome)
    {
        outcome.Requested = request.When;
        if (request.When == RestartWhen.None)
        {
            outcome.DeferredReason = "none_requested";
            return;
        }

        context.AfterCommit.Add(ct => ExecuteRestartAsync(request, source, reason, outcome, ct));
    }

    /// <summary>True when somebody is signed in (or the sessions cannot be enumerated: then assume yes, never restart blindly).</summary>
    internal bool HasUsersSignedIn()
    {
        if (_deps.Sessions is null)
        {
            return true;
        }

        try
        {
            return _deps.Sessions.GetSessions().Any(s => s.IsInteractive && !string.IsNullOrWhiteSpace(s.UserName));
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            EmitThrottled("error", EventSeverity.Warning, TimeSpan.FromMinutes(10), new Dictionary<string, object?>
            {
                ["operation"] = "session_enumeration",
                ["message"] = $"signed-in users could not be determined, assuming somebody is: {ex.Message}",
            });
            return true;
        }
    }

    private bool GuardAllows(EngineState state, bool force)
    {
        if (force)
        {
            return true;
        }

        DateTimeOffset cutoff = _clock.UtcNow - _options.RestartGuardWindow;
        return state.RestartAttempts.Count(a => a.At >= cutoff) < _options.MaxRestartsPerWindow;
    }

    /// <summary>Runs inside the mutation lock, after the commit that accompanied the request.</summary>
    private async Task ExecuteRestartAsync(RestartRequest request, string source, string reason, RestartOutcome outcome, CancellationToken cancellationToken, bool exempt = false)
    {
        outcome.Requested = request.When;
        int delay = Math.Clamp(request.DelaySeconds, 0, 3600);
        outcome.DelaySeconds = delay;

        IRestartExecutor? executor = _deps.RestartExecutor;
        if (executor is null)
        {
            outcome.DeferredReason = "executor_unavailable";
            return;
        }

        if (request.When == RestartWhen.IfNoUsers && HasUsersSignedIn())
        {
            EngineState pending = _state.Clone();
            pending.PendingRestart = new PendingRestartIntent
            {
                RequestedAt = _clock.UtcNow,
                DelaySeconds = delay,
                Message = request.Message,
                Reason = reason,
                BlockedBy = "users_signed_in",
            };
            await CommitAsync(pending, cancellationToken).ConfigureAwait(false);
            outcome.DeferredReason = "users_signed_in";
            Emit("restart_deferred", EventSeverity.Info, new Dictionary<string, object?>
            {
                ["source"] = source,
                ["reason"] = reason,
                ["note"] = "the restart happens as soon as nobody is signed in",
            });
            return;
        }

        if (!exempt && !GuardAllows(_state, request.Force))
        {
            outcome.DeferredReason = "restart_loop_guard";
            // Say so in the report ("waiting for restart"): the restart is NOT silently dropped.
            EngineState blocked = _state.Clone();
            blocked.BlockedRestart = new BlockedRestartInfo
            {
                Reason = reason,
                BlockedBy = "restart_loop_guard",
                Since = _state.BlockedRestart is { Reason: var earlier, BlockedBy: "restart_loop_guard" } known && earlier == reason ? known.Since : _clock.UtcNow,
            };
            if (blocked.PendingRestart is not null)
            {
                blocked.PendingRestart.BlockedBy = "restart_loop_guard";
            }

            await CommitAsync(blocked, cancellationToken).ConfigureAwait(false);
            Emit("restart_blocked_by_guard", EventSeverity.Warning, new Dictionary<string, object?>
            {
                ["source"] = source,
                ["reason"] = reason,
                ["max_restarts"] = _options.MaxRestartsPerWindow,
                ["window_minutes"] = (int)_options.RestartGuardWindow.TotalMinutes,
            });
            return;
        }

        string message = request.Message ?? $"DMS Freeze: this computer will restart ({reason}).";
        bool viaProvider = false;
        string? error = null;
        bool scheduled;

        IProtectionProvider? safeProvider = await SafeRestartProviderAsync(cancellationToken).ConfigureAwait(false);
        if (safeProvider is not null)
        {
            // Microsoft: restarting a nearly full overlay the normal way can take up to an hour; UWF's own restart is safe.
            ProviderOpResult r = await safeProvider.SafeRestartAsync(cancellationToken).ConfigureAwait(false);
            scheduled = r.Success;
            viaProvider = true;
            error = r.Success ? null : r.Message;
            if (scheduled)
            {
                Emit("restart_via_provider", EventSeverity.Warning, new Dictionary<string, object?>
                {
                    ["note"] = "the overlay is at or above its critical level, so the write filter's safe restart was used (the delay was ignored)",
                });
            }
        }
        else
        {
            RestartExecution r = await executor.ScheduleAsync(delay, message, cancellationToken).ConfigureAwait(false);
            scheduled = r.Scheduled;
            error = r.Error;
        }

        if (!scheduled)
        {
            outcome.DeferredReason = "failed";
            outcome.Error = error;
            Emit("restart_failed", EventSeverity.Warning, new Dictionary<string, object?> { ["source"] = source, ["error"] = error });
            return;
        }

        outcome.Scheduled = true;
        outcome.Via = viaProvider ? "provider" : "shutdown";
        EngineState working = _state.Clone();
        working.PendingRestart = null;
        working.BlockedRestart = null;
        working.RestartAttempts.RemoveAll(a => a.At < _clock.UtcNow - _options.RestartGuardWindow);

        // The guard counts only restarts the engine itself scheduled, and not those bounded by a dedicated guard (the refreeze completion) or forced by an operator: user and OS restarts
        // never reach this code, an agent power_action restarts through shutdown.exe and not through the engine.
        if (!exempt && !request.Force)
        {
            working.RestartAttempts.Add(new RestartAttempt { At = _clock.UtcNow, Source = source, Reason = reason });
        }

        await CommitAsync(working, cancellationToken).ConfigureAwait(false);
        Emit("restart_scheduled", EventSeverity.Info, new Dictionary<string, object?>
        {
            ["source"] = source,
            ["reason"] = reason,
            ["delay_seconds"] = delay,
            ["via"] = outcome.Via,
        });
    }

    /// <summary>The provider to restart through when the overlay is critical/exhausted and protection is active; otherwise null.</summary>
    private async Task<IProtectionProvider?> SafeRestartProviderAsync(CancellationToken cancellationToken)
    {
        ProviderSelection selection = await _selector.SelectAsync(PreferredProvider(_state), cancellationToken).ConfigureAwait(false);
        if (selection.Active is null || selection.ActiveCapability is null || !selection.ActiveCapability.Features.HasFlag(ProviderFeatures.SafeRestart))
        {
            return null;
        }

        ProviderState? state = await GetCachedProviderStateAsync(selection.Active, refresh: true, cancellationToken).ConfigureAwait(false);
        if (state is null || state.Outcome == ProbeOutcome.Failed || state.FilterCurrent != true)
        {
            return null;
        }

        OverlayStatus status = OverlayAnalysis.Status(state.Overlay);
        return status is OverlayStatus.Critical or OverlayStatus.Exhausted ? selection.Active : null;
    }

    /// <summary>Schedules a restart now (or when nobody is signed in).</summary>
    public Task<ScheduleRestartResult> ScheduleRestartAsync(ScheduleRestartRequest request, CancellationToken cancellationToken)
    {
        EnsureInitialised();
        if (request.When == RestartWhen.None)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "when must be now or if_no_users.");
        }

        RestartRequest restart = ValidateRestart(new RestartRequest
        {
            When = request.When,
            DelaySeconds = request.DelaySeconds,
            Message = request.Message,
            Force = request.Force,
        });

        return ExecuteAsync("schedule_restart", request.CommandId, false, context =>
        {
            var outcome = new RestartOutcome { Requested = restart.When };
            QueueRestart(context, restart, "schedule_restart", "restart requested", outcome);
            return Task.FromResult(new ScheduleRestartResult { Restart = outcome });
        }, cancellationToken);
    }

    /// <summary>Aborts a pending shutdown and drops a deferred "restart when nobody is signed in" intent.</summary>
    public async Task<CancelRestartResult> CancelRestartAsync(CancellationToken cancellationToken)
    {
        EnsureInitialised();
        await _mutex.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            bool cancelled = _deps.RestartExecutor is not null && await _deps.RestartExecutor.CancelAsync(cancellationToken).ConfigureAwait(false);
            bool cleared = false;
            if (_state.PendingRestart is not null && !_stateCorrupt)
            {
                EngineState working = _state.Clone();
                working.PendingRestart = null;
                working.BlockedRestart = null;
                await CommitAsync(working, cancellationToken).ConfigureAwait(false);
                cleared = true;
            }

            if (cancelled || cleared)
            {
                Emit("restart_cancelled", EventSeverity.Info, new Dictionary<string, object?> { ["shutdown_aborted"] = cancelled, ["intent_cleared"] = cleared });
            }

            return new CancelRestartResult { Cancelled = cancelled, DeferredIntentCleared = cleared };
        }
        finally
        {
            _mutex.Release();
        }
    }

    /// <summary>
    /// Loop step: carries out a deferred "restart when nobody is signed in" as soon as the machine is free, and drops intents that
    /// are stale or were overtaken by a boot.
    /// </summary>
    public async Task ProcessPendingRestartAsync(CancellationToken cancellationToken)
    {
        EnsureInitialised();
        if (_stateCorrupt || _state.PendingRestart is null)
        {
            return;
        }

        await _mutex.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            PendingRestartIntent? intent = _state.PendingRestart;
            if (intent is null)
            {
                return;
            }

            if (_clock.UtcNow - intent.RequestedAt > _options.PendingRestartExpiry)
            {
                EngineState expired = _state.Clone();
                expired.PendingRestart = null;
                await CommitAsync(expired, cancellationToken).ConfigureAwait(false);
                Emit("restart_intent_expired", EventSeverity.Info, new Dictionary<string, object?> { ["reason"] = intent.Reason });
                return;
            }

            if (!intent.Immediate && HasUsersSignedIn())
            {
                return;
            }

            var outcome = new RestartOutcome { Requested = RestartWhen.IfNoUsers };

            // A scheduled restart clears the intent; a blocked or failed one keeps it for the next tick.
            await ExecuteRestartAsync(
                new RestartRequest { When = RestartWhen.Now, DelaySeconds = intent.DelaySeconds, Message = intent.Message },
                "deferred", intent.Reason, outcome, cancellationToken, intent.Exempt).ConfigureAwait(false);
        }
        finally
        {
            _mutex.Release();
        }
    }
}
