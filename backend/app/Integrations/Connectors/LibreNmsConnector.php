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
 * LibreNMS (GPL-3.0, run by the customer): READ-ONLY. DMS only calls its documented REST API (GET /api/v0/devices) to show whether the devices LibreNMS
 * monitors are up. Nothing is written to LibreNMS, nothing of LibreNMS is bundled or linked: API use only.
 */
final class LibreNmsConnector implements Connector
{
    public function __construct(private readonly NetworkApi $api)
    {
    }

    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'librenms',
            name: 'LibreNMS (device status, read only)',
            description: 'Shows the up/down status of the devices LibreNMS monitors next to the DMS Network pages. Read only: DMS never changes anything in LibreNMS. You run LibreNMS yourself; DMS only calls its API.',
            category: 'network',
            capabilities: ['network_status'],
            schema: [
                'type' => 'object',
                'required' => ['server_url', 'api_token'],
                'additionalProperties' => false,
                'properties' => [
                    'server_url' => ['type' => 'string', 'title' => 'LibreNMS address', 'format' => 'https-uri', 'maxLength' => 300, 'x-order' => 1, 'x-placeholder' => 'https://librenms.example.org'],
                    'api_token' => ['type' => 'string', 'title' => 'API token (read only)', 'maxLength' => 200, 'x-secret' => true, 'x-order' => 2, 'x-help' => 'Create a token for a read-only user in LibreNMS. Stored encrypted, never shown again.'],
                    'allow_private_network' => ['type' => 'boolean', 'title' => 'LibreNMS is on a private network address', 'default' => true, 'x-order' => 3],
                ],
            ],
        );
    }

    public function health(ConnectorContext $context): Health
    {
        $start = microtime(true);
        try {
            $count = count($this->devices($context));

            return Health::ok("Signed in to LibreNMS; {$count} device(s) listed.", (int) round((microtime(true) - $start) * 1000));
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
        $token = (string) $context->secret('api_token', '');
        if ($token === '') {
            throw new RuntimeException('No API token is saved.');
        }
        $r = $this->api->send($context, 'GET', '/api/v0/devices', ['X-Auth-Token' => $token]);
        if ($r['status'] === 401 || $r['status'] === 403) {
            throw new RuntimeException('LibreNMS refused the API token (HTTP '.$r['status'].').');
        }
        if ($r['status'] !== 200 || ! is_array($r['body']) || ! is_array($r['body']['devices'] ?? null)) {
            throw new RuntimeException('LibreNMS did not return a device list (HTTP '.$r['status'].').');
        }
        $out = [];
        foreach (array_slice($r['body']['devices'], 0, 2000) as $d) {
            if (! is_array($d)) {
                continue;
            }
            $out[] = [
                'name' => mb_substr((string) ($d['sysName'] ?? $d['hostname'] ?? ''), 0, 190),
                'ip' => isset($d['ip']) && is_string($d['ip']) ? $d['ip'] : (isset($d['hostname']) && filter_var($d['hostname'], FILTER_VALIDATE_IP) ? (string) $d['hostname'] : null),
                'status' => ((int) ($d['status'] ?? -1)) === 1 ? 'up' : (((int) ($d['status'] ?? -1)) === 0 ? 'down' : 'unknown'),
                'source' => 'librenms',
            ];
        }

        return $out;
    }
}
