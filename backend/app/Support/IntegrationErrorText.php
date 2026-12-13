<?php

namespace App\Support;

/**
 * Turns the raw failure text of an integration test (PHP stream errors, cURL errors) into a short sentence an administrator
 * can act on. The technical text is returned too, so the page can keep it behind a "Technical detail" disclosure.
 */
final class IntegrationErrorText
{
    /**
     * @return array{plain:string,detail:?string}
     */
    public static function explain(string $message): array
    {
        $message = trim((string) preg_replace('/\s+/', ' ', $message));
        // cURL appends a documentation link to every error.
        $clean = trim((string) preg_replace('/\s*\(see https?:\/\/curl\.se\/[^)]*\)\.?/i', '', $message));

        $plain = null;
        // "Reached HOST on port N." carries the address, so it cannot be a dictionary phrase: the sentence is fixed, the address stays as detail.
        if (preg_match('/^Reached \S+ on port \d+\.?$/', $clean)) {
            return ['plain' => 'The server answered on that port.', 'detail' => $clean];
        }
        if (preg_match('/^Could not reach the directory server /', $clean)) {
            $plain = 'The directory server could not be reached. Check the address, the port, the firewall and DNS.';
        } elseif (preg_match('/^The directory refused the bind account/', $clean)) {
            $plain = 'The directory server answered but refused the bind account. Check the bind user name and password.';
        } elseif (preg_match('/getaddrinfo|php_network_getaddresses|Name or service not known|No such host|Could not resolve host|cURL error 6\b/i', $clean)) {
            $plain = 'The server name could not be found. Check the host name and the DNS settings.';
        } elseif (preg_match('/Connection refused|actively refused|cURL error 7\b/i', $clean)) {
            $plain = 'The server refused the connection. Check the port and that the service is running.';
        } elseif (preg_match('/timed out|timeout|cURL error 28\b|Operation timed out/i', $clean)) {
            $plain = 'The server did not answer in time. Check the address, the port and the firewall.';
        } elseif (preg_match('/SSL|TLS|certificate|cURL error (35|51|58|60)\b/i', $clean)) {
            $plain = 'The secure connection could not be set up. Check the encryption setting and the certificate of the server.';
        } elseif (preg_match('/authenticat|\b535\b|\b401\b|\b403\b|Unauthori[sz]ed|Access denied|Login failed/i', $clean)) {
            $plain = 'The server rejected the user name or password.';
        } elseif (preg_match('/Network is unreachable|No route to host|cURL error 5\d?\b|stream_socket_client|Failed to connect|Could not connect/i', $clean)) {
            $plain = 'The server could not be reached. Check the address, the port and the network.';
        }

        if ($plain === null) {
            return ['plain' => $clean, 'detail' => null];
        }

        return ['plain' => $plain, 'detail' => $clean !== '' ? $clean : null];
    }
}
