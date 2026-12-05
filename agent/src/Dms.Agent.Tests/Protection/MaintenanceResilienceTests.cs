using System.Text.Json;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection.Maintenance;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Agent.Tests.Protection;

/// <summary>
/// T-13 (logic level): the orchestrator is killed at every phase boundary and has to come out the same. Nothing survives in memory between
/// two steps: a brand-new orchestrator continues from the state file and the engine alone.
/// </summary>
public class MaintenanceResilienceTests
{
    private static string Str(JsonElement element, string name) => element.GetProperty(name).GetString()!;

    /// <summary>One step, then the agent is killed; when the device was told to restart it restarts (which kills the agent as well).</summary>
    private static async Task<int> DriveWithKillsAsync(MaintenanceHarness h, Func<int, Task>? afterStep = null)
    {
        int steps = 0;
        MaintenanceStep step;
        do
        {
            step = await h.StepAsync();
            steps++;
            if (afterStep is not null)
            {
                await afterStep(steps);
            }

            h.NewAgentProcess(); // killed
            if (step == MaintenanceStep.Blocked && h.Engine.RestartPending)
            {
                h.RestartDevice();
            }
        }
        while (step is not (MaintenanceStep.Finished or MaintenanceStep.Idle) && steps < 120);

        Assert.True(steps < 120, "the workflow did not settle");
        return steps;
    }

    [Fact]
    public async Task KillingTheAgentAfterEveryStep_ProducesTheSameCompletedRun_OnAFrozenDevice()
    {
        using var h = new MaintenanceHarness();
        string id = Envelopes.NewId();
        await h.StartAsync(MaintenanceHarness.Payload(id, tasks: [MaintenanceHarness.TaskSpec("install_msi", new { n = 1 }), MaintenanceHarness.TaskSpec("run_command", new { script = "x" })]));
        h.NewAgentProcess(); // killed right after the start, too

        int steps = await DriveWithKillsAsync(h);

        Assert.True(steps >= 5, "the run should take several steps");
        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("success", posted.Status);
        JsonElement result = JsonSerializer.SerializeToElement(posted.Result);
        Assert.Equal("completed", Str(result, "phase"));
        Assert.Equal("protected", result.GetProperty("protection").GetProperty("effective_state").GetString());
        Assert.Equal(new[] { "install_msi", "run_command" }, h.Tasks.Executed.Select(t => t.JobType).ToArray()); // each task ran exactly once
        Assert.Equal(2, h.Engine.Boots);
        Assert.Equal(RequestedMode.Frozen, h.Engine.RequestedMode);
        Assert.Null(h.Engine.Session);
        Assert.True(h.State!.ResultPosted);
    }

    [Fact]
    public async Task KillingTheAgentAfterEveryStep_ProducesTheSameCompletedRun_OnAThawedDevice()
    {
        using var h = new MaintenanceHarness(e =>
        {
            e.Engine.SessionThawed = true;
            e.Engine.RequestedMode = RequestedMode.Thawed;
            e.Engine.FilesCurrentExclusions = [];
        });
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        h.NewAgentProcess();

        await DriveWithKillsAsync(h);

        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("success", posted.Status);
        Assert.Single(h.Tasks.Executed);
        Assert.Equal(0, h.Engine.Boots);
        Assert.Equal(RequestedMode.Thawed, h.Engine.RequestedMode);
    }

