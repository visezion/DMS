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
 * Zabbix (AGPL-3.0 from version 7, run by the customer): READ-ONLY, API use only. DMS calls the documented JSON-RPC API (apiinfo.version, host.get) with a
 * bearer token to show host availability. Nothing of Zabbix is bundled or linked, and nothing is written to it.
 */
final class ZabbixConnector implements Connector
{
    public function __construct(private readonly NetworkApi $api)
    {
    }

    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'zabbix',
            name: 'Zabbix (host availability, read only)',
            description: 'Shows whether the hosts Zabbix monitors are reachable, next to the DMS Network pages. Read only: DMS never changes anything in Zabbix. You run Zabbix yourself; DMS only calls its API (it never bundles Zabbix).',
            category: 'network',
            capabilities: ['network_status'],
            schema: [
                'type' => 'object',
                'required' => ['server_url', 'api_token'],
                'additionalProperties' => false,
                'properties' => [
                    'server_url' => ['type' => 'string', 'title' => 'Zabbix address', 'format' => 'https-uri', 'maxLength' => 300, 'x-order' => 1, 'x-placeholder' => 'https://zabbix.example.org', 'x-help' => 'The address of the Zabbix web interface (without /api_jsonrpc.php). Must be https.'],
                    'api_token' => ['type' => 'string', 'title' => 'API token (read only)', 'maxLength' => 200, 'x-secret' => true, 'x-order' => 2, 'x-help' => 'Create an API token for a user with read-only access to the hosts. Stored encrypted, never shown again.'],
                    'allow_private_network' => ['type' => 'boolean', 'title' => 'Zabbix is on a private network address', 'default' => true, 'x-order' => 3],
                ],
            ],
        );
    }

    public function health(ConnectorContext $context): Health
    {
        $start = microtime(true);
        try {
            $version = $this->rpc($context, 'apiinfo.version', []);

            return Health::ok('Reached Zabbix '.(is_string($version) ? $version : '').'.', (int) round((microtime(true) - $start) * 1000));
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
     * @return list<array{name:string,ip:?string,status:string,source:string}>
     */
    public function devices(ConnectorContext $context): array
    {
        $hosts = $this->rpc($context, 'host.get', ['output' => ['host', 'name', 'status'], 'selectInterfaces' => ['ip', 'available'], 'limit' => 2000]);
        $out = [];
        foreach (is_array($hosts) ? $hosts : [] as $h) {
            if (! is_array($h)) {
                continue;
            }
            $iface = is_array($h['interfaces'][0] ?? null) ? $h['interfaces'][0] : [];
            $out[] = [
                'name' => mb_substr((string) ($h['name'] ?? $h['host'] ?? ''), 0, 190),
                'ip' => isset($iface['ip']) && is_string($iface['ip']) && $iface['ip'] !== '' ? $iface['ip'] : null,
                'status' => ((int) ($iface['available'] ?? 0)) === 1 ? 'up' : (((int) ($iface['available'] ?? 0)) === 2 ? 'down' : 'unknown'),
                'source' => 'zabbix',
            ];
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>|list<mixed>  $params
     */
    private function rpc(ConnectorContext $context, string $method, array $params): mixed
    {
        $token = (string) $context->secret('api_token', '');
        if ($token === '' && $method !== 'apiinfo.version') {
            throw new RuntimeException('No API token is saved.');
        }
        $headers = ['Content-Type' => 'application/json-rpc'];
        if ($method !== 'apiinfo.version') {
            $headers['Authorization'] = 'Bearer '.$token;
        }
        $r = $this->api->send($context, 'POST', '/api_jsonrpc.php', $headers, ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params, 'id' => 1]);
        if ($r['status'] !== 200 || ! is_array($r['body'])) {
            throw new RuntimeException('Zabbix did not answer the API call (HTTP '.$r['status'].').');
        }
        if (isset($r['body']['error'])) {
            throw new RuntimeException('Zabbix refused the call: '.mb_substr((string) ($r['body']['error']['data'] ?? $r['body']['error']['message'] ?? 'error'), 0, 200));
        }

        return $r['body']['result'] ?? null;
    }
}
