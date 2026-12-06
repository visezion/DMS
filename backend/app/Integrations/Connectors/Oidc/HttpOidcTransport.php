<?php

namespace App\Integrations\Connectors\Oidc;

use App\Integrations\Support\SafeUrl;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * HTTPS only through the SSRF guard: the target is resolved and vetted, the vetted address is pinned for the request and
 * redirects are not followed (the same rules as the webhook connector).
 */
final class HttpOidcTransport implements OidcTransport
{
    public function getJson(string $url, bool $allowPrivate): array
    {
        $response = $this->send('get', $url, [], [], $allowPrivate);

        return $this->decode($response->status(), $response->body(), true);
    }

    public function postForm(string $url, array $form, array $headers, bool $allowPrivate): array
    {
        $response = $this->send('post', $url, $form, $headers, $allowPrivate);

        return $this->decode($response->status(), $response->body(), false);
    }

    /**
     * @param  array<string,string>  $form
     * @param  array<string,string>  $headers
     */
    private function send(string $method, string $url, array $form, array $headers, bool $allowPrivate)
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
            $request = Http::withHeaders($headers)->withOptions(['allow_redirects' => false, 'curl' => $curl])->timeout(10)->acceptJson();

            return $method === 'get' ? $request->get($target['url']) : $request->asForm()->post($target['url'], $form);
        } catch (Throwable $e) {
            throw new RuntimeException('Could not reach the identity provider: '.$e->getMessage());
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function decode(int $status, string $body, bool $strict): array
    {
        $json = json_decode($body, true);
        if (! is_array($json)) {
            throw new RuntimeException('The identity provider answered HTTP '.$status.' without a JSON body.');
        }
        if ($strict && ($status < 200 || $status >= 300)) {
            throw new RuntimeException('The identity provider answered HTTP '.$status.'.');
        }

        return $json;
    }
}
