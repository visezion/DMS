using System.Net;
using System.Text.Json;
using Dms.Agent.Core.Security;

namespace Dms.Agent.Core.Transport;

public sealed class OutboxResult
{
    public string JobRunId { get; set; } = string.Empty;
    public string Status { get; set; } = string.Empty;
    public int? ExitCode { get; set; }
    public JsonElement? ResultPayload { get; set; }
    public Dictionary<string, JsonElement>? ResultMeta { get; set; }
    public DateTimeOffset EnqueuedAtUtc { get; set; }
    public int Attempts { get; set; }
    public DateTimeOffset? NextAttemptUtc { get; set; }

    /// <summary>
    /// The payload as the live code path hands it to <see cref="ApiClient.ResultAsync"/>: an object stays a dictionary (so the recovery-key
    /// guard and the protection-report detection see the same shape as for a result that was never queued).
    /// </summary>
    public object? SendablePayload()
    {
        if (ResultPayload is not { } payload)
        {
            return null;
        }

        return payload.ValueKind == JsonValueKind.Object
            ? JsonSerializer.Deserialize<Dictionary<string, object?>>(payload.GetRawText())
            : payload;
    }

    public Dictionary<string, object?>? SendableMeta() =>
        ResultMeta?.ToDictionary(p => p.Key, p => (object?)p.Value, StringComparer.OrdinalIgnoreCase);
}

public sealed class OutboxStats
{
    public int Pending { get; set; }
    public long DroppedTotal { get; set; }
    public long RejectedTotal { get; set; }
    public long ReplayedTotal { get; set; }
    public DateTimeOffset? LastDropUtc { get; set; }
}

/// <summary>
/// Durable, bounded on-disk queue of job results that could not be delivered (offline, server error).
/// Results are written to disk before the first send attempt, replayed oldest-first on reconnect with
/// exponential backoff, and removed only after the server acknowledged them (the server de-duplicates by
/// idempotency key, so a crash between send and delete is harmless). Entries are DPAPI machine-protected (a result can carry a recovery key)
/// and the folder is the ACL-restricted DMS security directory.
/// Caps: entry count, total bytes and age; the oldest entries are dropped first and counted.
/// </summary>
public sealed class ResultOutbox
{
    private const string EntrySuffix = ".result.json";
    private readonly string _directory;
    private readonly string _statePath;
    private readonly SecretFileStore _secrets;
    private readonly Func<DateTimeOffset> _clock;
    private readonly object _gate = new();
    private readonly int _maxEntries;
    private readonly long _maxBytes;
    private readonly TimeSpan _maxAge;
    private static long _lastSequence;

    /// <param name="directory">The outbox folder (production: inside <c>DMS\Security</c>).</param>
    /// <param name="secrets">Writes and reads the entries protected (DPAPI in production, a fake in tests).</param>
    public ResultOutbox(string directory, SecretFileStore secrets, int? maxEntries = null, long? maxBytes = null, TimeSpan? maxAge = null, Func<DateTimeOffset>? clock = null)
    {
        _directory = directory;
        _secrets = secrets;
        _clock = clock ?? (() => DateTimeOffset.UtcNow);
        _statePath = Path.Combine(_directory, "outbox-state.json");
        _maxEntries = maxEntries ?? Math.Clamp(ReadInt("DMS_OUTBOX_MAX_ENTRIES", 500), 1, 10000);
        _maxBytes = maxBytes ?? Math.Clamp(ReadInt("DMS_OUTBOX_MAX_MB", 32), 1, 512) * 1024L * 1024L;
        _maxAge = maxAge ?? TimeSpan.FromHours(Math.Clamp(ReadInt("DMS_OUTBOX_MAX_AGE_HOURS", 72), 1, 24 * 90));
    }

    /// <summary>The outbox folder inside the (ACL-restricted) DMS security directory.</summary>
    public static string DirectoryUnder(string securityDirectory) => Path.Combine(securityDirectory, "result-outbox");

