using System.Net;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Xunit;

namespace Dms.Agent.Tests.Hardening;

/// <summary>The ordered endpoint list (primary server, relays): order, back-off, rewriting without breaking the device signature.</summary>
public sealed class FailoverEndpointsTests
{
    private static readonly Uri Primary = new("https://dms.example.internal/api/v1/");
    private static readonly Uri RelayA = new("https://relay-a.branch.example:8443/");
    private static readonly Uri RelayB = new("https://relay-b.branch.example/");
    private DateTimeOffset _now = new(2026, 12, 1, 10, 0, 0, TimeSpan.Zero);

    private FailoverEndpoints Create() => new([Primary, RelayA, RelayB], () => _now);

    [Fact]
    public void TheConfiguredOrderIsKept_AndDuplicatesAreIgnored()
    {
        var endpoints = new FailoverEndpoints([Primary, RelayA, new Uri("https://RELAY-A.branch.example:8443/other/path"), RelayB], () => _now);

        Assert.Equal(new[] { "https://dms.example.internal/", "https://relay-a.branch.example:8443/", "https://relay-b.branch.example/" }, endpoints.Candidates().Select(u => u.ToString()).ToArray());
        Assert.True(endpoints.IsPrimary(new Uri("https://dms.example.internal/whatever")));
        Assert.False(endpoints.IsPrimary(RelayA));
    }

    [Fact]
    public void AFailedEndpointGoesToTheBack_ForAGrowingBackoff_AndComesBackAfterwards()
    {
        FailoverEndpoints endpoints = Create();
        endpoints.ReportFailure(Primary);

        Assert.Equal(new[] { RelayA.Host, RelayB.Host, Primary.Host }, endpoints.Candidates().Select(u => u.Host).ToArray());

        _now = _now.AddSeconds(16); // 15 s back-off over
        Assert.Equal(Primary.Host, endpoints.Candidates()[0].Host);

        endpoints.ReportFailure(Primary);
        endpoints.ReportFailure(Primary); // third failure: 60 s
        _now = _now.AddSeconds(59);
        Assert.NotEqual(Primary.Host, endpoints.Candidates()[0].Host);
        _now = _now.AddSeconds(2);
        Assert.Equal(Primary.Host, endpoints.Candidates()[0].Host);
    }

    [Fact]
    public void TheBackoffIsCapped_AndASuccessResetsIt()
    {
        FailoverEndpoints endpoints = Create();
        for (int i = 0; i < 30; i++)
        {
            endpoints.ReportFailure(Primary);
        }

        _now = _now.Add(FailoverEndpoints.MaxBackoff).AddSeconds(1);
        Assert.Equal(Primary.Host, endpoints.Candidates()[0].Host);

        endpoints.ReportFailure(Primary);
        endpoints.ReportSuccess(Primary);
        Assert.Equal(0, endpoints.Failures(Primary));
        Assert.Equal(Primary.Host, endpoints.Candidates()[0].Host);
    }

    [Fact]
    public void WhenEveryEndpointIsInBackoff_TheOneThatReturnsFirstIsStillOffered_SoTheAgentNeverStopsTrying()
    {
        FailoverEndpoints endpoints = Create();
        endpoints.ReportFailure(RelayA);
        _now = _now.AddSeconds(1);
        endpoints.ReportFailure(Primary);
        endpoints.ReportFailure(Primary);
        endpoints.ReportFailure(RelayB);

        IReadOnlyList<Uri> order = endpoints.Candidates();

        Assert.Equal(3, order.Count);
        Assert.Equal(RelayA.Host, order[0].Host); // earliest retry time
    }

    [Fact]
    public void Rebase_KeepsPathAndQueryExactly_BecauseTheDeviceSignatureCoversThem()
    {
        Uri rebased = FailoverEndpoints.Rebase(new Uri("https://dms.example.internal/api/v1/device/packages/ab%2Fcd/download-meta?x=1&y=a%20b"), RelayA);

        Assert.Equal("https://relay-a.branch.example:8443/api/v1/device/packages/ab%2Fcd/download-meta?x=1&y=a%20b", rebased.OriginalString.Length > 0 ? rebased.AbsoluteUri : "");
    }

