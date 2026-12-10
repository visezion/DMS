<?php

namespace App\Integrations\Connectors;

use App\Integrations\Connectors\PaperCut\PaperCutApi;
use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Outcome;
use App\Services\Printing\PrintingRules;
use Throwable;

/**
 * PaperCut (customer-run, own licence): READ ONLY. DMS ships no PaperCut files and you need your own licence; it calls the documented XML-RPC and health
 * APIs to show server status and to check that a username exists. A tenant has at most one papercut instance (ConnectorManager::create).
 */
final class PaperCutConnector implements Connector
{
    public function __construct(private readonly PaperCutApi $api)
    {
    }

    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'papercut',
            name: 'PaperCut (print accounting, read only)',
            description: 'Shows the status of your PaperCut server next to the DMS Printing pages and lets DMS point PCs at it. Read only: DMS never changes anything in PaperCut. You run PaperCut with your own licence; DMS ships no PaperCut files.',
            category: 'printing',
            capabilities: ['print_accounting'],
            schema: [
                'type' => 'object',
                'required' => ['server_host', 'licence_confirmed'],
                'additionalProperties' => false,
                'properties' => [
                    'server_host' => ['type' => 'string', 'title' => 'PaperCut server address', 'maxLength' => 253, 'pattern' => PrintingRules::HOST_STRICT, 'x-pattern-message' => 'Must be a host name or IPv4 address (no https://, no port).', 'x-order' => 1, 'x-placeholder' => 'papercut.example.org', 'x-help' => 'Host name or IPv4 address of the PaperCut application server. No https:// and no port.'],
                    'server_name' => ['type' => 'string', 'title' => 'Name PCs use (optional)', 'maxLength' => 253, 'pattern' => '^[A-Za-z0-9](?:[A-Za-z0-9-]{0,62})(?:\.[A-Za-z0-9-]{1,63})*$', 'x-pattern-message' => 'Must be a host name.', 'x-order' => 2, 'x-help' => 'The server name written into the PaperCut client config on PCs. Leave empty to use the address above.'],
                    'client_port' => ['type' => 'integer', 'title' => 'Client port', 'default' => 9191, 'minimum' => 1, 'maximum' => 65535, 'x-order' => 3, 'x-help' => 'The port PaperCut clients connect to (default 9191).'],
                    'api_port' => ['type' => 'integer', 'title' => 'API port (https)', 'default' => 9192, 'minimum' => 1, 'maximum' => 65535, 'x-order' => 4, 'x-help' => 'The https port of the PaperCut web interface and API (default 9192).'],
                    'ca_pem' => ['type' => 'string', 'title' => 'CA certificate (PEM, optional)', 'maxLength' => 65536, 'x-rows' => 6, 'x-order' => 5, 'x-help' => 'Only needed when the PaperCut server uses a certificate from your own CA. Paste the CA certificate (public part only).'],
                    'allow_private_network' => ['type' => 'boolean', 'title' => 'PaperCut is on a private network address', 'default' => true, 'x-order' => 6],
                    'licence_confirmed' => ['type' => 'boolean', 'const' => true, 'title' => 'I confirm my organization has its own PaperCut licence', 'x-order' => 7, 'x-help' => 'DMS does not include or sell PaperCut. This must be ticked to save.'],
                    'xmlrpc_token' => ['type' => 'string', 'title' => 'XML-RPC authentication token', 'maxLength' => 200, 'x-secret' => true, 'x-order' => 8, 'x-help' => 'The PaperCut "auth.webservices.auth-token" value. Stored encrypted, never shown again.'],
                    'health_key' => ['type' => 'string', 'title' => 'Health API key', 'maxLength' => 200, 'x-secret' => true, 'x-order' => 9, 'x-help' => 'The PaperCut health monitoring API key. Stored encrypted, never shown again.'],
                ],
            ],
        );
    }

    public function health(ConnectorContext $context): Health
    {
        $start = microtime(true);
        try {
            $this->api->health($context, '/api/health/application-server/status');
            $users = $this->api->call($context, 'api.getTotalUsers');

            return Health::ok('Reached PaperCut'.(is_int($users) ? ' ('.$users.' users).' : '.'), (int) round((microtime(true) - $start) * 1000));
        } catch (Throwable $e) {
            return Health::failed($e->getMessage());
        }
    }

    public function test(ConnectorContext $context): Outcome
    {
        $health = $this->health($context);

        return $health->ok ? Outcome::delivered($health->message) : Outcome::failed((string) $health->message, false);
    }
}
