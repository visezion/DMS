using System.Security.Cryptography;
using System.Text;
using System.Text.Json.Serialization;

namespace Dms.Identity.AuthService.Security;

/// <summary>The sealed part of a config response: one ephemeral ECDH key, one HKDF salt, and an AES-256-GCM value per secret field.</summary>
public sealed class SealedEnvelope
{
    [JsonPropertyName("v")] public int V { get; set; }
    [JsonPropertyName("alg")] public string? Alg { get; set; }
    /// <summary>Key id (lower-case hex SHA-256 of the SubjectPublicKeyInfo) of the service key the values are sealed to.</summary>
    [JsonPropertyName("kid")] public string? Kid { get; set; }
    /// <summary>Base64 SubjectPublicKeyInfo DER of the ephemeral P-256 public key.</summary>
    [JsonPropertyName("epk")] public string? Epk { get; set; }
    [JsonPropertyName("salt")] public string? Salt { get; set; }
    /// <summary>Settings version; part of every field's AAD.</summary>
    [JsonPropertyName("version")] public string? Version { get; set; }
    /// <summary>Field name (for example <c>openldap.search_password</c>) to base64(nonce(12) || ciphertext || tag(16)).</summary>
    [JsonPropertyName("fields")] public Dictionary<string, string>? Fields { get; set; }
}

/// <summary>
/// Sealed secret delivery, the .NET half of <c>App\Services\Identity\Logon\SealedSecrets</c> (PHP); both must stay byte-compatible
/// (the shared test vector in the test project checks that). ECDH P-256 (raw 32-byte secret) + HKDF-SHA256 + AES-256-GCM,
/// AAD = protocol, service id, settings version, field name, key id and the nonce of the request being answered.
/// Only framework crypto; no packages. Key material and plaintext buffers are zeroed as soon as they are no longer needed.
/// </summary>
public static class SealedSecrets
{
    public const string Protocol = "DMS-SEALED-V1";
    public const string Algorithm = "ECDH-P256+HKDF-SHA256+A256GCM";
    public const string RequestProtocol = "DMS-SVC-REQ-V1";

    public static string KeyId(ReadOnlySpan<byte> spki) => Convert.ToHexString(SHA256.HashData(spki)).ToLowerInvariant();

    public static string Aad(string serviceId, string version, string field, string keyId, string requestNonce) =>
        $"{Protocol}\nservice:{serviceId}\nversion:{version}\nfield:{field}\nkid:{keyId}\nnonce:{requestNonce}";

    /// <summary>The string a request signature covers: method, request URI (path and query as sent), timestamp, nonce, body digest, key id.</summary>
    public static string CanonicalRequest(string method, string requestUri, string timestamp, string nonce, ReadOnlySpan<byte> body, string keyId) =>
        $"{RequestProtocol}\n{method.ToUpperInvariant()}\n{requestUri}\n{timestamp}\n{nonce}\n{Convert.ToHexString(SHA256.HashData(body)).ToLowerInvariant()}\n{keyId}";

    private static byte[] Info(string keyId) => Encoding.UTF8.GetBytes($"{Protocol} aes-256-gcm kid:{keyId}");

