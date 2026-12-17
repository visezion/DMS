using System.Security.Cryptography;
using System.Text;

namespace Dms.Agent.Core.Imaging;

/// <summary>
/// "dms-odj-v1": the server seals the offline domain join blob (the PC's domain join secret) to a one-time key this agent made for the request, so
/// the blob crosses the network (and any proxy that breaks TLS) only as ciphertext. It is the same construction as <c>dms-backup-v1</c>:
/// <code>
///   Z    = ECDH(server ephemeral private, agent ephemeral public)         (P-256)
///   key  = HKDF-SHA256(ikm = Z, salt = empty, info = "dms-odj-v1|kid|device id (lower case)|domain-join", 32 bytes)
///   wire = "v1.kid.b64url(ephemeral SPKI).b64url(nonce).b64url(ciphertext).b64url(tag)"      (AES-256-GCM, AAD = info)
/// </code>
/// Server side: App\Services\Backup\EndpointBackupService::sealTo(..., 'dms-odj-v1', 'domain-join'). A PHP-made vector is pinned in the tests.
/// </summary>
public static class DomainJoinSeal
{
    public const string Scheme = "dms-odj-v1";

    public static string Info(string keyId, string deviceId) => $"{Scheme}|{keyId}|{deviceId.ToLowerInvariant()}|domain-join";

    /// <summary>Opens a sealed blob with the private key made for the request. Throws <see cref="CryptographicException"/> when it is malformed, was made for another key or device, or was changed.</summary>
    public static string Open(string sealedValue, ECDiffieHellman privateKey, string deviceId)
    {
        try
        {
            string[] p = sealedValue.Split('.');
            if (p.Length != 6 || p[0] != "v1")
            {
                throw new CryptographicException("Unrecognised sealed domain join data.");
            }

            using ECDiffieHellman ephemeralPublic = ECDiffieHellman.Create();
            ephemeralPublic.ImportSubjectPublicKeyInfo(FromB64u(p[2]), out _);
            byte[] z = privateKey.DeriveRawSecretAgreement(ephemeralPublic.PublicKey);
            byte[] info = Encoding.UTF8.GetBytes(Info(p[1], deviceId));
            byte[] key = HKDF.DeriveKey(HashAlgorithmName.SHA256, z, 32, salt: [], info: info);
            CryptographicOperations.ZeroMemory(z);
            byte[]? plain = null;
            try
            {
                byte[] cipher = FromB64u(p[4]);
                plain = new byte[cipher.Length];
                using var aes = new AesGcm(key, 16);
                aes.Decrypt(FromB64u(p[3]), cipher, FromB64u(p[5]), plain, info);

                return Encoding.UTF8.GetString(plain);
            }
            finally
            {
                CryptographicOperations.ZeroMemory(key);
                if (plain is not null)
                {
                    CryptographicOperations.ZeroMemory(plain);
                }
            }
        }
        catch (FormatException ex)
        {
            throw new CryptographicException("Malformed sealed domain join data.", ex);
        }
        catch (ArgumentException ex)
        {
            throw new CryptographicException("Malformed sealed domain join data.", ex);
        }
    }

    /// <summary>What the server does; used by tests to prove the round trip without the PHP code.</summary>
    public static string Seal(string plaintext, byte[] publicSpki, string keyId, string deviceId)
    {
        using ECDiffieHellman target = ECDiffieHellman.Create();
        target.ImportSubjectPublicKeyInfo(publicSpki, out _);
        using ECDiffieHellman ephemeral = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
        byte[] z = ephemeral.DeriveRawSecretAgreement(target.PublicKey);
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

    private static string B64u(byte[] data) => Convert.ToBase64String(data).TrimEnd('=').Replace('+', '-').Replace('/', '_');

    private static byte[] FromB64u(string s)
    {
        string t = s.Replace('-', '+').Replace('_', '/');
        return Convert.FromBase64String(t.PadRight(t.Length + (4 - t.Length % 4) % 4, '='));
    }
}
