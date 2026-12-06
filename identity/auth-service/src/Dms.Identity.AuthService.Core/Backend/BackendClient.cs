using System.Net;
using System.Net.Http.Headers;
using System.Net.Http.Json;
using System.Security.Cryptography;
using System.Text.Json;
using Dms.Identity.AuthService.Config;
using Dms.Identity.AuthService.Directory;
using Dms.Identity.AuthService.Logon;
using Dms.Identity.AuthService.Security;
using Microsoft.Extensions.Logging;

namespace Dms.Identity.AuthService.Backend;

public enum ConfigFetchStatus
{
    /// <summary>The ETag still matches (HTTP 304).</summary>
    NotModified,
    Changed,
    Failed,
}

public sealed record ConfigFetchResult(ConfigFetchStatus Status, RemoteConfig? Config = null, string? ETag = null);

/// <summary>Health snapshot posted to the backend and returned by <c>GET /v1/health</c>.</summary>
public sealed record HealthReport(DateTimeOffset At, string Version, bool Configured, IReadOnlyList<HostHealth> Ldap, IReadOnlyList<DcHealth> Dcs);

/// <summary>Calls the backend uses on the loopback channel.</summary>
public interface IBackendApi
{
    Task<ConfigFetchResult> GetConfigAsync(string? etag, CancellationToken ct);

    /// <summary>Posts a batch of events. Returns <c>true</c> only when the backend accepted them.</summary>
    Task<bool> PostEventsAsync(IReadOnlyList<LogonEvent> events, CancellationToken ct);

    Task<bool> PostHealthAsync(HealthReport report, CancellationToken ct);
}

/// <summary>Where the local service token comes from (a file written by the backend).</summary>
public interface IServiceTokenProvider
{
    /// <summary>The current token, or <c>null</c> when the file is missing or empty (the backend has not created it yet).</summary>
    string? GetToken();
}

/// <summary>Reads the token file on every call, so a token rotated by DMS is picked up without a restart. The file is only read, never written.</summary>
public sealed class FileServiceTokenProvider(string path) : IServiceTokenProvider
{
    public string? GetToken()
    {
        try
        {
            string text = File.ReadAllText(path).Trim();
            return text.Length == 0 ? null : text;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }
}

/// <summary>
/// HTTP client for the DMS backend running on this same host. The base address must be a loopback address (checked here as well as
/// at start-up), redirects and proxies are off so the token and the config response can only travel on loopback.
/// Never logs response bodies of the config call.
///
/// Sealed delivery (when a key store is supplied): on first use the service registers its public key with the backend (authenticated by
/// the bootstrap token, proven with a signature of the new key). From then on every request carries an ECDSA signature over method,
/// request URI, timestamp, nonce and body digest, and the directory secrets in the config answer arrive only as AES-GCM ciphertext
/// sealed to that key. Against an older backend (no registration endpoint) the client falls back to the old bearer-only exchange and
/// logs a warning; <c>RequireSealed</c> turns that fallback into a refusal.
/// HTTPS to the backend is supported when the backend URL is https, always with normal certificate and host-name validation.
/// </summary>
public sealed class BackendClient : IBackendApi
{
    private static readonly JsonSerializerOptions Json = new(JsonSerializerDefaults.Web);
    private static readonly TimeSpan LegacyRecheck = TimeSpan.FromMinutes(10);
    private static readonly TimeSpan ReRegisterEvery = TimeSpan.FromMinutes(5);

    private readonly HttpClient _http;
    private readonly IServiceTokenProvider _tokens;
    private readonly ILogger<BackendClient> _log;
    private readonly IServiceKeyStore? _keys;
    private readonly bool _requireSealed;
    private readonly TimeProvider _time;
    private readonly object _gate = new();
    private bool _legacyBackend;
    private DateTimeOffset _legacyCheckAt;
    private DateTimeOffset _reRegisterAt;
    private bool _warnedLegacyBackend;
    private bool _warnedUnsealed;

    public BackendClient(HttpClient http, IServiceTokenProvider tokens, ILogger<BackendClient> log, IServiceKeyStore? keys = null, bool requireSealed = false, TimeProvider? time = null)
    {
        // Throws when the address is not loopback: refuse before any request, and therefore any token, leaves.
        LoopbackGuard.Require(http.BaseAddress?.ToString() ?? "");
        _http = http;
        _tokens = tokens;
        _log = log;
        _keys = keys;
        _requireSealed = requireSealed;
        _time = time ?? TimeProvider.System;
    }

