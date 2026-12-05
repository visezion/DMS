using System.Security.Cryptography;
using System.Text;

namespace Dms.Agent.Core.Identity;

/// <summary>
/// "dms-laps-v1": seals a secret (a local administrator password) to the DMS server's public key so only the server can read it.
/// Built from .NET primitives only (no crypto package): a fresh ephemeral P-256 key per call, ECDH against the server key, HKDF-SHA256,
/// AES-256-GCM. The context string binds the blob to one server key, one device and one account.
/// <code>
///   Z    = ECDH(ephemeral private, server public)
///   key  = HKDF-SHA256(ikm = Z, salt = empty, info = "dms-laps-v1|kid|device id|account (lower case)", 32 bytes)
///   wire = "v1.kid.b64url(ephemeral SPKI).b64url(nonce).b64url(ciphertext).b64url(tag)"      (AAD = info)
/// </code>
/// The server side is App\Services\Identity\LapsCrypto (PHP/openssl); both must stay byte-for-byte compatible.
/// </summary>
public static class SealedSecret
{
    public const string Scheme = "dms-laps-v1";

    public static string Info(string keyId, string deviceId, string account)
        => $"{Scheme}|{keyId}|{deviceId.ToLowerInvariant()}|{account.ToLowerInvariant()}";

    /// <param name="serverPublicKeySpki">The server key as DER SubjectPublicKeyInfo (the job payload carries it base64 encoded).</param>
    public static string Seal(string plaintext, byte[] serverPublicKeySpki, string keyId, string deviceId, string account)
    {
        using ECDiffieHellman server = ECDiffieHellman.Create();
        server.ImportSubjectPublicKeyInfo(serverPublicKeySpki, out _);
        if (server.KeySize != 256)
        {
            throw new CryptographicException("The server key is not a P-256 key.");
        }

        using ECDiffieHellman ephemeral = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
        byte[] z = ephemeral.DeriveRawSecretAgreement(server.PublicKey);
        byte[] info = Encoding.UTF8.GetBytes(Info(keyId, deviceId, account));
        byte[] key = HKDF.DeriveKey(HashAlgorithmName.SHA256, z, 32, salt: [], info: info);
        CryptographicOperations.ZeroMemory(z);

        byte[] nonce = RandomNumberGenerator.GetBytes(12);
        byte[] plain = Encoding.UTF8.GetBytes(plaintext);
        byte[] cipher = new byte[plain.Length];
        byte[] tag = new byte[16];
        try
        {
            using var aes = new AesGcm(key, tag.Length);
            aes.Encrypt(nonce, plain, cipher, tag, info);
        }
        finally
        {
            CryptographicOperations.ZeroMemory(key);
            CryptographicOperations.ZeroMemory(plain);
        }

        return string.Join('.', "v1", keyId, B64u(ephemeral.ExportSubjectPublicKeyInfo()), B64u(nonce), B64u(cipher), B64u(tag));
    }

    /// <summary>Opens a blob with the server's private key. Used by tests (the agent never holds the private key).</summary>
    public static string Open(string sealedValue, ECDiffieHellman serverPrivate, string deviceId, string account)
    {
        string[] p = sealedValue.Split('.');
        if (p.Length != 6 || p[0] != "v1")
        {
            throw new CryptographicException("Unrecognised sealed secret.");
        }

        using ECDiffieHellman ephemeralPublic = ECDiffieHellman.Create();
        ephemeralPublic.ImportSubjectPublicKeyInfo(FromB64u(p[2]), out _);
        byte[] z = serverPrivate.DeriveRawSecretAgreement(ephemeralPublic.PublicKey);
        byte[] info = Encoding.UTF8.GetBytes(Info(p[1], deviceId, account));
        byte[] key = HKDF.DeriveKey(HashAlgorithmName.SHA256, z, 32, salt: [], info: info);
        byte[] cipher = FromB64u(p[4]);
        byte[] plain = new byte[cipher.Length];
        using var aes = new AesGcm(key, 16);
        aes.Decrypt(FromB64u(p[3]), cipher, FromB64u(p[5]), plain, info);

        return Encoding.UTF8.GetString(plain);
    }

    internal static string B64u(byte[] data) => Convert.ToBase64String(data).TrimEnd('=').Replace('+', '-').Replace('/', '_');

    internal static byte[] FromB64u(string s)
    {
        string t = s.Replace('-', '+').Replace('_', '/');
        return Convert.FromBase64String(t.PadRight(t.Length + (4 - t.Length % 4) % 4, '='));
    }
}
