using System.Text;

namespace Dms.Gateway;

public sealed record DrainResult(int Delivered, int Rejected, int Dropped, int Remaining, bool UpstreamFailed);

/// <summary>
/// Delivers the queue to the server once it is back. Order is arrival order; a transient failure stops the round (the server is down, trying the
/// next item would only reorder), a permanent refusal marks that item rejected and moves on. Delivery is idempotent: every item has a unique request
/// id (device + nonce), the server's own nonce replay check answers 401 <c>replay_detected</c> for something already delivered, and that counts as delivered.
/// </summary>
public sealed class QueueDrainer(GatewayOptions options, RelayStore store, UpstreamClient upstream, RelayIdentity identity, ILogger<QueueDrainer> log, Func<DateTimeOffset>? clock = null)
{
    private readonly Func<DateTimeOffset> _clock = clock ?? (() => DateTimeOffset.UtcNow);
    private const int MaxServerErrorAttempts = 5;

    public async Task<DrainResult> DrainOnceAsync(CancellationToken ct)
    {
        int delivered = 0, rejected = 0, dropped = 0;
        bool failed = false;
        store.PurgeFinished(_clock().AddDays(-options.Queue.DeadLetterRetentionDays));
        if (!upstream.Health.ShouldTry)
        {
            return new DrainResult(0, 0, 0, store.Stats().Pending, true);
        }

        var blockedDevices = new HashSet<string>(StringComparer.Ordinal);
        while (!ct.IsCancellationRequested)
        {
            List<QueuedRequest> batch = store.PeekPending(100).Where(i => !blockedDevices.Contains(i.DeviceId)).ToList();
            if (batch.Count == 0)
            {
                break;
            }

            bool progressed = false;
            foreach (QueuedRequest item in batch)
            {
                if (blockedDevices.Contains(item.DeviceId))
                {
                    continue;
                }

                long now = _clock().ToUnixTimeSeconds();
                if (item.ExpiresAtUnix is { } expires && expires <= now)
                {
                    store.MarkDropped(item.Seq, "outside the server's replay window (time-limited item)");
                    dropped++;
                    progressed = true;
                    continue;
                }

                if (item.ReceivedAtUnix < _clock().AddDays(-options.Queue.MaxItemAgeDays).ToUnixTimeSeconds())
                {
                    store.MarkDropped(item.Seq, "older than Queue:MaxItemAgeDays");
                    dropped++;
                    progressed = true;
                    continue;
                }

                var extra = new List<KeyValuePair<string, string>> { new("X-DMS-Relay-Request-Id", item.RequestId), new("X-DMS-Via-Relay", identity.RelayId) };
                if (options.Queue.SendRelayedHeaders && item.Kind != QueueKind.Ephemeral || options.Queue.SendRelayedHeaders && now - item.ReceivedAtUnix > 5)
                {
                    string nonce = First(item.Headers, "X-DMS-Nonce");
                    string signature = First(item.Headers, "X-DMS-Signature");
                    foreach (var h in identity.AttestationHeaders(item.DeviceId, nonce, item.ReceivedAtUnix, item.Body, signature))
                    {
                        extra.Add(h);
                    }
                }

                try
                {
                    using HttpResponseMessage response = await upstream.SendAsync(item.Method, item.PathAndQuery, item.Headers, item.Body, ct, extra);
                    int status = (int)response.StatusCode;
                    if (UpstreamHealth.IsUnavailable(response.StatusCode) || status == 429)
                    {
                        upstream.Health.MarkFailure($"HTTP {status}");
                        store.MarkAttempt(item.Seq, status, "upstream unavailable");
                        failed = true;
                        break;
                    }

                    upstream.Health.MarkSuccess();
                    string text = await ReadSnippetAsync(response, ct);
                    if (response.IsSuccessStatusCode)
                    {
                        store.MarkDelivered(item.Seq, status);
                        delivered++;
                    }
                    else if (status == 401 && text.Contains("replay_detected", StringComparison.Ordinal))
                    {
                        store.MarkDelivered(item.Seq, status); // the server already has it (we crashed after delivery, or the agent also reached the server)
                        delivered++;
                    }
                    else if (status >= 500)
                    {
                        store.MarkAttempt(item.Seq, status, text);
                        if (item.Attempts + 1 >= MaxServerErrorAttempts)
                        {
                            store.MarkRejected(item.Seq, status, "server error after repeated attempts: " + text);
                            rejected++;
                        }
                        else
                        {
                            blockedDevices.Add(item.DeviceId); // keep this device's order, carry on with the others
                        }
                    }
                    else
                    {
                        log.LogWarning("Server refused queued {Method} {Path} of device {Device}: HTTP {Status} {Detail}", item.Method, item.PathAndQuery, item.DeviceId, status, text);
                        store.MarkRejected(item.Seq, status, text);
                        rejected++;
                    }

                    progressed = true;
                }
                catch (UpstreamUnavailableException ex)
                {
                    upstream.Health.MarkFailure(ex.Message);
                    store.MarkAttempt(item.Seq, null, ex.Message);
                    failed = true;
                    break;
                }
            }

            if (failed || !progressed)
            {
                break;
            }
        }

        return new DrainResult(delivered, rejected, dropped, store.Stats().Pending, failed);
    }

