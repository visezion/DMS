using System.IO.Compression;
using System.Net;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Dms.Agent.Core.Jobs.Handlers;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Dms.Agent.Tests.Protection;
using Xunit;
using Xunit.Abstractions;

namespace Dms.Agent.Tests.Hardening;

/// <summary>Audit finding T8: the replay state survives a restart, bounded and expiring.</summary>
public sealed class PersistentReplayTests : IDisposable
{
    private static readonly DateTimeOffset T0 = new(2026, 12, 1, 10, 0, 0, TimeSpan.Zero);
    private readonly TempFolder _folder = new();
    private DateTimeOffset _now = T0;

    private ReplayProtector Create(int max = 2048, TimeSpan? retention = null) =>
        new(_folder.Combine("Security", "replay-state.json"), () => _now, max, retention);

    [Fact]
    public void ACapturedCommand_CannotBeReplayedByRestartingTheAgent()
    {
        Create().AssertNotReplay("cmd-1", "nonce-1", 5);

        ReplayProtector restarted = Create();

        Assert.Equal("E_REPLAY", Assert.Throws<InvalidOperationException>(() => restarted.AssertNotReplay("cmd-1", "nonce-1", 6)).Message);
        Assert.Throws<InvalidOperationException>(() => restarted.AssertNotReplay("cmd-9", "nonce-9", 5)); // the sequence floor survives too
        Assert.Equal(5, restarted.LastSequence);
        restarted.AssertNotReplay("cmd-2", "nonce-2", 6); // a genuinely new command is accepted
    }

    [Fact]
    public void WithoutAStorePath_ItBehavesAsBefore_InMemoryOnly()
    {
        var protector = new ReplayProtector();
        protector.AssertNotReplay("c1", "n1", 1);

        Assert.Throws<InvalidOperationException>(() => protector.AssertNotReplay("c1", "n1", 2));
        Assert.Throws<InvalidOperationException>(() => protector.AssertNotReplay("c2", "n2", 1));
        Assert.False(File.Exists(_folder.Combine("Security", "replay-state.json")));
    }

    [Fact]
    public void TheStore_IsBounded_OldestNoncesAreDropped_TheSequenceFloorStillHolds()
    {
        ReplayProtector protector = Create(max: 3);
        for (int i = 1; i <= 10; i++)
        {
            _now = _now.AddSeconds(1);
            protector.AssertNotReplay($"c{i}", $"n{i}", i);
        }

        string json = File.ReadAllText(_folder.Combine("Security", "replay-state.json"));
        using JsonDocument state = JsonDocument.Parse(json);
        Assert.Equal(3, state.RootElement.GetProperty("Entries").GetArrayLength());
        Assert.Throws<InvalidOperationException>(() => Create(max: 3).AssertNotReplay("c1", "n1", 1)); // the nonce was dropped, but the sequence floor still refuses the replay
        Assert.Throws<InvalidOperationException>(() => Create(max: 3).AssertNotReplay("fresh", "fresh", 4)); // and any old sequence
    }

    [Fact]
    public void Nonces_ExpireWithTheRetention()
    {
        Create(retention: TimeSpan.FromHours(1)).AssertNotReplay("c1", "n1", 1);
        _now = T0.AddHours(2);

        ReplayProtector later = Create(retention: TimeSpan.FromHours(1));

        // The nonce itself is forgotten; the monotonic sequence still refuses the old command.
        Assert.Throws<InvalidOperationException>(() => later.AssertNotReplay("c1", "n1", 1));
        later.AssertNotReplay("c3", "n3", 2);
        string json = File.ReadAllText(_folder.Combine("Security", "replay-state.json"));
        Assert.DoesNotContain("c1:n1", json);
    }

    [Fact]
    public void ADamagedStateFile_DoesNotCrashTheAgent_AndIsRewritten()
    {
        Directory.CreateDirectory(_folder.Combine("Security"));
        File.WriteAllText(_folder.Combine("Security", "replay-state.json"), "{ not json");

        ReplayProtector protector = Create();
        protector.AssertNotReplay("c1", "n1", 1);

        Assert.Throws<InvalidOperationException>(() => Create().AssertNotReplay("c1", "n1", 2));
    }

    public void Dispose() => _folder.Dispose();
}

/// <summary>Audit findings T4/T5: no signature bypass, and run_command is off unless a signed policy turns it on.</summary>
[Collection("EnvironmentSerial")]
public sealed class RunCommandPolicyTests : IDisposable
{
    private readonly EnvScope _env = new();
    private readonly TempFolder _folder = new();
    private readonly AgentPolicyStore _policy;
    private readonly List<string> _ran = [];

    public RunCommandPolicyTests()
    {
        _policy = new AgentPolicyStore(_folder.Combine("Security", "agent-policy.json"));
    }

    private string AuditPath => _folder.Combine("Security", "audit", "run-command.jsonl");

    private ScriptHandler Handler() => new(_policy, AuditPath, (script, _) =>
    {
        _ran.Add(script);
        return Task.FromResult((0, "hello out", "warn err"));
    });

    private static CommandEnvelopeDto Envelope(string script, string? hash = null) => Envelopes.Make(
        "run_command",
        hash is null ? new { script } : new { script, script_sha256 = hash });

