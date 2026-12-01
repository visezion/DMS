using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;

namespace Dms.Gateway;

public enum RouteKind { NotServed, Checkin, Heartbeat, Durable, Bulk, Keyset, Content, PassThrough }

/// <summary>
/// The relay's request handling. Online: every request goes to the server unchanged and the answer comes back unchanged (the relay only looks at
/// check-in answers to remember the signed command envelopes, and at acknowledgements to forget them). Offline: check-ins are answered from the
/// envelope cache, results/acks/telemetry are stored for later delivery, everything else gets 503 with <c>Retry-After</c>.
/// </summary>
public sealed class RelayHandler
{
    private readonly GatewayOptions _options;
    private readonly RelayStore _store;
    private readonly UpstreamClient _upstream;
    private readonly ContentCache _cache;
    private readonly RelayIdentity _identity;
    private readonly ILogger<RelayHandler> _log;
    private readonly Func<DateTimeOffset> _clock;
    private readonly Regex[] _contentPatterns;
    private readonly string _prefix;

    public RelayHandler(GatewayOptions options, RelayStore store, UpstreamClient upstream, ContentCache cache, RelayIdentity identity, ILogger<RelayHandler> log, Func<DateTimeOffset>? clock = null)
    {
        _options = options;
        _store = store;
        _upstream = upstream;
        _cache = cache;
        _identity = identity;
        _log = log;
        _clock = clock ?? (() => DateTimeOffset.UtcNow);
        _contentPatterns = options.Cache.ContentPathPatterns.Select(p => new Regex(p, RegexOptions.CultureInvariant | RegexOptions.Compiled)).ToArray();
        _prefix = options.Upstream.ApiPrefix.TrimEnd('/');
    }

    public RouteKind Classify(string method, string path)
    {
        bool get = HttpMethods.IsGet(method);
        bool post = HttpMethods.IsPost(method);
        if (get && _contentPatterns.Any(r => r.IsMatch(path)))
        {
            return RouteKind.Content;
        }

        if (!path.StartsWith(_prefix + "/device/", StringComparison.OrdinalIgnoreCase))
        {
            return RouteKind.NotServed;
        }

        string rest = path[(_prefix.Length + "/device/".Length)..].TrimEnd('/').ToLowerInvariant();
        return (post, get, rest) switch
        {
            (true, _, "checkin") => RouteKind.Checkin,
            (true, _, "heartbeat") => RouteKind.Heartbeat,
            (true, _, "job-ack" or "job-result" or "compliance-report") => RouteKind.Durable,
            (true, _, "behavior-log") => RouteKind.Bulk,
            (_, true, "keyset") => RouteKind.Keyset,
            _ => RouteKind.PassThrough,
        };
    }

    public async Task HandleAsync(HttpContext ctx)
    {
        HttpRequest request = ctx.Request;
        string path = request.Path.Value ?? "/";
        RouteKind kind = Classify(request.Method, path);
        if (kind == RouteKind.NotServed)
        {
            ctx.Response.StatusCode = StatusCodes.Status404NotFound;
            return;
        }

        string pathAndQuery = request.Path.ToUriComponent() + request.QueryString.ToUriComponent();
        if (kind == RouteKind.Content)
        {
            await HandleContentAsync(ctx, pathAndQuery);
            return;
        }

        byte[]? body = null;
        if (request.ContentLength is > 0 || request.Headers.ContainsKey("Transfer-Encoding") || HttpMethods.IsPost(request.Method))
        {
            body = await ReadBodyAsync(request, ctx.RequestAborted);
            if (body is null)
            {
                ctx.Response.StatusCode = StatusCodes.Status413PayloadTooLarge;
                return;
            }
        }

        if (_upstream.Health.ShouldTry)
        {
            try
            {
                using HttpResponseMessage response = await _upstream.SendAsync(request.Method, pathAndQuery, HeadersOf(request), body, ctx.RequestAborted, ForwardedFor(ctx));
                if (!UpstreamHealth.IsUnavailable(response.StatusCode))
                {
                    _upstream.Health.MarkSuccess();
                    await RelayResponseAsync(ctx, response, kind, body);
                    return;
                }

                _upstream.Health.MarkFailure($"HTTP {(int)response.StatusCode}");
            }
            catch (UpstreamUnavailableException ex)
            {
                _upstream.Health.MarkFailure(ex.Message);
            }
        }

        await OfflineAsync(ctx, kind, pathAndQuery, body);
    }

