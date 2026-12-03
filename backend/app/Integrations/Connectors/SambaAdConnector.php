<?php

namespace App\Integrations\Connectors;

use App\Integrations\Connectors\Ldap\LdapAdapter;
use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Outcome;
use Throwable;

/**
 * Samba AD target for Windows sign-in. The DMS Authentication Service uses this connection to align the AD password of a person
 * who just proved the OpenLDAP password (reset account limited to the managed OU) and to write the sync marker. This connector only
 * checks that DMS can bind and read the base; it never changes anything in the directory itself. The account password is a
 * connector secret (encrypted with APP_KEY) and reaches the service only over the loopback channel.
 */
final class SambaAdConnector implements Connector
{
    public function __construct(private readonly LdapAdapter $ldap)
    {
    }

    public static function manifest(): Manifest
    {
        $s = fn (string $title, int $order, array $extra = []) => array_merge(['type' => 'string', 'title' => $title, 'maxLength' => 500, 'x-order' => $order], $extra);

        return new Manifest(
            id: 'samba_ad',
            name: 'Samba AD (Windows sign-in)',
            description: 'The Samba Active Directory that Windows computers join. DMS aligns the AD password of a person after they signed in with their OpenLDAP password. Used by Windows sign-in.',
            category: 'identity',
            capabilities: ['directory_target'],
            schema: [
                'type' => 'object',
                'required' => ['hosts', 'bind_dn', 'bind_password', 'base_dn', 'managed_ou', 'realm', 'netbios_domain'],
                'additionalProperties' => false,
                'properties' => [
                    'hosts' => $s('Domain controllers', 1, ['x-placeholder' => 'dc1.example.org, dc2.example.org', 'x-help' => 'One or more domain controller names, separated by commas. The first one is probed by the health check.']),
                    'port' => ['type' => 'integer', 'title' => 'Port', 'minimum' => 1, 'maximum' => 65535, 'x-order' => 2, 'x-help' => 'Leave empty for the default: 636 for LDAPS, 389 for StartTLS.'],
                    'encryption' => $s('Connection security', 1.5, ['enum' => ['ldaps', 'starttls'], 'default' => 'ldaps', 'x-help' => 'LDAPS (port 636) or StartTLS (port 389). Choose StartTLS if something on the network, such as antivirus software, interferes with port 636. Passwords are only ever set over an encrypted connection, so there is no unencrypted option.']),
                    'ca_file' => $s('CA certificate file on the DMS server (optional)', 3, ['x-help' => 'PEM file of the CA that signed the domain controller certificates, if the server does not already trust it.']),
                    'tls_skip_verify' => ['type' => 'boolean', 'title' => 'Lab override: do not verify the server certificate', 'default' => false, 'x-order' => 4, 'x-help' => 'Leave this off. The server certificate is always checked unless you tick this.'],
                    'bind_dn' => $s('Reset account', 5, ['x-placeholder' => 'CN=dms-logon,OU=Service,DC=example,DC=org', 'x-help' => 'Delegated account: only "Reset password" and write of the marker attribute on the managed OU (plus create users there if provisioning is on).']),
                    'bind_password' => $s('Reset account password', 6, ['x-secret' => true]),
                    'base_dn' => $s('Search base', 7, ['x-placeholder' => 'DC=example,DC=org']),
                    'managed_ou' => $s('Managed OU', 8, ['x-placeholder' => 'OU=DMS Users,DC=example,DC=org', 'x-help' => 'People are created and changed only inside this OU.']),
                    'write_dc' => $s('Domain controller to write to', 9, ['x-placeholder' => 'dc1.example.org', 'x-help' => 'Empty: the first domain controller above.']),
                    'marker_attribute' => $s('Sync marker attribute', 10, ['default' => 'adminDescription', 'x-help' => 'Holds dms-pwd:<OpenLDAP pwdChangedTime>, so DMS knows the password is already aligned without storing it.']),
                    'realm' => $s('Kerberos realm', 11, ['x-placeholder' => 'DMSLAB.EXAMPLE']),
                    'netbios_domain' => $s('NetBIOS domain', 12, ['maxLength' => 15, 'x-placeholder' => 'DMSLAB']),
                ],
            ],
        );
    }

    public function health(ConnectorContext $context): Health
    {
        $start = microtime(true);
        $hosts = self::hostList((string) $context->config('hosts'));
        $host = trim((string) $context->config('write_dc')) !== '' ? trim((string) $context->config('write_dc')) : ($hosts[0] ?? '');
        if ($host === '') {
            return Health::failed('No domain controller is configured.');
        }
        $encryption = self::encryption($context->config('encryption'));
        if ($encryption === null) {
            return Health::failed('Connection security must be LDAPS or StartTLS; passwords are never sent unencrypted.');
        }
        try {
            $this->ldap->open([
                'host' => $host, 'port' => $context->config('port') !== null ? (int) $context->config('port') : ($encryption === 'ldaps' ? 636 : 389), 'encryption' => $encryption,
                'tls_verify' => ! (bool) $context->config('tls_skip_verify', false), 'ca_file' => $context->config('ca_file'),
                'bind_dn' => (string) $context->config('bind_dn'), 'bind_password' => (string) $context->secret('bind_password', ''), 'timeout' => 10,
            ]);
            $found = false;
            foreach ($this->ldap->search((string) $context->config('base_dn'), '(objectClass=*)', ['1.1'], 'base', 1) as $_) {
                $found = true;
            }
            $this->ldap->close();

            return $found
                ? Health::ok('Bound to '.$host.' and read the search base.', (int) round((microtime(true) - $start) * 1000))
                : Health::failed('Connected, but the search base was not found or is not readable by the reset account.');
        } catch (Throwable $e) {
            try {
                $this->ldap->close();
            } catch (Throwable) {
            }

            return Health::failed($e->getMessage());
        }
    }

    public function test(ConnectorContext $context): Outcome
    {
        $health = $this->health($context);

        return $health->ok ? Outcome::delivered($health->message) : Outcome::failed((string) $health->message, false);
    }

    /** The connection security in force ("ldaps" when unset), or null when the value is not allowed (there is no "none" for Samba AD). */
    public static function encryption(mixed $value): ?string
    {
        $value = trim((string) $value) !== '' ? strtolower(trim((string) $value)) : 'ldaps';

        return in_array($value, ['ldaps', 'starttls'], true) ? $value : null;
    }

    /** @return list<string> */
    public static function hostList(string $hosts): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', $hosts) ?: [] as $h) {
            $h = trim($h);
            if ($h !== '' && preg_match('/^[A-Za-z0-9._-]{1,253}$/', $h) === 1 && ! in_array($h, $out, true)) {
                $out[] = $h;
            }
        }

        return $out;
    }
}
