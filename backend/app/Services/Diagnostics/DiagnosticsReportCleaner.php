<?php

declare(strict_types=1);

namespace App\Services\Diagnostics;

use Carbon\Carbon;
use Throwable;

/**
 * Validates and bounds what a PC reports for the job collect_diagnostics (schema dms.diagnostics.v1). The PC is not trusted: unknown
 * keys are dropped, every list has a maximum length, every string is cleaned of control characters, shortened and stripped of anything
 * that looks like a secret (the agent redacts too; this is the second layer), numbers are clamped and dates must parse.
 * Returns null when the payload is not a diagnostics report at all.
 */
final class DiagnosticsReportCleaner
{
    public const SCHEMA = 'dms.diagnostics.v1';
    public const MAX_DISKS = 32;
    public const MAX_SERVICES = 60;
    public const MAX_EVENTS = 40;
    public const MAX_LOG = 50;
    public const MAX_ERRORS = 20;
    public const MAX_REASONS = 10;
    public const MAX_SUMMARY_KEYS = 30;
    public const MESSAGE_MAX = 300;

    private const LEVELS = ['critical', 'error', 'warning', 'information', 'verbose'];
    private const LOG_LEVELS = ['critical', 'error', 'warning', 'info', 'information', 'debug'];

    /**
     * @param  array<string,mixed>  $raw
     * @return array<string,mixed>|null
     */
    public static function clean(array $raw): ?array
    {
        if (($raw['schema'] ?? null) !== self::SCHEMA) {
            return null;
        }
        $agent = self::arr($raw['agent'] ?? null);
        $os = self::arr($raw['os'] ?? null);
        $net = self::arr($raw['network'] ?? null);

        return [
            'schema' => self::SCHEMA,
            'collected_at' => self::date($raw['collected_at'] ?? null),
            'agent' => [
                'version' => self::str($agent['version'] ?? null, 40),
                'service_started_at' => self::date($agent['service_started_at'] ?? null),
                'outbox_pending' => self::int($agent['outbox_pending'] ?? null, 0, 10000000),
                'signature_bypass' => self::bool($agent['signature_bypass'] ?? null),
            ],
            'os' => [
                'caption' => self::str($os['caption'] ?? null, 120),
                'build' => self::str($os['build'] ?? null, 20),
                'last_boot_at' => self::date($os['last_boot_at'] ?? null),
                'uptime_hours' => self::float($os['uptime_hours'] ?? null, 0, 1000000),
                'pending_reboot' => self::bool($os['pending_reboot'] ?? null),
                'pending_reboot_reasons' => self::strings($os['pending_reboot_reasons'] ?? null, self::MAX_REASONS, 40),
            ],
            'disks' => self::rows($raw['disks'] ?? null, self::MAX_DISKS, fn (array $d): array => [
                'drive' => self::str($d['drive'] ?? null, 16),
                'total_bytes' => self::int($d['total_bytes'] ?? null, 0, PHP_INT_MAX),
                'free_bytes' => self::int($d['free_bytes'] ?? null, 0, PHP_INT_MAX),
            ]),
            'services' => self::rows($raw['services'] ?? null, self::MAX_SERVICES, fn (array $s): array => [
                'name' => self::str($s['name'] ?? null, 80),
                'display_name' => self::str($s['display_name'] ?? null, 120),
                'status' => self::enum($s['status'] ?? null, ['running', 'stopped', 'paused', 'start_pending', 'stop_pending', 'continue_pending', 'pause_pending', 'unknown']),
                'start_type' => self::enum($s['start_type'] ?? null, ['automatic', 'automatic_delayed', 'manual', 'disabled', 'boot', 'system', 'unknown']),
            ]),
            'network' => [
                'server_host' => self::str($net['server_host'] ?? null, 200),
                'dns_ok' => self::bool($net['dns_ok'] ?? null),
                'dns_ms' => self::int($net['dns_ms'] ?? null, 0, 600000),
                'tcp_ok' => self::bool($net['tcp_ok'] ?? null),
                'tcp_ms' => self::int($net['tcp_ms'] ?? null, 0, 600000),
            ],
            'events' => self::rows($raw['events'] ?? null, self::MAX_EVENTS, fn (array $e): array => [
                'log' => self::str($e['log'] ?? null, 40),
                'source' => self::str($e['source'] ?? null, 120),
                'event_id' => self::int($e['event_id'] ?? null, 0, 4294967295),
                'level' => self::enum($e['level'] ?? null, self::LEVELS),
                'count' => self::int($e['count'] ?? null, 0, 100000000),
                'last_at' => self::date($e['last_at'] ?? null),
                'message' => self::str($e['message'] ?? null, self::MESSAGE_MAX),
            ]),
            'agent_log' => self::rows($raw['agent_log'] ?? null, self::MAX_LOG, fn (array $l): array => [
                'at' => self::date($l['at'] ?? null),
                'level' => self::enum($l['level'] ?? null, self::LOG_LEVELS),
                'message' => self::str($l['message'] ?? null, self::MESSAGE_MAX),
            ]),
            'protection' => self::summary($raw['protection'] ?? null),
            'printing' => self::summary($raw['printing'] ?? null),
            'errors' => self::rows($raw['errors'] ?? null, self::MAX_ERRORS, fn (array $e): array => [
                'section' => self::str($e['section'] ?? null, 40),
                'message' => self::str($e['message'] ?? null, 200),
            ]),
        ];
    }

