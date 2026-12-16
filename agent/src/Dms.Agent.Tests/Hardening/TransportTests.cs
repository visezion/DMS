using System.Net;
using System.Net.Security;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using System.Text;
using System.Text.Json;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Dms.Agent.Tests.Protection;
using Xunit;

namespace Dms.Agent.Tests.Hardening;

/// <summary>Audit findings T1/T2: HTTPS is required (plain HTTP only for this computer or an explicit, logged lab override).</summary>
public class TransportPolicyTests
{
    [Theory]
    [InlineData("https://dms.example.internal/api/v1/", "file", false, true, TransportSecurityLevel.HttpsCaPinned)]
    [InlineData("https://dms.example.internal/api/v1/", "file", false, false, TransportSecurityLevel.Https)]
    [InlineData("http://localhost/api/v1/", "file", false, true, TransportSecurityLevel.HttpLoopback)]
    [InlineData("http://127.0.0.1:8000/api/v1/", "env", false, true, TransportSecurityLevel.HttpLoopback)]
    [InlineData("http://172.16.43.163/DMS/backend/public/api/v1/", "file", false, false, TransportSecurityLevel.InsecureRefused)]
    [InlineData("http://dms.example.internal/api/v1/", "env", false, false, TransportSecurityLevel.InsecureRefused)]
    [InlineData("http://172.16.43.163/DMS/backend/public/api/v1/", "file", true, false, TransportSecurityLevel.HttpLabOverride)]
    [InlineData("ftp://dms.example/api/", "file", true, false, TransportSecurityLevel.InsecureRefused)]
    [InlineData("https://dms-not-configured.invalid/api/v1/", "fallback", true, false, TransportSecurityLevel.NotConfigured)]
    [InlineData("not a url", "file", false, false, TransportSecurityLevel.NotConfigured)]
    public void Evaluate_Matrix(string url, string source, bool labOverride, bool pinned, TransportSecurityLevel expected)
    {
        TransportDecision decision = TransportPolicy.Evaluate(url, source, labOverride, pinned);

        Assert.Equal(expected, decision.Level);
        Assert.Equal(expected is TransportSecurityLevel.Https or TransportSecurityLevel.HttpsCaPinned or TransportSecurityLevel.HttpLoopback or TransportSecurityLevel.HttpLabOverride, decision.Allowed);
    }

    [Fact]
    public void HttpsWithAPinnedCa_IsReportedAsPinned()
    {
        Assert.Equal(TransportSecurityLevel.HttpsCaPinned, TransportPolicy.Evaluate("https://dms.example/api/", "file", false, caPinned: true).Level);
    }

    [Fact]
    public void TheLabOverride_NeedsExactlyTheWordTrue()
    {
        Assert.True(TransportPolicy.ReadLabOverride(name => name == TransportPolicy.LabOverrideVariable ? "TRUE" : null, null));
        Assert.True(TransportPolicy.ReadLabOverride(_ => null, true));
        Assert.False(TransportPolicy.ReadLabOverride(_ => "1", null));
        Assert.False(TransportPolicy.ReadLabOverride(_ => "yes", false));
        Assert.False(TransportPolicy.ReadLabOverride(_ => null, null));
    }

    [Fact]
    public void TheLabOverrideDecision_SaysSoLoudly()
    {
        TransportDecision decision = TransportPolicy.Evaluate("http://lab.example/api/", "file", labOverride: true, caPinned: false);

        Assert.Contains("LAB OVERRIDE", decision.Reason);
        Assert.Equal("http_lab_override", decision.Label);
    }
}

/// <summary>Audit finding T2: the server certificate must chain to the pinned internal CA (no purchased certificates needed).</summary>
public sealed class PinnedCaValidatorTests : IDisposable
{
    private readonly List<X509Certificate2> _created = [];

