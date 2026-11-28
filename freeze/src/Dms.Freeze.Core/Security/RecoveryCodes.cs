using System.Buffers.Binary;
using System.Security.Cryptography;
using System.Text;

namespace Dms.Freeze.Core.Security;

/// <summary>Recovery purposes (contract section 7). They are part of the HMAC input, so the strings are wire values.</summary>
public static class RecoveryPurposes
{
    public const string ThawNextRestart = "thaw_next_restart";
    public const string UnlockConsole60m = "unlock_console_60m";
    public const string EmergencyRecovery = "emergency_recovery";

    public static readonly IReadOnlyList<string> All = [ThawNextRestart, UnlockConsole60m, EmergencyRecovery];

    public static bool IsValid(string? purpose) => purpose is not null && All.Contains(purpose, StringComparer.Ordinal);
}

/// <summary>
/// The offline one-time recovery code algorithm (contract section 7): the engine shows 9 random digits bound to a purpose and
/// the response is the first 8 bytes of <c>HMAC-SHA256(secret, "dmsfz-recovery-v1|" + digits + "|" + purpose)</c> read as an unsigned
/// big-endian 64-bit integer, modulo 10^10, left padded with zeros to 10 digits. The server computes the same value from its
/// copy of the secret. Test vector: secret 0x00..0x1F, challenge 123456789, purpose thaw_next_restart gives 2687275063.
/// </summary>
public static class RecoveryCodes
{
    public const int ChallengeDigits = 9;
    public const int ResponseDigits = 10;
    public const int SecretSize = 32;
    public const string DomainPrefix = "dmsfz-recovery-v1";

    private const ulong Modulus = 10_000_000_000UL;

    public static string ComputeResponse(byte[] secret, string challengeDigits, string purpose)
    {
        byte[] message = Encoding.UTF8.GetBytes($"{DomainPrefix}|{challengeDigits}|{purpose}");
        byte[] mac = HMACSHA256.HashData(secret, message);
        ulong value = BinaryPrimitives.ReadUInt64BigEndian(mac.AsSpan(0, 8));
        return (value % Modulus).ToString("D10", System.Globalization.CultureInfo.InvariantCulture);
    }

    /// <summary>9 uniformly random digits.</summary>
    public static string GenerateChallengeDigits() =>
        RandomNumberGenerator.GetInt32(0, 1_000_000_000).ToString("D9", System.Globalization.CultureInfo.InvariantCulture);

    /// <summary>Formats 9 digits for display: <c>123-456-789</c>.</summary>
    public static string FormatChallenge(string digits) =>
        digits.Length == ChallengeDigits ? $"{digits[..3]}-{digits[3..6]}-{digits[6..]}" : digits;

    /// <summary>Strips dashes and spaces; returns false unless exactly <paramref name="count"/> digits remain.</summary>
    public static bool TryNormalizeDigits(string? input, int count, out string digits)
    {
        digits = string.Empty;
        if (string.IsNullOrWhiteSpace(input))
        {
            return false;
        }

        string cleaned = new(input.Where(c => c is not ('-' or ' ')).ToArray());
        if (cleaned.Length != count || !cleaned.All(char.IsAsciiDigit))
        {
            return false;
        }

        digits = cleaned;
        return true;
    }
}

/// <summary>Failed-attempt counter with a lockout window (5 failures, 15 minutes), persisted by its owner.</summary>
public sealed class LockoutState
{
    public const int MaxFailures = 5;
    public static readonly TimeSpan LockoutDuration = TimeSpan.FromMinutes(15);

    public int Failures { get; set; }

    public DateTimeOffset? LockedUntil { get; set; }

    /// <summary>True while locked out; also clears an expired lockout.</summary>
    public bool IsLockedOut(DateTimeOffset now, out TimeSpan remaining)
    {
        if (LockedUntil is { } until)
        {
            if (until > now)
            {
                remaining = until - now;
                return true;
            }

            LockedUntil = null;
            Failures = 0;
        }

        remaining = TimeSpan.Zero;
        return false;
    }

    /// <summary>Records a failure; returns true when this failure started a lockout.</summary>
    public bool RegisterFailure(DateTimeOffset now)
    {
        Failures++;
        if (Failures >= MaxFailures)
        {
            LockedUntil = now + LockoutDuration;
            return true;
        }

        return false;
    }

    public void Reset()
    {
        Failures = 0;
        LockedUntil = null;
    }
}
