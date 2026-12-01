<?php

namespace App\Services\Identity;

use App\Models\Identity\LapsKey;
use App\Support\OpenSslKeys;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

/**
 * Sealed-secret scheme for local-admin passwords ("dms-laps-v1"), built only from primitives that exist in PHP (openssl)
 * and in .NET 8 (ECDiffieHellman, HKDF, AesGcm), so there is no crypto dependency on either side:
 *
 *   server key:  EC P-256 key pair (public key is sent to the agent inside the signed job; private key is encrypted at rest with APP_KEY)
 *   agent:       fresh ephemeral P-256 key pair per rotation; Z = ECDH(ephemeral private, server public)
 *   key:         HKDF-SHA256(ikm = Z, salt = empty, info = "dms-laps-v1|<kid>|<device id>|<account lower-case>", 32 bytes)
 *   cipher:      AES-256-GCM, random 96-bit nonce, AAD = info, plaintext = the password (UTF-8)
 *   wire:        "v1.<kid>.<b64url ephemeral SPKI DER>.<b64url nonce>.<b64url ciphertext>.<b64url tag>"
 *
 * The AAD binds the blob to one device and account, so a sealed secret cannot be replayed onto another computer.
 * Compromise model: the escrowed ciphertext is readable only with the server private key; that key is readable only with
 * APP_KEY, which an attacker holding the database alone does not have.
 */
class LapsCrypto
{
    public const SCHEME = 'dms-laps-v1';

    public function activeKey(): LapsKey
    {
        $key = LapsKey::query()->whereNull('retired_at')->orderByDesc('created_at')->first();
        if ($key) {
            return $key;
        }

        return $this->createKey();
    }

    public function createKey(): LapsKey
    {
        $pair = OpenSslKeys::generateEc();
        $public = OpenSslKeys::publicPem($pair);
        $kid = substr(hash('sha256', OpenSslKeys::pemToDer($public)), 0, 16);

        return LapsKey::query()->create([
            'id' => $kid,
            'public_pem' => $public,
            'private_encrypted' => Crypt::encryptString(OpenSslKeys::privatePem($pair)),
        ]);
    }

    /** Retires the current key (new rotations use a fresh key; old sealed secrets stay readable). */
    public function rotateKey(): LapsKey
    {
        LapsKey::query()->whereNull('retired_at')->update(['retired_at' => now()]);

        return $this->createKey();
    }

    /** The public key as base64 SPKI DER, the form the agent imports. */
    public function publicKeyB64(LapsKey $key): string
    {
        return base64_encode(OpenSslKeys::pemToDer($key->public_pem));
    }

    public function info(string $kid, string $deviceId, string $account): string
    {
        return self::SCHEME.'|'.$kid.'|'.strtolower($deviceId).'|'.strtolower($account);
    }

    /**
     * Server-side opening of a sealed blob.
     *
     * @throws RuntimeException when the blob is malformed, the key is unknown or the tag does not verify
     */
    public function open(string $sealed, string $deviceId, string $account): string
    {
        $parts = explode('.', $sealed);
        if (count($parts) !== 6 || $parts[0] !== 'v1') {
            throw new RuntimeException('Unrecognised sealed secret format.');
        }
        [, $kid, $epk, $nonce, $ct, $tag] = $parts;
        $key = LapsKey::query()->find($kid);
        if (! $key) {
            throw new RuntimeException('The key that sealed this secret is not known to this server.');
        }
        $ephemeral = OpenSslKeys::derToPem((string) $this->b64uDecode($epk));
        $private = openssl_pkey_get_private(Crypt::decryptString($key->private_encrypted));
        if ($private === false) {
            throw new RuntimeException('The server key could not be loaded.');
        }
        $z = openssl_pkey_derive($ephemeral, $private, 32);
        if ($z === false || strlen($z) !== 32) {
            throw new RuntimeException('The key agreement failed.');
        }
        $info = $this->info($kid, $deviceId, $account);
        $aesKey = hash_hkdf('sha256', $z, 32, $info, '');
        $plain = openssl_decrypt((string) $this->b64uDecode($ct), 'aes-256-gcm', $aesKey, OPENSSL_RAW_DATA, (string) $this->b64uDecode($nonce), (string) $this->b64uDecode($tag), $info);
        if ($plain === false) {
            throw new RuntimeException('The sealed secret did not verify (wrong device, wrong account or tampered).');
        }

        return $plain;
    }

    /**
     * What the agent does (used by tests and as the reference for the C# implementation).
     */
    public function seal(string $plaintext, string $publicKeyB64, string $kid, string $deviceId, string $account): string
    {
        $ephemeral = OpenSslKeys::generateEc();
        $serverPem = OpenSslKeys::derToPem((string) base64_decode($publicKeyB64, true));
        $z = openssl_pkey_derive($serverPem, $ephemeral, 32);
        if ($z === false) {
            throw new RuntimeException('The key agreement failed.');
        }
        $info = $this->info($kid, $deviceId, $account);
        $aesKey = hash_hkdf('sha256', $z, 32, $info, '');
        $nonce = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plaintext, 'aes-256-gcm', $aesKey, OPENSSL_RAW_DATA, $nonce, $tag, $info, 16);

        return implode('.', ['v1', $kid, $this->b64u(OpenSslKeys::pemToDer(OpenSslKeys::publicPem($ephemeral))), $this->b64u($nonce), $this->b64u((string) $ct), $this->b64u($tag)]);
    }

    private function b64u(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function b64uDecode(string $s): string|false
    {
        return base64_decode(strtr($s, '-_', '+/'), true);
    }
}