    public static OutboxStats ReadStats(string dir)
    {
        var stats = ReadState(Path.Combine(dir, "outbox-state.json"));
        try
        {
            stats.Pending = Directory.Exists(dir) ? Directory.EnumerateFiles(dir, "*" + EntrySuffix).Count() : 0;
        }
        catch
        {
            // Diagnostics only.
        }

        return stats;
    }

    public int PendingCount()
    {
        lock (_gate)
        {
            return EntryFiles().Count;
        }
    }

    public OutboxStats Stats()
    {
        return ReadStats(_directory);
    }

    public void Enqueue(string jobRunId, string status, int? exitCode, object? resultPayload, Dictionary<string, object?>? resultMeta)
    {
        var entry = new OutboxResult
        {
            JobRunId = jobRunId,
            Status = status,
            ExitCode = exitCode,
            ResultPayload = resultPayload is null ? null : JsonSerializer.SerializeToElement(resultPayload),
            ResultMeta = resultMeta?.ToDictionary(p => p.Key, p => JsonSerializer.SerializeToElement(p.Value), StringComparer.OrdinalIgnoreCase),
            EnqueuedAtUtc = DateTimeOffset.UtcNow,
        };

        lock (_gate)
        {
            EnsureDirectory();
            string path = Path.Combine(_directory, $"{NextSequence():D19}-{Guid.NewGuid():N}{EntrySuffix}");
            WriteEntry(path, entry);
            EnforceCaps(path);
        }
    }

    /// <summary>
    /// Replays pending results in order. Stops at the first retryable failure (order is preserved) and
    /// backs the entry off; a result the server rejects permanently (4xx other than 408/429) is dropped and
    /// counted so it cannot block the queue. Returns the number of results delivered.
    /// </summary>
    public async Task<int> ReplayAsync(Func<OutboxResult, CancellationToken, Task> sender, CancellationToken cancellationToken, DateTimeOffset? nowUtc = null)
    {
        int delivered = 0;
        List<string> files;
        lock (_gate)
        {
            EnforceCaps(null);
            files = EntryFiles();
        }

        foreach (string file in files)
        {
            cancellationToken.ThrowIfCancellationRequested();
            OutboxResult? entry = ReadEntry(file);
            DateTimeOffset now = nowUtc ?? _clock();
            if (entry is null)
            {
                lock (_gate)
                {
                    TryDelete(file);
                    BumpState(s => s.RejectedTotal++);
                }
                continue;
            }

            if (entry.NextAttemptUtc is { } next && next > now)
            {
                break;
            }

            try
            {
                await sender(entry, cancellationToken);
                lock (_gate)
                {
                    TryDelete(file);
                    BumpState(s => s.ReplayedTotal++);
                }
                delivered++;
            }
            catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
            {
                throw;
            }
            catch (HttpRequestException ex) when (IsPermanentRejection(ex.StatusCode))
            {
                lock (_gate)
                {
                    TryDelete(file);
                    BumpState(s => s.RejectedTotal++);
                }
            }
            catch
            {
                entry.Attempts++;
                entry.NextAttemptUtc = now.Add(Backoff(entry.Attempts));
                lock (_gate)
                {
                    WriteEntry(file, entry);
                }
                break;
            }
        }

        return delivered;
    }

    public static TimeSpan Backoff(int attempts)
    {
        double seconds = 15 * Math.Pow(2, Math.Min(Math.Max(attempts, 1) - 1, 7));
        return TimeSpan.FromSeconds(Math.Min(1800, seconds));
    }

    private static bool IsPermanentRejection(HttpStatusCode? status)
    {
        if (status is null)
        {
            return false;
        }

        int code = (int)status.Value;
        return code is >= 400 and < 500 && code is not 408 and not 429;
    }