    private static string Sha(string text) => Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(text))).ToLowerInvariant();

    [Fact]
    public async Task ByDefault_RunCommandIsOff_NothingRuns_AndTheRefusalIsAudited()
    {
        (string status, int exit, object? result) = await Handler().ExecuteAsync(Envelope("echo hi"), CancellationToken.None);

        Assert.Equal("failed", status);
        Assert.Equal(1, exit);
        Assert.Contains("run_command_disabled", JsonSerializer.Serialize(result));
        Assert.Empty(_ran);
        Assert.Contains("refused_disabled", File.ReadAllText(AuditPath));
    }

    [Fact]
    public async Task ASignedPolicyThatEnablesIt_AllowsExecution_WithFullAudit()
    {
        Assert.True(_policy.TryApply(new AgentPolicy { Version = 1, RunCommand = new RunCommandPolicy { Enabled = true } }, out _));
        CommandEnvelopeDto envelope = Envelope("echo hi");

        (string status, int exit, object? result) = await Handler().ExecuteAsync(envelope, CancellationToken.None);

        Assert.Equal("success", status);
        Assert.Equal(0, exit);
        Assert.Equal(["echo hi"], _ran);
        string audit = File.ReadAllLines(AuditPath).Single();
        using JsonDocument line = JsonDocument.Parse(audit);
        JsonElement root = line.RootElement;
        Assert.Equal("echo hi", root.GetProperty("script").GetString()); // the full command
        Assert.Equal(Sha("echo hi"), root.GetProperty("script_sha256").GetString());
        Assert.Equal(Sha("hello out"), root.GetProperty("stdout_sha256").GetString()); // the output hash
        Assert.Equal(Sha("warn err"), root.GetProperty("stderr_sha256").GetString());
        Assert.Equal(envelope.CommandId, root.GetProperty("command_id").GetString());
        Assert.Equal("success", root.GetProperty("outcome").GetString());
        string echoed = JsonSerializer.Serialize(result);
        Assert.Contains("echo hi", echoed);
        Assert.Contains(Sha("hello out"), echoed);
    }

    [Fact]
    public async Task TheAllowlist_OfTheSignedPolicy_RestrictsWhatRuns()
    {
        Assert.True(_policy.TryApply(new AgentPolicy
        {
            Version = 1,
            RunCommand = new RunCommandPolicy { Enabled = true, AllowlistSha256 = [Sha("ipconfig /all").ToUpperInvariant()] },
        }, out _));
        ScriptHandler handler = Handler();

        (string allowedStatus, _, _) = await handler.ExecuteAsync(Envelope("ipconfig /all"), CancellationToken.None);
        (string blockedStatus, _, object? blocked) = await handler.ExecuteAsync(Envelope("del /s /q C:\\"), CancellationToken.None);

        Assert.Equal("success", allowedStatus);
        Assert.Equal("failed", blockedStatus);
        Assert.Contains("not allowlisted", JsonSerializer.Serialize(blocked));
        Assert.Equal(["ipconfig /all"], _ran);
        Assert.Contains("refused_not_allowlisted", File.ReadAllText(AuditPath));
    }

    [Fact]
    public async Task AWrongScriptHash_IsRefused_EvenWhenEnabled()
    {
        Assert.True(_policy.TryApply(new AgentPolicy { Version = 1, RunCommand = new RunCommandPolicy { Enabled = true } }, out _));

        (string status, _, _) = await Handler().ExecuteAsync(Envelope("echo hi", hash: new string('a', 64)), CancellationToken.None);

        Assert.Equal("failed", status);
        Assert.Empty(_ran);
    }

    [Fact]
    public async Task TheEnvironmentVariable_CanOnlyRestrict_NeverEnable()
    {
        Assert.True(_policy.TryApply(new AgentPolicy { Version = 1, RunCommand = new RunCommandPolicy { Enabled = true } }, out _));
        Environment.SetEnvironmentVariable("DMS_RUN_COMMAND_ENABLED", "false");

        (string status, _, _) = await Handler().ExecuteAsync(Envelope("echo hi"), CancellationToken.None);

        Assert.Equal("failed", status);
        Assert.Empty(_ran);

        Environment.SetEnvironmentVariable("DMS_RUN_COMMAND_ENABLED", "true"); // enabling by environment does nothing
        var fresh = new AgentPolicyStore(_folder.Combine("other", "policy.json"));
        (string status2, _, _) = await new ScriptHandler(fresh, AuditPath, (_, _) => Task.FromResult((0, "", ""))).ExecuteAsync(Envelope("echo hi"), CancellationToken.None);
        Assert.Equal("failed", status2);
    }

    [Fact]
    public void ThePolicy_OnlyMovesForward_IsSanitised_AndSurvivesARestart()
    {
        Assert.True(_policy.TryApply(new AgentPolicy
        {
            Version = 3,
            DownloadOrigins = ["https://files.example.internal/some/path", "ftp://bad", "https://files.example.internal:443/x"],
            RunCommand = new RunCommandPolicy { Enabled = true, AllowlistSha256 = ["zz", new string('A', 64), new string('a', 64)] },
        }, out _));

        Assert.False(_policy.TryApply(new AgentPolicy { Version = 3 }, out string sameVersion));
        Assert.False(_policy.TryApply(new AgentPolicy { Version = 2 }, out _)); // no rollback to a looser policy
        Assert.Contains("not newer", sameVersion);
        Assert.False(_policy.TryApply(new AgentPolicy { Version = 9, Schema = "other" }, out _));

        var restarted = new AgentPolicyStore(_folder.Combine("Security", "agent-policy.json"));
        Assert.Equal(3, restarted.Current.Version);
        Assert.True(restarted.Current.RunCommand.Enabled);
        Assert.Equal([new string('a', 64)], restarted.Current.RunCommand.AllowlistSha256);
        Assert.Equal(["https://files.example.internal"], restarted.Current.DownloadOrigins);
    }

    [Fact]
    public async Task TheSetAgentPolicyJob_AppliesAPolicy_AndRefusesAnOlderOne()
    {
        var handler = new AgentPolicyHandler(_policy);

        (string ok, _, object? applied) = await handler.ExecuteAsync(Envelopes.Make("set_agent_policy", new { version = 5, run_command = new { enabled = true }, require_package_signature = true }), CancellationToken.None);
        (string stale, _, object? refused) = await handler.ExecuteAsync(Envelopes.Make("set_agent_policy", new { version = 4, run_command = new { enabled = false } }), CancellationToken.None);

        Assert.Equal("success", ok);
        Assert.Contains("\"version\":5", JsonSerializer.Serialize(applied));
        Assert.Equal("failed", stale);
        Assert.Contains("not newer", JsonSerializer.Serialize(refused));
        Assert.True(_policy.Current.RunCommand.Enabled);
        Assert.True(_policy.Current.RequirePackageSignature);
    }

    [Fact]
    public void TheSignatureBypassSwitch_DoesNotExistAnyMore()
    {
        Assert.False(CommandEnvelopeVerifier.SignatureBypassActive);
        Assert.Empty(typeof(CommandEnvelopeVerifier).Assembly.GetTypes()
            .SelectMany(t => t.GetFields(System.Reflection.BindingFlags.Static | System.Reflection.BindingFlags.Instance | System.Reflection.BindingFlags.NonPublic | System.Reflection.BindingFlags.Public))
            .Where(f => f.IsLiteral && f.GetRawConstantValue() is string value && value == "DMS_SIGNATURE_BYPASS"));
    }

    [Fact]
    public void WithTheBypassVariableSet_ACommandWithAnUnknownKeyIsStillRefused()
    {
        string? old = Environment.GetEnvironmentVariable("DMS_SIGNATURE_BYPASS");
        Environment.SetEnvironmentVariable("DMS_SIGNATURE_BYPASS", "true");
        try
        {
            var verifier = new CommandEnvelopeVerifier(new ReplayProtector());
            SignedCommandDto command = Envelopes.Signed("run_command", new { script = "echo x" });

            Assert.Equal(ErrorCodes.SigUnknownKid, Assert.Throws<InvalidOperationException>(() => verifier.Verify(command)).Message);
            Assert.Equal(ErrorCodes.SigUnknownKid, Assert.Throws<InvalidOperationException>(() => verifier.VerifySignatureOnly(command)).Message);
            Assert.False(CommandEnvelopeVerifier.SignatureBypassActive);
        }
        finally
        {
            Environment.SetEnvironmentVariable("DMS_SIGNATURE_BYPASS", old);
        }
    }

    public void Dispose()
    {
        _env.Dispose();
        _folder.Dispose();
    }
}

