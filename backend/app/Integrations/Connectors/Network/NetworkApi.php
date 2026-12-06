<?php

namespace App\Integrations\Connectors\Network;

use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Support\SafeUrl;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * One JSON HTTP call to an external network system (NetBox, LibreNMS, Zabbix). https only, through the SSRF guard (resolved address pinned, redirects
 * not followed). The secret travels only in the request header or body and never appears in an error message.
 */
final class NetworkApi
{
    /**
     * @param  array<string,string>  $headers
     * @param  array<string,mixed>|null  $json
     * @return array{status:int,body:array<mixed>|null}
     */
    public function send(ConnectorContext $context, string $method, string $path, array $headers = [], ?array $json = null): array
    {
        $base = rtrim((string) $context->config('server_url', ''), '/');
        $url = $base.'/'.ltrim($path, '/');
        try {
            $target = SafeUrl::vet($url, (bool) $context->config('allow_private_network', true));
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException($e->getMessage());
        }
        $curl = [];
        if (defined('CURLOPT_RESOLVE')) {
            $ip = str_contains($target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'];
            $curl[CURLOPT_RESOLVE] = ["{$target['host']}:{$target['port']}:{$ip}"];
        }
        try {
            $request = Http::withHeaders($headers)->withOptions(['allow_redirects' => false, 'curl' => $curl])->timeout(20)->acceptJson();
            $response = $json !== null
                ? $request->asJson()->send(strtoupper($method), $target['url'], ['json' => $json])
                : $request->send(strtoupper($method), $target['url']);
        } catch (Throwable $e) {
            throw new RuntimeException('Could not reach the server: '.preg_replace('/\s+/', ' ', mb_substr($e->getMessage(), 0, 200)));
        }
        $body = json_decode($response->body(), true);

        return ['status' => $response->status(), 'body' => is_array($body) ? $body : null];
    }
}
