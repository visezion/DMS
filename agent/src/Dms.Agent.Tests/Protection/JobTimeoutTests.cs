using System.Text.Json;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection.Maintenance;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Xunit;

namespace Dms.Agent.Tests.Protection;

/// <summary>
/// Lab bug: an <c>identity_logon_status</c> job that never returned stopped the whole job pipeline (and the check-in loop with it): the server kept
/// re-dispatching it and every command behind it waited. A job now has a time limit, fails with E_JOB_TIMEOUT, and the next command runs.
/// </summary>
public sealed class JobTimeoutTests : IDisposable
{
    private readonly TestEnv _env = new();
    private readonly FakeJobApi _api = new();
    private readonly TestSigner _signer = new();
    private readonly string _deviceId = Guid.NewGuid().ToString();
    private long _sequence = 5000;

    public JobTimeoutTests()
    {
        _api.Keys.Add(_signer.KeysetKey);
        _api.CurrentDeviceId = _deviceId;
    }

    public void Dispose() => _env.Dispose();

    private sealed class HangingHandler(string jobType, bool ignoreToken) : IJobHandler
    {
        public string JobType => jobType;

        public volatile bool TokenCancelled;

        public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
        {
            if (ignoreToken)
            {
                Thread.Sleep(Timeout.Infinite); // a blocking call that neither returns nor looks at the token, and blocks the calling thread
            }

            try
            {
                await Task.Delay(Timeout.Infinite, cancellationToken);
            }
            catch (OperationCanceledException)
            {
                TokenCancelled = true;
                throw;
            }

            return ("success", 0, null);
        }
    }

    private JobProcessor NewProcessor(params IJobHandler[] handlers) => new(_api, new JobProcessorOptions
    {
        Runtime = _env.CreateRuntime(),
        Handlers = handlers,
        SignatureBypassActive = () => false,
        Maintenance = new MaintenanceOptions { AutoRun = false },
        // Only the jobs meant to time out get the short limit: a quick job on a slow CI runner can take longer than 300 ms.
        JobTimeout = type => type == "quick_job" ? TimeSpan.FromSeconds(30) : TimeSpan.FromMilliseconds(300),
    });

    private SignedCommandDto Signed(string type, long? sequence = null)
    {
        CommandEnvelopeDto template = Envelopes.Make(type, new { });
        return _signer.Sign(new CommandEnvelopeDto
        {
            Schema = template.Schema,
            CommandId = template.CommandId,
            DeviceId = _deviceId,
            Sequence = sequence ?? ++_sequence,
            Nonce = template.Nonce,
            IssuedAt = DateTimeOffset.UtcNow,
            ExpiresAt = DateTimeOffset.UtcNow.AddMinutes(15),
            Type = type,
            Payload = template.Payload,
            PayloadSha256 = template.PayloadSha256,
        });
    }

    [Theory]
    [InlineData(false)]
    [InlineData(true)]
    public async Task AHungJob_FailsWithATimeout_AndTheCommandsBehindItStillRun(bool handlerIgnoresTheToken)
    {
        var hung = new HangingHandler("hang_job", handlerIgnoresTheToken);
        var next = new StubJobHandler("quick_job", _ => ("success", 0, new { ok = true }));
        JobProcessor processor = NewProcessor(hung, next);
        SignedCommandDto first = Signed("hang_job");
        SignedCommandDto second = Signed("quick_job");

        Task run = processor.ProcessAsync([first, second], CancellationToken.None);
        await run.WaitAsync(TimeSpan.FromSeconds(30)); // would never complete without the limit

        Assert.Equal([first.Envelope.CommandId, second.Envelope.CommandId], _api.Acks);
        Assert.Equal(2, _api.Results.Count);
        Assert.Equal("failed", _api.Results[0].Status);
        Assert.Equal(first.Envelope.CommandId, _api.Results[0].JobRunId);
        Assert.Equal(ErrorCodes.JobTimeout, JsonSerializer.SerializeToElement(_api.Results[0].Payload, ApiJson.RequestOptions).GetProperty("error").GetString());
        Assert.Equal("success", _api.Results[1].Status);
        Assert.Equal(1, next.Executions);
        if (!handlerIgnoresTheToken)
        {
            Assert.True(SpinWait.SpinUntil(() => hung.TokenCancelled, TimeSpan.FromSeconds(5)), "the token of the abandoned job is cancelled");
        }
    }

    private sealed class ChildProcessHandler(string jobType, TaskCompletionSource<int> finished) : IJobHandler
    {
        public string JobType => jobType;

        public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
        {
            // Like the status probe's sc.exe: a child process, awaited without the job token.
            var result = await Dms.Agent.Core.Jobs.Handlers.ProcessRunner.RunAsync("ping.exe", "-n 120 127.0.0.1", CancellationToken.None);
            finished.TrySetResult(result.ExitCode);
            return ("success", 0, null);
        }
    }

