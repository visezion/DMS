using Dms.Identity.AuthService.Logon;

namespace Dms.Identity.AuthService.Backend;

/// <summary>
/// In-memory, bounded, thread-safe queue of sign-in events. When it is full the OLDEST event is dropped, so a slow or absent
/// backend can never block a logon or grow memory without limit.
/// </summary>
public sealed class EventQueue(int capacity) : IEventSink
{
    private readonly object _gate = new();
    private readonly LinkedList<LogonEvent> _items = new();
    private long _dropped;

    public int Count
    {
        get { lock (_gate) { return _items.Count; } }
    }

    /// <summary>Events discarded because the queue was full (reported in the log, never an error for the caller).</summary>
    public long Dropped => Interlocked.Read(ref _dropped);

    public void Enqueue(LogonEvent logonEvent)
    {
        lock (_gate)
        {
            _items.AddLast(logonEvent);
            TrimLocked();
        }
    }

    /// <summary>Removes up to <paramref name="max"/> events from the front (oldest first).</summary>
    public IReadOnlyList<LogonEvent> TakeBatch(int max)
    {
        lock (_gate)
        {
            var batch = new List<LogonEvent>(Math.Min(max, _items.Count));
            while (batch.Count < max && _items.First is { } node)
            {
                batch.Add(node.Value);
                _items.RemoveFirst();
            }

            return batch;
        }
    }

    /// <summary>Puts a batch that could not be delivered back at the front, keeping its order. If that overflows the queue, the oldest events go.</summary>
    public void Requeue(IReadOnlyList<LogonEvent> batch)
    {
        lock (_gate)
        {
            for (int i = batch.Count - 1; i >= 0; i--)
            {
                _items.AddFirst(batch[i]);
            }

            TrimLocked();
        }
    }

    private void TrimLocked()
    {
        while (_items.Count > capacity)
        {
            _items.RemoveFirst();
            Interlocked.Increment(ref _dropped);
        }
    }
}
