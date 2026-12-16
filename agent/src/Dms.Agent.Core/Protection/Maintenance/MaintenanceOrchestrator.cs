using System.Net;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Jobs.Handlers;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Agent.Core.Protocol;
using Dms.Freeze.Client;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using FreezeErrors = Dms.Freeze.Core.ErrorCodes;

namespace Dms.Agent.Core.Protection.Maintenance;

/// <summary>Runs one maintenance task through the existing handler of its job type, in this process.</summary>
public interface IMaintenanceTaskExecutor
{
    Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(
        string jobType, Dictionary<string, object?> payload, string commandId, string deviceId, CancellationToken cancellationToken);
}

/// <summary>Posts the single, final job result of a maintenance run.</summary>
public interface IMaintenanceResultSink
{
    Task PostAsync(MaintenanceState state, string status, int exitCode, Dictionary<string, object?> result, CancellationToken cancellationToken);
}

/// <summary>Tunables of the orchestrator (the defaults are the production values).</summary>
public sealed class MaintenanceOptions
{
    /// <summary>Run the workflow in a background loop. Tests turn it off and drive <c>StepAsync</c> themselves.</summary>
    public bool AutoRun { get; init; } = true;

    /// <summary>How often the background loop looks at the engine while it waits (a restart, the engine, the network).</summary>
    public TimeSpan PollInterval { get; init; } = TimeSpan.FromSeconds(15);

    /// <summary>How long after the device was told to re-freeze it may take to come back protected.</summary>
    public TimeSpan RefreezeWait { get; init; } = TimeSpan.FromMinutes(10);

    /// <summary>A run that is still not finished this long after its deadline is closed as <c>timed_out</c> so that its result is never lost.</summary>
    public TimeSpan FinalizeGrace { get; init; } = TimeSpan.FromMinutes(30);

    /// <summary>The window is refused when the system drive has less free space than this.</summary>
    public long MinFreeBytes { get; init; } = 2L * 1024 * 1024 * 1024;

    /// <summary>Free bytes on the system drive, or <c>null</c> when unknown (an unknown value does not block).</summary>
    public Func<long?> FreeDiskBytes { get; init; } = DefaultFreeDiskBytes;

    /// <summary>How long <c>StartAsync</c> waits for the workflow's gate when no run is active (it never waits for a running task).</summary>
    public TimeSpan StartGateWait { get; init; } = TimeSpan.FromSeconds(5);

    /// <summary>How long <c>CancelAsync</c> waits for the workflow's gate to finish the cancellation itself; a running step is never waited for longer.</summary>
    public TimeSpan CancelGateWait { get; init; } = TimeSpan.FromSeconds(2);

    /// <summary>After an unconfirmed attempt to open the window the engine may still be committing; this long it is given before "no window" is believed.</summary>
    public TimeSpan AmbiguousStartGrace { get; init; } = TimeSpan.FromSeconds(90);

    /// <summary>A final result that the server has not taken for this long is dropped, so that it cannot block every later run on the device.</summary>
    public TimeSpan ResultRetention { get; init; } = TimeSpan.FromHours(24);

    private static long? DefaultFreeDiskBytes()
    {
        try
        {
            string? root = Path.GetPathRoot(Environment.SystemDirectory);
            return root is null ? null : new DriveInfo(root).AvailableFreeSpace;
        }
        catch (Exception)
        {
            return null;
        }
    }
}

/// <summary>What one pass of the state machine achieved.</summary>
public enum MaintenanceStep
{
    /// <summary>There is no run to continue (none, or its result was already posted).</summary>
    Idle,

    /// <summary>The state advanced; another pass can continue at once.</summary>
    Progress,

    /// <summary>Waiting for something outside the agent (a restart, the engine, the network).</summary>
    Blocked,

    /// <summary>The run is complete and its result was posted.</summary>
    Finished,
}

/// <summary>
/// The maintenance workflow (contract 4.1): <c>preflight</c> -> notify users -> <c>thaw_requested</c> (engine <c>begin_maintenance</c>,
/// restart) -> <c>thawed_verified</c> -> <c>executing</c> (the tasks, in order, through the existing handlers) -> <c>refreeze_requested</c>
/// (engine <c>end_maintenance</c>, restart) -> <c>verifying</c> -> <c>completed|failed|cancelled|timed_out</c>.
/// <list type="bullet">
/// <item><b>State.</b> Every step is persisted before the next one starts, in the agent state directory that the engine's
/// <c>dms_agent_state</c> preset excludes from the write filter, so a restart (the whole point of the workflow) cannot erase it. The
/// preflight refuses to start while the current session is protected and that directory is not excluded <i>in this session</i>.
/// The file holds the signed command, not a protection report; the signature is verified again before any task runs after a restart.</item>
/// <item><b>Engine-owned deadline.</b> The orchestrator never extends the window. It stops running tasks when the deadline passes and
/// treats a session that the engine already ended as <c>timed_out</c>.</item>
/// <item><b>Already thawed.</b> No restarts; the prior mode is restored at the end and the run completes without waiting for protection.</item>
/// <item><b>One result.</b> The job result is posted once, at the end, and re-posted (never re-computed) if the network was down.</item>
/// <item><b>No blocking.</b> After the window is open the workflow runs in a background loop, so check-ins continue.</item>
/// </list>
/// </summary>
public sealed class MaintenanceOrchestrator
{
    private readonly ProtectionRuntime _rt;
    private readonly MaintenanceStateStore _store;
    private readonly IMaintenanceTaskExecutor _tasks;
    private readonly IMaintenanceResultSink _sink;
    private readonly Func<SignedCommandDto, CancellationToken, Task<bool>> _verifySignedCommand;
    private readonly MaintenanceOptions _options;
    private readonly SemaphoreSlim _stepGate = new(1, 1);
    private readonly object _loopGate = new();
    private Task? _loop;
    private CancellationTokenSource? _taskCts;
    private volatile string? _cancelId;
    private readonly object _saveLock = new();
    private DateTime _finishedStateStamp;
    private string? _verifiedHash;
    private CancellationTokenSource? _killCts;

    public MaintenanceOrchestrator(
        ProtectionRuntime runtime,
        MaintenanceStateStore store,
        IMaintenanceTaskExecutor tasks,
        IMaintenanceResultSink sink,
        Func<SignedCommandDto, CancellationToken, Task<bool>> verifySignedCommand,
        MaintenanceOptions? options = null)
    {
        _rt = runtime;
        _store = store;
        _tasks = tasks;
        _sink = sink;
        _verifySignedCommand = verifySignedCommand;
        _options = options ?? new MaintenanceOptions();
    }

