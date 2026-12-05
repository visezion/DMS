<?php

namespace App\Services\Network;

/** Vocabulary of the Network module: job types, statuses, and the small address helpers every part shares. */
final class NetworkRules
{
    public const JOB_DISCOVER = 'network_discover';
    public const JOB_SNMP_POLL = 'network_snmp_poll';
    public const JOB_TYPES = [self::JOB_DISCOVER, self::JOB_SNMP_POLL];

    public const STATUS_UNKNOWN = 'unknown';
    public const STATUS_ENROLLED = 'enrolled';
    public const STATUS_IGNORED = 'ignored';
    public const STATUS_ASSET = 'asset';

    public const PERM_VIEW = 'network.view';
    public const PERM_MANAGE = 'network.manage';
    public const PERM_PROBE = 'network.probe';

    /** Network jobs are started by a person on the Network pages (or by the scheduler that person configured), never by AI or the generic job endpoint. */
    public static function isNetworkJobType(?string $type): bool
    {
        return in_array(strtolower(trim((string) $type)), self::JOB_TYPES, true);
    }

    /** A poll that fails is shown as failed; repeating it blindly would only repeat credential attempts against a switch. */
    public static function disablesAutoRetry(?string $type): bool
    {
        return self::isNetworkJobType($type);
    }

    /** AA-BB-CC-DD-EE-FF or null. Rejects zero, broadcast and multicast addresses: they identify no device. */
    public static function normalizeMac(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $hex = strtoupper((string) preg_replace('/[^0-9A-Fa-f]/', '', $value));
        if (strlen($hex) !== 12 || $hex === '000000000000' || $hex === 'FFFFFFFFFFFF') {
            return null;
        }
        if ((hexdec(substr($hex, 0, 2)) & 1) === 1) {
            return null;
        }

        return implode('-', str_split($hex, 2));
    }

    public static function ipToInt(string $ip): ?int
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }

        return (int) sprintf('%u', ip2long($ip));
    }

    public static function intToIp(int $value): string
    {
        return long2ip($value) ?: '0.0.0.0';
    }

    /** A usable unicast IPv4 address (not unspecified, loopback, link-local, multicast or broadcast). */
    public static function isUsableIpv4(string $ip): bool
    {
        $n = self::ipToInt($ip);
        if ($n === null) {
            return false;
        }

        return $n !== 0 && ($n >> 24) !== 127 && ($n >> 16) !== ((169 << 8) | 254) && ($n >> 28) < 14;
    }

    public static function isPrivateIpv4(string $ip): bool
    {
        $n = self::ipToInt($ip);
        if ($n === null) {
            return false;
        }

        return ($n >> 24) === 10 || ($n >> 20) === ((172 << 4) | 1) || ($n >> 16) === ((192 << 8) | 168) || ($n >> 22) === ((100 << 2) | 1);
    }
}