    private static string First(Dictionary<string, string[]> headers, string name)
        => headers.FirstOrDefault(p => p.Key.Equals(name, StringComparison.OrdinalIgnoreCase)).Value?.FirstOrDefault() ?? string.Empty;

    private static async Task<string> ReadSnippetAsync(HttpResponseMessage response, CancellationToken ct)
    {
        byte[] bytes = await response.Content.ReadAsByteArrayAsync(ct);
        string text = Encoding.UTF8.GetString(bytes);
        return text.Length > 300 ? text[..300] : text;
    }
}

/// <summary>Background loop: drains the queue, probes the server while it is down, and refreshes the cached keyset.</summary>
public sealed class QueueForwarderService(GatewayOptions options, QueueDrainer drainer, RelayStore store, UpstreamClient upstream, ILogger<QueueForwarderService> log) : BackgroundService
{
    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        if (!options.IsRelay || !options.RunBackgroundServices)
        {
            return;
        }

        while (!stoppingToken.IsCancellationRequested)
        {
            try
            {
                if (!upstream.Health.Online || upstream.Health.ShouldTry)
                {
                    await ProbeAsync(stoppingToken);
                }

                DrainResult result = await drainer.DrainOnceAsync(stoppingToken);
                if (result.Delivered + result.Rejected + result.Dropped > 0)
                {
                    log.LogInformation("Queue drain: delivered {D}, rejected {R}, dropped {X}, remaining {N}.", result.Delivered, result.Rejected, result.Dropped, result.Remaining);
                }
            }
            catch (OperationCanceledException) when (stoppingToken.IsCancellationRequested)
            {
                return;
            }
            catch (Exception ex)
            {
                log.LogError(ex, "Queue forwarder round failed.");
            }

            await Task.Delay(TimeSpan.FromSeconds(Math.Max(1, options.Queue.ProbeSeconds)), stoppingToken).ContinueWith(_ => { });
        }
    }

    private async Task ProbeAsync(CancellationToken ct)
    {
        try
        {
            // The keyset is public and root-signed: a cheap probe that also keeps the offline copy fresh.
            using HttpResponseMessage response = await upstream.SendAsync("GET", options.Upstream.ApiPrefix.TrimEnd('/') + "/device/keyset", [], null, ct);
            if (UpstreamHealth.IsUnavailable(response.StatusCode))
            {
                upstream.Health.MarkFailure($"HTTP {(int)response.StatusCode}");
                return;
            }

            upstream.Health.MarkSuccess();
            if (response.IsSuccessStatusCode)
            {
                store.SetValue("keyset.body", await response.Content.ReadAsByteArrayAsync(ct));
                store.SetValue("keyset.type", Encoding.UTF8.GetBytes(response.Content.Headers.ContentType?.ToString() ?? "application/json"));
            }
        }
        catch (UpstreamUnavailableException ex)
        {
            upstream.Health.MarkFailure(ex.Message);
        }
    }
}

/// <summary>Enrols the relay and sends heartbeats with its status.</summary>
public sealed class RelayHeartbeatService(GatewayOptions options, RelayRegistrar registrar, RelayStore store, ContentCache cache, UpstreamClient upstream, RelayIdentity identity, ILogger<RelayHeartbeatService> log) : BackgroundService
{
    private readonly DateTimeOffset _started = DateTimeOffset.UtcNow;

    public object BuildStatus()
    {
        QueueStats q = store.Stats();
        return new
        {
            relay_id = identity.RelayId,
            version = typeof(RelayHeartbeatService).Assembly.GetName().Version?.ToString(),
            mode = options.Mode,
            uptime_seconds = (long)(DateTimeOffset.UtcNow - _started).TotalSeconds,
            upstream_online = upstream.Health.Online,
            queue = new { pending = q.Pending, pending_bytes = q.PendingBytes, delivered = q.Delivered, rejected = q.Rejected, dropped = q.Dropped, oldest_pending_received_at = q.OldestPendingReceivedAt },
            envelope_cache = new { count = store.EnvelopeCount() },
            content_cache = new { objects = cache.Count, bytes = cache.TotalBytes, max_bytes = options.Cache.MaxBytes, hits = cache.Hits, misses = cache.Misses },
        };
    }

    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        if (!options.IsRelay || !options.RunBackgroundServices)
        {
            return;
        }

        while (!stoppingToken.IsCancellationRequested)
        {
            try
            {
                if (await registrar.EnrolIfNeededAsync(stoppingToken))
                {
                    await registrar.HeartbeatAsync(BuildStatus(), stoppingToken);
                }
            }
            catch (OperationCanceledException) when (stoppingToken.IsCancellationRequested)
            {
                return;
            }
            catch (Exception ex)
            {
                log.LogWarning("Heartbeat round failed: {Message}", ex.Message);
            }

            await Task.Delay(TimeSpan.FromSeconds(Math.Max(5, options.Identity.HeartbeatSeconds)), stoppingToken).ContinueWith(_ => { });
        }
    }
}
