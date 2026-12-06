using System.Text;
using System.Text.Json;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Events;

/// <summary>
/// Append-only persisted event store with delivery tracking. Events live in <c>events.jsonl</c> (one JSON object per line, never
/// rewritten except by compaction); acknowledgements live in <c>acks.jsonl</c>. Unacknowledged events are included in the protection
/// report (at most 100 at a time, oldest first) until the server acknowledges their ids; the server inserts idempotently by id.
/// A torn last line (crash during append) is detected on load and ignored; the next append starts on a fresh line.
/// </summary>
public sealed class EventStore
{
    /// <summary>Maximum events per report (contract section 2).</summary>
    public const int MaxEventsPerReport = 100;

    private const int MaxDetailsBytes = 4096;
    private const long CompactionThresholdBytes = 4 * 1024 * 1024;

    private readonly string _eventsPath;
    private readonly string _acksPath;
    private readonly IClock _clock;
    private readonly object _gate = new();
    private readonly List<EngineEvent> _events = new();
    private readonly HashSet<string> _acked = new(StringComparer.OrdinalIgnoreCase);

    public EventStore(string directory, IClock clock)
    {
        Directory.CreateDirectory(directory);
        _eventsPath = Path.Combine(directory, "events.jsonl");
        _acksPath = Path.Combine(directory, "acks.jsonl");
        _clock = clock;
        Load();
        CompactIfNeeded();
    }

    /// <summary>Path of the events file (for the durability hook).</summary>
    public string EventsPath => _eventsPath;

    /// <summary>Path of the acknowledgement file (for the durability hook).</summary>
    public string AcksPath => _acksPath;

    /// <summary>Number of events held (acknowledged or not).</summary>
    public int Count
    {
        get
        {
            lock (_gate)
            {
                return _events.Count;
            }
        }
    }

    /// <summary>
    /// Supplies the identity of whoever caused the event being written (the local API caller), or <c>null</c> for work the engine
    /// started itself. A non-null value is recorded as <c>details.actor</c> unless the event already names one.
    /// </summary>
    public Func<string?>? ActorProvider { get; set; }

    /// <summary>Appends an event with a stable uuid id and returns it.</summary>
    public EngineEvent Append(string type, EventSeverity severity, IReadOnlyDictionary<string, object?>? details = null)
    {
        var evt = new EngineEvent
        {
            Id = Guid.NewGuid().ToString(),
            Type = type,
            Severity = severity,
            OccurredAt = _clock.UtcNow,
            Details = LimitDetails(WithActor(details)),
        };

        lock (_gate)
        {
            AppendLine(_eventsPath, JsonSerializer.Serialize(evt, FreezeJson.Options));
            _events.Add(evt);
        }

        return evt;
    }

    /// <summary>Undelivered events, oldest first, at most <paramref name="max"/>.</summary>
    public IReadOnlyList<EngineEvent> GetUnacked(int max = MaxEventsPerReport)
    {
        lock (_gate)
        {
            return _events.Where(e => !_acked.Contains(e.Id)).Take(Math.Clamp(max, 0, MaxEventsPerReport)).ToList();
        }
    }

    public int UnackedCount
    {
        get
        {
            lock (_gate)
            {
                return _events.Count(e => !_acked.Contains(e.Id));
            }
        }
    }

    /// <summary>The most recent events (newest last).</summary>
    public IReadOnlyList<EngineEvent> GetRecent(int limit, bool includeAcked)
    {
        lock (_gate)
        {
            IEnumerable<EngineEvent> source = includeAcked ? _events : _events.Where(e => !_acked.Contains(e.Id));
            return source.TakeLast(Math.Clamp(limit, 0, 1000)).ToList();
        }
    }

    public bool IsAcked(string id)
    {
        lock (_gate)
        {
            return _acked.Contains(id);
        }
    }

    /// <summary>Marks events as delivered. Unknown and already acknowledged ids are ignored; returns the number newly acknowledged.</summary>
    public int Ack(IEnumerable<string> ids)
    {
        lock (_gate)
        {
            var known = _events.Select(e => e.Id).ToHashSet(StringComparer.OrdinalIgnoreCase);
            var fresh = ids.Where(id => !string.IsNullOrWhiteSpace(id) && known.Contains(id) && !_acked.Contains(id))
                .Distinct(StringComparer.OrdinalIgnoreCase).ToList();
            if (fresh.Count == 0)
            {
                return 0;
            }

            var builder = new StringBuilder();
            string now = FreezeJson.FormatTimestamp(_clock.UtcNow);
            foreach (string id in fresh)
            {
                builder.Append("{\"id\":\"").Append(id).Append("\",\"at\":\"").Append(now).Append("\"}\n");
            }

            AppendText(_acksPath, builder.ToString());
            foreach (string id in fresh)
            {
                _acked.Add(id);
            }

            return fresh.Count;
        }
    }

