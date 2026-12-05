using System.Collections.Concurrent;
using System.Security.Cryptography;

namespace Dms.Gateway;

public enum CacheFillOutcome { Stored, HashMismatch, TooLarge }

/// <summary>
/// Content-addressed file cache (key = SHA-256 of the bytes). An object is stored only after its hash was verified against the key, so a hit is
/// always exactly the bytes the key names. The agent verifies the hash again (and the package signature); the cache is an optimisation, not a trust anchor.
/// Eviction is LRU by last access, to a total size limit.
/// </summary>
public sealed class ContentCache
{
    private readonly string _root;
    private readonly long _maxBytes;
    private readonly long _maxObjectBytes;
    private readonly object _gate = new();
    private readonly Dictionary<string, (long Size, DateTime LastAccessUtc)> _index = new(StringComparer.Ordinal);
    private readonly ConcurrentDictionary<string, SemaphoreSlim> _fillLocks = new(StringComparer.Ordinal);
    private readonly Func<DateTime> _clock;
    private long _total;

    public ContentCache(string root, long maxBytes, long maxObjectBytes, Func<DateTime>? clock = null)
    {
        _root = root;
        _maxBytes = maxBytes;
        _maxObjectBytes = maxObjectBytes;
        _clock = clock ?? (() => DateTime.UtcNow);
        Directory.CreateDirectory(root);
        Rescan();
    }

    public long TotalBytes
    {
        get
        {
            lock (_gate)
            {
                return _total;
            }
        }
    }

    public int Count
    {
        get
        {
            lock (_gate)
            {
                return _index.Count;
            }
        }
    }

    public long Hits { get; private set; }

    public long Misses { get; private set; }

    public static bool IsValidSha256(string? value) => value is { Length: 64 } && value.All(Uri.IsHexDigit);

    private string PathFor(string sha256) => Path.Combine(_root, sha256[..2], sha256);

    private void Rescan()
    {
        foreach (string file in Directory.EnumerateFiles(_root, "*", SearchOption.AllDirectories))
        {
            string name = Path.GetFileName(file);
            if (name.StartsWith(".tmp-", StringComparison.Ordinal))
            {
                File.Delete(file); // an interrupted fill
                continue;
            }

            if (IsValidSha256(name))
            {
                var info = new FileInfo(file);
                _index[name] = (info.Length, info.LastWriteTimeUtc);
                _total += info.Length;
            }
        }
    }

    public bool Contains(string sha256)
    {
        lock (_gate)
        {
            return _index.ContainsKey(sha256);
        }
    }

    /// <summary>Opens a cached object for reading and marks it as recently used. <c>null</c> on a miss.</summary>
    public FileStream? TryOpen(string sha256)
    {
        sha256 = sha256.ToLowerInvariant();
        lock (_gate)
        {
            if (!_index.TryGetValue(sha256, out var entry))
            {
                Misses++;
                return null;
            }

            try
            {
                var stream = new FileStream(PathFor(sha256), FileMode.Open, FileAccess.Read, FileShare.Read | FileShare.Delete);
                DateTime now = _clock();
                _index[sha256] = (entry.Size, now);
                try
                {
                    File.SetLastWriteTimeUtc(PathFor(sha256), now);
                }
                catch (IOException)
                {
                    // the in-memory order is what counts within a run
                }

                Hits++;
                return stream;
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                _total -= entry.Size;
                _index.Remove(sha256);
                Misses++;
                return null;
            }
        }
    }

    /// <summary>Serialises fills of the same object (many agents of a branch ask for the same package at once: one pull-through).</summary>
    public async Task<IDisposable> LockForFillAsync(string sha256, CancellationToken ct)
    {
        SemaphoreSlim gate = _fillLocks.GetOrAdd(sha256.ToLowerInvariant(), _ => new SemaphoreSlim(1, 1));
        await gate.WaitAsync(ct);
        return new Releaser(gate);
    }

    private sealed class Releaser(SemaphoreSlim gate) : IDisposable
    {
        public void Dispose() => gate.Release();
    }

    /// <summary>Stores the stream under <paramref name="expectedSha256"/> if (and only if) its SHA-256 equals it.</summary>
    public async Task<CacheFillOutcome> FillAsync(string expectedSha256, Stream source, CancellationToken ct)
    {
        expectedSha256 = expectedSha256.ToLowerInvariant();
        string finalPath = PathFor(expectedSha256);
        Directory.CreateDirectory(Path.GetDirectoryName(finalPath)!);
        string temp = Path.Combine(Path.GetDirectoryName(finalPath)!, ".tmp-" + Guid.NewGuid().ToString("N"));
        long size = 0;
        try
        {
            using IncrementalHash hash = IncrementalHash.CreateHash(HashAlgorithmName.SHA256);
            await using (var file = new FileStream(temp, FileMode.CreateNew, FileAccess.Write, FileShare.None))
            {
                byte[] buffer = new byte[81920];
                int read;
                while ((read = await source.ReadAsync(buffer, ct)) > 0)
                {
                    size += read;
                    if (size > _maxObjectBytes)
                    {
                        return CacheFillOutcome.TooLarge;
                    }

                    hash.AppendData(buffer, 0, read);
                    await file.WriteAsync(buffer.AsMemory(0, read), ct);
                }

                await file.FlushAsync(ct);
            }

            string actual = Convert.ToHexString(hash.GetHashAndReset()).ToLowerInvariant();
            if (!string.Equals(actual, expectedSha256, StringComparison.Ordinal))
            {
                return CacheFillOutcome.HashMismatch;
            }

            lock (_gate)
            {
                if (_index.TryGetValue(expectedSha256, out var old))
                {
                    _total -= old.Size;
                }

                File.Move(temp, finalPath, overwrite: true);
                _index[expectedSha256] = (size, _clock());
                _total += size;
                EvictLocked(keep: expectedSha256);
            }

            return CacheFillOutcome.Stored;
        }
        finally
        {
            if (File.Exists(temp))
            {
                File.Delete(temp);
            }
        }
    }

    private void EvictLocked(string keep)
    {
        while (_total > _maxBytes)
        {
            string? victim = _index.Where(p => p.Key != keep).OrderBy(p => p.Value.LastAccessUtc).Select(p => p.Key).FirstOrDefault();
            if (victim is null)
            {
                return;
            }

            _total -= _index[victim].Size;
            _index.Remove(victim);
            try
            {
                File.Delete(PathFor(victim));
            }
            catch (IOException)
            {
                // still open by a reader: it disappears when the reader closes on platforms that allow delete; otherwise the next rescan sees it again
            }
        }
    }
}
