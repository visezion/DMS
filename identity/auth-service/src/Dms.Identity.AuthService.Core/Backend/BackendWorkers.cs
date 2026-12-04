using Dms.Identity.AuthService.Config;
using Dms.Identity.AuthService.Directory;
using Microsoft.Extensions.Logging;

namespace Dms.Identity.AuthService.Backend;

/// <summary>Waits for a time span. Tests replace it so retry back-off does not make them slow.</summary>
public delegate Task DelayFunc(TimeSpan delay, CancellationToken ct);

/// <summary>Sends queued events to the backend in batches, with exponential back-off while the backend is unreachable. Runs in the background; sign-ins never wait for it.</summary>
public sealed class EventShipper(EventQueue queue, IBackendApi backend, BackendOptions options, ILogger<EventShipper> log, DelayFunc? delay = null)
{
    private readonly DelayFunc _delay = delay ?? Task.Delay;

    public async Task RunAsync(CancellationToken ct)
    {
        var failures = 0;
        while (!ct.IsCancellationRequested)
        {
            try
            {
                bool ok = await FlushOnceAsync(ct).ConfigureAwait(false);
                failures = ok ? 0 : failures + 1;
                await _delay(failures == 0 ? TimeSpan.FromSeconds(options.EventFlushSeconds) : Backoff(failures), ct).ConfigureAwait(false);
            }
            catch (OperationCanceledException)
            {
                break;
            }
        }
    }

    /// <summary>Delivers everything currently queued, batch by batch. Returns <c>false</c> as soon as one batch fails (it is put back).</summary>
    public async Task<bool> FlushOnceAsync(CancellationToken ct)
    {
        while (true)
        {
            var batch = queue.TakeBatch(options.EventBatchSize);
            if (batch.Count == 0)
            {
                return true;
            }

            bool sent;
            try
            {
                sent = await backend.PostEventsAsync(batch, ct).ConfigureAwait(false);
            }
            catch (OperationCanceledException)
            {
                queue.Requeue(batch);
                throw;
            }
            catch (Exception ex)
            {
                log.LogWarning("Posting events failed unexpectedly: {Error}", ex.GetType().Name);
                sent = false;
            }

            if (!sent)
            {
                queue.Requeue(batch);
                if (queue.Dropped > 0)
                {
                    log.LogWarning("Backend unreachable; {Dropped} events dropped so far (queue limit reached).", queue.Dropped);
                }

                return false;
            }
        }
    }

    /// <summary>2, 4, 8 ... seconds up to one minute, with up to a quarter of random jitter.</summary>
    internal static TimeSpan Backoff(int failures)
    {
        double seconds = Math.Min(60, Math.Pow(2, Math.Min(failures, 6)));
        return TimeSpan.FromSeconds(seconds * (1 + Random.Shared.NextDouble() * 0.25));
    }
}

/// <summary>Fetches the configuration (settings and secrets) from the backend over loopback and applies it. Uses the ETag so an unchanged config costs one tiny request.</summary>
public sealed class ConfigPoller(IBackendApi backend, SettingsProvider settings, BackendOptions options, ILogger<ConfigPoller> log, DelayFunc? delay = null)
{
    private readonly DelayFunc _delay = delay ?? Task.Delay;
    private string? _etag;

    public async Task RunAsync(CancellationToken ct)
    {
        int failures = 0;
        while (!ct.IsCancellationRequested)
        {
            try
            {
                bool ok = await PollOnceAsync(ct).ConfigureAwait(false);
                failures = ok ? 0 : failures + 1;
                // Poll quickly until the first valid config has arrived, then at the configured interval.
                var wait = !settings.Current.Configured ? TimeSpan.FromSeconds(Math.Min(10, options.ConfigPollSeconds)) : TimeSpan.FromSeconds(options.ConfigPollSeconds);
                await _delay(failures == 0 ? wait : EventShipper.Backoff(failures), ct).ConfigureAwait(false);
            }
            catch (OperationCanceledException)
            {
                break;
            }
        }
    }

