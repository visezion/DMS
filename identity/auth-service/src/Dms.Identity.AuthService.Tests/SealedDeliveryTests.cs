using System.Collections.Concurrent;
using System.Net;
using System.Net.Security;
using System.Net.Sockets;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;
using Dms.Identity.AuthService.Backend;
using Dms.Identity.AuthService.Config;
using HostHealth = Dms.Identity.AuthService.Directory.HostHealth;
using DcHealth = Dms.Identity.AuthService.Directory.DcHealth;
using Dms.Identity.AuthService.Security;
using Dms.Identity.AuthService.Tests.Support;

namespace Dms.Identity.AuthService.Tests;

/// <summary>Sealed secret delivery: crypto, key storage, the client's registration/signing/fallback behaviour and the PHP interoperability vector.</summary>
public sealed class SealedDeliveryTests : IDisposable
{
    private const string ServiceId = "svc-0001";
    private const string Version = "cafe0001";
    private const string Nonce = "AAAAAAAAAAAAAAAAAAAAAA";
    private static readonly Dictionary<string, string> Fields = new()
    {
        ["openldap.search_password"] = Secrets.SearchPassword,
        ["samba.reset_password"] = Secrets.ResetPassword,
    };

    private readonly string _dir = Path.Combine(Path.GetTempPath(), "dms-sealed-" + Guid.NewGuid().ToString("N"));

    public void Dispose()
    {
        try { System.IO.Directory.Delete(_dir, true); } catch (IOException) { } catch (UnauthorizedAccessException) { }
    }

    private ServiceKeyStore NewStore(string? name = null) => new(Path.Combine(_dir, name ?? "service-key.dat"));

    // ---- crypto ----

    [Fact]
    public void Seal_then_open_round_trips_every_field_and_carries_no_plaintext()
    {
        using var key = ServiceKey.Generate();
        var env = SealedSecrets.Seal(key.PublicSpki, Fields, ServiceId, Version, Nonce);

        string json = JsonSerializer.Serialize(env);
        Assert.DoesNotContain(Secrets.SearchPassword, json);
        Assert.DoesNotContain(Secrets.ResetPassword, json);
        foreach (var (name, plain) in Fields)
        {
            Assert.Equal(plain, Encoding.UTF8.GetString(SealedSecrets.Open(key.Ecdh, key.KeyId, env, name, ServiceId, Nonce)));
        }
    }

    [Fact]
    public void Two_seals_of_the_same_value_differ()
    {
        using var key = ServiceKey.Generate();
        var a = SealedSecrets.Seal(key.PublicSpki, Fields, ServiceId, Version, Nonce);
        var b = SealedSecrets.Seal(key.PublicSpki, Fields, ServiceId, Version, Nonce);
        Assert.NotEqual(a.Fields!["openldap.search_password"], b.Fields!["openldap.search_password"]);
        Assert.NotEqual(a.Epk, b.Epk);
    }

    [Fact]
    public void Opening_with_another_key_fails()
    {
        using var key = ServiceKey.Generate();
        using var other = ServiceKey.Generate();
        var env = SealedSecrets.Seal(key.PublicSpki, Fields, ServiceId, Version, Nonce);

        // Even if the attacker claims the envelope was for them (same key id), the agreement differs and GCM fails.
        env.Kid = other.KeyId;
        Assert.Throws<CryptographicException>(() => SealedSecrets.Open(other.Ecdh, other.KeyId, env, "openldap.search_password", ServiceId, Nonce));
        env.Kid = key.KeyId;
        Assert.Throws<CryptographicException>(() => SealedSecrets.Open(other.Ecdh, key.KeyId, env, "openldap.search_password", ServiceId, Nonce));
        Assert.Throws<CryptographicException>(() => SealedSecrets.Open(other.Ecdh, other.KeyId, env, "openldap.search_password", ServiceId, Nonce));
    }

    [Theory]
    [InlineData(0)]   // nonce
    [InlineData(14)]  // ciphertext
    [InlineData(-1)]  // tag (last byte)
    public void Tampered_ciphertext_fails(int index)
    {
        using var key = ServiceKey.Generate();
        var env = SealedSecrets.Seal(key.PublicSpki, Fields, ServiceId, Version, Nonce);
        byte[] raw = Convert.FromBase64String(env.Fields!["openldap.search_password"]);
        raw[index < 0 ? raw.Length + index : index] ^= 0x01;
        env.Fields["openldap.search_password"] = Convert.ToBase64String(raw);

        Assert.Throws<CryptographicException>(() => SealedSecrets.Open(key.Ecdh, key.KeyId, env, "openldap.search_password", ServiceId, Nonce));
    }

