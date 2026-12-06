using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Persistence;

/// <summary>Outcome of loading a slot store.</summary>
public enum SlotLoadStatus
{
    /// <summary>No slot file exists: a fresh install.</summary>
    Empty,

    /// <summary>At least one slot was valid.</summary>
    Ok,

    /// <summary>Slot files exist but none is valid. The caller must NOT silently reinitialise.</summary>
    Corrupt,
}

/// <summary>Result of <see cref="SlotFileStore{T}.Load"/>.</summary>
public sealed class SlotLoadResult<T> where T : class
{
    public SlotLoadStatus Status { get; init; }

    public T? Value { get; init; }

    /// <summary>Sequence number of the loaded value (0 when none).</summary>
    public long Sequence { get; init; }

    /// <summary><c>a</c> or <c>b</c>, or <c>null</c>.</summary>
    public string? Slot { get; init; }

    /// <summary>True when one slot was unreadable but the other one was good.</summary>
    public bool RecoveredFromBackup { get; init; }

    /// <summary>Human readable reasons why a slot was rejected.</summary>
    public IReadOnlyList<string> Problems { get; init; } = Array.Empty<string>();
}

/// <summary>
/// Crash-safe persistence for one JSON document using two alternating slot files
/// (<c>name.a.json</c> / <c>name.b.json</c>). Each file is a one line header (format, monotonically increasing sequence number,
/// payload length and SHA-256) followed by the payload. A write goes to the slot that does NOT hold the newest valid
/// copy, with write-through and a flush to disk, so a crash or power loss can only damage the older generation. Loading
/// validates length and hash and picks the newest valid slot; a truncated or corrupt file is never trusted.
/// </summary>
public sealed class SlotFileStore<T> where T : class
{
    public const string Format = "dms-freeze-slot-v1";
    private const long MaxFileBytes = 16 * 1024 * 1024;

    private readonly string _directory;
    private readonly string _baseName;
    private readonly JsonSerializerOptions _options;
    private readonly IClock _clock;
    private readonly object _gate = new();

    private bool _initialised;
    private long _lastSequence;
    private string? _lastSlot;

    public SlotFileStore(string directory, string baseName, IClock? clock = null, JsonSerializerOptions? options = null)
    {
        _directory = directory;
        _baseName = baseName;
        _clock = clock ?? SystemClock.Instance;
        _options = options ?? FreezeJson.Options;
    }

    public string SlotPath(string slot) => Path.Combine(_directory, $"{_baseName}.{slot}.json");

    /// <summary>Path of the file the last <see cref="Write"/> produced (for the durability hook).</summary>
    public string? LastWrittenPath { get; private set; }

    /// <summary>The sequence number the next <see cref="Write"/> will use.</summary>
    public long NextSequence
    {
        get
        {
            lock (_gate)
            {
                EnsureInitialised();
                return _lastSequence + 1;
            }
        }
    }

    public SlotLoadResult<T> Load()
    {
        lock (_gate)
        {
            SlotLoadResult<T> result = LoadCore();
            _initialised = true;
            _lastSequence = Math.Max(_lastSequence, result.Sequence);
            _lastSlot = result.Slot ?? _lastSlot;
            return result;
        }
    }

    /// <summary>Writes a new generation and returns its sequence number.</summary>
    public long Write(T value)
    {
        lock (_gate)
        {
            EnsureInitialised();
            Directory.CreateDirectory(_directory);

            long sequence = _lastSequence + 1;
            string slot = _lastSlot == "a" ? "b" : "a";
            string path = SlotPath(slot);

            byte[] payload = JsonSerializer.SerializeToUtf8Bytes(value, _options);
            string hash = Convert.ToHexString(SHA256.HashData(payload)).ToLowerInvariant();
            string header = "{\"format\":\"" + Format + "\",\"seq\":" + sequence
                + ",\"length\":" + payload.Length
                + ",\"sha256\":\"" + hash
                + "\",\"written_at\":\"" + FreezeJson.FormatTimestamp(_clock.UtcNow) + "\"}\n";
            byte[] headerBytes = Encoding.UTF8.GetBytes(header);

            using (var stream = new FileStream(path, FileMode.Create, FileAccess.Write, FileShare.Read, 4096, FileOptions.WriteThrough))
            {
                stream.Write(headerBytes);
                stream.Write(payload);
                stream.Flush(flushToDisk: true);
            }

            _lastSequence = sequence;
            _lastSlot = slot;
            LastWrittenPath = path;
            return sequence;
        }
    }

