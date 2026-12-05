using System.Text.Json;
using Dms.Agent.Core.Imaging;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Tests.Hardening;
using Xunit;

namespace Dms.Agent.Tests.Imaging;

/// <summary>The machine facts of a seal, set by the test: the SID changes when the test "runs sysprep".</summary>
internal sealed class FakeSealFacts : IMachineSealFacts
{
    public string? Sid { get; set; } = "S-1-5-21-1111111111-2222222222-3333333333";

    public string? State { get; set; } = AgentSeal.ImageStateComplete;

    public bool System { get; set; }

    public string? MachineSid() => Sid;

    public string? ImageState() => State;

    public bool IsSystem() => System;
}

/// <summary>Sealed agent for golden images: what a seal removes and keeps, who may seal, when a sealed agent may enrol, the CLI and the job.</summary>
[Collection("EnvironmentSerial")]
public sealed class AgentSealTests : IDisposable
{
    private const string Token = "image-token-0123456789abcdef";
    private readonly TempFolder _folder = new();
    private readonly FakeSealFacts _facts = new();
    private readonly List<string> _certificatesRemoved = [];
    private readonly List<(string Name, string? Value)> _machineVariables = [];

    private string Dms => _folder.Combine("DMS");

    private AgentSeal Seal() => new(Dms, _facts, id => _certificatesRemoved.Add(id), (name, value) => _machineVariables.Add((name, value)));

    private void Put(string relative, string content = "x")
    {
        string path = Path.Combine(Dms, relative);
        Directory.CreateDirectory(Path.GetDirectoryName(path)!);
        File.WriteAllText(path, content);
    }

    private bool Has(string relative) => File.Exists(Path.Combine(Dms, relative)) || Directory.Exists(Path.Combine(Dms, relative));

    private void EnrolledAgent()
    {
        Put("device-id.txt", "7f1c2a56-4d3e-4a8b-9c1d-0e2f3a4b5c6d");
        Put("device-request-signing.pk.b64");
        Put(Path.Combine("Security", "device-request-signing.sk.dpapi"));
        Put(Path.Combine("Security", "behavior-ingest-token.dpapi"));
        Put(Path.Combine("Security", "mtls-state.json"));
        Put(Path.Combine("Security", "security-events.json"));
        Put(Path.Combine("Security", "trust-store.json"));
        Put(Path.Combine("Security", "keyset-last-good.json"));
        Put(Path.Combine("Security", "integrity-manifest.json"));
        Put("agent-policy.json");
        Put("run-command.jsonl");
        Put(Path.Combine("Diagnostics", "last-error.txt"));
        Put(Path.Combine("Agent", "backup", "state.json"));
        Put(Path.Combine("Freeze", "engine-state.json"));
        Put("api-base-url.txt", "https://dms.example/api/v1/");
        Put("api-fallback-urls.txt", "https://relay.example/api/v1/");
        Put("trust-bundle.json");
    }

    [Fact]
    public void AFreshInstallation_IsSealedByAnAdministrator_AndStaysSilentOnTheReferencePc()
    {
        Put("api-base-url.txt", "https://dms.example/api/v1/");

        SealOutcome outcome = Seal().Seal(Token, null, "test");

        Assert.True(outcome.Ok, outcome.Detail);
        Assert.Equal(Token, File.ReadAllText(Path.Combine(Dms, "enrollment-token.txt")));
        Assert.True(Has("api-base-url.txt"));
        SealStatus status = Seal().Status();
        Assert.True(status.Sealed);
        Assert.False(status.GateOpen);
        Assert.Contains("sysprep", status.Detail);
    }

    [Fact]
    public void AnEnrolledAgent_IsNotSealedByAnAdministrator_BecauseItsKeysBelongToSystem()
    {
        EnrolledAgent();

        SealOutcome outcome = Seal().Seal(Token, null, "test");

        Assert.False(outcome.Ok);
        Assert.Contains("dashboard", outcome.Detail);
        Assert.False(Has(AgentSeal.FileName));
        Assert.True(Has("device-id.txt"));
    }