/// <summary>Audit finding T6: downloads need a hash, come from known origins and may carry an Ed25519 package signature.</summary>
[Collection("EnvironmentSerial")]
public sealed class DownloadSecurityTests : IDisposable
{
    private static readonly Uri Server = new("https://dms.example.internal/api/v1/");
    private readonly EnvScope _env = new();
    private readonly TempFolder _folder = new();
    private readonly RootKey _root = new("root-1");
    private readonly byte[] _content = Encoding.UTF8.GetBytes("pretend this is an installer " + new string('x', 5000));
    private string Sha => Convert.ToHexString(SHA256.HashData(_content)).ToLowerInvariant();

    [Theory]
    [InlineData("https://dms.example.internal/files/a.msi", true)]
    [InlineData("https://DMS.EXAMPLE.INTERNAL/files/a.msi", true)]
    [InlineData("https://dms.example.internal:443/files/a.msi", true)]
    [InlineData("https://files.allowed.example/pkg/a.msi", true)]
    [InlineData("https://evil.example/a.msi", false)]
    [InlineData("https://dms.example.internal.evil.example/a.msi", false)]
    [InlineData("https://dms.example.internal:8443/a.msi", false)]
    [InlineData("http://dms.example.internal/files/a.msi", false)]
    [InlineData("http://files.allowed.example/a.msi", false)]
    [InlineData("ftp://dms.example.internal/a.msi", false)]
    [InlineData("https://user:pw@dms.example.internal/a.msi", false)]
    [InlineData("\\\\server\\share\\a.msi", false)]
    [InlineData("file:///C:/a.msi", false)]
    [InlineData("", false)]
    public void ValidateUrl_Matrix(string url, bool allowed)
    {
        Func<Uri> act = () => DownloadGuard.ValidateUrl(url, Server, ["https://files.allowed.example"], labOverride: false);

        if (allowed)
        {
            Assert.NotNull(act());
        }
        else
        {
            Assert.IsType<DownloadRefusedException>(Record.Exception(() => act()));
        }
    }

    [Fact]
    public void PlainHttp_ToTheDmsServer_IsOnlyAcceptedWithTheLabOverride_AndLoopbackIsAlwaysFine()
    {
        var httpServer = new Uri("http://172.16.43.163/DMS/backend/public/api/v1/");
        Assert.IsType<DownloadRefusedException>(Record.Exception(() => DownloadGuard.ValidateUrl("http://172.16.43.163/files/a.msi", httpServer, [], false)));
        Assert.NotNull(DownloadGuard.ValidateUrl("http://172.16.43.163/files/a.msi", httpServer, [], true));
        Assert.IsType<DownloadRefusedException>(Record.Exception(() => DownloadGuard.ValidateUrl("http://other.example/a.msi", httpServer, ["http://other.example"], true)));
        Assert.NotNull(DownloadGuard.ValidateUrl("http://localhost:8080/a.msi", new Uri("http://localhost:8080/api/"), [], false));
    }

    [Theory]
    [InlineData("", "E_SHA256_REQUIRED")]
    [InlineData("   ", "E_SHA256_REQUIRED")]
    [InlineData("abc", "E_SHA256_REQUIRED")]
    [InlineData("zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz", "E_SHA256_REQUIRED")]
    public void AnEmptyOrMalformedHash_IsRefused_NotSkipped(string sha, string code)
    {
        Assert.Equal(code, Assert.Throws<DownloadRefusedException>(() => DownloadGuard.RequireSha256(sha)).Code);
        Assert.Equal(new string('a', 64), DownloadGuard.RequireSha256("  " + new string('A', 64) + " "));
    }

