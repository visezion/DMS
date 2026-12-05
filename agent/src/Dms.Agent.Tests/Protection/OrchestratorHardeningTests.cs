using System.Diagnostics;
using System.Net;
using System.Text.Json;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Maintenance;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Dms.Freeze.Client;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Xunit;
using ProcessRunner = Dms.Agent.Core.Jobs.Handlers.ProcessRunner;

namespace Dms.Agent.Tests.Protection;

/// <summary>
/// The maintenance workflow under the conditions the independent review raised: a task that runs for an hour, a call to the engine that
/// times out after the engine did the work, a server that refuses a result for good, a restart that is refused and asked for again, and a
/// persisted command that is changed between two steps.
/// </summary>
public class OrchestratorHardeningTests
{
    private static JsonElement Json(object? value) => JsonSerializer.SerializeToElement(value);

    private static string Str(JsonElement element, string name) => element.GetProperty(name).GetString()!;

    private static MaintenanceOptions Options(TimeSpan? startGate = null, TimeSpan? cancelGate = null) => new()
    {
        AutoRun = false,
        FreeDiskBytes = () => 100L * 1024 * 1024 * 1024,
        StartGateWait = startGate ?? TimeSpan.FromMinutes(5), // a long wait would show itself as a hang
        CancelGateWait = cancelGate ?? TimeSpan.FromMilliseconds(200),
    };

    private static MaintenanceHarness ThawedHarness(MaintenanceOptions? options = null) => new(
        e =>
        {
            e.Engine.SessionThawed = true;
            e.Engine.RequestedMode = RequestedMode.Thawed;
            e.Engine.FilesCurrentExclusions = [];
        },
        options);

    private static (CommandEnvelopeVerifier Verifier, TestSigner Signer) SignedSetup()
    {
        var signer = new TestSigner();
        var verifier = new CommandEnvelopeVerifier(new ReplayProtector());
        verifier.UpdateKeys([signer.KeysetKey]);
        return (verifier, signer);
    }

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

