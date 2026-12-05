using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Maintenance;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Transport;
using Dms.Freeze.Core.Models;
using Org.BouncyCastle.Crypto.Generators;
using Org.BouncyCastle.Crypto.Parameters;
using Org.BouncyCastle.Crypto.Signers;
using Org.BouncyCastle.Security;
using Xunit;

namespace Dms.Agent.Tests.Protection;

/// <summary>Signs command envelopes the way the server does (Ed25519 over SHA-256 of the canonical envelope).</summary>
internal sealed class TestSigner
{
    private readonly Ed25519PrivateKeyParameters _private;
    private readonly byte[] _public;

    public TestSigner(string kid = "test-key")
    {
        Kid = kid;
        var generator = new Ed25519KeyPairGenerator();
        generator.Init(new Ed25519KeyGenerationParameters(new SecureRandom()));
        var pair = generator.GenerateKeyPair();
        _private = (Ed25519PrivateKeyParameters)pair.Private;
        _public = ((Ed25519PublicKeyParameters)pair.Public).GetEncoded();
    }

    public string Kid { get; }

    public KeysetKeyDto KeysetKey => new() { Kid = Kid, Alg = "Ed25519", Status = "active", PublicKeyBase64 = Convert.ToBase64String(_public) };

    public SignedCommandDto Sign(CommandEnvelopeDto envelope)
    {
        byte[] message = SHA256.HashData(Encoding.UTF8.GetBytes(CommandEnvelopeVerifier.CanonicalEnvelopeForSigning(envelope)));
        var signer = new Ed25519Signer();
        signer.Init(true, _private);
        signer.BlockUpdate(message, 0, message.Length);
        return new SignedCommandDto
        {
            Envelope = envelope,
            Signature = new SignatureDto { Kid = Kid, Alg = "Ed25519", Sig = Convert.ToBase64String(signer.GenerateSignature()) },
        };
    }
}

/// <summary>The server connection of a job processor, recorded.</summary>
internal sealed class FakeJobApi : IDeviceJobApi
{
    /// <summary>The id of this device; <c>null</c> (the default) skips the "signed for another device" check.</summary>
    public string? CurrentDeviceId { get; set; }

    public List<KeysetKeyDto> Keys { get; } = [];

    public List<string> Acks { get; } = [];

    public List<(string JobRunId, string Status, int? ExitCode, object? Payload, Dictionary<string, object?>? Meta)> Results { get; } = [];

    public Exception? ResultFailure { get; set; }

    public Task<List<KeysetKeyDto>> GetKeysetAsync(CancellationToken cancellationToken) => Task.FromResult(Keys.ToList());

    public Task AckAsync(string jobRunId, CancellationToken cancellationToken)
    {
        Acks.Add(jobRunId);
        return Task.CompletedTask;
    }

    public Task ResultAsync(string jobRunId, string status, int? exitCode, object? resultPayload, Dictionary<string, object?>? resultMeta, CancellationToken cancellationToken)
    {
        if (ResultFailure is not null)
        {
            throw ResultFailure;
        }

        Results.Add((jobRunId, status, exitCode, resultPayload, resultMeta));
        return Task.CompletedTask;
    }

    public JsonElement ResultJson(int index = 0) => JsonSerializer.SerializeToElement(Results[index].Payload, ApiJson.RequestOptions);
}

/// <summary>A job handler whose behaviour the test provides (stands in for the real installers and scripts, which must never run in a test).</summary>
internal sealed class StubJobHandler(string jobType, Func<CommandEnvelopeDto, (string Status, int ExitCode, object? Result)> behaviour) : IJobHandler
{
    public string JobType => jobType;

    public int Executions { get; private set; }

    public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        Executions++;
        return Task.FromResult(behaviour(envelope));
    }
}