    /** Text safe to show and store: no control characters, secrets removed, at most $max characters. */
    public static function text(mixed $value, int $max): string
    {
        $s = is_scalar($value) ? (string) $value : '';
        if (! mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8'); // invalid bytes become "?"
        }
        $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
        $s = self::redact($s);

        return mb_substr(trim($s), 0, $max);
    }

    /** Removes values that look like secrets (the same kinds the agent removes). */
    public static function redact(string $s): string
    {
        $s = preg_replace('/\b(password|passwd|pwd|pass|token|secret|apikey|api_key|api-key|key)\s*[=:]\s*("[^"]*"|\'[^\']*\'|[^\s;,&]+)/i', '$1=***', $s) ?? $s;
        $s = preg_replace('/\b(authorization\s*[:=]\s*)(bearer|basic)?\s*[A-Za-z0-9._~+\/=-]+/i', '$1***', $s) ?? $s;
        $s = preg_replace('/\bbearer\s+[A-Za-z0-9._~+\/=-]{8,}/i', 'Bearer ***', $s) ?? $s;
        $s = preg_replace('/[A-Za-z0-9+\/=_-]{32,}/', '***', $s) ?? $s;

        return $s;
    }

    private static function str(mixed $value, int $max): ?string
    {
        if (! is_scalar($value) || is_bool($value)) {
            return null;
        }
        $t = self::text($value, $max);

        return $t === '' ? null : $t;
    }

    /** @return list<string> */
    private static function strings(mixed $value, int $limit, int $max): array
    {
        $out = [];
        foreach (is_array($value) ? array_slice(array_values($value), 0, $limit) : [] as $item) {
            $s = self::str($item, $max);
            if ($s !== null) {
                $out[] = $s;
            }
        }

        return $out;
    }

    private static function int(mixed $value, int $min, int $max): ?int
    {
        if (is_bool($value) || ! is_numeric($value)) {
            return null;
        }

        return (int) max($min, min($max, (float) $value));
    }

    private static function float(mixed $value, float $min, float $max): ?float
    {
        if (is_bool($value) || ! is_numeric($value)) {
            return null;
        }

        return round(max($min, min($max, (float) $value)), 1);
    }

    private static function bool(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }

    private static function date(mixed $value): ?string
    {
        if (! is_string($value) || $value === '' || strlen($value) > 40) {
            return null;
        }
        try {
            return Carbon::parse($value)->utc()->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    /** @param list<string> $allowed */
    private static function enum(mixed $value, array $allowed): ?string
    {
        $v = is_string($value) ? strtolower(trim($value)) : '';

        return in_array($v, $allowed, true) ? $v : null;
    }

    /** @return array<string,mixed> */
    private static function arr(mixed $value): array
    {
        return is_array($value) && ! array_is_list($value) ? $value : [];
    }

    /**
     * @param  callable(array<string,mixed>):array<string,mixed>  $map
     * @return list<array<string,mixed>>
     */
    private static function rows(mixed $value, int $limit, callable $map): array
    {
        $out = [];
        foreach (is_array($value) ? array_slice(array_values($value), 0, $limit) : [] as $row) {
            if (is_array($row)) {
                $out[] = $map($row);
            }
        }

        return $out;
    }

    /**
     * A small free-form summary (protection, printing): scalar values only, at most MAX_SUMMARY_KEYS keys, nothing nested, null when empty.
     *
     * @return array<string,scalar|null>|null
     */
    private static function summary(mixed $value): ?array
    {
        if (! is_array($value) || array_is_list($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (count($out) >= self::MAX_SUMMARY_KEYS) {
                break;
            }
            $k = preg_replace('/[^A-Za-z0-9_.-]/', '', (string) $key) ?? '';
            if ($k === '' || strlen($k) > 60) {
                continue;
            }
            if (is_bool($item) || is_int($item)) {
                $out[$k] = $item;
            } elseif (is_float($item)) {
                $out[$k] = round($item, 2);
            } elseif (is_string($item)) {
                $out[$k] = self::text($item, 200);
            }
        }

        return $out === [] ? null : $out;
    }
}