    // ---- online ----

    private async Task RelayResponseAsync(HttpContext ctx, HttpResponseMessage response, RouteKind kind, byte[]? requestBody)
    {
        bool observe = _options.IsRelay && response.IsSuccessStatusCode && kind is RouteKind.Checkin or RouteKind.Durable or RouteKind.Keyset;
        if (!observe)
        {
            await WriteResponseAsync(ctx, response, null);
            return;
        }

        byte[] bytes = await response.Content.ReadAsByteArrayAsync(ctx.RequestAborted);
        try
        {
            string deviceId = ctx.Request.Headers["X-DMS-Device-Id"].ToString();
            switch (kind)
            {
                case RouteKind.Checkin:
                    CacheEnvelopes(deviceId, bytes);
                    break;
                case RouteKind.Durable when ctx.Request.Path.Value!.EndsWith("job-ack", StringComparison.OrdinalIgnoreCase)
                    || ctx.Request.Path.Value!.EndsWith("job-result", StringComparison.OrdinalIgnoreCase):
                    ForgetEnvelopeOf(deviceId, requestBody);
                    break;
                case RouteKind.Keyset:
                    _store.SetValue("keyset.body", bytes);
                    _store.SetValue("keyset.type", Encoding.UTF8.GetBytes(response.Content.Headers.ContentType?.ToString() ?? "application/json"));
                    break;
            }
        }
        catch (Exception ex) when (ex is JsonException or InvalidOperationException or Microsoft.Data.Sqlite.SqliteException)
        {
            // Observing is best effort: the answer itself is never altered or withheld because of it.
            _log.LogWarning("Could not observe a {Kind} answer: {Message}", kind, ex.Message);
        }

        await WriteResponseAsync(ctx, response, bytes);
    }

    private void CacheEnvelopes(string deviceId, byte[] responseBody)
    {
        using JsonDocument doc = JsonDocument.Parse(responseBody);
        if (!doc.RootElement.TryGetProperty("commands", out JsonElement commands) || commands.ValueKind != JsonValueKind.Array)
        {
            return;
        }

        var list = new List<CachedEnvelope>();
        foreach (JsonElement command in commands.EnumerateArray())
        {
            if (!command.TryGetProperty("envelope", out JsonElement envelope)
                || !envelope.TryGetProperty("command_id", out JsonElement id)
                || !envelope.TryGetProperty("sequence", out JsonElement seq)
                || !envelope.TryGetProperty("expires_at", out JsonElement exp)
                || !DateTimeOffset.TryParse(exp.GetString(), out DateTimeOffset expiresAt))
            {
                continue;
            }

            list.Add(new CachedEnvelope(deviceId.ToLowerInvariant(), id.GetString() ?? string.Empty, seq.GetInt64(), expiresAt, command.GetRawText()));
        }

        if (list.Count > 0)
        {
            _store.CacheEnvelopes(list);
        }
    }

    private void ForgetEnvelopeOf(string deviceId, byte[]? requestBody)
    {
        if (requestBody is not { Length: > 0 })
        {
            return;
        }

        using JsonDocument doc = JsonDocument.Parse(requestBody);
        if (doc.RootElement.ValueKind == JsonValueKind.Object && doc.RootElement.TryGetProperty("job_run_id", out JsonElement id) && id.GetString() is { } commandId)
        {
            _store.ForgetEnvelope(deviceId.ToLowerInvariant(), commandId);
        }
    }