public class JobProcessorProtectionTests
{
    private static readonly string[] ContractTypes =
    [
        "protection_set_mode", "protection_configure", "protection_status", "protection_diagnostics", "protection_maintenance",
        "protection_maintenance_cancel", "protection_engine_install", "protection_engine_uninstall", "protection_set_local_password",
        "power_action", "notify_users", "wake_on_lan",
    ];

    private static readonly string[] LegacyTypes =
    [
        "install_package", "uninstall_package", "install_msi", "uninstall_msi", "install_exe", "uninstall_exe", "install_custom",
        "install_archive", "uninstall_archive", "reconcile_software_inventory", "apply_policy", "run_command", "create_snapshot",
        "restore_snapshot", "update_agent", "uninstall_agent",
    ];

    private static JobProcessor CreateProcessor(
        TestEnv env, FakeJobApi api, IEnumerable<IJobHandler>? handlers = null, Func<bool>? bypass = null) =>
        new(api, new JobProcessorOptions
        {
            Runtime = env.Runtime,
            Handlers = handlers,
            SignatureBypassActive = bypass ?? (() => false),
            Maintenance = new MaintenanceOptions { AutoRun = false },
        });

    private static (string, int, object?) SoftwareResult(CommandEnvelopeDto _) => ("success", 0, new { StdOut = "installed", StdErr = string.Empty, command = "msiexec" });

    [Fact]
    public void EveryJobTypeOfTheContract_AndEveryLegacyOne_IsRegistered()
    {
        using var env = new TestEnv();
        JobProcessor processor = CreateProcessor(env, new FakeJobApi());

        foreach (string type in ContractTypes.Concat(LegacyTypes))
        {
            Assert.True(processor.Handlers.ContainsKey(type), $"no handler for {type}");
            Assert.Equal(type, processor.Handlers[type].JobType);
        }
    }

    [Theory]
    [InlineData("install_package")]
    [InlineData("uninstall_package")]
    [InlineData("install_msi")]
    [InlineData("uninstall_msi")]
    [InlineData("install_exe")]
    [InlineData("uninstall_exe")]
    [InlineData("install_archive")]
    [InlineData("uninstall_archive")]
    [InlineData("install_custom")]
    [InlineData("run_command")]
    [InlineData("update_agent")]
    public async Task ChangingJobs_OnAProtectedDevice_GetTheProtectionNotice_AndOtherwiseBehaveAsBefore(string jobType)
    {
        using var env = new TestEnv();
        var api = new FakeJobApi();
        JobProcessor processor = CreateProcessor(env, api, [new StubJobHandler(jobType, SoftwareResult)]);
        string commandId = Guid.NewGuid().ToString();

        await processor.ExecuteVerifiedAsync(Envelopes.Signed(jobType, new { package_id = "p1" }, commandId), CancellationToken.None);

        var posted = Assert.Single(api.Results);
        Assert.Equal(commandId, posted.JobRunId);
        Assert.Equal("success", posted.Status);
        Assert.Equal(0, posted.ExitCode);
        JsonElement result = api.ResultJson();
        JsonElement notice = result.GetProperty("protection_notice");
        Assert.Equal("changes_discarded_on_restart", notice.GetProperty("code").GetString());
        Assert.Equal("protected", notice.GetProperty("effective_state").GetString());
        Assert.Contains("discarded at the next restart", notice.GetProperty("message").GetString());

        // The rest of the result is exactly what the handler returned, with the same wire naming (web defaults: camelCase).
        Assert.Equal("installed", result.GetProperty("stdOut").GetString());
        Assert.Equal("msiexec", result.GetProperty("command").GetString());
        Assert.False(result.TryGetProperty("StdOut", out _));
    }

