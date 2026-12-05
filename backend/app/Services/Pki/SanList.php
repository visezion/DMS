<?php

namespace App\Services\Pki;

use InvalidArgumentException;

/**
 * Validated hostnames and IP addresses for certificate subject alternative names. Nothing outside this list can reach
 * the OpenSSL configuration text, so a value can never inject extension lines.
 */
final class SanList
{
    /**
     * @param  array<int,string>|string  $input  newline/comma/space separated text or list of hosts, IPs or URLs
     * @return array<int,array{type:string,value:string}>
     */
    public static function parse(array|string $input): array
    {
        $items = is_array($input) ? $input : preg_split('/[\s,;]+/', trim($input));
        $out = [];
        foreach ($items as $item) {
            $item = trim((string) $item);
            if ($item === '') {
                continue;
            }
            if (str_contains($item, '://')) {
                $item = self::hostOfUrl($item);
            }
            $item = trim($item, '[]');
            $key = strtolower($item);
            if (filter_var($item, FILTER_VALIDATE_IP)) {
                $out[$key] = ['type' => 'IP', 'value' => $item];
            } elseif (self::validHostname($key)) {
                $out[$key] = ['type' => 'DNS', 'value' => $key];
            } else {
                throw new InvalidArgumentException("'{$item}' is not a valid host name or IP address.");
            }
        }
        if ($out === []) {
            throw new InvalidArgumentException('At least one host name or IP address is required.');
        }
        if (count($out) > 25) {
            throw new InvalidArgumentException('At most 25 host names / IP addresses are supported.');
        }

        return array_values($out);
    }

    public static function hostOfUrl(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($parts === false || ! in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            throw new InvalidArgumentException("'{$url}' is not a valid http(s) URL.");
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException("'{$url}' must not contain credentials, a query string or a fragment.");
        }
        $path = (string) ($parts['path'] ?? '');
        if ($path !== '' && $path !== '/') {
            throw new InvalidArgumentException("'{$url}' must be the server root (no path).");
        }

        return (string) $parts['host'];
    }

    public static function validHostname(string $host): bool
    {
        if ($host === '' || strlen($host) > 253) {
            return false;
        }
        foreach (explode('.', $host) as $label) {
            if (! preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)$/', $label)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int,array{type:string,value:string}>  $sans
     */
    public static function toConfigLine(array $sans): string
    {
        return implode(',', array_map(fn (array $s): string => $s['type'].':'.$s['value'], $sans));
    }
}
