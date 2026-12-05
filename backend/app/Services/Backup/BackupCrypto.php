<?php

namespace App\Services\Backup;

use RuntimeException;

/**
 * Encryption of DMS server backups ("DMSB1" container). Built on openssl AES-256-GCM (fast, always present) and libsodium sealed boxes
 * (X25519 + XSalsa20-Poly1305; the paragonie/sodium_compat polyfill supplies them when ext-sodium is missing, they are only used on 32 bytes).
 *
 * Nothing that can decrypt a backup is ever stored on the server. The server holds only a RECIPIENT string:
 *
 *   dmsr1:<base64url X25519 public key>[:<base64url kdf salt>]
 *
 * The matching secret is held by the administrator, either as a random secret key ("dmsk1:<base64url>", created off-line by
 * `php artisan dms:backup:keygen`) or as a passphrase: the key pair is derived deterministically,
 * seed = PBKDF2-HMAC-SHA256(passphrase, salt, 600000 iterations), pair = crypto_box_seed_keypair(seed). The server learns the public half
 * only (the passphrase is typed once, used to compute the recipient and forgotten), so reading a backup needs something only the admin has.
 *
 * File layout:  "DMSB1\n" | u32 header length | header JSON | chunks
 *   header = {v, mode:"x25519-aesgcm", kid, sealed_key (crypto_box_seal of a random 32-byte data key), nonce_prefix (4 bytes), chunk, kdf_salt?, created}
 *   chunk  = u32 ciphertext length | ciphertext | 16-byte GCM tag
 *   nonce  = nonce_prefix (4) | chunk counter (8, big endian); AAD = sha256(header bytes) | 0x00, or 0x01 for the final chunk.
 * The final-chunk flag in the AAD makes truncation, reordering and chunk duplication fail authentication. An empty plaintext is one empty final chunk.
 */
final class BackupCrypto
{
    public const MAGIC = "DMSB1\n";
    public const CHUNK = 1048576;
    public const KDF_ITERATIONS = 600000;
    private const MAX_HEADER = 65536;

    /** Fingerprint of a recipient/public key, shown next to the backup so the admin knows which key opens it. */
    public static function keyId(string $publicKey): string
    {
        return substr(hash('sha256', $publicKey), 0, 16);
    }

    /** @return array{recipient:string,secret:string,key_id:string} a fresh random key pair; the secret is shown once and never stored. */
    public static function generateKeyPair(): array
    {
        $pair = sodium_crypto_box_keypair();
        $pk = sodium_crypto_box_publickey($pair);

        return [
            'recipient' => 'dmsr1:'.self::b64u($pk),
            'secret' => 'dmsk1:'.self::b64u(sodium_crypto_box_secretkey($pair)),
            'key_id' => self::keyId($pk),
        ];
    }

    /** @return array{recipient:string,key_id:string} recipient for a passphrase (the passphrase itself is not returned or kept) */
    public static function recipientFromPassphrase(string $passphrase, ?string $salt = null, int $iterations = self::KDF_ITERATIONS): array
    {
        if (mb_strlen($passphrase) < 12) {
            throw new RuntimeException('Use a passphrase of at least 12 characters.');
        }
        $salt ??= random_bytes(16);
        $pair = self::pairFromPassphrase($passphrase, $salt, $iterations);
        $pk = sodium_crypto_box_publickey($pair);

        return ['recipient' => 'dmsr1:'.self::b64u($pk).':'.self::b64u($salt), 'key_id' => self::keyId($pk)];
    }