    /// <summary>A run that fails before any task was executed still has a thawed device to return: it ends the window with a restart.</summary>
    private static async Task FinishAfterTheReFreezeAsync(MaintenanceHarness h)
    {
        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync());
        Assert.True(h.Engine.RestartPending, "the device should be waiting for the restart that protects it again");
        Assert.Empty(h.Sink.Posted);
        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());
    }

    // ---------------------------------------------------------------------------------------------------------------
    // A step that takes long never holds up the check-in loop
    // ---------------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task ARepeatedDelivery_AndAnotherRequest_WhileATaskRuns_AreAnsweredAtOnce()
    {
        using var h = new MaintenanceHarness(options: Options());
        string id = Envelopes.NewId(), serverCommand = Envelopes.NewId(), jobRun = Envelopes.NewId();
        await h.StartAsync(MaintenanceHarness.Payload(id, serverCommand), jobRun);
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

        // The server delivers the same command again: answered from the persisted state, without waiting for the task.
        var repeated = await h.StartAsync(MaintenanceHarness.Payload(id, serverCommand), jobRun).WaitAsync(TimeSpan.FromSeconds(10));
        Assert.Equal(JobStatuses.Deferred, repeated.Status);

        // A second maintenance request is refused at once, too, and no second window is opened.
        var other = await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId())).WaitAsync(TimeSpan.FromSeconds(10));
        Assert.Equal("failed", other.Status);
        Assert.Equal("maintenance_active", Str(Json(other.Result), "error_code"));
        Assert.Single(h.Engine.Requests.OfType<BeginMaintenanceRequest>());

        await h.Orchestrator.CancelAsync(id, CancellationToken.None).WaitAsync(TimeSpan.FromSeconds(10));
        Assert.Equal(MaintenanceStep.Blocked, await running.WaitAsync(TimeSpan.FromSeconds(10)));
        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());
        Assert.Equal("cancelled", Str(Json(Assert.Single(h.Sink.Posted).Result), "phase"));
    }

    [Fact]
    public async Task Cancelling_NeverWaitsForAStepThatIgnoresIt_AndTheStepFinishesTheCancellationLater()
    {
        using var h = new MaintenanceHarness(options: Options(cancelGate: TimeSpan.FromMilliseconds(150)));
        string id = Envelopes.NewId();
        await h.StartAsync(MaintenanceHarness.Payload(id));
        h.RestartDevice();
        var started = new TaskCompletionSource();
        var release = new TaskCompletionSource();
        h.Tasks.Handler = async (type, payload, commandId, ct) =>
        {
            started.TrySetResult();
            await release.Task; // does not look at its token
            return ("success", 0, new { message = "finished anyway" });
        };
        Task<MaintenanceStep> running = Task.Run(() => h.RunAsync());
        await started.Task.WaitAsync(TimeSpan.FromSeconds(10));

        MaintenanceState? state = await h.Orchestrator.CancelAsync(id, CancellationToken.None).WaitAsync(TimeSpan.FromSeconds(10));

        Assert.NotNull(state);
        Assert.True(state.CancelRequested);
        Assert.False(state.ResultPosted);
        Assert.False(running.IsCompleted); // the step is still going

        release.SetResult();
        Assert.Equal(MaintenanceStep.Blocked, await running.WaitAsync(TimeSpan.FromSeconds(10))); // it ends the window and waits for the restart
        Assert.Equal("cancelled", Assert.Single(h.Engine.Requests.OfType<EndMaintenanceRequest>()).Outcome);
        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());
        Assert.Equal("cancelled", Str(Json(Assert.Single(h.Sink.Posted).Result), "phase"));
    }

    [Fact]
    public async Task AStartThatFindsTheWorkflowBusyWithoutARun_IsRefusedAfterTheShortWait()
    {
        using var entered = new ManualResetEventSlim(false);
        using var release = new ManualResetEventSlim(false);
        int checks = 0;
        var options = new MaintenanceOptions
        {
            AutoRun = false,
            StartGateWait = TimeSpan.FromMilliseconds(150),
            FreeDiskBytes = () =>
            {
                if (Interlocked.Increment(ref checks) == 1)
                {
                    entered.Set();
                    release.Wait(TimeSpan.FromSeconds(30)); // the first start is slow in its preflight: it holds the workflow, and nothing is persisted yet
                }

                return 100L * 1024 * 1024 * 1024;
            },
        };
        using var h = new MaintenanceHarness(options: options);

        Task<(string Status, int ExitCode, object? Result)> first = Task.Run(() => h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId())));
        Assert.True(entered.Wait(TimeSpan.FromSeconds(10)));

        var second = await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId())).WaitAsync(TimeSpan.FromSeconds(10));

        Assert.Equal("failed", second.Status);
        Assert.Equal("maintenance_active", Str(Json(second.Result), "error_code"));
        Assert.Contains("busy", Str(Json(second.Result), "message"));
        release.Set();
        Assert.Equal(JobStatuses.Deferred, (await first.WaitAsync(TimeSpan.FromSeconds(10))).Status); // the first start was not disturbed
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Opening the window: a call that the engine may or may not have carried out
    // ---------------------------------------------------------------------------------------------------------------

    [Theory]
    [InlineData("timeout", true)]
    [InlineData("protocol", true)]
    [InlineData("connection-lost", true)]
    [InlineData("service-not-running", false)]
    [InlineData("refused", false)]
    public async Task AnUnconfirmedOpening_KeepsTheRun_ButAnAnswerOfNo_DoesNot(string failure, bool kept)
    {
        using var h = new MaintenanceHarness();
        h.Engine.Fail("begin_maintenance", failure switch
        {
            "timeout" => new FreezeTimeoutException("The call timed out."),
            "protocol" => new FreezeProtocolException("Garbled answer."),
            "connection-lost" => new FreezeEngineUnavailableException("The connection was lost."),
            "service-not-running" => new FreezeEngineUnavailableException("The engine is not running.", serviceNotRunning: true),
            _ => new FreezeApiException("state_conflict", "Not now."),
        });

        var start = await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));

        if (kept)
        {
            Assert.Equal(JobStatuses.Deferred, start.Status);
            Assert.True(h.State!.StartAmbiguous);
            Assert.Equal(MaintenancePhases.Preflight, h.State.Phase);
        }
        else
        {
            Assert.Equal("failed", start.Status);
            Assert.False(h.Store.Exists); // nothing is kept for a window that was refused
        }
    }

    [Fact]
    public async Task AnEngineThatDidTheWorkButTimedOut_IsAdoptedFromItsOwnReport_AndTheRunCompletes()
    {
        using var h = new MaintenanceHarness();
        h.Engine.CommitThenFail["begin_maintenance"] = new FreezeTimeoutException("The call timed out.");
        string id = Envelopes.NewId();

        var start = await h.StartAsync(MaintenanceHarness.Payload(id));

        Assert.Equal(JobStatuses.Deferred, start.Status);
        Assert.NotNull(h.Engine.Session); // the engine did open the window ...
        Assert.True(h.Engine.RestartPending); // ... and queued the restart into the thawed session
        Assert.Equal(MaintenancePhases.Preflight, h.State!.Phase);
        Assert.Empty(h.Tasks.Executed); // nothing runs in the protected session

        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync()); // adopted, thawed, tasks run, re-freeze requested
        Assert.Single(h.Tasks.Executed);
        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());

        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("success", posted.Status);
        JsonElement result = Json(posted.Result);
        Assert.Equal("completed", Str(result, "phase"));
        Assert.Equal(2, result.GetProperty("restarts_scheduled").GetInt32());
        Assert.Equal(1, h.Engine.CountCalls("begin_maintenance")); // the window was never opened twice
    }

    [Fact]
    public async Task AnEngineThatNeverOpenedTheWindow_IsBelievedOnlyAfterTheGracePeriod()
    {
        using var h = new MaintenanceHarness();
        h.Engine.Fail("begin_maintenance", new FreezeTimeoutException("The call timed out.")); // nothing was committed
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));

        Assert.Equal(MaintenanceStep.Blocked, await h.StepAsync()); // the engine may still be committing: no verdict yet
        Assert.Empty(h.Sink.Posted);

        h.Env.Clock.Advance(TimeSpan.FromSeconds(91));
        Assert.Equal(MaintenanceStep.Finished, await h.StepAsync());

        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("failed", posted.Status);
        JsonElement result = Json(posted.Result);
        Assert.Equal("internal_error", Str(result, "error_code"));
        Assert.Contains("did not confirm", Str(result, "message"));
        Assert.Null(h.Engine.Session);
        Assert.Empty(h.Tasks.Executed);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // The final result
    // ---------------------------------------------------------------------------------------------------------------

    [Theory]
    [InlineData(HttpStatusCode.BadRequest)]
    [InlineData(HttpStatusCode.NotFound)]
    [InlineData(HttpStatusCode.Conflict)]
    [InlineData(HttpStatusCode.Gone)]
    [InlineData(HttpStatusCode.UnprocessableEntity)]
    public async Task AResultThatTheServerRefusesForGood_IsDroppedAndDoesNotBlockTheNextWindow(HttpStatusCode status)
    {
        using MaintenanceHarness h = ThawedHarness();
        h.Sink.Failure = new HttpRequestException("refused", null, status);
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));

        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());

        Assert.Equal(1, h.Sink.Attempts); // not tried again for ever
        Assert.Empty(h.Sink.Posted);
        Assert.True(h.State!.ResultPosted);
        Assert.True(h.State.ResultUndeliverable);
        h.Sink.Failure = null;
        var next = await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        Assert.Equal(JobStatuses.Deferred, next.Status); // the old record is no obstacle
    }

    [Theory]
    [InlineData(HttpStatusCode.InternalServerError)]
    [InlineData(HttpStatusCode.ServiceUnavailable)]
    [InlineData(HttpStatusCode.Unauthorized)]
    [InlineData(HttpStatusCode.TooManyRequests)]
    public async Task AResultThatTheServerCouldNotTakeRightNow_IsRetried(HttpStatusCode status)
    {
        using MaintenanceHarness h = ThawedHarness();
        h.Sink.Failure = new HttpRequestException("try later", null, status);
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));

        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync());

        Assert.False(h.State!.ResultPosted);
        Assert.False(h.State.ResultUndeliverable);
        h.Sink.Failure = null;
        Assert.Equal(MaintenanceStep.Finished, await h.StepAsync());
        Assert.Single(h.Sink.Posted);
    }

    [Fact]
    public async Task AResultThatCouldNotBeDeliveredForADay_IsDropped()
    {
        using MaintenanceHarness h = ThawedHarness();
        h.Sink.FailNext = 1000; // the network stays down
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync());

        h.Env.Clock.Advance(TimeSpan.FromHours(23));
        Assert.Equal(MaintenanceStep.Blocked, await h.StepAsync());
        Assert.False(h.State!.ResultPosted);

        h.Env.Clock.Advance(TimeSpan.FromHours(2)); // 25 hours after the run ended
        Assert.Equal(MaintenanceStep.Finished, await h.StepAsync());

        Assert.True(h.State.ResultPosted);
        Assert.True(h.State.ResultUndeliverable);
        Assert.Empty(h.Sink.Posted);
    }

    [Fact]
    public async Task TheOutputOfTheTasks_IsPostedWithTheResult_ButNotKeptOnDisk()
    {
        using MaintenanceHarness h = ThawedHarness();
        h.Tasks.Handler = (type, payload, commandId, ct) =>
            Task.FromResult<(string, int, object?)>(("success", 0, new { message = "installed ok", StdOut = "some installer output" }));
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));

        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());

        JsonElement task = Json(Assert.Single(h.Sink.Posted).Result).GetProperty("tasks")[0];
        Assert.Equal("installed ok", task.GetProperty("output").GetProperty("message").GetString());
        Assert.Equal("some installer output", task.GetProperty("output").GetProperty("stdout").GetString());
        Assert.All(h.State!.Tasks, t => Assert.Null(t.Output));
        Assert.DoesNotContain("installed ok", File.ReadAllText(h.Store.FilePath));
        Assert.DoesNotContain("some installer output", File.ReadAllText(h.Store.FilePath));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Returning the device to its protection
    // ---------------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task ARefusedReFreezeRestart_IsAskedForAgainWhileVerifying_WhenTheReasonIsGone()
    {
        using var h = new MaintenanceHarness();
        string id = Envelopes.NewId(), serverCommand = Envelopes.NewId();
        await h.StartAsync(MaintenanceHarness.Payload(id, serverCommand));
        h.RestartDevice();
        h.Engine.RestartSchedulable = false; // the reboot-loop guard refuses the restart that ends the window
        for (int i = 0; i < 10 && h.State!.Phase != MaintenancePhases.Verifying; i++)
        {
            await h.StepAsync();
        }

        Assert.Equal(MaintenancePhases.Verifying, h.State!.Phase);
        Assert.False(h.State.RestartScheduled);
        Assert.Equal("restart_loop_guard", h.State.RestartProblem);
        Assert.False(h.Engine.RestartPending);

        h.Engine.RestartSchedulable = true; // the reason is gone
        Assert.Equal(MaintenanceStep.Blocked, await h.RunAsync()); // now it waits for the restart

        Assert.True(h.State.RestartScheduled);
        Assert.True(h.Engine.RestartPending);
        ScheduleRestartRequest retry = Assert.Single(h.Engine.Requests.OfType<ScheduleRestartRequest>());
        Assert.Equal($"{serverCommand}:verify-restart", retry.CommandId);
        Assert.Equal(RestartWhen.Now, retry.When);

        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());
        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("success", posted.Status);
        Assert.Equal(2, Json(posted.Result).GetProperty("restarts_scheduled").GetInt32());
    }

    [Fact]
    public async Task ACancellationThatArrivesAfterTheThawRestartHappened_StillReFreezesTheDevice()
    {
        using var h = new MaintenanceHarness(options: Options());
        string id = Envelopes.NewId();
        await h.StartAsync(MaintenanceHarness.Payload(id));
        h.RestartDevice(); // the thaw restart has happened; the agent has not looked at the device yet
        Assert.True(h.Engine.SessionThawed);

        MaintenanceState? state = await h.Orchestrator.CancelAsync(id, CancellationToken.None);

        Assert.NotNull(state);
        Assert.Empty(h.Tasks.Executed); // nothing was run
        EndMaintenanceRequest end = Assert.Single(h.Engine.Requests.OfType<EndMaintenanceRequest>());
        Assert.Equal("cancelled", end.Outcome);
        Assert.Equal(RestartWhen.Now, end.Restart!.When); // a device that is thawed is restarted to be protected again
        Assert.True(h.Engine.RestartPending);

        h.RestartDevice();
        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());
        JsonElement result = Json(Assert.Single(h.Sink.Posted).Result);
        Assert.Equal("cancelled", Str(result, "phase"));
        Assert.Equal("protected", result.GetProperty("protection").GetProperty("effective_state").GetString());
    }

    [Fact]
    public async Task ResumeIfPending_WithAStateFileThatIsBusy_NeitherThrowsNorStartsTheLoop_AndTriesAgainAtTheNextCheckin()
    {
        var options = new MaintenanceOptions { AutoRun = true, PollInterval = TimeSpan.FromMilliseconds(1), FreeDiskBytes = () => long.MaxValue };
        using var h = new MaintenanceHarness(options: options);
        h.Store.Save(new MaintenanceState
        {
            MaintenanceId = Envelopes.NewId(),
            CommandId = Envelopes.NewId(),
            SignedCommand = JsonSerializer.SerializeToElement(new { }),
            CreatedAt = h.Env.Clock.Now,
        });
        using var lifetime = new CancellationTokenSource();

        using (new FileStream(h.Store.FilePath, FileMode.Open, FileAccess.Read, FileShare.None)) // a scanner has the file open
        {
            h.Orchestrator.ResumeIfPending(lifetime.Token); // must not throw: the check-in cycle that calls it goes on
            Assert.Null(h.Orchestrator.RunningLoop);
            Assert.Contains("could not be read", h.Env.Log.Text);
        }

        h.Orchestrator.ResumeIfPending(lifetime.Token); // the file is free again
        Assert.NotNull(h.Orchestrator.RunningLoop);
        await h.Orchestrator.RunningLoop!.WaitAsync(TimeSpan.FromSeconds(20));
        Assert.Single(h.Sink.Posted); // the run whose window was never opened is reported
    }

    // ---------------------------------------------------------------------------------------------------------------
    // What runs as SYSTEM is what the server signed
    // ---------------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task ACommandThatIsChangedBetweenTwoSteps_IsCheckedAgain_BecauseTheCheckIsOfTheContentNotOfTheRun()
    {
        using MaintenanceHarness h = ThawedHarness(); // no restart to hide behind: the whole run happens in this process
        (CommandEnvelopeVerifier verifier, TestSigner signer) = SignedSetup();
        int verifications = 0;
        h.Verify = command =>
        {
            verifications++;
            return Task.FromResult(Verifies(verifier, command));
        };
        SignedCommandDto signed = signer.Sign(Envelopes.Make("protection_maintenance", MaintenanceHarness.Payload(Envelopes.NewId(), tasks: [MaintenanceHarness.TaskSpec("run_command", new { script = "echo harmless" })])));
        await h.Orchestrator.StartAsync(signed, CancellationToken.None);
        Assert.Equal(0, verifications); // the job processor verified the delivery itself

        string text = File.ReadAllText(h.Store.FilePath);
        Assert.Contains("echo harmless", text);
        File.WriteAllText(h.Store.FilePath, text.Replace("echo harmless", "net user attacker P@ss /add")); // a local user edits the task

        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());

        Assert.Equal(1, verifications);
        Assert.Empty(h.Tasks.Executed);
        var posted = Assert.Single(h.Sink.Posted);
        Assert.Equal("failed", posted.Status);
        Assert.Equal("unauthorized", Str(Json(posted.Result), "error_code"));
    }

    [Fact]
    public async Task ACommandThatIsNotChanged_IsNotCheckedAgainWithinTheProcess()
    {
        using MaintenanceHarness h = ThawedHarness();
        (CommandEnvelopeVerifier verifier, TestSigner signer) = SignedSetup();
        int verifications = 0;
        h.Verify = command =>
        {
            verifications++;
            return Task.FromResult(Verifies(verifier, command));
        };
        SignedCommandDto signed = signer.Sign(Envelopes.Make("protection_maintenance", MaintenanceHarness.Payload(Envelopes.NewId(), tasks: [MaintenanceHarness.TaskSpec("run_command", new { script = "echo harmless" })])));
        await h.Orchestrator.StartAsync(signed, CancellationToken.None);

        Assert.Equal(MaintenanceStep.Finished, await h.RunAsync());

        Assert.Equal(0, verifications); // what is on disk is what the first delivery had verified
        Assert.Equal("echo harmless", Assert.Single(h.Tasks.Executed).Payload["script"]?.ToString());
    }

    [Fact]
    public async Task AnotherValidlySignedCommand_InThePlaceOfTheRecordedOne_IsNotRun_BecauseItsMaintenanceIdIsNotTheRuns()
    {
        using var h = new MaintenanceHarness();
        (CommandEnvelopeVerifier verifier, TestSigner signer) = SignedSetup();
        h.Verify = command => Task.FromResult(Verifies(verifier, command));
        SignedCommandDto recorded = signer.Sign(Envelopes.Make("protection_maintenance", MaintenanceHarness.Payload(Envelopes.NewId(), tasks: [MaintenanceHarness.TaskSpec("install_msi", new { package_id = "recorded" })])));
        SignedCommandDto other = signer.Sign(Envelopes.Make("protection_maintenance", MaintenanceHarness.Payload(Envelopes.NewId(), tasks: [MaintenanceHarness.TaskSpec("install_msi", new { package_id = "other" })])));
        await h.Orchestrator.StartAsync(recorded, CancellationToken.None);
        MaintenanceState state = h.State!;
        state.SignedCommand = JsonSerializer.SerializeToElement(other); // genuine signature, same shape, but not this run's command
        h.Store.Save(state);
        h.RestartDevice();

        await FinishAfterTheReFreezeAsync(h);

        Assert.Empty(h.Tasks.Executed);
        JsonElement result = Json(Assert.Single(h.Sink.Posted).Result);
        Assert.Equal("unauthorized", Str(result, "error_code"));
        Assert.Contains("maintenance id", Str(result, "message"));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // A task that is running when the window closes or is cancelled is ended; a service that stops leaves it alone
    // ---------------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task ACancellation_CancelsTheKillTokenOfTheRunningTask()
    {
        using var h = new MaintenanceHarness(options: Options());
        string id = Envelopes.NewId();
        await h.StartAsync(MaintenanceHarness.Payload(id));
        h.RestartDevice();
        CancellationToken kill = default;
        var started = new TaskCompletionSource();
        h.Tasks.Handler = async (type, payload, commandId, ct) =>
        {
            kill = ProcessRunner.KillOnCancel.Value;
            started.TrySetResult();
            await Task.Delay(Timeout.Infinite, ct);
            return ("success", 0, null);
        };
        Task<MaintenanceStep> running = Task.Run(() => h.RunAsync());
        await started.Task.WaitAsync(TimeSpan.FromSeconds(10));
        Assert.True(kill.CanBeCanceled);
        Assert.False(kill.IsCancellationRequested);

        await h.Orchestrator.CancelAsync(id, CancellationToken.None).WaitAsync(TimeSpan.FromSeconds(10));

        Assert.True(kill.IsCancellationRequested);
        await running.WaitAsync(TimeSpan.FromSeconds(10));
    }

    [Fact]
    public async Task TheDeadline_CancelsTheKillTokenOfTheRunningTask()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), duration: 1));
        h.RestartDevice();
        MaintenanceState persisted = h.State!;
        persisted.DeadlineAt = h.Env.Clock.Now.AddMilliseconds(150); // shortens the real-time wait of this test (the clock itself does not move)
        h.Store.Save(persisted);
        CancellationToken kill = default;
        h.Tasks.Handler = async (type, payload, commandId, ct) =>
        {
            kill = ProcessRunner.KillOnCancel.Value;
            await Task.Delay(Timeout.Infinite, ct);
            return ("success", 0, null);
        };

        await h.RunAsync().WaitAsync(TimeSpan.FromSeconds(15));

        Assert.True(kill.CanBeCanceled);
        Assert.True(kill.IsCancellationRequested);
        Assert.Contains("deadline", Assert.Single(h.State!.Tasks).Error);
    }

    [Fact]
    public async Task AServiceThatIsStopping_LeavesTheKillTokenAlone_SoAnInstallerThatIsRunningIsNotEnded()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        h.RestartDevice();
        using var serviceStopping = new CancellationTokenSource();
        CancellationToken kill = default;
        h.Tasks.Handler = (type, payload, commandId, ct) =>
        {
            kill = ProcessRunner.KillOnCancel.Value;
            serviceStopping.Cancel(); // the service is stopped in the middle of the task
            throw new OperationCanceledException(serviceStopping.Token);
        };
        await h.Orchestrator.StepAsync(serviceStopping.Token); // thaw_requested -> thawed_verified

        await Assert.ThrowsAnyAsync<OperationCanceledException>(() => h.Orchestrator.StepAsync(serviceStopping.Token));

        Assert.True(kill.CanBeCanceled);
        Assert.False(kill.IsCancellationRequested);
        Assert.Equal(MaintenanceTaskStatus.Running, h.State!.Tasks[0].Status); // the outcome is unknown, as before
    }

    [Fact]
    public async Task TheKillToken_EndsARealProcessTree()
    {
        using var kill = new CancellationTokenSource();
        ProcessRunner.KillOnCancel.Value = kill.Token;
        try
        {
            Task<(int ExitCode, string StdOut, string StdErr)> run = ProcessRunner.RunAsync("cmd.exe", "/c ping -n 60 127.0.0.1 >nul", CancellationToken.None);
            await Task.Delay(700);
            Assert.False(run.IsCompleted, "the process should still be running");

            kill.Cancel();
            var result = await run.WaitAsync(TimeSpan.FromSeconds(30));

            Assert.NotEqual(0, result.ExitCode);
        }
        finally
        {
            ProcessRunner.KillOnCancel.Value = default;
        }
    }

    [Fact]
    public async Task WithoutAKillToken_ARealProcessRunsToItsEnd()
    {
        ProcessRunner.KillOnCancel.Value = default;

        var result = await ProcessRunner.RunAsync("cmd.exe", "/c echo done", CancellationToken.None);

        Assert.Equal(0, result.ExitCode);
        Assert.Contains("done", result.StdOut);
    }
}