    /// <summary>Builds the HttpClient this class should be used with: loopback base address, no redirects, no proxy, bounded timeout.</summary>
    public static HttpClient CreateHttpClient(BackendOptions options, HttpMessageHandler? handler = null)
    {
        var baseUri = LoopbackGuard.Require(options.BaseUrl);
        handler ??= CreateHandler(options, baseUri);
        return new HttpClient(handler) { BaseAddress = baseUri, Timeout = TimeSpan.FromSeconds(options.RequestTimeoutSeconds) };
    }

    /// <summary>
    /// The default handler. For an https backend with a configured CA the chain is checked against that CA (and the host name must match);
    /// without one the operating system trust store applies. Validation is never switched off.
    /// </summary>
    internal static SocketsHttpHandler CreateHandler(BackendOptions options, Uri baseUri)
    {
        var handler = new SocketsHttpHandler { AllowAutoRedirect = false, UseProxy = false, UseCookies = false };
        if (baseUri.Scheme == Uri.UriSchemeHttps && !string.IsNullOrWhiteSpace(options.CaPemPath))
        {
            string caPem = File.ReadAllText(options.CaPemPath);
            string host = baseUri.Host.Trim('[', ']');
            handler.SslOptions.RemoteCertificateValidationCallback = (_, certificate, _, _) =>
                certificate is not null && CertificateTrust.VerifyServer(new System.Security.Cryptography.X509Certificates.X509Certificate2(certificate), new[] { host }, caPem);
        }

        return handler;
    }

    public async Task<ConfigFetchResult> GetConfigAsync(string? etag, CancellationToken ct)
    {
        if (_tokens.GetToken() is null)
        {
            _log.LogWarning("The local service token is not available yet; will retry.");
            return new ConfigFetchResult(ConfigFetchStatus.Failed);
        }

        try
        {
            var (ok, key) = await EnsureSealedAsync(ct).ConfigureAwait(false);
            if (!ok)
            {
                return new ConfigFetchResult(ConfigFetchStatus.Failed);
            }

            using var request = NewRequest(HttpMethod.Get, "api/v1/identity/service/config", null, key, out string? nonce);
            if (request is null)
            {
                return new ConfigFetchResult(ConfigFetchStatus.Failed);
            }

            if (!string.IsNullOrEmpty(etag))
            {
                request.Headers.TryAddWithoutValidation("If-None-Match", etag);
            }

            using var response = await _http.SendAsync(request, ct).ConfigureAwait(false);
            if (response.StatusCode == HttpStatusCode.NotModified)
            {
                return new ConfigFetchResult(ConfigFetchStatus.NotModified);
            }

            if (!response.IsSuccessStatusCode)
            {
                _log.LogWarning("Backend config request failed with HTTP {Status}.", (int)response.StatusCode);
                if (key is not null && response.StatusCode is HttpStatusCode.Unauthorized or HttpStatusCode.Forbidden)
                {
                    // The backend may have lost or revoked our key (re-enrolment): offer the same key again, rarely.
                    await TryReRegisterAsync(key, ct).ConfigureAwait(false);
                }

                return new ConfigFetchResult(ConfigFetchStatus.Failed);
            }

            string body = await response.Content.ReadAsStringAsync(ct).ConfigureAwait(false);
            var config = ParseConfig(body);
            if (config is null)
            {
                return new ConfigFetchResult(ConfigFetchStatus.Failed);
            }

            if (key is not null && !OpenSecrets(config, key, nonce!))
            {
                return new ConfigFetchResult(ConfigFetchStatus.Failed);
            }

            var result = new ConfigFetchResult(ConfigFetchStatus.Changed, config, response.Headers.ETag?.ToString());
            if (key is not null && config.KeyRotation == true)
            {
                await RotateKeyAsync(ct).ConfigureAwait(false);
            }

            return result;
        }
        catch (Exception ex) when (ex is HttpRequestException or TaskCanceledException or JsonException)
        {
            _log.LogWarning("Backend config request failed: {Error}", ex.GetType().Name);
            return new ConfigFetchResult(ConfigFetchStatus.Failed);
        }
    }

