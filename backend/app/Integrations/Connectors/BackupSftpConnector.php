<?php

namespace App\Integrations\Connectors;

use App\Integrations\Connectors\Backup\BackupNames;
use App\Integrations\Connectors\Backup\SftpClient;
use App\Integrations\Contracts\BackupTarget;
use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Outcome;
use Throwable;

/**
 * Backup target over SFTP. Needs the optional MIT-licensed library phpseclib3 (`composer require phpseclib/phpseclib`), which DMS does not
 * bundle; without it the connector says so and nothing else is affected. The server host key is pinned by fingerprint.
 */
final class BackupSftpConnector implements Connector, BackupTarget
{
    public function __construct(private readonly SftpClient $client)
    {
    }

    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'backup_sftp',
            name: 'Backups: SFTP',
            description: 'Uploads encrypted DMS backups to an SFTP server. Requires the optional phpseclib library on the DMS server.',
            category: 'backup',
            capabilities: ['backup_target'],
            schema: [
                'type' => 'object',
                'required' => ['host', 'port', 'username', 'host_key_sha256', 'directory'],
                'additionalProperties' => false,
                'properties' => [
                    'host' => ['type' => 'string', 'title' => 'Host', 'format' => 'hostname', 'x-order' => 1],
                    'port' => ['type' => 'integer', 'title' => 'Port', 'minimum' => 1, 'maximum' => 65535, 'default' => 22, 'x-order' => 2],
                    'username' => ['type' => 'string', 'title' => 'User name', 'x-order' => 3],
                    'host_key_sha256' => ['type' => 'string', 'title' => 'Server host key fingerprint (SHA-256, hex)', 'x-help' => 'The connection is refused if the server presents another key.', 'x-order' => 4],
                    'directory' => ['type' => 'string', 'title' => 'Remote directory', 'x-placeholder' => '/backups/dms', 'x-order' => 5],
                    'password' => ['type' => 'string', 'title' => 'Password', 'x-secret' => true, 'x-help' => 'Use a password or a private key.', 'x-order' => 6],
                    'private_key' => ['type' => 'string', 'title' => 'Private key (PEM)', 'x-secret' => true, 'x-rows' => 6, 'x-order' => 7],
                ],
            ],
        );
    }

    public function health(ConnectorContext $context): Health
    {
        if (! $this->client->available()) {
            return Health::failed('The phpseclib library is not installed on the DMS server (composer require phpseclib/phpseclib).');
        }
        try {
            $this->client->list($context);

            return Health::ok('Connected and listed the directory.');
        } catch (Throwable $e) {
            return Health::failed($e->getMessage());
        }
    }

    public function test(ConnectorContext $context): Outcome
    {
        $h = $this->health($context);

        return $h->ok ? Outcome::delivered($h->message) : Outcome::failed((string) $h->message, false);
    }

    public function put(ConnectorContext $context, string $localPath, string $remoteName): Outcome
    {
        try {
            $this->client->put($context, $localPath, BackupNames::assert($remoteName));

            return Outcome::delivered('Uploaded.');
        } catch (Throwable $e) {
            return Outcome::failed($e->getMessage());
        }
    }

    public function listFiles(ConnectorContext $context): array
    {
        return array_filter($this->client->list($context), static fn ($size, $name) => BackupNames::is((string) $name), ARRAY_FILTER_USE_BOTH);
    }

    public function delete(ConnectorContext $context, string $remoteName): Outcome
    {
        try {
            $this->client->delete($context, BackupNames::assert($remoteName));

            return Outcome::delivered('Removed.');
        } catch (Throwable $e) {
            return Outcome::failed($e->getMessage());
        }
    }
}
