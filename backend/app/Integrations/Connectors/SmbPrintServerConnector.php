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
 * SMB print server: Samba with CUPS (manageable over SSH) or a Windows print server (not managed by DMS). PCs get its shares as
 * per-machine connections (\\host\queue). Health is a TCP connect to SMB port 445 after the SSRF checks; nothing is sent.
 */
final class SmbPrintServerConnector implements Connector
{
    public const SMB_PORT = 445;

    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'smb_print_server',
            name: 'SMB print server (Samba or Windows)',
            description: 'A Samba print server with CUPS, or a Windows print server. DMS deploys its shared printers to PCs as \\\\server\\queue connections. For Samba with CUPS DMS can also create and remove queues over SSH. You run the server yourself.',
            category: 'printing',
            capabilities: ['print_server'],
            schema: [
                'type' => 'object',
                'required' => ['host'],
                'additionalProperties' => false,
                'properties' => array_merge([
                    'host' => ['type' => 'string', 'title' => 'Print server address', 'maxLength' => 253, 'pattern' => PrintingRules::HOST_STRICT, 'x-pattern-message' => 'Must be a host name or IPv4 address (no https://, no port).', 'x-order' => 1, 'x-placeholder' => 'print.example.org', 'x-help' => 'Host name or IPv4 address of the print server, as the PCs reach it.'],
                    'cups_backend' => ['type' => 'boolean', 'title' => 'Samba with CUPS (queues can be managed)', 'default' => true, 'x-order' => 2, 'x-help' => 'On: Samba with CUPS, manageable over SSH. Off: a Windows print server, which DMS does not manage.'],
                    'allow_private_network' => ['type' => 'boolean', 'title' => 'The print server is on a private network address', 'default' => true, 'x-order' => 3],
                    'smb_user' => ['type' => 'string', 'title' => 'Account to list the shared printers (optional)', 'maxLength' => 100, 'pattern' => '^[^\\r\\n\\\\\\x00]*(\\\\[^\\r\\n\\\\\\x00]*)?$', 'x-order' => 4, 'x-placeholder' => 'DOMAIN\\user', 'x-help' => 'Windows print servers usually need an account to list their shared printers. Use DOMAIN\\user or user@domain. Empty: DMS tries without signing in. A read-only account is enough; DMS only reads the list.'],
                    'smb_password' => ['type' => 'string', 'title' => 'Account password (optional)', 'maxLength' => 200, 'x-secret' => true, 'x-order' => 5, 'x-help' => 'Stored encrypted, never shown again and never written to logs.'],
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
        if ((bool) $context->config('ssh_enabled', false) && ! (bool) $context->config('cups_backend', true)) {
            return Health::failed('SSH queue management needs Samba with CUPS; turn SSH off for a Windows print server.');
        }
        $problems = PrintServerSsh::problems($context);
        if ($problems !== []) {
            return Health::failed($problems[0]);
        }
        $r = TcpProbe::check($host, self::SMB_PORT, (bool) $context->config('allow_private_network', true));

        return $r['ok'] ? Health::ok($r['message'], (int) round((microtime(true) - $start) * 1000)) : Health::failed($r['message']);
    }

    public function test(ConnectorContext $context): Outcome
    {
        $health = $this->health($context);

        return $health->ok ? Outcome::delivered($health->message) : Outcome::failed((string) $health->message, false);
    }
}