    public Task<bool> PostEventsAsync(IReadOnlyList<LogonEvent> events, CancellationToken ct) =>
        PostAsync("api/v1/identity/logon-events", new { events }, ct);

    public Task<bool> PostHealthAsync(HealthReport report, CancellationToken ct) =>
        PostAsync("api/v1/identity/service/health", new
        {
            at = report.At,
            version = report.Version,
            ldap = report.Ldap.Select(h => new { host = h.Host, ok = h.Ok, ms = h.Ms }),
            dcs = report.Dcs.Select(d => new { host = d.Host, ok = d.Ok, ms = d.Ms, replication_ok = d.ReplicationOk }),
        }, ct);

    /// <summary>Accepts the config either as the object itself or wrapped in <c>{"data": ...}</c> (Laravel resources).</summary>
    public static RemoteConfig? ParseConfig(string body)
    {
        using var doc = JsonDocument.Parse(body);
        var root = doc.RootElement;
        if (root.ValueKind == JsonValueKind.Object && root.TryGetProperty("data", out var data) && data.ValueKind == JsonValueKind.Object)
        {
            root = data;
        }

        return root.ValueKind == JsonValueKind.Object ? root.Deserialize<RemoteConfig>() : null;
    }

    private async Task<bool> PostAsync(string path, object payload, CancellationToken ct)
    {
        try
        {
            var (ok, key) = await EnsureSealedAsync(ct).ConfigureAwait(false);
            if (!ok)
            {
                return false;
            }

            byte[] body = JsonSerializer.SerializeToUtf8Bytes(payload, Json);
            using var request = NewRequest(HttpMethod.Post, path, body, key, out _);
            if (request is null)
            {
                return false;
            }

            using var response = await _http.SendAsync(request, ct).ConfigureAwait(false);
            if (!response.IsSuccessStatusCode)
            {
                _log.LogWarning("Backend POST {Path} failed with HTTP {Status}.", path, (int)response.StatusCode);
            }

            return response.IsSuccessStatusCode;
        }
        catch (Exception ex) when (ex is HttpRequestException or TaskCanceledException)
        {
            _log.LogWarning("Backend POST {Path} failed: {Error}", path, ex.GetType().Name);
            return false;
        }
    }

    // ---- sealed delivery ----

    /// <summary>
    /// Makes sure the backend knows our key. Returns <c>(true, key)</c> in sealed mode, <c>(true, null)</c> when no key store is configured or the
    /// backend is an older version without key registration (legacy exchange), and <c>(false, null)</c> when it cannot be decided now.
    /// </summary>
    private async Task<(bool Ok, ServiceKey? Key)> EnsureSealedAsync(CancellationToken ct)
    {
        if (_keys is null)
        {
            return (true, null);
        }

        lock (_gate)
        {
            if (_legacyBackend && _time.GetUtcNow() < _legacyCheckAt)
            {
                return (true, null);
            }
        }

        if (_keys.Registered)
        {
            if (_keys.Pending is not null)
            {
                await FinishPendingRotationAsync(ct).ConfigureAwait(false);
            }

            return (true, _keys.Current);
        }

        var outcome = await RegisterAsync(_keys.Current, ct).ConfigureAwait(false);
        switch (outcome.Status)
        {
            case RegisterStatus.Accepted:
                _keys.MarkRegistered(outcome.ServiceId!);
                lock (_gate) { _legacyBackend = false; }
                // The administrator can compare this value with the fingerprint the dashboard shows.
                _log.LogInformation("Sealed delivery key registered with the backend. Sealed delivery key {KeyId}.", _keys.Current.KeyId);
                return (true, _keys.Current);
            case RegisterStatus.Unsupported:
                lock (_gate)
                {
                    _legacyBackend = true;
                    _legacyCheckAt = _time.GetUtcNow() + LegacyRecheck;
                    if (!_warnedLegacyBackend)
                    {
                        _warnedLegacyBackend = true;
                        _log.LogWarning("The backend does not support sealed secret delivery (older version). Falling back to the unsealed exchange on loopback; update the backend.");
                    }
                }

                if (_requireSealed)
                {
                    _log.LogError("Backend:RequireSealed is on and the backend cannot seal secrets; refusing its configuration.");
                    return (false, null);
                }

                return (true, null);
            case RegisterStatus.Refused:
                _log.LogError("The backend already has a different key for this service. Ask an administrator to rotate the key in the dashboard (Windows sign-in service, Sealed secret delivery).");
                return (false, null);
            default:
                return (false, null);
        }
    }

