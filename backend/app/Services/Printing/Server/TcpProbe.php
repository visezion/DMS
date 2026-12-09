<?php

namespace App\Services\Printing\Server;

use App\Integrations\Support\SafeUrl;
use Closure;
use InvalidArgumentException;

/**
 * "Can DMS reach host:port?" for print-server health. The host goes through the same SSRF guard as the other connectors
 * (loopback, link-local and reserved addresses always refused, private ones only when allowed), then a plain TCP connect is made
 * to the vetted address. Nothing is sent.
 */
final class TcpProbe
{
    /** @var Closure(string,int,float):bool|null */
    private static ?Closure $connector = null;

    /** Test hook: replace the socket connect (ip, port, timeout) => reachable. Pass null to restore. */
    public static function useConnector(?Closure $connector): void
    {
        self::$connector = $connector;
    }

    /**
     * @return array{ok:bool,message:string}
     */
    public static function check(string $host, int $port, bool $allowPrivate, float $timeout = 5.0): array
    {
        try {
            $target = SafeUrl::vet('https://'.$host.':'.$port, $allowPrivate);
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
        $ip = $target['ip'];
        if (self::$connector !== null) {
            $ok = (bool) (self::$connector)($ip, $port, $timeout);
        } else {
            $errno = 0;
            $errstr = '';
            $socket = @stream_socket_client('tcp://'.(str_contains($ip, ':') ? '['.$ip.']' : $ip).':'.$port, $errno, $errstr, $timeout);
            $ok = is_resource($socket);
            if ($ok) {
                fclose($socket);
            }
        }

        return $ok
            ? ['ok' => true, 'message' => 'Reached '.$host.' on port '.$port.'.']
            : ['ok' => false, 'message' => 'Could not connect to '.$host.' on port '.$port.'.'];
    }
}
