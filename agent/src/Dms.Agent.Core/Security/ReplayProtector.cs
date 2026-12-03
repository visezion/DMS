using System.Text.Json;

namespace Dms.Agent.Core.Security;

/// <summary>
/// Refuses a command that was already seen (same command id and nonce) and any command whose sequence is not above the last accepted one.
/// With a store path the state survives a restart of the service (a captured, still unexpired command cannot be replayed by restarting the
/// agent): the highest sequence and the recent <c>commandId:nonce</c> pairs are written to a file, bounded in size and expiring by age.
/// Without a path (tests) it is in memory only. To reset the sequence after the server database was reset, an administrator deletes the file
/// (<c>%ProgramData%\DMS\Security\replay-state.json</c>) while the service is stopped.
/// </summary>
public sealed class ReplayProtector
{
    internal const int DefaultMaxEntries = 2048;
    internal static readonly TimeSpan DefaultRetention = TimeSpan.FromHours(48);

    private readonly object _gate = new();
    private readonly Dictionary<string, DateTimeOffset> _seen = new(StringComparer.Ordinal);
    private readonly Dictionary<string, CommandOutcome> _outcomes = new(StringComparer.Ordinal);
    private readonly string? _storePath;
    private readonly Func<DateTimeOffset> _clock;
    private readonly int _maxEntries;
    private readonly TimeSpan _retention;
    private long _lastSequence;

    public ReplayProtector()
        : this(null)
    {
    }

    /// <param name="storePath">The state file, or <c>null</c> for memory only.</param>
    /// <param name="clock">Test clock.</param>
    /// <param name="maxEntries">At most this many nonces are kept (oldest dropped first). The sequence check still covers what was dropped.</param>
    /// <param name="retention">Nonces older than this are forgotten: commands expire long before (expiry plus a grace of 15 minutes).</param>
    public ReplayProtector(string? storePath, Func<DateTimeOffset>? clock = null, int maxEntries = DefaultMaxEntries, TimeSpan? retention = null)
    {
        _storePath = storePath;
        _clock = clock ?? (() => DateTimeOffset.UtcNow);
        _maxEntries = Math.Max(1, maxEntries);
        _retention = retention ?? DefaultRetention;
        Load();
    }

    public long LastSequence
    {
        get
        {
            lock (_gate)
            {
                return _lastSequence;
            }
        }
    }

    public void AssertNotReplay(string commandId, string nonce, long sequence)
    {
        lock (_gate)
        {
            Prune();
            string key = $"{commandId}:{nonce}";
            if (_seen.ContainsKey(key) || sequence <= _lastSequence)
            {
                throw new InvalidOperationException("E_REPLAY");
            }

            _seen[key] = _clock();
            _outcomes[key] = new CommandOutcome(CommandOutcome.Accepted, null, null);
            _lastSequence = sequence;
            Prune();
            Save();
        }
    }

    /// <summary>What became of a command id that was accepted before (<c>null</c>: never accepted, or forgotten). Lets a re-delivered command be answered truthfully.</summary>
    public CommandOutcome? Lookup(string commandId)
    {
        lock (_gate)
        {
            string prefix = commandId + ":";
            foreach ((string key, CommandOutcome outcome) in _outcomes)
            {
                if (key.StartsWith(prefix, StringComparison.Ordinal))
                {
                    return outcome;
                }
            }

            return null;
        }
    }

    /// <summary>Records that the result of an accepted command was posted, or that a handler owns posting it later (deferred).</summary>
    public void Mark(string commandId, CommandOutcome outcome)
    {
        lock (_gate)
        {
            string prefix = commandId + ":";
            string? key = _outcomes.Keys.FirstOrDefault(k => k.StartsWith(prefix, StringComparison.Ordinal));
            if (key is null)
            {
                return;
            }

            if (_outcomes[key].State == CommandOutcome.Completed && outcome.State == CommandOutcome.Completed)
            {
                return; // the first outcome stays: a later "failed" report of a failed post must not rewrite what the job really did
            }

            _outcomes[key] = outcome;
            Save();
        }
    }

    private void Prune()
    {
        DateTimeOffset cutoff = _clock() - _retention;
        foreach (string expired in _seen.Where(p => p.Value < cutoff).Select(p => p.Key).ToList())
        {
            _seen.Remove(expired);
            _outcomes.Remove(expired);
        }

        if (_seen.Count > _maxEntries)
        {
            foreach (string oldest in _seen.OrderBy(p => p.Value).Take(_seen.Count - _maxEntries).Select(p => p.Key).ToList())
            {
                _seen.Remove(oldest);
                _outcomes.Remove(oldest);
            }
        }
    }

    private void Load()
    {
        if (_storePath is null || !File.Exists(_storePath))
        {
            return;
        }

        try
        {
            ReplayState? state = JsonSerializer.Deserialize<ReplayState>(File.ReadAllText(_storePath));
            if (state is null)
            {
                return;
            }

            _lastSequence = state.LastSequence;
            foreach (ReplayEntry entry in state.Entries)
            {
                _seen[entry.Key] = entry.At;
                _outcomes[entry.Key] = new CommandOutcome(entry.State ?? CommandOutcome.Accepted, entry.Status, entry.ExitCode);
            }

            Prune();
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            // An unreadable state starts empty (it cannot be better than that); the next accepted command rewrites it.
        }
    }

    private void Save()
    {
        if (_storePath is null)
        {
            return;
        }

        try
        {
            string? directory = Path.GetDirectoryName(_storePath);
            if (!string.IsNullOrEmpty(directory))
            {
                Directory.CreateDirectory(directory);
            }

            var state = new ReplayState
            {
                LastSequence = _lastSequence,
                Entries = _seen.OrderBy(p => p.Value).Select(p => new ReplayEntry { Key = p.Key, At = p.Value, State = _outcomes.GetValueOrDefault(p.Key)?.State, Status = _outcomes.GetValueOrDefault(p.Key)?.Status, ExitCode = _outcomes.GetValueOrDefault(p.Key)?.ExitCode }).ToList(),
            };
            string temp = _storePath + "." + Guid.NewGuid().ToString("N") + ".tmp";
            File.WriteAllText(temp, JsonSerializer.Serialize(state));
            File.Move(temp, _storePath, true);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // The command is still refused in memory; persistence is retried with the next command.
        }
    }

    private sealed class ReplayState
    {
        public long LastSequence { get; set; }

        public List<ReplayEntry> Entries { get; set; } = [];
    }

    private sealed class ReplayEntry
    {
        public string Key { get; set; } = string.Empty;

        public DateTimeOffset At { get; set; }

        public string? State { get; set; }

        public string? Status { get; set; }

        public int? ExitCode { get; set; }
    }
}

/// <summary>The fate of an accepted command: <see cref="Accepted"/> (no result posted yet), <see cref="Completed"/> (result posted) or <see cref="Deferred"/> (a background handler posts it).</summary>
public sealed record CommandOutcome(string State, string? Status, int? ExitCode)
{
    public const string Accepted = "accepted";
    public const string Completed = "completed";
    public const string Deferred = "deferred";
}
