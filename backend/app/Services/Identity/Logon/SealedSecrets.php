<?php

namespace App\Services\Identity\Logon;

use App\Support\OpenSslKeys;
use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Sealed secret delivery between this backend and the DMS Authentication Service (docs/strategy/IDENTITY_LOGON_CONTRACT.md, "Sealed delivery").
 *
 * Built-in crypto only, matching identity/auth-service (SealedSecrets.cs) byte for byte:
 *   - the service owns a long-lived ECDH/ECDSA P-256 key pair and registers its public key (SubjectPublicKeyInfo DER) once;
 *   - every response is sealed to that key: a fresh ephemeral P-256 key per response, raw ECDH secret (32 bytes),
 *     HKDF-SHA256 (salt = 32 random bytes sent in the clear, info = "DMS-SEALED-V1 aes-256-gcm kid:<key id>") to a 256-bit key,
 *     AES-256-GCM per field with a random 96-bit nonce; wire value = base64(nonce || ciphertext || 16-byte tag);
 *   - AAD per field = service id, settings version, field name, key id and the nonce of the request that is being answered,
 *     so a ciphertext cannot be moved to another field, version, service, key or replayed against a later request;
 *   - requests are signed with ECDSA P-256 / SHA-256 (DER signature) over a canonical string (method, request URI, timestamp, nonce,
 *     SHA-256 of the body, key id).
 * Nothing here logs, returns or stores a plaintext secret.
 */
final class SealedSecrets
{
    public const PROTOCOL = 'DMS-SEALED-V1';
    public const ALGORITHM = 'ECDH-P256+HKDF-SHA256+A256GCM';
    public const REQUEST_PROTOCOL = 'DMS-SVC-REQ-V1';

    /** Fields of the service configuration that are sealed (dotted path inside the config). */
    public const SECRET_FIELDS = ['openldap.search_password', 'samba.reset_password'];

    /** SHA-256 of a SubjectPublicKeyInfo DER, lower-case hex: the key id. */
    public static function keyId(string $spkiDer): string
    {
        return hash('sha256', $spkiDer);
    }

    /** Parses a base64 SPKI DER P-256 public key; throws InvalidArgumentException for anything else. */
    public static function importPublic(string $spkiDer): OpenSSLAsymmetricKey
    {
        if ($spkiDer === '' || strlen($spkiDer) > 200) {
            throw new InvalidArgumentException('Not a P-256 public key.');
        }
        $key = @openssl_pkey_get_public(OpenSslKeys::derToPem($spkiDer));
        $details = $key ? openssl_pkey_get_details($key) : false;
        if (! $details || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC || ($details['ec']['curve_name'] ?? null) !== 'prime256v1') {
            throw new InvalidArgumentException('Not a P-256 public key.');
        }

        return $key;
    }

    public static function aad(string $serviceId, string $version, string $field, string $keyId, string $requestNonce): string
    {
        return self::PROTOCOL."\nservice:{$serviceId}\nversion:{$version}\nfield:{$field}\nkid:{$keyId}\nnonce:{$requestNonce}";
    }

    public static function canonicalRequest(string $method, string $requestUri, int|string $timestamp, string $nonce, string $body, string $keyId): string
    {
        return self::REQUEST_PROTOCOL."\n".strtoupper($method)."\n{$requestUri}\n{$timestamp}\n{$nonce}\n".hash('sha256', $body)."\n{$keyId}";
    }

    /** Verifies an ECDSA P-256 / SHA-256 DER signature. */
    public static function verify(string $spkiDer, string $canonical, string $derSignature): bool
    {
        try {
            $key = self::importPublic($spkiDer);
        } catch (InvalidArgumentException) {
            return false;
        }

        return openssl_verify($canonical, $derSignature, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * Seals the given fields to a service public key.
     *
     * @param  array<string,string>  $fields  field name => plaintext
     * @param  OpenSSLAsymmetricKey|null  $ephemeral  tests only (fixed vectors); a fresh key is generated otherwise
     * @param  string|null  $salt  tests only
     * @param  callable(string):string|null  $nonceFor  tests only: field name => 12 byte nonce
     * @return array{v:int,alg:string,kid:string,epk:string,salt:string,version:string,fields:array<string,string>}
     */
    public static function seal(string $servicePublicDer, array $fields, string $serviceId, string $version, string $requestNonce, ?OpenSSLAsymmetricKey $ephemeral = null, ?string $salt = null, ?callable $nonceFor = null): array
    {
        $servicePublic = self::importPublic($servicePublicDer);
        $kid = self::keyId($servicePublicDer);
        $ephemeral ??= OpenSslKeys::generateEc();
        $salt ??= random_bytes(32);
        $shared = openssl_pkey_derive($servicePublic, $ephemeral, 32);
        if ($shared === false || strlen($shared) !== 32) {
            throw new RuntimeException('Sealing failed.');
        }
        $key = hash_hkdf('sha256', $shared, 32, self::info($kid), $salt);
        $shared = str_repeat("\0", 32);

        $out = [];
        foreach ($fields as $name => $plain) {
            $nonce = $nonceFor ? $nonceFor((string) $name) : random_bytes(12);
            $tag = '';
            $ct = openssl_encrypt((string) $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, self::aad($serviceId, $version, (string) $name, $kid, $requestNonce), 16);
            if ($ct === false || strlen($tag) !== 16) {
                throw new RuntimeException('Sealing failed.');
            }
            $out[(string) $name] = base64_encode($nonce.$ct.$tag);
        }
        $key = str_repeat("\0", 32);

        return [
            'v' => 1, 'alg' => self::ALGORITHM, 'kid' => $kid,
            'epk' => base64_encode(OpenSslKeys::pemToDer(OpenSslKeys::publicPem($ephemeral))),
            'salt' => base64_encode($salt), 'version' => $version, 'fields' => $out,
        ];
    }

    /**
     * Opens one field with the service private key (used by tests and tooling; the real consumer is the .NET service).
     *
     * @param  array<string,mixed>  $envelope
     */
    public static function open(OpenSSLAsymmetricKey $servicePrivate, array $envelope, string $field, string $serviceId, string $requestNonce): string
    {
        $kid = (string) ($envelope['kid'] ?? '');
        $raw = base64_decode((string) ($envelope['fields'][$field] ?? ''), true);
        $epk = base64_decode((string) ($envelope['epk'] ?? ''), true);
        $salt = base64_decode((string) ($envelope['salt'] ?? ''), true);
        if (($envelope['v'] ?? null) !== 1 || ($envelope['alg'] ?? null) !== self::ALGORITHM || ! is_string($raw) || strlen($raw) < 28 || ! is_string($epk) || ! is_string($salt)) {
            throw new RuntimeException('Cannot open sealed value.');
        }
        $shared = openssl_pkey_derive(self::importPublic($epk), $servicePrivate, 32);
        if ($shared === false) {
            throw new RuntimeException('Cannot open sealed value.');
        }
        $key = hash_hkdf('sha256', $shared, 32, self::info($kid), $salt);
        $plain = openssl_decrypt(substr($raw, 12, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, -16), self::aad($serviceId, (string) ($envelope['version'] ?? ''), $field, $kid, $requestNonce));
        if ($plain === false) {
            throw new RuntimeException('Cannot open sealed value.');
        }

        return $plain;
    }

    private static function info(string $kid): string
    {
        return self::PROTOCOL.' aes-256-gcm kid:'.$kid;
    }
}