    public static function isValidRecipient(string $recipient): bool
    {
        try {
            self::parseRecipient($recipient);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /** @return array{pk:string,salt:?string} */
    public static function parseRecipient(string $recipient): array
    {
        $parts = explode(':', trim($recipient));
        if (count($parts) < 2 || count($parts) > 3 || $parts[0] !== 'dmsr1') {
            throw new RuntimeException('The backup recipient must look like dmsr1:<public key>.');
        }
        $pk = self::b64uDecode($parts[1]);
        if ($pk === null || strlen($pk) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new RuntimeException('The backup recipient public key is not valid.');
        }
        $salt = isset($parts[2]) ? self::b64uDecode($parts[2]) : null;

        return ['pk' => $pk, 'salt' => $salt];
    }

    /** Encrypts $plainPath to $outPath for $recipient (no secret needed). */
    public static function encryptFile(string $plainPath, string $outPath, string $recipient): void
    {
        $r = self::parseRecipient($recipient);
        $dataKey = random_bytes(32);
        $prefix = random_bytes(4);
        $header = [
            'v' => 1, 'mode' => 'x25519-aesgcm', 'kid' => self::keyId($r['pk']),
            'sealed_key' => self::b64u(sodium_crypto_box_seal($dataKey, $r['pk'])),
            'nonce_prefix' => self::b64u($prefix), 'chunk' => self::CHUNK, 'created' => gmdate('c'),
        ];
        if ($r['salt'] !== null) {
            $header['kdf_salt'] = self::b64u($r['salt']);
        }
        $headerJson = json_encode($header, JSON_UNESCAPED_SLASHES);
        $aadBase = hash('sha256', $headerJson, true);

        $in = fopen($plainPath, 'rb');
        $out = fopen($outPath, 'wb');
        if ($in === false || $out === false) {
            throw new RuntimeException('Cannot open the backup files for encryption.');
        }
        try {
            fwrite($out, self::MAGIC.pack('N', strlen($headerJson)).$headerJson);
            $counter = 0;
            $buffer = self::readFull($in, self::CHUNK);
            while (true) {
                $next = $buffer === '' ? '' : self::readFull($in, self::CHUNK);
                $final = $next === '';
                $tag = '';
                $ct = openssl_encrypt($buffer, 'aes-256-gcm', $dataKey, OPENSSL_RAW_DATA, self::nonce($prefix, $counter), $tag, $aadBase.($final ? "\x01" : "\x00"), 16);
                if ($ct === false) {
                    throw new RuntimeException('Encryption failed.');
                }
                fwrite($out, pack('N', strlen($ct)).$ct.$tag);
                if ($final) {
                    break;
                }
                $buffer = $next;
                $counter++;
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /**
     * Decrypts $inPath to $plainPath with the admin's secret (a "dmsk1:" key or a passphrase; a passphrase needs the salt stored in the header).
     *
     * @throws RuntimeException on a wrong key, tampering or truncation (the partial plaintext file is removed)
     */
    public static function decryptFile(string $inPath, string $plainPath, string $secretOrPassphrase): void
    {
        $in = fopen($inPath, 'rb');
        $out = fopen($plainPath, 'wb');
        if ($in === false || $out === false) {
            throw new RuntimeException('Cannot open the backup files for decryption.');
        }
        $ok = false;
        try {
            [$header, $headerJson] = self::readHeader($in);
            $dataKey = self::openDataKey($header, $secretOrPassphrase);
            $aadBase = hash('sha256', $headerJson, true);
            $prefix = (string) self::b64uDecode((string) ($header['nonce_prefix'] ?? ''));
            $counter = 0;
            while (true) {
                $lenRaw = fread($in, 4);
                if ($lenRaw === false || strlen($lenRaw) !== 4) {
                    throw new RuntimeException('The backup is truncated.');
                }
                $len = unpack('N', $lenRaw)[1];
                if ($len > self::CHUNK + 64) {
                    throw new RuntimeException('The backup is corrupt (chunk too large).');
                }
                $ct = self::readFull($in, $len);
                $tag = self::readFull($in, 16);
                if (strlen($ct) !== $len || strlen($tag) !== 16) {
                    throw new RuntimeException('The backup is truncated.');
                }
                $peek = fread($in, 1);
                $final = $peek === '' || $peek === false;
                if (! $final) {
                    fseek($in, -1, SEEK_CUR);
                }
                $plain = openssl_decrypt($ct, 'aes-256-gcm', $dataKey, OPENSSL_RAW_DATA, self::nonce($prefix, $counter), $tag, $aadBase.($final ? "\x01" : "\x00"));
                if ($plain === false) {
                    throw new RuntimeException('The backup did not authenticate: wrong key, or the file was damaged or modified.');
                }
                fwrite($out, $plain);
                if ($final) {
                    break;
                }
                $counter++;
            }
            $ok = true;
        } finally {
            fclose($in);
            fclose($out);
            if (! $ok) {
                @unlink($plainPath);
            }
        }
    }

    /**
     * Reads and sanity-checks the header and the chunk framing without any key: it detects a damaged file structure, nothing about authenticity.
     *
     * @return array{header:array<string,mixed>,chunks:int}
     */
    public static function inspect(string $path): array
    {
        $in = fopen($path, 'rb');
        if ($in === false) {
            throw new RuntimeException('Cannot open the backup.');
        }
        try {
            [$header] = self::readHeader($in);
            $size = (int) fstat($in)['size'];
            $chunks = 0;
            while (ftell($in) < $size) {
                $lenRaw = fread($in, 4);
                if ($lenRaw === false || strlen($lenRaw) !== 4) {
                    throw new RuntimeException('The backup framing is truncated.');
                }
                $len = unpack('N', $lenRaw)[1];
                if ($len > self::CHUNK + 64 || ftell($in) + $len + 16 > $size) {
                    throw new RuntimeException('The backup framing is corrupt.');
                }
                fseek($in, $len + 16, SEEK_CUR);
                $chunks++;
            }
            if ($chunks === 0) {
                throw new RuntimeException('The backup has no data.');
            }

            return ['header' => $header, 'chunks' => $chunks];
        } finally {
            fclose($in);
        }
    }

    /** @return array{0:array<string,mixed>,1:string} */
    private static function readHeader($in): array
    {
        if (fread($in, strlen(self::MAGIC)) !== self::MAGIC) {
            throw new RuntimeException('This is not a DMS backup file (DMSB1).');
        }
        $lenRaw = fread($in, 4);
        $len = ($lenRaw !== false && strlen($lenRaw) === 4) ? unpack('N', $lenRaw)[1] : 0;
        if ($len < 2 || $len > self::MAX_HEADER) {
            throw new RuntimeException('The backup header is corrupt.');
        }
        $json = self::readFull($in, $len);
        $header = json_decode($json, true);
        if (! is_array($header) || ($header['v'] ?? null) !== 1 || ($header['mode'] ?? null) !== 'x25519-aesgcm') {
            throw new RuntimeException('Unsupported backup header.');
        }

        return [$header, $json];
    }

    /** @param array<string,mixed> $header */
    private static function openDataKey(array $header, string $secretOrPassphrase): string
    {
        $secretOrPassphrase = trim($secretOrPassphrase);
        if (str_starts_with($secretOrPassphrase, 'dmsk1:')) {
            $sk = self::b64uDecode(substr($secretOrPassphrase, 6));
            if ($sk === null || strlen($sk) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES) {
                throw new RuntimeException('The secret key is not valid.');
            }
            $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey($sk, sodium_crypto_box_publickey_from_secretkey($sk));
        } else {
            $salt = self::b64uDecode((string) ($header['kdf_salt'] ?? ''));
            if ($salt === null || $salt === '') {
                throw new RuntimeException('This backup was not made with a passphrase recipient: use the dmsk1 secret key.');
            }
            $pair = self::pairFromPassphrase($secretOrPassphrase, $salt, self::KDF_ITERATIONS);
        }
        $sealed = self::b64uDecode((string) ($header['sealed_key'] ?? ''));
        $key = $sealed === null ? false : sodium_crypto_box_seal_open($sealed, $pair);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('The key or passphrase does not open this backup.');
        }

        return $key;
    }

    private static function pairFromPassphrase(string $passphrase, string $salt, int $iterations): string
    {
        $seed = hash_pbkdf2('sha256', $passphrase, $salt, $iterations, 32, true);

        return sodium_crypto_box_seed_keypair($seed);
    }

    private static function nonce(string $prefix, int $counter): string
    {
        return $prefix.pack('J', $counter);
    }

    /** @param resource $h */
    private static function readFull($h, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $part = fread($h, $length - strlen($data));
            if ($part === false || $part === '') {
                break;
            }
            $data .= $part;
        }

        return $data;
    }

    public static function b64u(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function b64uDecode(string $s): ?string
    {
        $d = base64_decode(strtr($s, '-_', '+/'), true);

        return $d === false ? null : $d;
    }
}