    [Fact]
    public async Task TheNotice_AlsoAccompaniesAFailedResult_AndKeepsItsStatusAndExitCode()
    {
        using var env = new TestEnv();
        var api = new FakeJobApi();
        JobProcessor processor = CreateProcessor(env, api, [new StubJobHandler("install_msi", _ => ("failed", 1603, new { error = "fatal error during installation" }))]);

        await processor.ExecuteVerifiedAsync(Envelopes.Signed("install_msi", new { }), CancellationToken.None);

        var posted = Assert.Single(api.Results);
        Assert.Equal("failed", posted.Status);
        Assert.Equal(1603, posted.ExitCode);
        Assert.Equal("fatal error during installation", api.ResultJson().GetProperty("error").GetString());
        Assert.True(api.ResultJson().TryGetProperty("protection_notice", out _));
    }

    [Theory]
    [InlineData("thawed")] // unprotected
    [InlineData("maintenance")] // thawed for a maintenance window
    [InlineData("unknown")] // cannot tell: no claim is made
    [InlineData("unsupported")]
    public async Task NoNotice_WhenTheSessionIsNotProtected(string situation)
    {
        using var env = new TestEnv(e =>
        {
            switch (situation)
            {
                case "thawed":
                    e.Engine.SessionThawed = true;
                    e.Engine.RequestedMode = RequestedMode.Thawed;
                    break;
                case "maintenance":
                    e.Engine.SessionThawed = true;
                    e.Engine.Session = new FakeSession { Id = Guid.NewGuid().ToString(), Phase = MaintenancePhase.Executing, PriorMode = RequestedMode.Frozen, StartedAt = e.Clock.Now, DeadlineAt = e.Clock.Now.AddHours(1) };
                    e.Engine.RequestedMode = RequestedMode.Maintenance;
                    break;
                case "unknown":
                    e.ReportSource = new ScriptedReportSource { Handler = _ => new ProtectionReport { Source = ReportSource.AgentProbe, EffectiveState = EffectiveState.Unknown } };
                    break;
                case "unsupported":
                    e.Engine.ProviderAvailable = false;
                    break;
            }
        });
        var api = new FakeJobApi();
        var original = new { StdOut = "x" };
        JobProcessor processor = CreateProcessor(env, api, [new StubJobHandler("install_msi", _ => ("success", 0, original))]);

        await processor.ExecuteVerifiedAsync(Envelopes.Signed("install_msi", new { }), CancellationToken.None);

        Assert.Same(original, Assert.Single(api.Results).Payload); // untouched
        Assert.False(api.ResultJson().TryGetProperty("protection_notice", out _));
    }

    [Fact]
    public async Task APartiallyProtectedDevice_GetsTheNoticeWithItsState()
    {
        using var env = new TestEnv(e => e.ReportSource = new ScriptedReportSource
        {
            Handler = _ => new ProtectionReport { Source = ReportSource.Engine, EffectiveState = EffectiveState.Partial, Engine = new EngineInfo { Installed = true, Reachable = true } },
        });
        var api = new FakeJobApi();
        JobProcessor processor = CreateProcessor(env, api, [new StubJobHandler("run_command", SoftwareResult)]);

        await processor.ExecuteVerifiedAsync(Envelopes.Signed("run_command", new { script = "x" }), CancellationToken.None);

        Assert.Equal("partial", api.ResultJson().GetProperty("protection_notice").GetProperty("effective_state").GetString());
    }

    [Theory]
    [InlineData("reconcile_software_inventory")]
    [InlineData("apply_policy")]
    [InlineData("create_snapshot")]
    public async Task JobsThatAreNotChanges_NeverGetANotice(string jobType)
    {
        using var env = new TestEnv();
        var api = new FakeJobApi();
        JobProcessor processor = CreateProcessor(env, api, [new StubJobHandler(jobType, SoftwareResult)]);

        await processor.ExecuteVerifiedAsync(Envelopes.Signed(jobType, new { }), CancellationToken.None);

        Assert.False(api.ResultJson().TryGetProperty("protection_notice", out _));
    }