    private X509Certificate2 NewCa(string name)
    {
        using RSA key = RSA.Create(2048);
        var request = new CertificateRequest($"CN={name}", key, HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
        request.CertificateExtensions.Add(new X509BasicConstraintsExtension(true, false, 0, true));
        request.CertificateExtensions.Add(new X509KeyUsageExtension(X509KeyUsageFlags.KeyCertSign | X509KeyUsageFlags.CrlSign, true));
        X509Certificate2 cert = request.CreateSelfSigned(DateTimeOffset.UtcNow.AddDays(-90), DateTimeOffset.UtcNow.AddYears(5));
        _created.Add(cert);
        return cert;
    }

    private X509Certificate2 NewLeaf(X509Certificate2 ca, string dnsName, DateTimeOffset notBefore, DateTimeOffset notAfter)
    {
        using RSA key = RSA.Create(2048);
        var request = new CertificateRequest($"CN={dnsName}", key, HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
        request.CertificateExtensions.Add(new X509BasicConstraintsExtension(false, false, 0, false));
        request.CertificateExtensions.Add(new X509KeyUsageExtension(X509KeyUsageFlags.DigitalSignature, true));
        var san = new SubjectAlternativeNameBuilder();
        san.AddDnsName(dnsName);
        request.CertificateExtensions.Add(san.Build());
        using X509Certificate2 issued = request.Create(ca, notBefore, notAfter, RandomNumberGenerator.GetBytes(12));
        X509Certificate2 cert = new(issued.Export(X509ContentType.Cert)); // public part only
        _created.Add(cert);
        return cert;
    }

    [Fact]
    public void ALeafIssuedByThePinnedCa_IsAccepted_EvenThoughThePlatformDoesNotTrustThatCa()
    {
        X509Certificate2 ca = NewCa("DMS Internal CA");
        X509Certificate2 leaf = NewLeaf(ca, "dms.example.internal", DateTimeOffset.UtcNow.AddDays(-1), DateTimeOffset.UtcNow.AddDays(30));

        Assert.True(PinnedCaValidator.Validate(leaf, null, SslPolicyErrors.RemoteCertificateChainErrors, [ca]));
    }

    [Fact]
    public void ALeafIssuedByAnotherCa_IsRefused_EvenIfItHasTheRightName()
    {
        X509Certificate2 pinned = NewCa("DMS Internal CA");
        X509Certificate2 rogue = NewCa("Rogue CA");
        X509Certificate2 leaf = NewLeaf(rogue, "dms.example.internal", DateTimeOffset.UtcNow.AddDays(-1), DateTimeOffset.UtcNow.AddDays(30));

        Assert.False(PinnedCaValidator.Validate(leaf, null, SslPolicyErrors.None, [pinned]));
    }

    [Fact]
    public void ANameMismatch_OrNoCertificate_IsRefused_WhateverTheChain()
    {
        X509Certificate2 ca = NewCa("DMS Internal CA");
        X509Certificate2 leaf = NewLeaf(ca, "dms.example.internal", DateTimeOffset.UtcNow.AddDays(-1), DateTimeOffset.UtcNow.AddDays(30));

        Assert.False(PinnedCaValidator.Validate(leaf, null, SslPolicyErrors.RemoteCertificateNameMismatch, [ca]));
        Assert.False(PinnedCaValidator.Validate(leaf, null, SslPolicyErrors.RemoteCertificateNotAvailable, [ca]));
        Assert.False(PinnedCaValidator.Validate(null, null, SslPolicyErrors.None, [ca]));
        Assert.False(PinnedCaValidator.Validate(leaf, null, SslPolicyErrors.None, []));
    }

    [Fact]
    public void AnExpiredLeaf_IsRefused()
    {
        X509Certificate2 ca = NewCa("DMS Internal CA");
        X509Certificate2 leaf = NewLeaf(ca, "dms.example.internal", DateTimeOffset.UtcNow.AddDays(-30), DateTimeOffset.UtcNow.AddDays(-1));

        Assert.False(PinnedCaValidator.Validate(leaf, null, SslPolicyErrors.None, [ca]));
    }

    [Fact]
    public void ThePemOfTheBundle_IsParsed_AndGarbageIsSkipped()
    {
        X509Certificate2 ca = NewCa("DMS Internal CA");

        List<X509Certificate2> parsed = TrustStore.ParseCertificates([ca.ExportCertificatePem(), "not a certificate"]);

        Assert.Single(parsed);
        Assert.Equal(ca.Thumbprint, parsed[0].Thumbprint);
    }

    [Fact]
    public void TheHandler_UsesTls12Plus_NoRedirects_AndInstallsTheCallbackOnlyWhenAPinExists()
    {
        X509Certificate2 ca = NewCa("DMS Internal CA");

        using SocketsHttpHandler pinned = MtlsHttpClientFactory.CreateHandler([ca]);
        using SocketsHttpHandler plain = MtlsHttpClientFactory.CreateHandler([]);

        Assert.NotNull(pinned.SslOptions.RemoteCertificateValidationCallback);
        Assert.Null(plain.SslOptions.RemoteCertificateValidationCallback);
        Assert.False(pinned.AllowAutoRedirect);
        Assert.Equal(System.Security.Authentication.SslProtocols.Tls12 | System.Security.Authentication.SslProtocols.Tls13, pinned.SslOptions.EnabledSslProtocols);
    }

    public void Dispose()
    {
        foreach (X509Certificate2 cert in _created)
        {
            cert.Dispose();
        }
    }
}

/// <summary>The API client with the new trust, secret and schedule logic, over a stub server and fakes. Nothing on this computer is changed.</summary>
[Collection("EnvironmentSerial")]
public sealed class ApiClientHardeningTests : IDisposable
{
    private static readonly DateTimeOffset T0 = new(2026, 12, 1, 10, 0, 0, TimeSpan.Zero);
    private readonly EnvScope _env = new();
    private readonly TempFolder _folder = new();
    private readonly StubServer _server = new();
    private readonly FakeProtector _protector = new();
    private readonly string _deviceId = Guid.NewGuid().ToString();
    private DateTimeOffset _now = T0;

    public ApiClientHardeningTests()
    {
        Directory.CreateDirectory(_folder.Combine("ProgramData"));
        Directory.CreateDirectory(_folder.Combine("BaseDir"));
        Environment.SetEnvironmentVariable("DMS_DEVICE_ID", _deviceId);
        Environment.SetEnvironmentVariable("DMS_ENROLLMENT_TOKEN", null);
        Environment.SetEnvironmentVariable("DMS_API_BASE_URL", null);
    }

    private AgentBootstrapConfiguration Bootstrap() => AgentBootstrapConfiguration.Load(_folder.Combine("ProgramData"), _folder.Combine("BaseDir"));

    private AgentSecurityContext Security(AgentBootstrapConfiguration? bootstrap = null) =>
        AgentSecurityContext.Create(bootstrap ?? Bootstrap(), _protector, useDefaultHardening: false, clock: () => _now);

    private static Dictionary<string, object?> BigInventory() => SyntheticInventory.Create();

    private ApiClient Client(AgentSecurityContext? security = null, Func<CancellationToken, Task<Dictionary<string, object?>>>? inventory = null, FakeEnvironment? environment = null, AgentSeal? seal = null) => new(new ApiClientOptions
    {
        Seal = seal,
        Bootstrap = Bootstrap(),
        Http = new HttpClient(_server) { BaseAddress = new Uri("https://dms.example/api/v1/") },
        Security = security ?? Security(),
        InventoryCollector = inventory ?? (_ => Task.FromResult(BigInventory())),
        RuntimeDiagnosticsCollector = () => new Dictionary<string, object?> { ["uwf_supported"] = false, ["uwf_feature_enabled"] = false },
        Clock = () => _now,
        AgentEnvironment = environment ?? new FakeEnvironment(),
    });

    [Fact]
    public async Task APlainHttpServer_WithoutTheLabOverride_IsRefused_NothingIsSent_AndTheReasonIsRecorded()
    {
        Environment.SetEnvironmentVariable("DMS_API_BASE_URL", "http://172.16.43.163/DMS/backend/public/api/v1");
        AgentBootstrapConfiguration bootstrap = Bootstrap();
        var client = new ApiClient(new ApiClientOptions
        {
            Bootstrap = bootstrap,
            Security = Security(bootstrap), // no injected HTTP client: the production construction path
            InventoryCollector = _ => Task.FromResult(BigInventory()),
            RuntimeDiagnosticsCollector = () => [],
        });

        InvalidOperationException error = await Assert.ThrowsAsync<InvalidOperationException>(() => client.CheckinAsync(CancellationToken.None));

        Assert.Contains("HTTPS", error.Message);
        Assert.Contains("DMS_ALLOW_INSECURE_HTTP", error.Message);
        Assert.Empty(_server.Requests);
        Assert.Contains(client.SecurityContext.Events.Pending(), e => e.Kind == "transport_refused");
        Assert.Contains("HTTPS", File.ReadAllText(bootstrap.EnrollmentErrorPath));
    }

    [Fact]
    public async Task NoConfiguredAddress_NoLongerFallsBackToPlainHttpOnLocalhost()
    {
        AgentBootstrapConfiguration bootstrap = Bootstrap();
        Assert.Equal("fallback", bootstrap.ApiBaseUrlSource);
        var client = new ApiClient(new ApiClientOptions
        {
            Bootstrap = bootstrap,
            Security = Security(bootstrap),
            InventoryCollector = _ => Task.FromResult(BigInventory()),
            RuntimeDiagnosticsCollector = () => [],
        });

        await Assert.ThrowsAsync<InvalidOperationException>(() => client.CheckinAsync(CancellationToken.None));
        Assert.Equal(TransportSecurityLevel.NotConfigured, client.SecurityContext.Transport.Level);
    }

    [Fact]
    public async Task TheLabOverride_AllowsPlainHttp_IsLoggedAndReportedInEveryCheckin()
    {
        Environment.SetEnvironmentVariable("DMS_API_BASE_URL", "http://172.16.43.163/DMS/backend/public/api/v1");
        Environment.SetEnvironmentVariable(TransportPolicy.LabOverrideVariable, "true"); // restored by EnvScope
        try
        {
            AgentBootstrapConfiguration bootstrap = Bootstrap();
            AgentSecurityContext security = Security(bootstrap);
            Assert.Equal(TransportSecurityLevel.HttpLabOverride, security.Transport.Level);
            Assert.Contains(security.Events.Pending(), e => e.Kind == "insecure_transport_override");

            var client = new ApiClient(new ApiClientOptions
            {
                Bootstrap = bootstrap,
                Http = new HttpClient(_server) { BaseAddress = new Uri(bootstrap.ResolvedApiBaseUrl) },
                Security = security,
                InventoryCollector = _ => Task.FromResult(BigInventory()),
                RuntimeDiagnosticsCollector = () => [],
            });
            await client.CheckinAsync(CancellationToken.None);

            using JsonDocument body = _server.Body(0);
            Assert.Equal("http_lab_override", body.RootElement.GetProperty("agent_security").GetProperty("transport").GetString());
        }
        finally
        {
            Environment.SetEnvironmentVariable(TransportPolicy.LabOverrideVariable, null);
        }
    }

    [Fact]
    public async Task ALegacyPlainTextDeviceKey_IsMigratedWhenTheClientSigns_WithTheSameIdentity()
    {
        byte[] legacyKey = RandomNumberGenerator.GetBytes(32);
        string legacyPath = _folder.Combine("ProgramData", "DMS", "device-request-signing.sk.b64");
        Directory.CreateDirectory(Path.GetDirectoryName(legacyPath)!);
        File.WriteAllText(legacyPath, Convert.ToBase64String(legacyKey));
        ApiClient client = Client();

        await client.CheckinAsync(CancellationToken.None); // signs a request

        Assert.False(File.Exists(legacyPath));
        string protectedPath = _folder.Combine("ProgramData", "DMS", "Security", "device-request-signing.sk.dpapi");
        Assert.True(File.Exists(protectedPath));
        Assert.Equal(legacyKey, new SecretFileStore(_protector, null).Read(protectedPath)); // the very same key
    }

    [Fact]
    public async Task ABehaviorIngestToken_FromThePlainFile_MovesIntoTheProtectedStore_AndNewOnesAreStoredProtected()
    {
        string legacy = _folder.Combine("ProgramData", "DMS", "behavior-ingest-token.txt");
        Directory.CreateDirectory(Path.GetDirectoryName(legacy)!);
        File.WriteAllText(legacy, "legacy-ingest-token");

        _ = Client(); // construction migrates

        Assert.False(File.Exists(legacy));
        string protectedPath = _folder.Combine("ProgramData", "DMS", "Security", "behavior-ingest-token.dpapi");
        Assert.Equal("legacy-ingest-token", Encoding.UTF8.GetString(new SecretFileStore(_protector, null).Read(protectedPath)!));

        _server.CheckinResponse = _ => """{"server_time":"2026-12-01T10:00:00Z","commands":[],"bootstrap":{"behavior_ingest_token":"fresh-token"}}""";
        await Client().CheckinAsync(CancellationToken.None);

        Assert.Equal("fresh-token", Encoding.UTF8.GetString(new SecretFileStore(_protector, null).Read(protectedPath)!));
        Assert.False(File.Exists(legacy));
    }

    [Fact]
    public async Task TheEnrolmentToken_IsDeletedAfterASuccessfulEnrolment_FromTheFile_AndTheEnvironment()
    {
        Environment.SetEnvironmentVariable("DMS_DEVICE_ID", null);
        string tokenFile = _folder.Combine("ProgramData", "DMS", "enrollment-token.txt");
        Directory.CreateDirectory(Path.GetDirectoryName(tokenFile)!);
        File.WriteAllText(tokenFile, "one-time-token");
        string enrolledId = Guid.NewGuid().ToString();
        var environment = new FakeEnvironment();
        environment.Set("DMS_ENROLLMENT_TOKEN", "one-time-token", EnvironmentVariableTarget.Machine);
        environment.Set("DMS_ENROLLMENT_TOKEN", "one-time-token", EnvironmentVariableTarget.Process);
        _server.Custom = path => new HttpResponseMessage(HttpStatusCode.OK)
        {
            Content = new StringContent(
                path.EndsWith("device/enroll", StringComparison.Ordinal)
                    ? "{\"device_id\":\"" + enrolledId + "\",\"bootstrap\":{\"checkin_interval_seconds\":60}}"
                    : """{"server_time":"2026-12-01T10:00:00Z","commands":[]}""",
                Encoding.UTF8,
                "application/json"),
        };
        ApiClient client = Client(environment: environment);

        await client.CheckinAsync(CancellationToken.None);

        Assert.Contains(_server.Requests, r => r.Path.EndsWith("device/enroll", StringComparison.Ordinal));
        Assert.Contains("one-time-token", _server.Requests.First(r => r.Path.EndsWith("device/enroll", StringComparison.Ordinal)).Body);
        Assert.False(File.Exists(tokenFile));
        Assert.Null(environment.Get("DMS_ENROLLMENT_TOKEN", EnvironmentVariableTarget.Machine));
        Assert.Null(environment.Get("DMS_ENROLLMENT_TOKEN", EnvironmentVariableTarget.Process));
        Assert.Equal(enrolledId, File.ReadAllText(_folder.Combine("ProgramData", "DMS", "device-id.txt")));
    }

    [Fact]
    public async Task AnIdentityTheServerDoesNotKnow_WithAFreshEnrolmentToken_IsDropped_AndThePcEnrolsAgain()
    {
        // A PC reinstalled against another server keeps its old device id (file and machine variable); the server answers 401 unknown_device.
        string stale = _deviceId;
        string tokenFile = _folder.Combine("ProgramData", "DMS", "enrollment-token.txt");
        Directory.CreateDirectory(Path.GetDirectoryName(tokenFile)!);
        File.WriteAllText(tokenFile, "fresh-install-token");
        File.WriteAllText(_folder.Combine("ProgramData", "DMS", "device-id.txt"), stale);
        var environment = new FakeEnvironment();
        environment.Set("DMS_DEVICE_ID", stale, EnvironmentVariableTarget.Machine);
        string enrolledId = Guid.NewGuid().ToString();
        _server.Custom = path =>
        {
            if (path.EndsWith("device/enroll", StringComparison.Ordinal))
            {
                return new HttpResponseMessage(HttpStatusCode.OK) { Content = new StringContent("{\"device_id\":\"" + enrolledId + "\"}", Encoding.UTF8, "application/json") };
            }

            bool fromStale = _server.Requests.Count(r => r.Path.EndsWith("device/enroll", StringComparison.Ordinal)) == 0;
            return fromStale
                ? new HttpResponseMessage(HttpStatusCode.Unauthorized) { Content = new StringContent("""{"message":"Device request authentication failed.","reason":"unknown_device"}""", Encoding.UTF8, "application/json") }
                : new HttpResponseMessage(HttpStatusCode.OK) { Content = new StringContent("""{"server_time":"2026-12-01T10:00:00Z","commands":[]}""", Encoding.UTF8, "application/json") };
        };
        ApiClient client = Client(environment: environment);

        await client.CheckinAsync(CancellationToken.None);

        Assert.Contains("fresh-install-token", _server.Requests.First(r => r.Path.EndsWith("device/enroll", StringComparison.Ordinal)).Body);
        Assert.Equal(enrolledId, File.ReadAllText(_folder.Combine("ProgramData", "DMS", "device-id.txt")));
        Assert.Equal(enrolledId, environment.Get("DMS_DEVICE_ID", EnvironmentVariableTarget.Machine));
        Assert.False(File.Exists(tokenFile));
    }

    [Fact]
    public async Task TheDeviceIdFile_WinsOverAStaleVariable_ThatTheServiceGotAtBoot()
    {
        // After an identity change the service process can still carry the old DMS_DEVICE_ID until Windows restarts.
        string current = Guid.NewGuid().ToString();
        string idFile = _folder.Combine("ProgramData", "DMS", "device-id.txt");
        Directory.CreateDirectory(Path.GetDirectoryName(idFile)!);
        File.WriteAllText(idFile, current);
        ApiClient client = Client();

        await client.CheckinAsync(CancellationToken.None);

        string checkin = _server.Requests.First(r => r.Path.EndsWith("device/checkin", StringComparison.Ordinal)).Body;
        Assert.Contains(current, checkin);
        Assert.DoesNotContain(_deviceId, checkin);
    }

    [Fact]
    public async Task AnUnknownDeviceAnswer_WithoutAnEnrolmentToken_KeepsTheIdentity_AndDoesNotEnrol()
    {
        string idFile = _folder.Combine("ProgramData", "DMS", "device-id.txt");
        Directory.CreateDirectory(Path.GetDirectoryName(idFile)!);
        File.WriteAllText(idFile, _deviceId);
        var environment = new FakeEnvironment();
        environment.Set("DMS_DEVICE_ID", _deviceId, EnvironmentVariableTarget.Machine);
        _server.Custom = _ => new HttpResponseMessage(HttpStatusCode.Unauthorized)
        {
            Content = new StringContent("""{"message":"Device request authentication failed.","reason":"unknown_device"}""", Encoding.UTF8, "application/json"),
        };
        ApiClient client = Client(environment: environment);

        await Assert.ThrowsAsync<HttpRequestException>(() => client.CheckinAsync(CancellationToken.None));

        Assert.DoesNotContain(_server.Requests, r => r.Path.EndsWith("device/enroll", StringComparison.Ordinal));
        Assert.Equal(_deviceId, File.ReadAllText(idFile));
        Assert.Equal(_deviceId, environment.Get("DMS_DEVICE_ID", EnvironmentVariableTarget.Machine));
    }

    [Fact]
    public async Task ASealedAgent_OnTheReferencePc_SendsNothingAtAll()
    {
        Environment.SetEnvironmentVariable("DMS_DEVICE_ID", null);
        var facts = new Dms.Agent.Tests.Imaging.FakeSealFacts();
        var seal = new AgentSeal(Bootstrap().DmsDirectory, facts);
        Assert.True(seal.Seal("image-token-0123456789abcdef", null, "test").Ok);

        await Assert.ThrowsAsync<AgentSealedException>(() => Client(seal: seal).CheckinAsync(CancellationToken.None));

        Assert.Empty(_server.Requests);
    }

    [Fact]
    public async Task ASealedImage_OnANewPc_EnrolsWithTheImageToken_DropsLeftoverIdentity_AndOpensTheSeal()
    {
        Environment.SetEnvironmentVariable("DMS_DEVICE_ID", null);
        var facts = new Dms.Agent.Tests.Imaging.FakeSealFacts();
        string dms = Bootstrap().DmsDirectory;
        var seal = new AgentSeal(dms, facts);
        Assert.True(seal.Seal("image-token-0123456789abcdef", null, "test").Ok);
        // An image copy that (wrongly) still carries an identity file: it must not be used.
        File.WriteAllText(Path.Combine(dms, "device-id.txt"), "11111111-2222-3333-4444-555555555555");
        facts.Sid = "S-1-5-21-4444444444-5555555555-6666666666"; // sysprep ran: this is a new PC
        string enrolledId = Guid.NewGuid().ToString();
        _server.Custom = path => new HttpResponseMessage(HttpStatusCode.OK)
        {
            Content = new StringContent(
                path.EndsWith("device/enroll", StringComparison.Ordinal)
                    ? "{\"device_id\":\"" + enrolledId + "\",\"bootstrap\":{\"checkin_interval_seconds\":60}}"
                    : """{"server_time":"2026-12-01T10:00:00Z","commands":[]}""",
                Encoding.UTF8,
                "application/json"),
        };

        await Client(seal: seal).CheckinAsync(CancellationToken.None);

        Assert.Contains("image-token-0123456789abcdef", _server.Requests.First(r => r.Path.EndsWith("device/enroll", StringComparison.Ordinal)).Body);
        Assert.Equal(enrolledId, File.ReadAllText(Path.Combine(dms, "device-id.txt")));
        Assert.False(seal.Status().Sealed);
        Assert.False(File.Exists(Path.Combine(dms, "enrollment-token.txt")));
    }

    [Fact]
    public async Task ASealedImage_ThatEnrolledButStoppedBeforeTheSealWasOpened_KeepsItsOwnIdentity()
    {
        Environment.SetEnvironmentVariable("DMS_DEVICE_ID", null);
        var facts = new Dms.Agent.Tests.Imaging.FakeSealFacts();
        string dms = Bootstrap().DmsDirectory;
        var seal = new AgentSeal(dms, facts);
        Assert.True(seal.Seal("image-token-0123456789abcdef", null, "test").Ok);
        facts.Sid = "S-1-5-21-4444444444-5555555555-6666666666"; // a new PC
        // The state a crash leaves after PersistDeviceId: the PC's own device id, the marker, the token already consumed, seal.json still there.
        string ownId = Guid.NewGuid().ToString();
        seal.RecordEnrollment(ownId);
        File.WriteAllText(Path.Combine(dms, "device-id.txt"), ownId);
        File.Delete(Path.Combine(dms, "enrollment-token.txt"));
        _server.Custom = _ => new HttpResponseMessage(HttpStatusCode.OK)
        {
            Content = new StringContent("""{"server_time":"2026-12-01T10:00:00Z","commands":[]}""", Encoding.UTF8, "application/json"),
        };

        await Client(seal: seal).CheckinAsync(CancellationToken.None);

        Assert.DoesNotContain(_server.Requests, r => r.Path.EndsWith("device/enroll", StringComparison.Ordinal));
        Assert.Equal(ownId, File.ReadAllText(Path.Combine(dms, "device-id.txt")));
        Assert.False(seal.Status().Sealed); // the seal is opened now
    }

    [Fact]
    public async Task TheKeyset_IsOnlyUsedWhenThePinnedRootSignedIt()
    {
        var root = new RootKey("root-1");
        AgentSecurityContext security = AgentSecurityContext.Create(Bootstrap(), _protector, useDefaultHardening: false, clock: () => _now);
        // Provision the root the way the installer does (the file next to the program).
        File.WriteAllText(_folder.Combine("BaseDir", "trust-bundle.json"), JsonSerializer.Serialize(root.Bundle()));
        security = AgentSecurityContext.Create(Bootstrap(), _protector, useDefaultHardening: false, clock: () => _now);
        ApiClient client = Client(security);

        _server.Custom = path => Json(path.EndsWith("device/keyset", StringComparison.Ordinal)
            ? JsonSerializer.Serialize(root.Keyset([RootKey.CommandKey("k1")], T0))
            : "{}");
        List<Dms.Agent.Core.Protocol.KeysetKeyDto> good = await client.GetKeysetAsync(CancellationToken.None);
        Assert.Equal(["k1"], good.Select(k => k.Kid));

        _server.Custom = path => Json(path.EndsWith("device/keyset", StringComparison.Ordinal)
            ? JsonSerializer.Serialize(new Dms.Agent.Core.Protocol.KeysetResponseDto { GeneratedAt = T0.AddMinutes(1), Keys = [RootKey.CommandKey("evil")] })
            : "{}");
        List<Dms.Agent.Core.Protocol.KeysetKeyDto> afterAttack = await client.GetKeysetAsync(CancellationToken.None);
        Assert.Equal(["k1"], afterAttack.Select(k => k.Kid)); // the unsigned keyset changed nothing

        _server.Custom = null;
        await client.CheckinAsync(CancellationToken.None);
        using JsonDocument body = _server.Body(_server.Requests.Count - 1);
        JsonElement report = body.RootElement.GetProperty("agent_security");
        Assert.Equal("rejected", report.GetProperty("trust_status").GetString());
        Assert.Contains(report.GetProperty("events").EnumerateArray(), e => e.GetProperty("kind").GetString() == "keyset_refused");
        Assert.Equal("root-1", report.GetProperty("trust_root_kids")[0].GetString());
        Assert.Equal("dpapi_machine", report.GetProperty("device_key_storage").GetString());
    }

    private static HttpResponseMessage Json(string json) => new(HttpStatusCode.OK) { Content = new StringContent(json, Encoding.UTF8, "application/json") };

    [Fact]
    public async Task SecurityEvents_AreReportedOnce_ThenForgotten_WhenTheServerAccepted()
    {
        AgentSecurityContext security = Security();
        security.Events.Record("agent_gap", "stopped for 20 minutes");
        ApiClient client = Client(security);

        await client.CheckinAsync(CancellationToken.None);
        await client.CheckinAsync(CancellationToken.None);

        using JsonDocument first = _server.Body(0);
        using JsonDocument second = _server.Body(1);
        Assert.Contains(first.RootElement.GetProperty("agent_security").GetProperty("events").EnumerateArray(), e => e.GetProperty("kind").GetString() == "agent_gap");
        Assert.DoesNotContain(second.RootElement.GetProperty("agent_security").GetProperty("events").EnumerateArray(), e => e.GetProperty("kind").GetString() == "agent_gap");
    }

    [Fact]
    public async Task WithAServerThatDidNotAnnounceDeltaSupport_EveryCheckinStillCarriesTheFullInventory()
    {
        ApiClient client = Client();

        await client.CheckinAsync(CancellationToken.None);
        _now = _now.AddMinutes(1);
        await client.CheckinAsync(CancellationToken.None);

        foreach (int index in new[] { 0, 1 })
        {
            using JsonDocument body = _server.Body(index);
            Assert.True(body.RootElement.TryGetProperty("inventory", out JsonElement inventory));
            Assert.True(inventory.TryGetProperty("installed_software", out _));
            Assert.False(body.RootElement.TryGetProperty("inventory_mode", out _)); // the legacy payload shape is unchanged
        }
    }

    [Fact]
    public async Task WithDeltaSupport_TheFullInventoryIsSentOnceAndOnTheSlowSchedule_NotOnEveryCheckin()
    {
        int collected = 0;
        _server.CheckinResponse = _ => """{"server_time":"2026-12-01T10:00:00Z","commands":[],"bootstrap":{"inventory_delta_supported":true,"inventory_full_interval_minutes":360,"inventory_collect_interval_seconds":300}}""";
        ApiClient client = Client(inventory: _ =>
        {
            collected++;
            return Task.FromResult(BigInventory());
        });

        await client.CheckinAsync(CancellationToken.None); // 0: server not known to support delta yet -> full (legacy shape)
        _now = _now.AddMinutes(1);
        await client.CheckinAsync(CancellationToken.None); // 1: delta supported, but the full inventory was never acknowledged as full in delta mode -> full
        _now = _now.AddMinutes(1);
        await client.CheckinAsync(CancellationToken.None); // 2: heartbeat only (collect interval not reached)
        _now = _now.AddMinutes(5);
        await client.CheckinAsync(CancellationToken.None); // 3: collect and compare: nothing changed
        _now = _now.AddHours(7);
        await client.CheckinAsync(CancellationToken.None); // 4: full again (6 h passed)

        string Mode(int i)
        {
            using JsonDocument d = _server.Body(i);
            return d.RootElement.TryGetProperty("inventory_mode", out JsonElement m) ? m.GetString()! : "legacy-full";
        }

        Assert.Equal(["legacy-full", "full", "unchanged", "delta", "full"], Enumerable.Range(0, 5).Select(Mode));
        Assert.Equal(4, collected); // the heartbeat did not run the collectors
        using JsonDocument heartbeat = _server.Body(2);
        Assert.False(heartbeat.RootElement.TryGetProperty("inventory", out _));
        Assert.True(heartbeat.RootElement.GetProperty("inventory_hashes").EnumerateObject().Any());
        using JsonDocument unchanged = _server.Body(3);
        Assert.Empty(unchanged.RootElement.GetProperty("inventory").EnumerateObject()); // delta with nothing changed
    }

    [Fact]
    public async Task APolicyWithAnInventorySchedule_OverridesTheDefaults_WithinClamps()
    {
        AgentSecurityContext security = Security();
        Assert.True(security.Policy.TryApply(new AgentPolicy { Version = 1, Inventory = new InventoryPolicy { FullIntervalMinutes = 1, CollectIntervalSeconds = 99999 } }, out _));

        Assert.Equal(15, security.Policy.Current.Inventory.FullIntervalMinutes);
        Assert.Equal(3600, security.Policy.Current.Inventory.CollectIntervalSeconds);
        await Task.CompletedTask;
    }

    public void Dispose()
    {
        _env.Dispose();
        _folder.Dispose();
    }
}

internal sealed class FakeEnvironment : IAgentEnvironment
{
    private readonly Dictionary<(string, EnvironmentVariableTarget), string?> _values = [];

    public string? Get(string name, EnvironmentVariableTarget target) => _values.GetValueOrDefault((name, target));

    public void Set(string name, string? value, EnvironmentVariableTarget target)
    {
        if (value is null)
        {
            _values.Remove((name, target));
        }
        else
        {
            _values[(name, target)] = value;
        }
    }
}

/// <summary>
/// A synthetic inventory with the shape and rough size of a real workstation (500 programs, 200 processes, 300 services, a large Windows
/// telemetry section). It is data made up for the tests: the sizes it produces are measurements of this fixture, not of a real device.
/// </summary>
internal static class SyntheticInventory
{
    public static Dictionary<string, object?> Create(int software = 500, int processes = 200, int services = 300, int telemetryRows = 600)
    {
        var random = new Random(42);
        return new Dictionary<string, object?>
        {
            ["collected_at"] = DateTimeOffset.UtcNow.ToString("O"),
            ["device_identity"] = new Dictionary<string, object?> { ["hostname"] = "LAB-PC-01", ["serial_number"] = "SN-1", ["manufacturer"] = "Contoso", ["model"] = "Model X" },
            ["cpu"] = new Dictionary<string, object?> { ["model"] = "Generic CPU @ 3.0GHz", ["logical_cores"] = 8 },
            ["memory"] = new Dictionary<string, object?> { ["total_bytes"] = 17179869184L, ["available_bytes"] = random.NextInt64(1_000_000_000, 9_000_000_000) },
            ["disks"] = new[] { new Dictionary<string, object?> { ["name"] = "C:\\", ["format"] = "NTFS", ["total_bytes"] = 512110190592L, ["free_bytes"] = 211110190592L } },
            ["network"] = new Dictionary<string, object?> { ["ip_addresses"] = new[] { "10.0.0.5" } },
            ["logged_in_sessions"] = new[] { new Dictionary<string, object?> { ["username"] = "student", ["id"] = "1", ["state"] = "Active" } },
            ["installed_software"] = Enumerable.Range(0, software).Select(i => new Dictionary<string, object?>
            {
                ["name"] = $"Application Number {i} Professional Edition",
                ["version"] = $"{i % 20}.{i % 7}.{i % 100}",
                ["publisher"] = $"Publisher {i % 40} Inc.",
                ["install_date"] = "20260101",
            }).ToList(),
            ["running_processes"] = Enumerable.Range(0, processes).Select(i => new Dictionary<string, object?>
            {
                ["name"] = $"process{i}",
                ["pid"] = 1000 + i,
                ["memory_bytes"] = random.NextInt64(1_000_000, 900_000_000), // changes on every sample
            }).ToList(),
            ["services"] = Enumerable.Range(0, services).Select(i => new Dictionary<string, object?> { ["name"] = $"Service{i}", ["state"] = i % 3 == 0 ? "STOPPED" : "RUNNING" }).ToList(),
            ["windows_telemetry"] = new Dictionary<string, object?>
            {
                ["collected_at_utc"] = DateTimeOffset.UtcNow.ToString("O"),
                ["basic_device_identity"] = new Dictionary<string, object?> { ["serial_number"] = "SN-1", ["bios"] = "1.2.3", ["os_build"] = "19045" },
                ["system_health_and_performance"] = new Dictionary<string, object?> { ["uptime_seconds"] = random.Next(1000, 900000), ["cpu_percent"] = random.Next(0, 100) },
                ["windows_event_logs"] = Enumerable.Range(0, telemetryRows).Select(i => new Dictionary<string, object?>
                {
                    ["id"] = 7000 + i % 50,
                    ["provider"] = $"Provider-{i % 30}",
                    ["time_utc"] = DateTimeOffset.UtcNow.AddSeconds(-i).ToString("O"),
                    ["message"] = $"Event message {i} with a typical amount of descriptive text about what happened on the computer",
                }).ToList(),
                ["security_posture"] = new Dictionary<string, object?>
                {
                    ["defender"] = new Dictionary<string, object?> { ["enabled"] = true, ["signature_version"] = "1.425.1.0" },
                    ["firewall_profiles"] = new[] { "Domain:On", "Private:On", "Public:On" },
                    ["bitlocker"] = new[] { new Dictionary<string, object?> { ["volume"] = "C:", ["protection"] = "On" } },
                    ["local_admins"] = Enumerable.Range(0, 5).Select(i => $"Admin{i}").ToArray(),
                },
                ["configuration_and_policy_state"] = new Dictionary<string, object?>
                {
                    ["startup_applications"] = Enumerable.Range(0, 40).Select(i => new Dictionary<string, object?> { ["name"] = $"Startup {i}", ["command"] = $"C:\\Program Files\\App{i}\\app.exe --background" }).ToList(),
                    ["scheduled_tasks"] = Enumerable.Range(0, 120).Select(i => new Dictionary<string, object?> { ["task_name"] = $"Task{i}", ["state"] = "Ready" }).ToList(),
                },
            },
        };
    }
}
