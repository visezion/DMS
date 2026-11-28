using System.Security.Cryptography;
using System.Text.Json;
using System.Text.Json.Serialization;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Persistence;

namespace Dms.Freeze.Core.Security;

/// <summary>Metadata stored next to the DPAPI protected recovery secret.</summary>
public sealed class RecoverySecretMeta
{
    [JsonPropertyName("key_id")] public string KeyId { get; set; } = string.Empty;

    [JsonPropertyName("created_at")] public DateTimeOffset CreatedAt { get; set; }

    [JsonPropertyName("acknowledged_at")] public DateTimeOffset? AcknowledgedAt { get; set; }
}

/// <summary>
/// The per-installation 32 byte recovery secret. It is generated at first start, protected with DPAPI (LocalMachine) through
/// <see cref="ISecretProtector"/>, stored in the secrets directory (ACL SYSTEM + Administrators) and delivered ONCE to the server
/// through the protection report until the server acknowledges the key id. It is never logged.
/// </summary>
public sealed class RecoverySecretStore
{
    private readonly string _keyPath;
    private readonly string _metaPath;
    private readonly ISecretProtector _protector;
    private readonly IFileSecurity _fileSecurity;
    private readonly IClock _clock;
    private readonly object _gate = new();

    private byte[]? _secret;
    private RecoverySecretMeta? _meta;

    public RecoverySecretStore(string secretsDirectory, ISecretProtector protector, IFileSecurity fileSecurity, IClock clock)
    {
        Directory.CreateDirectory(secretsDirectory);
        _keyPath = Path.Combine(secretsDirectory, "recovery.key");
        _metaPath = Path.Combine(secretsDirectory, "recovery.meta.json");
        _protector = protector;
        _fileSecurity = fileSecurity;
        _clock = clock;
    }

    /// <summary>True when the secret had to be generated again because the stored one was unusable.</summary>
    public bool WasRegenerated { get; private set; }

    /// <summary>Creates the secret when it does not exist yet (or cannot be unprotected). Idempotent.</summary>
    public void EnsureCreated()
    {
        lock (_gate)
        {
            if (_secret is not null)
            {
                return;
            }

            if (File.Exists(_keyPath) && TryLoad())
            {
                return;
            }

            bool hadFile = File.Exists(_keyPath);
            byte[] secret = RandomNumberGenerator.GetBytes(RecoveryCodes.SecretSize);
            var meta = new RecoverySecretMeta { KeyId = Guid.NewGuid().ToString(), CreatedAt = _clock.UtcNow };

            WriteAtomic(_keyPath, _protector.Protect(secret));
            WriteAtomic(_metaPath, JsonSerializer.SerializeToUtf8Bytes(meta, FreezeJson.Indented));
            _fileSecurity.RestrictToSystemAndAdministrators(_keyPath, isDirectory: false);
            _fileSecurity.RestrictToSystemAndAdministrators(_metaPath, isDirectory: false);

            _secret = secret;
            _meta = meta;
            WasRegenerated = hadFile;
        }
    }

    public string KeyId
    {
        get
        {
            EnsureCreated();
            return _meta!.KeyId;
        }
    }

    public bool IsAcknowledged
    {
        get
        {
            EnsureCreated();
            return _meta!.AcknowledgedAt is not null;
        }
    }

    /// <summary>A copy of the secret for HMAC computation. Callers must not log or persist it.</summary>
    public byte[] GetSecret()
    {
        EnsureCreated();
        return (byte[])_secret!.Clone();
    }

    /// <summary>The <c>recovery_key</c> report object while unacknowledged; <c>null</c> once acknowledged.</summary>
    public RecoveryKeyReport? GetDelivery()
    {
        EnsureCreated();
        if (_meta!.AcknowledgedAt is not null)
        {
            return null;
        }

        return new RecoveryKeyReport { KeyId = _meta.KeyId, SecretB64 = Convert.ToBase64String(_secret!) };
    }

    /// <summary>Marks the key as delivered. Returns false when <paramref name="keyId"/> is not the current key.</summary>
    public bool Acknowledge(string keyId)
    {
        lock (_gate)
        {
            EnsureCreated();
            if (!string.Equals(_meta!.KeyId, keyId, StringComparison.OrdinalIgnoreCase))
            {
                return false;
            }

            if (_meta.AcknowledgedAt is null)
            {
                _meta.AcknowledgedAt = _clock.UtcNow;
                WriteAtomic(_metaPath, JsonSerializer.SerializeToUtf8Bytes(_meta, FreezeJson.Indented));
            }

            return true;
        }
    }

