using System.Text.Json;
using System.Text.Json.Serialization;

namespace Dms.Agent.Core.Security;

public sealed class SecurityEvent
{
    [JsonPropertyName("at")]
    public DateTimeOffset At { get; set; }

    [JsonPropertyName("kind")]
    public string Kind { get; set; } = string.Empty;

    [JsonPropertyName("detail")]
    public string Detail { get; set; } = string.Empty;
}

/// <summary>
/// Security-relevant events of the agent (refused keysets, pinned roots, insecure transport override, refused downloads, tamper findings,
/// agent stops that went unnoticed). They are kept in a bounded file in the SYSTEM-only folder and reported in the next check-in
/// (<c>agent_security.events</c>) so that the server can raise an alert. Never contains secrets: only codes and short details.
/// </summary>
public sealed class SecurityEventLog
{
    private const int MaxEvents = 100;
    private const int MaxDetailLength = 400;

    private readonly object _gate = new();
    private readonly string? _path;
    private readonly Func<DateTimeOffset> _clock;
    private readonly List<SecurityEvent> _events = [];

    public SecurityEventLog(string? path, Func<DateTimeOffset>? clock = null)
    {
        _path = path;
        _clock = clock ?? (() => DateTimeOffset.UtcNow);
        try
        {
            if (path is not null && File.Exists(path))
            {
                _events.AddRange(JsonSerializer.Deserialize<List<SecurityEvent>>(File.ReadAllText(path)) ?? []);
            }
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            // Starts empty.
        }
    }

    public void Record(string kind, string detail)
    {
        lock (_gate)
        {
            string trimmed = detail.Length <= MaxDetailLength ? detail : detail[..MaxDetailLength];
            // The same finding is not repeated every cycle: one entry per kind+detail per hour.
            DateTimeOffset now = _clock();
            if (_events.Any(e => e.Kind == kind && e.Detail == trimmed && now - e.At < TimeSpan.FromHours(1)))
            {
                return;
            }

            _events.Add(new SecurityEvent { At = now, Kind = kind, Detail = trimmed });
            if (_events.Count > MaxEvents)
            {
                _events.RemoveRange(0, _events.Count - MaxEvents);
            }

            Save();
        }
    }

    /// <summary>The events not yet reported (a copy).</summary>
    public IReadOnlyList<SecurityEvent> Pending()
    {
        lock (_gate)
        {
            return [.. _events];
        }
    }

    /// <summary>Forgets the events that the server received (up to <paramref name="count"/>, oldest first).</summary>
    public void Acknowledge(int count)
    {
        lock (_gate)
        {
            _events.RemoveRange(0, Math.Min(count, _events.Count));
            Save();
        }
    }

    private void Save()
    {
        if (_path is null)
        {
            return;
        }

        try
        {
            string? directory = Path.GetDirectoryName(_path);
            if (!string.IsNullOrEmpty(directory))
            {
                Directory.CreateDirectory(directory);
            }

            File.WriteAllText(_path, JsonSerializer.Serialize(_events));
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // The event stays in memory and is reported anyway.
        }
    }
}
