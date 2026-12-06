<?php

namespace App\Services\Lockdown;

/**
 * Small helpers for an app_control rule config: the canonical hash an approval is bound to, and defaults.
 */
final class LockdownConfig
{
    public const DEFAULT_MIN_AUDIT_HOURS = 72;

    /**
     * SHA-256 of the config without its `approval` object, with keys sorted at every level. An approval is bound to
     * exactly this content: change a file, a path, the mode or the revision and the approval no longer matches.
     *
     * @param  array<string,mixed>  $config
     */
    public static function hash(array $config): string
    {
        unset($config['approval']);

        return hash('sha256', json_encode(self::sortKeys($config), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');
    }

    /** @param  array<string,mixed>  $config */
    public static function mode(array $config): string
    {
        return strtolower((string) ($config['mode'] ?? 'audit')) === 'enforce' ? 'enforce' : 'audit';
    }

    /** @param  array<string,mixed>  $config */
    public static function minAuditHours(array $config): int
    {
        $hours = is_int($config['min_audit_hours'] ?? null) ? $config['min_audit_hours'] : self::DEFAULT_MIN_AUDIT_HOURS;

        return max(1, min(720, $hours));
    }

    /** @param  array<string,mixed>  $config */
    public static function revision(array $config): int
    {
        return is_int($config['revision'] ?? null) ? $config['revision'] : 1;
    }

    /**
     * The part of the config that decides what the agent treats as "the same base content". A change here sends the device
     * back through audit; supplemental allow rules, the mode and the approval do not.
     *
     * @param  array<string,mixed>  $config
     * @return array<string,mixed>
     */
    public static function baseContent(array $config): array
    {
        $base = array_diff_key($config, array_flip(['approval', 'mode', 'revision', 'allow_paths', 'allow_hashes', 'supplemental_xml_base64', 'min_audit_hours']));

        return self::sortKeys($base);
    }

    /**
     * @param  array<string,mixed>  $value
     * @return array<string,mixed>
     */
    private static function sortKeys(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sortKeys($item);
            }
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
