<?php

namespace App\Integrations\Support;

use Closure;
use InvalidArgumentException;

/**
 * Vetting of the base URL of an AI model server.
 *
 * Unlike webhooks, a local model server is normally on this machine or the LAN (Ollama on http://localhost:11434), so http, loopback and private
 * addresses are allowed. What stays blocked: URL credentials, other schemes, the unspecified address, link-local ranges (cloud metadata
 * 169.254.169.254, fe80::/10) and multicast/reserved space. Redirects are never followed by the caller.
 */
final class LlmEndpoint
{
    /** @var Closure(string):array<int,string>|null */
    private static ?Closure $resolver = null;

    public static function useResolver(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /** @return string the normalised base URL without trailing slash */
    public static function vet(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host'])) {
            throw new InvalidArgumentException('The base URL must start with http:// or https://.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('The base URL must not contain a user name or password. Use the API key field.');
        }
        $host = trim((string) $parts['host'], '[]');
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (self::$resolver ? (self::$resolver)($host) : (gethostbynamel($host) ?: []));
        if ($addresses === []) {
            throw new InvalidArgumentException("The host \"{$host}\" cannot be resolved.");
        }
        foreach ($addresses as $ip) {
            if (self::forbidden($ip)) {
                throw new InvalidArgumentException("The address {$ip} is not allowed for an AI model server (link-local, metadata, unspecified or reserved).");
            }
        }

        return rtrim(trim($url), '/');
    }

    private static function forbidden(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return true;
        }
        if ($ip === '0.0.0.0' || $ip === '::' || $ip === '::ffff:0:0') {
            return true;
        }
        if (str_contains($ip, ':')) {
            $packed = inet_pton($ip);
            $first = ord($packed[0]);
            $second = ord($packed[1]);

            return ($first === 0xfe && ($second & 0xc0) === 0x80) || $first === 0xff; // fe80::/10, multicast
        }
        $o = array_map('intval', explode('.', $ip));

        return ($o[0] === 169 && $o[1] === 254) || $o[0] >= 224 || $o[0] === 0;
    }
}
