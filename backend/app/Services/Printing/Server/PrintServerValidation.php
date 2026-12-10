<?php

namespace App\Services\Printing\Server;

use App\Services\Printing\PrintingRules;

/**
 * The print validation rules used for queue management on a print server. Host, queue and IPP address rules come from
 * App\Services\Printing\PrintingRules (one source of truth, docs/strategy/PRINTING.md, "Validation"); only the text rules
 * (description, location) and socket:// belong here.
 */
final class PrintServerValidation
{
    /** Description and location: letters, digits and a few separators only; no quotes, backslashes, control characters. */
    public const TEXT = '/^[\p{L}\p{N}][\p{L}\p{N} ._,:()+#\/-]{0,119}$/Du';

    public static function queue(string $queue): bool
    {
        return PrintingRules::queue($queue);
    }

    public static function host(string $host): bool
    {
        return PrintingRules::host($host);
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
        if ($scheme === 'socket') {
            return PrintingRules::host($m[2]) && $port !== null && $port >= 1 && $port <= 65535 && $path === '';
        }

        // An address without a path is fine for a device; the shared IPP rule wants one, so test it with "/".
        return PrintingRules::ippUrl($scheme.'://'.$m[2].($port !== null ? ':'.$port : '').($path === '' ? '/' : $path));
    }
}