    // ---- offline ----

    private async Task OfflineAsync(HttpContext ctx, RouteKind kind, string pathAndQuery, byte[]? body)
    {
        ctx.Response.Headers["Retry-After"] = _options.RetryAfterSeconds.ToString();
        ctx.Response.Headers["X-DMS-Relay"] = "offline";

        if (!_options.IsRelay)
        {
            await WriteJsonAsync(ctx, StatusCodes.Status503ServiceUnavailable, new { error = "upstream_unavailable" });
            return;
        }

        switch (kind)
        {
            case RouteKind.Keyset:
                if (_store.GetValue("keyset.body") is { } cached)
                {
                    ctx.Response.StatusCode = StatusCodes.Status200OK;
                    ctx.Response.ContentType = Encoding.UTF8.GetString(_store.GetValue("keyset.type") ?? "application/json"u8.ToArray());
                    ctx.Response.Headers["X-DMS-Relay"] = "offline-cached-keyset";
                    await ctx.Response.Body.WriteAsync(cached, ctx.RequestAborted);
                    return;
                }

                break;

            case RouteKind.Checkin:
            case RouteKind.Heartbeat:
            case RouteKind.Durable:
            case RouteKind.Bulk:
                await QueueAsync(ctx, kind, pathAndQuery, body ?? []);
                return;
        }

        await WriteJsonAsync(ctx, StatusCodes.Status503ServiceUnavailable, new { error = "upstream_unavailable" });
    }

    private async Task QueueAsync(HttpContext ctx, RouteKind kind, string pathAndQuery, byte[] body)
    {
        IHeaderDictionary h = ctx.Request.Headers;
        string deviceId = h["X-DMS-Device-Id"].ToString().Trim().ToLowerInvariant();
        string nonce = h["X-DMS-Nonce"].ToString().Trim();
        string timestamp = h["X-DMS-Timestamp"].ToString().Trim();
        if (!Guid.TryParse(deviceId, out _) || nonce.Length == 0 || h["X-DMS-Signature"].ToString().Length == 0 || !long.TryParse(timestamp, out long ts))
        {
            // Without the device's signature headers nothing can be forwarded later: refuse instead of accepting what cannot be delivered.
            await WriteJsonAsync(ctx, StatusCodes.Status503ServiceUnavailable, new { error = "upstream_unavailable", detail = "request is not device-signed; not queued" });
            return;
        }

        DateTimeOffset now = _clock();
        QueueKind queueKind = kind switch { RouteKind.Durable => QueueKind.Durable, RouteKind.Bulk => QueueKind.Bulk, _ => QueueKind.Ephemeral };
        long? expires = queueKind == QueueKind.Ephemeral ? ts + _options.Queue.ServerWindowSeconds - _options.Queue.WindowMarginSeconds : null;
        if (expires is { } e && e <= now.ToUnixTimeSeconds() && kind != RouteKind.Checkin)
        {
            // An already-stale heartbeat is worthless; a stale check-in is still answered below, but not queued.
            await WriteJsonAsync(ctx, StatusCodes.Status503ServiceUnavailable, new { error = "upstream_unavailable" });
            return;
        }

        bool stale = expires is { } ex && ex <= now.ToUnixTimeSeconds();
        QueuedRequest? item = stale ? null : new QueuedRequest(
            0, RelayStore.RequestId(deviceId, nonce), deviceId, queueKind, ctx.Request.Method, pathAndQuery,
            HeadersOf(ctx.Request).ToDictionary(p => p.Key, p => p.Value), body, now.ToUnixTimeSeconds(), expires, 0);

        RelayStore.EnqueueResult result = RelayStore.EnqueueResult.Queued;
        if (item is not null)
        {
            if (_store.PendingForDevice(deviceId) >= _options.Queue.MaxItemsPerDevice && queueKind != QueueKind.Ephemeral)
            {
                result = RelayStore.EnqueueResult.Full;
            }
            else
            {
                result = _store.Enqueue(item, _options.Queue.MaxItems, _options.Queue.MaxBytes);
            }
        }

        if (result == RelayStore.EnqueueResult.Full)
        {
            _log.LogWarning("Relay queue full: refusing {Kind} of device {Device}.", kind, deviceId);
            await WriteJsonAsync(ctx, StatusCodes.Status503ServiceUnavailable, new { error = "relay_queue_full" });
            return;
        }

        if (kind == RouteKind.Checkin)
        {
            await AnswerCheckinOfflineAsync(ctx, deviceId);
            return;
        }

        if (kind == RouteKind.Durable)
        {
            // The agent now considers the command acknowledged/done: do not serve it again.
            try
            {
                ForgetEnvelopeOf(deviceId, body);
            }
            catch (JsonException)
            {
                // not JSON: nothing to forget
            }
        }

        await WriteJsonAsync(ctx, StatusCodes.Status202Accepted, new { queued = true, relay_id = _identity.RelayId, request_id = item?.RequestId, duplicate = result == RelayStore.EnqueueResult.Duplicate });
    }

