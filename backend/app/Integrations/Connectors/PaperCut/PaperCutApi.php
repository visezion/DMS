<?php

namespace App\Integrations\Connectors\PaperCut;

use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Support\SafeUrl;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use XMLReader;

/**
 * Read-only client for a customer-run PaperCut server (DMS ships no PaperCut files). https only, through the SSRF guard (vetted address pinned with
 * CURLOPT_RESOLVE, redirects refused, 2 MB response cap). The XML-RPC token travels only in the request body and the health key only in the
 * Authorization header; neither ever appears in a URL or an error message.
 */
final class PaperCutApi
{
    /** The only XML-RPC methods DMS may call: both are read only. */
    public const ALLOWED_METHODS = ['api.getTotalUsers', 'api.isUserExists'];

    public const HEALTH_PATHS = ['/api/health/application-server/status', '/api/health/printers'];

    public const MAX_RESPONSE = 2097152;

    private const XMLRPC_PATH = '/rpc/api/xmlrpc';

    /**
     * @param  list<string|int>  $params  after the token
     */
    public function call(ConnectorContext $context, string $method, array $params = []): mixed
    {
        if (! in_array($method, self::ALLOWED_METHODS, true)) {
            throw new RuntimeException('This PaperCut method is not allowed.');
        }
        $token = (string) $context->secret('xmlrpc_token', '');
        if ($token === '') {
            throw new RuntimeException('No PaperCut XML-RPC token is saved.');
        }
        $body = self::encodeCall($method, array_merge([$token], $params));
        $r = $this->request($context, 'POST', self::XMLRPC_PATH, ['Content-Type' => 'text/xml; charset=utf-8', 'Accept' => 'text/xml'], $body);
        if (in_array($r['status'], [401, 403], true)) {
            throw new RuntimeException('PaperCut refused the XML-RPC token or the health key. Check them in the connector.');
        }
        if ($r['status'] !== 200) {
            throw new RuntimeException('PaperCut did not answer the API call (HTTP '.$r['status'].').');
        }

        return self::decodeResponse($r['body']);
    }

    /**
     * @return array<mixed>
     */
    public function health(ConnectorContext $context, string $path): array
    {
        if (! in_array($path, self::HEALTH_PATHS, true)) {
            throw new RuntimeException('This PaperCut health endpoint is not allowed.');
        }
        $key = (string) $context->secret('health_key', '');
        if ($key === '') {
            throw new RuntimeException('No PaperCut health key is saved.');
        }
        $r = $this->request($context, 'GET', $path, ['Authorization' => $key, 'Accept' => 'application/json'], null);
        if (in_array($r['status'], [401, 403], true)) {
            throw new RuntimeException('PaperCut refused the XML-RPC token or the health key. Check them in the connector.');
        }
        if ($r['status'] !== 200) {
            throw new RuntimeException('PaperCut did not answer the health call (HTTP '.$r['status'].').');
        }
        $json = json_decode($r['body'], true);

        return is_array($json) ? $json : [];
    }

