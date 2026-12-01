<?php

namespace App\Integrations\Connectors;

use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\ConnectorEvent;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Outcome;
use App\Integrations\Contracts\WebhookSink;
use App\Integrations\Support\SafeUrl;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * Generic HTTPS webhook. The body is JSON; headers carry an HMAC-SHA256 signature the receiver can verify:
 *
 *   X-DMS-Timestamp: unix seconds
 *   X-DMS-Signature: sha256=hex(hmac_sha256(secret, "<timestamp>.<body>"))
 *   X-DMS-Event / X-DMS-Delivery: event type / unique event id (use it to de-duplicate retries)
 */
final class WebhookConnector implements Connector, WebhookSink
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'webhook',
            name: 'Webhook (HTTPS)',
            description: 'Posts each event as signed JSON to an HTTPS address you choose (chat bridges, ticketing, your own automation).',
            category: 'automation',
            capabilities: ['webhook_sink'],
            schema: [
                'type' => 'object',
                'required' => ['url'],
                'additionalProperties' => false,
                'properties' => [
                    'url' => ['type' => 'string', 'title' => 'Webhook URL', 'format' => 'https-uri', 'maxLength' => 2000, 'x-placeholder' => 'https://hooks.example.org/dms', 'x-order' => 1],
                    'signing_secret' => ['type' => 'string', 'title' => 'Signing secret', 'x-secret' => true, 'minLength' => 16, 'maxLength' => 200, 'x-help' => 'Used to sign every request (HMAC-SHA256). Use at least 16 random characters; the receiver verifies the signature.', 'x-order' => 2],
                    'allow_private_network' => ['type' => 'boolean', 'title' => 'Allow private network addresses', 'default' => false, 'x-help' => 'Tick only if the receiver is on your internal network. Loopback and link-local addresses are always blocked.', 'x-order' => 3],
                    'timeout_seconds' => ['type' => 'integer', 'title' => 'Timeout (seconds)', 'minimum' => 1, 'maximum' => 30, 'default' => 10, 'x-order' => 4],
                ],
            ],
        );
    }

    public static function sign(string $secret, string $timestamp, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public function health(ConnectorContext $context): Health
    {
        // No request is sent (an arbitrary receiver may not like unexpected calls); the target is only vetted.
        try {
            SafeUrl::vet((string) $context->config('url'), (bool) $context->config('allow_private_network', false));
        } catch (InvalidArgumentException $e) {
            return Health::failed($e->getMessage());
        }

        return Health::ok('Address is valid and resolves to an allowed host. Use Test to send a sample event.');
    }

    public function test(ConnectorContext $context): Outcome
    {
        return $this->post($context, new ConnectorEvent(
            'test-'.bin2hex(random_bytes(4)),
            'integration.test',
            'info',
            'DMS test event',
            'This is a test event from DMS.',
            [],
            now()->toIso8601String(),
        ));
    }

    public function post(ConnectorContext $context, ConnectorEvent $event): Outcome
    {
        try {
            $target = SafeUrl::vet((string) $context->config('url'), (bool) $context->config('allow_private_network', false));
        } catch (InvalidArgumentException $e) {
            return Outcome::failed($e->getMessage(), false);
        }

        $body = json_encode($event->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) time();
        $headers = [
            'User-Agent' => 'DMS-Webhook/1',
            'X-DMS-Event' => $event->type,
            'X-DMS-Delivery' => $event->id,
            'X-DMS-Timestamp' => $timestamp,
        ];
        $secret = (string) $context->secret('signing_secret', '');
        if ($secret !== '') {
            $headers['X-DMS-Signature'] = self::sign($secret, $timestamp, $body);
        }

        $curl = [];
        if (defined('CURLOPT_RESOLVE')) {
            // Pin the vetted address so DNS cannot rebind between the check and the connection.
            $ip = str_contains($target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'];
            $curl[CURLOPT_RESOLVE] = ["{$target['host']}:{$target['port']}:{$ip}"];
        }

        try {
            $response = Http::withHeaders($headers)
                ->withOptions(['allow_redirects' => false, 'curl' => $curl])
                ->timeout(max(1, min(30, (int) $context->config('timeout_seconds', 10))))
                ->withBody($body, 'application/json')
                ->post($target['url']);
        } catch (Throwable $e) {
            return Outcome::failed('Webhook request failed: '.$e->getMessage());
        }

        $status = $response->status();
        if ($status >= 200 && $status < 300) {
            return Outcome::delivered("HTTP {$status}");
        }
        // 4xx (other than timeout/rate limit) will not succeed on retry; redirects are refused on purpose.
        $retryable = $status >= 500 || in_array($status, [408, 425, 429], true);

        return Outcome::failed("Receiver answered HTTP {$status}.", $retryable);
    }
}
