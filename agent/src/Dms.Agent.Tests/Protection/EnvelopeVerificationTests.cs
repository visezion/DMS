using System.Text.Json;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection.Maintenance;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Dms.Freeze.Core.Models;
using Xunit;
using AgentErrors = Dms.Agent.Core.Protocol.ErrorCodes;

namespace Dms.Agent.Tests.Protection;

/// <summary>
/// T-14 (agent side): unsigned, expired, replayed and wrong-device commands are refused before anything runs, and a captured command that is
/// replayed after an agent restart (the envelope replay set is memory-only, F-11) still cannot act twice (X-03).
/// </summary>
public sealed class EnvelopeVerificationTests : IDisposable
{
    private readonly TestEnv _env = new();
    private readonly FakeJobApi _api = new();
    private readonly TestSigner _signer = new();
    private readonly string _deviceId = Guid.NewGuid().ToString();
    private long _sequence = 1000;

    public EnvelopeVerificationTests()
    {
        _api.Keys.Add(_signer.KeysetKey);
        _api.CurrentDeviceId = _deviceId;
    }

    public void Dispose() => _env.Dispose();

    private JobProcessor NewProcessor() => new(_api, new JobProcessorOptions
    {
        Runtime = _env.CreateRuntime(),
        SignatureBypassActive = () => false,
        Maintenance = new MaintenanceOptions { AutoRun = false },
    });

    private CommandEnvelopeDto Envelope(
        string type, object payload, string? deviceId = null, long? sequence = null, DateTimeOffset? issuedAt = null, DateTimeOffset? expiresAt = null, string? commandId = null)
    {
        CommandEnvelopeDto template = Envelopes.Make(type, payload, commandId);
        return new CommandEnvelopeDto
        {
            Schema = template.Schema,
            CommandId = template.CommandId,
            DeviceId = deviceId ?? _deviceId,
            Sequence = sequence ?? ++_sequence,
            Nonce = template.Nonce,
            IssuedAt = issuedAt ?? DateTimeOffset.UtcNow,
            ExpiresAt = expiresAt ?? DateTimeOffset.UtcNow.AddMinutes(15),
            Type = template.Type,
            Payload = template.Payload,
            PayloadSha256 = template.PayloadSha256,
        };
    }

    private SignedCommandDto Signed(string type, object payload, string? deviceId = null, long? sequence = null, DateTimeOffset? issuedAt = null, DateTimeOffset? expiresAt = null) =>
        _signer.Sign(Envelope(type, payload, deviceId, sequence, issuedAt, expiresAt));

    private string? PostedError(int index = 0) =>
        JsonSerializer.SerializeToElement(_api.Results[index].Payload, Dms.Agent.Core.Transport.ApiJson.RequestOptions).Str("error");

    private void AssertNothingChanged()
    {
        Assert.Empty(_api.Acks);
        Assert.DoesNotContain(_env.Engine.Calls, c => c is "set_mode" or "configure" or "begin_maintenance");
        Assert.Empty(_env.Processes.Requests);
    }

    // ----- unsigned -----

    [Fact]
    public async Task ACommandWithoutASignature_IsRefused()
    {
        SignedCommandDto unsigned = new()
        {
            Envelope = Envelope("protection_set_mode", new { mode = "thawed" }),
            Signature = new SignatureDto { Kid = string.Empty, Alg = string.Empty, Sig = string.Empty },
        };

        await NewProcessor().ProcessAsync([unsigned], CancellationToken.None);

        AssertNothingChanged();
        Assert.Equal("failed", Assert.Single(_api.Results).Status);
        Assert.Equal(AgentErrors.SigUnknownKid, PostedError());
    }

