using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection.Maintenance;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Dms.Agent.Tests.Hardening;
using Xunit;

namespace Dms.Agent.Tests.Protection;

/// <summary>
/// Offline job results are no longer lost: the job processor writes every result to the durable outbox first and replays it, in order, when the
/// server is reachable again.
/// </summary>
public sealed class ResultOutboxJobProcessorTests : IDisposable
{
    private readonly TestEnv _env = new();
    private readonly FakeJobApi _api = new();
    private readonly TestSigner _signer = new();
    private readonly TempFolder _folder = new();
    private readonly string _deviceId = Guid.NewGuid().ToString();
    private long _sequence = 9000;

    public ResultOutboxJobProcessorTests()
    {
        _api.Keys.Add(_signer.KeysetKey);
        _api.CurrentDeviceId = _deviceId;
    }

    public void Dispose()
    {
        _env.Dispose();
        _folder.Dispose();
    }

    private DateTimeOffset _now = DateTimeOffset.UtcNow;

    private ResultOutbox NewOutbox() => new(_folder.Combine("outbox"), new SecretFileStore(new FakeProtector(), null), clock: () => _now);

    private JobProcessor NewProcessor(IDeviceJobApi api, ResultOutbox outbox, params IJobHandler[] handlers) => new(api, new JobProcessorOptions
    {
        Runtime = _env.CreateRuntime(),
        Handlers = handlers,
        SignatureBypassActive = () => false,
        Maintenance = new MaintenanceOptions { AutoRun = false },
        Outbox = outbox,
    });

    private SignedCommandDto Signed(string type)
    {
        CommandEnvelopeDto template = Envelopes.Make(type, new { });
        return _signer.Sign(new CommandEnvelopeDto
        {
            Schema = template.Schema,
            CommandId = template.CommandId,
            DeviceId = _deviceId,
            Sequence = ++_sequence,
            Nonce = template.Nonce,
            IssuedAt = DateTimeOffset.UtcNow,
            ExpiresAt = DateTimeOffset.UtcNow.AddMinutes(15),
            Type = type,
            Payload = template.Payload,
            PayloadSha256 = template.PayloadSha256,
        });
    }

    [Fact]
    public async Task AReachableServer_GetsTheResultAtOnce_AndTheOutboxStaysEmpty()
    {
        ResultOutbox outbox = NewOutbox();
        JobProcessor processor = NewProcessor(_api, outbox, new StubJobHandler("quick_job", _ => ("success", 0, new { ok = true })));

        await processor.ProcessAsync([Signed("quick_job")], CancellationToken.None);

        Assert.Equal("success", Assert.Single(_api.Results).Status);
        Assert.Equal(0, outbox.PendingCount());
    }

    [Fact]
    public async Task AResultThatCouldNotBePosted_IsKept_AndDeliveredOnReconnect()
    {
        ResultOutbox outbox = NewOutbox();
        JobProcessor processor = NewProcessor(_api, outbox, new StubJobHandler("quick_job", _ => ("success", 0, new { ok = true })));
        SignedCommandDto command = Signed("quick_job");

        _api.ResultFailure = new HttpRequestException("server unreachable");
        await processor.ProcessAsync([command], CancellationToken.None); // does not throw, does not lose the result

        Assert.Empty(_api.Results);
        Assert.Equal(1, outbox.PendingCount());

        _api.ResultFailure = null;
        _now = _now.AddHours(1); // past the backoff of the failed first attempt
        int delivered = await processor.FlushOutboxAsync(CancellationToken.None);

        Assert.Equal(1, delivered);
        var posted = Assert.Single(_api.Results);
        Assert.Equal(command.Envelope.CommandId, posted.JobRunId);
        Assert.Equal("success", posted.Status);
        Assert.Equal($"{command.Envelope.CommandId}:{command.Envelope.Sequence}:success:0", posted.Meta!["idempotency_key"]?.ToString());
    }

    [Fact]
    public async Task QueuedResults_AreReplayedInOrder()
    {
        ResultOutbox outbox = NewOutbox();
        var handler = new StubJobHandler("quick_job", _ => ("success", 0, new { ok = true }));
        JobProcessor processor = NewProcessor(_api, outbox, handler);
        SignedCommandDto first = Signed("quick_job");
        SignedCommandDto second = Signed("quick_job");
        SignedCommandDto third = Signed("quick_job");

        _api.ResultFailure = new HttpRequestException("offline");
        await processor.ProcessAsync([first, second, third], CancellationToken.None);
        Assert.Equal(3, outbox.PendingCount());

        _api.ResultFailure = null;
        _now = _now.AddHours(1);
        int delivered = await processor.FlushOutboxAsync(CancellationToken.None);

        Assert.Equal(3, delivered);
        Assert.Equal(new[] { first.Envelope.CommandId, second.Envelope.CommandId, third.Envelope.CommandId }, _api.Results.Select(r => r.JobRunId).ToArray());
    }

    private sealed class AckFailsApi(FakeJobApi inner) : IDeviceJobApi
    {
        public string? CurrentDeviceId => inner.CurrentDeviceId;

        public Task<List<KeysetKeyDto>> GetKeysetAsync(CancellationToken cancellationToken) => inner.GetKeysetAsync(cancellationToken);

        public Task AckAsync(string jobRunId, CancellationToken cancellationToken) => throw new HttpRequestException("server unreachable");

        public Task ResultAsync(string jobRunId, string status, int? exitCode, object? resultPayload, Dictionary<string, object?>? resultMeta, CancellationToken cancellationToken) =>
            inner.ResultAsync(jobRunId, status, exitCode, resultPayload, resultMeta, cancellationToken);
    }

    [Fact]
    public async Task ACommandThatCouldNotBeAcknowledged_NeverRan_SoNoFailedResultIsQueuedForIt()
    {
        ResultOutbox outbox = NewOutbox();
        var handler = new StubJobHandler("quick_job", _ => ("success", 0, null));
        JobProcessor processor = NewProcessor(new AckFailsApi(_api), outbox, handler);

        await processor.ProcessAsync([Signed("quick_job")], CancellationToken.None);

        Assert.Equal(0, handler.Executions);
        Assert.Equal(0, outbox.PendingCount());
        Assert.Empty(_api.Results);
    }
}
