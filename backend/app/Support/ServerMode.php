<?php

namespace App\Support;

use Illuminate\Support\Facades\URL;

/**
 * The server mode chosen in the Ubuntu server menu (sudo dms-setup > Configure Integrations > Server mode, or
 * `dmsctl mode testing|production`), stored as DMS_SERVER_MODE in the server's .env.
 *
 *  - testing:    plain HTTP only, for a test server. Session cookies are not marked secure (they would never be sent over
 *                HTTP, and sign-in would fail) and the dashboard address uses http://.
 *  - production: HTTPS only. nginx redirects every HTTP request to HTTPS; here session cookies are always secure, the
 *                dashboard address always uses https:// and generated links are forced to https.
 *  - not set:    older installations: nothing is changed (the .env and Settings values apply as before).
 *
 * It is applied after the database-backed settings (Settings > HTTPS app URL), so the mode the server runs in always wins.
 */
final class ServerMode
{
    public const TESTING = 'testing';

    public const PRODUCTION = 'production';

    /** testing, production, or '' when no mode was chosen (installations made before server modes existed). */
    public static function current(): string
    {
        $mode = strtolower(trim((string) config('dms.server_mode', '')));

        return in_array($mode, [self::TESTING, self::PRODUCTION], true) ? $mode : '';
    }

    public static function isProduction(): bool
    {
        return self::current() === self::PRODUCTION;
    }

    public static function isTesting(): bool
    {
        return self::current() === self::TESTING;
    }

    /**
     * @param  string  $envUrl  APP_URL from .env, read before the database settings replaced it (dmsctl writes it with
     *                          the scheme and port that match the mode).
     */
    public static function apply(string $envUrl): void
    {
        $mode = self::current();
        if ($mode === '') {
            return;
        }

        $effective = (string) config('app.url', '');
        if ($mode === self::PRODUCTION) {
            config([
                'app.url' => self::urlFor('https', $effective, $envUrl),
                'session.secure' => true,
            ]);
            URL::forceScheme('https');

            return;
        }

        config([
            'app.url' => self::urlFor('http', $effective, $envUrl),
            'session.secure' => false,
        ]);
    }

    /**
     * The address with the mode's scheme: the effective address when it already has it, else the .env address when it has
     * it and names the same host (it carries the right port), else the effective address with the scheme switched.
     */
    public static function urlFor(string $scheme, string $effective, string $envUrl): string
    {
        $effective = trim($effective);
        $envUrl = trim($envUrl);
        if ($effective === '') {
            $effective = $envUrl;
        }
        if (self::schemeOf($effective) === $scheme) {
            return $effective;
        }
        if (self::schemeOf($envUrl) === $scheme && self::hostOf($envUrl) !== '' && self::hostOf($envUrl) === self::hostOf($effective)) {
            return $envUrl;
        }

        return self::withScheme($effective, $scheme);
    }

    /** Switches the scheme and drops the port: the HTTP and HTTPS ports of a server differ. The path stays. */
    public static function withScheme(string $url, string $scheme): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host']) || $parts['host'] === '') {
            return $url;
        }
        $host = str_contains($parts['host'], ':') && ! str_starts_with($parts['host'], '[') ? '['.$parts['host'].']' : $parts['host'];

        return $scheme.'://'.$host.($parts['path'] ?? '');
    }

    private static function schemeOf(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_SCHEME));
    }

    private static function hostOf(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST));
    }
}