    // ---- resumable (Imaging) downloads ----------------------------------------------------------------------------------

    private const int Chunk = 1024;

    private IReadOnlyList<string> ChunkHashes(byte[] data) =>
        Enumerable.Range(0, (data.Length + Chunk - 1) / Chunk).Select(i => Convert.ToHexString(SHA256.HashData(data.AsSpan(i * Chunk, Math.Min(Chunk, data.Length - (i * Chunk)))))).ToArray();

    /// <summary>Serves _content with Range support; while <paramref name="corruptOnce"/> is true the next answer is damaged (once).</summary>
    private FakeServer RangeServer(List<long> starts, System.Runtime.CompilerServices.StrongBox<bool>? corruptOnce = null)
    {
        return new FakeServer(request =>
        {
            long start = request.Headers.Range?.Ranges.First().From ?? 0;
            starts.Add(start);
            byte[] body = _content[(int)start..];
            if (corruptOnce is { Value: true } && body.Length > Chunk + 10)
            {
                body = (byte[])body.Clone();
                body[Chunk + 10] ^= 0xFF;
                corruptOnce.Value = false;
            }

            var response = new HttpResponseMessage(start > 0 ? System.Net.HttpStatusCode.PartialContent : System.Net.HttpStatusCode.OK) { Content = new ByteArrayContent(body) };
            if (start > 0)
            {
                response.Content.Headers.ContentRange = new System.Net.Http.Headers.ContentRangeHeaderValue(start, _content.Length - 1, _content.Length);
            }

            return response;
        });
    }

    [Fact]
    public async Task A_resumable_download_continues_from_the_verified_part_with_a_range_request()
    {
        string target = _folder.Combine("img", "image.wim");
        Directory.CreateDirectory(Path.GetDirectoryName(target)!);
        // An earlier attempt left two good chunks and half of the third.
        File.WriteAllBytes(target + ".part", _content[..(2 * Chunk + 300)]);
        var starts = new List<long>();
        var fetcher = new ArtifactFetcher(Context(), (_, _) => RangeServer(starts));

        string sha = await fetcher.DownloadResumableAsync(Server + "imaging/files/x/download", target, Sha, _content.Length, Chunk, ChunkHashes(_content), null, CancellationToken.None);

        Assert.Equal(Sha, sha);
        Assert.Equal(_content, File.ReadAllBytes(target));
        Assert.False(File.Exists(target + ".part"));
        Assert.Equal(new long[] { 2 * Chunk }, starts); // the unverified half chunk was dropped, the rest resumed
    }

    [Fact]
    public async Task A_damaged_chunk_is_downloaded_again_and_a_damaged_part_file_is_cut_back()
    {
        string target = _folder.Combine("img2", "image.wim");
        Directory.CreateDirectory(Path.GetDirectoryName(target)!);
        byte[] damaged = _content[..(3 * Chunk)];
        damaged[Chunk + 5] ^= 0x01;
        File.WriteAllBytes(target + ".part", damaged);
        Assert.Equal(Chunk, ArtifactFetcher.VerifiedPrefix(target + ".part", Chunk, ChunkHashes(_content)));

        var starts = new List<long>();
        var corrupt = new System.Runtime.CompilerServices.StrongBox<bool>(true);
        var fetcher = new ArtifactFetcher(Context(), (_, _) => RangeServer(starts, corrupt));
        string sha = await fetcher.DownloadResumableAsync(Server + "imaging/files/x/download", target, Sha, _content.Length, Chunk, ChunkHashes(_content), null, CancellationToken.None);

        Assert.Equal(Sha, sha);
        Assert.Equal(_content, File.ReadAllBytes(target));
        Assert.Equal(2, starts.Count); // the corrupted first answer was detected at its chunk and fetched again from there
    }

    [Fact]
    public async Task A_resumable_download_refuses_another_origin_and_a_wrong_chunk_list()
    {
        var fetcher = new ArtifactFetcher(Context(), (_, _) => RangeServer([]));
        await Assert.ThrowsAsync<DownloadRefusedException>(() => fetcher.DownloadResumableAsync("https://evil.example/x.wim", _folder.Combine("x.wim"), Sha, _content.Length, Chunk, ChunkHashes(_content), null, CancellationToken.None));
        await Assert.ThrowsAsync<DownloadRefusedException>(() => fetcher.DownloadResumableAsync(Server + "x", _folder.Combine("y.wim"), Sha, _content.Length, Chunk, ["only-one"], null, CancellationToken.None));
    }

    [Fact]
    public async Task A_resumable_download_that_keeps_getting_an_empty_answer_fails_instead_of_looping()
    {
        int requests = 0;
        var server = new FakeServer(_ =>
        {
            requests++;
            return new HttpResponseMessage(HttpStatusCode.OK) { Content = new ByteArrayContent([]) };
        });
        var fetcher = new ArtifactFetcher(Context(), (_, _) => server);

        var ex = await Assert.ThrowsAsync<DownloadRefusedException>(() => fetcher.DownloadResumableAsync(Server + "imaging/files/x/download", _folder.Combine("e", "x.wim"), Sha, _content.Length, Chunk, ChunkHashes(_content), null, CancellationToken.None, maxConsecutiveErrors: 0));

        Assert.Equal("E_DOWNLOAD_FAILED", ex.Code);
        Assert.Equal(1, requests);
    }