    [Fact]
    public void Tampered_salt_or_ephemeral_key_fails()
    {
        using var key = ServiceKey.Generate();
        var env = SealedSecrets.Seal(key.PublicSpki, Fields, ServiceId, Version, Nonce);
        var salted = Clone(env);
        salted.Salt = Convert.ToBase64String(RandomNumberGenerator.GetBytes(32));
        Assert.Throws<CryptographicException>(() => SealedSecrets.Open(key.Ecdh, key.KeyId, salted, "samba.reset_password", ServiceId, Nonce));

        var swapped = Clone(env);
        using var attacker = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
        swapped.Epk = Convert.ToBase64String(attacker.ExportSubjectPublicKeyInfo());
        Assert.Throws<CryptographicException>(() => SealedSecrets.Open(key.Ecdh, key.KeyId, swapped, "samba.reset_password", ServiceId, Nonce));
    }

    [Fact]
    public void Aad_mismatch_fails_for_service_version_field_and_request_nonce()
    {
        using var key = ServiceKey.Generate();
        var env = SealedSecrets.Seal(key.PublicSpki, Fields, ServiceId, Version, Nonce);

        Assert.Throws<CryptographicException>(() => SealedSecrets.Open(key.Ecdh, key.KeyId, env, "openldap.search_password", "svc-other", Nonce));
        Assert.Throws<CryptographicException>(() => SealedSecrets.Open(key.Ecdh, key.KeyId, env, "openldap.search_password", ServiceId, "BBBBBBBBBBBBBBBBBBBBBB"));

        var newerVersion = Clone(env);
        newerVersion.Version = "cafe0002";
        Assert.Throws<CryptographicException>(() => SealedSecrets.Open(key.Ecdh, key.KeyId, newerVersion, "openldap.search_password", ServiceId, Nonce));

        // A value moved to another field name is refused.
        var moved = Clone(env);
        moved.Fields!["samba.reset_password"] = env.Fields!["openldap.search_password"];
        Assert.Throws<CryptographicException>(() => SealedSecrets.Open(key.Ecdh, key.KeyId, moved, "samba.reset_password", ServiceId, Nonce));
    }

    [Fact]
    public void Open_refuses_wrong_protocol_version_algorithm_or_missing_field_with_one_generic_error()
    {
        using var key = ServiceKey.Generate();
        var env = SealedSecrets.Seal(key.PublicSpki, Fields, ServiceId, Version, Nonce);
        foreach (var bad in new Action<SealedEnvelope>[] { e => e.V = 2, e => e.Alg = "none", e => e.Fields!.Remove("openldap.search_password"), e => e.Epk = "not-base64!" })
        {
            var copy = Clone(env);
            bad(copy);
            var ex = Assert.Throws<CryptographicException>(() => SealedSecrets.Open(key.Ecdh, key.KeyId, copy, "openldap.search_password", ServiceId, Nonce));
            Assert.DoesNotContain(Secrets.SearchPassword, ex.ToString());
        }
    }

    private static SealedEnvelope Clone(SealedEnvelope e) => JsonSerializer.Deserialize<SealedEnvelope>(JsonSerializer.Serialize(e))!;

    // ---- key storage ----

    [Fact]
    public void Key_is_created_once_and_reloaded_unchanged()
    {
        string id;
        using (var first = NewStore()) { id = first.Current.KeyId; Assert.False(first.Registered); first.MarkRegistered(ServiceId); }

        using var second = NewStore();
        Assert.Equal(id, second.Current.KeyId);
        Assert.True(second.Registered);
        Assert.Equal(ServiceId, second.ServiceId);
    }

