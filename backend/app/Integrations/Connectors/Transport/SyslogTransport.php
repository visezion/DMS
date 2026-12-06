<?php

namespace App\Integrations\Connectors\Transport;

interface SyslogTransport
{
    /**
     * @throws \Throwable when the collector cannot be reached
     */
    public function probe(string $protocol, string $host, int $port, bool $verifyPeer): void;

    /**
     * @param  string  $frame  already framed for the protocol (UDP datagram, or octet-counted for TCP/TLS)
     *
     * @throws \Throwable
     */
    public function send(string $protocol, string $host, int $port, string $frame, bool $verifyPeer): void;
}