    [Fact]
    public void TheEndpointList_ComesFromEnvironmentFileAndAppSettings_AndEveryEntryPassesTheTransportPolicy()
    {
        using var folder = new TempFolder();
        string file = folder.Combine("api-fallback-urls.txt");
        File.WriteAllText(file, "# branch relays\nhttps://relay-b.branch.example\nhttp://insecure.branch.example\n");
        using JsonDocument settings = JsonDocument.Parse("{\"Dms\":{\"FallbackApiBaseUrls\":[\"https://relay-c.branch.example\",\"https://dms.example.internal/api/v1/\"]}}");
        var refused = new List<string>();

        IReadOnlyList<string> raw = EndpointListReader.ReadRaw(n => n == EndpointListReader.EnvironmentVariable ? "https://relay-a.branch.example:8443; https://relay-a.branch.example:8443" : null, file, settings.RootElement);
        IReadOnlyList<Uri> allowed = EndpointListReader.Filter(raw, Primary, labOverride: false, caPinned: true, refused.Add);

        Assert.Equal(
            new[] { "https://relay-a.branch.example:8443/", "https://relay-b.branch.example/", "https://relay-c.branch.example/" },
            allowed.Select(u => u.ToString()).ToArray());
        Assert.Single(refused); // plain HTTP to a remote host
        Assert.Contains("insecure.branch.example", refused[0]);
    }
}

public sealed class FailoverHandlerTests
{
    private static readonly Uri Primary = new("https://dms.example.internal/api/v1/");
    private static readonly Uri Relay = new("https://relay.branch.example/");

    private sealed class Scripted(Func<HttpRequestMessage, byte[], HttpResponseMessage> respond) : HttpMessageHandler
    {
        public List<(Uri Uri, byte[] Body, Dictionary<string, string> Headers)> Seen { get; } = [];