    private async Task AnswerCheckinOfflineAsync(HttpContext ctx, string deviceId)
    {
        DateTimeOffset now = _clock();
        List<CachedEnvelope> live = _store.LiveEnvelopes(deviceId, now);
        var sb = new StringBuilder();
        sb.Append("{\"server_time\":\"").Append(now.UtcDateTime.ToString("O")).Append("\",\"commands\":[");
        sb.AppendJoin(',', live.Select(e => e.Json));
        sb.Append("],\"bootstrap\":null,\"relay\":{\"offline\":true,\"relay_id\":").Append(JsonSerializer.Serialize(_identity.RelayId)).Append("}}");
        ctx.Response.StatusCode = StatusCodes.Status200OK;
        ctx.Response.ContentType = "application/json";
        ctx.Response.Headers["X-DMS-Relay"] = "offline-cached-commands";
        await ctx.Response.Body.WriteAsync(Encoding.UTF8.GetBytes(sb.ToString()), ctx.RequestAborted);
    }

    // ---- content ----

    private async Task HandleContentAsync(HttpContext ctx, string pathAndQuery)
    {
        string expected = ctx.Request.Headers[_options.Cache.ExpectedHashHeader].ToString().Trim().ToLowerInvariant();
        bool cacheable = ContentCache.IsValidSha256(expected);
        bool allowHit = false;

        if (cacheable)
        {
            bool hasDevice = Guid.TryParse(ctx.Request.Headers["X-DMS-Device-Id"].ToString(), out _);
            allowHit = hasDevice || !_options.Cache.RequireDeviceHeaderForHits;
            if (_cache.Contains(expected) && allowHit)
            {
                if (await ServeFromCacheAsync(ctx, expected, "hit"))
                {
                    return;
                }
            }
        }

        if (!_upstream.Health.ShouldTry)
        {
            ctx.Response.Headers["Retry-After"] = _options.RetryAfterSeconds.ToString();
            await WriteJsonAsync(ctx, StatusCodes.Status503ServiceUnavailable, new { error = "upstream_unavailable" });
            return;
        }

        try
        {
            if (!cacheable)
            {
                using HttpResponseMessage plain = await _upstream.SendAsync("GET", pathAndQuery, HeadersOf(ctx.Request), null, ctx.RequestAborted, ForwardedFor(ctx));
                if (UpstreamHealth.IsUnavailable(plain.StatusCode))
                {
                    _upstream.Health.MarkFailure($"HTTP {(int)plain.StatusCode}");
                    ctx.Response.Headers["Retry-After"] = _options.RetryAfterSeconds.ToString();
                    await WriteJsonAsync(ctx, StatusCodes.Status503ServiceUnavailable, new { error = "upstream_unavailable" });
                    return;
                }

                _upstream.Health.MarkSuccess();
                await WriteResponseAsync(ctx, plain, null, streamBody: true);
                return;
            }

            using IDisposable fillLock = await _cache.LockForFillAsync(expected, ctx.RequestAborted);
            if (allowHit && _cache.Contains(expected) && await ServeFromCacheAsync(ctx, expected, "hit"))
            {
                return;
            }

            // Pull-through: the whole object is fetched without Range, verified against the hash the agent expects, then served (with Range support) from disk.
            var headers = HeadersOf(ctx.Request).Where(p => !p.Key.Equals("Range", StringComparison.OrdinalIgnoreCase) && !p.Key.StartsWith("If-", StringComparison.OrdinalIgnoreCase));
            using HttpResponseMessage response = await _upstream.SendAsync("GET", pathAndQuery, headers, null, ctx.RequestAborted, ForwardedFor(ctx));
            if (UpstreamHealth.IsUnavailable(response.StatusCode))
            {
                _upstream.Health.MarkFailure($"HTTP {(int)response.StatusCode}");
                ctx.Response.Headers["Retry-After"] = _options.RetryAfterSeconds.ToString();
                await WriteJsonAsync(ctx, StatusCodes.Status503ServiceUnavailable, new { error = "upstream_unavailable" });
                return;
            }

            _upstream.Health.MarkSuccess();
            if (response.StatusCode != System.Net.HttpStatusCode.OK)
            {
                await WriteResponseAsync(ctx, response, null, streamBody: true); // 401/403/404/redirect: the server's own answer
                return;
            }

            await using Stream source = await response.Content.ReadAsStreamAsync(ctx.RequestAborted);
            CacheFillOutcome outcome = await _cache.FillAsync(expected, source, ctx.RequestAborted);
            if (outcome != CacheFillOutcome.Stored)
            {
                _log.LogWarning("Content for {Path} was not cached: {Outcome} (expected {Hash}).", ctx.Request.Path, outcome, expected);
                await WriteJsonAsync(ctx, StatusCodes.Status502BadGateway, new { error = outcome == CacheFillOutcome.HashMismatch ? "relay_hash_mismatch" : "relay_object_too_large" });
                return;
            }

            if (!await ServeFromCacheAsync(ctx, expected, "fill"))
            {
                await WriteJsonAsync(ctx, StatusCodes.Status502BadGateway, new { error = "relay_cache_unavailable" });
            }
        }
        catch (UpstreamUnavailableException ex)
        {
            _upstream.Health.MarkFailure(ex.Message);
            ctx.Response.Headers["Retry-After"] = _options.RetryAfterSeconds.ToString();
            if (!ctx.Response.HasStarted)
            {
                await WriteJsonAsync(ctx, StatusCodes.Status503ServiceUnavailable, new { error = "upstream_unavailable" });
            }
        }
    }

