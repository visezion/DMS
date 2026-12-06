using System.Net;
using System.Net.Http.Headers;
using System.Net.Http.Json;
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
/// at start-up), redirects and proxies are off so the token and the secrets in the config response can only travel on loopback.
/// Never logs response bodies of the config call (they contain the directory passwords).
/// </summary>
public sealed class BackendClient : IBackendApi
{
    private static readonly JsonSerializerOptions Json = new(JsonSerializerDefaults.Web);

    private readonly HttpClient _http;
    private readonly IServiceTokenProvider _tokens;
    private readonly ILogger<BackendClient> _log;

    public BackendClient(HttpClient http, IServiceTokenProvider tokens, ILogger<BackendClient> log)
    {
        // Throws when the address is not loopback: refuse before any request, and therefore any token, leaves.
        LoopbackGuard.Require(http.BaseAddress?.ToString() ?? "");
        _http = http;
        _tokens = tokens;
        _log = log;
    }

    /// <summary>Builds the HttpClient this class should be used with: loopback base address, no redirects, no proxy, bounded timeout.</summary>
    public static HttpClient CreateHttpClient(BackendOptions options, HttpMessageHandler? handler = null)
    {
        var baseUri = LoopbackGuard.Require(options.BaseUrl);
        handler ??= new SocketsHttpHandler { AllowAutoRedirect = false, UseProxy = false, UseCookies = false };
        return new HttpClient(handler) { BaseAddress = baseUri, Timeout = TimeSpan.FromSeconds(options.RequestTimeoutSeconds) };
    }

    public async Task<ConfigFetchResult> GetConfigAsync(string? etag, CancellationToken ct)
    {
        using var request = NewRequest(HttpMethod.Get, "api/v1/identity/service/config");
        if (request is null)
        {
            return new ConfigFetchResult(ConfigFetchStatus.Failed);
        }

        if (!string.IsNullOrEmpty(etag))
        {
            request.Headers.TryAddWithoutValidation("If-None-Match", etag);
        }

        try
        {
            using var response = await _http.SendAsync(request, ct).ConfigureAwait(false);
            if (response.StatusCode == HttpStatusCode.NotModified)
            {
                return new ConfigFetchResult(ConfigFetchStatus.NotModified);
            }

            if (!response.IsSuccessStatusCode)
            {
                _log.LogWarning("Backend config request failed with HTTP {Status}.", (int)response.StatusCode);
                return new ConfigFetchResult(ConfigFetchStatus.Failed);
            }

            string body = await response.Content.ReadAsStringAsync(ct).ConfigureAwait(false);
            var config = ParseConfig(body);
            return config is null
                ? new ConfigFetchResult(ConfigFetchStatus.Failed)
                : new ConfigFetchResult(ConfigFetchStatus.Changed, config, response.Headers.ETag?.ToString());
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
        using var request = NewRequest(HttpMethod.Post, path);
        if (request is null)
        {
            return false;
        }

        request.Content = JsonContent.Create(payload, options: Json);
        try
        {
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

    private HttpRequestMessage? NewRequest(HttpMethod method, string path)
    {
        string? token = _tokens.GetToken();
        if (token is null)
        {
            _log.LogWarning("The local service token is not available yet; will retry.");
            return null;
        }

        var request = new HttpRequestMessage(method, path);
        request.Headers.Authorization = new AuthenticationHeaderValue("Bearer", token);
        request.Headers.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
        return request;
    }
}