        protected override async Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken)
        {
            byte[] body = request.Content is null ? [] : await request.Content.ReadAsByteArrayAsync(cancellationToken);
            Seen.Add((request.RequestUri!, body, request.Headers.ToDictionary(h => h.Key, h => string.Join(",", h.Value))));
            return respond(request, body);
        }
    }

    private static HttpRequestMessage Signed(string path = "device/job-result?z=1")
    {
        var request = new HttpRequestMessage(HttpMethod.Post, new Uri(Primary, path)) { Content = new StringContent("{\"a\": 1}", Encoding.UTF8, "application/json") };
        request.Headers.TryAddWithoutValidation("X-DMS-Device-Id", "d");
        request.Headers.TryAddWithoutValidation("X-DMS-Timestamp", "1700000000");
        request.Headers.TryAddWithoutValidation("X-DMS-Nonce", "nonce");
        request.Headers.TryAddWithoutValidation("X-DMS-Signature", "sig");
        return request;
    }

    [Fact]
    public async Task APrimaryThatIsDown_FailsOverToTheRelay_WithTheSamePathQueryBodyAndSignatureHeaders()
    {
        var inner = new Scripted((r, _) => r.RequestUri!.Host == Primary.Host ? throw new HttpRequestException("down") : new HttpResponseMessage(HttpStatusCode.OK));
        var endpoints = new FailoverEndpoints([Primary, Relay]);
        using var client = new HttpClient(new FailoverHandler(endpoints, inner));

        HttpResponseMessage response = await client.SendAsync(Signed());

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
        Assert.Equal(2, inner.Seen.Count);
        var viaRelay = inner.Seen[1];
        Assert.Equal("https://relay.branch.example/api/v1/device/job-result?z=1", viaRelay.Uri.AbsoluteUri);
        Assert.Equal("{\"a\": 1}", Encoding.UTF8.GetString(viaRelay.Body));
        Assert.Equal(inner.Seen[0].Headers["X-DMS-Signature"], viaRelay.Headers["X-DMS-Signature"]);
        Assert.Equal("nonce", viaRelay.Headers["X-DMS-Nonce"]);
        Assert.True(response.RequestMessage!.Options.TryGetValue(FailoverHandler.UsedEndpointKey, out Uri? used));
        Assert.Equal(Relay.Host, used!.Host);
    }

    [Fact]
    public async Task AGatewayErrorFromThePrimary_MovesOn_ButAnApplicationErrorDoesNot()
    {
        var inner = new Scripted((r, _) => r.RequestUri!.Host == Primary.Host ? new HttpResponseMessage(HttpStatusCode.ServiceUnavailable) : new HttpResponseMessage(HttpStatusCode.OK));
        using var client = new HttpClient(new FailoverHandler(new FailoverEndpoints([Primary, Relay]), inner));
        Assert.Equal(HttpStatusCode.OK, (await client.SendAsync(Signed())).StatusCode);

        var unauthorized = new Scripted((_, _) => new HttpResponseMessage(HttpStatusCode.Unauthorized));
        using var client2 = new HttpClient(new FailoverHandler(new FailoverEndpoints([Primary, Relay]), unauthorized));
        Assert.Equal(HttpStatusCode.Unauthorized, (await client2.SendAsync(Signed())).StatusCode);
        Assert.Single(unauthorized.Seen); // the relay is not asked to second-guess the server
    }

    [Fact]
    public async Task WhenEveryEndpointFails_TheLastAnswerOrErrorSurfaces()
    {
        var down = new Scripted((_, _) => throw new HttpRequestException("down"));
        using var clientDown = new HttpClient(new FailoverHandler(new FailoverEndpoints([Primary, Relay]), down));
        await Assert.ThrowsAsync<HttpRequestException>(() => clientDown.SendAsync(Signed()));
        Assert.Equal(2, down.Seen.Count);

        var busy = new Scripted((_, _) => new HttpResponseMessage(HttpStatusCode.BadGateway));
        using var clientBusy = new HttpClient(new FailoverHandler(new FailoverEndpoints([Primary, Relay]), busy));
        Assert.Equal(HttpStatusCode.BadGateway, (await clientBusy.SendAsync(Signed())).StatusCode);
    }

    [Fact]
    public async Task AfterAFailure_TheNextRequestsGoStraightToTheWorkingEndpoint_UntilTheBackoffEnds()
    {
        DateTimeOffset now = new(2026, 12, 1, 10, 0, 0, TimeSpan.Zero);
        bool primaryUp = false;
        var inner = new Scripted((r, _) => r.RequestUri!.Host == Primary.Host && !primaryUp ? throw new HttpRequestException("down") : new HttpResponseMessage(HttpStatusCode.OK));
        var endpoints = new FailoverEndpoints([Primary, Relay], () => now);
        using var client = new HttpClient(new FailoverHandler(endpoints, inner));

        await client.SendAsync(Signed()); // primary fails, relay answers
        await client.SendAsync(Signed()); // straight to the relay
        Assert.Equal(new[] { Primary.Host, Relay.Host, Relay.Host }, inner.Seen.Select(s => s.Uri.Host).ToArray());

        primaryUp = true;
        now = now.AddMinutes(1);
        HttpResponseMessage back = await client.SendAsync(Signed());
        Assert.Equal(Primary.Host, inner.Seen[^1].Uri.Host);
        Assert.Equal(Primary.Host, back.RequestMessage!.Options.TryGetValue(FailoverHandler.UsedEndpointKey, out Uri? used) ? used!.Host : "");
    }

    [Fact]
    public async Task ACheckin_AnsweredByARelay_NeverCarriesTheRelaysClock_SoACommandCannotOutliveItsExpiry()
    {
        using var folder = new TempFolder();
        Directory.CreateDirectory(folder.Combine("ProgramData"));
        Directory.CreateDirectory(folder.Combine("BaseDir"));
        using var env = new EnvScope();
        Environment.SetEnvironmentVariable("DMS_DEVICE_ID", Guid.NewGuid().ToString());
        string serverTime = "2020-01-01T00:00:00+00:00"; // a relay that lies about the time
        bool primaryUp = false;
        var inner = new Scripted((r, _) => r.RequestUri!.Host == Primary.Host && !primaryUp
            ? throw new HttpRequestException("down")
            : new HttpResponseMessage(HttpStatusCode.OK) { Content = new StringContent($"{{\"server_time\":\"{serverTime}\",\"commands\":[]}}", Encoding.UTF8, "application/json") });
        var endpoints = new FailoverEndpoints([Primary, Relay]);
        AgentBootstrapConfiguration bootstrap = AgentBootstrapConfiguration.Load(folder.Combine("ProgramData"), folder.Combine("BaseDir"));
        var client = new ApiClient(new ApiClientOptions
        {
            Bootstrap = bootstrap,
            Http = new HttpClient(new FailoverHandler(endpoints, inner)) { BaseAddress = Primary },
            Security = AgentSecurityContext.Create(bootstrap, new FakeProtector(), useDefaultHardening: false),
            InventoryCollector = _ => Task.FromResult(new Dictionary<string, object?>()),
            RuntimeDiagnosticsCollector = () => [],
            Failover = endpoints,
        });

        CheckinResponseDto viaRelay = await client.CheckinAsync(CancellationToken.None);
        Assert.Equal(default, viaRelay.ServerTime); // the agent falls back to its own clock

        primaryUp = true;
        serverTime = "2026-12-01T10:00:00+00:00";
        endpoints.ReportSuccess(Primary);
        // the back-off of the primary is cleared by the success above; the next check-in goes to the server and keeps its time
        CheckinResponseDto viaServer = await client.CheckinAsync(CancellationToken.None);
        Assert.Equal(DateTimeOffset.Parse(serverTime), viaServer.ServerTime);
    }
}

