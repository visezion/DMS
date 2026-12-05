using System.Net;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using System.Text;
using System.Text.Json;
using Dms.Agent.Core.Pki;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Dms.Agent.Tests.Hardening;
using Dms.Agent.Tests.Protection;
using Xunit;

namespace Dms.Agent.Tests.Pki;

/// <summary>An in-memory certificate store: software keys, no Windows store writes.</summary>
internal sealed class FakeCertificateStore : IDeviceCertificateStore
{
    private readonly Dictionary<string, ECDsa> _pendingKeys = [];
    private int _counter;

    public List<X509Certificate2> Certificates { get; } = [];
    public List<string> Discarded { get; } = [];
    public List<string> Calls { get; } = [];
    public bool FailInstall { get; set; }

    public int PendingKeyCount => _pendingKeys.Count;

    public PendingKey CreateKeyAndCsr(string deviceId)
    {
        Calls.Add("create");
        var key = ECDsa.Create(ECCurve.NamedCurves.nistP256);
        string name = "fake-key-" + ++_counter;
        _pendingKeys[name] = key;
        return new PendingKey(name, DeviceCsr.Build(key, deviceId));
    }

    public X509Certificate2 Install(PendingKey pending, string certificatePem, string? chainPem, string deviceId)
    {
        Calls.Add("install");
        if (FailInstall)
        {
            throw new CryptographicException("store refused");
        }

        ECDsa key = _pendingKeys[pending.KeyName];
        using var cert = X509Certificate2.CreateFromPem(certificatePem);
        DeviceCsr.VerifyIssued(cert, key, deviceId, DateTimeOffset.UtcNow);
        X509Certificate2 withKey = cert.CopyWithPrivateKey(key);
        Certificates.Add(withKey);
        _pendingKeys.Remove(pending.KeyName);
        return withKey;
    }

    public void DiscardKey(string keyName)
    {
        Calls.Add("discard:" + keyName);
        Discarded.Add(keyName);
        _pendingKeys.Remove(keyName);
    }

    public X509Certificate2? FindCurrent(string deviceId) =>
        Certificates.Where(c => c.Subject == "CN=" + deviceId).OrderByDescending(c => c.NotBefore).FirstOrDefault();

    public void RemoveSuperseded(string deviceId, string keepThumbprint)
    {
        Calls.Add("remove-superseded");
        Certificates.RemoveAll(c => c.Subject == "CN=" + deviceId && c.Thumbprint != keepThumbprint);
    }
}

internal sealed class MemoryStateStore : IMtlsStateStore
{
    public MtlsState State { get; set; } = new();

    public MtlsState Load() => State;

    public void Save(MtlsState state) => State = state;
}

/// <summary>A tiny CA that signs CSRs like the server does (subject taken from the request, 90 days by default).</summary>
internal sealed class FakeIssuer : ICertificateIssuer, IDisposable
{
    private readonly ECDsa _caKey = ECDsa.Create(ECCurve.NamedCurves.nistP256);
    private readonly X509Certificate2 _ca;
    private readonly Func<DateTimeOffset> _clock;

    public FakeIssuer(Func<DateTimeOffset> clock)
    {
        _clock = clock;
        var request = new CertificateRequest("CN=Fake DMS CA", _caKey, HashAlgorithmName.SHA256);
        request.CertificateExtensions.Add(new X509BasicConstraintsExtension(true, false, 0, true));
        _ca = request.CreateSelfSigned(clock().AddYears(-1), clock().AddYears(5));
    }

    public List<string> Csrs { get; } = [];
    public Exception? Fail { get; set; }
    public TimeSpan Lifetime { get; set; } = TimeSpan.FromDays(90);

    /// <summary>When set, the certificate is issued for this key instead of the one in the CSR (a hostile or buggy server).</summary>
    public ECDsa? SubstituteKey { get; set; }