    private async Task<bool> ServeFromCacheAsync(HttpContext ctx, string sha256, string state)
    {
        FileStream? file = _cache.TryOpen(sha256);
        if (file is null)
        {
            return false;
        }

        await using (file)
        {
            ctx.Response.Headers["X-DMS-Relay"] = "cache-" + state;
            ctx.Response.Headers["X-DMS-Content-Sha256"] = sha256;
            ctx.Response.Headers["Accept-Ranges"] = "bytes";
            ctx.Response.ContentType = "application/octet-stream";
            long length = file.Length;
            long start = 0, end = length - 1;
            if (ctx.Request.Headers.TryGetValue("Range", out var range) && TryParseRange(range.ToString(), length, out start, out end))
            {
                ctx.Response.StatusCode = StatusCodes.Status206PartialContent;
                ctx.Response.Headers["Content-Range"] = $"bytes {start}-{end}/{length}";
            }
            else
            {
                start = 0;
                end = length - 1;
                ctx.Response.StatusCode = StatusCodes.Status200OK;
            }

            ctx.Response.ContentLength = end - start + 1;
            file.Seek(start, SeekOrigin.Begin);
            byte[] buffer = new byte[81920];
            long remaining = end - start + 1;
            while (remaining > 0)
            {
                int read = await file.ReadAsync(buffer.AsMemory(0, (int)Math.Min(buffer.Length, remaining)), ctx.RequestAborted);
                if (read == 0)
                {
                    break;
                }

                await ctx.Response.Body.WriteAsync(buffer.AsMemory(0, read), ctx.RequestAborted);
                remaining -= read;
            }
        }

        return true;
    }