    /// <summary>The background loop, when one is running (tests await it).</summary>
    public Task? RunningLoop
    {
        get
        {
            lock (_loopGate)
            {
                return _loop;
            }
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Start
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// First delivery of a <c>protection_maintenance</c> job. Validates, runs the preflight, notifies the users and opens the window
    /// with the engine, all synchronously (so that a refusal is an ordinary failed result). On success the result is <i>deferred</i>:
    /// the rest of the workflow runs in the background and posts the one final result.
    /// </summary>
    public async Task<(string Status, int ExitCode, object? Result)> StartAsync(SignedCommandDto command, CancellationToken cancellationToken)
    {
        CommandEnvelopeDto envelope = command.Envelope;
        MaintenanceRequest request;
        try
        {
            request = MaintenanceRequest.Parse(PayloadReader.From(envelope));
        }
        catch (PayloadException ex)
        {
            return await RejectAsync(FreezeErrors.InvalidRequest, ex.Message, MaintenancePhases.Preflight, null, cancellationToken).ConfigureAwait(false);
        }

        // Answered from the persisted state, without waiting for the workflow: a task that runs for an hour must not hold up the check-in loop
        // that is delivering this command (a repeated delivery, or a second maintenance request, is answered at once).
        if (await AnswerFromPersistedStateAsync(request, envelope, cancellationToken).ConfigureAwait(false) is { } early)
        {
            return early;
        }

        // No run is active, so the workflow is idle and its gate is free; it is not worth waiting for.
        if (!await _stepGate.WaitAsync(_options.StartGateWait, cancellationToken).ConfigureAwait(false))
        {
            return await RejectAsync(FreezeErrors.MaintenanceActive, "The maintenance workflow of this device is busy; the command can be sent again shortly.", MaintenancePhases.Preflight, request, cancellationToken).ConfigureAwait(false);
        }

        try
        {
            // Another delivery may have started a run while this one waited for the gate.
            if (await AnswerFromPersistedStateAsync(request, envelope, cancellationToken).ConfigureAwait(false) is { } late)
            {
                return late;
            }

            // Preflight (contract 4.1): engine reachable, provider available, no conflicting maintenance, durable state, disk space.
            ProtectionReport? report = await _rt.Reports.TryCollectAsync(cancellationToken).ConfigureAwait(false);
            (string Code, string Message)? refusal = Preflight(report);
            if (refusal is { } problem)
            {
                return await RejectAsync(problem.Code, problem.Message, MaintenancePhases.Preflight, request, cancellationToken).ConfigureAwait(false);
            }

            ProtectionReport engineReport = report!;
            DateTimeOffset now = _rt.Clock();
            var state = new MaintenanceState
            {
                MaintenanceId = request.MaintenanceId,
                CommandId = envelope.CommandId,
                ServerCommandId = request.ServerCommandId,
                SignedCommand = JsonSerializer.SerializeToElement(command),
                Phase = MaintenancePhases.Preflight,
                DurationMinutes = request.DurationMinutes,
                RestartDelaySeconds = request.RestartDelaySeconds,
                LockUsers = request.LockUsers,
                RequireNoUsers = request.RequireNoUsers,
                NotifyMessage = request.NotifyMessage,
                CreatedAt = now,
                PriorMode = engineReport.RequestedMode?.ToWire(),
                PreSessionThawed = engineReport.EffectiveState == EffectiveState.Unprotected,
                Tasks = request.Tasks.Select(t => new MaintenanceTaskState { Index = t.Index, JobType = t.JobType, ContinueOnError = t.ContinueOnError }).ToList(),
            };
            state.AddLog(now, MaintenancePhases.Preflight, $"Preflight passed ({request.Tasks.Count} task(s), window {request.DurationMinutes} minute(s)).");

            // Persist BEFORE the window opens: the restart it asks for can happen at once, and the state must be there when the agent comes back.
            Save(state);
            _verifiedHash = CommandHash(_store.Load() ?? state); // the first delivery was verified by the job processor; what is on disk now is that command

            BeginMaintenanceResult begin;
            try
            {
                begin = await _rt.Engine.BeginMaintenanceAsync(
                    new BeginMaintenanceRequest
                    {
                        MaintenanceId = state.MaintenanceId,
                        DurationMinutes = request.DurationMinutes,
                        LockUsers = request.LockUsers,
                        RequireNoUsers = request.RequireNoUsers,
                        TasksTotal = request.Tasks.Count,
                        Restart = new RestartRequest { When = RestartWhen.Now, DelaySeconds = request.RestartDelaySeconds, Message = request.NotifyMessage },
                        CommandId = EngineId(state, "begin"),
                    },
                    cancellationToken).ConfigureAwait(false);
            }
            catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
            {
                throw;
            }
            catch (Exception ex) when (IsAmbiguous(ex))
            {
                // The engine may have opened the window and queued the restart although this call failed (a timeout, a lost connection).
                // Throwing the state away now could leave a thawed device that nobody manages, so the run is kept and the workflow finds out
                // from the engine's own report (AdoptInterruptedStartAsync).
                state.StartAmbiguous = true;
                state.AddLog(_rt.Clock(), MaintenancePhases.Preflight, $"Opening the window was not confirmed ({ex.GetType().Name}); the workflow checks with the engine.");
                Save(state);
                if (_options.AutoRun)
                {
                    StartLoopIfNeeded(cancellationToken);
                }

                return (JobStatuses.Deferred, 0, null);
            }
            catch (Exception ex)
            {
                // The engine answered with a refusal: nothing was started. Discard the state and report the engine's own error code.
                _store.Delete();
                (string code, string message, _, _) = FreezeErrorMapper.Map(ex);
                return await RejectAsync(code, message, MaintenancePhases.Preflight, request, cancellationToken).ConfigureAwait(false);
            }

            state.StartedAt = begin.Maintenance.StartedAt;
            state.DeadlineAt = begin.Maintenance.DeadlineAt;
            state.AlreadyThawed = begin.AlreadyThawed;
            state.RestartScheduled = begin.Restart.Scheduled;
            if (begin.AlreadyThawed)
            {
                state.Phase = MaintenancePhases.ThawedVerified;
                state.AddLog(now, MaintenancePhases.ThawedVerified, "The device is already thawed: no restart is needed and the prior mode is restored at the end.");
            }
            else if (begin.Restart.Scheduled)
            {
                state.Phase = MaintenancePhases.ThawRequested;
                state.RestartsScheduled = 1;
                state.AddLog(now, MaintenancePhases.ThawRequested, $"The engine opened the window and scheduled the restart into the thawed session (in {begin.Restart.DelaySeconds ?? request.RestartDelaySeconds} s).");
            }
            else
            {
                // The device cannot enter the thawed session by itself: close the window again instead of leaving a half started run.
                string reason = begin.Restart.DeferredReason ?? begin.Restart.Error ?? "unknown reason";
                await TryEndEngineAsync(state, "failed", $"restart not scheduled: {reason}", cancellationToken).ConfigureAwait(false);
                _store.Delete();
                string code = begin.Restart.DeferredReason == "restart_loop_guard" ? FreezeErrors.StateConflict : FreezeErrors.InternalError;
                return await RejectAsync(code, $"The engine opened the window but could not schedule the restart into the thawed session ({reason}); the window was closed.", MaintenancePhases.ThawRequested, request, cancellationToken).ConfigureAwait(false);
            }

            // Tell the users now that the window is open (before the restart that was scheduled for it). Not when the window was refused, and
            // not when require_no_users is set: nobody is supposed to be there.
            if (!request.RequireNoUsers && request.NotifyTitle is not null && request.NotifyMessage is not null)
            {
                int timeout = request.RestartDelaySeconds == 0 ? 60 : request.RestartDelaySeconds;
                NotifyOutcome notified = UserNotifier.Notify(_rt.Wts, request.NotifyTitle, request.NotifyMessage, timeout);
                state.AddLog(_rt.Clock(), state.Phase, notified.Error is not null
                    ? $"Users could not be notified: {notified.Error}"
                    : $"Users notified ({notified.Delivered} of {notified.Displayable} session(s)).");
            }

            Save(state);
            if (_options.AutoRun)
            {
                StartLoopIfNeeded(cancellationToken);
            }

            return (JobStatuses.Deferred, 0, null);
        }
        finally
        {
            _stepGate.Release();
        }
    }

    /// <summary>The answer that needs no workflow: a repeated delivery of a command this agent has started, or a refusal because a run is active.</summary>
    private async Task<(string Status, int ExitCode, object? Result)?> AnswerFromPersistedStateAsync(
        MaintenanceRequest request, CommandEnvelopeDto envelope, CancellationToken ct)
    {
        MaintenanceState? existing = _store.Load();
        if (existing is not null && IsSameCommand(existing, request, envelope))
        {
            return await ReplayStartAsync(existing, ct).ConfigureAwait(false);
        }

        if (existing is { ResultPosted: false })
        {
            string which = string.Equals(existing.MaintenanceId, request.MaintenanceId, StringComparison.OrdinalIgnoreCase) ? "This maintenance run is" : "Another maintenance run is";
            return await RejectAsync(FreezeErrors.MaintenanceActive, $"{which} still in progress on this device.", MaintenancePhases.Preflight, request, ct).ConfigureAwait(false);
        }

        return null;
    }

    /// <summary>A failure after which the engine may or may not have done what was asked: a timeout, a lost connection or an answer that could not be read.</summary>
    private static bool IsAmbiguous(Exception ex) =>
        ex is FreezeTimeoutException or FreezeProtocolException or FreezeEngineUnavailableException { ServiceNotRunning: false };

    /// <summary>The hash of the persisted signed command, which says whether what is about to run is what was verified.</summary>
    private static string CommandHash(MaintenanceState state) =>
        Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(state.SignedCommand.GetRawText())));

    /// <summary>The persisted run was started by this very command (the same server command id, or the same job run): a repeated delivery.</summary>
    private static bool IsSameCommand(MaintenanceState existing, MaintenanceRequest request, CommandEnvelopeDto envelope) =>
        (request.ServerCommandId is not null && string.Equals(existing.ServerCommandId, request.ServerCommandId, StringComparison.OrdinalIgnoreCase))
        || string.Equals(existing.CommandId, envelope.CommandId, StringComparison.OrdinalIgnoreCase);