    /**
     * @param  array<string,string>  $headers
     * @return array{status:int,body:string}
     */
    private function request(ConnectorContext $context, string $method, string $path, array $headers, ?string $body): array
    {
        $host = trim((string) $context->config('server_host', ''));
        if ($host === '' || ! preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,62})(?:\.[A-Za-z0-9-]{1,63})*$/', $host)) {
            throw new RuntimeException('The PaperCut server address is not valid.');
        }
        $port = (int) $context->config('api_port', 9192);
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('The PaperCut API port is not valid.');
        }
        try {
            $target = SafeUrl::vet("https://{$host}:{$port}{$path}", (bool) $context->config('allow_private_network', true));
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException($e->getMessage());
        }
        $curl = [];
        if (defined('CURLOPT_RESOLVE')) {
            $ip = str_contains($target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'];
            $curl[CURLOPT_RESOLVE] = ["{$target['host']}:{$target['port']}:{$ip}"];
        }
        $caFile = null;
        $verify = true;
        $ca = trim((string) $context->config('ca_pem', ''));
        if ($ca !== '') {
            if (! str_contains($ca, '-----BEGIN CERTIFICATE-----') || strlen($ca) > 65536) {
                throw new RuntimeException('The CA certificate is not valid PEM.');
            }
            $caFile = tempnam(sys_get_temp_dir(), 'pcca');
            if ($caFile === false || file_put_contents($caFile, $ca."\n") === false) {
                throw new RuntimeException('Could not prepare the CA certificate.');
            }
            $verify = $caFile;
        }
        try {
            $request = Http::withHeaders($headers)->withOptions(['allow_redirects' => false, 'curl' => $curl, 'verify' => $verify])->timeout(20)->connectTimeout(8);
            $response = $body !== null
                ? $request->withBody($body, $headers['Content-Type'] ?? 'text/xml')->send($method, $target['url'])
                : $request->send($method, $target['url']);
        } catch (Throwable $e) {
            // Plain words only: no library text, no URL, no secret (the raw message is never shown).
            throw new RuntimeException(self::plainReachError($e->getMessage()));
        } finally {
            if ($caFile !== null) {
                @unlink($caFile);
            }
        }
        $status = $response->status();
        if ($status >= 300 && $status < 400) {
            throw new RuntimeException('PaperCut answered with a redirect, which DMS does not follow.');
        }
        $text = $response->body();
        if (strlen($text) > self::MAX_RESPONSE) {
            throw new RuntimeException('The PaperCut answer is too large.');
        }

        return ['status' => $status, 'body' => $text];
    }

    /** One fixed sentence per kind of connection failure (each one is a phrase the page translator knows). */
    public static function plainReachError(string $raw): string
    {
        $m = strtolower($raw);

        return match (true) {
            str_contains($m, 'curl error 28'), str_contains($m, 'timed out'), str_contains($m, 'timeout') => 'PaperCut did not answer in time. Check the address, the API port and the firewall.',
            str_contains($m, 'curl error 60:'), str_contains($m, 'curl error 35:'), str_contains($m, 'curl error 51:'), str_contains($m, 'curl error 58:'), str_contains($m, 'ssl'), str_contains($m, 'certificate') => 'The certificate of the PaperCut server is not trusted. Paste the CA certificate that signed it, or check the address.',
            str_contains($m, 'curl error 6:'), str_contains($m, 'resolve host') => 'The PaperCut server name could not be found. Check the address.',
            str_contains($m, 'curl error 7:'), str_contains($m, 'failed to connect'), str_contains($m, 'connection refused') => 'DMS could not connect to the PaperCut server. Check the address, the API port and the firewall.',
            default => 'DMS could not reach the PaperCut server. Check the address, the API port and the firewall.',
        };
    }

    private function scrub(ConnectorContext $context, string $message): string
    {
        foreach (['xmlrpc_token', 'health_key'] as $name) {
            $v = (string) $context->secret($name, '');
            if (strlen($v) >= 4) {
                $message = str_replace($v, '***', $message);
            }
        }

        return $message;
    }

    /**
     * @param  list<string|int>  $params
     */
    public static function encodeCall(string $method, array $params): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><methodCall><methodName>'.self::esc($method).'</methodName><params>';
        foreach ($params as $p) {
            $xml .= is_int($p) ? '<param><value><int>'.$p.'</int></value></param>' : '<param><value><string>'.self::esc((string) $p).'</string></value></param>';
        }

        return $xml.'</params></methodCall>';
    }

    private static function esc(string $s): string
    {
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s) ?? '';

        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * Decode a methodResponse. Refuses DOCTYPE/entities, never fetches anything from the network.
     */
    public static function decodeResponse(string $xml): mixed
    {
        if (strlen($xml) > self::MAX_RESPONSE) {
            throw new RuntimeException('The PaperCut answer is too large.');
        }
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new RuntimeException('The PaperCut answer was refused (DOCTYPE is not allowed).');
        }
        $reader = new XMLReader;
        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            if (! $reader->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_NOCDATA)) {
                throw new RuntimeException('The PaperCut answer is not valid XML.');
            }
            $root = null;
            $stack = [];
            $guard = 0;
            while ($reader->read()) {
                if (++$guard > 200000) {
                    throw new RuntimeException('The PaperCut answer is too complex.');
                }
                switch ($reader->nodeType) {
                    case XMLReader::DOC_TYPE:
                    case XMLReader::ENTITY_REF:
                    case XMLReader::ENTITY:
                        throw new RuntimeException('The PaperCut answer was refused (DOCTYPE is not allowed).');
                    case XMLReader::ELEMENT:
                        $node = ['name' => $reader->localName, 'text' => '', 'children' => []];
                        $empty = $reader->isEmptyElement;
                        if (count($stack) > 40) {
                            throw new RuntimeException('The PaperCut answer is nested too deeply.');
                        }
                        if ($empty) {
                            if ($stack === []) {
                                $root = $node;
                            } else {
                                $stack[count($stack) - 1]['children'][] = $node;
                            }
                        } else {
                            $stack[] = $node;
                        }
                        break;
                    case XMLReader::TEXT:
                    case XMLReader::CDATA:
                    case XMLReader::SIGNIFICANT_WHITESPACE:
                        if ($stack !== []) {
                            $stack[count($stack) - 1]['text'] .= $reader->value;
                        }
                        break;
                    case XMLReader::END_ELEMENT:
                        $done = array_pop($stack);
                        if ($stack === []) {
                            $root = $done;
                        } else {
                            $stack[count($stack) - 1]['children'][] = $done;
                        }
                        break;
                }
            }
            if (libxml_get_errors() !== [] || $root === null || $stack !== []) {
                throw new RuntimeException('The PaperCut answer is not valid XML.');
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
        if ($root['name'] !== 'methodResponse') {
            throw new RuntimeException('The PaperCut answer is not an XML-RPC response.');
        }
        $first = $root['children'][0] ?? null;
        if (! is_array($first)) {
            throw new RuntimeException('The PaperCut answer is empty.');
        }
        if ($first['name'] === 'fault') {
            $v = self::value($first['children'][0] ?? null, 0);
            $msg = is_array($v) && isset($v['faultString']) && is_string($v['faultString']) ? $v['faultString'] : 'fault';
            throw new RuntimeException('PaperCut refused the call: '.mb_substr(preg_replace('/\s+/', ' ', $msg) ?? '', 0, 200));
        }
        if ($first['name'] !== 'params') {
            throw new RuntimeException('The PaperCut answer is not an XML-RPC response.');
        }

        return self::value($first['children'][0]['children'][0] ?? null, 0);
    }

    /**
     * @param  array{name:string,text:string,children:array<mixed>}|null  $value  a <value> node
     */
    private static function value(?array $value, int $depth): mixed
    {
        if ($value === null || $value['name'] !== 'value' || $depth > 20) {
            throw new RuntimeException('The PaperCut answer has an unexpected value.');
        }
        $t = $value['children'][0] ?? null;
        if ($t === null) {
            return $value['text']; // untyped value is a string
        }

        switch ($t['name']) {
            case 'string':
                return $t['text'];
            case 'int':
            case 'i4':
            case 'i8':
                return (int) trim($t['text']);
            case 'boolean':
                return trim($t['text']) === '1';
            case 'double':
                return (float) trim($t['text']);
            case 'nil':
                return null;
            case 'dateTime.iso8601':
            case 'base64':
                return $t['text'];
            case 'array':
                $out = [];
                foreach (($t['children'][0]['children'] ?? []) as $item) {
                    $out[] = self::value($item, $depth + 1);
                }

                return $out;
            case 'struct':
                $out = [];
                foreach ($t['children'] as $member) {
                    $name = null;
                    $val = null;
                    foreach ($member['children'] as $part) {
                        if ($part['name'] === 'name') {
                            $name = $part['text'];
                        } elseif ($part['name'] === 'value') {
                            $val = self::value($part, $depth + 1);
                        }
                    }
                    if (is_string($name)) {
                        $out[$name] = $val;
                    }
                }

                return $out;
        }
        throw new RuntimeException('The PaperCut answer has an unsupported value type.');
    }
}