    [Fact]
    public void SealingAsSystem_RemovesTheIdentityAndDeviceState_ButKeepsTheServerTrustAndTheEngineFolder()
    {
        EnrolledAgent();
        _facts.System = true;

        SealOutcome outcome = Seal().Seal(Token, "https://dms.example/api/v1/", "test");

        Assert.True(outcome.Ok, outcome.Detail + string.Join(";", outcome.Failed));
        foreach (string identity in AgentSeal.IdentityFiles)
        {
            Assert.False(Has(identity), identity);
        }

        Assert.False(Has("agent-policy.json"));
        Assert.False(Has("run-command.jsonl"));
        Assert.False(Has("Diagnostics"));
        Assert.False(Has("Agent"));
        Assert.False(Has(Path.Combine("Security", "security-events.json")));
        Assert.True(Has(Path.Combine("Security", "trust-store.json")));
        Assert.True(Has(Path.Combine("Security", "keyset-last-good.json")));
        Assert.True(Has(Path.Combine("Security", "integrity-manifest.json")));
        Assert.True(Has(Path.Combine("Freeze", "engine-state.json")));
        Assert.True(Has("api-fallback-urls.txt"));
        Assert.True(Has("trust-bundle.json"));
        Assert.Equal(["7f1c2a56-4d3e-4a8b-9c1d-0e2f3a4b5c6d"], _certificatesRemoved);
        Assert.Contains(("DMS_DEVICE_ID", (string?)null), _machineVariables);
        Assert.Contains(("DMS_ENROLLMENT_TOKEN", (string?)null), _machineVariables);
    }

    [Fact]
    public void ASealedAgent_EnrolsOnlyAfterSysprepGaveANewMachineSid_AndWindowsSetupFinished()
    {
        Assert.True(Seal().Seal(Token, null, "test").Ok);

        Assert.False(Seal().Status().GateOpen); // the reference PC itself

        _facts.Sid = "S-1-5-21-4444444444-5555555555-6666666666";
        _facts.State = "IMAGE_STATE_SPECIALIZE_RESEAL_TO_OOBE";
        Assert.False(Seal().Status().GateOpen); // a new PC still in setup

        _facts.State = AgentSeal.ImageStateComplete;
        Assert.True(Seal().Status().GateOpen);

        _facts.State = null; // no ImageState value at all
        Assert.True(Seal().Status().GateOpen);

        _facts.Sid = null;
        Assert.False(Seal().Status().GateOpen);
    }

    [Fact]
    public void ACorruptSealFile_KeepsTheAgentSilent()
    {
        Put(AgentSeal.FileName, "{not json");

        SealStatus status = Seal().Status();

        Assert.True(status.Sealed);
        Assert.False(status.GateOpen);
    }

    [Fact]
    public void ThePendingSealOfTheJob_SealsWhenApplied_AndAMalformedOneChangesNothing()
    {
        EnrolledAgent();
        _facts.System = true;
        AgentSeal seal = Seal();

        seal.RequestPending(Token);
        Assert.True(seal.PendingExists);
        Assert.True(Has("device-id.txt")); // nothing removed before the result is sent

        SealOutcome outcome = seal.ApplyPending();
        Assert.True(outcome.Ok, outcome.Detail);
        Assert.False(seal.PendingExists);
        Assert.False(Has("device-id.txt"));
        Assert.True(seal.Status().Sealed);

        Put(AgentSeal.PendingFileName, "garbage");
        Assert.False(seal.ApplyPending().Ok);
        Assert.False(seal.PendingExists);
    }

    [Fact]
    public void Unseal_RemovesTheSeal_AndCompletingAfterEnrolmentDoesToo()
    {
        Assert.True(Seal().Seal(Token, null, "test").Ok);
        Assert.True(Seal().Unseal());
        Assert.False(Seal().Status().Sealed);
        Assert.False(Seal().Unseal());

        Assert.True(Seal().Seal(Token, null, "test").Ok);
        Seal().CompleteAfterEnrollment();
        Assert.False(Seal().Status().Sealed);
    }