/// <summary>Artifact downloads through a branch relay: only listed relays, hash and signature still verified, always a way back to the server.</summary>
[Collection("EnvironmentSerial")]
public sealed class RelayDownloadTests : IDisposable
{
    private static readonly Uri Server = new("https://dms.example.internal/api/v1/");
    private static readonly Uri Relay = new("https://relay.branch.example/");
    private readonly EnvScope _env = new();
    private readonly TempFolder _folder = new();
    private readonly RootKey _root = new("root-1");
    private readonly byte[] _content = Encoding.UTF8.GetBytes("installer " + new string('y', 4000));
    private string Sha => Convert.ToHexString(SHA256.HashData(_content)).ToLowerInvariant();

    public RelayDownloadTests()
    {
        Directory.CreateDirectory(_folder.Combine("DMS"));
    }

    public void Dispose()
    {
        _env.Dispose();
        _folder.Dispose();
    }

    private AgentSecurityContext Context(Action<AgentPolicy>? policy = null)
    {
        string baseDir = _folder.Combine("BaseDir");
        Directory.CreateDirectory(baseDir);
        File.WriteAllText(Path.Combine(baseDir, "trust-bundle.json"), JsonSerializer.Serialize(_root.Bundle()));
        File.WriteAllText(_folder.Combine("DMS", "api-base-url.txt"), Server.ToString().Replace("/api/v1/", "/api/v1"));
        File.WriteAllText(_folder.Combine("DMS", "device-id.txt"), "7f1c2a56-4d3e-4a8b-9c1d-0e2f3a4b5c6d");
        AgentSecurityContext context = AgentSecurityContext.Create(AgentBootstrapConfiguration.Load(_folder.Path, baseDir), new FakeProtector(), useDefaultHardening: false);
        if (policy is not null)
        {
            var p = new AgentPolicy { Version = 1 };
            policy(p);
            Assert.True(context.Policy.TryApply(p, out _));
        }

        return context;
    }

    private sealed class Hosts(Func<HttpRequestMessage, HttpResponseMessage> respond) : HttpMessageHandler
    {
        public List<HttpRequestMessage> Seen { get; } = [];

