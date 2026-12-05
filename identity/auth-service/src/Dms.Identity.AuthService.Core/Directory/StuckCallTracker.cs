using System.Collections.Concurrent;

namespace Dms.Identity.AuthService.Directory;

/// <summary>
/// Counts directory calls that missed their deadline but are still blocked inside the LDAP library. The library cannot cancel
/// a call it is in (for example a STARTTLS handshake the server never finishes), so the caller gives up and the thread stays
/// stuck. A few stuck calls are tolerated; past <see cref="Limit"/> new calls are refused straight away instead of piling up
/// more stuck threads, and a call stuck longer than the watchdog allows means the process needs a restart.
/// </summary>
public sealed class StuckCallTracker
{
    /// <summary>The tracker every real connection uses.</summary>
    public static StuckCallTracker Shared { get; } = new();

    private readonly ConcurrentDictionary<long, DateTimeOffset> _stuck = new();
    private readonly TimeProvider _time;
    private long _next;

    public StuckCallTracker(TimeProvider? time = null, int limit = 8)
    {
        _time = time ?? TimeProvider.System;
        Limit = limit;
    }

    public int Limit { get; }

    public int Count => _stuck.Count;

    /// <summary>True while so many calls are stuck that new ones would only add to them.</summary>
    public bool Saturated => _stuck.Count >= Limit;

    /// <summary>How long the oldest stuck call has been stuck (zero when none is).</summary>
    public TimeSpan OldestAge
    {
        get
        {
            var now = _time.GetUtcNow();
            var oldest = TimeSpan.Zero;
            foreach (var since in _stuck.Values)
            {
                var age = now - since;
                if (age > oldest) oldest = age;
            }

            return oldest;
        }
    }

    /// <summary>True when a call has been stuck at least <paramref name="maxStuck"/>: the library will not recover on its own.</summary>
    public bool IsWedged(TimeSpan maxStuck) => _stuck.Count > 0 && OldestAge >= maxStuck;

    /// <summary>Registers a call that missed its deadline; returns the ticket to release when the call finally returns.</summary>
    public long Add()
    {
        long ticket = Interlocked.Increment(ref _next);
        _stuck[ticket] = _time.GetUtcNow();
        return ticket;
    }

    public void Release(long ticket) => _stuck.TryRemove(ticket, out _);
}