    [Fact]
    public void AMalformedToken_IsRefused_BeforeAnythingIsRemoved()
    {
        Put("api-base-url.txt");

        Assert.False(Seal().Seal("short", null, "test").Ok);
        Assert.False(Seal().Seal("has a space inside 0123456789", null, "test").Ok);
        Assert.False(Has(AgentSeal.FileName));
    }

    [Fact]
    public void TheCommandLine_SealsFromATokenFile_NeverPrintsTheToken_AndReportsItsStatus()
    {
        string tokenFile = _folder.Combine("token.txt");
        File.WriteAllText(tokenFile, Token + Environment.NewLine);
        var output = new StringWriter();

        int code = AgentSealCli.TryRun(["seal", "--token-file", tokenFile], output, Seal);

        Assert.Equal(0, code);
        Assert.DoesNotContain(Token, output.ToString());
        Assert.True(JsonDocument.Parse(output.ToString()).RootElement.GetProperty("sealed").GetBoolean());

        var status = new StringWriter();
        Assert.Equal(0, AgentSealCli.TryRun(["seal-status"], status, Seal));
        JsonElement root = JsonDocument.Parse(status.ToString()).RootElement;
        Assert.True(root.GetProperty("sealed_agent").GetBoolean());
        Assert.False(root.GetProperty("will_enrol").GetBoolean());

        Assert.Equal(2, AgentSealCli.TryRun(["seal"], new StringWriter(), Seal));
        Assert.Equal(int.MinValue, AgentSealCli.TryRun(["doctor"], new StringWriter(), Seal));
        Assert.Equal(int.MinValue, AgentSealCli.TryRun([], new StringWriter(), Seal));
    }

    [Fact]
    public async Task TheSealJob_FetchesTheToken_AndOnlyLeavesAPendingSeal()
    {
        EnrolledAgent();
        var api = new SealApi();
        var handler = new AgentSealHandler(api, Seal);

        (string status, _, _) = await handler.ExecuteAsync(new CommandEnvelopeDto { Type = AgentSealHandler.Type }, CancellationToken.None);

        Assert.Equal("success", status);
        Assert.Equal(1, api.Calls);
        Assert.True(Seal().PendingExists);
        Assert.True(Has("device-id.txt"));

        (string again, _, _) = await handler.ExecuteAsync(new CommandEnvelopeDto { Type = AgentSealHandler.Type }, CancellationToken.None);
        Assert.Equal("failed", again);
        Assert.Equal(1, api.Calls);
    }

    [Fact]
    public async Task TheSealJob_Fails_WhenTheServerRefusesTheToken()
    {
        var api = new SealApi { Refuse = true };

        (string status, _, _) = await new AgentSealHandler(api, Seal).ExecuteAsync(new CommandEnvelopeDto { Type = AgentSealHandler.Type }, CancellationToken.None);

        Assert.Equal("failed", status);
        Assert.False(Seal().PendingExists);
    }

    [Fact]
    public void TheWindowsFacts_ReadThisMachinesSid_FromTheLocalSecurityAuthority()
    {
        string? sid = new WindowsMachineSealFacts().MachineSid();

        Assert.NotNull(sid);
        Assert.Matches(@"^S-1-5-21-\d+-\d+-\d+$", sid);
    }

    [Theory]
    [InlineData("")]
    [InlineData("short")]
    [InlineData("a token with spaces 0123456789")]
    public async Task TheSealJob_RefusesAnEmptyOrMalformedToken_AndLeavesNothingPending(string answer)
    {
        EnrolledAgent();

        (string status, _, _) = await new AgentSealHandler(new SealApi { Answer = answer }, Seal).ExecuteAsync(new CommandEnvelopeDto { Type = AgentSealHandler.Type }, CancellationToken.None);

        Assert.Equal("failed", status);
        Assert.False(Seal().PendingExists);
        Assert.True(Has("device-id.txt"));
    }

