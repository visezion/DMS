using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Microsoft.Data.Sqlite;

namespace Dms.Gateway;

public enum QueueKind
{
    /// <summary>check-in / heartbeat: latest wins, only useful inside the server's replay window.</summary>
    Ephemeral,

    /// <summary>job-ack, job-result, compliance-report: must be delivered, in order.</summary>
    Durable,

    /// <summary>behavior-log: bulk telemetry, the oldest is dropped first when the queue is full.</summary>
    Bulk,
}

public sealed record QueuedRequest(
    long Seq,
    string RequestId,
    string DeviceId,
    QueueKind Kind,
    string Method,
    string PathAndQuery,
    Dictionary<string, string[]> Headers,
    byte[] Body,
    long ReceivedAtUnix,
    long? ExpiresAtUnix,
    int Attempts);

public sealed record CachedEnvelope(string DeviceId, string CommandId, long Sequence, DateTimeOffset ExpiresAt, string Json);

public sealed record QueueStats(int Pending, long PendingBytes, int Delivered, int Rejected, int Dropped, long? OldestPendingReceivedAt);

/// <summary>The durable state of the relay: the store-and-forward queue, the cache of signed command envelopes, small key/value items. SQLite, WAL, synchronous=FULL.</summary>
public sealed class RelayStore
{
    private readonly string _connectionString;

    public RelayStore(string databasePath)
    {
        string? dir = Path.GetDirectoryName(Path.GetFullPath(databasePath));
        if (!string.IsNullOrEmpty(dir))
        {
            Directory.CreateDirectory(dir);
        }

        _connectionString = new SqliteConnectionStringBuilder { DataSource = databasePath, Pooling = true }.ToString();
        Initialise();
    }

    private SqliteConnection Open()
    {
        var connection = new SqliteConnection(_connectionString);
        connection.Open();
        using SqliteCommand pragma = connection.CreateCommand();
        pragma.CommandText = "PRAGMA journal_mode=WAL; PRAGMA synchronous=FULL; PRAGMA busy_timeout=5000;";
        pragma.ExecuteNonQuery();
        return connection;
    }

    private void Initialise()
    {
        using SqliteConnection c = Open();
        Exec(c, """
            CREATE TABLE IF NOT EXISTS queue (
              seq INTEGER PRIMARY KEY AUTOINCREMENT,
              request_id TEXT NOT NULL UNIQUE,
              device_id TEXT NOT NULL,
              kind INTEGER NOT NULL,
              method TEXT NOT NULL,
              path_and_query TEXT NOT NULL,
              headers TEXT NOT NULL,
              body BLOB NOT NULL,
              received_at INTEGER NOT NULL,
              expires_at INTEGER NULL,
              attempts INTEGER NOT NULL DEFAULT 0,
              state TEXT NOT NULL DEFAULT 'pending',
              last_status INTEGER NULL,
              last_detail TEXT NULL,
              finished_at INTEGER NULL
            );
            CREATE INDEX IF NOT EXISTS ix_queue_state ON queue(state, seq);
            CREATE TABLE IF NOT EXISTS envelopes (
              device_id TEXT NOT NULL,
              command_id TEXT NOT NULL,
              sequence INTEGER NOT NULL,
              expires_at INTEGER NOT NULL,
              json TEXT NOT NULL,
              PRIMARY KEY (device_id, command_id)
            );
            CREATE TABLE IF NOT EXISTS kv (key TEXT PRIMARY KEY, value BLOB NOT NULL, updated_at INTEGER NOT NULL);
            """);
    }

    private static void Exec(SqliteConnection c, string sql, params (string, object?)[] args)
    {
        using SqliteCommand cmd = c.CreateCommand();
        cmd.CommandText = sql;
        foreach ((string name, object? value) in args)
        {
            cmd.Parameters.AddWithValue(name, value ?? DBNull.Value);
        }

        cmd.ExecuteNonQuery();
    }

    // ---- queue ----