    private async Task TryReRegisterAsync(ServiceKey key, CancellationToken ct)
    {
        if (_time.GetUtcNow() < _reRegisterAt)
        {
            return;
        }

        _reRegisterAt = _time.GetUtcNow() + ReRegisterEvery;
        var outcome = await RegisterAsync(key, ct).ConfigureAwait(false);
        if (outcome.Status == RegisterStatus.Accepted)
        {
            _log.LogInformation("Sealed delivery key registered with the backend again. Sealed delivery key {KeyId}.", key.KeyId);
        }
    }

    private async Task RotateKeyAsync(CancellationToken ct)
    {
        var pending = _keys!.BeginRotation();
        await RegisterPendingAsync(pending, ct).ConfigureAwait(false);
    }

    private async Task FinishPendingRotationAsync(CancellationToken ct) => await RegisterPendingAsync(_keys!.Pending!, ct).ConfigureAwait(false);

    private async Task RegisterPendingAsync(ServiceKey pending, CancellationToken ct)
    {
        var outcome = await RegisterAsync(pending, ct).ConfigureAwait(false);
        switch (outcome.Status)
        {
            case RegisterStatus.Accepted:
                _keys!.CommitRotation(outcome.ServiceId!);
                _log.LogInformation("Sealed delivery key rotated. Sealed delivery key {KeyId}.", pending.KeyId);
                break;
            case RegisterStatus.Refused:
                _keys!.DiscardPending();
                _log.LogWarning("The backend refused the new key (no rotation is open); keeping the current one.");
                break;
        }
    }

    private enum RegisterStatus { Accepted, Refused, Unsupported, Failed }

    private readonly record struct RegisterOutcome(RegisterStatus Status, string? ServiceId = null);

    /// <summary>Registers <paramref name="key"/>'s public part. The request is signed with that same key (proof of possession) and sent with the bootstrap token.</summary>
    private async Task<RegisterOutcome> RegisterAsync(ServiceKey key, CancellationToken ct)
    {
        byte[] body = JsonSerializer.SerializeToUtf8Bytes(new { public_key = Convert.ToBase64String(key.PublicSpki) }, Json);
        using var request = NewRequest(HttpMethod.Post, "api/v1/identity/service/register-key", body, key, out _);
        if (request is null)
        {
            return new RegisterOutcome(RegisterStatus.Failed);
        }

        try
        {
            using var response = await _http.SendAsync(request, ct).ConfigureAwait(false);
            if (response.StatusCode is HttpStatusCode.NotFound or HttpStatusCode.MethodNotAllowed)
            {
                return new RegisterOutcome(RegisterStatus.Unsupported);
            }

            if (response.StatusCode == HttpStatusCode.Conflict)
            {
                return new RegisterOutcome(RegisterStatus.Refused);
            }

            if (!response.IsSuccessStatusCode)
            {
                _log.LogWarning("Registering the service key failed with HTTP {Status}.", (int)response.StatusCode);
                return new RegisterOutcome(RegisterStatus.Failed);
            }

            using var doc = JsonDocument.Parse(await response.Content.ReadAsStringAsync(ct).ConfigureAwait(false));
            string? serviceId = doc.RootElement.TryGetProperty("service_id", out var id) ? id.GetString() : null;
            return string.IsNullOrWhiteSpace(serviceId) ? new RegisterOutcome(RegisterStatus.Failed) : new RegisterOutcome(RegisterStatus.Accepted, serviceId);
        }
        catch (Exception ex) when (ex is HttpRequestException or TaskCanceledException or JsonException)
        {
            _log.LogWarning("Registering the service key failed: {Error}", ex.GetType().Name);
            return new RegisterOutcome(RegisterStatus.Failed);
        }
    }

