<?php

namespace App\Services;

class TotpService
{
    public function generateSecret(int $length = 32): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $secret = '';
        for ($i = 0; $i < $length; $i++) {
            $secret .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $secret;
    }

    public function verifyCode(string $secret, string $code, int $window = 1, int $timeStep = 30, int $digits = 6): bool
    {
        return $this->matchStep($secret, $code, null, $window, $timeStep, $digits) !== null;
    }

    /**
     * Verifies a code and refuses any time step at or before $lastUsedStep (replay protection).
     * Returns the matched step so the caller can persist it, or null when the code is not acceptable.
     */
    public function verifyCodeOnce(string $secret, string $code, ?int $lastUsedStep, int $window = 1, int $timeStep = 30, int $digits = 6): ?int
    {
        return $this->matchStep($secret, $code, $lastUsedStep, $window, $timeStep, $digits);
    }

    private function matchStep(string $secret, string $code, ?int $lastUsedStep, int $window, int $timeStep, int $digits): ?int
    {
        $normalizedCode = preg_replace('/\D+/', '', $code) ?? '';
        if ($normalizedCode === '' || strlen($normalizedCode) !== $digits) {
            return null;
        }

        $counter = intdiv(time(), $timeStep);
        for ($i = -$window; $i <= $window; $i++) {
            $step = $counter + $i;
            $otp = $this->totp($secret, $step, $digits);
            // A secret that cannot be decoded never matches anything.
            if ($otp !== null && hash_equals($otp, $normalizedCode)) {
                if ($lastUsedStep !== null && $step <= $lastUsedStep) {
                    return null;
                }

                return $step;
            }
        }

        return null;
    }

    public function provisioningUri(string $accountLabel, string $secret, string $issuer = 'DMS'): string
    {
        $label = rawurlencode($issuer.':'.$accountLabel);
        $issuerEncoded = rawurlencode($issuer);

        return "otpauth://totp/{$label}?secret={$secret}&issuer={$issuerEncoded}&algorithm=SHA1&digits=6&period=30";
    }

    private function totp(string $secret, int $counter, int $digits): ?string
    {
        $secretKey = $this->base32Decode($secret);
        if ($secretKey === '') {
            return null;
        }

        $binaryCounter = pack('N*', 0, $counter);
        $hash = hash_hmac('sha1', $binaryCounter, $secretKey, true);
        $offset = ord(substr($hash, -1)) & 0x0F;
        $value = (
            ((ord($hash[$offset]) & 0x7F) << 24) |
            ((ord($hash[$offset + 1]) & 0xFF) << 16) |
            ((ord($hash[$offset + 2]) & 0xFF) << 8) |
            (ord($hash[$offset + 3]) & 0xFF)
        );

        $mod = 10 ** $digits;
        return str_pad((string) ($value % $mod), $digits, '0', STR_PAD_LEFT);
    }

    private function base32Decode(string $input): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $normalized = strtoupper(preg_replace('/[^A-Z2-7]/', '', $input) ?? '');
        if ($normalized === '') {
            return '';
        }

        $bits = '';
        $len = strlen($normalized);
        for ($i = 0; $i < $len; $i++) {
            $value = strpos($alphabet, $normalized[$i]);
            if ($value === false) {
                return '';
            }
            $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
        }

        $binary = '';
        $bitLen = strlen($bits);
        for ($i = 0; $i + 8 <= $bitLen; $i += 8) {
            $binary .= chr(bindec(substr($bits, $i, 8)));
        }

        return $binary;
    }
}