/// <summary>Software jobs and the tasks of a maintenance window run one at a time on a device.</summary>
public class SoftwareGateTests
{
    private sealed class BlockingHandler(string jobType) : IJobHandler
    {
        public TaskCompletionSource Entered { get; } = new();

        public TaskCompletionSource Release { get; } = new();

        public string JobType => jobType;

        public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
        {
            Entered.TrySetResult();
            await Release.Task.WaitAsync(cancellationToken);
            return ("success", 0, new { message = "done" });
        }
    }

    private static JobProcessor Processor(TestEnv env, FakeJobApi api, params IJobHandler[] handlers) => new(api, new JobProcessorOptions
    {
        Runtime = env.Runtime,
        Handlers = handlers,
        SignatureBypassActive = () => false,
        Maintenance = new MaintenanceOptions { AutoRun = false, FreeDiskBytes = () => long.MaxValue },
    });

    [Fact]
    public async Task ASoftwareJobThatArrivesWhileAnotherRuns_IsAnsweredWithATransientFailure_AndOtherJobsAreNotAffected()
    {
        using var env = new TestEnv();
        var api = new FakeJobApi();
        var blocker = new BlockingHandler("install_msi");
        var second = new StubJobHandler("run_command", _ => ("success", 0, new { message = "ran" }));
        JobProcessor processor = Processor(env, api, blocker, second);

        Task first = processor.ExecuteVerifiedAsync(Envelopes.Signed("install_msi", new { }), CancellationToken.None);
        await blocker.Entered.Task.WaitAsync(TimeSpan.FromSeconds(10));

        // Another gated job: the server is told to retry it later; the handler never ran.
        string busyRun = Envelopes.NewId();
        await processor.ExecuteVerifiedAsync(Envelopes.Signed("run_command", new { script = "echo" }, busyRun), CancellationToken.None);
        var busy = Assert.Single(api.Results);
        Assert.Equal(busyRun, busy.JobRunId);
        Assert.Equal("failed", busy.Status);
        Assert.Equal(ErrorCodes.Transient, api.ResultJson().GetProperty("error").GetString());
        Assert.Equal(0, second.Executions);

        // A job that is not software is not held back.
        await processor.ExecuteVerifiedAsync(Envelopes.Signed("protection_status", new { }), CancellationToken.None);
        Assert.Equal(2, api.Results.Count);
        Assert.Equal("success", api.Results[1].Status);

        blocker.Release.SetResult();
        await first.WaitAsync(TimeSpan.FromSeconds(10));
        Assert.Equal(3, api.Results.Count);
        Assert.Equal("success", api.Results[2].Status);

        // The gate is free again.
        await processor.ExecuteVerifiedAsync(Envelopes.Signed("run_command", new { script = "echo" }), CancellationToken.None);
        Assert.Equal(1, second.Executions);
    }

