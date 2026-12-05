<?php

namespace App\Integrations\Support;

use Closure;
use InvalidArgumentException;

/**
 * SSRF guard for connectors that call an administrator-supplied URL.
 *
 * - https only, no embedded credentials.
 * - The host is resolved here and every address must be public. Loopback, link-local (incl. cloud metadata
 *   169.254.169.254), unspecified and reserved ranges are always refused. RFC1918/ULA private ranges are refused
 *   unless the administrator explicitly allows private targets for that instance (an internal collector is legitimate).
 * - The caller pins the vetted IP for the actual request (CURLOPT_RESOLVE) so DNS cannot change between check and use,
 *   and must not follow redirects.
 */
final class SafeUrl
{
    /** @var Closure(string):array<int,string>|null */
    private static ?Closure $resolver = null;

    /**
     * Test hook: replace DNS resolution. Pass null to restore.
     */
    public static function useResolver(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * @return array{url:string,host:string,port:int,ip:string}
     */
    public static function vet(string $url, bool $allowPrivate = false): array
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            throw new InvalidArgumentException('The address must be an https:// URL.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Credentials in the URL are not allowed; use the secret fields.');
        }
        $host = trim((string) $parts['host'], '[]');
        $port = (int) ($parts['port'] ?? 443);
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Invalid port.');
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : self::resolve($host);
        if ($ips === []) {
            throw new InvalidArgumentException("The host [{$host}] does not resolve.");
        }
        foreach ($ips as $ip) {
            self::assertAllowed($ip, $allowPrivate);
        }

        return ['url' => $url, 'host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    public static function assertAllowed(string $ip, bool $allowPrivate): void
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('Unresolvable address.');
        }
        $packed = inet_pton($ip);
        // Map ::ffff:a.b.c.d onto IPv4 so the IPv4 rules apply.
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            $ip = (string) inet_ntop(substr($packed, 12));
        }

        $reserved = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) === false
            || str_starts_with($ip, '127.') || str_starts_with($ip, '169.254.') || str_starts_with($ip, '0.')
            || $ip === '::1' || $ip === '::' || str_starts_with(strtolower($ip), 'fe80:');
        if ($reserved) {
            throw new InvalidArgumentException('Loopback, link-local and reserved addresses are not allowed.');
        }

        $private = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false;
        if ($private && ! $allowPrivate) {
            throw new InvalidArgumentException('Private network addresses are blocked unless "allow private network" is enabled for this connector.');
        }
    }

    /**
     * @return array<int,string>
     */
    private static function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            return (self::$resolver)($host);
        }
        $ips = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ips[] = $record['ip'] ?? $record['ipv6'] ?? null;
        }
        if ($ips === []) {
            $v4 = gethostbyname($host);
            if ($v4 !== $host) {
                $ips[] = $v4;
            }
        }

        return array_values(array_filter($ips));
    }
}