    public Task<IssuedCertificate> RequestAsync(string csrPem, CancellationToken cancellationToken)
    {
        Csrs.Add(csrPem);
        if (Fail is not null)
        {
            throw Fail;
        }

        CertificateRequest pkcs10 = CertificateRequest.LoadSigningRequestPem(csrPem, HashAlgorithmName.SHA256, CertificateRequestLoadOptions.Default);
        if (SubstituteKey is not null)
        {
            pkcs10 = new CertificateRequest(pkcs10.SubjectName, SubstituteKey, HashAlgorithmName.SHA256);
        }

        byte[] serial = RandomNumberGenerator.GetBytes(8);
        serial[0] &= 0x7F;
        using X509Certificate2 cert = pkcs10.Create(_ca.SubjectName, X509SignatureGenerator.CreateForECDsa(_caKey), _clock().AddMinutes(-1), _clock().Add(Lifetime), serial);
        return Task.FromResult(new IssuedCertificate(cert.ExportCertificatePem(), _ca.ExportCertificatePem(), Convert.ToHexString(serial), _clock().Add(Lifetime), cert.Thumbprint));
    }

    public void Dispose()
    {
        _ca.Dispose();
        _caKey.Dispose();
    }
}

public sealed class DeviceCsrTests
{
    [Fact]
    public void TheCsr_HasExactlyTheDeviceSubject_NoExtensions_AndAnEcP256Key()
    {
        using var key = ECDsa.Create(ECCurve.NamedCurves.nistP256);

        string pem = DeviceCsr.Build(key, "0b6f6c1e-1111-4222-8333-444455556666");

        CertificateRequest loaded = CertificateRequest.LoadSigningRequestPem(pem, HashAlgorithmName.SHA256, CertificateRequestLoadOptions.Default);
        Assert.Equal("CN=0b6f6c1e-1111-4222-8333-444455556666", loaded.SubjectName.Name);
        Assert.Empty(loaded.CertificateExtensions);
        Assert.Equal("1.2.840.10045.2.1", loaded.PublicKey.Oid.Value); // id-ecPublicKey
        using ECDsa? publicKey = loaded.PublicKey.GetECDsaPublicKey();
        Assert.Equal("nistP256", publicKey!.ExportParameters(false).Curve.Oid.FriendlyName);
        Assert.StartsWith("-----BEGIN CERTIFICATE REQUEST-----", pem);
    }

    [Theory]
    [InlineData("")]
    [InlineData("a,O=evil")]
    [InlineData("a+b")]
    [InlineData("x\"y")]
    public void ADeviceIdThatCouldInjectNameComponents_IsRefused(string id)
    {
        using var key = ECDsa.Create(ECCurve.NamedCurves.nistP256);

        Assert.Throws<ArgumentException>(() => DeviceCsr.Build(key, id));
    }

    [Theory]
    [InlineData(null, MtlsMode.Off)]
    [InlineData("", MtlsMode.Off)]
    [InlineData("off", MtlsMode.Off)]
    [InlineData("optional", MtlsMode.Optional)]
    [InlineData("REQUIRED", MtlsMode.Required)]
    [InlineData("whatever", MtlsMode.Off)]
    public void TheModeParser_TreatsAnythingUnknownAsOff(string? value, MtlsMode expected) =>
        Assert.Equal(expected, MtlsModeParser.Parse(value));

    [Fact]
    public void TheIssueResponse_IsParsed_WithAndWithoutADataEnvelope()
    {
        const string plain = """{"certificate_pem":"C","chain_pem":"H","serial":"01","not_after":"2027-03-01T00:00:00Z","fingerprint_sha256":"ab"}""";
        const string wrapped = """{"data":{"certificate_pem":"C","chain_pem":"H","serial":"01"}}""";

        IssuedCertificate a = CertificateResponse.Parse(plain);
        IssuedCertificate b = CertificateResponse.Parse(wrapped);

        Assert.Equal("C", a.CertificatePem);
        Assert.Equal("H", a.ChainPem);
        Assert.Equal(new DateTimeOffset(2027, 3, 1, 0, 0, 0, TimeSpan.Zero), a.NotAfter);
        Assert.Equal("C", b.CertificatePem);
        Assert.Throws<CertificateIssueException>(() => CertificateResponse.Parse("""{"serial":"1"}"""));
        Assert.Throws<CertificateIssueException>(() => CertificateResponse.Parse("<html>"));
    }