    /// <summary>One poll. Returns <c>false</c> if the backend could not be reached or sent something unusable.</summary>
    public async Task<bool> PollOnceAsync(CancellationToken ct)
    {
        var result = await backend.GetConfigAsync(_etag, ct).ConfigureAwait(false);
        switch (result.Status)
        {
            case ConfigFetchStatus.NotModified:
                return true;
            case ConfigFetchStatus.Changed when result.Config is not null:
                // Remember the ETag only when the settings were accepted, so a rejected config is retried.
                if (settings.Apply(result.Config))
                {
                    _etag = result.ETag;
                }

                return true;
            default:
                log.LogDebug("Config poll did not return settings.");
                return false;
        }
    }
}

/// <summary>Probes the directories on a timer, keeps the latest result for <c>/v1/health</c> and posts it to the backend.</summary>
public sealed class HealthReporter(
    IOpenLdapDirectory openLdap, ISambaDirectory samba, ISettingsProvider settings, IBackendApi backend, BackendOptions options, string version, ILogger<HealthReporter> log)
{
    private HealthReport _latest = new(DateTimeOffset.UtcNow, version, false, Array.Empty<HostHealth>(), Array.Empty<DcHealth>());

    public HealthReport Latest => Volatile.Read(ref _latest);

    public async Task RunAsync(CancellationToken ct)
    {
        while (!ct.IsCancellationRequested)
        {
            try
            {
                await CollectAndPostAsync(ct).ConfigureAwait(false);
                await Task.Delay(TimeSpan.FromSeconds(options.HealthIntervalSeconds), ct).ConfigureAwait(false);
            }
            catch (OperationCanceledException)
            {
                break;
            }
        }
    }

    public async Task<HealthReport> CollectAndPostAsync(CancellationToken ct)
    {
        var s = settings.Current;
        IReadOnlyList<HostHealth> ldap = Array.Empty<HostHealth>();
        IReadOnlyList<DcHealth> dcs = Array.Empty<DcHealth>();
        if (s.Configured)
        {
            try
            {
                ldap = await openLdap.ProbeAsync(ct).ConfigureAwait(false);
                dcs = await samba.ProbeAsync(ct).ConfigureAwait(false);
            }
            catch (Exception ex) when (ex is DirectoryException)
            {
                log.LogWarning("Health probe failed: {Error}", ex.Message);
            }
        }

        var report = new HealthReport(DateTimeOffset.UtcNow, version, s.Configured, ldap, dcs);
        LogChanges(Latest, report);
        Volatile.Write(ref _latest, report);
        await backend.PostHealthAsync(report, ct).ConfigureAwait(false);
        return report;
    }

    /// <summary>One log line when a host stops answering and one when it is back, so an outage is visible in the service log.</summary>
    private void LogChanges(HealthReport before, HealthReport after)
    {
        var wasOk = new Dictionary<string, bool>(StringComparer.OrdinalIgnoreCase);
        foreach (var (kind, host, ok) in before.Ldap.Select(h => ("LDAP", h.Host, h.Ok)).Concat(before.Dcs.Select(d => ("DC", d.Host, d.Ok))))
        {
            wasOk[kind + " " + host] = ok;
        }

        foreach (var (kind, host, ok, ms) in after.Ldap.Select(h => ("LDAP", h.Host, h.Ok, h.Ms)).Concat(after.Dcs.Select(d => ("DC", d.Host, d.Ok, d.Ms))))
        {
            bool known = wasOk.TryGetValue(kind + " " + host, out bool previous);
            if (!ok && (!known || previous))
            {
                log.LogWarning("Health probe: {Kind} {Host} is not answering ({Ms} ms).", kind, host, ms);
            }
            else if (ok && known && !previous)
            {
                log.LogInformation("Health probe: {Kind} {Host} is answering again.", kind, host);
            }
        }
    }
}
