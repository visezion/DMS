using System.Text.Json;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Agent.Core.Protection.Maintenance;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Agent.Tests.Protection;

internal sealed class FakeTaskExecutor : IMaintenanceTaskExecutor
{
    public List<(string JobType, Dictionary<string, object?> Payload, string CommandId, string DeviceId)> Executed { get; } = [];

    public Func<string, Dictionary<string, object?>, string, CancellationToken, Task<(string, int, object?)>>? Handler { get; set; }

    public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(
        string jobType, Dictionary<string, object?> payload, string commandId, string deviceId, CancellationToken cancellationToken)
    {
        Executed.Add((jobType, payload, commandId, deviceId));
        return Handler is not null
            ? Handler(jobType, payload, commandId, cancellationToken)
            : Task.FromResult<(string, int, object?)>(("success", 0, new { message = "ok", StdOut = "done" }));
    }
}

internal sealed class RecordingSink : IMaintenanceResultSink
{
    public List<(MaintenanceState State, string Status, int ExitCode, Dictionary<string, object?> Result)> Posted { get; } = [];

    public int FailNext { get; set; }

    /// <summary>When set, every post fails with it (a server that refuses the result for good, for example).</summary>
    public Exception? Failure { get; set; }

    public int Attempts { get; private set; }

    public Task PostAsync(MaintenanceState state, string status, int exitCode, Dictionary<string, object?> result, CancellationToken cancellationToken)
    {
        Attempts++;
        if (Failure is not null)
        {
            throw Failure;
        }

        if (FailNext > 0)
        {
            FailNext--;
            throw new HttpRequestException("the network is down");
        }

        Posted.Add((state, status, exitCode, result));
        return Task.CompletedTask;
    }
}

/// <summary>
/// An orchestrator over a simulated engine. <see cref="NewAgentProcess"/> builds a new orchestrator over the same state directory and the same
/// engine, which is what a restart of the agent looks like: nothing is carried over in memory.
/// </summary>
internal sealed class MaintenanceHarness : IDisposable
{
    public MaintenanceHarness(Action<TestEnv>? configure = null, MaintenanceOptions? options = null, Func<TimeSpan, CancellationToken, Task>? delay = null)
    {
        Env = new TestEnv(configure);
        Store = new MaintenanceStateStore(Env.Paths.MaintenanceStateDirectory);
        Options = options ?? new MaintenanceOptions { AutoRun = false, FreeDiskBytes = () => 100L * 1024 * 1024 * 1024 };
        Delay = delay;
        Orchestrator = NewAgentProcess();
    }

    public TestEnv Env { get; }

    public FakeTaskExecutor Tasks { get; } = new();

    public RecordingSink Sink { get; } = new();

    public MaintenanceStateStore Store { get; }

    /// <summary>The check of the persisted command: <c>true</c> valid, <c>false</c> invalid, an exception for "cannot be checked now".</summary>
    public Func<SignedCommandDto, Task<bool>> Verify { get; set; } = _ => Task.FromResult(true);

    public MaintenanceOptions Options { get; set; }

    public Func<TimeSpan, CancellationToken, Task>? Delay { get; set; }

    public MaintenanceOrchestrator Orchestrator { get; private set; }

    public MaintenanceState? State => Store.Load();

    public FakeEngine Engine => Env.Engine;

    public MaintenanceOrchestrator NewAgentProcess() =>
        Orchestrator = new MaintenanceOrchestrator(Env.CreateRuntime(Delay), Store, Tasks, Sink, (command, _) => Verify(command), Options);

    public Task<(string Status, int ExitCode, object? Result)> StartAsync(object payload, string? commandId = null) =>
        Orchestrator.StartAsync(Envelopes.Signed("protection_maintenance", payload, commandId), CancellationToken.None);

    public Task<MaintenanceStep> StepAsync() => Orchestrator.StepAsync(CancellationToken.None);

    /// <summary>Steps until the workflow has to wait for something (a restart, the network) or is finished.</summary>
    public async Task<MaintenanceStep> RunAsync()
    {
        MaintenanceStep step;
        int guard = 0;
        do
        {
            step = await Orchestrator.StepAsync(CancellationToken.None);
        }
        while (step == MaintenanceStep.Progress && ++guard < 60);

        Assert.True(guard < 60, "the state machine did not settle");
        return step;
    }

    public static Dictionary<string, object?> Payload(
        string id, string? serverCommandId = null, int duration = 120, bool lockUsers = false, bool requireNoUsers = false, int restartDelay = 120,
        object[]? tasks = null, bool notify = true)
    {
        var payload = new Dictionary<string, object?>
        {
            ["maintenance_id"] = id,
            ["duration_minutes"] = duration,
            ["lock_users"] = lockUsers,
            ["require_no_users"] = requireNoUsers,
            ["restart_delay_seconds"] = restartDelay,
            ["on_failure"] = "refreeze",
            ["tasks"] = tasks ?? [TaskSpec("install_msi", new { package_id = "p1", msi_args = "/qn" })],
            ["command_id"] = serverCommandId ?? Envelopes.NewId(),
        };
        if (notify)
        {
            payload["notify"] = new { title = "Scheduled maintenance", message = "This computer will restart for maintenance." };
        }

        return payload;
    }

    public static object TaskSpec(string jobType, object payload, bool continueOnError = false) => new { job_type = jobType, payload, continue_on_error = continueOnError };

    /// <summary>The engine restarts the device and the agent starts again.</summary>
    public void RestartDevice()
    {
        Env.Engine.Reboot();
        NewAgentProcess();
    }

    public void Dispose() => Env.Dispose();
}

public class MaintenanceOrchestratorTests
{
    private static JsonElement Json(object? value) => JsonSerializer.SerializeToElement(value);

    private static string Str(JsonElement element, string name) => element.GetProperty(name).GetString()!;

    // ---------------------------------------------------------------------------------------------------------------
    // The workflow of contract 4.1
    // ---------------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task AFrozenDevice_GoesThroughTheWholeWorkflow_AcrossTwoRestarts_AndPostsOneResult()
    {
        using var h = new MaintenanceHarness();
        string id = Envelopes.NewId(), serverCommand = Envelopes.NewId(), jobRun = Envelopes.NewId();
        h.Env.Wts.Sessions.Add(FakeWts.ActiveUser(2));

        // preflight -> notify -> thaw_requested (begin_maintenance, restart)
        var start = await h.StartAsync(MaintenanceHarness.Payload(id, serverCommand), jobRun);
        Assert.Equal(JobStatuses.Deferred, start.Status);
        Assert.Null(start.Result);
        var begin = Assert.Single(h.Engine.Requests.OfType<BeginMaintenanceRequest>());
        Assert.Equal(id, begin.MaintenanceId);
        Assert.Equal(120, begin.DurationMinutes);
        Assert.False(begin.LockUsers);
        Assert.False(begin.RequireNoUsers);
        Assert.Equal(1, begin.TasksTotal);
        Assert.Equal(RestartWhen.Now, begin.Restart!.When);
        Assert.Equal(120, begin.Restart.DelaySeconds);
        Assert.Equal($"{serverCommand}:begin", begin.CommandId);
        Assert.True(h.Engine.RestartPending);
        Assert.Equal(MaintenancePhases.ThawRequested, h.State!.Phase);
        Assert.Equal("frozen", h.State.PriorMode);
        Assert.False(h.State.AlreadyThawed);
        var message = Assert.Single(h.Env.Wts.Messages);
        Assert.Equal("Scheduled maintenance", message.Title);

        // The device has not restarted yet: nothing runs in the protected session.
        Assert.Equal(MaintenanceStep.Blocked, await h.StepAsync());
        Assert.Empty(h.Tasks.Executed);

        // Restart 1 (into the thawed session). The agent starts again and continues from what it persisted.
        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync()); // the tasks ran; now it waits for the re-freeze restart
        var task = Assert.Single(h.Tasks.Executed);
        Assert.Equal("install_msi", task.JobType);
        Assert.Equal($"{jobRun}:task:0", task.CommandId);
        Assert.Equal("p1", task.Payload["package_id"]?.ToString());
        Assert.Empty(h.Sink.Posted); // nothing is posted before the end
        Assert.Equal(MaintenancePhases.Verifying, h.State!.Phase);
        var end = Assert.Single(h.Engine.Requests.OfType<EndMaintenanceRequest>());
        Assert.Equal("completed", end.Outcome);
        Assert.Equal(RestartWhen.Now, end.Restart!.When);
        Assert.Equal($"{serverCommand}:end", end.CommandId);
        Assert.True(h.Engine.RestartPending);
        Assert.Equal(RequestedMode.Frozen, h.Engine.RequestedMode);