    [Fact]
    public void TheBackoff_DoublesFromFifteenMinutes_AndIsCappedAtSixHours()
    {
        Assert.Equal(TimeSpan.FromMinutes(15), DeviceCertificateManager.Backoff(1));
        Assert.Equal(TimeSpan.FromMinutes(30), DeviceCertificateManager.Backoff(2));
        Assert.Equal(TimeSpan.FromHours(1), DeviceCertificateManager.Backoff(3));
        Assert.Equal(TimeSpan.FromHours(6), DeviceCertificateManager.Backoff(8));
        Assert.Equal(TimeSpan.FromHours(6), DeviceCertificateManager.Backoff(500));
    }
}

public sealed class DeviceCertificateManagerTests : IDisposable
{
    private const string Device = "0b6f6c1e-1111-4222-8333-444455556666";
    private DateTimeOffset _now = new(2026, 12, 1, 8, 0, 0, TimeSpan.Zero);
    private readonly FakeCertificateStore _store = new();
    private readonly MemoryStateStore _state = new();
    private readonly FakeIssuer _issuer;
    private readonly List<(string Kind, string Detail)> _log = [];

    public DeviceCertificateManagerTests()
    {
        _issuer = new FakeIssuer(() => _now);
    }

    public void Dispose() => _issuer.Dispose();

    private DeviceCertificateManager Manager() => new(_store, _state, () => _now, (k, d) => _log.Add((k, d)));

    [Fact]
    public async Task WithMtlsOff_NothingIsGenerated_NothingIsSubmitted_AndNoCertificateIsPresented()
    {
        DeviceCertificateManager manager = Manager();

        CertificateEnsureResult result = await manager.EnsureAsync(MtlsMode.Off, Device, _issuer, default);

        Assert.Equal(CertificateEnsureOutcome.Off, result.Outcome);
        Assert.Empty(_store.Calls);
        Assert.Empty(_issuer.Csrs);
        Assert.Null(manager.ClientCertificate());
    }

    [Fact]
    public async Task WithMtlsOptional_AKeyAndCsrAreMade_TheCertificateIsStored_AndPresentedAsClientCertificate()
    {
        DeviceCertificateManager manager = Manager();

        CertificateEnsureResult result = await manager.EnsureAsync(MtlsMode.Optional, Device, _issuer, default);

        Assert.Equal(CertificateEnsureOutcome.Issued, result.Outcome);
        Assert.Single(_issuer.Csrs);
        Assert.Contains("BEGIN CERTIFICATE REQUEST", _issuer.Csrs[0]);
        X509Certificate2 stored = Assert.Single(_store.Certificates);
        Assert.Equal("CN=" + Device, stored.Subject);
        Assert.True(stored.HasPrivateKey);
        Assert.Equal(stored.Thumbprint, manager.ClientCertificate()!.Thumbprint);
        Assert.Equal(0, _store.PendingKeyCount);
        Assert.Null(_state.State.PendingKey);
        Assert.Equal("optional", _state.State.Mode);
        Assert.Contains(_log, l => l.Kind == "mtls_certificate_issued");
    }

    [Fact]
    public async Task AValidCertificateWithMoreThan30DaysLeft_IsLeftAlone()
    {
        DeviceCertificateManager manager = Manager();
        await manager.EnsureAsync(MtlsMode.Required, Device, _issuer, default);
        _now = _now.AddDays(59); // 31 days of the 90 left

        CertificateEnsureResult result = await manager.EnsureAsync(MtlsMode.Required, Device, _issuer, default);

        Assert.Equal(CertificateEnsureOutcome.Valid, result.Outcome);
        Assert.Single(_issuer.Csrs);
    }

    [Fact]
    public async Task AtThirtyDaysLeft_TheCertificateIsRenewed_AndTheOldOneIsRemoved()
    {
        DeviceCertificateManager manager = Manager();
        await manager.EnsureAsync(MtlsMode.Required, Device, _issuer, default);
        string first = _store.Certificates.Single().Thumbprint;
        _now = _now.AddDays(61); // 29 days left

        CertificateEnsureResult result = await manager.EnsureAsync(MtlsMode.Required, Device, _issuer, default);

        Assert.Equal(CertificateEnsureOutcome.Renewed, result.Outcome);
        Assert.Equal(2, _issuer.Csrs.Count);
        X509Certificate2 current = Assert.Single(_store.Certificates);
        Assert.NotEqual(first, current.Thumbprint);
        Assert.Contains("remove-superseded", _store.Calls);
    }