    [Fact]
    public async Task ACommandWithAnEmptyOrGarbageSignatureValue_IsRefused()
    {
        SignedCommandDto good = Signed("protection_set_mode", new { mode = "thawed" });
        SignedCommandDto empty = new() { Envelope = good.Envelope, Signature = new SignatureDto { Kid = good.Signature.Kid, Alg = "Ed25519", Sig = string.Empty } };
        SignedCommandDto garbage = new() { Envelope = Envelope("protection_set_mode", new { mode = "thawed" }), Signature = new SignatureDto { Kid = good.Signature.Kid, Alg = "Ed25519", Sig = "!!not base64!!" } };
        SignedCommandDto wrong = new() { Envelope = Envelope("protection_set_mode", new { mode = "thawed" }), Signature = new SignatureDto { Kid = good.Signature.Kid, Alg = "Ed25519", Sig = Convert.ToBase64String(new byte[64]) } };

        await NewProcessor().ProcessAsync([empty, garbage, wrong], CancellationToken.None);

        AssertNothingChanged();
        Assert.Equal(3, _api.Results.Count);
        Assert.All(Enumerable.Range(0, 3), i => Assert.Equal(AgentErrors.SigInvalid, PostedError(i)));
    }

    [Fact]
    public async Task ASignatureOfAnUnknownKey_IsRefused()
    {
        var stranger = new TestSigner("not-a-server-key");
        SignedCommandDto command = stranger.Sign(Envelope("protection_set_mode", new { mode = "thawed" }));

        await NewProcessor().ProcessAsync([command], CancellationToken.None);

        AssertNothingChanged();
        Assert.Equal(AgentErrors.SigUnknownKid, PostedError());
    }

    // ----- expired -----

    [Fact]
    public async Task AnExpiredCommand_IsRefused_AndSoIsOneFromTheFuture()
    {
        SignedCommandDto expired = Signed("power_action", new { action = "restart" }, issuedAt: DateTimeOffset.UtcNow.AddHours(-3), expiresAt: DateTimeOffset.UtcNow.AddHours(-2));
        SignedCommandDto future = Signed("power_action", new { action = "restart" }, issuedAt: DateTimeOffset.UtcNow.AddHours(2), expiresAt: DateTimeOffset.UtcNow.AddHours(3));

        await NewProcessor().ProcessAsync([expired, future], CancellationToken.None);

        AssertNothingChanged();
        Assert.Equal(2, _api.Results.Count);
        Assert.All(Enumerable.Range(0, 2), i => Assert.Equal(AgentErrors.Expired, PostedError(i)));
    }

    // ----- replayed -----

    [Fact]
    public async Task ACapturedCommandThatIsDeliveredTwiceToTheSameAgent_RunsOnce()
    {
        JobProcessor processor = NewProcessor();
        SignedCommandDto thaw = Signed("protection_set_mode", new { mode = "thawed", command_id = Envelopes.NewId() });

        await processor.ProcessAsync([thaw], CancellationToken.None);
        await processor.ProcessAsync([thaw], CancellationToken.None);

        Assert.Equal(1, _env.Engine.CountCalls("set_mode"));
        Assert.Equal(2, _api.Results.Count);
        Assert.Equal("success", _api.Results[0].Status);
        // Not run again, but the server hears the true outcome of the first run instead of a bare E_REPLAY failure.
        Assert.Equal("success", _api.Results[1].Status);
        Assert.Null(PostedError(1));
    }

    [Fact]
    public async Task ACommandWithAnOldSequence_IsARefusedReplay()
    {
        JobProcessor processor = NewProcessor();
        SignedCommandDto newer = Signed("protection_status", new { }, sequence: 5000);
        SignedCommandDto older = Signed("protection_status", new { }, sequence: 4000);

        await processor.ProcessAsync([newer, older], CancellationToken.None);

        Assert.Equal("success", _api.Results[0].Status);
        Assert.Equal(AgentErrors.Replay, PostedError(1));
    }