    [Fact]
    public async Task KillingTheAgentAfterEveryStep_ProducesTheSameFailedRun_WhenATaskFails()
    {
        using var h = new MaintenanceHarness();
        h.Tasks.Handler = (type, payload, commandId, ct) => Task.FromResult<(string, int, object?)>(
            commandId.EndsWith(":task:0", StringComparison.Ordinal) ? ("failed", 1603, new { error = "fatal error during installation" }) : ("success", 0, new { message = "ok" }));
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), tasks: [MaintenanceHarness.TaskSpec("install_msi", new { n = 1 }), MaintenanceHarness.TaskSpec("install_msi", new { n = 2 })]));
        h.NewAgentProcess();

        await DriveWithKillsAsync(h);

        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("failed", posted.Status);
        JsonElement result = JsonSerializer.SerializeToElement(posted.Result);
        Assert.Equal("failed", Str(result, "phase"));
        Assert.Single(h.Tasks.Executed); // the second never ran, and the first was not repeated
        Assert.Equal("protected", result.GetProperty("protection").GetProperty("effective_state").GetString()); // the device was re-frozen anyway
    }

    [Fact]
    public async Task KillingTheAgentAfterEveryStep_StillTimesOutCorrectly_WhenTheDeadlinePasses()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), duration: 30));
        h.NewAgentProcess();

        // The device stays off past the deadline; the engine enforces it when the device starts again.
        h.Env.Clock.Advance(TimeSpan.FromMinutes(45));
        h.RestartDevice();
        await DriveWithKillsAsync(h);

        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("timed_out", Str(JsonSerializer.SerializeToElement(posted.Result), "phase"));
        Assert.Empty(h.Tasks.Executed);
        Assert.Equal(RequestedMode.Frozen, h.Engine.RequestedMode);
    }

    [Fact]
    public async Task ACrashRightAfterTheEngineEndedTheWindow_BeforeTheAnswerWasSaved_IsNotMistakenForAnExternalClose()
    {
        using var h = new MaintenanceHarness();
        string server = Envelopes.NewId();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), server));
        h.RestartDevice(); // into the thawed session
        await h.RunAsync(); // tasks ran, the window was ended, the re-freeze restart is pending
        MaintenanceState saved = h.State!;
        Assert.Equal(MaintenancePhases.Verifying, saved.Phase);

        // The crash: the engine did end the window and schedule the restart, but the agent never saved its answer.
        saved.Phase = MaintenancePhases.RefreezeRequested;
        saved.EngineEnded = false;
        saved.EndRequestedAt = null;
        saved.RestartScheduled = false;
        saved.RestartsScheduled = 1;
        h.Store.Save(saved);
        h.RestartDevice(); // the device restarted as the engine had scheduled

        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());

        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("success", posted.Status);
        JsonElement result = JsonSerializer.SerializeToElement(posted.Result);
        Assert.Equal("completed", Str(result, "phase"));
        Assert.Equal(2, result.GetProperty("restarts_scheduled").GetInt32());
        EndMaintenanceRequest[] ends = h.Engine.Requests.OfType<EndMaintenanceRequest>().ToArray();
        Assert.Equal(2, ends.Length); // asked twice ...
        Assert.All(ends, e => Assert.Equal($"{server}:end", e.CommandId)); // ... with the same id, so the engine answered the second from its record
        Assert.Equal(RequestedMode.Frozen, h.Engine.RequestedMode);
    }

    [Fact]
    public async Task AWindowThatTheDeadlineClosedBeforeTheEndWasSent_IsStillReportedAsTimedOut()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), duration: 30));
        h.RestartDevice();
        // The tasks finish, but the deadline passes before the agent can end the window: the engine already did.
        h.Tasks.Handler = (type, payload, commandId, ct) =>
        {
            h.Env.Clock.Advance(TimeSpan.FromMinutes(40));
            h.Engine.EnforceDeadlineIfPassed();
            return Task.FromResult<(string, int, object?)>(("success", 0, new { message = "ok" }));
        };

        await h.RunAsync();
        h.RestartDevice();
        await h.RunAsync();

        var posted = Assert.Single(h.Sink.Posted);
        JsonElement result = JsonSerializer.SerializeToElement(posted.Result);
        Assert.Equal("timed_out", Str(result, "phase"));
        Assert.Equal("failed", posted.Status);
        Assert.Equal("timeout", Str(result, "error_code"));
        // The deadline does not restart the machine by itself: the orchestrator scheduled the restart that protects the device again.
        Assert.Equal(1, h.Engine.CountCalls("schedule_restart"));
        Assert.Equal(2, result.GetProperty("restarts_scheduled").GetInt32());
        Assert.Equal("protected", result.GetProperty("protection").GetProperty("effective_state").GetString());
        Assert.Equal(RequestedMode.Frozen, h.Engine.RequestedMode);
    }

    [Fact]
    public async Task AWindowThatTheDeadlineClosed_OnADeviceThatCannotBeRestarted_SaysARestartIsRequired()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), duration: 30));
        h.RestartDevice();
        h.Tasks.Handler = (type, payload, commandId, ct) =>
        {
            h.Env.Clock.Advance(TimeSpan.FromMinutes(40));
            h.Engine.EnforceDeadlineIfPassed();
            h.Engine.RestartSchedulable = false; // the reboot loop guard refuses another restart
            return Task.FromResult<(string, int, object?)>(("success", 0, new { message = "ok" }));
        };

        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());

        var posted = Assert.Single(h.Sink.Posted);
        JsonElement result = JsonSerializer.SerializeToElement(posted.Result);
        Assert.Equal("timed_out", Str(result, "phase")); // still a timeout ...
        Assert.Equal("restart_required", Str(result, "error_code")); // ... that says what is left to do
        Assert.Contains("could not be scheduled", Str(result, "message"));
        Assert.True(result.GetProperty("protection").GetProperty("restart_required").GetBoolean());
    }

    // ----- a repeated start (the same command delivered again) -----

    [Fact]
    public async Task ARepeatedStart_WhileTheRunGoesOn_StartsNothingAndOpensNoSecondWindow()
    {
        using var h = new MaintenanceHarness();
        h.Env.Wts.Sessions.Add(FakeWts.ActiveUser(2));
        string id = Envelopes.NewId(), server = Envelopes.NewId(), jobRun = Envelopes.NewId();
        Dictionary<string, object?> payload = MaintenanceHarness.Payload(id, server);

        var first = await h.StartAsync(payload, jobRun);
        var sameRun = await h.StartAsync(payload, jobRun);
        var otherRun = await h.StartAsync(payload, Envelopes.NewId()); // the same server command, another job run id

        Assert.Equal(JobStatuses.Deferred, first.Status);
        Assert.Equal(JobStatuses.Deferred, sameRun.Status);
        Assert.Equal(JobStatuses.Deferred, otherRun.Status);
        Assert.Equal(1, h.Engine.CountCalls("begin_maintenance"));
        Assert.Single(h.Env.Wts.Messages); // the users were told once, by the first start
    }

    [Fact]
    public async Task ARepeatedStart_AfterTheRunFinished_AnswersWithTheRecordedOutcome_EvenAfterARestart()
    {
        using var h = new MaintenanceHarness();
        string id = Envelopes.NewId(), server = Envelopes.NewId(), jobRun = Envelopes.NewId();
        Dictionary<string, object?> payload = MaintenanceHarness.Payload(id, server);
        await h.StartAsync(payload, jobRun);
        h.RestartDevice();
        await h.RunAsync();
        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());
        h.NewAgentProcess(); // the agent restarts; only the state file remembers

        var again = await h.StartAsync(payload, jobRun);

        Assert.Equal("success", again.Status);
        JsonElement result = JsonSerializer.SerializeToElement(again.Result);
        Assert.True(result.GetProperty("replayed").GetBoolean());
        Assert.Equal("completed", Str(result, "phase"));
        Assert.Equal(id, Str(result, "maintenance_id"));
        Assert.Equal(1, h.Engine.CountCalls("begin_maintenance")); // no second window
        Assert.Single(h.Sink.Posted); // and nothing was posted by the orchestrator again (the job processor posts the returned outcome)
        Assert.Single(h.Tasks.Executed);
    }

    [Fact]
    public async Task ARepeatedStart_OfAFailedRun_AnswersFailed()
    {
        using var h = new MaintenanceHarness();
        h.Tasks.Handler = (_, _, _, _) => Task.FromResult<(string, int, object?)>(("failed", 1, new { error = "installer failed" }));
        Dictionary<string, object?> payload = MaintenanceHarness.Payload(Envelopes.NewId(), Envelopes.NewId());
        await h.StartAsync(payload);
        h.RestartDevice();
        await h.RunAsync();
        h.RestartDevice();
        await h.RunAsync();

        var again = await h.StartAsync(payload);

        Assert.Equal("failed", again.Status);
        Assert.Equal(1, again.ExitCode);
        JsonElement result = JsonSerializer.SerializeToElement(again.Result);
        Assert.True(result.GetProperty("replayed").GetBoolean());
        Assert.Equal("failed", Str(result, "phase"));
        Assert.Equal(1, h.Engine.CountCalls("begin_maintenance"));
    }

    [Fact]
    public async Task ADifferentCommand_AfterAFinishedRun_StartsANewOne()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), Envelopes.NewId()));
        h.RestartDevice();
        await h.RunAsync();
        h.RestartDevice();
        await h.RunAsync();

        var next = await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), Envelopes.NewId()));

        Assert.Equal(JobStatuses.Deferred, next.Status);
        Assert.Equal(2, h.Engine.CountCalls("begin_maintenance"));
        Assert.False(h.State!.ResultPosted);
    }

    // ----- the state store -----

    [Fact]
    public void TheStateDirectory_IsHardenedOnce_WhenItWorks_AndAgainWithEachSaveWhenItDoesNot_WithoutEverBreakingSaving()
    {
        string directory = Path.Combine(Path.GetTempPath(), "dms-state-tests", Guid.NewGuid().ToString("N"));
        try
        {
            var state = new MaintenanceState { MaintenanceId = Envelopes.NewId(), CommandId = Envelopes.NewId(), SignedCommand = JsonSerializer.SerializeToElement(new { }) };

            var working = new List<string>();
            var good = new MaintenanceStateStore(directory, working.Add);
            good.Save(state);
            good.Save(state);
            Assert.Equal([directory], working);

            string other = Path.Combine(Path.GetTempPath(), "dms-state-tests", Guid.NewGuid().ToString("N"));
            try
            {
                var failing = new List<string>();
                var store = new MaintenanceStateStore(other, path =>
                {
                    failing.Add(path);
                    throw new UnauthorizedAccessException("not allowed");
                });
                store.Save(state);
                state.Phase = MaintenancePhases.Executing;
                store.Save(state);

                Assert.Equal([other, other], failing); // tried again with the next save
                Assert.Equal(MaintenancePhases.Executing, store.Load()!.Phase);
            }
            finally
            {
                try
                {
                    Directory.Delete(other, recursive: true);
                }
                catch
                {
                    // Best effort.
                }
            }
        }
        finally
        {
            try
            {
                Directory.Delete(directory, recursive: true);
            }
            catch
            {
                // Best effort.
            }
        }
    }

    [Fact]
    public void ADamagedStateFile_IsSetAside_AndTreatedAsNoState()
    {
        string directory = Path.Combine(Path.GetTempPath(), "dms-state-tests", Guid.NewGuid().ToString("N"));
        try
        {
            Directory.CreateDirectory(directory);
            var store = new MaintenanceStateStore(directory);
            File.WriteAllText(store.FilePath, "{ \"phase\": ");

            Assert.Null(store.Load());
            Assert.Single(Directory.EnumerateFiles(directory, "active.damaged-*.json"));
            Assert.False(store.Exists);
        }
        finally
        {
            try
            {
                Directory.Delete(directory, recursive: true);
            }
            catch
            {
                // Best effort.
            }
        }
    }
}