    [Fact]
    public async Task A_206_for_another_range_than_the_requested_one_restarts_the_download_from_zero()
    {
        string target = _folder.Combine("r", "image.wim");
        Directory.CreateDirectory(Path.GetDirectoryName(target)!);
        File.WriteAllBytes(target + ".part", _content[..(2 * Chunk)]);
        var starts = new List<long>();
        var server = new FakeServer(request =>
        {
            long start = request.Headers.Range?.Ranges.First().From ?? 0;
            starts.Add(start);
            // The first answer claims bytes 0.. although bytes 2048.. were asked for: it must not be appended.
            var response = new HttpResponseMessage(start > 0 ? HttpStatusCode.PartialContent : HttpStatusCode.OK) { Content = new ByteArrayContent(_content) };
            if (start > 0)
            {
                response.Content.Headers.ContentRange = new System.Net.Http.Headers.ContentRangeHeaderValue(0, _content.Length - 1, _content.Length);
            }

            return response;
        });
        var fetcher = new ArtifactFetcher(Context(), (_, _) => server);

        string sha = await fetcher.DownloadResumableAsync(Server + "imaging/files/x/download", target, Sha, _content.Length, Chunk, ChunkHashes(_content), null, CancellationToken.None);

        Assert.Equal(Sha, sha);
        Assert.Equal(_content, File.ReadAllBytes(target));
        Assert.Equal(new long[] { 2 * Chunk, 0 }, starts);
    }

    [Fact]
    public async Task A_resumable_download_fails_fast_on_a_redirect_and_refuses_an_implausible_chunk_size()
    {
        int requests = 0;
        var server = new FakeServer(_ =>
        {
            requests++;
            var redirect = new HttpResponseMessage(HttpStatusCode.Found);
            redirect.Headers.Location = new Uri("https://elsewhere.example/x.wim");
            return redirect;
        });
        var fetcher = new ArtifactFetcher(Context(), (_, _) => server);

        var ex = await Assert.ThrowsAsync<DownloadRefusedException>(() => fetcher.DownloadResumableAsync(Server + "imaging/files/x/download", _folder.Combine("d", "x.wim"), Sha, _content.Length, Chunk, ChunkHashes(_content), null, CancellationToken.None));
        Assert.Equal("E_DOWNLOAD_REDIRECT", ex.Code);
        Assert.Equal(1, requests);

        var tooBig = await Assert.ThrowsAsync<DownloadRefusedException>(() => fetcher.DownloadResumableAsync(Server + "x", _folder.Combine("d", "y.wim"), Sha, _content.Length, 300 * 1024 * 1024, ["h"], null, CancellationToken.None));
        Assert.Equal("E_DOWNLOAD_SPEC", tooBig.Code);
        var tooSmall = await Assert.ThrowsAsync<DownloadRefusedException>(() => fetcher.DownloadResumableAsync(Server + "x", _folder.Combine("d", "z.wim"), Sha, 4096, 100, Enumerable.Repeat("h", 41).ToArray(), null, CancellationToken.None));
        Assert.Equal("E_DOWNLOAD_SPEC", tooSmall.Code);
        Assert.Equal(1, requests);
    }

    private AgentSecurityContext Context(Action<AgentPolicy>? configure = null, bool pinRoot = true)
    {
        string baseDir = _folder.Combine("BaseDir");
        Directory.CreateDirectory(baseDir);
        if (pinRoot)
        {
            File.WriteAllText(Path.Combine(baseDir, "trust-bundle.json"), JsonSerializer.Serialize(_root.Bundle()));
        }

        File.WriteAllText(_folder.Combine("DMS", "api-base-url.txt"), Server.ToString().Replace("/api/v1/", "/api/v1"));
        AgentBootstrapConfiguration bootstrap = AgentBootstrapConfiguration.Load(_folder.Path, baseDir);
        AgentSecurityContext context = AgentSecurityContext.Create(bootstrap, new FakeProtector(), useDefaultHardening: false);
        if (configure is not null)
        {
            var policy = new AgentPolicy { Version = 1 };
            configure(policy);
            Assert.True(context.Policy.TryApply(policy, out _));
        }

        return context;
    }

    public DownloadSecurityTests()
    {
        Directory.CreateDirectory(_folder.Combine("DMS"));
    }

    private sealed class FakeServer(Func<HttpRequestMessage, HttpResponseMessage> respond) : HttpMessageHandler
    {
        public List<Uri> Requested { get; } = [];