    [Fact]
    public async Task AReplayAfterAnAgentRestart_PassesTheMemoryOnlyReplaySet_ButTheEnginesIdempotencyStopsIt()
    {
        string thawId = Envelopes.NewId();
        SignedCommandDto thaw = Signed("protection_set_mode", new { mode = "thawed", command_id = thawId }, sequence: 100);
        SignedCommandDto freeze = Signed("protection_set_mode", new { mode = "frozen", command_id = Envelopes.NewId() }, sequence: 101);

        JobProcessor before = NewProcessor();
        await before.ProcessAsync([thaw, freeze], CancellationToken.None); // the operator thawed, then froze the device again
        Assert.Equal(RequestedMode.Frozen, _env.Engine.RequestedMode);

        // The agent restarts, and an attacker replays the captured (still valid) thaw command.
        JobProcessor after = NewProcessor();
        await after.ProcessAsync([thaw], CancellationToken.None);

        Assert.Equal(RequestedMode.Frozen, _env.Engine.RequestedMode); // not thawed again
        JsonElement replayed = JsonSerializer.SerializeToElement(_api.Results[^1].Payload, Dms.Agent.Core.Transport.ApiJson.RequestOptions);
        Assert.True(replayed.GetProperty("replayed").GetBoolean());
        Assert.Equal("thawed", replayed.GetProperty("requested_mode").GetString()); // the original outcome, not the current mode
    }

    [Fact]
    public async Task APowerActionReplayedAfterAnAgentRestart_DoesNotRestartTheDeviceAgain()
    {
        SignedCommandDto restart = Signed("power_action", new { action = "restart", delay_seconds = 60, command_id = Envelopes.NewId() }, sequence: 200);

        await NewProcessor().ProcessAsync([restart], CancellationToken.None);
        await NewProcessor().ProcessAsync([restart], CancellationToken.None); // a new agent process: the replay set is empty again

        Assert.Single(_env.Processes.Requests); // shutdown.exe ran once
        Assert.Equal("success", _api.Results[1].Status);
        JsonElement second = JsonSerializer.SerializeToElement(_api.Results[1].Payload, Dms.Agent.Core.Transport.ApiJson.RequestOptions);
        Assert.True(second.GetProperty("replayed").GetBoolean());
    }

    // ----- wrong device -----

    [Fact]
    public async Task ACommandSignedForAnotherDevice_IsRefused_NotAcknowledgedAndNotExecuted()
    {
        string otherDevice = Guid.NewGuid().ToString();
        SignedCommandDto foreign = Signed("protection_set_mode", new { mode = "thawed", command_id = Envelopes.NewId() }, deviceId: otherDevice);

        await NewProcessor().ProcessAsync([foreign], CancellationToken.None);

        AssertNothingChanged();
        Assert.Equal(RequestedMode.Frozen, _env.Engine.RequestedMode);
        var report = Assert.Single(_api.Results); // reported for the run id (the server only takes it when the run is this device's)
        Assert.Equal("failed", report.Status);
        Assert.Equal(AgentErrors.WrongDevice, PostedError());
        Assert.Contains("another device", _env.Log.Text);
    }

    [Fact]
    public async Task AForeignCommandInTheMiddleOfABatch_DoesNotStopTheOthers_AndDoesNotConsumeAReplaySlot()
    {
        SignedCommandDto first = Signed("protection_status", new { }, sequence: 301);
        SignedCommandDto foreign = Signed("power_action", new { action = "shutdown" }, deviceId: Guid.NewGuid().ToString(), sequence: 302);
        SignedCommandDto last = Signed("protection_status", new { }, sequence: 303);

        await NewProcessor().ProcessAsync([first, foreign, last], CancellationToken.None);

        Assert.Equal([first.Envelope.CommandId, last.Envelope.CommandId], _api.Acks);
        Assert.Empty(_env.Processes.Requests);
        Assert.Equal(3, _api.Results.Count);
        Assert.Equal("success", _api.Results[0].Status);
        Assert.Equal(AgentErrors.WrongDevice, PostedError(1));
        Assert.Equal("success", _api.Results[2].Status);
    }