        // Restart 2 (back into the protected session).
        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());

        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("success", posted.Status);
        Assert.Equal(0, posted.ExitCode);
        JsonElement result = Json(posted.Result);
        Assert.Equal("completed", Str(result, "phase"));
        Assert.Equal(id, Str(result, "maintenance_id"));
        Assert.False(result.GetProperty("already_thawed").GetBoolean());
        Assert.Equal(2, result.GetProperty("restarts_scheduled").GetInt32());
        Assert.Equal("succeeded", result.GetProperty("tasks")[0].GetProperty("status").GetString());
        Assert.Equal("protected", result.GetProperty("protection").GetProperty("effective_state").GetString());
        string[] phases = result.GetProperty("phases").EnumerateArray().Select(p => Str(p, "phase")).ToArray();
        foreach (string phase in new[] { "preflight", "thaw_requested", "thawed_verified", "executing", "refreeze_requested", "verifying", "completed" })
        {
            Assert.Contains(phase, phases);
        }

        Assert.False(result.TryGetProperty("error_code", out _));
        Assert.True(h.State!.ResultPosted);
        Assert.Equal(MaintenanceStep.Idle, await h.StepAsync()); // one result, ever
        Assert.Single(h.Sink.Posted);
    }

    [Fact]
    public async Task TheEngineIsKeptInformed_PhasesAndTaskProgress_ThroughUpdateMaintenance()
    {
        using var h = new MaintenanceHarness();
        string[] tasks = ["install_msi", "run_command"];
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), tasks: [MaintenanceHarness.TaskSpec(tasks[0], new { a = 1 }), MaintenanceHarness.TaskSpec(tasks[1], new { script = "echo" })]));
        h.RestartDevice();
        await h.RunAsync();

        UpdateMaintenanceRequest[] updates = h.Engine.Requests.OfType<UpdateMaintenanceRequest>().ToArray();
        Assert.Contains(updates, u => u.Phase == MaintenancePhase.Executing && u.TasksTotal == 2);
        Assert.Contains(updates, u => u.TasksCompleted == 1);
        Assert.Contains(updates, u => u.TasksCompleted == 2);
        Assert.Contains(updates, u => u.Phase == MaintenancePhase.RefreezeRequested);
        Assert.All(h.Tasks.Executed.Select(t => t.JobType), type => Assert.Contains(type, tasks));
        Assert.Equal(tasks, h.Tasks.Executed.Select(t => t.JobType).ToArray()); // in order
    }

    [Fact]
    public async Task TheState_LivesInTheDirectoryThePresetExcludes_AndSurvivesEachRestart()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));

        Assert.Equal(Path.Combine(h.Env.Paths.AgentStateDirectory, "maintenance", "active.json"), h.Store.FilePath);
        Assert.StartsWith(h.Env.Paths.AgentStateDirectory, h.Store.FilePath);
        Assert.True(File.Exists(h.Store.FilePath));

        MaintenanceState before = h.State!;
        h.RestartDevice();
        MaintenanceState? afterRestart = new MaintenanceStateStore(h.Env.Paths.MaintenanceStateDirectory).Load(); // a brand new store: only the file connects them
        Assert.NotNull(afterRestart);
        Assert.Equal(before.MaintenanceId, afterRestart.MaintenanceId);
        Assert.Equal(MaintenancePhases.ThawRequested, afterRestart.Phase);
        Assert.Equal(before.CommandId, afterRestart.CommandId);
        Assert.Single(afterRestart.Tasks);
        Assert.Equal(MaintenanceTaskStatus.Pending, afterRestart.Tasks[0].Status);
        Assert.Equal(JsonValueKind.Object, afterRestart.SignedCommand.ValueKind); // what runs is read back from the signed command
        Assert.Empty(Directory.EnumerateFiles(h.Env.Paths.MaintenanceStateDirectory, "*.tmp")); // atomic writes leave nothing behind
    }

    [Fact]
    public async Task ADeviceThatWasAlreadyThawed_DoesNotRestart_AndHasItsPriorModeRestoredAtTheEnd()
    {
        using var h = new MaintenanceHarness(e =>
        {
            e.Engine.SessionThawed = true;
            e.Engine.RequestedMode = RequestedMode.Thawed;
            e.Engine.FilesCurrentExclusions = []; // not needed: nothing is protected in this session
        });
        string id = Envelopes.NewId();
        h.Env.Wts.Sessions.Add(FakeWts.ActiveUser(2));

        var start = await h.StartAsync(MaintenanceHarness.Payload(id, tasks: [MaintenanceHarness.TaskSpec("install_msi", new { }), MaintenanceHarness.TaskSpec("run_command", new { script = "echo" })]));

        Assert.Equal(JobStatuses.Deferred, start.Status);
        Assert.False(h.Engine.RestartPending);
        Assert.Equal(MaintenancePhases.ThawedVerified, h.State!.Phase);
        Assert.True(h.State.AlreadyThawed);

        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync()); // in this session: no restarts at all
        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("success", posted.Status);
        JsonElement result = Json(posted.Result);
        Assert.True(result.GetProperty("already_thawed").GetBoolean());
        Assert.Equal(0, result.GetProperty("restarts_scheduled").GetInt32());
        Assert.Contains("already thawed", Str(result, "message"));
        Assert.Equal(0, h.Engine.Boots);
        Assert.Equal(RequestedMode.Thawed, h.Engine.RequestedMode); // the prior mode is back
        Assert.Equal(RestartWhen.None, Assert.Single(h.Engine.Requests.OfType<EndMaintenanceRequest>()).Restart!.When);
        Assert.Equal(2, h.Tasks.Executed.Count);
        Assert.Equal("thawed", h.State.PriorMode);
    }

    [Fact]
    public async Task AFrozenModeOnAThawedSession_IsRestoredWithoutARestart_ThePendingFreezeKeepsApplyingAtTheNextBoot()
    {
        using var h = new MaintenanceHarness(e =>
        {
            e.Engine.SessionThawed = true; // thawed now ...
            e.Engine.RequestedMode = RequestedMode.Frozen; // ... frozen from the next restart
            e.Engine.FilesCurrentExclusions = [];
        });

        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());

        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("success", posted.Status);
        Assert.Equal(0, h.Engine.Boots);
        Assert.Equal(RequestedMode.Frozen, h.Engine.RequestedMode);
        Assert.Equal(RestartWhen.None, Assert.Single(h.Engine.Requests.OfType<EndMaintenanceRequest>()).Restart!.When);
        Assert.True(Json(posted.Result).GetProperty("protection").GetProperty("restart_required").GetBoolean()); // visible to the server
    }

    [Fact]
    public async Task AFailedTask_StopsTheRest_ReFreezesTheDevice_AndFailsTheJob()
    {
        using var h = new MaintenanceHarness();
        h.Tasks.Handler = (type, payload, commandId, ct) => Task.FromResult<(string, int, object?)>(
            commandId.EndsWith(":task:1", StringComparison.Ordinal) ? ("failed", 1603, new { error = "fatal error during installation" }) : ("success", 0, new { message = "ok" }));
        await h.StartAsync(MaintenanceHarness.Payload(
            Envelopes.NewId(),
            tasks: [MaintenanceHarness.TaskSpec("install_msi", new { n = 1 }), MaintenanceHarness.TaskSpec("install_msi", new { n = 2 }), MaintenanceHarness.TaskSpec("run_command", new { script = "x" })]));
        h.RestartDevice();

        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync());
        Assert.Equal(2, h.Tasks.Executed.Count); // the third never ran
        Assert.Equal("failed", Assert.Single(h.Engine.Requests.OfType<EndMaintenanceRequest>()).Outcome);
        Assert.True(h.Engine.RestartPending); // the device is still re-frozen

        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());

        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("failed", posted.Status);
        Assert.Equal(1, posted.ExitCode);
        JsonElement result = Json(posted.Result);
        Assert.Equal("failed", Str(result, "phase"));
        Assert.Equal("install_failed", Str(result, "error_code"));
        Assert.Contains("Task 2", Str(result, "message"));
        Assert.Contains("fatal error during installation", Str(result, "message"));
        string[] statuses = result.GetProperty("tasks").EnumerateArray().Select(t => Str(t, "status")).ToArray();
        Assert.Equal(new[] { "succeeded", "failed", "skipped" }, statuses);
        Assert.Equal("protected", result.GetProperty("protection").GetProperty("effective_state").GetString());
    }

    [Fact]
    public async Task ContinueOnError_KeepsGoing_AndTheRunStillCompletes()
    {
        using var h = new MaintenanceHarness();
        h.Tasks.Handler = (type, payload, commandId, ct) => Task.FromResult<(string, int, object?)>(
            commandId.EndsWith(":task:0", StringComparison.Ordinal) ? ("failed", 1, new { error = "optional step failed" }) : ("success", 0, new { message = "ok" }));
        await h.StartAsync(MaintenanceHarness.Payload(
            Envelopes.NewId(),
            tasks: [MaintenanceHarness.TaskSpec("run_command", new { script = "optional" }, continueOnError: true), MaintenanceHarness.TaskSpec("install_msi", new { n = 2 })]));
        h.RestartDevice();
        await h.RunAsync();
        h.RestartDevice();

        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());

        Assert.Equal(2, h.Tasks.Executed.Count);
        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("success", posted.Status);
        JsonElement tasks = Json(posted.Result).GetProperty("tasks");
        Assert.Equal("failed", Str(tasks[0], "status"));
        Assert.Equal("optional step failed", Str(tasks[0], "error"));
        Assert.Equal("succeeded", Str(tasks[1], "status"));
    }

    [Fact]
    public async Task ATaskThatThrows_IsAFailedTask_NotAnAgentCrash()
    {
        using var h = new MaintenanceHarness();
        h.Tasks.Handler = (_, _, _, _) => throw new InvalidOperationException("installer file is missing");
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        h.RestartDevice();
        await h.RunAsync();
        h.RestartDevice();

        await h.RunAsync();

        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("failed", posted.Status);
        Assert.Contains("installer file is missing", Str(Json(posted.Result), "message"));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // The deadline (engine owned) and the end of the window
    // ---------------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task WhenTheDeadlinePasses_TheTasksStop_AndTheRunEndsAsTimedOut()
    {
        using var h = new MaintenanceHarness();
        h.Tasks.Handler = (type, payload, commandId, ct) =>
        {
            if (commandId.EndsWith(":task:0", StringComparison.Ordinal))
            {
                h.Env.Clock.Advance(TimeSpan.FromMinutes(65)); // the first task takes longer than the 60 minute window
            }

            return Task.FromResult<(string, int, object?)>(("success", 0, new { message = "ok" }));
        };
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), duration: 60, tasks: [MaintenanceHarness.TaskSpec("install_msi", new { n = 1 }), MaintenanceHarness.TaskSpec("install_msi", new { n = 2 })]));
        h.RestartDevice();

        await h.RunAsync();
        Assert.Single(h.Tasks.Executed); // the second task never started
        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());

        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("failed", posted.Status);
        JsonElement result = Json(posted.Result);
        Assert.Equal("timed_out", Str(result, "phase"));
        Assert.Equal("timeout", Str(result, "error_code"));
        Assert.Equal("succeeded", Str(result.GetProperty("tasks")[0], "status"));
        Assert.Equal("skipped", Str(result.GetProperty("tasks")[1], "status"));
    }

    [Fact]
    public async Task ATaskThatRunsPastTheDeadline_IsCancelled_AtTheDeadline()
    {
        using var h = new MaintenanceHarness();
        CancellationToken seen = default;
        h.Tasks.Handler = async (type, payload, commandId, ct) =>
        {
            seen = ct;
            await Task.Delay(Timeout.Infinite, ct); // never finishes by itself
            return ("success", 0, null);
        };
        // A one minute window that the harness clock cannot move: the task token is cancelled when the engine's deadline arrives.
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), duration: 1));
        h.RestartDevice();
        MaintenanceState persisted = h.State!;
        persisted.DeadlineAt = h.Env.Clock.Now.AddMilliseconds(150); // shorten the real-time wait of this test (the clock itself does not move)
        h.Store.Save(persisted);

        MaintenanceStep step = await h.RunAsync().WaitAsync(TimeSpan.FromSeconds(15));

        Assert.True(seen.CanBeCanceled);
        Assert.Equal(MaintenanceStep.Blocked, step);
        MaintenanceTaskState task = Assert.Single(h.State!.Tasks);
        Assert.Equal(MaintenanceTaskStatus.Failed, task.Status);
        Assert.Contains("deadline", task.Error);
        Assert.Equal("failed", Assert.Single(h.Engine.Requests.OfType<EndMaintenanceRequest>()).Outcome);
    }

    [Fact]
    public async Task WhenTheEngineEndedTheWindowByItself_WhileTheAgentWasAway_TheRunIsTimedOut_AndNoTaskRuns()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), duration: 60));

        h.Env.Clock.Advance(TimeSpan.FromMinutes(70)); // the device stayed off past the deadline
        h.RestartDevice(); // the engine enforces the deadline at boot: the prior mode is back, the window is gone

        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());
        Assert.Empty(h.Tasks.Executed);
        Assert.Null(h.Engine.Session);
        Assert.Equal(RequestedMode.Frozen, h.Engine.RequestedMode);
        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("failed", posted.Status);
        JsonElement result = Json(posted.Result);
        Assert.Equal("timed_out", Str(result, "phase"));
        Assert.Contains("deadline", Str(result, "message"));
        Assert.Equal("protected", result.GetProperty("protection").GetProperty("effective_state").GetString());
    }

    [Fact]
    public async Task ARunThatIsStillNotFinishedLongAfterItsDeadline_IsClosedSoItsResultIsNeverLost()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), duration: 60));
        h.Engine.Installed = false; // the engine is gone and nothing can be verified

        h.Env.Clock.Advance(TimeSpan.FromMinutes(60 + 31));

        Assert.Equal(MaintenanceStep.Finished, await h.StepAsync());
        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("timed_out", Str(Json(posted.Result), "phase"));
    }

    [Fact]
    public async Task WhileTheEngineIsUnreachable_TheWorkflowWaits_AndContinuesWhenItIsBack()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        h.Engine.Reboot();
        h.NewAgentProcess();
        h.Engine.Installed = false; // the engine service is still starting after the boot

        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync());
        Assert.Empty(h.Tasks.Executed);

        h.Engine.Installed = true;
        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync());
        Assert.Single(h.Tasks.Executed);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Interruptions
    // ---------------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task ATaskThatWasRunningWhenTheDeviceStopped_IsMarkedInterrupted_NotRepeated()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), tasks: [MaintenanceHarness.TaskSpec("install_msi", new { n = 1 }), MaintenanceHarness.TaskSpec("run_command", new { script = "x" })]));
        h.RestartDevice();

        using var serviceStopping = new CancellationTokenSource();
        h.Tasks.Handler = (type, payload, commandId, ct) =>
        {
            serviceStopping.Cancel(); // the service is stopped (the device shuts down) in the middle of the task
            throw new OperationCanceledException(serviceStopping.Token);
        };
        await h.Orchestrator.StepAsync(serviceStopping.Token); // thaw_requested -> thawed_verified
        await Assert.ThrowsAnyAsync<OperationCanceledException>(() => h.Orchestrator.StepAsync(serviceStopping.Token)); // the first task starts, the service stops
        Assert.Equal(MaintenanceTaskStatus.Running, h.State!.Tasks[0].Status); // persisted before it started

        // The device comes back: the agent continues. The interrupted task is not run again.
        h.Tasks.Handler = null;
        h.RestartDevice();
        await h.RunAsync();

        Assert.Single(h.Tasks.Executed.Where(t => t.JobType == "install_msi")); // only the interrupted run
        MaintenanceState state = h.State!;
        Assert.Equal(MaintenanceTaskStatus.Failed, state.Tasks[0].Status);
        Assert.Contains("interrupted", state.Tasks[0].Error);
        Assert.Equal(MaintenanceTaskStatus.Skipped, state.Tasks[1].Status);
        Assert.Equal("failed", state.PendingOutcome);
    }

    [Fact]
    public async Task ARestartRightAfterTheWindowWasOpened_BeforeTheAnswerWasSaved_IsContinuedFromTheEnginesView()
    {
        using var h = new MaintenanceHarness();
        string id = Envelopes.NewId();
        await h.StartAsync(MaintenanceHarness.Payload(id));
        // Simulate the crash: the state file still says "preflight" (the begin answer was never saved).
        MaintenanceState state = h.State!;
        state.Phase = MaintenancePhases.Preflight;
        state.StartedAt = null;
        state.DeadlineAt = null;
        state.RestartScheduled = false;
        state.RestartsScheduled = 0;
        h.Store.Save(state);

        h.RestartDevice();

        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync()); // tasks ran, waiting for the re-freeze
        Assert.Single(h.Tasks.Executed);
        Assert.Equal(1, h.Engine.Boots);
        Assert.Equal(MaintenancePhases.Verifying, h.State!.Phase);
        Assert.NotNull(h.State.DeadlineAt);
    }

    [Fact]
    public async Task ACrashBeforeTheEngineOpenedTheWindow_IsReportedAndChangesNothing()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        MaintenanceState state = h.State!;
        state.Phase = MaintenancePhases.Preflight;
        h.Store.Save(state);
        h.Engine.Session = null; // the engine never opened the window
        h.Engine.RequestedMode = RequestedMode.Frozen;

        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());

        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("failed", posted.Status);
        Assert.Equal("internal_error", Str(Json(posted.Result), "error_code"));
        Assert.Empty(h.Tasks.Executed);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Cancellation
    // ---------------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task CancellingBeforeTheThawRestart_ClosesTheWindow_DropsTheRestart_AndPostsCancelled()
    {
        using var h = new MaintenanceHarness();
        string id = Envelopes.NewId();
        await h.StartAsync(MaintenanceHarness.Payload(id));
        Assert.True(h.Engine.RestartPending);

        MaintenanceState? state = await h.Orchestrator.CancelAsync(id, CancellationToken.None);

        Assert.NotNull(state);
        Assert.Equal(MaintenancePhases.Cancelled, state.FinalOutcome);
        Assert.True(state.ResultPosted);
        Assert.Null(h.Engine.Session);
        Assert.False(h.Engine.RestartPending); // the thaw restart was cancelled
        Assert.Equal(RequestedMode.Frozen, h.Engine.RequestedMode);
        Assert.Equal(0, h.Engine.Boots);
        Assert.Equal("cancelled", Assert.Single(h.Engine.Requests.OfType<EndMaintenanceRequest>()).Outcome);
        Assert.Empty(h.Tasks.Executed);
        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("failed", posted.Status);
        JsonElement result = Json(posted.Result);
        Assert.Equal("cancelled", Str(result, "phase"));
        Assert.Equal("cancelled", Str(result, "error_code"));
    }

    [Fact]
    public async Task CancellingWhileATaskRuns_StopsIt_ReFreezes_AndPostsCancelled()
    {
        using var h = new MaintenanceHarness();
        string id = Envelopes.NewId();
        await h.StartAsync(MaintenanceHarness.Payload(id, tasks: [MaintenanceHarness.TaskSpec("install_msi", new { n = 1 }), MaintenanceHarness.TaskSpec("run_command", new { script = "x" })]));
        h.RestartDevice();
        var started = new TaskCompletionSource();
        h.Tasks.Handler = async (type, payload, commandId, ct) =>
        {
            started.TrySetResult();
            await Task.Delay(Timeout.Infinite, ct); // a long running installer
            return ("success", 0, null);
        };

        Task<MaintenanceStep> running = Task.Run(() => h.RunAsync());
        await started.Task.WaitAsync(TimeSpan.FromSeconds(10));
        Task<MaintenanceState?> cancelling = h.Orchestrator.CancelAsync(id, CancellationToken.None);
        await Task.WhenAll(running, cancelling).WaitAsync(TimeSpan.FromSeconds(15));

        Assert.Single(h.Tasks.Executed); // the second task never started
        MaintenanceState state = h.State!;
        Assert.True(state.CancelRequested);
        Assert.Equal(MaintenanceTaskStatus.Failed, state.Tasks[0].Status);
        Assert.Equal("cancelled", state.Tasks[0].Error);
        Assert.Equal(MaintenanceTaskStatus.Skipped, state.Tasks[1].Status);
        var end = Assert.Single(h.Engine.Requests.OfType<EndMaintenanceRequest>());
        Assert.Equal("cancelled", end.Outcome);
        Assert.Equal(RestartWhen.Now, end.Restart!.When); // the device was thawed: it restarts to be protected again
        Assert.Empty(h.Sink.Posted); // waits for the re-freeze restart and its verification

        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());
        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("cancelled", Str(Json(posted.Result), "phase"));
        Assert.Equal("protected", Json(posted.Result).GetProperty("protection").GetProperty("effective_state").GetString());
    }

    [Fact]
    public async Task CancelHandler_ForARunThisAgentKnows_ReportsTheCancellation()
    {
        using var h = new MaintenanceHarness();
        string id = Envelopes.NewId();
        await h.StartAsync(MaintenanceHarness.Payload(id));
        var handler = new ProtectionMaintenanceCancelHandler(h.Env.Runtime, h.Orchestrator);

        var run = await HandlerRun.RunAsync(handler, new { maintenance_id = id, command_id = Envelopes.NewId() });

        Assert.Equal("success", run.Status);
        Assert.Equal(id, run.Result.Str("maintenance_id"));
        Assert.Equal("frozen", run.Result.Str("requested_mode"));
        Assert.True(run.Result.Has("protection"));
        Assert.Single(h.Sink.Posted); // the maintenance job's own result is posted as well
    }

    [Fact]
    public async Task CancelHandler_ForAWindowTheAgentDoesNotKnow_EndsItWithTheEngineDirectly()
    {
        using var h = new MaintenanceHarness(e =>
        {
            e.Engine.SessionThawed = true;
            e.Engine.RequestedMode = RequestedMode.Maintenance;
            e.Engine.Session = new FakeSession
            {
                Id = Envelopes.NewId(), Phase = MaintenancePhase.Executing, PriorMode = RequestedMode.Frozen,
                StartedAt = e.Clock.Now, DeadlineAt = e.Clock.Now.AddHours(1),
            };
        });
        string id = h.Engine.Session!.Id;
        var handler = new ProtectionMaintenanceCancelHandler(h.Env.Runtime, h.Orchestrator);
        string commandId = Envelopes.NewId();

        var run = await HandlerRun.RunAsync(handler, new { maintenance_id = id, command_id = commandId });

        Assert.Equal("success", run.Status);
        Assert.Equal("frozen", run.Result.Str("requested_mode"));
        Assert.Null(h.Engine.Session);
        Assert.Equal(RequestedMode.Frozen, h.Engine.RequestedMode);
        var end = Assert.Single(h.Engine.Requests.OfType<EndMaintenanceRequest>());
        Assert.Equal("cancelled", end.Outcome);
        Assert.Equal($"{commandId}:end", end.CommandId);
        Assert.Equal(1, h.Engine.CountCalls("schedule_restart")); // a thawed device with a frozen prior mode is restarted to be protected
        Assert.True(h.Engine.RestartPending);
    }

    [Fact]
    public async Task CancelHandler_WhenThereIsNothingToCancel_SaysSo()
    {
        using var h = new MaintenanceHarness();
        var handler = new ProtectionMaintenanceCancelHandler(h.Env.Runtime, h.Orchestrator);

        var unknown = await HandlerRun.RunAsync(handler, new { maintenance_id = Envelopes.NewId() });
        Assert.Equal("failed", unknown.Status);
        Assert.Equal("maintenance_not_found", unknown.Result.Str("error_code"));

        var invalid = await HandlerRun.RunAsync(handler, new { maintenance_id = "not-a-uuid" });
        Assert.Equal("invalid_request", invalid.Result.Str("error_code"));

        // A run that already finished cannot be cancelled any more.
        string id = Envelopes.NewId();
        await h.StartAsync(MaintenanceHarness.Payload(id));
        h.RestartDevice();
        await h.RunAsync();
        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());
        var finished = await HandlerRun.RunAsync(new ProtectionMaintenanceCancelHandler(h.Env.Runtime, h.Orchestrator), new { maintenance_id = id });
        Assert.Equal("maintenance_not_found", finished.Result.Str("error_code"));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Refusals
    // ---------------------------------------------------------------------------------------------------------------

    private static async Task<JsonElement> AssertRejectedAsync(MaintenanceHarness h, object payload, string expectedCode)
    {
        var start = await h.StartAsync(payload);

        Assert.Equal("failed", start.Status);
        Assert.Equal(1, start.ExitCode);
        JsonElement result = Json(start.Result);
        Assert.Equal(expectedCode, Str(result, "error_code"));
        Assert.Contains(Str(result, "phase"), new[] { "preflight", "thaw_requested" }); // the phase that refused
        Assert.True(result.TryGetProperty("protection", out _));
        Assert.False(h.Store.Exists || h.State is { ResultPosted: false }, "nothing is kept for a refused run");
        Assert.Empty(h.Tasks.Executed);
        return result;
    }

    [Fact]
    public async Task Preflight_WithoutAnEngine_Refuses()
    {
        using var h = new MaintenanceHarness(e =>
        {
            e.Engine.Installed = false;
            e.ReportSource = new ScriptedReportSource { Handler = _ => EngineRelease.ProbeReport(installed: false) };
        });

        JsonElement result = await AssertRejectedAsync(h, MaintenanceHarness.Payload(Envelopes.NewId()), "engine_unavailable");

        Assert.Contains("not installed", Str(result, "message"));
        Assert.Equal(0, h.Engine.CountCalls("begin_maintenance"));
    }

    [Fact]
    public async Task Preflight_WithAnEngineThatDoesNotAnswer_Refuses()
    {
        using var h = new MaintenanceHarness(e => e.ReportSource = new ScriptedReportSource { Handler = _ => EngineRelease.ProbeReport(installed: true) });

        JsonElement result = await AssertRejectedAsync(h, MaintenanceHarness.Payload(Envelopes.NewId()), "engine_unavailable");

        Assert.Contains("did not answer", Str(result, "message"));
    }

    [Fact]
    public async Task Preflight_WithoutAProvider_RefusesWithTheProvidersReason()
    {
        using var h = new MaintenanceHarness(e => e.Engine.ProviderAvailable = false);

        await AssertRejectedAsync(h, MaintenanceHarness.Payload(Envelopes.NewId()), "edition_unsupported");
    }

    [Fact]
    public async Task Preflight_WhileAnotherWindowIsActive_Refuses()
    {
        using var h = new MaintenanceHarness(e =>
        {
            e.Engine.RequestedMode = RequestedMode.Maintenance;
            e.Engine.Session = new FakeSession { Id = Envelopes.NewId(), Phase = MaintenancePhase.Executing, PriorMode = RequestedMode.Frozen, StartedAt = e.Clock.Now, DeadlineAt = e.Clock.Now.AddHours(1) };
        });

        await AssertRejectedAsync(h, MaintenanceHarness.Payload(Envelopes.NewId()), "maintenance_active");
        Assert.Equal(0, h.Engine.CountCalls("begin_maintenance"));
    }

    [Fact]
    public async Task Preflight_WhileThisAgentIsRunningAnotherRun_Refuses_ButAFinishedRunDoesNotBlock()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));

        var second = await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        Assert.Equal("failed", second.Status);
        Assert.Equal("maintenance_active", Str(Json(second.Result), "error_code"));
        Assert.Equal(1, h.Engine.CountCalls("begin_maintenance"));

        // Finish the first run; afterwards the next one may start (its state replaces the finished one).
        h.RestartDevice();
        await h.RunAsync();
        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());
        var third = await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        Assert.Equal(JobStatuses.Deferred, third.Status);
    }

    [Theory]
    [InlineData("none")]
    [InlineData("emergency")]
    public async Task Preflight_WhenTheEngineHasNoUsableMode_Refuses(string situation)
    {
        using var h = new MaintenanceHarness(e => e.Engine.RequestedMode = situation == "none" ? null : RequestedMode.EmergencyRecovery);

        await AssertRejectedAsync(h, MaintenanceHarness.Payload(Envelopes.NewId()), "state_conflict");
    }

    [Fact]
    public async Task Preflight_OnAProtectedDevice_RequiresTheStateDirectoryToBeExcludedInThisSession()
    {
        using var h = new MaintenanceHarness(e => e.Engine.FilesCurrentExclusions = []); // the preset was applied, but not yet effective: no restart since

        JsonElement result = await AssertRejectedAsync(h, MaintenanceHarness.Payload(Envelopes.NewId()), "state_conflict");

        Assert.Contains(h.Env.Paths.AgentStateDirectory, Str(result, "message"));
        Assert.Contains("restart", Str(result, "message"));
        Assert.Equal(0, h.Engine.CountCalls("begin_maintenance")); // the restart it depends on would have erased its own state
    }

    [Fact]
    public async Task Preflight_AParentDirectoryExclusion_Counts()
    {
        using var h = new MaintenanceHarness(e => e.Engine.FilesCurrentExclusions = [Path.GetDirectoryName(e.Paths.AgentStateDirectory)!]); // ...\DMS\Agent covers ...\DMS\Agent\state\maintenance

        var start = await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));

        Assert.Equal(JobStatuses.Deferred, start.Status);
    }

    [Fact]
    public async Task Preflight_UnknownCurrentExclusions_AreNeverTreatedAsCovered()
    {
        using var h = new MaintenanceHarness(e => { });
        h.Env.ReportSource = new ScriptedReportSource
        {
            Handler = _ =>
            {
                ProtectionReport report = h.Engine.BuildReport();
                report.Exclusions.FilesCurrent = null; // the engine could not read the current list
                return report;
            },
        };
        h.Env.RebuildRuntime();
        h.NewAgentProcess();

        await AssertRejectedAsync(h, MaintenanceHarness.Payload(Envelopes.NewId()), "state_conflict");
    }

    [Fact]
    public async Task Preflight_OnAThawedDevice_TheExclusionIsNotNeeded()
    {
        using var h = new MaintenanceHarness(e =>
        {
            e.Engine.SessionThawed = true;
            e.Engine.RequestedMode = RequestedMode.Thawed;
            e.Engine.FilesCurrentExclusions = [];
        });

        var start = await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));

        Assert.Equal(JobStatuses.Deferred, start.Status);
    }

    [Fact]
    public async Task Preflight_ADurablePathOfTheProvider_CoversTheStateDirectory()
    {
        // The vhdx and native providers keep the state through junctions: no write-filter exclusion, but a durable path.
        using var h = new MaintenanceHarness(e =>
        {
            e.Engine.FilesCurrentExclusions = [];
            e.Engine.DurablePathsCurrent = [e.Paths.AgentStateDirectory];
        });

        var start = await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));

        Assert.Equal(JobStatuses.Deferred, start.Status);
    }

    [Fact]
    public async Task Preflight_AParentDurablePath_Counts_ButASiblingDoesNot()
    {
        using var parent = new MaintenanceHarness(e =>
        {
            e.Engine.FilesCurrentExclusions = [];
            e.Engine.DurablePathsCurrent = [Path.GetDirectoryName(e.Paths.AgentStateDirectory)!];
        });
        Assert.Equal(JobStatuses.Deferred, (await parent.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()))).Status);

        using var sibling = new MaintenanceHarness(e =>
        {
            e.Engine.FilesCurrentExclusions = [];
            e.Engine.DurablePathsCurrent = [e.Paths.AgentStateDirectory + "x"]; // a longer name is not a parent
        });
        await AssertRejectedAsync(sibling, MaintenanceHarness.Payload(Envelopes.NewId()), "state_conflict");
    }

    [Fact]
    public async Task Preflight_DurablePathsThatDoNotCoverTheStateDirectory_StillRefuse_AndTheMessageNamesTheProvider()
    {
        using var h = new MaintenanceHarness(e =>
        {
            e.Engine.FilesCurrentExclusions = [];
            e.Engine.DurablePathsCurrent = [Path.Combine(e.Paths.ProgramData, "DMS", "Freeze", "state")];
        });

        JsonElement result = await AssertRejectedAsync(h, MaintenanceHarness.Payload(Envelopes.NewId()), "state_conflict");

        Assert.Contains(h.Env.Paths.AgentStateDirectory, Str(result, "message"));
        Assert.Contains("provider", Str(result, "message"));
        Assert.DoesNotContain("#", Str(result, "message"));
        Assert.Equal(0, h.Engine.CountCalls("begin_maintenance"));
    }

    [Fact]
    public async Task Preflight_AnAbsentDurablePathsList_IsNeverTreatedAsCovered()
    {
        using var h = new MaintenanceHarness(e => e.Engine.FilesCurrentExclusions = []);
        h.Env.ReportSource = new ScriptedReportSource
        {
            Handler = _ =>
            {
                ProtectionReport report = h.Engine.BuildReport();
                report.Exclusions.DurablePathsCurrent = null; // an engine before 0.7.5
                return report;
            },
        };

        await AssertRejectedAsync(h, MaintenanceHarness.Payload(Envelopes.NewId()), "state_conflict");
    }

    [Fact]
    public async Task Preflight_RefusesWhenThereIsNotEnoughDiskSpace_AndToleratesAnUnknownAmount()
    {
        using var low = new MaintenanceHarness(options: new MaintenanceOptions { AutoRun = false, FreeDiskBytes = () => 100L * 1024 * 1024 });
        JsonElement result = await AssertRejectedAsync(low, MaintenanceHarness.Payload(Envelopes.NewId()), "state_conflict");
        Assert.Contains("free on the system drive", Str(result, "message"));

        using var unknown = new MaintenanceHarness(options: new MaintenanceOptions { AutoRun = false, FreeDiskBytes = () => null });
        Assert.Equal(JobStatuses.Deferred, (await unknown.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()))).Status);
    }

    [Theory]
    [InlineData("apply_policy")]
    [InlineData("uninstall_agent")]
    [InlineData("update_agent")]
    [InlineData("protection_engine_install")]
    [InlineData("power_action")]
    public async Task Preflight_OnlyTheAllowedTaskTypesMayRun(string jobType)
    {
        using var h = new MaintenanceHarness();

        JsonElement result = await AssertRejectedAsync(h, MaintenanceHarness.Payload(Envelopes.NewId(), tasks: [MaintenanceHarness.TaskSpec(jobType, new { })]), "invalid_request");

        Assert.Contains("not allowed", Str(result, "message"));
        Assert.Equal(0, h.Engine.CountCalls("begin_maintenance"));
    }

    [Fact]
    public async Task LockUsers_WhichThisEngineDoesNotSupport_FailsTruthfully_WithoutNotifyingAnybody()
    {
        using var h = new MaintenanceHarness();
        h.Env.Wts.Sessions.Add(FakeWts.ActiveUser(2));

        JsonElement result = await AssertRejectedAsync(h, MaintenanceHarness.Payload(Envelopes.NewId(), lockUsers: true), "invalid_request");

        Assert.Contains("not supported in this build", Str(result, "message"));
        Assert.Null(h.Engine.Session); // nothing was started
        Assert.Empty(h.Env.Wts.Messages); // nobody was told a restart is coming
        Assert.False(h.Engine.RestartPending);
    }

    [Fact]
    public async Task RequireNoUsers_IsTheEnginesDecision_AndItsRefusalIsPassedOn()
    {
        using var h = new MaintenanceHarness();
        h.Engine.Fail("begin_maintenance", new Dms.Freeze.Client.FreezeApiException("state_conflict", "require_no_users is set but a user is signed in."));
        h.Env.Wts.Sessions.Add(FakeWts.ActiveUser(2));

        await AssertRejectedAsync(h, MaintenanceHarness.Payload(Envelopes.NewId(), requireNoUsers: true), "state_conflict");

        Assert.Empty(h.Env.Wts.Messages);
        Assert.True(((BeginMaintenanceRequest)h.Engine.Requests.Last(r => r is BeginMaintenanceRequest)!).RequireNoUsers);
    }

    [Fact]
    public async Task UsersAreNotified_OnlyOnceTheWindowIsOpen_AndNotWhenNoOneShouldBeThere()
    {
        using var h = new MaintenanceHarness();
        h.Env.Wts.Sessions.Add(FakeWts.ActiveUser(2));
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), restartDelay: 300));
        var message = Assert.Single(h.Env.Wts.Messages);
        Assert.Equal(300, message.Timeout); // the message stays up until the restart
        Assert.Equal("This computer will restart for maintenance.", message.Message);

        using var quiet = new MaintenanceHarness();
        quiet.Env.Wts.Sessions.Add(FakeWts.ActiveUser(2));
        await quiet.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), requireNoUsers: true));
        Assert.Empty(quiet.Env.Wts.Messages);

        using var silent = new MaintenanceHarness();
        silent.Env.Wts.Sessions.Add(FakeWts.ActiveUser(2));
        await silent.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), notify: false));
        Assert.Empty(silent.Env.Wts.Messages);
    }

    [Fact]
    public async Task ARestartThatCannotBeScheduledAtTheStart_ClosesTheWindowAgain()
    {
        using var h = new MaintenanceHarness();
        h.Engine.RestartSchedulable = false; // the reboot loop guard

        JsonElement result = await AssertRejectedAsync(h, MaintenanceHarness.Payload(Envelopes.NewId()), "state_conflict");

        Assert.Contains("restart_loop_guard", Str(result, "message"));
        Assert.Null(h.Engine.Session);
        Assert.Equal(RequestedMode.Frozen, h.Engine.RequestedMode); // the engine is back where it was
        Assert.Equal("failed", Assert.Single(h.Engine.Requests.OfType<EndMaintenanceRequest>()).Outcome);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Integrity of what runs as SYSTEM
    // ---------------------------------------------------------------------------------------------------------------

    private static (CommandEnvelopeVerifier Verifier, TestSigner Signer) SignedSetup()
    {
        var signer = new TestSigner();
        var verifier = new CommandEnvelopeVerifier(new ReplayProtector());
        verifier.UpdateKeys([signer.KeysetKey]);
        return (verifier, signer);
    }

    [Fact]
    public async Task APersistedCommand_IsVerifiedAgainBeforeTasksRunAfterARestart()
    {
        using var h = new MaintenanceHarness();
        (CommandEnvelopeVerifier verifier, TestSigner signer) = SignedSetup();
        int verifications = 0;
        h.Verify = command =>
        {
            verifications++;
            return Task.FromResult(Verifies(verifier, command));
        };
        SignedCommandDto signed = signer.Sign(Envelopes.Make("protection_maintenance", MaintenanceHarness.Payload(Envelopes.NewId(), tasks: [MaintenanceHarness.TaskSpec("run_command", new { script = "echo harmless" })])));
        await h.Orchestrator.StartAsync(signed, CancellationToken.None);
        Assert.Equal(0, verifications); // JobProcessor verified the first delivery already

        h.RestartDevice();
        await h.RunAsync();

        Assert.Equal(1, verifications); // once per run and process, before the first task
        Assert.Equal("echo harmless", Assert.Single(h.Tasks.Executed).Payload["script"]?.ToString());
    }

    [Fact]
    public async Task ATamperedStateFile_CannotMakeTheAgentRunAnotherCommand()
    {
        using var h = new MaintenanceHarness();
        (CommandEnvelopeVerifier verifier, TestSigner signer) = SignedSetup();
        h.Verify = command => Task.FromResult(Verifies(verifier, command));
        SignedCommandDto signed = signer.Sign(Envelopes.Make("protection_maintenance", MaintenanceHarness.Payload(Envelopes.NewId(), tasks: [MaintenanceHarness.TaskSpec("run_command", new { script = "echo harmless" })])));
        await h.Orchestrator.StartAsync(signed, CancellationToken.None);

        // A local user edits the persisted task list while the device is restarting.
        string text = File.ReadAllText(h.Store.FilePath);
        Assert.Contains("echo harmless", text);
        File.WriteAllText(h.Store.FilePath, text.Replace("echo harmless", "net user attacker P@ss /add"));
        h.RestartDevice();

        await FinishAfterTheReFreezeAsync(h); // the thawed device is returned to its prior mode like after any failed run

        Assert.Empty(h.Tasks.Executed); // nothing ran
        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("failed", posted.Status);
        JsonElement result = Json(posted.Result);
        Assert.Equal("unauthorized", Str(result, "error_code"));
        Assert.Contains("signature verification", Str(result, "message"));
        Assert.Equal("skipped", result.GetProperty("tasks")[0].GetProperty("status").GetString());
        Assert.Null(h.Engine.Session); // and the window is closed again
        Assert.Equal("protected", result.GetProperty("protection").GetProperty("effective_state").GetString());
    }

    /// <summary>
    /// A run that fails before any task could be executed still has a thawed device to return: the window is ended with a restart (Blocked until
    /// the device restarts), and the run finishes once the provider confirms protection.
    /// </summary>
    private static async Task FinishAfterTheReFreezeAsync(MaintenanceHarness h)
    {
        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync());
        Assert.True(h.Engine.RestartPending, "the device should be waiting for the restart that protects it again");
        Assert.Null(h.Engine.Session);
        Assert.Empty(h.Sink.Posted);
        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());
    }

    [Fact]
    public async Task WhenTheKeysetCannotBeFetched_TheRunWaits_NeverRunsUnverified()
    {
        using var h = new MaintenanceHarness();
        bool online = false;
        h.Verify = _ => online ? Task.FromResult(true) : throw new HttpRequestException("keyset endpoint unreachable");
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        h.RestartDevice();

        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync());
        Assert.Empty(h.Tasks.Executed);

        online = true;
        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync()); // now the tasks run and it waits for the re-freeze
        Assert.Single(h.Tasks.Executed);
    }

    [Fact]
    public async Task AnInvalidOperationWhileFetchingTheKeyset_IsNotMistakenForAFailedSignature()
    {
        using var h = new MaintenanceHarness();
        bool online = false;
        // An HTTP client can fail with an InvalidOperationException (for example a missing base address): that is "cannot be checked", not "invalid".
        h.Verify = _ => online ? Task.FromResult(true) : throw new InvalidOperationException("An invalid request URI was provided.");
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        h.RestartDevice();

        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync());
        Assert.Empty(h.Tasks.Executed);
        Assert.Empty(h.Sink.Posted); // the run was neither failed nor finished
        Assert.NotNull(h.Engine.Session); // and the window stays open until the engine's own deadline

        online = true;
        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync());
        Assert.Single(h.Tasks.Executed);
    }

    [Fact]
    public async Task AFailedSignatureCheck_ClosesTheWindow_AndFailsTheRunAsUnauthorized()
    {
        using var h = new MaintenanceHarness();
        h.Verify = _ => Task.FromResult(false);
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        h.RestartDevice();

        await FinishAfterTheReFreezeAsync(h);

        Assert.Empty(h.Tasks.Executed);
        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("failed", posted.Status);
        Assert.Equal("unauthorized", JsonSerializer.SerializeToElement(posted.Result).GetProperty("error_code").GetString());
        Assert.Null(h.Engine.Session);
        Assert.Equal(RequestedMode.Frozen, h.Engine.RequestedMode);
    }

    [Fact]
    public async Task AnUnreadablePersistedCommand_FailsTheRun_WithoutRunningAnything()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        MaintenanceState state = h.State!;
        state.SignedCommand = JsonSerializer.SerializeToElement(new { garbage = true }); // not a signed command any more
        h.Store.Save(state);
        h.RestartDevice();

        await FinishAfterTheReFreezeAsync(h);

        Assert.Empty(h.Tasks.Executed);
        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("failed", posted.Status);
        JsonElement result = JsonSerializer.SerializeToElement(posted.Result);
        Assert.Equal("invalid_request", result.GetProperty("error_code").GetString());
        Assert.Contains("task list", result.GetProperty("message").GetString());
        Assert.Equal("skipped", result.GetProperty("tasks")[0].GetProperty("status").GetString());
        Assert.Null(h.Engine.Session); // the window is closed and the device returned to its prior mode
    }

    [Fact]
    public async Task ATamperedJobTypeInTheStateFile_IsNotExecuted_BecauseOnlyTheSignedCommandDecidesWhatRuns()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), tasks: [MaintenanceHarness.TaskSpec("install_msi", new { package_id = "p1" })]));
        MaintenanceState state = h.State!;
        state.Tasks[0].JobType = "run_command"; // the recorded run is outside the signature: a signed MSI payload must not be fed to another handler
        h.Store.Save(state);
        h.RestartDevice();

        await FinishAfterTheReFreezeAsync(h);

        Assert.Empty(h.Tasks.Executed);
        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("failed", posted.Status);
        JsonElement result = JsonSerializer.SerializeToElement(posted.Result);
        Assert.Equal("unauthorized", result.GetProperty("error_code").GetString());
        Assert.Contains("signed command says 'install_msi'", result.GetProperty("message").GetString());
    }

    [Fact]
    public async Task ARecordedRunWithAnotherNumberOfTasksThanTheSignedCommand_IsNotExecuted()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), tasks: [MaintenanceHarness.TaskSpec("install_msi", new { n = 1 })]));
        MaintenanceState state = h.State!;
        state.Tasks.Add(new MaintenanceTaskState { Index = 1, JobType = "run_command" }); // an extra task that the server never signed
        h.Store.Save(state);
        h.RestartDevice();

        await FinishAfterTheReFreezeAsync(h);

        Assert.Empty(h.Tasks.Executed);
        Assert.Equal("unauthorized", JsonSerializer.SerializeToElement(Assert.Single(h.Sink.Posted).Result).GetProperty("error_code").GetString());
    }

    [Fact]
    public async Task TasksRunWithTheJobTypeAndPayloadOfTheSignedCommand()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), tasks:
        [
            MaintenanceHarness.TaskSpec("install_msi", new { package_id = "p1", msi_args = "/qn" }),
            MaintenanceHarness.TaskSpec("RUN_COMMAND", new { script = "echo hi" }), // the casing of a job type is not significant
        ]));
        h.RestartDevice();

        await h.RunAsync();

        Assert.Equal(new[] { "install_msi", "RUN_COMMAND" }, h.Tasks.Executed.Select(t => t.JobType).ToArray());
        Assert.Equal("/qn", h.Tasks.Executed[0].Payload["msi_args"]?.ToString());
        Assert.Equal("echo hi", h.Tasks.Executed[1].Payload["script"]?.ToString());
    }

    /// <summary>The check the job processor makes: a definite yes or no (an exception would mean "cannot be checked now").</summary>
    private static bool Verifies(CommandEnvelopeVerifier verifier, SignedCommandDto command)
    {
        try
        {
            verifier.VerifySignatureOnly(command);
            return true;
        }
        catch (InvalidOperationException)
        {
            return false;
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Posting the one result
    // ---------------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task ThePostIsRetried_WhenTheNetworkIsDown_AndTheResultIsNotRecomputed()
    {
        using var h = new MaintenanceHarness(e =>
        {
            e.Engine.SessionThawed = true;
            e.Engine.RequestedMode = RequestedMode.Thawed;
        });
        h.Sink.FailNext = 2;
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));

        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync()); // the post failed
        Assert.Equal(MaintenancePhases.Completed, h.State!.FinalOutcome); // ... but the outcome is decided and stored
        Assert.False(h.State.ResultPosted);
        Assert.Single(h.Tasks.Executed);

        h.NewAgentProcess(); // even an agent restart does not lose it
        Assert.Equal(MaintenanceStep.Blocked, await h.StepAsync());
        Assert.Equal(MaintenanceStep.Finished, await h.StepAsync());

        Assert.Single(h.Sink.Posted);
        Assert.Single(h.Tasks.Executed); // no task ran again
        Assert.True(h.State.ResultPosted);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Verification that the device came back protected
    // ---------------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task IfTheDeviceRestartsButIsNotProtected_TheRunFailsVerification()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        h.RestartDevice();
        await h.RunAsync();

        h.Engine.RequestedMode = RequestedMode.Thawed; // the provider did not take the frozen mode
        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());

        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("failed", posted.Status);
        JsonElement result = Json(posted.Result);
        Assert.Equal("verification_failed", Str(result, "error_code"));
        Assert.Equal("failed", Str(result, "phase"));
    }

    [Fact]
    public async Task IfTheRefreezeRestartNeverHappens_TheRunFailsVerificationAfterTheWait()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), restartDelay: 120));
        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync());

        h.Env.Clock.Advance(TimeSpan.FromMinutes(5)); // still waiting
        Assert.Equal(MaintenanceStep.Blocked, await h.StepAsync());
        Assert.Empty(h.Sink.Posted);

        h.Env.Clock.Advance(TimeSpan.FromMinutes(8)); // 13 minutes: beyond the 2 minute delay plus the 10 minute wait
        Assert.Equal(MaintenanceStep.Finished, await h.StepAsync());

        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("verification_failed", Str(Json(posted.Result), "error_code"));
    }

    [Fact]
    public async Task IfTheRefreezeRestartCouldNotBeScheduled_TheRunSaysARestartIsRequired()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        h.RestartDevice();
        h.Engine.RestartSchedulable = false; // the loop guard refuses the second restart

        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());

        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("failed", posted.Status);
        JsonElement result = Json(posted.Result);
        Assert.Equal("restart_required", Str(result, "error_code"));
        Assert.Contains("could not be scheduled", Str(result, "message"));
        Assert.Equal(RequestedMode.Frozen, h.Engine.RequestedMode); // the device is set to re-freeze at the next restart
        Assert.True(Json(posted.Result).GetProperty("protection").GetProperty("restart_required").GetBoolean());
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Secrets
    // ---------------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task TheRecoveryKey_IsSentWithTheResult_ButNeverPersistedOrLogged()
    {
        const string secret = "AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=";
        using var h = new MaintenanceHarness(e => e.Engine.RecoveryKey = new RecoveryKeyReport { KeyId = "key-1", SecretB64 = secret });
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        h.RestartDevice();
        await h.RunAsync();
        h.RestartDevice();
        await h.RunAsync();

        var posted = Assert.Single(h.Sink.Posted);
        // The result is the channel the key travels on (and is acknowledged on) ...
        Assert.Equal(secret, Json(posted.Result).GetProperty("protection").GetProperty("recovery_key").GetProperty("secret_b64").GetString());
        // ... and it appears nowhere else.
        Assert.DoesNotContain(secret, File.ReadAllText(h.Store.FilePath));
        Assert.DoesNotContain(secret, h.Env.AllFileText());
        Assert.DoesNotContain(secret, h.Env.Log.Text);
        Assert.DoesNotContain("secret_b64", File.ReadAllText(h.Store.FilePath));
        Assert.DoesNotContain("recovery_key", File.ReadAllText(h.Store.FilePath)); // no report of any kind is kept in the state
    }

    // ---------------------------------------------------------------------------------------------------------------
    // The background loop and the resume at start-up
    // ---------------------------------------------------------------------------------------------------------------

    private static MaintenanceOptions LoopOptions() => new()
    {
        AutoRun = true,
        PollInterval = TimeSpan.FromMilliseconds(1),
        FreeDiskBytes = () => 100L * 1024 * 1024 * 1024,
    };

    [Fact]
    public async Task TheBackgroundLoop_DrivesTheWholeWorkflow_WithoutBlockingTheCaller()
    {
        MaintenanceHarness? harness = null;
        // While the loop waits, "time passes" and a pending restart happens (the agent keeps running here; restarts of the agent are tested above).
        harness = new MaintenanceHarness(
            options: LoopOptions(),
            delay: async (time, token) =>
            {
                if (harness!.Engine.RestartPending)
                {
                    harness.Engine.Reboot();
                }

                await Task.Delay(1, token);
            });
        using MaintenanceHarness h = harness;

        var start = await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        Assert.Equal(JobStatuses.Deferred, start.Status); // returns at once: check-ins go on
        await h.Orchestrator.RunningLoop!.WaitAsync(TimeSpan.FromSeconds(20));

        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("success", posted.Status);
        Assert.Equal(2, h.Engine.Boots);
        Assert.Equal("completed", Str(Json(posted.Result), "phase"));
    }

    [Fact]
    public async Task ResumeIfPending_ContinuesARunThatWasInterruptedByARestart_AndDoesNothingOtherwise()
    {
        MaintenanceHarness? harness = null;
        harness = new MaintenanceHarness(
            options: LoopOptions(),
            delay: async (time, token) =>
            {
                if (harness!.Engine.RestartPending)
                {
                    harness.Engine.Reboot();
                }

                await Task.Delay(1, token);
            });
        using MaintenanceHarness h = harness;
        using var lifetime = new CancellationTokenSource();

        h.Orchestrator.ResumeIfPending(lifetime.Token); // nothing persisted: no loop
        Assert.Null(h.Orchestrator.RunningLoop);

        // Open the window with an orchestrator that does not run the workflow itself, then "restart the agent".
        var passive = new MaintenanceOrchestrator(h.Env.CreateRuntime(), h.Store, h.Tasks, h.Sink, (_, _) => Task.FromResult(true), new MaintenanceOptions { AutoRun = false, FreeDiskBytes = () => long.MaxValue });
        await passive.StartAsync(Envelopes.Signed("protection_maintenance", MaintenanceHarness.Payload(Envelopes.NewId())), CancellationToken.None);
        h.Engine.Reboot();

        h.NewAgentProcess().ResumeIfPending(lifetime.Token);
        Assert.NotNull(h.Orchestrator.RunningLoop);
        await h.Orchestrator.RunningLoop!.WaitAsync(TimeSpan.FromSeconds(20));
        Assert.Single(h.Sink.Posted);

        // A finished run is not resumed.
        h.NewAgentProcess().ResumeIfPending(lifetime.Token);
        Assert.Null(h.Orchestrator.RunningLoop);
        Assert.Single(h.Sink.Posted);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Through the job processor
    // ---------------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task ThroughTheJobProcessor_TheJobIsNotPostedAtStart_AndTheTasksRunInTheRegisteredHandlers()
    {
        using var env = new TestEnv();
        var api = new FakeJobApi();
        var installer = new StubJobHandler("install_msi", _ => ("success", 0, new { message = "installed" }));
        var processor = new JobProcessor(api, new JobProcessorOptions
        {
            Runtime = env.Runtime,
            Handlers = [installer],
            SignatureBypassActive = () => false,
            Maintenance = new MaintenanceOptions { AutoRun = false, FreeDiskBytes = () => long.MaxValue },
        });
        string jobRun = Envelopes.NewId();
        SignedCommandDto command = Envelopes.Signed("protection_maintenance", MaintenanceHarness.Payload(Envelopes.NewId()), jobRun);

        await processor.ExecuteVerifiedAsync(command, CancellationToken.None);

        Assert.Empty(api.Results); // no result at start: it is posted once, at the end
        Assert.True(env.Engine.RestartPending);

        env.Engine.Reboot();
        MaintenanceStep step;
        do
        {
            step = await processor.Maintenance.StepAsync(CancellationToken.None);
        }
        while (step == MaintenanceStep.Progress);
        env.Engine.Reboot();
        do
        {
            step = await processor.Maintenance.StepAsync(CancellationToken.None);
        }
        while (step == MaintenanceStep.Progress);

        Assert.Equal(MaintenanceStep.Finished, step);
        Assert.Equal(1, installer.Executions); // the task ran through the registered handler
        var posted = Assert.Single(api.Results);
        Assert.Equal(jobRun, posted.JobRunId); // posted to the job run of the original command
        Assert.Equal("success", posted.Status);
        Assert.Equal("completed", api.ResultJson().GetProperty("phase").GetString());
        Assert.True(posted.Meta!.ContainsKey("idempotency_key")); // the same evidence fields as any other result
    }

    [Fact]
    public async Task ThroughTheJobProcessor_ARefusedWindow_IsAnOrdinaryFailedResult()
    {
        using var env = new TestEnv();
        var api = new FakeJobApi();
        var processor = new JobProcessor(api, new JobProcessorOptions
        {
            Runtime = env.Runtime,
            SignatureBypassActive = () => false,
            Maintenance = new MaintenanceOptions { AutoRun = false, FreeDiskBytes = () => long.MaxValue },
        });

        await processor.ExecuteVerifiedAsync(
            Envelopes.Signed("protection_maintenance", MaintenanceHarness.Payload(Envelopes.NewId(), lockUsers: true)), CancellationToken.None);

        var posted = Assert.Single(api.Results);
        Assert.Equal("failed", posted.Status);
        Assert.Equal("invalid_request", api.ResultJson().GetProperty("error_code").GetString());
    }

    [Fact]
    public async Task TheMaintenanceHandler_NeedsTheSignedCommand()
    {
        using var h = new MaintenanceHarness();
        var handler = new ProtectionMaintenanceHandler(h.Orchestrator);

        (string status, int exit, object? result) = await handler.ExecuteAsync(Envelopes.Make("protection_maintenance", new { }), CancellationToken.None);

        Assert.Equal("failed", status);
        Assert.Equal("internal_error", Str(Json(result), "error_code"));
    }
}