        protected override Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken)
        {
            Requested.Add(request.RequestUri!);
            return Task.FromResult(respond(request));
        }
    }

    private ArtifactFetcher Fetcher(AgentSecurityContext context, FakeServer server) => new(context, (_, _) => server);

    private HttpResponseMessage Ok() => new(HttpStatusCode.OK) { Content = new ByteArrayContent(_content) };

    [Fact]
    public async Task ADownload_WithTheRightHash_IsAccepted_AndWithoutASignatureItStaysUnsigned()
    {
        AgentSecurityContext context = Context();
        var server = new FakeServer(_ => Ok());

        ArtifactFetcher.Result result = await Fetcher(context, server).DownloadAsync(
            "https://dms.example.internal/files/a.msi", _folder.Combine("out", "a.msi"), Sha, "a.msi", null, agentUpdate: false, CancellationToken.None);

        Assert.Equal(Sha, result.Sha256);
        Assert.Equal(PackageSignatureState.Absent, result.Signature);
        Assert.Equal(_content, File.ReadAllBytes(result.Path));
    }

    [Fact]
    public async Task AWrongHash_DeletesTheFile_AndRefuses()
    {
        AgentSecurityContext context = Context();
        string target = _folder.Combine("out", "a.msi");

        DownloadRefusedException error = await Assert.ThrowsAsync<DownloadRefusedException>(() => Fetcher(context, new FakeServer(_ => Ok())).DownloadAsync(
            "https://dms.example.internal/files/a.msi", target, new string('0', 64), "a.msi", null, false, CancellationToken.None));

        Assert.Equal("E_SHA256_MISMATCH", error.Code);
        Assert.False(File.Exists(target));
    }

    [Fact]
    public async Task AnEmptyHash_IsRefusedBeforeAnythingIsRequested()
    {
        AgentSecurityContext context = Context();
        var server = new FakeServer(_ => Ok());

        DownloadRefusedException error = await Assert.ThrowsAsync<DownloadRefusedException>(() => Fetcher(context, server).DownloadAsync(
            "https://dms.example.internal/files/a.msi", _folder.Combine("out", "a.msi"), "", "a.msi", null, false, CancellationToken.None));

        Assert.Equal("E_SHA256_REQUIRED", error.Code);
        Assert.Empty(server.Requested);
        Assert.Contains(context.Events.Pending(), e => e.Kind == "download_refused");
    }

    [Fact]
    public async Task AnUnknownOrigin_IsRefusedBeforeAnythingIsRequested_UntilTheSignedPolicyAllowsIt()
    {
        var server = new FakeServer(_ => Ok());
        AgentSecurityContext context = Context();

        DownloadRefusedException error = await Assert.ThrowsAsync<DownloadRefusedException>(() => Fetcher(context, server).DownloadAsync(
            "https://cdn.vendor.example/a.msi", _folder.Combine("out", "a.msi"), Sha, "a.msi", null, false, CancellationToken.None));
        Assert.Equal("E_ORIGIN_NOT_ALLOWED", error.Code);
        Assert.Empty(server.Requested);

        Assert.True(context.Policy.TryApply(new AgentPolicy { Version = 7, DownloadOrigins = ["https://cdn.vendor.example"] }, out _));
        ArtifactFetcher.Result ok = await Fetcher(context, server).DownloadAsync(
            "https://cdn.vendor.example/a.msi", _folder.Combine("out", "a.msi"), Sha, "a.msi", null, false, CancellationToken.None);
        Assert.Equal(Sha, ok.Sha256);
    }

    [Fact]
    public async Task ARedirectToAnotherOrigin_IsRefused_ASameOriginRedirectIsFollowed()
    {
        AgentSecurityContext context = Context();
        var evil = new FakeServer(request =>
        {
            var response = new HttpResponseMessage(HttpStatusCode.Redirect);
            response.Headers.Location = new Uri("https://evil.example/payload.msi");
            return response;
        });
        await Assert.ThrowsAsync<DownloadRefusedException>(() => Fetcher(context, evil).DownloadAsync(
            "https://dms.example.internal/files/a.msi", _folder.Combine("out", "a.msi"), Sha, "a.msi", null, false, CancellationToken.None));
        Assert.Single(evil.Requested); // the evil origin was never contacted

        var local = new FakeServer(request => request.RequestUri!.AbsolutePath == "/files/a.msi"
            ? new HttpResponseMessage(HttpStatusCode.Redirect) { Headers = { Location = new Uri("/files/real.msi", UriKind.Relative) } }
            : Ok());
        ArtifactFetcher.Result result = await Fetcher(context, local).DownloadAsync(
            "https://dms.example.internal/files/a.msi", _folder.Combine("out", "b.msi"), Sha, "b.msi", null, false, CancellationToken.None);
        Assert.Equal(Sha, result.Sha256);
        Assert.Equal(2, local.Requested.Count);
    }

    [Fact]
    public async Task APackageSignature_ByThePinnedRoot_IsVerified_AWrongOneIsRefused_AndTheFileIsRemoved()
    {
        AgentSecurityContext context = Context();
        string good = _root.Sign(PackageSignature.SigningText(Sha, "a.msi"));
        string forged = new RootKey("root-1").Sign(PackageSignature.SigningText(Sha, "a.msi"));
        string forOtherFile = _root.Sign(PackageSignature.SigningText(Sha, "other.msi"));

        ArtifactFetcher.Result ok = await Fetcher(context, new FakeServer(_ => Ok())).DownloadAsync(
            "https://dms.example.internal/files/a.msi", _folder.Combine("out", "a.msi"), Sha, "a.msi", good, false, CancellationToken.None);
        Assert.Equal(PackageSignatureState.Verified, ok.Signature);

        foreach (string bad in new[] { forged, forOtherFile, "not-base64!", Convert.ToBase64String(new byte[64]) })
        {
            string target = _folder.Combine("out", "bad.msi");
            DownloadRefusedException error = await Assert.ThrowsAsync<DownloadRefusedException>(() => Fetcher(context, new FakeServer(_ => Ok())).DownloadAsync(
                "https://dms.example.internal/files/a.msi", target, Sha, "a.msi", bad, false, CancellationToken.None));
            Assert.Equal("E_PACKAGE_SIGNATURE_INVALID", error.Code);
            Assert.False(File.Exists(target));
        }
    }

    [Fact]
    public void ASignature_WithNoKeyToCheckItAgainst_IsUnverifiable_NotInvalid()
    {
        // Lab finding E-lab-3: an agent that had not pinned the root refused every root-signed package as "invalid" and could not take the fix.
        string signature = _root.Sign(PackageSignature.SigningText(Sha, "a.msi"));

        Assert.Equal(PackageSignatureState.Unverifiable, PackageSignature.Verify(Sha, "a.msi", signature, Array.Empty<byte[]>()));
        Assert.Equal(PackageSignatureState.Absent, PackageSignature.Verify(Sha, "a.msi", null, Array.Empty<byte[]>()));
    }

    [Fact]
    public async Task WhenThePolicyRequiresSignatures_AnUnsignedPackageIsRefused()
    {
        AgentSecurityContext context = Context(p => p.RequirePackageSignature = true);

        DownloadRefusedException error = await Assert.ThrowsAsync<DownloadRefusedException>(() => Fetcher(context, new FakeServer(_ => Ok())).DownloadAsync(
            "https://dms.example.internal/files/a.msi", _folder.Combine("out", "a.msi"), Sha, "a.msi", null, false, CancellationToken.None));

        Assert.Equal("E_PACKAGE_SIGNATURE_REQUIRED", error.Code);
    }

    [Fact]
    public async Task APolicySigningKey_VerifiesSoftwarePackages_ButNeverAnAgentUpdate()
    {
        var packageKey = new RootKey("pkg");
        AgentSecurityContext context = Context(p => p.PackageSigningKeys = [new PackageSigningKeyPolicy { Kid = "pkg", PublicKeyBase64 = packageKey.PublicKeyBase64 }]);
        string signature = packageKey.Sign(PackageSignature.SigningText(Sha, "a.msi"));

        ArtifactFetcher.Result software = await Fetcher(context, new FakeServer(_ => Ok())).DownloadAsync(
            "https://dms.example.internal/files/a.msi", _folder.Combine("out", "a.msi"), Sha, "a.msi", signature, agentUpdate: false, CancellationToken.None);
        Assert.Equal(PackageSignatureState.Verified, software.Signature);

        DownloadRefusedException update = await Assert.ThrowsAsync<DownloadRefusedException>(() => Fetcher(context, new FakeServer(_ => Ok())).DownloadAsync(
            "https://dms.example.internal/files/a.msi", _folder.Combine("out", "u.msi"), Sha, "a.msi", signature, agentUpdate: true, CancellationToken.None));
        Assert.Equal("E_PACKAGE_SIGNATURE_INVALID", update.Code); // an agent update is only ever trusted through the pinned root
    }

    [Fact]
    public async Task TheMeasuredDownload_AppliesTheUrlRules_ButLeavesTheHashToTheCaller()
    {
        AgentSecurityContext context = Context();

        ArtifactFetcher.Result result = await Fetcher(context, new FakeServer(_ => Ok())).DownloadMeasuredAsync(
            "https://dms.example.internal/engine.zip", _folder.Combine("out", "engine.zip"), CancellationToken.None);
        Assert.Equal(Sha, result.Sha256);

        await Assert.ThrowsAsync<DownloadRefusedException>(() => Fetcher(context, new FakeServer(_ => Ok())).DownloadMeasuredAsync(
            "https://evil.example/engine.zip", _folder.Combine("out", "engine2.zip"), CancellationToken.None));
    }

    public void Dispose()
    {
        _env.Dispose();
        _folder.Dispose();
    }
}