    /// <summary>
    /// Seals fields to a service public key (the backend does this in production; here it serves tests and the cross-language vector).
    /// <paramref name="ephemeral"/>, <paramref name="salt"/> and <paramref name="nonceFor"/> are for fixed test vectors only.
    /// </summary>
    public static SealedEnvelope Seal(byte[] servicePublicSpki, IReadOnlyDictionary<string, string> fields, string serviceId, string version, string requestNonce,
        ECDiffieHellman? ephemeral = null, byte[]? salt = null, Func<string, byte[]>? nonceFor = null)
    {
        string kid = KeyId(servicePublicSpki);
        using var service = ECDiffieHellman.Create();
        service.ImportSubjectPublicKeyInfo(servicePublicSpki, out _);
        bool ownEphemeral = ephemeral is null;
        ephemeral ??= ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
        try
        {
            salt ??= RandomNumberGenerator.GetBytes(32);
            byte[] shared = ephemeral.DeriveRawSecretAgreement(service.PublicKey);
            byte[] key = HKDF.DeriveKey(HashAlgorithmName.SHA256, shared, 32, salt, Info(kid));
            CryptographicOperations.ZeroMemory(shared);
            var sealedFields = new Dictionary<string, string>();
            try
            {
                using var gcm = new AesGcm(key, 16);
                foreach (var (name, plain) in fields)
                {
                    byte[] nonce = nonceFor?.Invoke(name) ?? RandomNumberGenerator.GetBytes(12);
                    byte[] pt = Encoding.UTF8.GetBytes(plain);
                    byte[] ct = new byte[pt.Length];
                    byte[] tag = new byte[16];
                    gcm.Encrypt(nonce, pt, ct, tag, Encoding.UTF8.GetBytes(Aad(serviceId, version, name, kid, requestNonce)));
                    sealedFields[name] = Convert.ToBase64String(nonce.Concat(ct).Concat(tag).ToArray());
                    CryptographicOperations.ZeroMemory(pt);
                }
            }
            finally
            {
                CryptographicOperations.ZeroMemory(key);
            }

            return new SealedEnvelope
            {
                V = 1, Alg = Algorithm, Kid = kid, Epk = Convert.ToBase64String(ephemeral.ExportSubjectPublicKeyInfo()),
                Salt = Convert.ToBase64String(salt), Version = version, Fields = sealedFields,
            };
        }
        finally
        {
            if (ownEphemeral)
            {
                ephemeral.Dispose();
            }
        }
    }

    /// <summary>
    /// Opens one sealed field. Returns the plaintext bytes (the caller zeroes them). Any problem (wrong key, tampered ciphertext,
    /// AAD mismatch because service id, version, field, key or request nonce differ, malformed input) throws the same
    /// <see cref="CryptographicException"/> with no detail, so nothing about the secret or the failure leaks.
    /// </summary>
    public static byte[] Open(ECDiffieHellman servicePrivate, string ownKeyId, SealedEnvelope envelope, string field, string serviceId, string requestNonce)
    {
        try
        {
            if (envelope.V != 1 || envelope.Alg != Algorithm || !string.Equals(envelope.Kid, ownKeyId, StringComparison.Ordinal)
                || envelope.Fields is null || !envelope.Fields.TryGetValue(field, out string? b64) || envelope.Epk is null || envelope.Salt is null || envelope.Version is null)
            {
                throw new CryptographicException();
            }

            byte[] raw = Convert.FromBase64String(b64);
            if (raw.Length < 28)
            {
                throw new CryptographicException();
            }

            using var ephemeral = ECDiffieHellman.Create();
            ephemeral.ImportSubjectPublicKeyInfo(Convert.FromBase64String(envelope.Epk), out _);
            if (ephemeral.KeySize != 256)
            {
                throw new CryptographicException();
            }

            byte[] shared = servicePrivate.DeriveRawSecretAgreement(ephemeral.PublicKey);
            byte[] key = HKDF.DeriveKey(HashAlgorithmName.SHA256, shared, 32, Convert.FromBase64String(envelope.Salt), Info(ownKeyId));
            CryptographicOperations.ZeroMemory(shared);
            try
            {
                byte[] plain = new byte[raw.Length - 28];
                using var gcm = new AesGcm(key, 16);
                gcm.Decrypt(raw.AsSpan(0, 12), raw.AsSpan(12, plain.Length), raw.AsSpan(12 + plain.Length, 16), plain,
                    Encoding.UTF8.GetBytes(Aad(serviceId, envelope.Version, field, ownKeyId, requestNonce)));
                return plain;
            }
            finally
            {
                CryptographicOperations.ZeroMemory(key);
            }
        }
        catch (Exception ex) when (ex is CryptographicException or FormatException or ArgumentException)
        {
            throw new CryptographicException("Cannot open the sealed value.");
        }
    }
}