    [Fact]
    public async Task TheStateForTheNotice_IsTheCachedReport_RefreshedOnlyWhenStale()
    {
        using var env = new TestEnv();
        var source = new ScriptedReportSource { Handler = _ => env.Engine.BuildReport() };
        env.ReportSource = source;
        env.RebuildRuntime();
        var api = new FakeJobApi();
        JobProcessor processor = CreateProcessor(env, api, [new StubJobHandler("install_msi", SoftwareResult)]);

        await env.Reports.CollectForCheckinAsync(CancellationToken.None); // the check-in that delivered the job
        env.Clock.Advance(TimeSpan.FromSeconds(10));
        await processor.ExecuteVerifiedAsync(Envelopes.Signed("install_msi", new { }), CancellationToken.None);
        Assert.Equal(1, source.Calls); // the check-in's report was reused

        env.Clock.Advance(TimeSpan.FromSeconds(40)); // now stale
        env.Engine.SessionThawed = true; // the device was thawed in the meantime
        env.Engine.RequestedMode = RequestedMode.Thawed;
        await processor.ExecuteVerifiedAsync(Envelopes.Signed("install_msi", new { }), CancellationToken.None);
        Assert.Equal(2, source.Calls); // refreshed ...
        Assert.False(api.ResultJson(1).TryGetProperty("protection_notice", out _)); // ... and the fresh state decided
    }

    [Fact]
    public async Task AFailureToDetermineTheState_NeverFailsTheJob()
    {
        using var env = new TestEnv(e => e.ReportSource = new ScriptedReportSource { Handler = _ => throw new InvalidOperationException("probe crashed") });
        var api = new FakeJobApi();
        JobProcessor processor = CreateProcessor(env, api, [new StubJobHandler("install_msi", SoftwareResult)]);

        await processor.ExecuteVerifiedAsync(Envelopes.Signed("install_msi", new { }), CancellationToken.None);

        var posted = Assert.Single(api.Results);
        Assert.Equal("success", posted.Status);
        Assert.False(api.ResultJson().TryGetProperty("protection_notice", out _));
    }

    [Theory]
    [InlineData("protection_set_mode")]
    [InlineData("protection_engine_uninstall")]
    [InlineData("power_action")]
    [InlineData("wake_on_lan")]
    public async Task WithTheSignatureBypassOn_ProtectionJobsAreRefused_AndNothingReachesTheEngine(string jobType)
    {
        using var env = new TestEnv();
        var api = new FakeJobApi();
        JobProcessor processor = CreateProcessor(env, api, bypass: () => true);

        await processor.ExecuteVerifiedAsync(Envelopes.Signed(jobType, new { mode = "thawed", action = "restart", targets = Array.Empty<object>() }), CancellationToken.None);

        var posted = Assert.Single(api.Results);
        Assert.Equal("failed", posted.Status);
        Assert.Equal("unauthorized", api.ResultJson().GetProperty("error_code").GetString());
        Assert.Empty(env.Engine.Calls);
        Assert.Empty(env.Processes.Requests);
    }

    [Fact]
    public async Task WithTheSignatureBypassOn_OtherJobsRunAsBefore()
    {
        using var env = new TestEnv();
        var api = new FakeJobApi();
        var handler = new StubJobHandler("run_command", SoftwareResult);
        JobProcessor processor = CreateProcessor(env, api, [handler], bypass: () => true);

        await processor.ExecuteVerifiedAsync(Envelopes.Signed("run_command", new { script = "x" }), CancellationToken.None);

        Assert.Equal(1, handler.Executions);
        Assert.Equal("success", Assert.Single(api.Results).Status);
    }

    [Fact]
    public async Task ADeferredResult_IsNotPosted_TheHandlerPostsItsOwnLater()
    {
        using var env = new TestEnv();
        var api = new FakeJobApi();
        var handler = new StubJobHandler("run_command", _ => (JobStatuses.Deferred, 0, null));
        JobProcessor processor = CreateProcessor(env, api, [handler]);

        await processor.ExecuteVerifiedAsync(Envelopes.Signed("run_command", new { }), CancellationToken.None);

        Assert.Equal(1, handler.Executions);
        Assert.Empty(api.Results);
    }