    /// <summary>
    /// Moves every slot file aside (<c>.corrupt-&lt;timestamp&gt;</c>) so an explicit reinitialisation keeps the evidence.
    /// Sequence numbers stay monotonic.
    /// </summary>
    public void QuarantineCorrupt()
    {
        lock (_gate)
        {
            string stamp = _clock.UtcNow.ToString("yyyyMMddTHHmmss", System.Globalization.CultureInfo.InvariantCulture);
            foreach (string slot in new[] { "a", "b" })
            {
                string path = SlotPath(slot);
                if (File.Exists(path))
                {
                    string target = path + ".corrupt-" + stamp;
                    int n = 1;
                    while (File.Exists(target))
                    {
                        target = path + ".corrupt-" + stamp + "-" + n++;
                    }

                    File.Move(path, target);
                }
            }

            _lastSlot = null;
        }
    }

    private void EnsureInitialised()
    {
        if (_initialised)
        {
            return;
        }

        SlotLoadResult<T> result = LoadCore();
        _initialised = true;
        _lastSequence = result.Sequence;
        _lastSlot = result.Slot;
    }

    private SlotLoadResult<T> LoadCore()
    {
        var problems = new List<string>();
        var valid = new List<(string Slot, long Sequence, T Value)>();
        bool anyFile = false;
        long highestSeen = 0;

        foreach (string slot in new[] { "a", "b" })
        {
            string path = SlotPath(slot);
            if (!File.Exists(path))
            {
                continue;
            }

            anyFile = true;
            (bool ok, long sequence, T? value, string? problem) = TryReadSlot(path);
            highestSeen = Math.Max(highestSeen, sequence);
            if (ok)
            {
                valid.Add((slot, sequence, value!));
            }
            else
            {
                problems.Add($"slot {slot}: {problem}");
            }
        }

        if (valid.Count == 0)
        {
            return new SlotLoadResult<T>
            {
                Status = anyFile ? SlotLoadStatus.Corrupt : SlotLoadStatus.Empty,
                Sequence = highestSeen,
                Problems = problems,
            };
        }

        var best = valid.OrderByDescending(v => v.Sequence).ThenBy(v => v.Slot, StringComparer.Ordinal).First();
        return new SlotLoadResult<T>
        {
            Status = SlotLoadStatus.Ok,
            Value = best.Value,
            Sequence = best.Sequence,
            Slot = best.Slot,
            RecoveredFromBackup = problems.Count > 0,
            Problems = problems,
        };
    }

    private (bool Ok, long Sequence, T? Value, string? Problem) TryReadSlot(string path)
    {
        byte[] bytes;
        try
        {
            var info = new FileInfo(path);
            if (info.Length > MaxFileBytes)
            {
                return (false, 0, null, "file is too large");
            }

            using var stream = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite);
            bytes = new byte[stream.Length];
            int read = 0;
            while (read < bytes.Length)
            {
                int n = stream.Read(bytes, read, bytes.Length - read);
                if (n <= 0)
                {
                    break;
                }

                read += n;
            }

            if (read != bytes.Length)
            {
                return (false, 0, null, "file could not be read completely");
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return (false, 0, null, $"unreadable ({ex.Message})");
        }

        int newline = Array.IndexOf(bytes, (byte)'\n');
        if (newline <= 0)
        {
            return (false, 0, null, "missing header");
        }

        long sequence;
        int length;
        string? sha;
        try
        {
            using JsonDocument header = JsonDocument.Parse(bytes.AsMemory(0, newline));
            JsonElement root = header.RootElement;
            if (root.ValueKind != JsonValueKind.Object
                || !root.TryGetProperty("format", out JsonElement format) || format.GetString() != Format
                || !root.TryGetProperty("seq", out JsonElement seq) || !seq.TryGetInt64(out sequence)
                || !root.TryGetProperty("length", out JsonElement len) || !len.TryGetInt32(out length)
                || !root.TryGetProperty("sha256", out JsonElement hash))
            {
                return (false, 0, null, "invalid header");
            }

            sha = hash.GetString();
        }
        catch (JsonException)
        {
            return (false, 0, null, "invalid header");
        }

        int payloadStart = newline + 1;
        int payloadLength = bytes.Length - payloadStart;
        if (payloadLength != length)
        {
            return (false, sequence, null, $"truncated or oversized payload ({payloadLength} bytes, expected {length})");
        }

        string actual = Convert.ToHexString(SHA256.HashData(bytes.AsSpan(payloadStart, payloadLength))).ToLowerInvariant();
        if (!string.Equals(actual, sha, StringComparison.OrdinalIgnoreCase))
        {
            return (false, sequence, null, "sha256 mismatch");
        }

        try
        {
            T? value = JsonSerializer.Deserialize<T>(bytes.AsSpan(payloadStart, payloadLength), _options);
            return value is null ? (false, sequence, null, "payload is null") : (true, sequence, value, null);
        }
        catch (JsonException ex)
        {
            return (false, sequence, null, $"payload does not match the schema ({ex.Message})");
        }
    }
}