    [Fact]
    public async Task TheRefusalReportBeingRejectedByTheServer_NeverBreaksTheCycle()
    {
        _api.ResultFailure = new HttpRequestException("404 (the run belongs to another device)");
        SignedCommandDto foreign = Signed("power_action", new { action = "shutdown" }, deviceId: Guid.NewGuid().ToString());

        await NewProcessor().ProcessAsync([foreign], CancellationToken.None); // must not throw

        AssertNothingChanged();
    }

    [Theory]
    [InlineData("upper")]
    [InlineData("braces")]
    [InlineData("no-dashes")]
    [InlineData("spaces")]
    public async Task TheSameDeviceId_InAnotherSpelling_Matches(string spelling)
    {
        Guid id = Guid.Parse(_deviceId);
        string written = spelling switch
        {
            "upper" => id.ToString().ToUpperInvariant(),
            "braces" => id.ToString("B"),
            "no-dashes" => id.ToString("N"),
            _ => "  " + id + "  ",
        };
        SignedCommandDto command = Signed("protection_status", new { }, deviceId: written);

        await NewProcessor().ProcessAsync([command], CancellationToken.None);

        Assert.Equal("success", Assert.Single(_api.Results).Status);
        Assert.Single(_api.Acks);
    }

    [Fact]
    public async Task WithoutAKnownDeviceId_TheDeviceCheckIsSkipped()
    {
        _api.CurrentDeviceId = null;
        SignedCommandDto command = Signed("protection_status", new { }, deviceId: Guid.NewGuid().ToString());

        await NewProcessor().ProcessAsync([command], CancellationToken.None);

        Assert.Equal("success", Assert.Single(_api.Results).Status);
    }

    [Theory]
    [InlineData("11111111-1111-1111-1111-111111111111", "11111111-1111-1111-1111-111111111111", true)]
    [InlineData("11111111-1111-1111-1111-111111111111", "{11111111-1111-1111-1111-111111111111}", true)]
    [InlineData("11111111-1111-1111-1111-111111111111", "22222222-2222-2222-2222-222222222222", false)]
    [InlineData("11111111-1111-1111-1111-111111111111", "", false)]
    [InlineData("not-a-guid", "NOT-A-GUID", true)] // a non-GUID id must match exactly (ignoring case)
    [InlineData("not-a-guid", "another", false)]
    [InlineData(null, "11111111-1111-1111-1111-111111111111", false)]
    public void DeviceIdMatching(string? left, string? right, bool expected)
    {
        Assert.Equal(expected, CommandEnvelopeVerifier.DeviceIdsMatch(left, right));
    }

    [Fact]
    public void TheVerifier_ChecksTheDeviceAfterTheSignature_SoAForgedEnvelopeStillReportsTheSignatureError()
    {
        var verifier = new CommandEnvelopeVerifier(new ReplayProtector());
        verifier.UpdateKeys([_signer.KeysetKey]);
        CommandEnvelopeDto envelope = Envelope("protection_status", new { }, deviceId: Guid.NewGuid().ToString());
        SignedCommandDto forged = new() { Envelope = envelope, Signature = new SignatureDto { Kid = _signer.Kid, Alg = "Ed25519", Sig = Convert.ToBase64String(new byte[64]) } };

        InvalidOperationException ex = Assert.Throws<InvalidOperationException>(() => verifier.Verify(forged, null, _deviceId));

        Assert.Equal(AgentErrors.SigInvalid, ex.Message);

        SignedCommandDto genuine = _signer.Sign(envelope);
        Assert.Equal(AgentErrors.WrongDevice, Assert.Throws<InvalidOperationException>(() => verifier.Verify(genuine, null, _deviceId)).Message);
        verifier.Verify(genuine, null, envelope.DeviceId); // for the device it was signed for it passes
    }
}
