<?php

namespace App\Services\Protection;

use App\Exceptions\ProtectionException;
use App\Services\AuditLogger;

/**
 * The local console password (contract section 7.1).
 *
 * The plaintext reaches the server once, in the request that sets it, and is turned into
 * `pbkdf2-sha256$<iterations>$<salt_b64>$<hash_b64>` (PBKDF2-HMAC-SHA256, 16-byte random salt, 32-byte key,
 * standard base64 with padding, 600000 iterations). Only that hash is stored (control-plane setting) and pushed to
 * devices; the plaintext is never stored, logged or audited, and the hash itself never appears in audit entries.
 */
class LocalPasswordService
{
    public const ALGORITHM = 'pbkdf2-sha256';
    public const ITERATIONS = 600000;
    public const SALT_BYTES = 16;
    public const KEY_BYTES = 32;
    public const MIN_LENGTH = 8;
    public const MAX_LENGTH = 128;

    public function __construct(
        private readonly ProtectionSettings $settings,
        private readonly AuditLogger $audit,
    ) {
    }

    public static function hash(string $password, ?string $salt = null, int $iterations = self::ITERATIONS): string
    {
        $salt ??= random_bytes(self::SALT_BYTES);
        $key = hash_pbkdf2('sha256', $password, $salt, $iterations, self::KEY_BYTES, true);

        return sprintf('%s$%d$%s$%s', self::ALGORITHM, $iterations, base64_encode($salt), base64_encode($key));
    }

    /**
     * Constant-time verification of a password against a stored hash (what the engine does locally).
     */
    public static function verify(string $password, string $hash): bool
    {
        $parsed = self::parse($hash);
        if ($parsed === null) {
            return false;
        }

        $actual = hash_pbkdf2('sha256', $password, $parsed['salt'], $parsed['iterations'], strlen($parsed['key']), true);

        return hash_equals($parsed['key'], $actual);
    }

    /**
     * @return array{iterations:int,salt:string,key:string}|null
     */
    public static function parse(string $hash): ?array
    {
        $parts = explode('$', $hash);
        if (count($parts) !== 4 || $parts[0] !== self::ALGORITHM || preg_match('/^\d{1,9}$/', $parts[1]) !== 1) {
            return null;
        }

        $salt = base64_decode($parts[2], true);
        $key = base64_decode($parts[3], true);
        if ($salt === false || $key === false || $salt === '' || $key === '' || (int) $parts[1] < 1) {
            return null;
        }

        return ['iterations' => (int) $parts[1], 'salt' => $salt, 'key' => $key];
    }

    /**
     * Hashes and stores the password. Returns metadata only.
     *
     * @return array{configured:bool,iterations:?int,set_at:?string,set_by:?int}
     */
    public function set(string $plaintext, ?int $userId): array
    {
        $length = mb_strlen($plaintext);
        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH) {
            throw ProtectionException::validation(['password' => [sprintf('The password must be %d-%d characters.', self::MIN_LENGTH, self::MAX_LENGTH)]]);
        }
        if (trim($plaintext) !== $plaintext) {
            throw ProtectionException::validation(['password' => ['The password may not start or end with whitespace.']]);
        }

        $this->settings->storeLocalPasswordHash(self::hash($plaintext), self::ITERATIONS, $userId);

        $this->audit->log('protection.local_password.set', 'protection_settings', ProtectionSettings::KEY_LOCAL_PASSWORD, null, ['iterations' => self::ITERATIONS], $userId);

        return $this->settings->localPasswordMeta();
    }

    public function clear(?int $userId): void
    {
        $before = $this->settings->localPasswordMeta();
        $this->settings->clearLocalPassword($userId);
        $this->audit->log('protection.local_password.cleared', 'protection_settings', ProtectionSettings::KEY_LOCAL_PASSWORD, ['configured' => $before['configured']], ['configured' => false], $userId);
    }
}