    [Fact]
    public async Task WhileRenewalFails_TheOldCertificateKeepsBeingUsed_UntilItExpires()
    {
        DeviceCertificateManager manager = Manager();
        await manager.EnsureAsync(MtlsMode.Required, Device, _issuer, default);
        _now = _now.AddDays(70);
        _issuer.Fail = new CertificateIssueException("server down", 503);

        CertificateEnsureResult result = await manager.EnsureAsync(MtlsMode.Required, Device, _issuer, default);

        Assert.Equal(CertificateEnsureOutcome.Failed, result.Outcome);
        Assert.NotNull(manager.ClientCertificate()); // still valid for 20 days
        _now = _now.AddDays(21);
        Assert.Null(manager.ClientCertificate()); // expired: never presented (an expired certificate would fail even optional mode)
    }

    [Fact]
    public async Task AFailedIssue_BacksOff_ThenRetries_AndSuccessResetsTheCounter()
    {
        DeviceCertificateManager manager = Manager();
        _issuer.Fail = new CertificateIssueException("server said 403", 403);

        Assert.Equal(CertificateEnsureOutcome.Failed, (await manager.EnsureAsync(MtlsMode.Optional, Device, _issuer, default)).Outcome);
        Assert.Equal(1, _state.State.Failures);
        Assert.Equal(CertificateEnsureOutcome.BackingOff, (await manager.EnsureAsync(MtlsMode.Optional, Device, _issuer, default)).Outcome);
        Assert.Single(_issuer.Csrs); // no request during the back-off

        _now = _now.AddMinutes(16);
        Assert.Equal(CertificateEnsureOutcome.Failed, (await manager.EnsureAsync(MtlsMode.Optional, Device, _issuer, default)).Outcome);
        Assert.Equal(2, _state.State.Failures);
        Assert.Equal(_now.AddMinutes(30), _state.State.NextAttemptUtc);

        _issuer.Fail = null;
        _now = _now.AddMinutes(31);
        Assert.Equal(CertificateEnsureOutcome.Issued, (await manager.EnsureAsync(MtlsMode.Optional, Device, _issuer, default)).Outcome);
        Assert.Equal(0, _state.State.Failures);
        Assert.Null(_state.State.NextAttemptUtc);
        Assert.Empty(_store.Certificates.Where(c => !c.HasPrivateKey));
        Assert.Equal(0, _store.PendingKeyCount); // the keys of the failed attempts were discarded
    }

    [Fact]
    public async Task ACertificateForAnotherKey_IsRejected_AndTheKeyDiscarded()
    {
        using var other = ECDsa.Create(ECCurve.NamedCurves.nistP256);
        _issuer.SubstituteKey = other;
        DeviceCertificateManager manager = Manager();

        CertificateEnsureResult result = await manager.EnsureAsync(MtlsMode.Required, Device, _issuer, default);

        Assert.Equal(CertificateEnsureOutcome.Failed, result.Outcome);
        Assert.Contains("does not carry the key", result.Detail);
        Assert.Empty(_store.Certificates);
        Assert.Single(_store.Discarded);
    }

    [Fact]
    public async Task AnUnfinishedKeyOfACrashedAttempt_IsDiscardedBeforeTheNextOne()
    {
        _state.State = new MtlsState { Mode = "optional", PendingKey = "orphan-key" };
        DeviceCertificateManager manager = Manager();

        await manager.EnsureAsync(MtlsMode.Optional, Device, _issuer, default);

        Assert.Contains("orphan-key", _store.Discarded);
        Assert.Null(_state.State.PendingKey);
    }

    [Fact]
    public async Task AStoreFailure_DoesNotThrow_AndIsHandledLikeAnyOtherFailure()
    {
        _store.FailInstall = true;
        DeviceCertificateManager manager = Manager();

        CertificateEnsureResult result = await manager.EnsureAsync(MtlsMode.Optional, Device, _issuer, default);

        Assert.Equal(CertificateEnsureOutcome.Failed, result.Outcome);
        Assert.Contains(_log, l => l.Kind == "mtls_certificate_failed");
    }

    [Fact]
    public async Task TheModeIsRemembered_SoARestartedAgentPresentsItsCertificateOnTheFirstCheckin()
    {
        DeviceCertificateManager first = Manager();
        await first.EnsureAsync(MtlsMode.Required, Device, _issuer, default);

        DeviceCertificateManager restarted = Manager();
        restarted.SetDevice(Device);

        Assert.Equal(MtlsMode.Required, restarted.Mode);
        Assert.NotNull(restarted.ClientCertificate());
    }