    /// <summary>
    /// Replaces the secret fields of <paramref name="config"/> with the values opened from its sealed envelope. Returns <c>false</c> (nothing applied)
    /// when the envelope cannot be opened, or when it is missing and unsealed delivery is not acceptable.
    /// </summary>
    private bool OpenSecrets(RemoteConfig config, ServiceKey key, string requestNonce)
    {
        if (config.Sealed is null)
        {
            if (_requireSealed)
            {
                _log.LogError("The backend sent its configuration without sealing the secrets and Backend:RequireSealed is on; ignoring it.");
                return false;
            }

            if (!_warnedUnsealed)
            {
                _warnedUnsealed = true;
                _log.LogWarning("The backend sent its configuration without sealing the secrets (older backend or legacy delivery); update the backend.");
            }

            return true;
        }

        string? serviceId = _keys!.ServiceId ?? config.ServiceId;
        if (string.IsNullOrEmpty(serviceId))
        {
            _log.LogWarning("The sealed configuration has no service id; ignoring it.");
            return false;
        }

        try
        {
            var opened = new Dictionary<string, string>();
            foreach (string field in config.Sealed.Fields?.Keys ?? Enumerable.Empty<string>())
            {
                byte[] plain = SealedSecrets.Open(key.Ecdh, key.KeyId, config.Sealed, field, serviceId, requestNonce);
                try
                {
                    opened[field] = System.Text.Encoding.UTF8.GetString(plain);
                }
                finally
                {
                    CryptographicOperations.ZeroMemory(plain);
                }
            }

            foreach (var (field, value) in opened)
            {
                switch (field)
                {
                    case "openldap.search_password":
                        (config.OpenLdap ??= new RemoteConfig.RemoteOpenLdap()).SearchPassword = value;
                        break;
                    case "samba.reset_password":
                        (config.Samba ??= new RemoteConfig.RemoteSamba()).ResetPassword = value;
                        break;
                }
            }

            config.Sealed = null;
            return true;
        }
        catch (CryptographicException)
        {
            _log.LogWarning("Could not open the sealed configuration (wrong key, altered data or a replayed answer); keeping the previous settings.");
            return false;
        }
    }

    /// <summary>
    /// Builds a request with the bearer token and, when <paramref name="key"/> is given, the signature headers
    /// (<c>X-Dms-Key-Id</c>, <c>X-Dms-Timestamp</c>, <c>X-Dms-Nonce</c>, <c>X-Dms-Signature</c>).
    /// </summary>
    private HttpRequestMessage? NewRequest(HttpMethod method, string path, byte[]? body, ServiceKey? key, out string? nonce)
    {
        nonce = null;
        string? token = _tokens.GetToken();
        if (token is null)
        {
            _log.LogWarning("The local service token is not available yet; will retry.");
            return null;
        }

        var request = new HttpRequestMessage(method, path);
        request.Headers.Authorization = new AuthenticationHeaderValue("Bearer", token);
        request.Headers.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
        if (body is not null)
        {
            request.Content = new ByteArrayContent(body);
            request.Content.Headers.ContentType = new MediaTypeHeaderValue("application/json") { CharSet = "utf-8" };
        }

        if (key is not null)
        {
            string requestUri = new Uri(_http.BaseAddress!, path).PathAndQuery;
            string timestamp = _time.GetUtcNow().ToUnixTimeSeconds().ToString(System.Globalization.CultureInfo.InvariantCulture);
            nonce = Base64Url(RandomNumberGenerator.GetBytes(18));
            string canonical = SealedSecrets.CanonicalRequest(method.Method, requestUri, timestamp, nonce, body ?? Array.Empty<byte>(), key.KeyId);
            request.Headers.TryAddWithoutValidation("X-Dms-Key-Id", key.KeyId);
            request.Headers.TryAddWithoutValidation("X-Dms-Timestamp", timestamp);
            request.Headers.TryAddWithoutValidation("X-Dms-Nonce", nonce);
            request.Headers.TryAddWithoutValidation("X-Dms-Signature", Convert.ToBase64String(key.Sign(System.Text.Encoding.UTF8.GetBytes(canonical))));
        }

        return request;
    }

    private static string Base64Url(byte[] bytes) => Convert.ToBase64String(bytes).TrimEnd('=').Replace('+', '-').Replace('/', '_');
}