    [Fact]
    public void Key_file_does_not_contain_the_private_key_in_the_clear_on_windows_and_is_restricted()
    {
        using var store = NewStore();
        string path = Path.Combine(_dir, "service-key.dat");
        byte[] file = File.ReadAllBytes(path);
        string text = Encoding.ASCII.GetString(file);
        Assert.StartsWith("DMSKEY1", text);

        if (OperatingSystem.IsWindows())
        {
            // DPAPI (machine scope): the PKCS#8 base64 of the key must not appear.
            Assert.DoesNotContain(Convert.ToBase64String(store.Current.Pkcs8).Substring(0, 40), text);
            var security = new FileInfo(path).GetAccessControl();
            Assert.True(security.AreAccessRulesProtected, "inheritance must be removed");
            var sids = security.GetAccessRules(true, false, typeof(System.Security.Principal.SecurityIdentifier)).Cast<System.Security.AccessControl.FileSystemAccessRule>()
                .Select(r => r.IdentityReference.Value).ToHashSet();
            var allowed = new HashSet<string> { new System.Security.Principal.SecurityIdentifier(System.Security.Principal.WellKnownSidType.LocalSystemSid, null).Value, System.Security.Principal.WindowsIdentity.GetCurrent().User!.Value };
            Assert.True(sids.IsSubsetOf(allowed), "only SYSTEM and the service account may have access, found: " + string.Join(",", sids));
        }
        else
        {
            Assert.Equal(UnixFileMode.UserRead | UnixFileMode.UserWrite, File.GetUnixFileMode(path));
        }
    }

    [Fact]
    public void Pending_key_survives_a_restart_and_commit_makes_it_current()
    {
        string oldId, pendingId;
        using (var s = NewStore())
        {
            oldId = s.Current.KeyId;
            pendingId = s.BeginRotation().KeyId;
            Assert.NotEqual(oldId, pendingId);
        }

        using var again = NewStore();
        Assert.Equal(oldId, again.Current.KeyId);
        Assert.Equal(pendingId, again.Pending!.KeyId);
        again.CommitRotation(ServiceId);
        Assert.Equal(pendingId, again.Current.KeyId);
        Assert.Null(again.Pending);
        using var third = NewStore();
        Assert.Equal(pendingId, third.Current.KeyId);
    }

    [Fact]
    public void A_corrupt_key_file_is_refused_not_replaced_silently()
    {
        using (NewStore()) { }
        File.WriteAllBytes(Path.Combine(_dir, "service-key.dat"), new byte[] { 1, 2, 3 });
        Assert.Throws<CryptographicException>(() => NewStore());
    }

    // ---- client behaviour against a fake backend ----

    /// <summary>A small backend that really verifies signatures, enforces the timestamp window and nonce cache, and seals with the real protocol.</summary>
    private sealed class FakeBackend : HttpMessageHandler
    {
        public bool SupportsSealing = true;
        public bool SealResponses = true;
        public bool RotationOpen;
        public byte[]? RegisteredSpki;
        public List<string> Paths { get; } = new();
        public List<IReadOnlyDictionary<string, string>> Headers { get; } = new();
        public HashSet<string> SeenNonces { get; } = new();
        public string? ReplayBody;
        public string? LastBody;

        protected override async Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken ct)
        {
            string path = request.RequestUri!.PathAndQuery;
            byte[] body = request.Content is null ? Array.Empty<byte>() : await request.Content.ReadAsByteArrayAsync(ct);
            Paths.Add(path);
            var headers = request.Headers.ToDictionary(h => h.Key, h => string.Join(",", h.Value));
            Headers.Add(headers);

            if (path.EndsWith("/register-key", StringComparison.Ordinal))
            {
                if (!SupportsSealing)
                {
                    return new HttpResponseMessage(HttpStatusCode.NotFound);
                }

                byte[] spki = Convert.FromBase64String(JsonNode.Parse(body)!["public_key"]!.GetValue<string>());
                if (!Verify(spki, request, headers, body))
                {
                    return new HttpResponseMessage(HttpStatusCode.Unauthorized);
                }

                if (RegisteredSpki is not null && !RegisteredSpki.SequenceEqual(spki) && !RotationOpen)
                {
                    return new HttpResponseMessage(HttpStatusCode.Conflict);
                }

                RegisteredSpki = spki;
                RotationOpen = false;
                return Json("{\"status\":\"registered\",\"service_id\":\"" + ServiceId + "\"}");
            }

            if (RegisteredSpki is not null)
            {
                if (!Verify(RegisteredSpki, request, headers, body))
                {
                    return new HttpResponseMessage(HttpStatusCode.Unauthorized);
                }
            }

            if (path.EndsWith("/service/config", StringComparison.Ordinal))
            {
                if (ReplayBody is not null)
                {
                    return Json(ReplayBody);
                }

                var obj = new JsonObject
                {
                    ["openldap"] = new JsonObject { ["base_dn"] = "dc=lab,dc=test", ["hosts"] = new JsonArray("ldap.lab.test") },
                    ["samba"] = new JsonObject { ["realm"] = "LAB.TEST" },
                    ["service_id"] = ServiceId,
                    ["key_rotation"] = RotationOpen,
                };
                if (RegisteredSpki is not null && SealResponses)
                {
                    var env = SealedSecrets.Seal(RegisteredSpki, Fields, ServiceId, Version, headers["X-Dms-Nonce"]);
                    obj["sealed"] = JsonNode.Parse(JsonSerializer.Serialize(env));
                }
                else
                {
                    obj["openldap"]!["search_password"] = Secrets.SearchPassword;
                    obj["samba"]!["reset_password"] = Secrets.ResetPassword;
                }

                LastBody = obj.ToJsonString();
                return Json(LastBody);
            }

            return new HttpResponseMessage(HttpStatusCode.OK);
        }