    [Fact]
    public async Task SwitchingTheServerBackToOff_StopsPresentingTheCertificate()
    {
        DeviceCertificateManager manager = Manager();
        await manager.EnsureAsync(MtlsMode.Optional, Device, _issuer, default);
        Assert.NotNull(manager.ClientCertificate());

        await manager.EnsureAsync(MtlsMode.Off, Device, _issuer, default);

        Assert.Null(manager.ClientCertificate());
        Assert.Single(_store.Certificates); // kept for a later switch back
    }

    [Fact]
    public void TheHandler_PresentsTheClientCertificateOfTheProvider_AndNeverFailsTheHandshake()
    {
        using var key = ECDsa.Create(ECCurve.NamedCurves.nistP256);
        using X509Certificate2 cert = new CertificateRequest("CN=x", key, HashAlgorithmName.SHA256).CreateSelfSigned(DateTimeOffset.UtcNow.AddDays(-1), DateTimeOffset.UtcNow.AddDays(1));

        using SocketsHttpHandler withCert = MtlsHttpClientFactory.CreateHandler([], () => cert);
        using SocketsHttpHandler broken = MtlsHttpClientFactory.CreateHandler([], () => throw new CryptographicException("store locked"));
        using SocketsHttpHandler without = MtlsHttpClientFactory.CreateHandler([]);

        Assert.Same(cert, withCert.SslOptions.LocalCertificateSelectionCallback!(this, "h", [], null, []));
        Assert.Null(broken.SslOptions.LocalCertificateSelectionCallback!(this, "h", [], null, []));
        Assert.Null(without.SslOptions.LocalCertificateSelectionCallback);
    }
}

/// <summary>The check-in wiring: mtls off never breaks or changes anything; optional/required issue a certificate through the signed endpoint.</summary>
[Collection("EnvironmentSerial")]
public sealed class MtlsCheckinTests : IDisposable
{
    private readonly EnvScope _env = new();
    private readonly TempFolder _folder = new();
    private readonly FakeProtector _protector = new();
    private readonly string _deviceId = Guid.NewGuid().ToString();
    private readonly DateTimeOffset _now = new(2026, 12, 1, 10, 0, 0, TimeSpan.Zero);

    private sealed class Server(FakeIssuer issuer, Func<string> bootstrap) : HttpMessageHandler
    {
        public List<string> Paths { get; } = [];
        public int CheckinStatus { get; set; } = 200;
        public string CheckinBody { get; set; } = string.Empty;

        protected override async Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken)
        {
            string path = request.RequestUri!.AbsolutePath;
            Paths.Add(path);
            string body = request.Content is null ? string.Empty : await request.Content.ReadAsStringAsync(cancellationToken);
            if (path.EndsWith("device/pki/certificate", StringComparison.Ordinal))
            {
                string csr = JsonDocument.Parse(body).RootElement.GetProperty("csr_pem").GetString()!;
                IssuedCertificate issued = await issuer.RequestAsync(csr, cancellationToken);
                return Json(HttpStatusCode.Created, JsonSerializer.Serialize(new { certificate_pem = issued.CertificatePem, chain_pem = issued.ChainPem, serial = issued.Serial, not_after = issued.NotAfter, fingerprint_sha256 = issued.Fingerprint }));
            }

            if (path.EndsWith("device/checkin", StringComparison.Ordinal))
            {
                if (CheckinStatus != 200)
                {
                    return Json((HttpStatusCode)CheckinStatus, CheckinBody);
                }

                return Json(HttpStatusCode.OK, "{\"server_time\":\"2026-11-27T10:00:00Z\",\"commands\":[],\"bootstrap\":{\"checkin_interval_seconds\":60" + bootstrap() + "}}");
            }

            return Json(HttpStatusCode.OK, "{}");
        }