    public static string RequestId(string deviceId, string nonce)
        => Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(deviceId.ToLowerInvariant() + "|" + nonce))).ToLowerInvariant();

    public enum EnqueueResult { Queued, Duplicate, Full }

    /// <summary>Stores a request. The same (device, nonce) is stored once (the agent may retry against the relay). A full queue refuses durable items; bulk items make room by dropping the oldest bulk item.</summary>
    public EnqueueResult Enqueue(QueuedRequest request, int maxItems, long maxBytes)
    {
        using SqliteConnection c = Open();
        using SqliteTransaction tx = c.BeginTransaction();

        if (request.Kind == QueueKind.Ephemeral)
        {
            // Latest wins: an older check-in of the same device is dead weight once a newer one exists.
            Exec(c, "UPDATE queue SET state='dropped', last_detail='superseded', finished_at=@now, body=x'' WHERE state='pending' AND kind=0 AND device_id=@d",
                ("@now", DateTimeOffset.UtcNow.ToUnixTimeSeconds()), ("@d", request.DeviceId));
        }

        (long count, long bytes) = PendingTotals(c);
        if (count >= maxItems || bytes + request.Body.Length > maxBytes)
        {
            if (request.Kind == QueueKind.Durable)
            {
                tx.Rollback();
                return EnqueueResult.Full;
            }

            if (request.Kind == QueueKind.Bulk)
            {
                Exec(c, "UPDATE queue SET state='dropped', last_detail='queue full', finished_at=@now, body=x'' WHERE seq IN (SELECT seq FROM queue WHERE state='pending' AND kind=2 ORDER BY seq LIMIT 50)",
                    ("@now", DateTimeOffset.UtcNow.ToUnixTimeSeconds()));
                (count, bytes) = PendingTotals(c);
                if (count >= maxItems || bytes + request.Body.Length > maxBytes)
                {
                    tx.Rollback();
                    return EnqueueResult.Full;
                }
            }
            else
            {
                tx.Rollback();
                return EnqueueResult.Full;
            }
        }

        using SqliteCommand cmd = c.CreateCommand();
        cmd.CommandText = """
            INSERT OR IGNORE INTO queue(request_id, device_id, kind, method, path_and_query, headers, body, received_at, expires_at)
            VALUES(@r, @d, @k, @m, @p, @h, @b, @t, @e)
            """;
        cmd.Parameters.AddWithValue("@r", request.RequestId);
        cmd.Parameters.AddWithValue("@d", request.DeviceId);
        cmd.Parameters.AddWithValue("@k", (int)request.Kind);
        cmd.Parameters.AddWithValue("@m", request.Method);
        cmd.Parameters.AddWithValue("@p", request.PathAndQuery);
        cmd.Parameters.AddWithValue("@h", JsonSerializer.Serialize(request.Headers));
        cmd.Parameters.AddWithValue("@b", request.Body);
        cmd.Parameters.AddWithValue("@t", request.ReceivedAtUnix);
        cmd.Parameters.AddWithValue("@e", request.ExpiresAtUnix is { } e ? e : DBNull.Value);
        int rows = cmd.ExecuteNonQuery();
        tx.Commit();
        return rows == 0 ? EnqueueResult.Duplicate : EnqueueResult.Queued;
    }

    private static (long Count, long Bytes) PendingTotals(SqliteConnection c)
    {
        using SqliteCommand cmd = c.CreateCommand();
        cmd.CommandText = "SELECT COUNT(*), COALESCE(SUM(LENGTH(body)),0) FROM queue WHERE state='pending'";
        using SqliteDataReader r = cmd.ExecuteReader();
        r.Read();
        return (r.GetInt64(0), r.GetInt64(1));
    }

    public int PendingForDevice(string deviceId)
    {
        using SqliteConnection c = Open();
        using SqliteCommand cmd = c.CreateCommand();
        cmd.CommandText = "SELECT COUNT(*) FROM queue WHERE state='pending' AND device_id=@d";
        cmd.Parameters.AddWithValue("@d", deviceId);
        return Convert.ToInt32(cmd.ExecuteScalar());
    }

    /// <summary>The oldest pending items in arrival order (the order the agent produced them).</summary>
    public List<QueuedRequest> PeekPending(int limit)
    {
        using SqliteConnection c = Open();
        using SqliteCommand cmd = c.CreateCommand();
        cmd.CommandText = "SELECT seq, request_id, device_id, kind, method, path_and_query, headers, body, received_at, expires_at, attempts FROM queue WHERE state='pending' ORDER BY seq LIMIT @n";
        cmd.Parameters.AddWithValue("@n", limit);
        var list = new List<QueuedRequest>();
        using SqliteDataReader r = cmd.ExecuteReader();
        while (r.Read())
        {
            list.Add(new QueuedRequest(
                r.GetInt64(0), r.GetString(1), r.GetString(2), (QueueKind)r.GetInt32(3), r.GetString(4), r.GetString(5),
                JsonSerializer.Deserialize<Dictionary<string, string[]>>(r.GetString(6)) ?? [],
                (byte[])r["body"], r.GetInt64(8), r.IsDBNull(9) ? null : r.GetInt64(9), r.GetInt32(10)));
        }

        return list;
    }

    public void MarkDelivered(long seq, int status) => Finish(seq, "delivered", status, null);

    public void MarkRejected(long seq, int status, string detail) => Finish(seq, "rejected", status, detail);

    public void MarkDropped(long seq, string detail) => Finish(seq, "dropped", null, detail);

    public void MarkAttempt(long seq, int? status, string? detail)
    {
        using SqliteConnection c = Open();
        Exec(c, "UPDATE queue SET attempts=attempts+1, last_status=@s, last_detail=@d WHERE seq=@q", ("@s", status), ("@d", detail), ("@q", seq));
    }

    private void Finish(long seq, string state, int? status, string? detail)
    {
        using SqliteConnection c = Open();
        // The body is not needed any more (and the disk is a branch box): delivered and dropped items lose it, rejected items keep it for the operator.
        string body = state == "rejected" ? "body" : "x''";
        Exec(c, $"UPDATE queue SET state=@st, last_status=@s, last_detail=@d, finished_at=@now, body={body} WHERE seq=@q",
            ("@st", state), ("@s", status), ("@d", detail), ("@now", DateTimeOffset.UtcNow.ToUnixTimeSeconds()), ("@q", seq));
    }

    public QueueStats Stats()
    {
        using SqliteConnection c = Open();
        using SqliteCommand cmd = c.CreateCommand();
        cmd.CommandText = """
            SELECT
              COALESCE(SUM(state='pending'),0), COALESCE(SUM(CASE WHEN state='pending' THEN LENGTH(body) ELSE 0 END),0),
              COALESCE(SUM(state='delivered'),0), COALESCE(SUM(state='rejected'),0), COALESCE(SUM(state='dropped'),0),
              MIN(CASE WHEN state='pending' THEN received_at END)
            FROM queue
            """;
        using SqliteDataReader r = cmd.ExecuteReader();
        r.Read();
        return new QueueStats(r.GetInt32(0), r.GetInt64(1), r.GetInt32(2), r.GetInt32(3), r.GetInt32(4), r.IsDBNull(5) ? null : r.GetInt64(5));
    }

    /// <summary>Removes finished items older than the retention and returns how many were removed.</summary>
    public int PurgeFinished(DateTimeOffset olderThan)
    {
        using SqliteConnection c = Open();
        using SqliteCommand cmd = c.CreateCommand();
        cmd.CommandText = "DELETE FROM queue WHERE state<>'pending' AND finished_at < @t";
        cmd.Parameters.AddWithValue("@t", olderThan.ToUnixTimeSeconds());
        return cmd.ExecuteNonQuery();
    }

    public List<(long Seq, string DeviceId, string Method, string Path, string State, int? Status, string? Detail)> Recent(int limit)
    {
        using SqliteConnection c = Open();
        using SqliteCommand cmd = c.CreateCommand();
        cmd.CommandText = "SELECT seq, device_id, method, path_and_query, state, last_status, last_detail FROM queue ORDER BY seq DESC LIMIT @n";
        cmd.Parameters.AddWithValue("@n", limit);
        var list = new List<(long, string, string, string, string, int?, string?)>();
        using SqliteDataReader r = cmd.ExecuteReader();
        while (r.Read())
        {
            list.Add((r.GetInt64(0), r.GetString(1), r.GetString(2), r.GetString(3), r.GetString(4), r.IsDBNull(5) ? null : r.GetInt32(5), r.IsDBNull(6) ? null : r.GetString(6)));
        }

        return list;
    }

    // ---- envelope cache ----

    /// <summary>Remembers signed envelopes from a genuine upstream check-in answer. The JSON is stored exactly as the server sent it (never re-encoded), so the agent verifies the same bytes' content.</summary>
    public void CacheEnvelopes(IEnumerable<CachedEnvelope> envelopes)
    {
        using SqliteConnection c = Open();
        using SqliteTransaction tx = c.BeginTransaction();
        foreach (CachedEnvelope e in envelopes)
        {
            Exec(c, "INSERT OR REPLACE INTO envelopes(device_id, command_id, sequence, expires_at, json) VALUES(@d,@c,@s,@e,@j)",
                ("@d", e.DeviceId), ("@c", e.CommandId), ("@s", e.Sequence), ("@e", e.ExpiresAt.ToUnixTimeSeconds()), ("@j", e.Json));
        }

        tx.Commit();
    }

    public void ForgetEnvelope(string deviceId, string commandId)
    {
        using SqliteConnection c = Open();
        Exec(c, "DELETE FROM envelopes WHERE device_id=@d AND command_id=@c", ("@d", deviceId), ("@c", commandId));
    }

    /// <summary>Envelopes that have not expired (plus the agent's own grace is NOT added: the relay is stricter), in sequence order.</summary>
    public List<CachedEnvelope> LiveEnvelopes(string deviceId, DateTimeOffset now)
    {
        using SqliteConnection c = Open();
        Exec(c, "DELETE FROM envelopes WHERE expires_at < @n", ("@n", now.ToUnixTimeSeconds()));
        using SqliteCommand cmd = c.CreateCommand();
        cmd.CommandText = "SELECT device_id, command_id, sequence, expires_at, json FROM envelopes WHERE device_id=@d ORDER BY sequence";
        cmd.Parameters.AddWithValue("@d", deviceId);
        var list = new List<CachedEnvelope>();
        using SqliteDataReader r = cmd.ExecuteReader();
        while (r.Read())
        {
            list.Add(new CachedEnvelope(r.GetString(0), r.GetString(1), r.GetInt64(2), DateTimeOffset.FromUnixTimeSeconds(r.GetInt64(3)), r.GetString(4)));
        }

        return list;
    }

    public int EnvelopeCount()
    {
        using SqliteConnection c = Open();
        using SqliteCommand cmd = c.CreateCommand();
        cmd.CommandText = "SELECT COUNT(*) FROM envelopes";
        return Convert.ToInt32(cmd.ExecuteScalar());
    }

    // ---- key/value ----

    public void SetValue(string key, byte[] value)
    {
        using SqliteConnection c = Open();
        Exec(c, "INSERT OR REPLACE INTO kv(key, value, updated_at) VALUES(@k,@v,@t)", ("@k", key), ("@v", value), ("@t", DateTimeOffset.UtcNow.ToUnixTimeSeconds()));
    }

    public byte[]? GetValue(string key)
    {
        using SqliteConnection c = Open();
        using SqliteCommand cmd = c.CreateCommand();
        cmd.CommandText = "SELECT value FROM kv WHERE key=@k";
        cmd.Parameters.AddWithValue("@k", key);
        return cmd.ExecuteScalar() as byte[];
    }
}
