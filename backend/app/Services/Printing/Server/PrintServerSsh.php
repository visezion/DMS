<?php

namespace App\Services\Printing\Server;

use App\Integrations\Contracts\ConnectorContext;

/**
 * The optional SSH block of the print-server connectors (queue management over SSH): defined once here and merged into the
 * `cups` and `smb_print_server` manifests. The SSH user is in the lpadmin group and has no sudo. The host key is pinned.
 */
final class PrintServerSsh
{
    /**
     * Manifest properties of the SSH block.
     *
     * @param  int  $order  first x-order value; the block takes the next 7 numbers
     * @return array<string,array<string,mixed>>
     */
    public static function schemaFields(int $order = 20): array
    {
        return [
            'ssh_enabled' => ['type' => 'boolean', 'title' => 'Manage queues over SSH', 'default' => false, 'x-order' => $order, 'x-help' => 'Lets DMS list, create and remove print queues on this server. Off: DMS only deploys printers to PCs.'],
            'ssh_host' => ['type' => 'string', 'title' => 'SSH host', 'maxLength' => 253, 'pattern' => '^([A-Za-z0-9](?:[A-Za-z0-9-]{0,62})(?:\.[A-Za-z0-9-]{1,63})*)?$', 'x-order' => $order + 1, 'x-placeholder' => 'print.example.org', 'x-help' => 'Empty: the print server address above.'],
            'ssh_port' => ['type' => 'integer', 'title' => 'SSH port', 'minimum' => 1, 'maximum' => 65535, 'default' => 22, 'x-order' => $order + 2],
            'ssh_user' => ['type' => 'string', 'title' => 'SSH user', 'maxLength' => 32, 'pattern' => '^([a-z_][a-z0-9_.-]{0,31})?$', 'x-order' => $order + 3, 'x-placeholder' => 'dms-print', 'x-help' => 'A normal Linux user in the lpadmin group, without sudo. It only runs lpstat and lpadmin.'],
            'ssh_host_key_sha256' => ['type' => 'string', 'title' => 'SSH host key fingerprint (SHA-256)', 'maxLength' => 100, 'x-order' => $order + 4, 'x-placeholder' => 'SHA256:... or 64 hex characters', 'x-help' => 'On the server: ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub. DMS refuses any other host. Required when SSH is on.'],
            'ssh_private_key' => ['type' => 'string', 'title' => 'SSH private key', 'maxLength' => 16000, 'x-secret' => true, 'x-order' => $order + 5, 'x-rows' => 8, 'x-help' => 'OpenSSH or PEM private key. Put the matching public key in ~/.ssh/authorized_keys of the SSH user. Stored encrypted, never shown again.'],
            'ssh_private_key_passphrase' => ['type' => 'string', 'title' => 'SSH key passphrase (optional)', 'maxLength' => 500, 'x-secret' => true, 'x-order' => $order + 6],
        ];
    }

    /** @return list<string> names of the secret fields of the SSH block */
    public static function secretFields(): array
    {
        $out = [];
        foreach (self::schemaFields() as $name => $def) {
            if (! empty($def['x-secret'])) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /**
     * What is missing for SSH queue management, empty when SSH is off or complete.
     *
     * @return list<string>
     */
    public static function problems(ConnectorContext $context): array
    {
        if (! (bool) $context->config('ssh_enabled', false)) {
            return [];
        }
        $p = [];
        if (trim((string) $context->config('ssh_user')) === '') {
            $p[] = 'SSH is on but no SSH user is set.';
        }
        if (trim((string) $context->config('ssh_host_key_sha256')) === '') {
            $p[] = 'SSH is on but the host key fingerprint is not pinned.';
        }
        if ((string) $context->secret('ssh_private_key', '') === '') {
            $p[] = 'SSH is on but no private key is saved.';
        }

        return $p;
    }

    /** The host SSH connects to: ssh_host, else the print server host. */
    public static function host(ConnectorContext $context): string
    {
        $h = trim((string) $context->config('ssh_host'));

        return $h !== '' ? $h : trim((string) $context->config('host'));
    }

    public static function port(ConnectorContext $context): int
    {
        $p = (int) $context->config('ssh_port', 22);

        return $p >= 1 && $p <= 65535 ? $p : 22;
    }
}
