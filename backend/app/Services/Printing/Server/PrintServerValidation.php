<?php

namespace App\Services\Printing\Server;

/**
 * The shared print validation rules (docs/strategy/PRINTING.md, "Validation"), local to the server-side queue stream until
 * App\Services\Printing\PrintingRules is merged; keep the patterns identical.
 */
final class PrintServerValidation
{
    public const HOST = '/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,62})(?:\.[A-Za-z0-9-]{1,63})*$/D';
    public const QUEUE = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/D';
    private const IPP_PATH = '/^\/[A-Za-z0-9._\/-]{0,200}$/D';
    /** Description and location: letters, digits and a few separators only; no quotes, backslashes, control characters. */
    public const TEXT = '/^[\p{L}\p{N}][\p{L}\p{N} ._,:()+#\/-]{0,119}$/Du';

    public static function queue(string $queue): bool
    {
        return preg_match(self::QUEUE, $queue) === 1;
    }

    public static function host(string $host): bool
    {
        return preg_match(self::HOST, $host) === 1;
    }

    public static function text(string $text): bool
    {
        return preg_match(self::TEXT, $text) === 1;
    }

    /**
     * ipp:// or ipps:// (host, optional port, optional path) or socket://host:port. No userinfo, query or fragment.
     */
    public static function deviceUri(string $uri): bool
    {
        if (strlen($uri) > 300 || preg_match('/^(ipps?|socket):\/\/([^\/:?#@]*)(?::(\d{1,5}))?(\/[^?#@]*)?$/D', $uri, $m) !== 1) {
            return false;
        }
        $scheme = $m[1];
        $port = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null;
        $path = $m[4] ?? '';
        if (! self::host($m[2]) || ($port !== null && ($port < 1 || $port > 65535))) {
            return false;
        }
        if ($scheme === 'socket') {
            return $port !== null && $path === '';
        }

        return $path === '' || preg_match(self::IPP_PATH, $path) === 1;
    }
}