/// <summary>Audit finding T7: a verified, staged update with an automatic rollback and no execution-policy bypass.</summary>
[Collection("EnvironmentSerial")]
public sealed class AgentUpdateTests : IDisposable
{
    private readonly EnvScope _env = new();
    private readonly TempFolder _folder = new();
    private readonly RootKey _root = new("root-1");
    private readonly RecordingLauncher _launcher = new();

    private sealed class RecordingLauncher : IUpdateLauncher
    {
        public List<AgentUpdatePlan> Encoded { get; } = [];

        public void Launch(AgentUpdatePlan plan) => Encoded.Add(plan);
    }

    private sealed class ZipServer(byte[] content) : HttpMessageHandler
    {
        protected override Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken) =>
            Task.FromResult(new HttpResponseMessage(HttpStatusCode.OK) { Content = new ByteArrayContent(content) });
    }

    private static byte[] BuildZip(bool complete = true, string agentFolder = "agent")
    {
        using var stream = new MemoryStream();
        using (var zip = new ZipArchive(stream, ZipArchiveMode.Create, leaveOpen: true))
        {
            foreach (string file in complete ? AgentPackageLayout.RequiredFiles : ["Dms.Agent.Service.exe"])
            {
                ZipArchiveEntry entry = zip.CreateEntry($"{agentFolder}/{file}".TrimStart('/'));
                using var writer = new StreamWriter(entry.Open());
                writer.Write("content of " + file);
            }

            ZipArchiveEntry script = zip.CreateEntry("installer/windows-service-install.ps1");
            using var scriptWriter = new StreamWriter(script.Open());
            scriptWriter.Write("Write-Host 'a script from the package that must never be run by the updater'");
        }

        return stream.ToArray();
    }

    private (AgentUpdateHandler Handler, string Updates, string Install, AgentSecurityContext Context) Create(byte[] zip, Action<AgentPolicy>? policy = null)
    {
        string baseDir = _folder.Combine("BaseDir");
        Directory.CreateDirectory(baseDir);
        Directory.CreateDirectory(_folder.Combine("DMS"));
        File.WriteAllText(Path.Combine(baseDir, "trust-bundle.json"), JsonSerializer.Serialize(_root.Bundle()));
        File.WriteAllText(_folder.Combine("DMS", "api-base-url.txt"), "https://dms.example.internal/api/v1");
        AgentSecurityContext context = AgentSecurityContext.Create(AgentBootstrapConfiguration.Load(_folder.Path, baseDir), new FakeProtector(), useDefaultHardening: false);
        if (policy is not null)
        {
            var p = new AgentPolicy { Version = 1 };
            policy(p);
            context.Policy.TryApply(p, out _);
        }

        string updates = _folder.Combine("Updates");
        string install = _folder.Combine("Program Files", "DMS Agent");
        Directory.CreateDirectory(install);
        // The handler downloads through the fetcher; the test injects the HTTP handler through the context-bound factory below.
        var handler = new AgentUpdateHandler(() => context, _launcher, updates, install, (_, _) => new ZipServer(zip));
        return (handler, updates, install, context);
    }

    private static string Sha(byte[] content) => Convert.ToHexString(SHA256.HashData(content)).ToLowerInvariant();

    private static CommandEnvelopeDto Envelope(byte[] zip, string? sha = null, string? signature = null, string url = "https://dms.example.internal/files/dms-agent.zip") =>
        Envelopes.Make("update_agent", new Dictionary<string, object?>
        {
            ["download_url"] = url,
            ["sha256"] = sha ?? Sha(zip),
            ["file_name"] = "dms-agent.zip",
            ["package_signature"] = signature,
        });

    [Fact]
    public async Task AValidSignedPackage_IsVerifiedFirst_ThenStaged_WithoutRunningAnythingFromThePackage()
    {
        byte[] zip = BuildZip();
        string signature = _root.Sign(PackageSignature.SigningText(Sha(zip), "dms-agent.zip"));
        var (handler, updates, install, _) = Create(zip);

        (string status, _, object? result) = await handler.ExecuteAsync(Envelope(zip, signature: signature), CancellationToken.None);

        Assert.Equal("success", status);
        string json = JsonSerializer.Serialize(result);
        Assert.Contains("\"signature\":\"verified\"", json);
        Assert.Single(_launcher.Encoded);
        AgentUpdatePlan plan = _launcher.Encoded.Single();
        string planJson = UpdatePlanFile.From(plan).ToJson();
        Assert.DoesNotContain("ExecutionPolicy", planJson);
        Assert.Equal(install, plan.InstallDirectory);
        Assert.Contains("DMSAgent", planJson);
        Assert.Contains("DMS Agent", planJson); // both service names
        Assert.True(File.Exists(Path.Combine(updates, "pending-update.json")));
    }

    [Fact]
    public async Task AnEmptyHash_AWrongHash_AnUnknownOrigin_OrABadSignature_StageNothing()
    {
        byte[] zip = BuildZip();
        var (handler, _, _, _) = Create(zip);

        (string emptyHash, _, object? emptyResult) = await handler.ExecuteAsync(Envelope(zip, sha: ""), CancellationToken.None);
        (string wrongHash, _, _) = await handler.ExecuteAsync(Envelope(zip, sha: new string('0', 64)), CancellationToken.None);
        (string wrongOrigin, _, object? originResult) = await handler.ExecuteAsync(Envelope(zip, url: "https://evil.example/dms-agent.zip"), CancellationToken.None);
        (string badSignature, _, object? sigResult) = await handler.ExecuteAsync(Envelope(zip, signature: new RootKey("root-1").Sign("x")), CancellationToken.None);

        Assert.All(new[] { emptyHash, wrongHash, wrongOrigin, badSignature }, s => Assert.Equal("failed", s));
        Assert.Contains("E_SHA256_REQUIRED", JsonSerializer.Serialize(emptyResult));
        Assert.Contains("E_ORIGIN_NOT_ALLOWED", JsonSerializer.Serialize(originResult));
        Assert.Contains("E_PACKAGE_SIGNATURE_INVALID", JsonSerializer.Serialize(sigResult));
        Assert.Empty(_launcher.Encoded);
    }

    [Fact]
    public async Task WhenThePolicyRequiresSignatures_AnUnsignedUpdateIsRefused()
    {
        byte[] zip = BuildZip();
        var (handler, _, _, _) = Create(zip, p => p.RequirePackageSignature = true);

        (string status, _, object? result) = await handler.ExecuteAsync(Envelope(zip), CancellationToken.None);

        Assert.Equal("failed", status);
        Assert.Contains("E_PACKAGE_SIGNATURE_REQUIRED", JsonSerializer.Serialize(result));
        Assert.Empty(_launcher.Encoded);
    }

    [Fact]
    public async Task AnIncompletePackage_IsRefusedBeforeTheSwap()
    {
        byte[] zip = BuildZip(complete: false);
        var (handler, _, _, _) = Create(zip);

        (string status, _, object? result) = await handler.ExecuteAsync(Envelope(zip), CancellationToken.None);

        Assert.Equal("failed", status);
        Assert.Contains("incomplete", JsonSerializer.Serialize(result));
        Assert.Contains("Dms.Agent.Core.dll", JsonSerializer.Serialize(result));
        Assert.Empty(_launcher.Encoded);
    }

    [Fact]
    public void TheNewVersion_ConfirmsItsHealthAfterACheckin_AndTheOutcomeIsCollectedOnce()
    {
        var state = new AgentUpdateState(_folder.Combine("Updates"));
        Assert.False(state.MarkHealthyIfPending("2.0.0")); // nothing pending: nothing is written

        state.WritePending(new AgentUpdatePlan
        {
            PendingId = "pid-1",
            InstallDirectory = "i",
            SourceDirectory = "s",
            BackupDirectory = "b",
            HealthPath = state.HealthPath,
            ResultPath = state.ResultPath,
        });
        Assert.True(state.MarkHealthyIfPending("2.0.0"));
        using JsonDocument health = JsonDocument.Parse(File.ReadAllText(state.HealthPath));
        Assert.Equal("pid-1", health.RootElement.GetProperty("pending_id").GetString()); // what the updater waits for

        Assert.Null(state.CollectOutcome());
        File.WriteAllText(state.ResultPath, """{"pending_id":"pid-1","status":"rolled_back","detail":"service did not start"}""");
        AgentUpdateState.UpdateOutcome? outcome = state.CollectOutcome();
        Assert.Equal("rolled_back", outcome!.Status);
        Assert.Equal("service did not start", outcome.Detail);
        Assert.False(File.Exists(state.PendingPath));
        Assert.Null(state.CollectOutcome());
    }

    [Fact]
    public void ThePackageLayout_IsFoundInTheAgentFolderOrTheRoot()
    {
        string withFolder = _folder.Combine("a");
        Directory.CreateDirectory(Path.Combine(withFolder, "agent"));
        File.WriteAllText(Path.Combine(withFolder, "agent", "Dms.Agent.Service.exe"), "x");
        string flat = _folder.Combine("b");
        Directory.CreateDirectory(flat);
        File.WriteAllText(Path.Combine(flat, "Dms.Agent.Service.exe"), "x");

        Assert.Equal(Path.Combine(withFolder, "agent"), AgentPackageLayout.FindAgentRoot(withFolder));
        Assert.Equal(flat, AgentPackageLayout.FindAgentRoot(flat));
        Assert.Null(AgentPackageLayout.FindAgentRoot(_folder.Combine("nothing")));
    }

    public void Dispose()
    {
        _env.Dispose();
        _folder.Dispose();
    }
}