        private static HttpResponseMessage Json(HttpStatusCode code, string json) => new(code) { Content = new StringContent(json, Encoding.UTF8, "application/json") };
    }

    public MtlsCheckinTests()
    {
        Directory.CreateDirectory(_folder.Combine("ProgramData"));
        Directory.CreateDirectory(_folder.Combine("BaseDir"));
        Environment.SetEnvironmentVariable("DMS_DEVICE_ID", _deviceId);
        Environment.SetEnvironmentVariable("DMS_ENROLLMENT_TOKEN", null);
        Environment.SetEnvironmentVariable("DMS_API_BASE_URL", null);
    }

    public void Dispose()
    {
        _env.Dispose();
        _folder.Dispose();
    }

    private (ApiClient Client, Server Server, FakeCertificateStore Store, FakeIssuer Issuer) Create(string bootstrapMtls)
    {
        var issuer = new FakeIssuer(() => _now);
        var server = new Server(issuer, () => bootstrapMtls);
        var store = new FakeCertificateStore();
        AgentBootstrapConfiguration bootstrap = AgentBootstrapConfiguration.Load(_folder.Combine("ProgramData"), _folder.Combine("BaseDir"));
        var client = new ApiClient(new ApiClientOptions
        {
            Bootstrap = bootstrap,
            Http = new HttpClient(server) { BaseAddress = new Uri("https://dms.example/api/v1/") },
            Security = AgentSecurityContext.Create(bootstrap, _protector, useDefaultHardening: false, clock: () => _now),
            InventoryCollector = _ => Task.FromResult(SyntheticInventory.Create()),
            RuntimeDiagnosticsCollector = () => new Dictionary<string, object?> { ["uwf_supported"] = false, ["uwf_feature_enabled"] = false },
            Clock = () => _now,
            AgentEnvironment = new FakeEnvironment(),
            DeviceCertificates = new DeviceCertificateManager(store, new MemoryStateStore(), () => _now),
        });
        return (client, server, store, issuer);
    }

    [Theory]
    [InlineData("")]
    [InlineData(",\"mtls\":\"off\"")]
    [InlineData(",\"mtls\":\"nonsense\"")]
    public async Task WithMtlsOffOrAbsent_CheckinWorksAndNoCertificateIsRequested(string bootstrapMtls)
    {
        var (client, server, store, _) = Create(bootstrapMtls);

        await client.CheckinAsync(CancellationToken.None);

        Assert.DoesNotContain(server.Paths, p => p.EndsWith("device/pki/certificate", StringComparison.Ordinal));
        Assert.Empty(store.Calls);
    }

    [Theory]
    [InlineData("optional")]
    [InlineData("required")]
    public async Task WhenTheServerAnnouncesMtls_TheCertificateIsRequestedAfterTheCheckin(string mode)
    {
        var (client, server, store, _) = Create($",\"mtls\":\"{mode}\"");

        await client.CheckinAsync(CancellationToken.None);

        Assert.Equal(new[] { "/api/v1/device/checkin", "/api/v1/device/pki/certificate" }, server.Paths.Where(p => !p.EndsWith("heartbeat", StringComparison.Ordinal)).ToArray());
        X509Certificate2 cert = Assert.Single(store.Certificates);
        Assert.Equal("CN=" + _deviceId, cert.Subject);
    }

    [Fact]
    public async Task AFailingCertificateEndpoint_NeverBreaksTheCheckin()
    {
        var (client, _, store, issuer) = Create(",\"mtls\":\"required\"");
        issuer.Fail = new CertificateIssueException("boom", 500);

        CheckinResponseDtoProbe probe = await CheckinAsync(client);

        Assert.True(probe.Succeeded);
        Assert.Empty(store.Certificates);
    }

    [Fact]
    public async Task A401WithClientCertificateRequired_TriggersIssuingEvenWhenTheBootstrapNeverSaidSo()
    {
        var (client, server, store, _) = Create(string.Empty);
        server.CheckinStatus = 401;
        server.CheckinBody = "{\"message\":\"Device request authentication failed.\",\"reason\":\"client_certificate_required\"}";

        await Assert.ThrowsAsync<HttpRequestException>(() => client.CheckinAsync(CancellationToken.None));

        Assert.Single(store.Certificates);
    }

    private sealed record CheckinResponseDtoProbe(bool Succeeded);

    private static async Task<CheckinResponseDtoProbe> CheckinAsync(ApiClient client)
    {
        await client.CheckinAsync(CancellationToken.None);
        return new CheckinResponseDtoProbe(true);
    }
}
