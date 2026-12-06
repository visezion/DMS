namespace Dms.Identity.AuthService.Logon;

/// <summary>
/// Sliding one-minute window per key (a username or a device). Every attempt counts, successful or not. A request is admitted
/// only if both its username and its device are under their limits, and then counts against both.
/// </summary>
public sealed class RateLimiter(TimeProvider? time = null)
{
    private static readonly TimeSpan Window = TimeSpan.FromMinutes(1);
    private const int PruneThreshold = 20_000;

    private readonly TimeProvider _time = time ?? TimeProvider.System;
    private readonly object _gate = new();
    private readonly Dictionary<string, Queue<DateTimeOffset>> _hits = new(StringComparer.Ordinal);

    /// <summary>Returns <c>null</c> when the attempt is admitted (and recorded), otherwise how long the caller has to wait.</summary>
    public TimeSpan? TryAdmit(string username, int perUserLimit, string device, int perDeviceLimit)
    {
        string userKey = "u:" + username.Trim().ToLowerInvariant();
        string deviceKey = "d:" + device.ToLowerInvariant();
        var now = _time.GetUtcNow();

        lock (_gate)
        {
            if (_hits.Count > PruneThreshold)
            {
                Prune(now);
            }

            var wait = WaitFor(userKey, perUserLimit, now);
            var deviceWait = WaitFor(deviceKey, perDeviceLimit, now);
            if (wait is not null || deviceWait is not null)
            {
                return wait > deviceWait || deviceWait is null ? wait : deviceWait;
            }

            Record(userKey, now);
            Record(deviceKey, now);
            return null;
        }
    }

    private TimeSpan? WaitFor(string key, int limit, DateTimeOffset now)
    {
        if (!_hits.TryGetValue(key, out var queue))
        {
            return null;
        }

        while (queue.Count > 0 && now - queue.Peek() >= Window)
        {
            queue.Dequeue();
        }

        if (queue.Count < limit)
        {
            return null;
        }

        // The slot that frees first is the one that is limit entries from the newest.
        var oldestRelevant = queue.ElementAt(queue.Count - limit);
        return oldestRelevant + Window - now;
    }

    private void Record(string key, DateTimeOffset now)
    {
        if (!_hits.TryGetValue(key, out var queue))
        {
            _hits[key] = queue = new Queue<DateTimeOffset>();
        }

        queue.Enqueue(now);
    }

    private void Prune(DateTimeOffset now)
    {
        foreach (string key in _hits.Where(kv => kv.Value.Count == 0 || now - kv.Value.Peek() >= Window && now - kv.Value.Last() >= Window).Select(kv => kv.Key).ToList())
        {
            _hits.Remove(key);
        }
    }
}