    /// <summary>
    /// A command id this agent has already started (contract section 4: a repeat returns the original outcome, also after a restart). A run that
    /// is still going, or whose result is still to be posted, continues on its own and posts its one result; a finished run answers with the
    /// outcome it recorded. Nothing is started, and the engine is not asked to open another window.
    /// </summary>
    private async Task<(string Status, int ExitCode, object? Result)> ReplayStartAsync(MaintenanceState existing, CancellationToken ct)
    {
        if (!existing.ResultPosted)
        {
            return (JobStatuses.Deferred, 0, null);
        }

        JsonElement protection = await _rt.Reports.CollectJsonAsync(ct).ConfigureAwait(false);
        Dictionary<string, object?> result = MaintenanceResultBuilder.Build(existing, protection, _rt.Clock());
        result["replayed"] = true;
        bool success = string.Equals(existing.FinalOutcome, MaintenancePhases.Completed, StringComparison.Ordinal);
        return (success ? "success" : "failed", success ? 0 : 1, result);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Resume, cancel, background loop
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>Starts the background loop when an unfinished run is persisted (after an agent or device restart). Cheap when there is none.</summary>
    public void ResumeIfPending(CancellationToken lifetime)
    {
        if (!_options.AutoRun || !_store.Exists)
        {
            return;
        }

        // A finished run stays on disk as the record of the last run: look at it once, not on every check-in.
        DateTime stamp = File.GetLastWriteTimeUtc(_store.FilePath);
        if (stamp == _finishedStateStamp)
        {
            return;
        }

        MaintenanceState? state;
        try
        {
            state = _store.Load();
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            _rt.Log.Warning("The maintenance state could not be read; it is looked at again at the next check-in.", ex);
            return;
        }

        if (state is { ResultPosted: false })
        {
            StartLoopIfNeeded(lifetime);
        }
        else if (state is not null)
        {
            _finishedStateStamp = stamp;
        }
    }

    /// <summary>The id of the maintenance run this agent still has open (not finished and not yet posted), or <c>null</c>.</summary>
    public string? ActiveMaintenanceId()
    {
        MaintenanceState? state = _store.Load();
        return state is null || state.ResultPosted || state.FinalOutcome is not null ? null : state.MaintenanceId;
    }

    /// <summary>
    /// Cancels the run with this id: stops the task that is running, ends the engine's window with outcome <c>cancelled</c> (the engine
    /// restores the prior mode; a restart re-freezes a device the window had thawed) and posts the
    /// maintenance job's result with phase <c>cancelled</c>. Returns <c>null</c> when this agent has no such run.
    /// </summary>
    public async Task<MaintenanceState?> CancelAsync(string maintenanceId, CancellationToken cancellationToken)
    {
        bool requested = false;
        lock (_saveLock)
        {
            // Read, change and write happen under the same lock as every save of a running step: neither can overwrite the other's newer state.
            MaintenanceState? state = _store.Load();
            if (state is null || state.ResultPosted || !string.Equals(state.MaintenanceId, maintenanceId, StringComparison.OrdinalIgnoreCase))
            {
                return null;
            }

            if (state.FinalOutcome is null)
            {
                // The in-process flag as well as the file: a step that is running holds its own copy of the state and re-applies the flag when it saves.
                _cancelId = state.MaintenanceId;
                state.CancelRequested = true;
                state.AddLog(_rt.Clock(), state.Phase, "Cancellation requested.");
                _store.Save(state);
                requested = true;
            }
        }

        if (requested)
        {
            // A task that is running is stopped through its token, and an installer it started is ended with it.
            try
            {
                _taskCts?.Cancel();
                _killCts?.Cancel();
            }
            catch (ObjectDisposedException)
            {
                // The task just finished.
            }
        }

        // Finish the cancellation here when nothing is running (the usual case before the window opened). A step that is running is
        // not waited for beyond a moment: the background loop does the rest, and a cancel job that waited would hold up the check-in loop
        // that delivers it.
        if (await _stepGate.WaitAsync(_options.CancelGateWait, cancellationToken).ConfigureAwait(false))
        {
            try
            {
                MaintenanceStep step;
                int guard = 0;
                do
                {
                    step = await StepCoreAsync(cancellationToken).ConfigureAwait(false);
                }
                while (step == MaintenanceStep.Progress && ++guard < 20);
            }
            finally
            {
                _stepGate.Release();
            }
        }

        return _store.Load();
    }

    private void StartLoopIfNeeded(CancellationToken lifetime)
    {
        lock (_loopGate)
        {
            if (_loop is { IsCompleted: false })
            {
                return;
            }

            _loop = Task.Run(() => RunLoopAsync(lifetime), CancellationToken.None);
        }
    }

    private async Task RunLoopAsync(CancellationToken lifetime)
    {
        int unexpected = 0;
        while (!lifetime.IsCancellationRequested)
        {
            MaintenanceStep step;
            try
            {
                step = await StepAsync(lifetime).ConfigureAwait(false);
                unexpected = 0;
            }
            catch (OperationCanceledException) when (lifetime.IsCancellationRequested)
            {
                return;
            }
            catch (Exception ex)
            {
                unexpected++;
                _rt.Log.Error($"The maintenance workflow hit an unexpected error (attempt {unexpected}); it is retried.", ex);
                step = MaintenanceStep.Blocked;
            }

            if (step is MaintenanceStep.Idle or MaintenanceStep.Finished)
            {
                return;
            }

            if (step == MaintenanceStep.Blocked)
            {
                try
                {
                    await _rt.Delay(_options.PollInterval, lifetime).ConfigureAwait(false);
                }
                catch (OperationCanceledException) when (lifetime.IsCancellationRequested)
                {
                    return;
                }
            }
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // The state machine
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>One pass of the state machine over the persisted state and the engine's current report. Serialised.</summary>
    internal async Task<MaintenanceStep> StepAsync(CancellationToken cancellationToken)
    {
        await _stepGate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            return await StepCoreAsync(cancellationToken).ConfigureAwait(false);
        }
        finally
        {
            _stepGate.Release();
        }
    }

    private async Task<MaintenanceStep> StepCoreAsync(CancellationToken ct)
    {
        MaintenanceState? state = _store.Load();
        if (state is null || state.ResultPosted)
        {
            return MaintenanceStep.Idle;
        }

        DateTimeOffset now = _rt.Clock();
        if (state.FinalOutcome is not null)
        {
            // Decided earlier; only the posting is outstanding (the network was down).
            return await PostFinalAsync(state, ct).ConfigureAwait(false);
        }

        DateTimeOffset limit = (state.DeadlineAt ?? state.CreatedAt.AddMinutes(state.DurationMinutes)) + _options.FinalizeGrace;
        if (now > limit)
        {
            return await FinalizeAsync(state, MaintenancePhases.TimedOut, FreezeErrors.Timeout, "The maintenance run did not finish within its window; it was closed so that its result is not lost.", ct).ConfigureAwait(false);
        }

        ProtectionReport? report = await _rt.Reports.TryCollectAsync(ct).ConfigureAwait(false);
        if (report is not { Source: ReportSource.Engine })
        {
            return MaintenanceStep.Blocked; // The engine is restarting or unreachable; the deadline check above bounds the wait.
        }

        MaintenanceSession session = SessionOf(report, state);
        switch (state.Phase)
        {
            case MaintenancePhases.Preflight:
                return await AdoptInterruptedStartAsync(state, session, ct).ConfigureAwait(false);
            case MaintenancePhases.ThawRequested:
                return await OnThawRequestedAsync(state, report, session, ct).ConfigureAwait(false);
            case MaintenancePhases.ThawedVerified:
            case MaintenancePhases.Executing:
                return await OnExecutingAsync(state, report, session, ct).ConfigureAwait(false);
            case MaintenancePhases.RefreezeRequested:
                return await OnRefreezeRequestedAsync(state, report, session, ct).ConfigureAwait(false);
            case MaintenancePhases.Verifying:
                return await OnVerifyingAsync(state, report, ct).ConfigureAwait(false);
            default:
                return await FinalizeAsync(state, MaintenancePhases.Failed, FreezeErrors.InternalError, $"The persisted phase '{state.Phase}' is not valid.", ct).ConfigureAwait(false);
        }
    }

    /// <summary>The engine's view of our window, or <c>null</c> when it has none (it ended: deadline, cancellation, recovery code).</summary>
    private sealed record MaintenanceSession(MaintenanceReport? Report)
    {
        public bool Open => Report is not null;
    }

    private static MaintenanceSession SessionOf(ProtectionReport report, MaintenanceState state) =>
        new(report.Maintenance is { } m && string.Equals(m.Id, state.MaintenanceId, StringComparison.OrdinalIgnoreCase) ? m : null);

    /// <summary>The agent was interrupted between asking the engine to open the window and saving the answer: continue from the engine's view.</summary>
    private async Task<MaintenanceStep> AdoptInterruptedStartAsync(MaintenanceState state, MaintenanceSession session, CancellationToken ct)
    {
        DateTimeOffset now = _rt.Clock();
        if (!session.Open)
        {
            // After an unconfirmed attempt the engine may still be committing: give it a moment before concluding that it never opened the window.
            if (state.StartAmbiguous && now < state.CreatedAt + _options.AmbiguousStartGrace)
            {
                return MaintenanceStep.Blocked;
            }

            return await RejectPostAsync(
                state,
                FreezeErrors.InternalError,
                state.StartAmbiguous
                    ? "The engine did not confirm opening the maintenance window and none exists; nothing was changed."
                    : "The agent was interrupted before the engine opened the maintenance window; nothing was changed.",
                ct).ConfigureAwait(false);
        }

        state.StartedAt = session.Report!.StartedAt;
        state.DeadlineAt = session.Report.DeadlineAt;
        state.AlreadyThawed = state.PreSessionThawed;
        state.RestartScheduled = !state.AlreadyThawed;
        state.RestartsScheduled = state.AlreadyThawed ? 0 : 1;
        state.Phase = state.AlreadyThawed ? MaintenancePhases.ThawedVerified : MaintenancePhases.ThawRequested;
        state.AddLog(now, state.Phase, "Continued after an interruption while the window was opening.");
        Save(state);
        return MaintenanceStep.Progress;
    }

    private async Task<MaintenanceStep> OnThawRequestedAsync(MaintenanceState state, ProtectionReport report, MaintenanceSession session, CancellationToken ct)
    {
        DateTimeOffset now = _rt.Clock();
        if (!session.Open)
        {
            return await OnSessionGoneAsync(state, report, ct).ConfigureAwait(false);
        }

        if (report.EffectiveState == EffectiveState.Maintenance)
        {
            // The provider confirms the current session is thawed (the engine normally advances its own phase at boot).
            if (session.Report!.Phase == MaintenancePhase.ThawRequested)
            {
                await TryUpdateEngineAsync(state, phase: MaintenancePhase.ThawedVerified, ct: ct).ConfigureAwait(false);
            }

            state.Phase = MaintenancePhases.ThawedVerified;
            state.AddLog(now, MaintenancePhases.ThawedVerified, "The provider confirms the current session is thawed.");
            Save(state);
            return MaintenanceStep.Progress;
        }

        if (IsCancelRequested(state))
        {
            // Cancelled before the restart happened: close the window, drop the pending restart, nothing was changed.
            try
            {
                await _rt.Engine.CancelRestartAsync(ct).ConfigureAwait(false);
            }
            catch (Exception ex) when (ex is not OperationCanceledException)
            {
                _rt.Log.Warning("The pending thaw restart could not be cancelled.", ex);
            }

            // Whether a restart is still needed is decided when the window is ended, from the provider's report of the session: one that was
            // never thawed needs none, one that the restart has already thawed does.
            state.PendingOutcome = MaintenancePhases.Cancelled;
            state.Phase = MaintenancePhases.RefreezeRequested;
            Save(state);
            return MaintenanceStep.Progress;
        }

        return MaintenanceStep.Blocked; // Still the protected session: waiting for the restart.
    }

    private async Task<MaintenanceStep> OnExecutingAsync(MaintenanceState state, ProtectionReport report, MaintenanceSession session, CancellationToken ct)
    {
        DateTimeOffset now = _rt.Clock();
        if (!session.Open)
        {
            return await OnSessionGoneAsync(state, report, ct).ConfigureAwait(false);
        }

        if (report.EffectiveState != EffectiveState.Maintenance)
        {
            if (report.EffectiveState is EffectiveState.Protected or EffectiveState.Partial)
            {
                await TryEndEngineAsync(state, "failed", "the current session is protected", ct).ConfigureAwait(false);
                return await FinalizeAsync(state, MaintenancePhases.Failed, FreezeErrors.VerificationFailed, "The provider reports the current session as protected, so no task was run.", ct).ConfigureAwait(false);
            }

            return MaintenanceStep.Blocked; // Not confirmed yet (the provider is still starting).
        }

        // The tasks run as SYSTEM: check the persisted command's signature again (once per run and process) before the first of them is executed.
        // Only what is about to run depends on it, so nothing else waits for the keyset. A command that does not verify is a failed run like any
        // other: the device is thawed at this point, so it goes through the normal re-freeze (window ended, restart, verification).
        // "Once" means once per content: what is on disk now has to be the command that was verified, so a changed file is checked again.
        if (state.Tasks.Any(t => t.Status == MaintenanceTaskStatus.Pending)
            && !string.Equals(_verifiedHash, CommandHash(state), StringComparison.Ordinal))
        {
            switch (await VerifyAsync(state, ct).ConfigureAwait(false))
            {
                case Verification.Invalid:
                    MarkRunNotExecuted(state, FreezeErrors.Unauthorized, "The persisted maintenance command failed signature verification.");
                    state.PendingOutcome = MaintenancePhases.Failed;
                    state.Phase = MaintenancePhases.RefreezeRequested;
                    state.AddLog(now, MaintenancePhases.RefreezeRequested, "No task was run; returning the device to its prior mode.");
                    Save(state);
                    return MaintenanceStep.Progress;
                case Verification.Unavailable:
                    return MaintenanceStep.Blocked;
            }
        }

        if (state.Phase == MaintenancePhases.ThawedVerified)
        {
            await TryUpdateEngineAsync(state, phase: MaintenancePhase.Executing, tasksTotal: state.Tasks.Count, ct: ct).ConfigureAwait(false);
            state.Phase = MaintenancePhases.Executing;
            state.AddLog(now, MaintenancePhases.Executing, $"Running {state.Tasks.Count} task(s).");
            Save(state);
        }

        string outcome = await RunTasksAsync(state, ct).ConfigureAwait(false);
        state.PendingOutcome = outcome;
        state.Phase = MaintenancePhases.RefreezeRequested;
        state.AddLog(_rt.Clock(), MaintenancePhases.RefreezeRequested, $"Tasks finished with outcome '{outcome}'; returning the device to its prior mode.");
        Save(state);
        return MaintenanceStep.Progress;
    }

    private const string SkippedAfterFailure = "skipped after an earlier task failed";
    private const string SkippedAtDeadline = "the maintenance deadline passed";
    private const string StoppedAtDeadline = "stopped at the maintenance deadline";
    private const string SkippedByCancel = "cancelled";

    /// <summary>Records that no task of this run was (or will be) executed because the persisted command is not what the server signed.</summary>
    private void MarkRunNotExecuted(MaintenanceState state, string code, string problem)
    {
        _rt.Log.Warning($"The maintenance tasks were not run: {problem}");
        foreach (MaintenanceTaskState pending in state.Tasks.Where(t => t.Status is MaintenanceTaskStatus.Pending or MaintenanceTaskStatus.Running))
        {
            pending.Status = MaintenanceTaskStatus.Skipped;
            pending.Error = "not run: the persisted command is not the one that was signed";
        }

        state.ErrorCode = code;
        state.ErrorMessage = problem.TrimEnd('.') + ". No task was run.";
        Save(state);
    }

    /// <summary>
    /// The tasks to run, read from the <b>signed</b> command: what runs (the job type and the payload) is exactly what the server signed. The
    /// recorded run in the state file has to agree with it (same number of tasks, same job type at each position); otherwise nothing runs.
    /// </summary>
    private static bool TryReadSignedTasks(
        MaintenanceState state, SignedCommandDto command, out List<(string JobType, JsonElement Payload)> tasks, out string code, out string problem)
    {
        tasks = [];
        code = FreezeErrors.InvalidRequest;
        problem = string.Empty;

        JsonElement payload = JsonSerializer.SerializeToElement(command.Envelope.Payload);
        if (payload.ValueKind != JsonValueKind.Object || !payload.TryGetProperty("tasks", out JsonElement list) || list.ValueKind != JsonValueKind.Array)
        {
            problem = "The persisted maintenance command has no task list.";
            return false;
        }

        if (!payload.TryGetProperty("maintenance_id", out JsonElement signedId) || signedId.ValueKind != JsonValueKind.String
            || !string.Equals(signedId.GetString(), state.MaintenanceId, StringComparison.OrdinalIgnoreCase))
        {
            code = FreezeErrors.Unauthorized;
            problem = "The maintenance id of the signed command does not match the recorded run.";
            return false;
        }

        JsonElement[] items = list.EnumerateArray().ToArray();
        if (items.Length != state.Tasks.Count)
        {
            code = FreezeErrors.Unauthorized;
            problem = "The task list of the signed command does not match the recorded run.";
            return false;
        }

        for (int i = 0; i < items.Length; i++)
        {
            JsonElement item = items[i];
            if (item.ValueKind != JsonValueKind.Object
                || !item.TryGetProperty("job_type", out JsonElement type) || type.ValueKind != JsonValueKind.String
                || !item.TryGetProperty("payload", out JsonElement taskPayload) || taskPayload.ValueKind != JsonValueKind.Object)
            {
                problem = $"Task {i + 1} of the persisted maintenance command is malformed.";
                return false;
            }

            string jobType = type.GetString() ?? string.Empty;
            MaintenanceTaskState? recorded = state.Tasks.FirstOrDefault(t => t.Index == i);
            if (recorded is null || !string.Equals(recorded.JobType, jobType, StringComparison.OrdinalIgnoreCase))
            {
                code = FreezeErrors.Unauthorized;
                problem = $"Task {i + 1} is recorded as '{recorded?.JobType}' but the signed command says '{jobType}'.";
                return false;
            }

            if (!ProtectionJobTypes.MaintenanceTaskTypes.Contains(jobType))
            {
                code = FreezeErrors.InvalidRequest;
                problem = $"Task {i + 1}: the job type '{jobType}' is not allowed in a maintenance window.";
                return false;
            }

            tasks.Add((jobType, taskPayload));
        }

        return true;
    }

    /// <summary>Runs the pending tasks in order. Returns the outcome the tasks produced (completed, failed, cancelled, timed_out).</summary>
    private async Task<string> RunTasksAsync(MaintenanceState state, CancellationToken ct)
    {
        SignedCommandDto command = state.GetSignedCommand();
        if (!TryReadSignedTasks(state, command, out List<(string JobType, JsonElement Payload)> signedTasks, out string code, out string problem))
        {
            // Not a task failure but a damaged or altered run: nothing is executed, and the device is returned to its prior mode.
            MarkRunNotExecuted(state, code, problem);
            return MaintenancePhases.Failed;
        }

        bool stop = state.Tasks.Any(t => t.Status == MaintenanceTaskStatus.Failed && !t.ContinueOnError);

        foreach (MaintenanceTaskState task in state.Tasks.OrderBy(t => t.Index))
        {
            if (task.Status is MaintenanceTaskStatus.Succeeded or MaintenanceTaskStatus.Failed or MaintenanceTaskStatus.Skipped)
            {
                continue;
            }

            DateTimeOffset now = _rt.Clock();
            bool deadlinePassed = state.DeadlineAt is { } due && now >= due;
            if (stop || IsCancelRequested(state) || deadlinePassed)
            {
                task.Status = MaintenanceTaskStatus.Skipped;
                task.Error = IsCancelRequested(state) ? SkippedByCancel : stop ? SkippedAfterFailure : SkippedAtDeadline;
                stop = true;
                Save(state);
                continue;
            }

            if (task.Status == MaintenanceTaskStatus.Running)
            {
                // The agent or the device stopped while this task ran: whether it finished is unknown, and it is not repeated blindly.
                task.Status = MaintenanceTaskStatus.Failed;
                task.FinishedAt = now;
                task.Error = "interrupted by a restart or an agent stop; the outcome is unknown";
                state.AddLog(now, MaintenancePhases.Executing, $"Task {task.Index + 1} ({task.JobType}) was interrupted; the outcome is unknown.");
                Save(state);
                stop |= !task.ContinueOnError;
                continue;
            }

            await RunOneTaskAsync(state, task, signedTasks[task.Index].JobType, signedTasks[task.Index].Payload, command.Envelope.DeviceId, ct).ConfigureAwait(false);
            if (IsCancelRequested(state) || task.Error == StoppedAtDeadline || (task.Status == MaintenanceTaskStatus.Failed && !task.ContinueOnError))
            {
                stop = true;
            }
        }

        state.CancelRequested |= IsCancelRequested(state);
        return OutcomeOf(state);
    }

    /// <summary>The outcome the task states imply: cancelled, timed out, failed (a task without continue_on_error failed) or completed.</summary>
    internal static string OutcomeOf(MaintenanceState state)
    {
        if (state.CancelRequested)
        {
            return MaintenancePhases.Cancelled;
        }

        if (state.Tasks.Any(t => t.Error is SkippedAtDeadline or StoppedAtDeadline))
        {
            return MaintenancePhases.TimedOut;
        }

        return state.Tasks.Any(t => t.Status == MaintenanceTaskStatus.Failed && !t.ContinueOnError)
            ? MaintenancePhases.Failed
            : MaintenancePhases.Completed;
    }

    /// <summary>Runs one task through its handler and records the outcome (the deadline and a cancellation stop it).</summary>
    private async Task RunOneTaskAsync(MaintenanceState state, MaintenanceTaskState task, string jobType, JsonElement payload, string deviceId, CancellationToken ct)
    {
        DateTimeOffset started = _rt.Clock();
        task.Status = MaintenanceTaskStatus.Running;
        task.StartedAt = started;
        state.AddLog(started, MaintenancePhases.Executing, $"Task {task.Index + 1} of {state.Tasks.Count} ({task.JobType}) started.");
        Save(state);

        using var cts = CancellationTokenSource.CreateLinkedTokenSource(ct);
        // Cancelled by the deadline or by an operator, but not by the service stopping: an installer that is already running is only ended for
        // those two reasons (a stopping service leaves it to finish, as it always did).
        using var killCts = new CancellationTokenSource();
        if (state.DeadlineAt is { } deadline)
        {
            TimeSpan left = deadline - started;
            TimeSpan wait = left > TimeSpan.Zero ? left : TimeSpan.Zero;
            cts.CancelAfter(wait);
            killCts.CancelAfter(wait);
        }

        _taskCts = cts;
        _killCts = killCts;
        if (IsCancelRequested(state))
        {
            // A cancellation that arrived just before the tokens existed.
            cts.Cancel();
            killCts.Cancel();
        }

        ProcessRunner.KillOnCancel.Value = killCts.Token;
        try
        {
            Dictionary<string, object?> taskPayload = JsonSerializer.Deserialize<Dictionary<string, object?>>(payload.GetRawText()) ?? [];
            (string status, int exitCode, object? result) = await _tasks.ExecuteAsync(
                jobType, taskPayload, $"{state.CommandId}:task:{task.Index}", deviceId, cts.Token).ConfigureAwait(false);
            task.ExitCode = exitCode;
            task.Output = MaintenanceResultBuilder.Summarize(result);
            if (string.Equals(status, "success", StringComparison.OrdinalIgnoreCase))
            {
                task.Status = MaintenanceTaskStatus.Succeeded;
            }
            else
            {
                task.Status = MaintenanceTaskStatus.Failed;
                task.Error = task.Output?.GetValueOrDefault("error") ?? task.Output?.GetValueOrDefault("message") ?? $"the handler returned '{status}'";
                if (killCts.IsCancellationRequested)
                {
                    // The process was ended by the deadline or by a cancellation: that, not its exit code, is the reason.
                    task.Error = IsCancelRequested(state) ? SkippedByCancel : StoppedAtDeadline;
                }
            }
        }
        catch (OperationCanceledException) when (ct.IsCancellationRequested)
        {
            // The service is stopping: leave the task "running"; it is marked interrupted when the run continues.
            throw;
        }
        catch (OperationCanceledException)
        {
            task.Status = MaintenanceTaskStatus.Failed;
            task.Error = IsCancelRequested(state) ? SkippedByCancel : StoppedAtDeadline;
        }
        catch (Exception ex)
        {
            task.Status = MaintenanceTaskStatus.Failed;
            task.Error = ProtectionLogRedactor.Sanitize(ex.Message);
        }
        finally
        {
            _taskCts = null;
            _killCts = null;
            ProcessRunner.KillOnCancel.Value = default;
        }

        DateTimeOffset finished = _rt.Clock();
        task.FinishedAt = finished;
        state.AddLog(finished, MaintenancePhases.Executing, $"Task {task.Index + 1} ({task.JobType}) {task.Status}{(task.Error is null ? string.Empty : ": " + task.Error)}.");
        Save(state);
        await TryUpdateEngineAsync(
            state,
            tasksCompleted: state.Tasks.Count(t => t.Status is MaintenanceTaskStatus.Succeeded or MaintenanceTaskStatus.Failed),
            lastError: task.Status == MaintenanceTaskStatus.Failed ? task.Error : null,
            ct: ct).ConfigureAwait(false);
    }

    private async Task<MaintenanceStep> OnRefreezeRequestedAsync(MaintenanceState state, ProtectionReport report, MaintenanceSession session, CancellationToken ct)
    {
        DateTimeOffset now = _rt.Clock();
        string outcome = state.PendingOutcome ?? MaintenancePhases.Failed;

        // No shortcut when the engine shows no window: this agent may already have ended it and been interrupted before it saved the answer.
        // Ending is idempotent by command id (the engine returns the original answer again), and a window that the deadline or someone else
        // closed is reported by the engine as maintenance_not_found, which is handled below.
        if (session.Open)
        {
            await TryUpdateEngineAsync(state, phase: MaintenancePhase.RefreezeRequested, tasksCompleted: state.Tasks.Count(t => t.Status is MaintenanceTaskStatus.Succeeded or MaintenanceTaskStatus.Failed), ct: ct).ConfigureAwait(false);
        }

        // A restart is only needed when the provider says the current session is not protected (a window cancelled before the thaw restart
        // happened leaves the session protected, so nothing has to be undone).
        bool needRestart = NeedsRefreezeRestart(state) && report.EffectiveState != EffectiveState.Protected;
        string? lastError = state.Tasks.FirstOrDefault(t => t.Status == MaintenanceTaskStatus.Failed)?.Error;
        EndMaintenanceResult end;
        try
        {
            end = await _rt.Engine.EndMaintenanceAsync(
                new EndMaintenanceRequest
                {
                    MaintenanceId = state.MaintenanceId,
                    Outcome = outcome == MaintenancePhases.Completed ? "completed" : outcome == MaintenancePhases.Cancelled ? "cancelled" : "failed",
                    Restart = needRestart
                        ? new RestartRequest { When = RestartWhen.Now, DelaySeconds = state.RestartDelaySeconds, Message = state.NotifyMessage }
                        : RestartRequest.None,
                    Error = Clip(lastError, 500),
                    CommandId = EngineId(state, "end"),
                },
                ct).ConfigureAwait(false);
        }
        catch (FreezeApiException ex) when (ex.Code == FreezeErrors.MaintenanceNotFound)
        {
            return await OnSessionGoneAsync(state, report, ct).ConfigureAwait(false);
        }
        catch (FreezeClientException ex) when (ex.IsTransient)
        {
            _rt.Log.Warning($"Ending the maintenance window is retried ({ex.Code}).");
            return MaintenanceStep.Blocked;
        }
        catch (FreezeClientException ex)
        {
            // The engine refused to end the window (it stays open until its own deadline, which then re-freezes the device).
            return await FinalizeAsync(state, MaintenancePhases.Failed, ex.Code, $"The engine could not end the maintenance window: {ex.Message}", ct).ConfigureAwait(false);
        }

        state.EngineEnded = true;
        state.EndRequestedAt = now;
        state.RestartScheduled = end.Restart.Scheduled;
        if (end.Restart.Scheduled)
        {
            state.RestartsScheduled++;
        }
        else if (needRestart)
        {
            state.RestartProblem = end.Restart.DeferredReason ?? end.Restart.Error ?? "unknown reason";
        }

        string prior = end.RequestedMode.ToWire();
        state.AddLog(now, MaintenancePhases.RefreezeRequested, $"The engine ended the window and re-requested the prior mode ({prior}){(needRestart ? (end.Restart.Scheduled ? "; restart scheduled" : "; restart NOT scheduled: " + state.RestartProblem) : string.Empty)}.");
        if (!end.NextSessionVerified)
        {
            return await FinalizeAsync(state, MaintenancePhases.Failed, FreezeErrors.VerificationFailed, "The engine did not confirm the prior mode for the next session.", ct).ConfigureAwait(false);
        }

        state.Phase = MaintenancePhases.Verifying;
        Save(state);
        return MaintenanceStep.Progress;
    }

    private async Task<MaintenanceStep> OnVerifyingAsync(MaintenanceState state, ProtectionReport report, CancellationToken ct)
    {
        DateTimeOffset now = _rt.Clock();
        string outcome = state.PendingOutcome ?? MaintenancePhases.Failed;
        bool needsProtection = NeedsRefreezeRestart(state);

        if (!needsProtection)
        {
            // Already thawed, a thawed prior mode, or cancelled before the thaw restart: the engine returned the device to its prior mode.
            return await FinalizeAsync(state, outcome, null, null, ct).ConfigureAwait(false);
        }

        if (report.EffectiveState == EffectiveState.Protected && report.Maintenance is null)
        {
            state.AddLog(now, MaintenancePhases.Verifying, "The provider confirms the device is protected again.");
            return await FinalizeAsync(state, outcome, null, null, ct).ConfigureAwait(false);
        }

        if (!state.RestartScheduled)
        {
            // A restart that was refused earlier (or that was lost) is asked for once more: the reason may be gone by now.
            await TryScheduleRestartAsync(state, report, "verify-restart", ct).ConfigureAwait(false);
            if (!state.RestartScheduled)
            {
                return await FinalizeAsync(
                    state, outcome == MaintenancePhases.Completed ? MaintenancePhases.Failed : outcome, FreezeErrors.RestartRequired,
                    $"The device is set to re-freeze at the next restart, but the restart could not be scheduled ({state.RestartProblem ?? "unknown reason"}). Restart the device to complete the re-freeze.", ct).ConfigureAwait(false);
            }

            state.EndRequestedAt = now;
            Save(state);
        }

        if (!report.RestartRequired && report.EffectiveState is EffectiveState.Unprotected or EffectiveState.Partial)
        {
            return await FinalizeAsync(
                state, outcome == MaintenancePhases.Completed ? MaintenancePhases.Failed : outcome, FreezeErrors.VerificationFailed,
                $"The device restarted but the provider does not confirm protection (state {ProtectionStatusHandler.EffectiveStateName(report.EffectiveState)}).", ct).ConfigureAwait(false);
        }

        DateTimeOffset since = state.EndRequestedAt ?? now;
        if (now > since + TimeSpan.FromSeconds(state.RestartDelaySeconds) + _options.RefreezeWait)
        {
            return await FinalizeAsync(
                state, outcome == MaintenancePhases.Completed ? MaintenancePhases.Failed : outcome, FreezeErrors.VerificationFailed,
                $"The device did not come back protected within {(int)_options.RefreezeWait.TotalMinutes} minutes of the re-freeze restart.", ct).ConfigureAwait(false);
        }

        return MaintenanceStep.Blocked; // Waiting for the re-freeze restart.
    }

    /// <summary>The engine ended the window by itself (deadline, cancellation by an operator, recovery code): close the run accordingly.</summary>
    private async Task<MaintenanceStep> OnSessionGoneAsync(MaintenanceState state, ProtectionReport report, CancellationToken ct)
    {
        DateTimeOffset now = _rt.Clock();
        state.EngineEnded = true;
        if (IsCancelRequested(state) || state.PendingOutcome == MaintenancePhases.Cancelled)
        {
            return await FinalizeAsync(state, MaintenancePhases.Cancelled, FreezeErrors.MaintenanceNotFound, "The engine's maintenance window was already closed when the cancellation was applied.", ct).ConfigureAwait(false);
        }

        if (state.DeadlineAt is { } deadline && now >= deadline)
        {
            state.ErrorCode = FreezeErrors.Timeout;
            state.ErrorMessage = "The engine enforced the maintenance deadline and returned the device to its prior mode.";
            return await RefreezeAfterDeadlineAsync(state, report, ct).ConfigureAwait(false);
        }

        return await FinalizeAsync(state, MaintenancePhases.Failed, FreezeErrors.MaintenanceNotFound, "The engine's maintenance window was closed by someone else (for example a recovery code) before the workflow finished.", ct).ConfigureAwait(false);
    }

    /// <summary>
    /// Asks the engine for a restart that protects the device again, when the provider says one is needed (the current session differs from
    /// the next one and the next one is frozen). Records the outcome in the state: <c>RestartScheduled</c>, or <c>RestartProblem</c> with the reason.
    /// </summary>
    private async Task TryScheduleRestartAsync(MaintenanceState state, ProtectionReport report, string step, CancellationToken ct)
    {
        if (!report.RestartRequired || report.RequestedMode != RequestedMode.Frozen)
        {
            return;
        }

        try
        {
            ScheduleRestartResult scheduled = await _rt.Engine.ScheduleRestartAsync(
                new ScheduleRestartRequest
                {
                    When = RestartWhen.Now,
                    DelaySeconds = state.RestartDelaySeconds,
                    Message = state.NotifyMessage,
                    CommandId = EngineId(state, step),
                },
                ct).ConfigureAwait(false);
            state.RestartScheduled = scheduled.Restart.Scheduled;
            if (scheduled.Restart.Scheduled)
            {
                state.RestartsScheduled++;
            }
            else
            {
                state.RestartProblem = scheduled.Restart.DeferredReason ?? scheduled.Restart.Error ?? "unknown reason";
            }
        }
        catch (OperationCanceledException) when (ct.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex) when (ex is FreezeClientException or Dms.Freeze.Core.FreezeException)
        {
            state.RestartProblem = FreezeErrorMapper.Map(ex).Message;
        }
    }

    /// <summary>
    /// The engine enforced the deadline: the <b>next</b> boot is protected again, but the deadline does not restart the machine, and a device
    /// that is still thawed in this session only becomes protected with a restart (ARCHITECTURE 3.5: the orchestrator schedules it). The run
    /// then waits, like a normal re-freeze, until the provider confirms protection, and ends as <c>timed_out</c>.
    /// </summary>
    private async Task<MaintenanceStep> RefreezeAfterDeadlineAsync(MaintenanceState state, ProtectionReport report, CancellationToken ct)
    {
        DateTimeOffset now = _rt.Clock();
        state.PendingOutcome = MaintenancePhases.TimedOut;
        bool protectedNow = report.EffectiveState == EffectiveState.Protected && report.Maintenance is null;
        if (!NeedsRefreezeRestart(state) || protectedNow)
        {
            return await FinalizeAsync(state, MaintenancePhases.TimedOut, state.ErrorCode, state.ErrorMessage, ct).ConfigureAwait(false);
        }

        state.RestartScheduled = false;
        if (report.RestartRequired && report.RequestedMode == RequestedMode.Frozen)
        {
            await TryScheduleRestartAsync(state, report, "deadline-restart", ct).ConfigureAwait(false);
        }
        else
        {
            // Nothing to restart for (the provider is not reporting a pending change): wait for the provider's word in the verifying phase.
            state.RestartScheduled = true;
        }

        state.EndRequestedAt = now;
        state.AddLog(now, MaintenancePhases.TimedOut, state.RestartScheduled
            ? "The deadline passed; a restart was scheduled so that the device is protected again."
            : $"The deadline passed; the restart could not be scheduled ({state.RestartProblem ?? "unknown reason"}).");
        state.Phase = MaintenancePhases.Verifying;
        Save(state);
        return MaintenanceStep.Progress;
    }

    // ------------------------------------------------------------------------------------------------------------
    // Finishing
    // ------------------------------------------------------------------------------------------------------------

    private async Task<MaintenanceStep> FinalizeAsync(MaintenanceState state, string outcome, string? errorCode, string? message, CancellationToken ct)
    {
        DateTimeOffset now = _rt.Clock();
        state.FinalOutcome = outcome;
        state.Phase = outcome;
        state.FinishedAt = now;
        if (errorCode is not null)
        {
            state.ErrorCode = errorCode;
        }

        if (message is not null)
        {
            state.ErrorMessage = message;
        }

        // A failing task decides the error code when nothing more specific is known.
        if (outcome == MaintenancePhases.Failed && state.ErrorCode is null)
        {
            MaintenanceTaskState? failed = state.Tasks.FirstOrDefault(t => t.Status == MaintenanceTaskStatus.Failed && !t.ContinueOnError);
            state.ErrorCode = FreezeErrors.InstallFailed;
            state.ErrorMessage ??= failed is null
                ? "The maintenance run failed."
                : $"Task {failed.Index + 1} ({failed.JobType}) failed{(failed.Error is null ? string.Empty : ": " + failed.Error)}.";
        }

        state.AddLog(now, outcome, state.ErrorMessage ?? $"Maintenance {outcome.Replace('_', ' ')}.");
        Save(state);
        return await PostFinalAsync(state, ct).ConfigureAwait(false);
    }

    private async Task<MaintenanceStep> PostFinalAsync(MaintenanceState state, CancellationToken ct)
    {
        string outcome = state.FinalOutcome!;
        JsonElement protection = await _rt.Reports.CollectJsonAsync(ct).ConfigureAwait(false);
        Dictionary<string, object?> result = MaintenanceResultBuilder.Build(state, protection, _rt.Clock());
        bool success = outcome == MaintenancePhases.Completed;
        try
        {
            await _sink.PostAsync(state, success ? "success" : "failed", success ? 0 : 1, result, ct).ConfigureAwait(false);
        }
        catch (OperationCanceledException) when (ct.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            DateTimeOffset now = _rt.Clock();
            bool refused = ex is HttpRequestException
            {
                StatusCode: HttpStatusCode.BadRequest or HttpStatusCode.NotFound or HttpStatusCode.Conflict or HttpStatusCode.Gone or HttpStatusCode.UnprocessableEntity,
            };
            bool tooOld = now - (state.FinishedAt ?? now) > _options.ResultRetention;
            if (!refused && !tooOld)
            {
                _rt.Log.Warning("The maintenance result could not be posted; it is retried.", ex);
                return MaintenanceStep.Blocked;
            }

            // The server will never take this result (the job run no longer exists, or the result is refused for good) or has not taken it for a
            // day: the record is kept, but an undeliverable result must not block every later maintenance run on this device.
            _rt.Log.Warning(refused ? "The server refused the maintenance result for good; it is dropped." : "The maintenance result could not be delivered for a day; it is dropped.", ex);
            state.ResultUndeliverable = true;
            state.AddLog(now, state.Phase, "The result could not be delivered to the server.");
        }

        state.ResultPosted = true;
        foreach (MaintenanceTaskState task in state.Tasks)
        {
            task.Output = null; // the excerpts of the tasks' output are not kept once the result is out
        }

        Save(state);
        return MaintenanceStep.Finished;
    }

    /// <summary>A rejection before any window was opened: an ordinary failed job result, no state kept.</summary>
    private async Task<(string Status, int ExitCode, object? Result)> RejectAsync(
        string code, string message, string phase, MaintenanceRequest? request, CancellationToken ct)
    {
        var result = new Dictionary<string, object?>
        {
            ["message"] = message,
            ["error_code"] = code,
            ["phase"] = phase,
            ["maintenance_id"] = request?.MaintenanceId,
            ["phases"] = new[] { new Dictionary<string, object?> { ["phase"] = phase, ["at"] = FreezeJson.FormatTimestamp(_rt.Clock()), ["message"] = message } },
            ["tasks"] = request?.Tasks.Select(t => new Dictionary<string, object?> { ["index"] = t.Index, ["job_type"] = t.JobType, ["status"] = MaintenanceTaskStatus.Skipped }).ToList() ?? [],
            ["log"] = new[] { $"{FreezeJson.FormatTimestamp(_rt.Clock())} [{phase}] {message}" },
        };
        await _rt.Reports.AttachAsync(result, ct).ConfigureAwait(false);
        return ("failed", 1, result);
    }

    /// <summary>A rejection discovered by the background loop (the run never opened its window): post it like a final result.</summary>
    private async Task<MaintenanceStep> RejectPostAsync(MaintenanceState state, string code, string message, CancellationToken ct)
    {
        state.FinalOutcome = MaintenancePhases.Failed;
        state.Phase = MaintenancePhases.Failed;
        state.ErrorCode = code;
        state.ErrorMessage = message;
        state.AddLog(_rt.Clock(), MaintenancePhases.Failed, message);
        Save(state);
        return await PostFinalAsync(state, ct).ConfigureAwait(false);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------------------------------------------------

    private (string Code, string Message)? Preflight(ProtectionReport? report)
    {
        if (report is null)
        {
            return (FreezeErrors.InternalError, "The protection state could not be collected.");
        }

        if (report.Source != ReportSource.Engine)
        {
            return (FreezeErrors.EngineUnavailable, report.Engine.Installed
                ? "The protection engine is installed but did not answer."
                : "The protection engine is not installed on this device.");
        }

        if (report.EffectiveState == EffectiveState.Unsupported || report.ActiveProvider is null)
        {
            ProviderReport? why = report.Providers.FirstOrDefault(p => !p.Available);
            return (why is null ? FreezeErrors.ProviderUnavailable : why.Reason.ToErrorCode(), "No protection provider is available on this device.");
        }

        if (report.Maintenance is not null)
        {
            return (FreezeErrors.MaintenanceActive, "A maintenance window is already active on this device.");
        }

        if (report.RequestedMode is null)
        {
            return (FreezeErrors.StateConflict, "The engine has no requested mode yet; configure protection before starting maintenance.");
        }

        if (report.RequestedMode == RequestedMode.EmergencyRecovery)
        {
            return (FreezeErrors.StateConflict, "The device is in emergency recovery; leave it with a mode change before starting maintenance.");
        }

        ProtectionSnapshot snapshot = ProtectionSnapshot.From(report, _rt.Clock());
        if (snapshot.ProtectedInCurrentSession && !StateDirectoryExcluded(report) && !StateDirectoryDurable(report))
        {
            return (FreezeErrors.StateConflict,
                $"The agent state directory '{_rt.Paths.AgentStateDirectory}' is neither excluded from the write filter nor reported durable by the protection provider in this session, so the maintenance state would be erased by the restart it depends on. Apply a protection configuration with the dms_agent_state preset (or update the engine) and restart the device first.");
        }

        long? free = _options.FreeDiskBytes();
        if (free is { } bytes && bytes < _options.MinFreeBytes)
        {
            return (FreezeErrors.StateConflict, $"Only {bytes / (1024 * 1024)} MB are free on the system drive; at least {_options.MinFreeBytes / (1024 * 1024)} MB are needed.");
        }

        return null;
    }

    /// <summary>True when an exclusion in force NOW covers the state directory (UWF exclusions only apply after the next boot).</summary>
    internal bool StateDirectoryExcluded(ProtectionReport report) => IsCovered(report.Exclusions.FilesCurrent);

    /// <summary>
    /// True when the active provider reports a directory that covers the state directory as durable now (the vhdx and native providers keep it
    /// through junctions instead of a write-filter exclusion). An absent list (an older engine) is never treated as covered.
    /// </summary>
    internal bool StateDirectoryDurable(ProtectionReport report) => IsCovered(report.Exclusions.DurablePathsCurrent);

    private bool IsCovered(List<string>? entries)
    {
        if (entries is null)
        {
            return false; // unknown is never treated as covered
        }

        string target = Normalize(_rt.Paths.MaintenanceStateDirectory);
        return entries.Any(entry =>
        {
            string covered = Normalize(entry);
            return covered.Length > 0 && (target.Equals(covered, StringComparison.OrdinalIgnoreCase) || target.StartsWith(covered + "\\", StringComparison.OrdinalIgnoreCase));
        });
    }

    private static string Normalize(string path) => path.Replace('/', '\\').TrimEnd('\\');

    private enum Verification
    {
        Ok,
        Invalid,
        Unavailable,
    }

    /// <summary>
    /// Verifies the persisted signed command again before anything in it runs. <see cref="Verification.Invalid"/> only for a definite answer
    /// (the signature does not verify, or the stored command cannot be read); anything that stops the check from being made, such as the
    /// keyset endpoint being unreachable, is <see cref="Verification.Unavailable"/> and is retried, never treated as a failed signature.
    /// </summary>
    private async Task<Verification> VerifyAsync(MaintenanceState state, CancellationToken ct)
    {
        SignedCommandDto command;
        try
        {
            command = state.GetSignedCommand();
        }
        catch (Exception ex) when (ex is JsonException or InvalidOperationException)
        {
            _rt.Log.Warning($"The persisted maintenance command cannot be read: {ex.Message}");
            return Verification.Invalid;
        }

        try
        {
            if (!await _verifySignedCommand(command, ct).ConfigureAwait(false))
            {
                _rt.Log.Warning("The persisted maintenance command failed signature verification.");
                return Verification.Invalid;
            }

            _verifiedHash = CommandHash(state);
            return Verification.Ok;
        }
        catch (OperationCanceledException) when (ct.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            _rt.Log.Warning("The persisted maintenance command could not be verified yet (the keyset is unavailable); retrying.", ex);
            return Verification.Unavailable;
        }
    }

    private async Task TryUpdateEngineAsync(
        MaintenanceState state,
        MaintenancePhase? phase = null,
        int? tasksTotal = null,
        int? tasksCompleted = null,
        string? lastError = null,
        CancellationToken ct = default)
    {
        try
        {
            await _rt.Engine.UpdateMaintenanceAsync(
                new UpdateMaintenanceRequest
                {
                    MaintenanceId = state.MaintenanceId,
                    Phase = phase,
                    TasksTotal = tasksTotal,
                    TasksCompleted = tasksCompleted,
                    LastError = Clip(lastError, 500),
                },
                ct).ConfigureAwait(false);
        }
        catch (OperationCanceledException) when (ct.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            // Progress reporting is best effort; the workflow does not depend on it.
            _rt.Log.Warning("The maintenance progress could not be reported to the engine.", ex);
        }
    }

    private async Task TryEndEngineAsync(MaintenanceState state, string outcome, string error, CancellationToken ct)
    {
        try
        {
            await _rt.Engine.EndMaintenanceAsync(
                new EndMaintenanceRequest
                {
                    MaintenanceId = state.MaintenanceId,
                    Outcome = outcome,
                    Restart = RestartRequest.None,
                    Error = Clip(error, 500),
                    CommandId = EngineId(state, "abort"),
                },
                ct).ConfigureAwait(false);
        }
        catch (OperationCanceledException) when (ct.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            _rt.Log.Warning("The maintenance window could not be closed with the engine (its own deadline will).", ex);
        }
    }

    /// <summary>
    /// A restart (and a verification that the device came back protected) is needed when the window was opened by thawing a protected
    /// device whose prior mode is frozen, whatever the outcome of the tasks was. A device that was already thawed and one whose prior mode is a
    /// thawed one need neither.
    /// </summary>
    private static bool NeedsRefreezeRestart(MaintenanceState state) =>
        !state.AlreadyThawed
        && state.PriorMode == RequestedMode.Frozen.ToWire();

    /// <summary>True when this run was asked to cancel, in the persisted state or in this process (which a running step may not have reloaded).</summary>
    private bool IsCancelRequested(MaintenanceState state) =>
        state.CancelRequested || (_cancelId is { } id && string.Equals(id, state.MaintenanceId, StringComparison.OrdinalIgnoreCase));

    /// <summary>Persists the state, never losing a cancellation that was requested while a step was running.</summary>
    private void Save(MaintenanceState state)
    {
        lock (_saveLock)
        {
            if (IsCancelRequested(state))
            {
                state.CancelRequested = true;
            }

            _store.Save(state);
        }
    }

    private static string EngineId(MaintenanceState state, string step) => $"{state.ServerCommandId ?? state.CommandId}:{step}";

    private static string? Clip(string? text, int max) => text is null || text.Length <= max ? text : text[..max];
}

/// <summary>Builds the one final job result of a maintenance run (the keys the server reads: phase, phases, tasks, log, error_code).</summary>
public static class MaintenanceResultBuilder
{
    public static Dictionary<string, object?> Build(MaintenanceState state, JsonElement protection, DateTimeOffset now)
    {
        string outcome = state.FinalOutcome ?? MaintenancePhases.Failed;
        bool success = outcome == MaintenancePhases.Completed;
        string message = success
            ? (state.AlreadyThawed
                ? "Maintenance completed on a device that was already thawed; its prior mode was restored."
                : "Maintenance completed and protection was verified again.")
            : state.ErrorMessage ?? $"Maintenance {outcome.Replace('_', ' ')}.";

        var result = new Dictionary<string, object?>
        {
            ["message"] = message,
            ["maintenance_id"] = state.MaintenanceId,
            ["phase"] = outcome,
            ["already_thawed"] = state.AlreadyThawed,
            ["prior_mode"] = state.PriorMode,
            ["restarts_scheduled"] = state.RestartsScheduled,
            ["started_at"] = state.StartedAt is { } started ? FreezeJson.FormatTimestamp(started) : null,
            ["deadline_at"] = state.DeadlineAt is { } deadline ? FreezeJson.FormatTimestamp(deadline) : null,
            ["finished_at"] = FreezeJson.FormatTimestamp(state.FinishedAt ?? now),
            ["phases"] = state.Log
                .Select(l => new Dictionary<string, object?> { ["phase"] = l.Phase, ["at"] = FreezeJson.FormatTimestamp(l.At), ["message"] = l.Message })
                .ToList(),
            ["tasks"] = state.Tasks.Select(TaskRow).ToList(),
            ["log"] = state.Log.Select(l => $"{FreezeJson.FormatTimestamp(l.At)} [{l.Phase}] {l.Message}").ToList(),
            ["protection"] = protection,
        };

        if (!success)
        {
            result["error_code"] = state.ErrorCode ?? outcome switch
            {
                MaintenancePhases.TimedOut => FreezeErrors.Timeout,
                MaintenancePhases.Cancelled => "cancelled",
                _ => FreezeErrors.InstallFailed,
            };
        }

        return result;
    }

    private static Dictionary<string, object?> TaskRow(MaintenanceTaskState task) => new()
    {
        ["index"] = task.Index,
        ["job_type"] = task.JobType,
        ["status"] = task.Status,
        ["exit_code"] = task.ExitCode,
        ["continue_on_error"] = task.ContinueOnError,
        ["started_at"] = task.StartedAt is { } s ? FreezeJson.FormatTimestamp(s) : null,
        ["finished_at"] = task.FinishedAt is { } f ? FreezeJson.FormatTimestamp(f) : null,
        ["error"] = task.Error,
        ["output"] = task.Output,
    };

    /// <summary>Short excerpts of a handler result: its message, error and output streams, each clipped.</summary>
    public static Dictionary<string, string>? Summarize(object? result)
    {
        if (result is null)
        {
            return null;
        }

        JsonElement element;
        try
        {
            element = JsonSerializer.SerializeToElement(result);
        }
        catch (Exception ex) when (ex is NotSupportedException or JsonException or InvalidOperationException)
        {
            return null;
        }

        if (element.ValueKind != JsonValueKind.Object)
        {
            return null;
        }

        var summary = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
        foreach (JsonProperty property in element.EnumerateObject())
        {
            string key = property.Name.ToLowerInvariant();
            if (key is not ("message" or "error" or "error_code" or "stdout" or "stderr"))
            {
                continue;
            }

            string text = property.Value.ValueKind == JsonValueKind.String ? property.Value.GetString() ?? string.Empty : property.Value.GetRawText();
            text = ProtectionLogRedactor.Sanitize(text);
            summary[key] = text.Length <= 800 ? text : text[..800];
        }

        return summary.Count == 0 ? null : summary;
    }
}