    internal static bool TryParseRange(string header, long length, out long start, out long end)
    {
        start = 0;
        end = length - 1;
        Match m = Regex.Match(header, @"^bytes=(\d*)-(\d*)$");
        if (!m.Success || (m.Groups[1].Value.Length == 0 && m.Groups[2].Value.Length == 0))
        {
            return false;
        }

        if (m.Groups[1].Value.Length == 0)
        {
            long suffix = long.Parse(m.Groups[2].Value);
            start = Math.Max(0, length - suffix);
            return length > 0;
        }

        start = long.Parse(m.Groups[1].Value);
        end = m.Groups[2].Value.Length == 0 ? length - 1 : Math.Min(long.Parse(m.Groups[2].Value), length - 1);
        return start <= end && start < length;
    }

    // ---- helpers ----

    private async Task<byte[]?> ReadBodyAsync(HttpRequest request, CancellationToken ct)
    {
        using var ms = new MemoryStream();
        byte[] buffer = new byte[81920];
        int read;
        while ((read = await request.Body.ReadAsync(buffer, ct)) > 0)
        {
            ms.Write(buffer, 0, read);
            if (ms.Length > _options.Queue.MaxBodyBytes)
            {
                return null;
            }
        }

        return ms.ToArray();
    }

    internal static IEnumerable<KeyValuePair<string, string[]>> HeadersOf(HttpRequest request)
        => request.Headers.Select(h => new KeyValuePair<string, string[]>(h.Key, h.Value.Where(v => v is not null).Select(v => v!).ToArray()));

    private IEnumerable<KeyValuePair<string, string>> ForwardedFor(HttpContext ctx)
    {
        string? ip = ctx.Connection.RemoteIpAddress?.ToString();
        string prior = ctx.Request.Headers["X-Forwarded-For"].ToString();
        yield return new("X-Forwarded-For", string.IsNullOrEmpty(prior) ? ip ?? "unknown" : prior + ", " + (ip ?? "unknown"));
        yield return new("X-DMS-Via-Relay", _identity.RelayId);
    }

    private static async Task WriteResponseAsync(HttpContext ctx, HttpResponseMessage response, byte[]? buffered, bool streamBody = false)
    {
        ctx.Response.StatusCode = (int)response.StatusCode;
        ctx.Response.Headers["X-DMS-Relay"] = "passthrough";
        foreach (var header in response.Headers.Concat(response.Content.Headers))
        {
            if (UpstreamClient.IsHopByHop(header.Key))
            {
                continue;
            }

            ctx.Response.Headers[header.Key] = header.Value.ToArray();
        }

        if (buffered is not null)
        {
            ctx.Response.ContentLength = buffered.Length;
            await ctx.Response.Body.WriteAsync(buffered, ctx.RequestAborted);
            return;
        }

        await using Stream source = await response.Content.ReadAsStreamAsync(ctx.RequestAborted);
        await source.CopyToAsync(ctx.Response.Body, ctx.RequestAborted);
    }

    private static Task WriteJsonAsync(HttpContext ctx, int status, object value)
    {
        ctx.Response.StatusCode = status;
        ctx.Response.ContentType = "application/json";
        return ctx.Response.Body.WriteAsync(JsonSerializer.SerializeToUtf8Bytes(value), ctx.RequestAborted).AsTask();
    }
}