    private bool TryLoad()
    {
        try
        {
            byte[] secret = _protector.Unprotect(File.ReadAllBytes(_keyPath));
            if (secret.Length != RecoveryCodes.SecretSize)
            {
                return false;
            }

            RecoverySecretMeta? meta = null;
            if (File.Exists(_metaPath))
            {
                meta = JsonSerializer.Deserialize<RecoverySecretMeta>(File.ReadAllBytes(_metaPath), FreezeJson.Options);
            }

            if (meta is null || string.IsNullOrWhiteSpace(meta.KeyId))
            {
                return false;
            }

            _secret = secret;
            _meta = meta;
            return true;
        }
        catch (Exception ex) when (ex is CryptographicException or IOException or UnauthorizedAccessException or JsonException)
        {
            return false;
        }
    }

    private static void WriteAtomic(string path, byte[] content)
    {
        string temp = path + ".tmp";
        using (var stream = new FileStream(temp, FileMode.Create, FileAccess.Write, FileShare.None, 4096, FileOptions.WriteThrough))
        {
            stream.Write(content);
            stream.Flush(flushToDisk: true);
        }

        File.Move(temp, path, overwrite: true);
    }
}

/// <summary>One outstanding challenge.</summary>
public sealed class RecoveryChallenge
{
    [JsonPropertyName("digits")] public string Digits { get; set; } = string.Empty;

    [JsonPropertyName("purpose")] public string Purpose { get; set; } = string.Empty;

    [JsonPropertyName("issued_at")] public DateTimeOffset IssuedAt { get; set; }

    [JsonPropertyName("expires_at")] public DateTimeOffset ExpiresAt { get; set; }

    [JsonPropertyName("used_at")] public DateTimeOffset? UsedAt { get; set; }
}

/// <summary>Persisted recovery state: outstanding challenges and the lockout counter.</summary>
public sealed class RecoveryState
{
    [JsonPropertyName("challenges")] public List<RecoveryChallenge> Challenges { get; set; } = new();

    [JsonPropertyName("lockout")] public LockoutState Lockout { get; set; } = new();
}

/// <summary>A challenge shown to the local administrator.</summary>
public sealed record IssuedChallenge(string Challenge, string Digits, string Purpose, DateTimeOffset ExpiresAt);

/// <summary>A successfully redeemed code.</summary>
public sealed record RedeemedCode(string Purpose, string ChallengeDigits);

/// <summary>
/// Issues and redeems offline recovery codes. Challenges expire after 24 hours and are single use; five failed attempts lock
/// redemption for 15 minutes. All state is persisted (crash safe, in the exclusion protected secrets directory) so a reboot
/// cannot reset the lockout or revive a used challenge.
/// </summary>
public sealed class RecoveryService
{
    public static readonly TimeSpan ChallengeLifetime = TimeSpan.FromHours(24);
    public const int MaxOutstandingChallenges = 10;

    private readonly SlotFileStore<RecoveryState> _store;
    private readonly RecoverySecretStore _secrets;
    private readonly IClock _clock;
    private readonly Action<string, EventSeverity, IReadOnlyDictionary<string, object?>>? _audit;
    private readonly object _gate = new();
    private RecoveryState _state;

    public RecoveryService(
        SlotFileStore<RecoveryState> store,
        RecoverySecretStore secrets,
        IClock clock,
        Action<string, EventSeverity, IReadOnlyDictionary<string, object?>>? audit = null)
    {
        _store = store;
        _secrets = secrets;
        _clock = clock;
        _audit = audit;

        SlotLoadResult<RecoveryState> loaded = store.Load();
        // A damaged recovery state must not lock the machine out of recovery: start clean (challenges are short lived anyway),
        // but keep the evidence and audit it.
        if (loaded.Status == SlotLoadStatus.Corrupt)
        {
            store.QuarantineCorrupt();
            _audit?.Invoke("recovery_state_reset", EventSeverity.Warning,
                new Dictionary<string, object?> { ["problems"] = loaded.Problems.ToArray() });
        }

        _state = loaded.Value ?? new RecoveryState();
    }

    /// <summary>Issues a challenge bound to <paramref name="purpose"/>.</summary>
    public IssuedChallenge IssueChallenge(string purpose)
    {
        if (!RecoveryPurposes.IsValid(purpose))
        {
            throw new FreezeException(ErrorCodes.InvalidRequest,
                $"Unknown recovery purpose '{purpose}'. Use {string.Join(", ", RecoveryPurposes.All)}.");
        }

        lock (_gate)
        {
            DateTimeOffset now = _clock.UtcNow;
            Prune(now);

            string digits;
            do
            {
                digits = RecoveryCodes.GenerateChallengeDigits();
            }
            while (_state.Challenges.Any(c => c.Digits == digits));

            while (_state.Challenges.Count >= MaxOutstandingChallenges)
            {
                _state.Challenges.RemoveAt(0);
            }

            var challenge = new RecoveryChallenge
            {
                Digits = digits,
                Purpose = purpose,
                IssuedAt = now,
                ExpiresAt = now + ChallengeLifetime,
            };
            _state.Challenges.Add(challenge);
            Save();

            Audit("recovery_challenge_issued", EventSeverity.Info, new Dictionary<string, object?>
            {
                ["purpose"] = purpose,
                ["expires_at"] = FreezeJson.FormatTimestamp(challenge.ExpiresAt),
            });
            return new IssuedChallenge(RecoveryCodes.FormatChallenge(digits), digits, purpose, challenge.ExpiresAt);
        }
    }

