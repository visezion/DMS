using System.Net;
using System.Net.Http;
using System.Net.Security;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using System.Text;
using Dms.Identity.LogonService.Bridge;
using Dms.Identity.LogonService.Config;
using Dms.Identity.LogonService.Protocol;
using Microsoft.Extensions.Logging.Abstractions;
using Xunit;

namespace Dms.Identity.LogonService.Tests;

public class BridgeAndConfigTests
{
    private sealed class StubHandler(Func<HttpRequestMessage, byte[], Task<HttpResponseMessage>> respond) : HttpMessageHandler
    {
        protected override async Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken)
        {
            byte[] body = request.Content is null ? [] : await request.Content.ReadAsByteArrayAsync(cancellationToken);
            return await respond(request, body);
        }
    }

    private static HttpBridgeClient Client(Func<HttpRequestMessage, byte[], Task<HttpResponseMessage>> respond) =>
        new(new StaticConfig(T.Config()), new FakeDevice(), () => new StubHandler(respond));

    private static HttpResponseMessage Json(HttpStatusCode code, string json) =>
        new(code) { Content = new StringContent(json, Encoding.UTF8, "application/json") };

    [Fact]
    public async Task Request_body_follows_contract_section_3()
    {
        string? captured = null;
        Uri? url = null;
        using HttpBridgeClient client = Client((request, body) =>
        {
            captured = Encoding.UTF8.GetString(body);
            url = request.RequestUri;
            return Task.FromResult(Json(HttpStatusCode.OK, "{\"request_id\":\"x\",\"status\":\"aligned\",\"sam_account_name\":\"jdoe\",\"netbios_domain\":\"DMSLAB\",\"realm\":\"DMSLAB.EXAMPLE\"}"));
        });

        using LogonRequest request = T.Request("change_password", newPassword: T.NewSecret);
        BridgeReply reply = await client.VerifyAsync(new Uri("https://bridge1.example/base"), new BridgeRequest(request, "dev-1", "LAB01-PC01"), TimeSpan.FromSeconds(2), default);

        Assert.Equal("https://bridge1.example/base/v1/logon/verify", url!.ToString());
        using var doc = System.Text.Json.JsonDocument.Parse(captured!);
        var root = doc.RootElement;
        Assert.Equal("change_password", root.GetProperty("op").GetString());
        Assert.Equal("jdoe", root.GetProperty("username").GetString());
        Assert.Equal(T.Secret, root.GetProperty("password").GetString());
        Assert.Equal(T.NewSecret, root.GetProperty("new_password").GetString());
        Assert.Equal("dev-1", root.GetProperty("device_id").GetString());
        Assert.Equal("LAB01-PC01", root.GetProperty("computer").GetString());
        Assert.Equal(("aligned", "jdoe", "DMSLAB"), (reply.Status, reply.SamAccountName, reply.NetbiosDomain));
    }

    [Fact]
    public async Task Json_verdict_is_honoured_with_4xx_but_5xx_and_garbage_are_transport_failures()
    {
        using LogonRequest request = T.Request();
        var br = new BridgeRequest(request, "dev", "pc");
        var uri = new Uri("https://bridge1.example/");

        using (HttpBridgeClient limited = Client((_, _) => Task.FromResult(Json((HttpStatusCode)429, "{\"status\":\"denied\"}"))))
        {
            Assert.Equal("denied", (await limited.VerifyAsync(uri, br, TimeSpan.FromSeconds(2), default)).Status);
        }

        using (HttpBridgeClient fault = Client((_, _) => Task.FromResult(Json(HttpStatusCode.InternalServerError, "{\"status\":\"in_sync\"}"))))
        {
            await Assert.ThrowsAsync<BridgeTransportException>(() => fault.VerifyAsync(uri, br, TimeSpan.FromSeconds(2), default));
        }

        using (HttpBridgeClient garbage = Client((_, _) => Task.FromResult(Json(HttpStatusCode.OK, "<html>nope</html>"))))
        {
            await Assert.ThrowsAsync<BridgeTransportException>(() => garbage.VerifyAsync(uri, br, TimeSpan.FromSeconds(2), default));
        }

        using (HttpBridgeClient unknown = Client((_, _) => Task.FromResult(Json(HttpStatusCode.OK, "{\"status\":\"totally_new\"}"))))
        {
            await Assert.ThrowsAsync<BridgeTransportException>(() => unknown.VerifyAsync(uri, br, TimeSpan.FromSeconds(2), default));
        }
    }

    [Fact]
    public async Task Timeout_and_connect_failures_become_transport_exceptions_without_secrets()
    {
        using LogonRequest request = T.Request();
        var br = new BridgeRequest(request, "dev", "pc");
        var uri = new Uri("https://bridge1.example/");

        using (HttpBridgeClient slow = Client(async (_, _) =>
        {
            await Task.Delay(TimeSpan.FromSeconds(10));
            return Json(HttpStatusCode.OK, "{}");
        }))
        {
            var ex = await Assert.ThrowsAsync<BridgeTransportException>(() => slow.VerifyAsync(uri, br, TimeSpan.FromMilliseconds(300), default));
            Assert.Equal("timeout", ex.Message);
        }

        using (HttpBridgeClient refused = Client((_, _) => throw new HttpRequestException("connection refused to internal-host.corp with " + T.Secret)))
        {
            var ex = await Assert.ThrowsAsync<BridgeTransportException>(() => refused.VerifyAsync(uri, br, TimeSpan.FromSeconds(2), default));
            Assert.DoesNotContain("internal-host", ex.Message);
            Assert.DoesNotContain(T.Secret, ex.ToString());
        }
    }

    [Fact]
    public async Task Caller_cancellation_is_not_reported_as_a_bridge_timeout()
    {
        using LogonRequest request = T.Request();
        using var cts = new CancellationTokenSource();
        using HttpBridgeClient slow = Client(async (_, _) =>
        {
            await Task.Delay(TimeSpan.FromSeconds(10));
            return Json(HttpStatusCode.OK, "{}");
        });
        cts.CancelAfter(200);
        await Assert.ThrowsAnyAsync<OperationCanceledException>(() =>
            slow.VerifyAsync(new Uri("https://bridge1.example/"), new BridgeRequest(request, "d", "p"), TimeSpan.FromSeconds(5), cts.Token));
    }

    // ---- pinned CA ----

    private static (X509Certificate2 Ca, X509Certificate2 Leaf) Pki(string leafName, bool otherCa = false)
    {
        using var caKey = ECDsa.Create(ECCurve.NamedCurves.nistP256);
        var caReq = new CertificateRequest(otherCa ? "CN=Other CA" : "CN=DMS Test CA", caKey, HashAlgorithmName.SHA256);
        caReq.CertificateExtensions.Add(new X509BasicConstraintsExtension(true, false, 0, true));
        caReq.CertificateExtensions.Add(new X509KeyUsageExtension(X509KeyUsageFlags.KeyCertSign, true));
        X509Certificate2 ca = caReq.CreateSelfSigned(DateTimeOffset.UtcNow.AddDays(-5), DateTimeOffset.UtcNow.AddDays(30));

        using var leafKey = ECDsa.Create(ECCurve.NamedCurves.nistP256);
        var leafReq = new CertificateRequest("CN=" + leafName, leafKey, HashAlgorithmName.SHA256);
        var san = new SubjectAlternativeNameBuilder();
        san.AddDnsName(leafName);
        leafReq.CertificateExtensions.Add(san.Build());
        X509Certificate2 leaf = leafReq.Create(ca, DateTimeOffset.UtcNow.AddDays(-1), DateTimeOffset.UtcNow.AddDays(10), RandomNumberGenerator.GetBytes(8));
        return (new X509Certificate2(ca.Export(X509ContentType.Cert)), new X509Certificate2(leaf.Export(X509ContentType.Cert)));
    }

    [Fact]
    public void Pinned_validator_accepts_a_chain_to_the_pinned_ca()
    {
        var (ca, leaf) = Pki("bridge1.example");
        var pins = PinnedCaValidator.ParsePins(ca.ExportCertificatePem());
        Assert.True(PinnedCaValidator.Validate(leaf, null, SslPolicyErrors.RemoteCertificateChainErrors, pins));
    }

    [Fact]
    public void Pinned_validator_rejects_a_certificate_from_another_ca()
    {
        var (pinned, _) = Pki("x.example");
        var (_, rogueLeaf) = Pki("bridge1.example", otherCa: true);
        var pins = PinnedCaValidator.ParsePins(pinned.ExportCertificatePem());
        Assert.False(PinnedCaValidator.Validate(rogueLeaf, null, SslPolicyErrors.RemoteCertificateChainErrors, pins));
    }

    [Fact]
    public void Pinned_validator_rejects_a_hostname_mismatch_and_an_empty_pin()
    {
        var (ca, leaf) = Pki("bridge1.example");
        var pins = PinnedCaValidator.ParsePins(ca.ExportCertificatePem());
        Assert.False(PinnedCaValidator.Validate(leaf, null, SslPolicyErrors.RemoteCertificateChainErrors | SslPolicyErrors.RemoteCertificateNameMismatch, pins));
        Assert.False(PinnedCaValidator.Validate(leaf, null, SslPolicyErrors.None, PinnedCaValidator.ParsePins("")));
    }

    /// <summary>Real root -> issuing -> server chain, like the one the backend ships as bridge_ca_pem (issuing CA + root).</summary>
    private static (X509Certificate2 Root, X509Certificate2 Issuing, X509Certificate2 Server) Chain3(string host, string? ekuOid = "1.3.6.1.5.5.7.3.1")
    {
        using var rootKey = ECDsa.Create(ECCurve.NamedCurves.nistP256);
        var rootReq = new CertificateRequest("CN=DMS Root", rootKey, HashAlgorithmName.SHA256);
        rootReq.CertificateExtensions.Add(new X509BasicConstraintsExtension(true, true, 1, true));
        rootReq.CertificateExtensions.Add(new X509KeyUsageExtension(X509KeyUsageFlags.KeyCertSign | X509KeyUsageFlags.CrlSign, true));
        using X509Certificate2 root = rootReq.CreateSelfSigned(DateTimeOffset.UtcNow.AddDays(-5), DateTimeOffset.UtcNow.AddDays(60));

        using var issKey = ECDsa.Create(ECCurve.NamedCurves.nistP256);
        var issReq = new CertificateRequest("CN=DMS Issuing CA", issKey, HashAlgorithmName.SHA256);
        issReq.CertificateExtensions.Add(new X509BasicConstraintsExtension(true, true, 0, true));
        issReq.CertificateExtensions.Add(new X509KeyUsageExtension(X509KeyUsageFlags.KeyCertSign, true));
        using X509Certificate2 issuingPublic = issReq.Create(root, DateTimeOffset.UtcNow.AddDays(-4), DateTimeOffset.UtcNow.AddDays(40), RandomNumberGenerator.GetBytes(8));
        using X509Certificate2 issuing = issuingPublic.CopyWithPrivateKey(issKey);

        using var leafKey = ECDsa.Create(ECCurve.NamedCurves.nistP256);
        var leafReq = new CertificateRequest("CN=" + host, leafKey, HashAlgorithmName.SHA256);
        var san = new SubjectAlternativeNameBuilder();
        san.AddDnsName(host);
        leafReq.CertificateExtensions.Add(san.Build());
        if (ekuOid is not null)
        {
            leafReq.CertificateExtensions.Add(new X509EnhancedKeyUsageExtension([new Oid(ekuOid)], false));
        }

        using X509Certificate2 leaf = leafReq.Create(issuing, DateTimeOffset.UtcNow.AddDays(-1), DateTimeOffset.UtcNow.AddDays(10), RandomNumberGenerator.GetBytes(8));
        return (new X509Certificate2(root.Export(X509ContentType.Cert)), new X509Certificate2(issuingPublic.Export(X509ContentType.Cert)), new X509Certificate2(leaf.Export(X509ContentType.Cert)));
    }

    private static X509Chain Presented(X509Certificate2 root, X509Certificate2 issuing, X509Certificate2 server)
    {
        // What TLS hands the callback: the chain the platform built for the server's leaf + intermediate (the root is not sent).
        var presented = new X509Chain();
        presented.ChainPolicy.TrustMode = X509ChainTrustMode.CustomRootTrust;
        presented.ChainPolicy.CustomTrustStore.Add(root);
        presented.ChainPolicy.ExtraStore.Add(issuing);
        presented.ChainPolicy.RevocationMode = X509RevocationMode.NoCheck;
        Assert.True(presented.Build(server));
        return presented;
    }

    [Fact]
    public void Pinned_validator_accepts_a_real_chain_with_the_issuing_ca_and_root_pinned()
    {
        var (root, issuing, server) = Chain3("bridge1.example");
        // The same PEM bundle the backend sends: issuing CA first, then root.
        var pins = PinnedCaValidator.ParsePins(issuing.ExportCertificatePem() + root.ExportCertificatePem());
        Assert.Equal(2, pins.Count);

        Assert.True(PinnedCaValidator.Validate(server, null, SslPolicyErrors.RemoteCertificateChainErrors, pins));
        using X509Chain presented = Presented(root, issuing, server);
        Assert.True(PinnedCaValidator.Validate(server, presented, SslPolicyErrors.None, pins));
    }

    [Fact]
    public void Pinned_validator_accepts_a_server_when_only_the_root_is_pinned()
    {
        var (root, issuing, server) = Chain3("bridge1.example");
        using X509Chain presented = Presented(root, issuing, server);
        Assert.True(PinnedCaValidator.Validate(server, presented, SslPolicyErrors.None, PinnedCaValidator.ParsePins(root.ExportCertificatePem())));
    }

    [Fact]
    public void Pinned_validator_rejects_a_server_certificate_from_a_different_pki_with_the_same_names()
    {
        var (root, issuing, _) = Chain3("bridge1.example");
        var (_, _, rogue) = Chain3("bridge1.example");
        var pins = PinnedCaValidator.ParsePins(issuing.ExportCertificatePem() + root.ExportCertificatePem());
        Assert.False(PinnedCaValidator.Validate(rogue, null, SslPolicyErrors.RemoteCertificateChainErrors, pins));
    }

    [Fact]
    public void Pinned_validator_rejects_a_client_auth_only_certificate_of_the_pinned_ca_as_the_bridge()
    {
        var (root, issuing, clientOnly) = Chain3("bridge1.example", ekuOid: "1.3.6.1.5.5.7.3.2");
        var pins = PinnedCaValidator.ParsePins(issuing.ExportCertificatePem() + root.ExportCertificatePem());
        Assert.False(PinnedCaValidator.Validate(clientOnly, null, SslPolicyErrors.None, pins));
    }

    [Fact]
    public async Task A_garbage_pinned_ca_is_a_tls_failure_not_an_unhandled_exception()
    {
        string garbage = "-----BEGIN CERTIFICATE-----\nAAAAAAAA\n-----END CERTIFICATE-----";
        var config = new StaticConfig(T.Config() with { BridgeCaPem = garbage });
        using var client = new HttpBridgeClient(config, new FakeDevice());
        using LogonRequest request = T.Request();
        var ex = await Assert.ThrowsAsync<BridgeTransportException>(() =>
            client.VerifyAsync(new Uri("https://bridge1.example/"), new BridgeRequest(request, "d", "p"), TimeSpan.FromSeconds(1), default));
        Assert.Equal("tls_failure", ex.Message);
    }

    // ---- config ----

    [Fact]
    public void Config_keeps_only_https_bridges_and_clamps_timeouts()
    {
        var config = LogonServiceConfig.Parse(Encoding.UTF8.GetBytes(
            "{\"bridges\":[\"http://insecure.example/\",\"https://user:pw@x.example/\",\"https://ok.example:8443/\",\"not a url\",5],\"bridge_timeout_ms\":999999,\"on_bridge_unavailable\":\"DENY\"}"));
        Assert.Equal(["https://ok.example:8443/"], config.Bridges.Select(b => b.ToString()));
        Assert.Equal(6000, config.BridgeTimeoutMs);
        Assert.Equal(BridgeUnavailablePolicy.Deny, config.OnBridgeUnavailable);
    }

    [Fact]
    public void Config_defaults_are_safe()
    {
        var config = LogonServiceConfig.Parse("{}"u8.ToArray());
        Assert.Empty(config.Bridges);
        Assert.Equal(4000, config.BridgeTimeoutMs);
        Assert.Equal(BridgeUnavailablePolicy.Deny, config.OnBridgeUnavailable); // strict online is the default
        Assert.Equal(24, config.OfflineGraceHours);
        Assert.False(config.UniversityOnly);
    }

    [Theory]
    [InlineData("{\"university_only\":true}", true)]
    [InlineData("{\"university_only\":false}", false)]
    [InlineData("{\"university_only\":\"yes\"}", false)]
    public void Config_accepts_the_university_only_key(string json, bool expected)
    {
        var config = LogonServiceConfig.Parse(Encoding.UTF8.GetBytes(json));
        Assert.Equal(expected, config.UniversityOnly);
        Assert.Equal(4000, config.BridgeTimeoutMs);
    }

    [Fact]
    public void Config_file_hot_reloads_and_keeps_the_last_good_version_on_errors()
    {
        string dir = Path.Combine(Path.GetTempPath(), "dms-logon-test-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(dir);
        string path = Path.Combine(dir, "config.json");
        try
        {
            File.WriteAllText(path, "{\"bridges\":[\"https://a.example/\"],\"on_bridge_unavailable\":\"deny\"}");
            var provider = new FileConfigProvider(path, NullLogger<FileConfigProvider>.Instance, TimeSpan.Zero);
            Assert.Equal("https://a.example/", provider.Current.Bridges.Single().ToString());

            File.WriteAllText(path, "{\"bridges\":[\"https://b.example/\",\"https://c.example/\"],\"on_bridge_unavailable\":\"native\"}");
            Assert.Equal(2, provider.Current.Bridges.Count);
            Assert.Equal(BridgeUnavailablePolicy.Native, provider.Current.OnBridgeUnavailable);

            File.WriteAllText(path, "{ this is not json");
            Assert.Equal(2, provider.Current.Bridges.Count);
        }
        finally
        {
            Directory.Delete(dir, true);
        }
    }

    [Fact]
    public void Device_id_is_taken_only_from_a_guid_subject()
    {
        Assert.Equal("aaaaaaaa-0000-0000-0000-000000000001", MachineStoreDeviceIdentityProvider.DeviceIdFromSubject("CN=aaaaaaaa-0000-0000-0000-000000000001"));
        Assert.Null(MachineStoreDeviceIdentityProvider.DeviceIdFromSubject("CN=laptop.example"));
        Assert.Null(MachineStoreDeviceIdentityProvider.DeviceIdFromSubject("O=x, CN=aaaaaaaa-0000-0000-0000-000000000001"));
    }
}
