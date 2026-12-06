using System.Security.Cryptography;
using System.Text.Json.Serialization;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Persistence;

namespace Dms.Freeze.Core.Security;

/// <summary>Persisted local console password record.</summary>
public sealed class LocalAuthRecord
{
    [JsonPropertyName("password_hash")] public string? PasswordHash { get; set; }

    [JsonPropertyName("set_at")] public DateTimeOffset? SetAt { get; set; }

    [JsonPropertyName("lockout")] public LockoutState Lockout { get; set; } = new();
}

/// <summary>
/// The local console password and console unlock sessions. Interactive administrators must present the password when one is
/// configured (or a session obtained by redeeming an <c>unlock_console_60m</c> recovery code); callers running as SYSTEM are
/// trusted by identity and never come through here. Failed passwords are counted and lock the console for 15 minutes after
/// five failures. The record is crash safe and survives restores (it lives in the exclusion protected secrets directory).
/// </summary>
public sealed class LocalAuthService
{
    public static readonly TimeSpan ConsoleSessionLifetime = TimeSpan.FromMinutes(60);
    private const int MaxSessions = 8;

    private readonly SlotFileStore<LocalAuthRecord> _store;
    private readonly IClock _clock;
    private readonly Action<string, EventSeverity, IReadOnlyDictionary<string, object?>>? _audit;
    private readonly object _gate = new();
    private readonly Dictionary<string, DateTimeOffset> _sessions = new(StringComparer.Ordinal);
    private LocalAuthRecord _record;

    public LocalAuthService(
        SlotFileStore<LocalAuthRecord> store,
        IClock clock,
        Action<string, EventSeverity, IReadOnlyDictionary<string, object?>>? audit = null)
    {
        _store = store;
        _clock = clock;
        _audit = audit;

        SlotLoadResult<LocalAuthRecord> loaded = store.Load();
        if (loaded.Status == SlotLoadStatus.Corrupt)
        {
            // Fail closed would lock the owner out of their own machine; the engine reports it loudly instead.
            _audit?.Invoke("local_auth_state_corrupt", EventSeverity.Critical,
                new Dictionary<string, object?> { ["problems"] = loaded.Problems.ToArray() });
            store.QuarantineCorrupt();
        }

        _record = loaded.Value ?? new LocalAuthRecord();
    }

    public bool IsPasswordConfigured
    {
        get
        {
            lock (_gate)
            {
                return !string.IsNullOrEmpty(_record.PasswordHash);
            }
        }
    }

    /// <summary>Sets (or replaces) the password hash after validating format and iteration count.</summary>
    public void SetPasswordHash(string passwordHash)
    {
        if (!LocalPasswordHasher.IsValidHash(passwordHash, out string? error))
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, error ?? "invalid password hash");
        }

        lock (_gate)
        {
            _record.PasswordHash = passwordHash;
            _record.SetAt = _clock.UtcNow;
            _record.Lockout.Reset();
            _store.Write(_record);
            _audit?.Invoke("local_password_set", EventSeverity.Info, new Dictionary<string, object?>());
        }
    }

    /// <summary>
    /// Authorises an interactive administrator for a privileged operation. Succeeds when no password is configured, when a valid
    /// console session token is presented, or when the password matches. Throws <c>unauthorized</c> otherwise.
    /// </summary>
    public void Authorize(string? password, string? sessionToken)
    {
        lock (_gate)
        {
            DateTimeOffset now = _clock.UtcNow;
            PruneSessions(now);

            if (string.IsNullOrEmpty(_record.PasswordHash))
            {
                return;
            }

            if (!string.IsNullOrEmpty(sessionToken) && _sessions.TryGetValue(HashToken(sessionToken), out DateTimeOffset expires) && expires > now)
            {
                return;
            }

            if (string.IsNullOrEmpty(password))
            {
                throw new FreezeException(ErrorCodes.Unauthorized,
                    "The local console password is required for this operation.",
                    new Dictionary<string, object?> { ["password_required"] = true });
            }

            if (_record.Lockout.IsLockedOut(now, out TimeSpan remaining))
            {
                throw new FreezeException(ErrorCodes.Unauthorized,
                    $"Too many failed password attempts. Try again in {(int)Math.Ceiling(remaining.TotalMinutes)} minute(s).",
                    new Dictionary<string, object?>
                    {
                        ["locked_out"] = true,
                        ["retry_after_seconds"] = (int)Math.Ceiling(remaining.TotalSeconds),
                    });
            }

            if (LocalPasswordHasher.Verify(password, _record.PasswordHash))
            {
                if (_record.Lockout.Failures != 0)
                {
                    _record.Lockout.Reset();
                    _store.Write(_record);
                }

                return;
            }

            bool lockedNow = _record.Lockout.RegisterFailure(now);
            _store.Write(_record);
            _audit?.Invoke("auth_failed", lockedNow ? EventSeverity.Critical : EventSeverity.Warning, new Dictionary<string, object?>
            {
                ["method"] = "password",
                ["failures"] = _record.Lockout.Failures,
                ["locked_out"] = lockedNow,
            });
            throw new FreezeException(ErrorCodes.Unauthorized,
                lockedNow ? "Incorrect password. The console is locked for 15 minutes." : "Incorrect password.",
                new Dictionary<string, object?> { ["password_required"] = true, ["locked_out"] = lockedNow });
        }
    }

    /// <summary>Creates a console session (granted by redeeming an <c>unlock_console_60m</c> code) and returns its secret token.</summary>
    public (string Token, DateTimeOffset ExpiresAt) CreateConsoleSession()
    {
        lock (_gate)
        {
            DateTimeOffset now = _clock.UtcNow;
            PruneSessions(now);
            while (_sessions.Count >= MaxSessions)
            {
                string oldest = _sessions.OrderBy(s => s.Value).First().Key;
                _sessions.Remove(oldest);
            }

            string token = Convert.ToBase64String(RandomNumberGenerator.GetBytes(32)).TrimEnd('=').Replace('+', '-').Replace('/', '_');
            DateTimeOffset expires = now + ConsoleSessionLifetime;
            _sessions[HashToken(token)] = expires;
            return (token, expires);
        }
    }

    private void PruneSessions(DateTimeOffset now)
    {
        foreach (string key in _sessions.Where(s => s.Value <= now).Select(s => s.Key).ToList())
        {
            _sessions.Remove(key);
        }
    }

    private static string HashToken(string token) =>
        Convert.ToHexString(SHA256.HashData(System.Text.Encoding.UTF8.GetBytes(token)));
}