    [Fact]
    public void AFailedPendingSeal_IsKeptForOneRetry_AndOnlyRemovedWhenItSealed()
    {
        EnrolledAgent();
        _facts.System = true;
        _facts.Sid = null; // the seal cannot start: nothing is changed
        AgentSeal seal = Seal();
        seal.RequestPending(Token);

        Assert.False(seal.ApplyPending().Ok);
        Assert.True(seal.PendingExists);
        Assert.True(Has("device-id.txt"));

        _facts.Sid = "S-1-5-21-1111111111-2222222222-3333333333";
        SealOutcome second = seal.ApplyPending();
        Assert.True(second.Ok, second.Detail);
        Assert.False(seal.PendingExists);
        Assert.False(Has("device-id.txt"));

        // After the retry it is given up for good.
        Put("device-id.txt", "7f1c2a56-4d3e-4a8b-9c1d-0e2f3a4b5c6d");
        File.Delete(Path.Combine(Dms, AgentSeal.FileName));
        _facts.Sid = null;
        seal.RequestPending(Token);
        Assert.False(seal.ApplyPending().Ok);
        Assert.False(seal.ApplyPending().Ok);
        Assert.False(seal.PendingExists);
    }

    [Fact]
    public void AnUnexpectedErrorAfterTheSealFileWasWritten_IsAFailedOutcome_NotAnException()
    {
        EnrolledAgent();
        _facts.System = true;
        Put("enrollment-token.txt", "old");
        // A locked token file: writing the new token fails after the seal file exists and the identity was wiped.
        using var locked = new FileStream(Path.Combine(Dms, "enrollment-token.txt"), FileMode.Open, FileAccess.ReadWrite, FileShare.None);

        SealOutcome outcome = Seal().Seal(Token, null, "test");

        Assert.False(outcome.Ok);
        Assert.Contains("stopped unexpectedly", outcome.Detail, StringComparison.Ordinal);
        Assert.True(Has(AgentSeal.FileName)); // the agent stays silent
    }

    [Fact]
    public void TheEnrolmentMarker_NamesTheIdentityThePcCreatedItself_AndGoesWithTheSeal()
    {
        _facts.System = true;
        AgentSeal seal = Seal();
        Assert.True(seal.Seal(Token, null, "test").Ok);
        string id = "7f1c2a56-4d3e-4a8b-9c1d-0e2f3a4b5c6d";

        seal.RecordEnrollment(id);

        Assert.True(seal.OwnsIdentity(id));
        Assert.False(seal.OwnsIdentity("11111111-2222-3333-4444-555555555555"));
        Assert.False(seal.OwnsIdentity(null));
        seal.CompleteAfterEnrollment();
        Assert.False(seal.Status().Sealed);
        Assert.False(seal.OwnsIdentity(id));
    }

    public void Dispose() => _folder.Dispose();

    private sealed class SealApi : IImagingApi
    {
        public int Calls { get; private set; }

        public bool Refuse { get; init; }

        public string? Answer { get; init; }

        public Task<string> GetAgentSealTokenAsync(CancellationToken cancellationToken)
        {
            Calls++;
            return Refuse ? throw new HttpRequestException("seal refused (409): already handed out") : Task.FromResult(Answer ?? Token);
        }

        public Task<JsonDocument> GetImagingPersonalizeAsync(string deploymentId, CancellationToken cancellationToken) => throw new NotSupportedException();

        public Task<bool> PostImagingReportAsync(JsonElement result, CancellationToken cancellationToken) => throw new NotSupportedException();

        public Task<(long ReceivedBytes, int ChunkBytes)> StartImagingCaptureUploadAsync(string deploymentId, long sizeBytes, string sha256, CancellationToken cancellationToken) => throw new NotSupportedException();

        public Task<long> PutImagingCaptureChunkAsync(string deploymentId, long start, byte[] chunk, int length, long total, CancellationToken cancellationToken) => throw new NotSupportedException();

        public Task<string> GetImagingDomainJoinBlobAsync(CancellationToken cancellationToken) => throw new NotSupportedException();
    }
}