        protected override Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken)
        {
            Seen.Add(request);
            return Task.FromResult(respond(request));
        }
    }

    private HttpResponseMessage Ok(byte[]? content = null) => new(HttpStatusCode.OK) { Content = new ByteArrayContent(content ?? _content) };

    private ArtifactFetcher Fetcher(AgentSecurityContext context, Hosts hosts) => new(context, (_, _) => hosts, relayOrigins: [Relay]);

    private async Task<ArtifactFetcher.Result> DownloadAsync(ArtifactFetcher fetcher, string? signature = null) =>
        await fetcher.DownloadAsync("https://dms.example.internal/protection/engine-releases/1/download?signature=abc", _folder.Combine("out", "engine.zip"), Sha, "engine.zip", signature, false, CancellationToken.None);

    [Fact]
    public async Task AListedRelay_ServesTheDownload_TheServerIsNotContacted_AndTheRelayIsToldWhichHashItIs()
    {
        AgentSecurityContext context = Context(p => p.DownloadOrigins = ["https://relay.branch.example"]);
        var hosts = new Hosts(_ => Ok());

        ArtifactFetcher.Result result = await DownloadAsync(Fetcher(context, hosts));

        Assert.Equal(Sha, result.Sha256);
        HttpRequestMessage request = Assert.Single(hosts.Seen);
        Assert.Equal("https://relay.branch.example/protection/engine-releases/1/download?signature=abc", request.RequestUri!.AbsoluteUri);
        Assert.Equal(Sha, request.Headers.GetValues("X-DMS-Expected-Sha256").Single());
        Assert.Equal("7f1c2a56-4d3e-4a8b-9c1d-0e2f3a4b5c6d", request.Headers.GetValues("X-DMS-Device-Id").Single());
    }

    [Fact]
    public async Task ARelayThatIsNotInTheSignedPolicy_IsNeverUsed_TheServerIs()
    {
        AgentSecurityContext context = Context(); // no download_origins
        var hosts = new Hosts(_ => Ok());

        await DownloadAsync(Fetcher(context, hosts));

        Assert.Equal("dms.example.internal", Assert.Single(hosts.Seen).RequestUri!.Host);
        Assert.DoesNotContain(hosts.Seen, r => r.RequestUri!.Host == Relay.Host);
        Assert.Contains(context.Events.Pending(), e => e.Kind == "relay_not_used");
        Assert.False(hosts.Seen[0].Headers.Contains("X-DMS-Expected-Sha256")); // the server is not sent the relay hint
    }

    [Fact]
    public async Task ARelayThatServesOtherBytes_IsDetected_ThePartialFileIsDropped_AndTheServerDeliversTheRealOne()
    {
        AgentSecurityContext context = Context(p => p.DownloadOrigins = ["https://relay.branch.example"]);
        var hosts = new Hosts(r => r.RequestUri!.Host == Relay.Host ? Ok(Encoding.UTF8.GetBytes("malicious installer")) : Ok());

        ArtifactFetcher.Result result = await DownloadAsync(Fetcher(context, hosts));

        Assert.Equal(new[] { "relay.branch.example", "dms.example.internal" }, hosts.Seen.Select(r => r.RequestUri!.Host).ToArray());
        Assert.Equal(_content, File.ReadAllBytes(result.Path));
        Assert.Contains(context.Events.Pending(), e => e.Kind == "relay_content_mismatch");
    }

    [Fact]
    public async Task AnUnreachableOrFailingRelay_FallsBackToTheServer()
    {
        AgentSecurityContext context = Context(p => p.DownloadOrigins = ["https://relay.branch.example"]);
        var hosts = new Hosts(r => r.RequestUri!.Host == Relay.Host ? throw new HttpRequestException("relay down") : Ok());
        ArtifactFetcher.Result a = await DownloadAsync(Fetcher(context, hosts));
        Assert.Equal(Sha, a.Sha256);

        var failing = new Hosts(r => r.RequestUri!.Host == Relay.Host ? new HttpResponseMessage(HttpStatusCode.ServiceUnavailable) : Ok());
        ArtifactFetcher.Result b = await DownloadAsync(Fetcher(context, failing));
        Assert.Equal(Sha, b.Sha256);
        Assert.Contains(context.Events.Pending(), e => e.Kind == "relay_unavailable");
    }

    [Fact]
    public async Task ThePackageSignatureIsStillRequired_WhenTheBytesComeFromARelay()
    {
        AgentSecurityContext context = Context(p =>
        {
            p.DownloadOrigins = ["https://relay.branch.example"];
            p.RequirePackageSignature = true;
        });
        var hosts = new Hosts(_ => Ok());

        DownloadRefusedException missing = await Assert.ThrowsAsync<DownloadRefusedException>(() => DownloadAsync(Fetcher(context, hosts)));
        Assert.Equal("E_PACKAGE_SIGNATURE_REQUIRED", missing.Code);

        string good = _root.Sign(PackageSignature.SigningText(Sha, "engine.zip"));
        Assert.Equal(PackageSignatureState.Verified, (await DownloadAsync(Fetcher(context, hosts), good)).Signature);
    }

    [Fact]
    public async Task ADownloadThatIsNotFromTheDmsServer_IsNeverRoutedThroughARelay()
    {
        AgentSecurityContext context = Context(p => p.DownloadOrigins = ["https://relay.branch.example", "https://cdn.vendor.example"]);
        var hosts = new Hosts(_ => Ok());

        await Fetcher(context, hosts).DownloadAsync("https://cdn.vendor.example/a.msi", _folder.Combine("out", "a.msi"), Sha, "a.msi", null, false, CancellationToken.None);

        Assert.Equal("cdn.vendor.example", Assert.Single(hosts.Seen).RequestUri!.Host);
    }

    [Fact]
    public async Task TheMeasuredDownload_UsesARelayOnlyWhenTheCallerSuppliesTheExpectedHash()
    {
        AgentSecurityContext context = Context(p => p.DownloadOrigins = ["https://relay.branch.example"]);
        var withoutHash = new Hosts(_ => Ok());
        await Fetcher(context, withoutHash).DownloadMeasuredAsync("https://dms.example.internal/engine.zip", _folder.Combine("out", "e1.zip"), CancellationToken.None);
        Assert.Equal("dms.example.internal", Assert.Single(withoutHash.Seen).RequestUri!.Host);

        var withHash = new Hosts(_ => Ok());
        await Fetcher(context, withHash).DownloadMeasuredAsync("https://dms.example.internal/engine.zip", _folder.Combine("out", "e2.zip"), CancellationToken.None, Sha);
        Assert.Equal("relay.branch.example", Assert.Single(withHash.Seen).RequestUri!.Host);
    }
}