    private void EnforceCaps(string? protectedPath)
    {
        List<string> files = EntryFiles();
        var drop = new List<string>();
        DateTimeOffset cutoff = DateTimeOffset.UtcNow - _maxAge;

        foreach (string file in files)
        {
            if (!string.Equals(file, protectedPath, StringComparison.Ordinal) && EnqueuedAt(file) < cutoff)
            {
                drop.Add(file);
            }
        }

        var remaining = files.Except(drop).ToList();
        while (remaining.Count > _maxEntries)
        {
            drop.Add(remaining[0]);
            remaining.RemoveAt(0);
        }

        long total = remaining.Sum(f => new FileInfo(f).Length);
        while (remaining.Count > 0 && total > _maxBytes)
        {
            total -= new FileInfo(remaining[0]).Length;
            drop.Add(remaining[0]);
            remaining.RemoveAt(0);
        }

        if (drop.Count == 0)
        {
            return;
        }

        foreach (string file in drop)
        {
            TryDelete(file);
        }

        BumpState(s =>
        {
            s.DroppedTotal += drop.Count;
            s.LastDropUtc = DateTimeOffset.UtcNow;
        });
    }

    private List<string> EntryFiles()
    {
        if (!Directory.Exists(_directory))
        {
            return [];
        }

        return Directory.EnumerateFiles(_directory, "*" + EntrySuffix)
            .OrderBy(f => Path.GetFileName(f), StringComparer.Ordinal)
            .ToList();
    }

    // The file name starts with the enqueue time in UTC ticks, so age survives retry rewrites.
    private static DateTimeOffset EnqueuedAt(string file)
    {
        string name = Path.GetFileName(file);
        if (name.Length >= 19 && long.TryParse(name.AsSpan(0, 19), out long ticks) && ticks > 0 && ticks <= DateTime.MaxValue.Ticks)
        {
            return new DateTimeOffset(ticks, TimeSpan.Zero);
        }

        return DateTimeOffset.UtcNow;
    }

    private static long NextSequence()
    {
        long candidate = DateTimeOffset.UtcNow.UtcTicks;
        while (true)
        {
            long last = Interlocked.Read(ref _lastSequence);
            long next = Math.Max(candidate, last + 1);
            if (Interlocked.CompareExchange(ref _lastSequence, next, last) == last)
            {
                return next;
            }
        }
    }

    private void EnsureDirectory()
    {
        Directory.CreateDirectory(_directory);
    }

    // SecretFileStore.Write restricts the folder (production) and writes the DPAPI-protected blob atomically.
    private void WriteEntry(string path, OutboxResult entry)
    {
        _secrets.Write(path, JsonSerializer.SerializeToUtf8Bytes(entry));
    }

    private OutboxResult? ReadEntry(string path)
    {
        try
        {
            byte[]? plain = _secrets.Read(path);
            return plain is null ? null : JsonSerializer.Deserialize<OutboxResult>(plain);
        }
        catch
        {
            return null;
        }
    }

    private static void TryDelete(string path)
    {
        try
        {
            File.Delete(path);
        }
        catch
        {
            // Retried on the next replay.
        }
    }

    private void BumpState(Action<OutboxStats> mutate)
    {
        try
        {
            EnsureDirectory();
            OutboxStats state = ReadState(_statePath);
            mutate(state);
            state.Pending = 0;
            string temp = _statePath + ".tmp";
            File.WriteAllText(temp, JsonSerializer.Serialize(state));
            File.Move(temp, _statePath, true);
        }
        catch
        {
            // Counters are diagnostics; never break result delivery.
        }
    }

    private static OutboxStats ReadState(string path)
    {
        try
        {
            return File.Exists(path) ? JsonSerializer.Deserialize<OutboxStats>(File.ReadAllText(path)) ?? new OutboxStats() : new OutboxStats();
        }
        catch
        {
            return new OutboxStats();
        }
    }

    private static int ReadInt(string name, int fallback)
    {
        return int.TryParse(Environment.GetEnvironmentVariable(name), out int parsed) ? parsed : fallback;
    }
}