    [Fact]
    public async Task ATaskOfAMaintenanceWindow_WaitsForARunningSoftwareJob_InsteadOfRunningBesideIt()
    {
        using var env = new TestEnv(e =>
        {
            e.Engine.SessionThawed = true;
            e.Engine.RequestedMode = RequestedMode.Thawed;
            e.Engine.FilesCurrentExclusions = [];
        });
        var api = new FakeJobApi();
        var blocker = new BlockingHandler("run_command");
        var installer = new StubJobHandler("install_msi", _ => ("success", 0, new { message = "installed" }));
        JobProcessor processor = Processor(env, api, blocker, installer);
        Task first = processor.ExecuteVerifiedAsync(Envelopes.Signed("run_command", new { script = "echo" }), CancellationToken.None);
        await blocker.Entered.Task.WaitAsync(TimeSpan.FromSeconds(10));
        await processor.ExecuteVerifiedAsync(
            Envelopes.Signed("protection_maintenance", MaintenanceHarness.Payload(Envelopes.NewId(), tasks: [MaintenanceHarness.TaskSpec("install_msi", new { package_id = "p" })])),
            CancellationToken.None);

        Task<MaintenanceStep> stepping = Task.Run(() => processor.Maintenance.StepAsync(CancellationToken.None));
        await Task.Delay(400);

        Assert.False(stepping.IsCompleted); // the task is waiting for the gate ...
        Assert.Equal(0, installer.Executions); // ... and did not run beside the other job
        blocker.Release.SetResult();
        await first.WaitAsync(TimeSpan.FromSeconds(10));
        await stepping.WaitAsync(TimeSpan.FromSeconds(10));
        Assert.Equal(1, installer.Executions);
    }
}

