<?php

namespace App\Ai;

/**
 * Removes secrets from anything that is about to be put in a prompt, and bounds its size.
 *
 * Two layers: array keys that name a secret (password, token, key, recovery, laps ...) lose their value completely, and free text is
 * searched for the shapes secrets take (private-key blocks, bearer/JWT tokens, "password=..." pairs, recovery codes, long random strings,
 * email addresses). It errs on the side of removing too much: a summary that misses a hex string is cheaper than a leaked key.
 */
final class PromptScrubber
{
    public const MASK = '[removed]';

    private const SECRET_KEY = '/pass(word|wd|phrase)?|secret|token|api[_-]?key|private[_-]?key|\bkey\b|_key$|laps|recovery|credential|authorization|cookie|signature|otp|totp|pin(_code)?$|seed|bearer|community|snmp/i';

    private const PAIR = '/\b([A-Za-z0-9_.-]*(?:pass(?:word|wd|phrase)?|secret|token|api[_-]?key|private[_-]?key|laps|recovery[_-]?(?:code|key)|credential|community)[A-Za-z0-9_.-]*)\s*[:=]\s*("[^"]*"|\'[^\']*\'|[^\s,;&]+)/i';

    /**
     * Everything in $value, with secrets removed. A value that is labelled as a secret anywhere in the data (password=..., a field called
     * "token") is also removed wherever else it appears unlabelled.
     *
     * @param array<int|string,mixed>|string|null $value @return array<int|string,mixed>|string
     */
    public static function scrub(array|string|null $value, int $maxString = 600): array|string
    {
        $known = [];
        self::collect($value, $known);
        $out = self::walk($value, $maxString);
        if ($known === []) {
            return $out;
        }
        usort($known, fn ($a, $b) => strlen($b) <=> strlen($a));

        return self::replaceKnown($out, $known);
    }

    /** @param array<int|string,mixed>|string|null $value @param list<string> $known */
    private static function collect(mixed $value, array &$known): void
    {
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                if (is_string($k) && preg_match(self::SECRET_KEY, $k) === 1 && is_string($v) && strlen($v) >= 4) {
                    $known[] = $v;
                } else {
                    self::collect($v, $known);
                }
            }
        } elseif (is_string($value) && preg_match_all(self::PAIR, $value, $m) > 0) {
            foreach ($m[2] as $v) {
                $v = trim($v, "\"'");
                if (strlen($v) >= 4 && $v !== self::MASK) {
                    $known[] = $v;
                }
            }
        }
    }

    /** @param array<int|string,mixed>|string $value @param list<string> $known @return array<int|string,mixed>|string */
    private static function replaceKnown(mixed $value, array $known): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($v) => self::replaceKnown($v, $known), $value);
        }

        return is_string($value) ? str_replace($known, self::MASK, $value) : $value;
    }

    /** @param array<int|string,mixed>|string|null $value @return array<int|string,mixed>|string */
    private static function walk(array|string|null $value, int $maxString): array|string
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                if (is_string($k) && preg_match(self::SECRET_KEY, $k) === 1) {
                    $out[$k] = self::MASK;
                } elseif (is_array($v) || is_string($v)) {
                    $out[$k] = self::walk($v, $maxString);
                } elseif (is_scalar($v) || $v === null) {
                    $out[$k] = $v;
                }
            }

            return $out;
        }

        return self::text((string) $value, $maxString);
    }

    public static function text(string $text, int $max = 600): string
    {
        $text = preg_replace('/-----BEGIN [A-Z ]*(PRIVATE KEY|CERTIFICATE|PGP)[A-Z ]*-----.*?(-----END [A-Z ]*-----|$)/s', self::MASK, $text) ?? $text;
        $text = preg_replace('/\b(authorization|proxy-authorization)\s*[:=]\s*\S+(\s+\S+)?/i', '$1: '.self::MASK, $text) ?? $text;
        $text = preg_replace('/\bbearer\s+[A-Za-z0-9._~+\/=-]{8,}/i', 'Bearer '.self::MASK, $text) ?? $text;
        $text = preg_replace('/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]*/', self::MASK, $text) ?? $text;
        // name=value / name: value for secret-looking names (value up to the next space, quote or separator)
        $text = preg_replace('/\b([A-Za-z0-9_.-]*(?:pass(?:word|wd|phrase)?|secret|token|api[_-]?key|private[_-]?key|laps|recovery[_-]?(?:code|key)|credential|community)[A-Za-z0-9_.-]*)\s*[:=]\s*("[^"]*"|\'[^\']*\'|[^\s,;&]+)/i', '$1='.self::MASK, $text) ?? $text;
        // Windows recovery key / grouped codes: 8 groups of 6 digits, or 4+ groups of 4-6 alnum
        $text = preg_replace('/\b\d{6}(?:-\d{6}){7}\b/', self::MASK, $text) ?? $text;
        $text = preg_replace('/\b[A-Z0-9]{4,6}(?:-[A-Z0-9]{4,6}){3,}\b/', self::MASK, $text) ?? $text;
        // long random-looking strings: hex >= 32, base64 >= 40
        $text = preg_replace('/\b[a-fA-F0-9]{32,}\b/', self::MASK, $text) ?? $text;
        $text = preg_replace('/\b[A-Za-z0-9+\/_-]{40,}={0,2}/', self::MASK, $text) ?? $text;
        // cloud keys
        $text = preg_replace('/\b(AKIA[0-9A-Z]{16}|AIza[0-9A-Za-z_-]{30,}|gh[pousr]_[A-Za-z0-9]{20,}|sk-[A-Za-z0-9_-]{16,}|xox[abprs]-[A-Za-z0-9-]{10,})\b/', self::MASK, $text) ?? $text;
        // personal addresses
        $text = preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[email]', $text) ?? $text;

        $text = trim($text);

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max).'...' : $text;
    }
}
