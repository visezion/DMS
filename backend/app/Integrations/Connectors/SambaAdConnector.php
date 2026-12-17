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
        $s = fn (string $title, int|float $order, array $extra = []) => array_merge(['type' => 'string', 'title' => $title, 'maxLength' => 500, 'x-order' => $order], $extra);

        return new Manifest(
            id: 'samba_ad',
            name: 'Samba AD (Windows sign-in)',
            description: 'The Samba Active Directory that Windows computers join. DMS aligns the AD password of a person after they signed in with their OpenLDAP password. Used by Windows sign-in.',
            category: 'identity',
            capabilities: ['directory_target'],
            schema: [
                'type' => 'object',
                // The read/reset account can be created by DMS itself (Group Policy > Domain connection > automatic setup).
                'required' => ['hosts', 'base_dn', 'managed_ou', 'realm', 'netbios_domain'],
                'additionalProperties' => false,
                'properties' => [
                    'hosts' => $s('Domain controllers', 1, ['x-placeholder' => 'dc1.example.org, dc2.example.org', 'x-help' => 'One or more domain controller names, separated by commas. The first one is probed by the health check.']),
                    'port' => ['type' => 'integer', 'title' => 'Port', 'minimum' => 1, 'maximum' => 65535, 'x-order' => 2, 'x-help' => 'Leave empty for the default: 636 for LDAPS, 389 for StartTLS.'],
                    'encryption' => $s('Connection security', 1.5, ['enum' => ['ldaps', 'starttls'], 'default' => 'ldaps', 'x-help' => 'LDAPS (port 636) or StartTLS (port 389). Choose StartTLS if something on the network, such as antivirus software, interferes with port 636. Passwords are only ever set over an encrypted connection, so there is no unencrypted option.']),
                    'ca_file' => $s('CA certificate file on the DMS server (optional)', 3, ['x-help' => 'PEM file of the CA that signed the domain controller certificates, if the server does not already trust it.']),
                    'tls_skip_verify' => ['type' => 'boolean', 'title' => 'Lab override: do not verify the server certificate', 'default' => false, 'x-order' => 4, 'x-help' => 'Leave this off. The server certificate is always checked unless you tick this.'],
                    'bind_dn' => $s('Reset account', 5, ['x-placeholder' => 'CN=dms-signin,OU=DMS Service Accounts,DC=example,DC=org', 'x-help' => 'Leave empty and let DMS create it: Group Policy > Domain connection > Set up automatically (needs a domain admin login once, which is not stored). Delegated account: only "Reset password" and write of the marker attribute on the managed OU (plus create users there).']),
                    'bind_password' => $s('Reset account password', 6, ['x-secret' => true]),
                    'base_dn' => $s('Search base', 7, ['x-placeholder' => 'DC=example,DC=org']),
                    'managed_ou' => $s('Managed OU', 8, ['x-placeholder' => 'OU=DMS Users,DC=example,DC=org', 'x-help' => 'People are created and changed only inside this OU.']),
                    'write_dc' => $s('Domain controller to write to', 9, ['x-placeholder' => 'dc1.example.org', 'x-help' => 'Empty: the first domain controller above.']),
                    'align_other_dcs' => ['type' => 'boolean', 'title' => 'Write the password to the other domain controllers too', 'default' => true, 'x-order' => 23, 'x-help' => 'After a sign-in changes a password, DMS also writes it to every other reachable domain controller (best effort, 1.5 s each, in parallel), so Kerberos never meets a controller that has not replicated it yet. Turn off if you have a single controller or want to rely on replication only.'],
                    'align_dcs' => $s('Domain controllers to align (optional)', 24, ['x-placeholder' => 'dc2.example.org, dc3.example.org', 'x-help' => 'Empty: every domain controller above except the one to write to. Give a list to align only some, for example to leave out a read-only controller.']),
                    'marker_attribute' => $s('Sync marker attribute', 10, ['default' => 'adminDescription', 'x-help' => 'Holds dms-pwd:<OpenLDAP pwdChangedTime>, so DMS knows the password is already aligned without storing it.']),
                    'realm' => $s('Kerberos realm', 11, ['x-placeholder' => 'DMSLAB.EXAMPLE']),
                    'netbios_domain' => $s('NetBIOS domain', 12, ['maxLength' => 15, 'x-placeholder' => 'DMSLAB']),
                    'gpo_admin_user' => $s('Group Policy admin account (optional)', 13, ['maxLength' => 104, 'pattern' => '^[A-Za-z0-9._$-]{0,104}$', 'x-placeholder' => 'dms-gpo', 'x-help' => 'User name (sAMAccountName) DMS uses to change Group Policy. Leave empty to only view Group Policy. Use a dedicated account in "Group Policy Creator Owners" with link rights on the OUs (Domain Admins works in a lab). Changes need the Samba tools on this server, so they work on a Linux (Docker) DMS server only.']),
                    'gpo_admin_password' => $s('Group Policy admin password', 14, ['x-secret' => true]),
                    'gpo_channel' => $s('Where samba-tool runs', 15, ['enum' => ['local', 'ssh'], 'default' => 'local', 'x-help' => 'local: on this DMS server (Linux / Docker image). ssh: on a Linux host with the Samba tools, usually a domain controller, reached by SSH as a normal user (no root needed). Use ssh when DMS runs on Windows.']),
                    'samba_tool_path' => $s('samba-tool program', 16, ['maxLength' => 200, 'default' => 'samba-tool', 'pattern' => '^(samba-tool|/[A-Za-z0-9._/-]*/samba-tool)$', 'x-help' => 'Leave as samba-tool unless it is installed in an unusual place (then give the full path).']),
                    'ssh_host' => $s('SSH host (for ssh)', 17, ['maxLength' => 253, 'pattern' => '^[A-Za-z0-9._-]{0,253}$', 'x-placeholder' => 'dc1.example.org', 'x-help' => 'Empty: the domain controller to write to.']),
                    'ssh_port' => ['type' => 'integer', 'title' => 'SSH port', 'minimum' => 1, 'maximum' => 65535, 'x-order' => 18, 'x-help' => 'Empty: 22.'],
                    'ssh_user' => $s('SSH user', 19, ['maxLength' => 32, 'pattern' => '^([a-z_][a-z0-9_.-]{0,31})?$', 'x-placeholder' => 'dms-gpo', 'x-help' => 'A normal Linux user without sudo. It only runs samba-tool.']),
                    'ssh_host_key_sha256' => $s('SSH host key fingerprint (SHA-256)', 20, ['maxLength' => 100, 'x-placeholder' => 'SHA256:… or 64 hex characters', 'x-help' => 'On the host: ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub. DMS refuses any other host.']),
                    'ssh_private_key' => $s('SSH private key', 21, ['maxLength' => 16000, 'x-secret' => true, 'x-rows' => 8, 'x-help' => 'OpenSSH or PEM private key without a passphrase. Put the matching public key in ~/.ssh/authorized_keys of the SSH user.']),
                    'ssh_password' => $s('SSH password (instead of a key)', 22, ['x-secret' => true]),
                    'sync_bind_dn' => $s('Account lifecycle account (optional)', 26, ['x-placeholder' => 'CN=dms-sync,OU=DMS Service Accounts,DC=example,DC=org', 'x-help' => 'Used to disable, enable and move people\'s accounts in the managed OU when they change in OpenLDAP. Leave empty and let the automatic setup create it; until then the reset account is used.']),
                    'sync_bind_password' => $s('Account lifecycle account password', 27, ['x-secret' => true]),
                    'groups_ou' => $s('OU for DMS security groups (optional)', 28, ['x-placeholder' => 'OU=DMS Groups,OU=DMS Users,DC=example,DC=org', 'x-help' => 'Role rules create their groups here, and DMS changes the membership of groups in this OU only. Must be inside the managed OU. Empty: OU=DMS Groups inside the managed OU (the automatic setup creates it).']),
                    'password_policy_group_dn' => $s('Password policy group (optional)', 25, ['x-placeholder' => 'CN=DMS OpenLDAP Password Policy,OU=DMS Service Accounts,DC=example,DC=org', 'x-help' => 'New accounts join this group before their first password is set, so the DMS fine-grained password policy applies to them and not the domain rules. The automatic setup creates it.']),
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
        if (trim((string) $context->config('bind_dn')) === '' || (string) $context->secret('bind_password', '') === '') {
            return Health::failed('No DMS account in the domain yet. Use Group Policy > Domain connection > Set up automatically, or enter a reset account.');
        }
        try {
            $this->ldap->open(self::connectionOptions($context));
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

    /**
     * LdapAdapter::open() options for the write domain controller (else the first one), with the configured security and
     * certificate checks. The reset account binds by default; Group Policy passes its own account.
     *
     * @return array<string,mixed>
     */
    public static function connectionOptions(ConnectorContext $context, ?string $bindDn = null, ?string $password = null): array
    {
        $hosts = self::hostList((string) $context->config('hosts'));
        $host = trim((string) $context->config('write_dc')) !== '' ? trim((string) $context->config('write_dc')) : ($hosts[0] ?? '');
        $encryption = self::encryption($context->config('encryption')) ?? 'ldaps';

        return [
            'host' => $host, 'port' => $context->config('port') !== null ? (int) $context->config('port') : ($encryption === 'ldaps' ? 636 : 389), 'encryption' => $encryption,
            'tls_verify' => ! (bool) $context->config('tls_skip_verify', false), 'ca_file' => $context->config('ca_file'),
            'bind_dn' => $bindDn ?? (string) $context->config('bind_dn'), 'bind_password' => $password ?? (string) $context->secret('bind_password', ''), 'timeout' => 10,
        ];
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