        private bool Verify(byte[] spki, HttpRequestMessage request, Dictionary<string, string> h, byte[] body)
        {
            if (!h.TryGetValue("X-Dms-Signature", out string? sig) || !h.TryGetValue("X-Dms-Nonce", out string? nonce) || !h.TryGetValue("X-Dms-Timestamp", out string? ts) || !h.TryGetValue("X-Dms-Key-Id", out string? kid))
            {
                return false;
            }

            if (kid != SealedSecrets.KeyId(spki) || Math.Abs(DateTimeOffset.UtcNow.ToUnixTimeSeconds() - long.Parse(ts)) > 300 || !SeenNonces.Add(nonce))
            {
                return false;
            }

            using var key = ECDsa.Create();
            key.ImportSubjectPublicKeyInfo(spki, out _);
            string canonical = SealedSecrets.CanonicalRequest(request.Method.Method, request.RequestUri!.PathAndQuery, ts, nonce, body, kid);
            return key.VerifyData(Encoding.UTF8.GetBytes(canonical), Convert.FromBase64String(sig), HashAlgorithmName.SHA256, DSASignatureFormat.Rfc3279DerSequence);
        }

        private static HttpResponseMessage Json(string json) => new(HttpStatusCode.OK) { Content = new StringContent(json, Encoding.UTF8, "application/json") };
    }

    private sealed class FixedToken(string? token) : IServiceTokenProvider
    {
        public string? GetToken() => token;
    }

    private sealed class Rig
    {
        public required FakeBackend Backend { get; init; }
        public required BackendClient Client { get; init; }
        public required ConcurrentQueue<string> Logs { get; init; }
        public required ServiceKeyStore Store { get; init; }
        public string AllLogs => string.Join("\n", Logs);
    }

    private Rig NewRig(Action<FakeBackend>? configure = null, bool requireSealed = false, bool withKeys = true)
    {
        var backend = new FakeBackend();
        configure?.Invoke(backend);
        var logs = new ConcurrentQueue<string>();
        var http = BackendClient.CreateHttpClient(new BackendOptions { BaseUrl = "http://127.0.0.1:8000" }, backend);
        var store = NewStore(Guid.NewGuid().ToString("N") + ".dat");
        var client = new BackendClient(http, new FixedToken("dmsls_token"), new ListLogger<BackendClient>(logs), withKeys ? store : null, requireSealed);
        return new Rig { Backend = backend, Client = client, Logs = logs, Store = store };
    }

    [Fact]
    public async Task Client_registers_its_key_signs_requests_and_opens_the_sealed_secrets()
    {
        var rig = NewRig();

        var result = await rig.Client.GetConfigAsync(null, CancellationToken.None);

        Assert.Equal(ConfigFetchStatus.Changed, result.Status);
        Assert.Equal(Secrets.SearchPassword, result.Config!.OpenLdap!.SearchPassword);
        Assert.Equal(Secrets.ResetPassword, result.Config.Samba!.ResetPassword);
        Assert.Equal("ldap.lab.test", result.Config.OpenLdap.Hosts![0]);
        Assert.Equal(new[] { "/api/v1/identity/service/register-key", "/api/v1/identity/service/config" }, rig.Backend.Paths);
        Assert.True(rig.Store.Registered);
        Assert.Equal(rig.Store.Current.PublicSpki, rig.Backend.RegisteredSpki);
        // The wire body of the sealed answer has no secret in the clear.
        Assert.DoesNotContain(Secrets.SearchPassword, rig.Backend.LastBody!);
        Assert.DoesNotContain(Secrets.ResetPassword, rig.Backend.LastBody!);
        // Neither the secrets nor the token are logged; the key id is.
        Assert.DoesNotContain(Secrets.SearchPassword, rig.AllLogs);
        Assert.DoesNotContain(Secrets.ResetPassword, rig.AllLogs);
        Assert.DoesNotContain("dmsls_token", rig.AllLogs);
        Assert.Contains(rig.Store.Current.KeyId, rig.AllLogs);
    }

    [Fact]
    public async Task Every_request_carries_a_fresh_nonce_and_a_valid_signature()
    {
        var rig = NewRig();
        await rig.Client.GetConfigAsync(null, CancellationToken.None);
        await rig.Client.GetConfigAsync(null, CancellationToken.None);
        await rig.Client.PostHealthAsync(new HealthReport(DateTimeOffset.UtcNow, "1", true, Array.Empty<HostHealth>(), Array.Empty<DcHealth>()), CancellationToken.None);

        var nonces = rig.Backend.Headers.Select(h => h["X-Dms-Nonce"]).ToList();
        Assert.Equal(nonces.Count, nonces.Distinct().Count());
        Assert.All(rig.Backend.Headers, h => Assert.Equal(rig.Store.Current.KeyId, h["X-Dms-Key-Id"]));
        // The fake backend verified each signature and would have answered 401 otherwise.
        Assert.Equal(4, rig.Backend.Paths.Count);
    }

    [Fact]
    public async Task A_replayed_sealed_answer_is_rejected_because_it_is_bound_to_the_request_nonce()
    {
        var rig = NewRig();
        Assert.Equal(ConfigFetchStatus.Changed, (await rig.Client.GetConfigAsync(null, CancellationToken.None)).Status);
        rig.Backend.ReplayBody = rig.Backend.LastBody;

        var second = await rig.Client.GetConfigAsync(null, CancellationToken.None);

        Assert.Equal(ConfigFetchStatus.Failed, second.Status);
        Assert.Contains("Could not open the sealed configuration", rig.AllLogs);
        Assert.DoesNotContain(Secrets.SearchPassword, rig.AllLogs);
    }

    [Fact]
    public async Task Old_backend_without_registration_falls_back_to_the_unsealed_exchange_with_a_warning()
    {
        var rig = NewRig(b => b.SupportsSealing = false);

        var result = await rig.Client.GetConfigAsync(null, CancellationToken.None);

        Assert.Equal(ConfigFetchStatus.Changed, result.Status);
        Assert.Equal(Secrets.SearchPassword, result.Config!.OpenLdap!.SearchPassword);
        Assert.Contains("does not support sealed secret delivery", rig.AllLogs);
        Assert.DoesNotContain(Secrets.SearchPassword, rig.AllLogs);
        Assert.False(rig.Store.Registered);
        Assert.DoesNotContain("X-Dms-Signature", rig.Backend.Headers.Last().Keys);
    }

    [Fact]
    public async Task RequireSealed_refuses_an_old_backend_and_an_unsealed_answer()
    {
        var old = NewRig(b => b.SupportsSealing = false, requireSealed: true);
        Assert.Equal(ConfigFetchStatus.Failed, (await old.Client.GetConfigAsync(null, CancellationToken.None)).Status);

        var unsealed = NewRig(b => b.SealResponses = false, requireSealed: true);
        Assert.Equal(ConfigFetchStatus.Failed, (await unsealed.Client.GetConfigAsync(null, CancellationToken.None)).Status);
        Assert.DoesNotContain(Secrets.SearchPassword, unsealed.AllLogs);
    }

    [Fact]
    public async Task Unsealed_answer_to_a_registered_service_is_accepted_with_a_warning_unless_required()
    {
        var rig = NewRig(b => b.SealResponses = false);
        var result = await rig.Client.GetConfigAsync(null, CancellationToken.None);
        Assert.Equal(ConfigFetchStatus.Changed, result.Status);
        Assert.Contains("without sealing the secrets", rig.AllLogs);
    }

    [Fact]
    public async Task A_different_key_already_registered_is_reported_and_nothing_is_applied()
    {
        using var other = ServiceKey.Generate();
        var rig = NewRig(b => b.RegisteredSpki = other.PublicSpki);

        var result = await rig.Client.GetConfigAsync(null, CancellationToken.None);

        Assert.Equal(ConfigFetchStatus.Failed, result.Status);
        Assert.Contains("rotate the key", rig.AllLogs);
        Assert.False(rig.Store.Registered);
    }

    [Fact]
    public async Task Key_rotation_requested_by_the_backend_registers_a_new_key_and_switches_to_it()
    {
        var rig = NewRig();
        await rig.Client.GetConfigAsync(null, CancellationToken.None);
        string oldId = rig.Store.Current.KeyId;
        rig.Backend.RotationOpen = true;

        Assert.Equal(ConfigFetchStatus.Changed, (await rig.Client.GetConfigAsync(null, CancellationToken.None)).Status);

        Assert.NotEqual(oldId, rig.Store.Current.KeyId);
        Assert.Null(rig.Store.Pending);
        Assert.Equal(rig.Store.Current.PublicSpki, rig.Backend.RegisteredSpki);
        Assert.Equal(ConfigFetchStatus.Changed, (await rig.Client.GetConfigAsync(null, CancellationToken.None)).Status);
        Assert.Equal(rig.Store.Current.KeyId, rig.Backend.Headers.Last()["X-Dms-Key-Id"]);
    }

    [Fact]
    public async Task Without_a_key_store_the_client_behaves_as_before()
    {
        var rig = NewRig(b => b.SupportsSealing = false, withKeys: false);
        var result = await rig.Client.GetConfigAsync(null, CancellationToken.None);
        Assert.Equal(ConfigFetchStatus.Changed, result.Status);
        Assert.Equal(new[] { "/api/v1/identity/service/config" }, rig.Backend.Paths);
    }

    // ---- HTTPS to the backend ----

    [Fact]
    public async Task Https_to_the_backend_validates_the_certificate_and_trusts_only_the_configured_ca()
    {
        using var cert = SelfSigned();
        string caFile = Path.Combine(_dir, "backend-ca.pem");
        System.IO.Directory.CreateDirectory(_dir);
        File.WriteAllText(caFile, cert.ExportCertificatePem());
        using var listener = new TcpListener(IPAddress.Loopback, 0);
        listener.Start();
        int port = ((IPEndPoint)listener.LocalEndpoint).Port;
        using var cts = new CancellationTokenSource(TimeSpan.FromSeconds(20));
        var server = Task.Run(async () =>
        {
            while (!cts.IsCancellationRequested)
            {
                try
                {
                    using var tcp = await listener.AcceptTcpClientAsync(cts.Token);
                    using var tls = new SslStream(tcp.GetStream());
                    await tls.AuthenticateAsServerAsync(cert);
                    var buffer = new byte[4096];
                    _ = await tls.ReadAsync(buffer, cts.Token);
                    await tls.WriteAsync(Encoding.ASCII.GetBytes("HTTP/1.1 304 Not Modified\r\nConnection: close\r\n\r\n"), cts.Token);
                }
                catch (Exception) when (!cts.IsCancellationRequested)
                {
                    // handshake refused by the client: keep serving
                }
                catch (OperationCanceledException)
                {
                    return;
                }
            }
        });

        string url = $"https://127.0.0.1:{port}";

        // Some security products intercept TLS even on loopback and re-sign the certificate; the handshake part cannot be tested there
        // (the deterministic handler test below still runs).
        string? seen = null;
        using (var probe = new TcpClient())
        {
            await probe.ConnectAsync(IPAddress.Loopback, port);
            using var ssl = new SslStream(probe.GetStream(), false, (_, c, _, _) => { seen = c?.GetCertHashString(); return true; });
            await ssl.AuthenticateAsClientAsync("127.0.0.1");
        }

        if (!string.Equals(seen, cert.Thumbprint, StringComparison.OrdinalIgnoreCase))
        {
            await cts.CancelAsync();
            listener.Stop();
            await server;
            return;
        }

        // Operating system trust store: the self-signed certificate is not trusted, so the call fails (no bypass).
        using (var strict = BackendClient.CreateHttpClient(new BackendOptions { BaseUrl = url }))
        {
            var client = new BackendClient(strict, new FixedToken("t"), new ListLogger<BackendClient>(new()));
            Assert.Equal(ConfigFetchStatus.Failed, (await client.GetConfigAsync(null, CancellationToken.None)).Status);
        }

        // With the DMS CA configured the same server is accepted.
        using (var trusting = BackendClient.CreateHttpClient(new BackendOptions { BaseUrl = url, CaPemPath = caFile }))
        {
            var client = new BackendClient(trusting, new FixedToken("t"), new ListLogger<BackendClient>(new()));
            Assert.Equal(ConfigFetchStatus.NotModified, (await client.GetConfigAsync(null, CancellationToken.None)).Status);
        }

        // A different CA does not vouch for it.
        string otherCa = Path.Combine(_dir, "other-ca.pem");
        using (var other = SelfSigned("other"))
        {
            File.WriteAllText(otherCa, other.ExportCertificatePem());
        }

        using (var wrong = BackendClient.CreateHttpClient(new BackendOptions { BaseUrl = url, CaPemPath = otherCa }))
        {
            var client = new BackendClient(wrong, new FixedToken("t"), new ListLogger<BackendClient>(new()));
            Assert.Equal(ConfigFetchStatus.Failed, (await client.GetConfigAsync(null, CancellationToken.None)).Status);
        }

        await cts.CancelAsync();
        listener.Stop();
        await server;
    }

    [Fact]
    public void Https_handler_checks_chain_and_host_name_and_never_skips_validation()
    {
        using var cert = SelfSigned();
        using var other = SelfSigned("other");
        System.IO.Directory.CreateDirectory(_dir);
        string ca = Path.Combine(_dir, "ca.pem");
        File.WriteAllText(ca, cert.ExportCertificatePem());

        // http, and https without a configured CA: the platform defaults apply (no callback that could weaken them).
        Assert.Null(BackendClient.CreateHandler(new BackendOptions(), new Uri("http://127.0.0.1:8000")).SslOptions.RemoteCertificateValidationCallback);
        Assert.Null(BackendClient.CreateHandler(new BackendOptions(), new Uri("https://127.0.0.1:8000")).SslOptions.RemoteCertificateValidationCallback);

        var handler = BackendClient.CreateHandler(new BackendOptions { CaPemPath = ca }, new Uri("https://127.0.0.1:8000"));
        var callback = handler.SslOptions.RemoteCertificateValidationCallback!;
        Assert.True(callback(this, cert, null, System.Net.Security.SslPolicyErrors.RemoteCertificateChainErrors));
        Assert.False(callback(this, other, null, System.Net.Security.SslPolicyErrors.None), "a certificate from another CA is refused even when the OS claims no errors");
        Assert.False(callback(this, null, null, System.Net.Security.SslPolicyErrors.None));

        // A certificate for another host name is refused even though it chains to the configured CA.
        string hostCa = Path.Combine(_dir, "ca2.pem");
        File.WriteAllText(hostCa, cert.ExportCertificatePem());
        var otherHost = BackendClient.CreateHandler(new BackendOptions { CaPemPath = hostCa }, new Uri("https://127.0.0.2:8000")).SslOptions.RemoteCertificateValidationCallback!;
        Assert.False(otherHost(this, cert, null, System.Net.Security.SslPolicyErrors.None));
        Assert.Equal(AllowRedirects(handler), false);
        Assert.False(handler.UseProxy);
    }

    private static bool AllowRedirects(SocketsHttpHandler h) => h.AllowAutoRedirect;

    private static X509Certificate2 SelfSigned(string cn = "backend")
    {
        using var rsa = RSA.Create(2048);
        var request = new CertificateRequest("CN=" + cn, rsa, HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
        request.CertificateExtensions.Add(new X509BasicConstraintsExtension(true, false, 0, true));
        request.CertificateExtensions.Add(new X509KeyUsageExtension(X509KeyUsageFlags.DigitalSignature | X509KeyUsageFlags.KeyCertSign, true));
        request.CertificateExtensions.Add(new X509EnhancedKeyUsageExtension(new OidCollection { new("1.3.6.1.5.5.7.3.1") }, false));
        var san = new SubjectAlternativeNameBuilder();
        san.AddIpAddress(IPAddress.Loopback);
        request.CertificateExtensions.Add(san.Build());
        using var created = request.CreateSelfSigned(DateTimeOffset.UtcNow.AddMinutes(-5), DateTimeOffset.UtcNow.AddDays(1));
        return new X509Certificate2(created.Export(X509ContentType.Pfx));
    }

    // ---- cross-language vector (PHP produced one half, .NET the other) ----

    private static JsonNode Vector()
    {
        string path = Path.Combine(AppContext.BaseDirectory, "TestVectors", "sealed-v1.json");
        return JsonNode.Parse(File.ReadAllText(path))!;
    }

    [Fact]
    public void Vector_php_sealed_values_open_in_dotnet_and_dotnet_reproduces_them_exactly()
    {
        var v = Vector();
        using var service = ECDiffieHellman.Create();
        service.ImportFromPem(v["service_private_pem"]!.GetValue<string>());
        byte[] spki = Convert.FromBase64String(v["service_public_spki_b64"]!.GetValue<string>());
        string kid = v["key_id"]!.GetValue<string>();
        Assert.Equal(kid, SealedSecrets.KeyId(spki));
        var ctx = v["context"]!;
        var plain = v["plaintexts"]!.AsObject().ToDictionary(p => p.Key, p => p.Value!.GetValue<string>());

        var env = v["php"]!["envelope"].Deserialize<SealedEnvelope>()!;
        foreach (var (field, expected) in plain)
        {
            Assert.Equal(expected, Encoding.UTF8.GetString(SealedSecrets.Open(service, kid, env, field, ctx["service_id"]!.GetValue<string>(), ctx["request_nonce"]!.GetValue<string>())));
        }

        // Same fixed inputs, .NET output must equal PHP output byte for byte.
        Assert.Equal(JsonSerializer.Serialize(env), JsonSerializer.Serialize(SealFixed(v["php"]!, spki, plain, ctx)));
    }

    [Fact]
    public void Vector_dotnet_sealed_values_are_checked_against_the_stored_ciphertext_and_open_in_dotnet()
    {
        var v = Vector();
        var d = v["dotnet"]!;
        Assert.NotNull(d["envelope"]); // produced by .NET, verified by PHP in VerifyDotnetHalfOfTheSealedVector
        using var service = ECDiffieHellman.Create();
        service.ImportFromPem(v["service_private_pem"]!.GetValue<string>());
        byte[] spki = Convert.FromBase64String(v["service_public_spki_b64"]!.GetValue<string>());
        var ctx = v["context"]!;
        var plain = v["plaintexts"]!.AsObject().ToDictionary(p => p.Key, p => p.Value!.GetValue<string>());
        var env = d["envelope"].Deserialize<SealedEnvelope>()!;

        Assert.Equal(JsonSerializer.Serialize(env), JsonSerializer.Serialize(SealFixed(d, spki, plain, ctx)));
        foreach (var (field, expected) in plain)
        {
            Assert.Equal(expected, Encoding.UTF8.GetString(SealedSecrets.Open(service, v["key_id"]!.GetValue<string>(), env, field, ctx["service_id"]!.GetValue<string>(), ctx["request_nonce"]!.GetValue<string>())));
        }
    }

    [Fact]
    public void Vector_request_signatures_cross_verify_and_canonical_strings_match()
    {
        var v = Vector();
        byte[] spki = Convert.FromBase64String(v["service_public_spki_b64"]!.GetValue<string>());
        string kid = v["key_id"]!.GetValue<string>();
        using var verifier = ECDsa.Create();
        verifier.ImportSubjectPublicKeyInfo(spki, out _);

        foreach (string half in new[] { "php", "dotnet" })
        {
            var h = v[half]!;
            var r = h["request"]!;
            string canonical = SealedSecrets.CanonicalRequest(r["method"]!.GetValue<string>(), r["uri"]!.GetValue<string>(), r["timestamp"]!.GetValue<string>(), r["nonce"]!.GetValue<string>(),
                Encoding.UTF8.GetBytes(r["body"]!.GetValue<string>()), kid);
            Assert.Equal(h["canonical"]!.GetValue<string>(), canonical);
            Assert.True(verifier.VerifyData(Encoding.UTF8.GetBytes(canonical), Convert.FromBase64String(h["signature_b64"]!.GetValue<string>()), HashAlgorithmName.SHA256, DSASignatureFormat.Rfc3279DerSequence),
                half + " signature must verify");
        }
    }

    internal static SealedEnvelope SealFixed(JsonNode half, byte[] spki, Dictionary<string, string> plain, JsonNode ctx)
    {
        using var ephemeral = ECDiffieHellman.Create();
        ephemeral.ImportFromPem(half["ephemeral_private_pem"]!.GetValue<string>());
        var nonces = half["nonces_hex"]!.AsObject().ToDictionary(p => p.Key, p => Convert.FromHexString(p.Value!.GetValue<string>()));
        return SealedSecrets.Seal(spki, plain, ctx["service_id"]!.GetValue<string>(), ctx["version"]!.GetValue<string>(), ctx["request_nonce"]!.GetValue<string>(),
            ephemeral, Convert.FromHexString(half["salt_hex"]!.GetValue<string>()), f => nonces[f]);
    }
}
