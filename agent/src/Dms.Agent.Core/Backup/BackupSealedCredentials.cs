using System.Security.Cryptography;
using System.Text;

namespace Dms.Agent.Core.Backup;

/// <summary>
/// "dms-backup-v1": the server seals the restic repository credentials to THIS computer's key, so they cross the network and sit in the job queue
/// only as ciphertext that nobody else (not another PC, not a database reader) can open. It is the construction of dms-laps-v1 used in the other direction:
/// <code>
///   Z    = ECDH(server ephemeral private, device public)         (P-256)
///   key  = HKDF-SHA256(ikm = Z, salt = empty, info = "dms-backup-v1|kid|device id (lower case)|restic", 32 bytes)
///   wire = "v1.kid.b64url(ephemeral SPKI).b64url(nonce).b64url(ciphertext).b64url(tag)"      (AES-256-GCM, AAD = info)
/// </code>
/// Server side: App\Services\Backup\EndpointBackupService::seal (PHP/openssl). Both must stay byte-for-byte compatible; a vector made by PHP is pinned in the tests.
/// </summary>
public static class BackupSealedCredentials
{
    public const string Scheme = "dms-backup-v1";

    public static string Info(string keyId, string deviceId) => $"{Scheme}|{keyId}|{deviceId.ToLowerInvariant()}|restic";

    /// <summary>Opens a blob with this computer's private key. Throws <see cref="CryptographicException"/> when it was made for another key or device, or was changed.</summary>
    public static string Open(string sealedValue, ECDiffieHellman devicePrivate, string deviceId)
    {
        string[] p = sealedValue.Split('.');
        if (p.Length != 6 || p[0] != "v1")
        {
            throw new CryptographicException("Unrecognised sealed credentials.");
        }

        using ECDiffieHellman ephemeralPublic = ECDiffieHellman.Create();
        ephemeralPublic.ImportSubjectPublicKeyInfo(FromB64u(p[2]), out _);
        byte[] z = devicePrivate.DeriveRawSecretAgreement(ephemeralPublic.PublicKey);
        byte[] info = Encoding.UTF8.GetBytes(Info(p[1], deviceId));
        byte[] key = HKDF.DeriveKey(HashAlgorithmName.SHA256, z, 32, salt: [], info: info);
        CryptographicOperations.ZeroMemory(z);
        try
        {
            byte[] cipher = FromB64u(p[4]);
            byte[] plain = new byte[cipher.Length];
            using var aes = new AesGcm(key, 16);
            aes.Decrypt(FromB64u(p[3]), cipher, FromB64u(p[5]), plain, info);

            return Encoding.UTF8.GetString(plain);
        }
        finally
        {
            CryptographicOperations.ZeroMemory(key);
        }
    }

    /// <summary>What the server does; used by tests to prove the round trip without the PHP code.</summary>
    public static string Seal(string plaintext, byte[] devicePublicSpki, string keyId, string deviceId)
    {
        using ECDiffieHellman device = ECDiffieHellman.Create();
        device.ImportSubjectPublicKeyInfo(devicePublicSpki, out _);
        using ECDiffieHellman ephemeral = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
        byte[] z = ephemeral.DeriveRawSecretAgreement(device.PublicKey);
        byte[] info = Encoding.UTF8.GetBytes(Info(keyId, deviceId));
        byte[] key = HKDF.DeriveKey(HashAlgorithmName.SHA256, z, 32, salt: [], info: info);
        byte[] nonce = RandomNumberGenerator.GetBytes(12);
        byte[] plain = Encoding.UTF8.GetBytes(plaintext);
        byte[] cipher = new byte[plain.Length];
        byte[] tag = new byte[16];
        using (var aes = new AesGcm(key, 16))
        {
            aes.Encrypt(nonce, plain, cipher, tag, info);
        }

        return string.Join('.', "v1", keyId, B64u(ephemeral.ExportSubjectPublicKeyInfo()), B64u(nonce), B64u(cipher), B64u(tag));
    }

    internal static string B64u(byte[] data) => Convert.ToBase64String(data).TrimEnd('=').Replace('+', '-').Replace('/', '_');

    internal static byte[] FromB64u(string s)
    {
        string t = s.Replace('-', '+').Replace('_', '/');
        return Convert.FromBase64String(t.PadRight(t.Length + (4 - t.Length % 4) % 4, '='));
    }
}