    [Fact]
    public async Task WhenAJobTimesOut_TheChildProcessItStartedIsEnded()
    {
        var finished = new TaskCompletionSource<int>(TaskCreationOptions.RunContinuationsAsynchronously);
        JobProcessor processor = NewProcessor(new ChildProcessHandler("child_job", finished));

        await processor.ProcessAsync([Signed("child_job")], CancellationToken.None).WaitAsync(TimeSpan.FromSeconds(30));

        Assert.Equal("failed", Assert.Single(_api.Results).Status);
        await finished.Task.WaitAsync(TimeSpan.FromSeconds(30)); // the ping (120 s) was killed, so RunAsync returned
    }

    [Fact]
    public async Task AFailureToPostOneResult_DoesNotStopTheCommandsBehindIt()
    {
        var failing = new StubJobHandler("boom_job", _ => throw new InvalidOperationException("boom"));
        var next = new StubJobHandler("quick_job", _ => ("success", 0, new { ok = true }));
        SignedCommandDto first = Signed("boom_job");
        SignedCommandDto second = Signed("quick_job");
        int posts = 0;
        var api = new ThrowOnFirstResultApi(_api, () => posts++ == 0);
        JobProcessor flaky = new(api, new JobProcessorOptions
        {
            Runtime = _env.CreateRuntime(),
            Handlers = [failing, next],
            SignatureBypassActive = () => false,
            Maintenance = new MaintenanceOptions { AutoRun = false },
        });

        await flaky.ProcessAsync([first, second], CancellationToken.None);

        Assert.Equal(1, next.Executions);
        Assert.Equal(second.Envelope.CommandId, Assert.Single(_api.Results).JobRunId);
    }

    [Fact]
    public void QuickStatusJobs_GetAShortLimit_AndInstallersALongOne()
    {
        Assert.True(JobProcessor.DefaultJobTimeout("identity_logon_status") <= TimeSpan.FromMinutes(5));
        Assert.True(JobProcessor.DefaultJobTimeout("install_msi") >= TimeSpan.FromHours(2));
    }

    private JobProcessor NewProcessorWithReplayState(string path, params IJobHandler[] handlers) => new(_api, new JobProcessorOptions
    {
        Runtime = _env.CreateRuntime(),
        Handlers = handlers,
        SignatureBypassActive = () => false,
        Maintenance = new MaintenanceOptions { AutoRun = false },
        ReplayStatePath = path,
    });

    private string ErrorOf(int index) => JsonSerializer.SerializeToElement(_api.Results[index].Payload, ApiJson.RequestOptions).GetProperty("error").GetString()!;

    [Fact]
    public async Task ARedeliveredCommandWhoseResultWasPosted_IsNotRunAgain_AndItsOutcomeIsSentAgain()
    {
        string state = Path.Combine(Path.GetTempPath(), "dms-replay-" + Guid.NewGuid().ToString("N") + ".json");
        try
        {
            var handler = new StubJobHandler("quick_job", _ => ("success", 0, new { ok = true }));
            SignedCommandDto command = Signed("quick_job");
            JobProcessor processor = NewProcessorWithReplayState(state, handler);

            await processor.ProcessAsync([command], CancellationToken.None);
            await processor.ProcessAsync([command], CancellationToken.None);
            // And after a restart of the agent (the outcome is persisted with the replay state).
            await NewProcessorWithReplayState(state, handler).ProcessAsync([command], CancellationToken.None);

            Assert.Equal(1, handler.Executions);
            Assert.Equal(3, _api.Results.Count);
            Assert.All(_api.Results, r => Assert.Equal("success", r.Status));
            Assert.True(JsonSerializer.SerializeToElement(_api.Results[2].Payload, ApiJson.RequestOptions).GetProperty("redelivered").GetBoolean());
            Assert.Single(_api.Acks);
        }
        finally
        {
            File.Delete(state);
        }
    }

    [Fact]
    public async Task ARedeliveredCommandWhoseResultCouldNotBePosted_IsNotRunAgain_AndReportsItsTrueOutcome()
    {
        var handler = new StubJobHandler("quick_job", _ => ("success", 0, new { ok = true }));
        SignedCommandDto command = Signed("quick_job");
        JobProcessor processor = NewProcessor(handler);

        _api.ResultFailure = new HttpRequestException("server unreachable");
        await processor.ProcessAsync([command], CancellationToken.None); // ran, but neither the result nor the failure report got through
        _api.ResultFailure = null;
        await processor.ProcessAsync([command], CancellationToken.None); // delivered again

        Assert.Equal(1, handler.Executions);
        var posted = Assert.Single(_api.Results);
        Assert.Equal("success", posted.Status);
    }

    [Fact]
    public async Task ARedeliveredCommandThatWasAcceptedButNeverAnswered_FailsAsInterrupted_NotAsReplay()
    {
        string state = Path.Combine(Path.GetTempPath(), "dms-replay-" + Guid.NewGuid().ToString("N") + ".json");
        try
        {
            var handler = new StubJobHandler("quick_job", _ => ("success", 0, null));
            SignedCommandDto command = Signed("quick_job");
            // The previous agent process accepted the command (state persisted) and died before it posted a result.
            new ReplayProtector(state).AssertNotReplay(command.Envelope.CommandId, command.Envelope.Nonce, command.Envelope.Sequence);

            await NewProcessorWithReplayState(state, handler).ProcessAsync([command], CancellationToken.None);

            Assert.Equal(0, handler.Executions);
            Assert.Equal("failed", Assert.Single(_api.Results).Status);
            Assert.Equal(ErrorCodes.Interrupted, ErrorOf(0));
        }
        finally
        {
            File.Delete(state);
        }
    }

