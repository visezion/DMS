using System.Text.Json;

namespace Dms.Agent.Core.Transport;

/// <summary>
/// The ordered list of endpoints an agent may talk to: the configured DMS server and, after it, branch relays (<c>DMS_API_FALLBACK_URLS</c>,
/// <c>%ProgramData%\DMS\api-fallback-urls.txt</c> or appsettings <c>Dms:FallbackApiBaseUrls</c>). The list is ordered by preference as configured: the
/// primary first. A relay is only a transport. Commands are verified against the pinned keyset, device requests are signed by the device, artifacts
/// are verified by hash and package signature, so a relay can delay or withhold, never forge.
/// A failed endpoint is skipped for an exponentially growing back-off (15 s, 30 s, ... at most 15 min); when every endpoint is in back-off the one
/// that comes back first is tried anyway, so the agent never stops trying.
/// </summary>
public sealed class FailoverEndpoints
{
    public static readonly TimeSpan BaseBackoff = TimeSpan.FromSeconds(15);
    public static readonly TimeSpan MaxBackoff = TimeSpan.FromMinutes(15);

    private readonly object _gate = new();
    private readonly List<Uri> _origins;
    private readonly Dictionary<string, (int Failures, DateTimeOffset RetryAt)> _state = new(StringComparer.Ordinal);
    private readonly Func<DateTimeOffset> _clock;

    /// <param name="origins">Absolute http(s) URLs; only scheme, host and port are used. The first is the primary (the configured DMS server).</param>
    public FailoverEndpoints(IEnumerable<Uri> origins, Func<DateTimeOffset>? clock = null)
    {
        _clock = clock ?? (() => DateTimeOffset.UtcNow);
        _origins = [];
        foreach (Uri uri in origins)
        {
            var origin = new Uri(uri.GetLeftPart(UriPartial.Authority));
            if (!_origins.Any(o => SameOrigin(o, origin)))
            {
                _origins.Add(origin);
            }
        }

        if (_origins.Count == 0)
        {
            throw new ArgumentException("At least one endpoint is required.", nameof(origins));
        }
    }

    public Uri Primary => _origins[0];

    public IReadOnlyList<Uri> All => _origins;

    public bool HasAlternatives => _origins.Count > 1;

    public bool IsPrimary(Uri uri) => SameOrigin(Primary, uri);

    public static bool SameOrigin(Uri a, Uri b) =>
        string.Equals(a.GetLeftPart(UriPartial.Authority), b.GetLeftPart(UriPartial.Authority), StringComparison.OrdinalIgnoreCase);

    /// <summary>The order to try now: endpoints that are not in back-off (configured order), then the ones in back-off (soonest retry first).</summary>
    public IReadOnlyList<Uri> Candidates()
    {
        lock (_gate)
        {
            DateTimeOffset now = _clock();
            var ready = new List<Uri>();
            var waiting = new List<(Uri Uri, DateTimeOffset At)>();
            foreach (Uri origin in _origins)
            {
                if (_state.TryGetValue(Key(origin), out var s) && s.RetryAt > now)
                {
                    waiting.Add((origin, s.RetryAt));
                }
                else
                {
                    ready.Add(origin);
                }
            }

            ready.AddRange(waiting.OrderBy(w => w.At).Select(w => w.Uri));
            return ready;
        }
    }

    public void ReportSuccess(Uri origin)
    {
        lock (_gate)
        {
            _state.Remove(Key(origin));
        }
    }

    public void ReportFailure(Uri origin)
    {
        lock (_gate)
        {
            int failures = _state.TryGetValue(Key(origin), out var s) ? s.Failures + 1 : 1;
            double seconds = Math.Min(MaxBackoff.TotalSeconds, BaseBackoff.TotalSeconds * Math.Pow(2, Math.Min(failures - 1, 10)));
            _state[Key(origin)] = (failures, _clock().AddSeconds(seconds));
        }
    }

    public int Failures(Uri origin)
    {
        lock (_gate)
        {
            return _state.TryGetValue(Key(origin), out var s) ? s.Failures : 0;
        }
    }

    private static string Key(Uri origin) => origin.GetLeftPart(UriPartial.Authority).ToLowerInvariant();

    /// <summary>The same path and query on another origin. The device signature covers path and query but not the host, so a request keeps its signature.</summary>
    public static Uri Rebase(Uri requestUri, Uri origin) => new(new Uri(origin.GetLeftPart(UriPartial.Authority)), requestUri.PathAndQuery);
}

/// <summary>Reads the extra (relay) endpoints from the environment, a text file and appsettings. Each one must pass the transport policy (HTTPS, or the lab override).</summary>
public static class EndpointListReader
{
    public const string EnvironmentVariable = "DMS_API_FALLBACK_URLS";