    [Fact]
    public async Task AnUnknownJobType_IsReportedAsUnsupported()
    {
        using var env = new TestEnv();
        var api = new FakeJobApi();
        JobProcessor processor = CreateProcessor(env, api);

        await processor.ExecuteVerifiedAsync(Envelopes.Signed("no_such_job", new { }), CancellationToken.None);

        Assert.Equal("failed", Assert.Single(api.Results).Status);
        Assert.Equal(ErrorCodes.Unsupported, api.ResultJson().GetProperty("error").GetString());
    }

    [Fact]
    public async Task TheEvidenceHash_IsTakenOverTheResultWithSecretsMasked()
    {
        using var env = new TestEnv();
        const string secret = "AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=";
        var api = new FakeJobApi();
        object result = new Dictionary<string, object?>
        {
            ["message"] = "ok",
            ["protection"] = JsonSerializer.SerializeToElement(new { recovery_key = new { key_id = "k1", secret_b64 = secret } }),
        };
        JobProcessor processor = CreateProcessor(env, api, [new StubJobHandler("protection_status", _ => ("success", 0, result))]);

        await processor.ExecuteVerifiedAsync(Envelopes.Signed("protection_status", new { }), CancellationToken.None);

        string expected = Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(ProtectionLogRedactor.Sanitize(JsonSerializer.Serialize(result))))).ToLowerInvariant();
        string unmasked = Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(JsonSerializer.Serialize(result)))).ToLowerInvariant();
        string actual = (string)api.Results[0].Meta!["stdout_sha256"]!;
        Assert.Equal(expected, actual);
        Assert.NotEqual(unmasked, actual);
    }

    [Fact]
    public async Task ProcessAsync_VerifiesTheSignature_AcknowledgesAndPostsTheEngineResult_EndToEnd()
    {
        using var env = new TestEnv();
        var signer = new TestSigner();
        var api = new FakeJobApi();
        api.Keys.Add(signer.KeysetKey);
        env.Engine.RecoveryKey = new RecoveryKeyReport { KeyId = "key-1", SecretB64 = "AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=" };
        JobProcessor processor = CreateProcessor(env, api);
        SignedCommandDto command = signer.Sign(Envelopes.Make("protection_set_mode", new { mode = "thawed", command_id = Envelopes.NewId() }));

        await processor.ProcessAsync([command], CancellationToken.None);

        Assert.Equal([command.Envelope.CommandId], api.Acks);
        var posted = Assert.Single(api.Results);
        Assert.Equal("success", posted.Status);
        JsonElement result = api.ResultJson();
        Assert.Equal("thawed", result.GetProperty("requested_mode").GetString());
        Assert.Equal("key-1", result.GetProperty("protection").GetProperty("recovery_key").GetProperty("key_id").GetString()); // delivered with the result
        Assert.Equal(RequestedMode.Thawed, env.Engine.RequestedMode);
    }

    [Fact]
    public async Task ProcessAsync_RejectsAForgedCommand_BeforeAnythingRuns()
    {
        using var env = new TestEnv();
        var signer = new TestSigner();
        var api = new FakeJobApi();
        api.Keys.Add(signer.KeysetKey);
        JobProcessor processor = CreateProcessor(env, api);
        SignedCommandDto signed = signer.Sign(Envelopes.Make("protection_set_mode", new { mode = "thawed" }));
        // Same signature, different payload: a man in the middle asking for something else.
        SignedCommandDto forged = new()
        {
            Envelope = Envelopes.Make("protection_set_mode", new { mode = "frozen" }),
            Signature = signed.Signature,
        };
        forged.Envelope.Payload["mode"] = "thawed_restarts";

        await processor.ProcessAsync([forged], CancellationToken.None);

        Assert.DoesNotContain("set_mode", env.Engine.Calls);
        Assert.Equal("failed", Assert.Single(api.Results).Status);
    }
}
