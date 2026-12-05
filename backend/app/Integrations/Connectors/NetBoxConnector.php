<?php

namespace App\Integrations\Connectors;

use App\Integrations\Connectors\Network\NetworkApi;
use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Outcome;
use RuntimeException;
use Throwable;

/**
 * NetBox (Apache-2.0, run by the customer) as the IPAM source of truth through its REST API (/api/ipam/prefixes/, /api/ipam/ip-addresses/).
 * DMS pulls prefixes into its subnet list and pushes the subnets and addresses its agents have seen (App\Services\Network\NetBoxSync).
 * It never deletes anything in NetBox. DMS does not ship NetBox.
 */
final class NetBoxConnector implements Connector
{
    public function __construct(private readonly NetworkApi $api)
    {
    }

    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'netbox',
            name: 'NetBox (IP address management)',
            description: 'Keeps NetBox and the DMS Network pages in step: prefixes from NetBox become subnets in DMS, and the subnets and addresses the agents have seen can be pushed to NetBox. You run NetBox yourself (free, Apache-2.0); DMS never deletes anything in it.',
            category: 'network',
            capabilities: ['ipam'],
            schema: [
                'type' => 'object',
                'required' => ['server_url', 'api_token'],
                'additionalProperties' => false,
                'properties' => [
                    'server_url' => ['type' => 'string', 'title' => 'NetBox address', 'format' => 'https-uri', 'maxLength' => 300, 'x-order' => 1, 'x-placeholder' => 'https://netbox.example.org', 'x-help' => 'The address you open NetBox at. Must be https.'],
                    'api_token' => ['type' => 'string', 'title' => 'API token', 'maxLength' => 200, 'x-secret' => true, 'x-order' => 2, 'x-help' => 'Create a token in NetBox for a dedicated user that may read and write IPAM prefixes and IP addresses. Stored encrypted, never shown again.'],
                    'push_addresses' => ['type' => 'boolean', 'title' => 'Also push the addresses DMS has seen', 'default' => false, 'x-order' => 3, 'x-help' => 'Off: only prefixes are synchronised. On: up to 200 recently seen addresses are added to NetBox per sync (existing ones are left alone).'],
                    'allow_private_network' => ['type' => 'boolean', 'title' => 'NetBox is on a private network address', 'default' => true, 'x-order' => 4],
                ],
            ],
        );
    }

    public function health(ConnectorContext $context): Health
    {
        $start = microtime(true);
        try {
            $r = $this->call($context, 'GET', '/api/status/');
            $version = (string) ($r['netbox-version'] ?? 'unknown');

            return Health::ok('Signed in to NetBox '.$version.'.', (int) round((microtime(true) - $start) * 1000));
        } catch (Throwable $e) {
            return Health::failed($e->getMessage());
        }
    }

    public function test(ConnectorContext $context): Outcome
    {
        $health = $this->health($context);

        return $health->ok ? Outcome::delivered($health->message) : Outcome::failed((string) $health->message, false);
    }

    /**
     * @param  array<string,mixed>|null  $json
     * @return array<mixed>
     */
    public function call(ConnectorContext $context, string $method, string $path, ?array $json = null): array
    {
        $token = (string) $context->secret('api_token', '');
        if ($token === '') {
            throw new RuntimeException('No API token is saved.');
        }
        $r = $this->api->send($context, $method, $path, ['Authorization' => 'Token '.$token], $json);
        if ($r['status'] === 401 || $r['status'] === 403) {
            throw new RuntimeException('NetBox refused the API token (HTTP '.$r['status'].'). Check the token and its permissions.');
        }
        if ($r['status'] < 200 || $r['status'] >= 300) {
            $detail = is_array($r['body']) ? mb_substr(json_encode($r['body']), 0, 200) : '';
            throw new RuntimeException('NetBox answered HTTP '.$r['status'].($detail !== '' ? ': '.$detail : '.'));
        }

        return is_array($r['body']) ? $r['body'] : [];
    }

    /**
     * All pages of a list endpoint, at most $maxPages.
     *
     * @return list<array<string,mixed>>
     */
    public function all(ConnectorContext $context, string $path, int $maxPages = 10): array
    {
        $rows = [];
        $next = $path.(str_contains($path, '?') ? '&' : '?').'limit=200';
        for ($i = 0; $i < $maxPages && $next !== null; $i++) {
            $page = $this->call($context, 'GET', $next);
            foreach ((array) ($page['results'] ?? []) as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
            $link = isset($page['next']) && is_string($page['next']) ? $page['next'] : null;
            // follow only the path and query of the next link: the host stays the one the administrator configured
            $next = $link !== null ? (parse_url($link, PHP_URL_PATH).'?'.parse_url($link, PHP_URL_QUERY)) : null;
        }

        return $rows;
    }
}