    [Fact]
    public async Task ACommandIdTheAgentNeverAccepted_WithAStaleSequence_IsStillAReplay()
    {
        var handler = new StubJobHandler("quick_job", _ => ("success", 0, null));
        JobProcessor processor = NewProcessor(handler);
        SignedCommandDto newer = Signed("quick_job");
        SignedCommandDto stale = Signed("quick_job", newer.Envelope.Sequence - 100);

        await processor.ProcessAsync([newer, stale], CancellationToken.None);

        Assert.Equal(ErrorCodes.Replay, ErrorOf(1));
    }

    [Fact]
    public async Task AnUpdateJobAndAnotherJobInOneBatch_TheOtherJobIsNotStartedAndStaysPending()
    {
        // Found on a laptop: update_agent and protection_engine_install arrived together; the updater stopped the service in the middle of the install.
        var update = new StubJobHandler("update_agent", _ => ("success", 0, new { message = "update staged" }));
        var other = new StubJobHandler("quick_job", _ => ("success", 0, new { ok = true }));
        JobProcessor processor = NewProcessor(update, other);
        SignedCommandDto first = Signed("update_agent");
        SignedCommandDto second = Signed("quick_job");

        await processor.ProcessAsync([first, second], CancellationToken.None);

        Assert.Equal(0, other.Executions);
        Assert.Equal([first.Envelope.CommandId], _api.Acks); // the second command was not even acknowledged: the server delivers it again
        Assert.Equal(first.Envelope.CommandId, Assert.Single(_api.Results).JobRunId);
        Assert.Equal("success", _api.Results[0].Status);

        // After the update the (new) agent gets the same command again and runs it normally.
        await processor.ProcessAsync([second], CancellationToken.None);
        Assert.Equal(1, other.Executions);
        Assert.Equal("success", _api.Results[1].Status);
    }

    [Fact]
    public async Task AFailedUpdateJob_DoesNotHoldBackTheJobsBehindIt()
    {
        var update = new StubJobHandler("update_agent", _ => ("failed", 1, new { error = "download_url missing" }));
        var other = new StubJobHandler("quick_job", _ => ("success", 0, new { ok = true }));
        JobProcessor processor = NewProcessor(update, other);

        await processor.ProcessAsync([Signed("update_agent"), Signed("quick_job")], CancellationToken.None);

        Assert.Equal(1, other.Executions);
        Assert.Equal(2, _api.Results.Count);
    }

    [Fact]
    public async Task AJobCutOffByTheServiceStopping_IsReportedAsInterrupted_NotAsOperationCanceled()
    {
        using var stopping = new CancellationTokenSource();
        var cut = new StubJobHandler("quick_job", _ =>
        {
            stopping.Cancel(); // the updater stops the service while the job runs
            throw new OperationCanceledException(stopping.Token);
        });
        JobProcessor processor = NewProcessor(cut);

        await processor.ProcessAsync([Signed("quick_job")], stopping.Token);

        Assert.Equal("failed", Assert.Single(_api.Results).Status);
        Assert.Equal(ErrorCodes.Interrupted, ErrorOf(0));
        Assert.DoesNotContain("canceled", _api.ResultJson(0).GetProperty("message").GetString(), StringComparison.OrdinalIgnoreCase);
    }

    [Fact]
    public async Task AJobThatWasAcknowledgedWhileTheServiceIsStopping_IsNotRun_AndIsAskedToBeSentAgain()
    {
        using var stopping = new CancellationTokenSource();
        var handler = new StubJobHandler("quick_job", _ => ("success", 0, null));
        JobProcessor processor = NewProcessor(handler);
        stopping.Cancel();

        await processor.ProcessAsync([Signed("quick_job")], stopping.Token);

        Assert.Equal(0, handler.Executions);
        Assert.Equal("failed", Assert.Single(_api.Results).Status);
        Assert.Equal(ErrorCodes.Transient, ErrorOf(0)); // the server retries E_TRANSIENT on its own
    }

    private sealed class ThrowOnFirstResultApi(FakeJobApi inner, Func<bool> failThisOne) : IDeviceJobApi
    {
        public string? CurrentDeviceId => inner.CurrentDeviceId;

        public Task<List<KeysetKeyDto>> GetKeysetAsync(CancellationToken cancellationToken) => inner.GetKeysetAsync(cancellationToken);

        public Task AckAsync(string jobRunId, CancellationToken cancellationToken) => inner.AckAsync(jobRunId, cancellationToken);

        public Task ResultAsync(string jobRunId, string status, int? exitCode, object? resultPayload, Dictionary<string, object?>? resultMeta, CancellationToken cancellationToken) =>
            failThisOne() ? throw new HttpRequestException("server unreachable") : inner.ResultAsync(jobRunId, status, exitCode, resultPayload, resultMeta, cancellationToken);
    }
}
