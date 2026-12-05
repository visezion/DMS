using System.Security.Cryptography;
using System.Text;

namespace Dms.Freeze.Core.Security;

/// <summary>
/// Local console password hashes (contract section 7.1): <c>pbkdf2-sha256$&lt;iterations&gt;$&lt;salt_b64&gt;$&lt;hash_b64&gt;</c> using
/// PBKDF2-HMAC-SHA256, a 16 byte random salt, a 32 byte derived key and standard base64 with padding. The server default is 600000
/// iterations; the engine rejects hashes with fewer than 100000. Verification is constant time. The password is hashed as its UTF-8
/// bytes (no normalisation), exactly like the server side.
/// </summary>
public static class LocalPasswordHasher
{
    public const string Scheme = "pbkdf2-sha256";
    public const int MinIterations = 100_000;
    public const int DefaultIterations = 600_000;

    /// <summary>Upper bound so a crafted hash cannot make verification burn unbounded CPU.</summary>
    public const int MaxIterations = 5_000_000;

    public const int SaltSize = 16;
    public const int KeySize = 32;

    /// <summary>Creates a hash with a fresh random salt.</summary>
    public static string CreateHash(string password, int iterations = DefaultIterations) =>
        CreateHash(password, RandomNumberGenerator.GetBytes(SaltSize), iterations);

    /// <summary>Creates a hash with the given salt (known-input tests, server parity checks).</summary>
    public static string CreateHash(string password, byte[] salt, int iterations)
    {
        if (iterations < MinIterations)
        {
            throw new ArgumentOutOfRangeException(nameof(iterations), $"At least {MinIterations} iterations are required.");
        }

        if (salt.Length != SaltSize)
        {
            throw new ArgumentException($"The salt must be {SaltSize} bytes.", nameof(salt));
        }

        byte[] key = DeriveKey(password, salt, iterations);
        return $"{Scheme}${iterations}${Convert.ToBase64String(salt)}${Convert.ToBase64String(key)}";
    }

    /// <summary>The raw PBKDF2-HMAC-SHA256 derivation (no iteration minimum; used for RFC test vectors).</summary>
    public static byte[] DeriveKey(string password, byte[] salt, int iterations, int length = KeySize) =>
        Rfc2898DeriveBytes.Pbkdf2(Encoding.UTF8.GetBytes(password), salt, iterations, HashAlgorithmName.SHA256, length);

    /// <summary>Parses and validates the format and the iteration bounds. Returns an error text for a bad hash.</summary>
    public static bool TryParse(string? hash, out int iterations, out byte[] salt, out byte[] key, out string? error)
    {
        iterations = 0;
        salt = Array.Empty<byte>();
        key = Array.Empty<byte>();

        if (string.IsNullOrWhiteSpace(hash))
        {
            error = "the password hash is empty";
            return false;
        }

        string[] parts = hash.Split('$');
        if (parts.Length != 4 || parts[0] != Scheme)
        {
            error = $"the password hash must look like {Scheme}$<iterations>$<salt_b64>$<hash_b64>";
            return false;
        }

        if (parts[1].Length is 0 or > 9 || !parts[1].All(char.IsAsciiDigit) || !int.TryParse(parts[1], out iterations))
        {
            error = "the iteration count is not a number";
            return false;
        }

        if (iterations < MinIterations)
        {
            error = $"the password hash uses {iterations} iterations; at least {MinIterations} are required";
            return false;
        }

        if (iterations > MaxIterations)
        {
            error = $"the password hash uses {iterations} iterations; at most {MaxIterations} are accepted";
            return false;
        }

        try
        {
            salt = Convert.FromBase64String(parts[2]);
            key = Convert.FromBase64String(parts[3]);
        }
        catch (FormatException)
        {
            error = "the salt or the hash is not valid base64";
            return false;
        }

        if (salt.Length != SaltSize || key.Length != KeySize)
        {
            error = $"the salt must be {SaltSize} bytes and the hash {KeySize} bytes";
            return false;
        }

        error = null;
        return true;
    }

    public static bool IsValidHash(string? hash, out string? error) => TryParse(hash, out _, out _, out _, out error);

    /// <summary>Constant-time verification. A malformed or weak stored hash never verifies.</summary>
    public static bool Verify(string password, string? storedHash)
    {
        if (!TryParse(storedHash, out int iterations, out byte[] salt, out byte[] expected, out _))
        {
            return false;
        }

        byte[] actual = DeriveKey(password, salt, iterations, expected.Length);
        return CryptographicOperations.FixedTimeEquals(actual, expected);
    }
}
