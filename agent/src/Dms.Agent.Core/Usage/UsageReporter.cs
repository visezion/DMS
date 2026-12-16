namespace Dms.Agent.Core.Usage;

/// <summary>The server side of <see cref="UsageReporter"/>; <c>ApiClient</c> implements it, tests use a fake.</summary>
public interface IUsageApi
{
    /// <summary>POST /device/usage-report. The HTTP status code; 0 when the server could not be reached.</summary>
    Task<int> PostUsageReportAsync(object body, CancellationToken cancellationToken);
}

public enum UsageSendOutcome
{
    /// <summary>Nothing to send, or in backoff.</summary>
    Skipped,

    /// <summary>The server took it (200).</summary>
    Accepted,

    /// <summary>404 or 410: the server does not know this report; no attempt for 24 hours.</summary>
    BackedOff,

    /// <summary>422: the server refused this batch; it was dropped.</summary>
    Dropped,

    /// <summary>Network error or another status: tried again at the next run.</summary>
    Failed,
}

/// <summary>
/// Sends today's totals (and unsent earlier days, at most 7 days back and 7 reports per request) to <c>device/usage-report</c>.
/// A day counts as sent only after the server answered 200. 404 and 410 pause reporting for 24 hours, 422 drops the batch,
/// anything else is tried again at the next run (the service runs this about once an hour).
/// </summary>
public sealed class UsageReporter(UsageStateStore store, IUsageApi api, Func<DateTime>? localNow = null, Func<DateTimeOffset>? utcNow = null)
{
    public const string Schema = "dms.usage.v1";
    public static readonly TimeSpan NotFoundBackoff = TimeSpan.FromHours(24);

    private readonly Func<DateTime> _localNow = localNow ?? (() => DateTime.Now);
    private readonly Func<DateTimeOffset> _utcNow = utcNow ?? (() => DateTimeOffset.UtcNow);

    public async Task<UsageSendOutcome> RunOnceAsync(CancellationToken cancellationToken)
    {
        store.Flush(); // what the meter counted since the last write is on disk before anything is sent
        DateTimeOffset now = _utcNow();
        DateTime local = _localNow();
        string today = UsageLimits.DayKey(local);

        // Build the batch under the lock and remember the revision of each day it was built from.
        (List<Dictionary<string, object?>> reports, Dictionary<string, long> revisions) = store.Update(state =>
        {
            UsageMeter.PruneDays(state, local);
            if (state.BackoffUntil is { } until && until > now)
            {
                return (new List<Dictionary<string, object?>>(), new Dictionary<string, long>());
            }

            var built = new List<Dictionary<string, object?>>();
            var seen = new Dictionary<string, long>();
            IEnumerable<string> earlier = state.Days
                .Where(d => d.Key != today && d.Value.HasUnsentChanges)
                .Select(d => d.Key)
                .OrderBy(k => k, StringComparer.Ordinal);
            // Today is always part of the request when it changed; earlier days fill the rest, oldest first.
            var keys = new List<string>();
            if (state.Days.TryGetValue(today, out DayUsage? todayUsage) && todayUsage.HasUnsentChanges)
            {
                keys.Add(today);
            }

            keys.AddRange(earlier.Take(UsageLimits.MaxReportsPerRequest - keys.Count));
            foreach (string key in keys.OrderBy(k => k, StringComparer.Ordinal))
            {
                DayUsage day = state.Days[key];
                built.Add(BuildReport(key, day));
                seen[key] = day.Revision;
            }

            return (built, seen);
        });

        if (reports.Count == 0)
        {
            return UsageSendOutcome.Skipped;
        }

        int status = await api.PostUsageReportAsync(new Dictionary<string, object?> { ["schema"] = Schema, ["reports"] = reports }, cancellationToken).ConfigureAwait(false);

        switch (status)
        {
            case 200:
                MarkSent(revisions, local);
                return UsageSendOutcome.Accepted;
            case 404:
            case 410:
                store.Update(state =>
                {
                    state.BackoffUntil = now + NotFoundBackoff;
                });
                store.Flush(); // a restart must not forget the backoff
                return UsageSendOutcome.BackedOff;
            case 422:
                MarkSent(revisions, local); // the server will not take this batch however often it is sent
                return UsageSendOutcome.Dropped;
            default:
                return UsageSendOutcome.Failed;
        }
    }

    internal static Dictionary<string, object?> BuildReport(string day, DayUsage usage)
    {
        List<Dictionary<string, object?>> programs = usage.Programs.Values
            .Where(p => !string.IsNullOrEmpty(p.Path) && p.Path.Length <= UsageLimits.MaxPathLength)
            .OrderByDescending(p => p.Minutes).ThenByDescending(p => p.Launches).ThenBy(p => p.Path, StringComparer.OrdinalIgnoreCase)
            .Take(UsageLimits.MaxProgramsPerDay)
            .Select(p => new Dictionary<string, object?>
            {
                ["exe"] = p.Exe.Length <= UsageLimits.MaxExeLength ? p.Exe : p.Exe[..UsageLimits.MaxExeLength],
                ["path"] = p.Path,
                ["product"] = Cap(p.Product),
                ["publisher"] = Cap(p.Publisher),
                ["minutes"] = Math.Clamp(p.Minutes, 0, UsageLimits.MaxMinutesPerDay),
                ["launches"] = Math.Clamp(p.Launches, 0, 100000),
            })
            .ToList();
        return new Dictionary<string, object?> { ["day"] = day, ["programs"] = programs };
    }

    private void MarkSent(Dictionary<string, long> revisions, DateTime local)
    {
        store.Update(state =>
        {
            foreach ((string day, long revision) in revisions)
            {
                if (state.Days.TryGetValue(day, out DayUsage? usage))
                {
                    // A sample that came in while the request was on its way keeps the day dirty (its revision is higher).
                    usage.SentRevision = Math.Max(usage.SentRevision, revision);
                }
            }

            state.BackoffUntil = null;
            UsageMeter.PruneDays(state, local);
        });
        store.Flush(); // a restart must not send the same days again
    }

    private static string? Cap(string? value) =>
        string.IsNullOrWhiteSpace(value) ? null : value.Length <= UsageLimits.MaxTextLength ? value : value[..UsageLimits.MaxTextLength];
}