/// <summary>A persisted command is only run on the device it was signed for.</summary>
public class PersistedCommandDeviceTests
{
    [Theory]
    [InlineData(true)]
    [InlineData(false)]
    public async Task APersistedCommand_SignedForAnotherDevice_IsNotRunAfterARestart(bool signedForThisDevice)
    {
        using var env = new TestEnv();
        string thisDevice = Envelopes.NewId();
        var api = new FakeJobApi { CurrentDeviceId = thisDevice };
        var signer = new TestSigner();
        api.Keys.Add(signer.KeysetKey);
        var installer = new StubJobHandler("install_msi", _ => ("success", 0, new { message = "installed" }));
        JobProcessor NewAgentProcess() => new(api, new JobProcessorOptions
        {
            Runtime = env.Runtime,
            Handlers = [installer],
            SignatureBypassActive = () => false,
            Maintenance = new MaintenanceOptions { AutoRun = false, FreeDiskBytes = () => long.MaxValue },
        });
        JobProcessor processor = NewAgentProcess();
        CommandEnvelopeDto template = Envelopes.Make("protection_maintenance", MaintenanceHarness.Payload(Envelopes.NewId()));
        SignedCommandDto command = signer.Sign(new CommandEnvelopeDto
        {
            Schema = template.Schema,
            CommandId = template.CommandId,
            DeviceId = signedForThisDevice ? thisDevice : Envelopes.NewId(),
            Sequence = 1,
            Nonce = template.Nonce,
            IssuedAt = DateTimeOffset.UtcNow,
            ExpiresAt = DateTimeOffset.UtcNow.AddMinutes(15),
            Type = template.Type,
            Payload = template.Payload,
            PayloadSha256 = template.PayloadSha256,
        });

        // A crafted state file is the only way a command for another device gets here (the job processor refuses it at the door).
        await processor.ExecuteVerifiedAsync(command, CancellationToken.None);
        env.Engine.Reboot();
        processor = NewAgentProcess(); // the device restarted: nothing is remembered in memory, so the persisted command is verified again
        await DriveAsync(processor);
        env.Engine.Reboot();
        processor = NewAgentProcess();
        await DriveAsync(processor);

        var posted = Assert.Single(api.Results);
        if (signedForThisDevice)
        {
            Assert.Equal("success", posted.Status);
            Assert.Equal(1, installer.Executions);
        }
        else
        {
            Assert.Equal("failed", posted.Status);
            Assert.Equal("unauthorized", api.ResultJson().GetProperty("error_code").GetString());
            Assert.Equal(0, installer.Executions);
        }
    }

    private static async Task DriveAsync(JobProcessor processor)
    {
        MaintenanceStep step;
        int guard = 0;
        do
        {
            step = await processor.Maintenance.StepAsync(CancellationToken.None);
        }
        while (step == MaintenanceStep.Progress && ++guard < 60);
    }
}