    /// <summary>Verifies the 10 digit response for a challenge. Single use; throws <c>recovery_code_invalid</c> / <c>recovery_locked_out</c>.</summary>
    public RedeemedCode Redeem(string challenge, string code)
    {
        lock (_gate)
        {
            DateTimeOffset now = _clock.UtcNow;

            if (_state.Lockout.IsLockedOut(now, out TimeSpan remaining))
            {
                Audit("recovery_attempt_blocked", EventSeverity.Warning, new Dictionary<string, object?>
                {
                    ["retry_after_seconds"] = (int)Math.Ceiling(remaining.TotalSeconds),
                });
                throw new FreezeException(ErrorCodes.RecoveryLockedOut,
                    $"Recovery is locked after too many failed attempts. Try again in {(int)Math.Ceiling(remaining.TotalMinutes)} minute(s).",
                    new Dictionary<string, object?> { ["retry_after_seconds"] = (int)Math.Ceiling(remaining.TotalSeconds) });
            }

            Prune(now);

            bool shapeOk = RecoveryCodes.TryNormalizeDigits(challenge, RecoveryCodes.ChallengeDigits, out string digits)
                & RecoveryCodes.TryNormalizeDigits(code, RecoveryCodes.ResponseDigits, out string response);
            RecoveryChallenge? match = shapeOk
                ? _state.Challenges.FirstOrDefault(c => c.UsedAt is null && c.ExpiresAt > now && c.Digits == digits)
                : null;

            bool correct = false;
            if (match is not null)
            {
                string expected = RecoveryCodes.ComputeResponse(_secrets.GetSecret(), match.Digits, match.Purpose);
                correct = CryptographicOperations.FixedTimeEquals(
                    System.Text.Encoding.ASCII.GetBytes(expected), System.Text.Encoding.ASCII.GetBytes(response));
            }

            if (!correct)
            {
                bool lockedNow = _state.Lockout.RegisterFailure(now);
                Save();
                Audit("recovery_failed", EventSeverity.Warning, new Dictionary<string, object?>
                {
                    ["failures"] = _state.Lockout.Failures,
                    ["locked_out"] = lockedNow,
                });
                if (lockedNow)
                {
                    Audit("recovery_locked_out", EventSeverity.Critical, new Dictionary<string, object?>
                    {
                        ["until"] = FreezeJson.FormatTimestamp(_state.Lockout.LockedUntil!.Value),
                    });
                }

                throw new FreezeException(ErrorCodes.RecoveryCodeInvalid,
                    lockedNow
                        ? "The recovery code is not valid. Recovery is now locked for 15 minutes."
                        : "The recovery code is not valid or the challenge has expired or was already used.");
            }

            match!.UsedAt = now;
            _state.Lockout.Reset();
            Save();
            Audit("recovery_redeemed", EventSeverity.Warning, new Dictionary<string, object?> { ["purpose"] = match.Purpose });
            return new RedeemedCode(match.Purpose, match.Digits);
        }
    }

    /// <summary>
    /// The purpose bound to an outstanding challenge, without consuming it or counting an attempt. Lets the engine check that the
    /// effect is possible BEFORE the single use code is spent. <c>null</c> when the challenge is unknown, used or expired.
    /// </summary>
    public string? PeekPurpose(string challenge)
    {
        if (!RecoveryCodes.TryNormalizeDigits(challenge, RecoveryCodes.ChallengeDigits, out string digits))
        {
            return null;
        }

        lock (_gate)
        {
            DateTimeOffset now = _clock.UtcNow;
            return _state.Challenges.FirstOrDefault(c => c.UsedAt is null && c.ExpiresAt > now && c.Digits == digits)?.Purpose;
        }
    }

    /// <summary>Seconds until recovery is available again; 0 when not locked out.</summary>
    public int LockoutRemainingSeconds()
    {
        lock (_gate)
        {
            return _state.Lockout.IsLockedOut(_clock.UtcNow, out TimeSpan remaining) ? (int)Math.Ceiling(remaining.TotalSeconds) : 0;
        }
    }

    private void Prune(DateTimeOffset now)
    {
        _state.Challenges.RemoveAll(c => c.ExpiresAt <= now || (c.UsedAt is not null && now - c.UsedAt.Value > TimeSpan.FromDays(7)));
    }

    private void Save() => _store.Write(_state);

    private void Audit(string type, EventSeverity severity, IReadOnlyDictionary<string, object?> details) =>
        _audit?.Invoke(type, severity, details);
}
