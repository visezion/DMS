<?php

namespace App\Integrations\Connectors;

use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Outcome;
use App\Services\Printing\PrintingRules;
use App\Services\Printing\Server\PrintServerSsh;
use App\Services\Printing\Server\TcpProbe;

/**
 * CUPS print server (Apache-2.0, run by the customer; nothing of CUPS is bundled). Printers on it reach PCs as IPP printers
 * (ipps://host:631/printers/queue). With the optional SSH block DMS can also list, create and remove queues (lpadmin group, no sudo).
 * Health is a TCP connect to the IPP port after the SSRF checks; nothing is sent.
 */
final class CupsConnector implements Connector
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'cups',
            name: 'CUPS print server',
            description: 'A CUPS print server of your organization. DMS deploys its queues to PCs as IPP printers and, if you turn on SSH, can create and remove queues on it. You run CUPS yourself; DMS bundles nothing.',
            category: 'printing',
            capabilities: ['print_server'],
            schema: [
                'type' => 'object',
                'required' => ['host'],
                'additionalProperties' => false,
                'properties' => array_merge([
                    'host' => ['type' => 'string', 'title' => 'Print server address', 'maxLength' => 253, 'pattern' => PrintingRules::HOST_STRICT, 'x-pattern-message' => 'Must be a host name or IPv4 address (no https://, no port).', 'x-order' => 1, 'x-placeholder' => 'print.example.org', 'x-help' => 'Host name or IPv4 address of the CUPS server, as the PCs reach it.'],
                    'ipp_port' => ['type' => 'integer', 'title' => 'IPP port', 'minimum' => 1, 'maximum' => 65535, 'default' => 631, 'x-order' => 2],
                    'use_tls' => ['type' => 'boolean', 'title' => 'Use encrypted IPP (ipps)', 'default' => true, 'x-order' => 3, 'x-help' => 'On only if the PCs trust the CUPS certificate (a CA certificate below, or a certificate from your own CA). Otherwise printing over ipps fails. Off prints over ipp://, which is not encrypted.'],
                    'ca_pem' => ['type' => 'string', 'title' => 'CA certificate (optional)', 'maxLength' => 16000, 'x-order' => 4, 'x-rows' => 6, 'x-help' => 'PEM of the CA that signed the CUPS certificate, if PCs do not already trust it. A certificate is public: this is not a secret.'],
                    'allow_private_network' => ['type' => 'boolean', 'title' => 'The print server is on a private network address', 'default' => true, 'x-order' => 5],
                ], PrintServerSsh::schemaFields(20)),
            ],
        );
    }

    public function health(ConnectorContext $context): Health
    {
        $start = microtime(true);
        $host = trim((string) $context->config('host'));
        if (! PrintingRules::host($host)) {
            return Health::failed('The print server address is not a valid host name.');
        }
        $problems = PrintServerSsh::problems($context);
        if ($problems !== []) {
            return Health::failed($problems[0]);
        }
        $port = (int) $context->config('ipp_port', 631);
        $r = TcpProbe::check($host, $port, (bool) $context->config('allow_private_network', true));

        return $r['ok'] ? Health::ok($r['message'], (int) round((microtime(true) - $start) * 1000)) : Health::failed($r['message']);
    }

    public function test(ConnectorContext $context): Outcome
    {
        $health = $this->health($context);

        return $health->ok ? Outcome::delivered($health->message) : Outcome::failed((string) $health->message, false);
    }
}
