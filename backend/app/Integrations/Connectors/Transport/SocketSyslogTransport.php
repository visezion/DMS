<?php

namespace App\Integrations\Connectors\Transport;

use RuntimeException;

final class SocketSyslogTransport implements SyslogTransport
{
    public function probe(string $protocol, string $host, int $port, bool $verifyPeer): void
    {
        if ($protocol === 'udp') {
            // UDP is connectionless: the best honest check is that the collector name resolves.
            if (filter_var($host, FILTER_VALIDATE_IP) === false && gethostbyname($host) === $host) {
                throw new RuntimeException("Host [{$host}] does not resolve.");
            }

            return;
        }
        $this->close($this->open($protocol, $host, $port, $verifyPeer));
    }

    public function send(string $protocol, string $host, int $port, string $frame, bool $verifyPeer): void
    {
        $socket = $this->open($protocol, $host, $port, $verifyPeer);
        $written = @fwrite($socket, $frame);
        $this->close($socket);
        if ($written === false || $written < strlen($frame)) {
            throw new RuntimeException('Could not write the whole message to the collector.');
        }
    }

    /**
     * @return resource
     */
    private function open(string $protocol, string $host, int $port, bool $verifyPeer)
    {
        $scheme = $protocol === 'tls' ? 'tls' : ($protocol === 'udp' ? 'udp' : 'tcp');
        $target = (str_contains($host, ':') ? "[{$host}]" : $host);
        $context = stream_context_create($scheme === 'tls' ? ['ssl' => ['verify_peer' => $verifyPeer, 'verify_peer_name' => $verifyPeer, 'peer_name' => $host]] : []);
        $socket = @stream_socket_client("{$scheme}://{$target}:{$port}", $errno, $error, 5, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new RuntimeException("Cannot connect to {$host}:{$port} ({$error})");
        }
        stream_set_timeout($socket, 5);

        return $socket;
    }

    /**
     * @param  resource  $socket
     */
    private function close($socket): void
    {
        @fclose($socket);
    }
}
