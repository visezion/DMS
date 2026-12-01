<?php

namespace App\Integrations\Connectors\Remote;

use App\Integrations\Support\SafeUrl;
use InvalidArgumentException;
use RuntimeException;

/**
 * A minimal RFC 6455 client (text frames, client masking) over a TLS stream, enough for one request/response on the
 * MeshCentral control channel. The target is vetted by SafeUrl and the vetted address is the one connected to.
 * Not exercised by the unit tests (no network); see docs/strategy/REMOTE_SUPPORT.md for what to verify against a real server.
 */
final class WebSocketMeshControl implements MeshControl
{
    public function request(string $wssUrl, array $headers, array $request, string $expectAction, bool $allowPrivate, int $timeoutSeconds = 15): array
    {
        $httpsUrl = preg_replace('#^wss://#i', 'https://', $wssUrl) ?? $wssUrl;
        try {
            $target = SafeUrl::vet($httpsUrl, $allowPrivate);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException($e->getMessage());
        }
        $parts = parse_url($httpsUrl);
        $path = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
        $ip = str_contains($target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'];
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $target['host'], 'SNI_enabled' => true, 'SNI_server_name' => $target['host']]]);
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client("tls://{$ip}:{$target['port']}", $errno, $errstr, $timeoutSeconds, STREAM_CLIENT_CONNECT, $context);
        if (! is_resource($socket)) {
            throw new RuntimeException('Could not connect to MeshCentral: '.($errstr !== '' ? $errstr : 'connection failed').'. For a self-signed certificate, install the issuing certificate authority on the DMS server.');
        }
        stream_set_timeout($socket, $timeoutSeconds);
        try {
            $key = base64_encode(random_bytes(16));
            $lines = ["GET {$path} HTTP/1.1", "Host: {$target['host']}".($target['port'] !== 443 ? ':'.$target['port'] : ''), 'Upgrade: websocket', 'Connection: Upgrade', "Sec-WebSocket-Key: {$key}", 'Sec-WebSocket-Version: 13'];
            foreach ($headers as $name => $value) {
                $lines[] = preg_replace('/[\r\n]/', '', $name.': '.$value);
            }
            fwrite($socket, implode("\r\n", $lines)."\r\n\r\n");
            $head = '';
            while (! str_contains($head, "\r\n\r\n")) {
                $chunk = fgets($socket, 4096);
                if ($chunk === false) {
                    throw new RuntimeException('MeshCentral closed the connection during the handshake.');
                }
                $head .= $chunk;
                if (strlen($head) > 16384) {
                    throw new RuntimeException('Unexpected MeshCentral handshake.');
                }
            }
            if (! preg_match('#^HTTP/1\.1 101#', $head)) {
                throw new RuntimeException('MeshCentral refused the sign-in (check the account or the login key).');
            }
            $this->send($socket, (string) json_encode($request, JSON_UNESCAPED_SLASHES));
            $deadline = microtime(true) + $timeoutSeconds;
            while (microtime(true) < $deadline) {
                $text = $this->receive($socket);
                if ($text === null) {
                    break;
                }
                $msg = json_decode($text, true);
                if (! is_array($msg) || ($msg['action'] ?? null) !== $expectAction) {
                    continue;
                }
                if (isset($request['responseid'], $msg['responseid']) && $msg['responseid'] !== $request['responseid']) {
                    continue;
                }

                return $msg;
            }
            throw new RuntimeException('MeshCentral did not answer in time.');
        } finally {
            @fclose($socket);
        }
    }

    /** @param resource $socket */
    private function send($socket, string $payload): void
    {
        $len = strlen($payload);
        $frame = chr(0x81);
        if ($len < 126) {
            $frame .= chr(0x80 | $len);
        } elseif ($len < 65536) {
            $frame .= chr(0x80 | 126).pack('n', $len);
        } else {
            $frame .= chr(0x80 | 127).pack('J', $len);
        }
        $mask = random_bytes(4);
        $masked = '';
        for ($i = 0; $i < $len; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }
        fwrite($socket, $frame.$mask.$masked);
    }

    /** @param resource $socket */
    private function receive($socket): ?string
    {
        $message = '';
        while (true) {
            $h = $this->readExact($socket, 2);
            if ($h === null) {
                return null;
            }
            $opcode = ord($h[0]) & 0x0F;
            $fin = (ord($h[0]) & 0x80) !== 0;
            $len = ord($h[1]) & 0x7F;
            if ($len === 126) {
                $len = unpack('n', (string) $this->readExact($socket, 2))[1] ?? 0;
            } elseif ($len === 127) {
                $len = unpack('J', (string) $this->readExact($socket, 8))[1] ?? 0;
            }
            if ($len > 8 * 1024 * 1024) {
                return null;
            }
            $data = $len > 0 ? $this->readExact($socket, $len) : '';
            if ($data === null) {
                return null;
            }
            if ($opcode === 0x8) {
                return null;
            }
            if ($opcode === 0x9) { // ping: answer with an empty masked pong
                fwrite($socket, chr(0x8A).chr(0x80).random_bytes(4));

                continue;
            }
            if ($opcode === 0x1 || $opcode === 0x0) {
                $message .= $data;
                if ($fin) {
                    return $message;
                }
            }
        }
    }

    /** @param resource $socket */
    private function readExact($socket, int $n): ?string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = fread($socket, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $buf .= $chunk;
        }

        return $buf;
    }
}
