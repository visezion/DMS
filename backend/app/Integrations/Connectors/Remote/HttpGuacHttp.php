<?php

namespace App\Integrations\Connectors\Remote;

use App\Integrations\Support\SafeUrl;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * HTTPS through the SSRF guard (resolved address pinned, redirects not followed), same rules as the webhook connector.
 */
final class HttpGuacHttp implements GuacHttp
{
    public function send(string $method, string $url, array $headers, ?array $json, ?array $form, bool $allowPrivate): array
    {
        try {
            $target = SafeUrl::vet($url, $allowPrivate);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException($e->getMessage());
        }
        $curl = [];
        if (defined('CURLOPT_RESOLVE')) {
            $ip = str_contains($target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'];
            $curl[CURLOPT_RESOLVE] = ["{$target['host']}:{$target['port']}:{$ip}"];
        }
        try {
            $request = Http::withHeaders($headers)->withOptions(['allow_redirects' => false, 'curl' => $curl])->timeout(15)->acceptJson();
            $response = match (true) {
                $form !== null => $request->asForm()->send(strtoupper($method), $target['url'], ['form_params' => $form]),
                $json !== null => $request->asJson()->send(strtoupper($method), $target['url'], ['json' => $json]),
                default => $request->send(strtoupper($method), $target['url']),
            };
        } catch (Throwable $e) {
            throw new RuntimeException('Could not reach Guacamole: '.$e->getMessage());
        }
        $body = json_decode($response->body(), true);

        return ['status' => $response->status(), 'body' => is_array($body) ? $body : null];
    }
}