    public static IReadOnlyList<string> ReadRaw(Func<string, string?> environment, string? filePath, JsonElement? appSettings)
    {
        var list = new List<string>();
        void AddAll(IEnumerable<string> values)
        {
            foreach (string v in values.Select(v => v.Trim()).Where(v => v.Length > 0 && !v.StartsWith('#')))
            {
                list.Add(v);
            }
        }

        AddAll((environment(EnvironmentVariable) ?? string.Empty).Split([',', ';', '\n', '\r'], StringSplitOptions.RemoveEmptyEntries));
        if (filePath is not null && File.Exists(filePath))
        {
            try
            {
                AddAll(File.ReadAllLines(filePath));
            }
            catch (IOException)
            {
                // an unreadable list is the empty list
            }
        }

        if (appSettings is { ValueKind: JsonValueKind.Object } root
            && root.TryGetProperty("Dms", out JsonElement dms) && dms.ValueKind == JsonValueKind.Object
            && dms.TryGetProperty("FallbackApiBaseUrls", out JsonElement urls) && urls.ValueKind == JsonValueKind.Array)
        {
            AddAll(urls.EnumerateArray().Where(e => e.ValueKind == JsonValueKind.String).Select(e => e.GetString()!));
        }

        return list;
    }

    /// <summary>Allowed extra endpoints (never the primary again, no duplicates). Refused ones are reported through <paramref name="refused"/>.</summary>
    public static IReadOnlyList<Uri> Filter(IEnumerable<string> raw, Uri primary, bool labOverride, bool caPinned, Action<string>? refused = null)
    {
        var result = new List<Uri>();
        foreach (string text in raw)
        {
            TransportDecision decision = TransportPolicy.Evaluate(text, "configured", labOverride, caPinned);
            if (!decision.Allowed || !Uri.TryCreate(text, UriKind.Absolute, out Uri? uri))
            {
                refused?.Invoke($"{text}: {decision.Reason}");
                continue;
            }

            if (!FailoverEndpoints.SameOrigin(uri, primary) && !result.Any(r => FailoverEndpoints.SameOrigin(r, uri)))
            {
                result.Add(new Uri(uri.GetLeftPart(UriPartial.Authority)));
            }
        }

        return result;
    }
}

/// <summary>
/// Sends each request to the first working endpoint. The request is rewritten to the endpoint's origin and keeps method, path, query, headers and
/// body exactly (including the device signature headers, which are not tied to the host). Transient failures (connection errors, time-outs,
/// 502/503/504) move on to the next endpoint and start that endpoint's back-off. The answering endpoint is recorded in
/// <see cref="UsedEndpointKey"/> on the response's request message so callers can tell whether the primary answered.
/// </summary>
public sealed class FailoverHandler(FailoverEndpoints endpoints, HttpMessageHandler inner) : DelegatingHandler(inner)
{
    public static readonly HttpRequestOptionsKey<Uri> UsedEndpointKey = new("dms.endpoint.used");

    protected override async Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken)
    {
        if (request.RequestUri is null || !request.RequestUri.IsAbsoluteUri)
        {
            return await base.SendAsync(request, cancellationToken);
        }

        byte[]? body = request.Content is null ? null : await request.Content.ReadAsByteArrayAsync(cancellationToken);
        IReadOnlyList<Uri> candidates = endpoints.Candidates();
        Exception? lastException = null;
        HttpResponseMessage? lastResponse = null;
        for (int i = 0; i < candidates.Count; i++)
        {
            Uri origin = candidates[i];
            bool last = i == candidates.Count - 1;
            using HttpRequestMessage attempt = Clone(request, body, FailoverEndpoints.Rebase(request.RequestUri, origin));
            try
            {
                HttpResponseMessage response = await base.SendAsync(attempt, cancellationToken);
                if (IsEndpointFailure(response.StatusCode) && !last)
                {
                    endpoints.ReportFailure(origin);
                    lastResponse?.Dispose();
                    lastResponse = response;
                    continue;
                }

                if (IsEndpointFailure(response.StatusCode))
                {
                    endpoints.ReportFailure(origin);
                }
                else
                {
                    endpoints.ReportSuccess(origin);
                }

                lastResponse?.Dispose();
                request.Options.Set(UsedEndpointKey, origin);
                response.RequestMessage = request;
                return response;
            }
            catch (Exception ex) when (ex is HttpRequestException or IOException || (ex is OperationCanceledException && !cancellationToken.IsCancellationRequested))
            {
                endpoints.ReportFailure(origin);
                lastException = ex;
            }
        }

        if (lastResponse is not null)
        {
            lastResponse.RequestMessage = request;
            return lastResponse;
        }

        throw lastException ?? new HttpRequestException("No endpoint answered.");
    }

    private static bool IsEndpointFailure(System.Net.HttpStatusCode status) =>
        status is System.Net.HttpStatusCode.BadGateway or System.Net.HttpStatusCode.ServiceUnavailable or System.Net.HttpStatusCode.GatewayTimeout;

    private static HttpRequestMessage Clone(HttpRequestMessage source, byte[]? body, Uri target)
    {
        var clone = new HttpRequestMessage(source.Method, target) { Version = source.Version, VersionPolicy = source.VersionPolicy };
        foreach (var header in source.Headers)
        {
            clone.Headers.TryAddWithoutValidation(header.Key, header.Value);
        }

        if (body is not null)
        {
            clone.Content = new ByteArrayContent(body);
            foreach (var header in source.Content!.Headers)
            {
                clone.Content.Headers.TryAddWithoutValidation(header.Key, header.Value);
            }
        }

        return clone;
    }
}