    private IReadOnlyDictionary<string, object?>? WithActor(IReadOnlyDictionary<string, object?>? details)
    {
        string? actor = ActorProvider?.Invoke();
        if (string.IsNullOrEmpty(actor) || (details is not null && details.ContainsKey("actor")))
        {
            return details;
        }

        var merged = details is null ? new Dictionary<string, object?>() : new Dictionary<string, object?>(details);
        merged["actor"] = actor;
        return merged;
    }

    private static Dictionary<string, object?> LimitDetails(IReadOnlyDictionary<string, object?>? details)
    {
        if (details is null || details.Count == 0)
        {
            return new Dictionary<string, object?>();
        }

        var copy = new Dictionary<string, object?>(details);
        string json = JsonSerializer.Serialize(copy, FreezeJson.Options);
        if (Encoding.UTF8.GetByteCount(json) <= MaxDetailsBytes)
        {
            return copy;
        }

        return new Dictionary<string, object?>
        {
            ["truncated"] = true,
            ["summary"] = json[..Math.Min(json.Length, 1024)],
        };
    }

    private void Load()
    {
        foreach (string line in ReadLines(_eventsPath))
        {
            try
            {
                EngineEvent? evt = JsonSerializer.Deserialize<EngineEvent>(line, FreezeJson.Options);
                if (evt is not null && !string.IsNullOrWhiteSpace(evt.Id) && !string.IsNullOrWhiteSpace(evt.Type))
                {
                    _events.Add(evt);
                }
            }
            catch (JsonException)
            {
                // Torn or damaged line: skip it, keep everything else.
            }
        }

        foreach (string line in ReadLines(_acksPath))
        {
            try
            {
                using JsonDocument doc = JsonDocument.Parse(line);
                if (doc.RootElement.ValueKind == JsonValueKind.Object
                    && doc.RootElement.TryGetProperty("id", out JsonElement id) && id.GetString() is { Length: > 0 } value)
                {
                    _acked.Add(value);
                }
            }
            catch (JsonException)
            {
                // Ignore.
            }
        }
    }

    private static IEnumerable<string> ReadLines(string path)
    {
        if (!File.Exists(path))
        {
            return Array.Empty<string>();
        }

        try
        {
            using var stream = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite);
            using var reader = new StreamReader(stream, Encoding.UTF8);
            var lines = new List<string>();
            string? line;
            while ((line = reader.ReadLine()) is not null)
            {
                if (line.Length > 0)
                {
                    lines.Add(line);
                }
            }

            return lines;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return Array.Empty<string>();
        }
    }

    private static void AppendLine(string path, string json) => AppendText(path, json + "\n");

    private static void AppendText(string path, string text)
    {
        bool needsLeadingNewline = false;
        if (File.Exists(path))
        {
            using var probe = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite);
            if (probe.Length > 0)
            {
                probe.Seek(-1, SeekOrigin.End);
                needsLeadingNewline = probe.ReadByte() != '\n';
            }
        }

        byte[] bytes = Encoding.UTF8.GetBytes((needsLeadingNewline ? "\n" : string.Empty) + text);
        using var stream = new FileStream(path, FileMode.Append, FileAccess.Write, FileShare.Read, 4096, FileOptions.WriteThrough);
        stream.Write(bytes);
        stream.Flush(flushToDisk: true);
    }

    /// <summary>Drops acknowledged events older than 30 days and rewrites the files when they grew large.</summary>
    private void CompactIfNeeded()
    {
        try
        {
            if (!File.Exists(_eventsPath) || new FileInfo(_eventsPath).Length < CompactionThresholdBytes)
            {
                return;
            }

            DateTimeOffset cutoff = _clock.UtcNow.AddDays(-30);
            var keep = _events.Where(e => !_acked.Contains(e.Id) || e.OccurredAt >= cutoff).ToList();
            string temp = _eventsPath + ".tmp";
            File.WriteAllLines(temp, keep.Select(e => JsonSerializer.Serialize(e, FreezeJson.Options)), new UTF8Encoding(false));
            File.Move(temp, _eventsPath, overwrite: true);

            var keepIds = keep.Select(e => e.Id).ToHashSet(StringComparer.OrdinalIgnoreCase);
            string ackTemp = _acksPath + ".tmp";
            File.WriteAllLines(ackTemp, _acked.Where(keepIds.Contains).Select(id => "{\"id\":\"" + id + "\"}"), new UTF8Encoding(false));
            File.Move(ackTemp, _acksPath, overwrite: true);

            _events.Clear();
            _events.AddRange(keep);
            _acked.RemoveWhere(id => !keepIds.Contains(id));
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // Compaction is an optimisation; the append-only files stay valid.
        }
    }
}
