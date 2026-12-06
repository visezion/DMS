<?php

namespace App\Integrations\Connectors;

use App\Integrations\Connectors\Ldap\LdapAdapter;
use App\Integrations\Connectors\Ldap\LdapException;
use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\DirectorySource;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Outcome;
use App\Services\Identity\Sync\DirectorySnapshot;
use Throwable;

/**
 * LDAP / Active Directory directory source (read-only). DMS binds with a service account, reads people, groups and computers,
 * and the sync service writes them into the DMS directory model. LDAPS or StartTLS is required unless the administrator
 * ticks the explicit lab override. DMS never writes to the directory.
 */
final class LdapConnector implements Connector, DirectorySource
{
    public function __construct(private readonly LdapAdapter $ldap)
    {
    }

    public static function manifest(): Manifest
    {
        $s = fn (string $title, int $order, array $extra = []) => array_merge(['type' => 'string', 'title' => $title, 'maxLength' => 500, 'x-order' => $order], $extra);

        return new Manifest(
            id: 'ldap',
            name: 'Directory server (LDAP / Active Directory)',
            description: 'Read people, groups and computers from Active Directory, Samba AD, OpenLDAP or 389 DS into the DMS directory. DMS only reads; changes are made in your directory.',
            category: 'identity',
            capabilities: ['identity_provider', 'directory_source'],
            schema: [
                'type' => 'object',
                'required' => ['host', 'base_dn', 'bind_dn', 'bind_password'],
                'additionalProperties' => false,
                'properties' => [
                    'host' => $s('Server name', 1, ['format' => 'hostname', 'x-placeholder' => 'dc1.example.org']),
                    'encryption' => $s('Connection security', 2, ['enum' => ['ldaps', 'starttls', 'none'], 'default' => 'ldaps', 'x-help' => 'LDAPS (port 636) or StartTLS (port 389). "none" only works with the lab override below.']),
                    'port' => ['type' => 'integer', 'title' => 'Port', 'minimum' => 1, 'maximum' => 65535, 'x-order' => 3, 'x-help' => 'Leave empty for 636 (LDAPS) or 389.'],
                    'tls_skip_verify' => ['type' => 'boolean', 'title' => 'Lab override: do not verify the server certificate', 'default' => false, 'x-order' => 4, 'x-help' => 'Leave this off. The server certificate is always checked unless you tick this.'],
                    'ca_file' => $s('CA certificate file on the DMS server (optional)', 5, ['x-help' => 'Path to the PEM file of the CA that signed the directory certificate, if the server does not already trust it.']),
                    'allow_plaintext' => ['type' => 'boolean', 'title' => 'Lab override: allow an unencrypted connection', 'default' => false, 'x-order' => 6, 'x-help' => 'Passwords and directory data cross the network in clear text. Never use outside a lab.'],
                    'bind_dn' => $s('Read-only service account', 7, ['x-placeholder' => 'CN=dms-reader,OU=Service,DC=example,DC=org']),
                    'bind_password' => $s('Service account password', 8, ['x-secret' => true]),
                    'base_dn' => $s('Search base', 9, ['x-placeholder' => 'DC=example,DC=org']),
                    'user_filter' => $s('People filter', 10, ['default' => '(&(objectClass=user)(objectCategory=person))', 'x-help' => 'OpenLDAP: (objectClass=inetOrgPerson)']),
                    'group_filter' => $s('Groups filter', 11, ['default' => '(objectClass=group)', 'x-help' => 'OpenLDAP: (objectClass=groupOfNames)']),
                    'computer_filter' => $s('Computers filter', 12, ['default' => '(objectClass=computer)']),
                    'sync_groups' => ['type' => 'boolean', 'title' => 'Sync groups and membership', 'default' => true, 'x-order' => 13],
                    'sync_computers' => ['type' => 'boolean', 'title' => 'Sync computers', 'default' => true, 'x-order' => 14],
                    'attr_username' => $s('People: user name attribute', 15, ['default' => 'sAMAccountName', 'x-help' => 'OpenLDAP: uid']),
                    'attr_display_name' => $s('People: display name attribute', 16, ['default' => 'displayName']),
                    'attr_email' => $s('People: email attribute', 17, ['default' => 'mail']),
                    'attr_employee_id' => $s('People: employee id attribute', 18, ['default' => 'employeeID']),
                    'attr_department' => $s('People: department attribute', 19, ['default' => 'department']),
                    'attr_title' => $s('People: title attribute', 20, ['default' => 'title']),
                    'attr_location' => $s('People: location attribute', 21, ['default' => 'physicalDeliveryOfficeName']),
                    'attr_disabled' => $s('People: account-disabled attribute', 22, ['default' => 'userAccountControl', 'x-help' => 'Active Directory userAccountControl (bit 2 = disabled). OpenLDAP/389: nsAccountLock (value TRUE = disabled).']),
                    'attr_group_member' => $s('Groups: member attribute(s)', 23, ['default' => 'member', 'x-help' => 'Active Directory: member. OpenLDAP: member (groupOfNames), uniqueMember (groupOfUniqueNames) or memberUid (posixGroup). Several are allowed, separated by commas. Values that are DNs are matched to DNs; plain values are matched to user names. posixGroup primary groups (gidNumber) are included.']),
                    'attr_computer_name' => $s('Computers: name attribute', 24, ['default' => 'cn']),
                    'attr_id' => $s('Stable object id attribute', 25, ['default' => 'objectGUID', 'x-help' => 'objectGUID (Active Directory) or entryUUID (OpenLDAP). Falls back to the DN when missing.']),
                    'attr_locked' => $s('People: password-policy lock attribute', 30, ['default' => 'pwdAccountLockedTime', 'x-help' => 'OpenLDAP ppolicy. An administrator lock (000001010000Z) disables the person in DMS. A temporary lockout after wrong passwords does not; it ends by itself.']),
                    'attr_expires' => $s('People: account expiry attribute', 31, ['default' => 'accountExpires', 'x-help' => 'Active Directory: accountExpires. OpenLDAP: shadowExpire (days since 1970) or any attribute holding a date (generalized time). A person whose account has expired is disabled in DMS.']),
                    'extra_attributes' => $s('People: extra attributes to copy', 32, ['x-placeholder' => 'eduPersonAffiliation, employeeType, ou', 'x-help' => 'Comma-separated attribute names (at most 20). Their values are stored with the person and can be used in dynamic groups and role rules (attr.<name>). Password attributes are never read.']),
                    'missing_syncs' => ['type' => 'integer', 'title' => 'Deprovision after this many syncs missing', 'default' => 3, 'minimum' => 1, 'maximum' => 50, 'x-order' => 26, 'x-help' => 'A person, group or computer that is not found for this many syncs in a row is disabled in DMS.'],
                    'delete_missing' => ['type' => 'boolean', 'title' => 'Mark missing people and computers as deleted (instead of disabled)', 'default' => false, 'x-order' => 27],
                    'sync_every_minutes' => ['type' => 'integer', 'title' => 'Sync every (minutes)', 'default' => 60, 'minimum' => 5, 'maximum' => 10080, 'x-order' => 29, 'x-help' => 'How often DMS reads the directory. "Preview" on the Directory sources page shows what a sync would change without changing anything.'],
                    'max_entries' => ['type' => 'integer', 'title' => 'Safety limit: entries per type', 'default' => 50000, 'minimum' => 100, 'maximum' => 500000, 'x-order' => 28],
                ],
            ],
        );
    }

    public function identityKinds(): array
    {
        return ['directory'];
    }

    public function health(ConnectorContext $context): Health
    {
        $start = microtime(true);
        try {
            $this->connect($context);
            $found = false;
            foreach ($this->ldap->search((string) $context->config('base_dn'), '(objectClass=*)', ['1.1'], 'base', 1) as $_) {
                $found = true;
            }
            $this->ldap->close();
            if (! $found) {
                return Health::failed('Connected, but the search base was not found or is not readable by the service account.');
            }

            return Health::ok('Bound and read the search base.', (int) round((microtime(true) - $start) * 1000));
        } catch (Throwable $e) {
            $this->safeClose();

            return Health::failed($e->getMessage());
        }
    }

    public function test(ConnectorContext $context): Outcome
    {
        $health = $this->health($context);

        return $health->ok ? Outcome::delivered($health->message) : Outcome::failed((string) $health->message, false);
    }

    /**
     * @throws LdapException
     */
    public function snapshot(ConnectorContext $context): DirectorySnapshot
    {
        $base = (string) $context->config('base_dn');
        $max = (int) $context->config('max_entries', 50000);
        $a = fn (string $key, string $default) => strtolower((string) ($context->config($key) ?: $default));
        $attrUser = $a('attr_username', 'sAMAccountName');
        $attrId = $a('attr_id', 'objectGUID');
        $attrDisabled = $a('attr_disabled', 'userAccountControl');
        $map = [
            'display_name' => $a('attr_display_name', 'displayName'), 'email' => $a('attr_email', 'mail'),
            'employee_id' => $a('attr_employee_id', 'employeeID'), 'department' => $a('attr_department', 'department'),
            'title' => $a('attr_title', 'title'), 'location' => $a('attr_location', 'physicalDeliveryOfficeName'),
        ];
        $attrLocked = $a('attr_locked', 'pwdAccountLockedTime');
        $attrExpires = $a('attr_expires', 'accountExpires');
        $extra = self::extraAttributes((string) $context->config('extra_attributes', ''));
        $syncGroups = (bool) $context->config('sync_groups', true);
        $syncComputers = (bool) $context->config('sync_computers', true);

        $this->connect($context);
        try {
            $users = [];
            $userAttrs = array_values(array_unique(array_merge([$attrUser], array_values($map), [$attrId, $attrDisabled, $attrLocked, $attrExpires, 'gidnumber', 'entryuuid'], $extra)));
            $now = time();
            foreach ($this->ldap->search($base, $this->filter($context, 'user_filter', '(&(objectClass=user)(objectCategory=person))'), $userAttrs, 'sub') as $e) {
                $username = $this->first($e, $attrUser);
                if ($username === null) {
                    continue;
                }
                $lock = self::lockState($this->first($e, $attrLocked));
                $expires = self::expiryTime($this->first($e, $attrExpires), $attrExpires);
                $expired = $expires !== null && $expires <= $now;
                $enabled = $this->enabled($e, $attrDisabled);
                $attributes = [];
                foreach ($extra as $name) {
                    $values = array_values(array_filter(array_map(fn ($v) => trim((string) $v), (array) ($e[$name] ?? [])), fn ($v) => $v !== ''));
                    if ($values !== []) {
                        $attributes[$name] = mb_substr(implode(', ', $values), 0, 1000);
                    }
                }
                $users[] = [
                    'dn' => $e['dn'], 'external_id' => $this->identifier($e, $attrId),
                    'username' => strtolower($username),
                    'display_name' => $this->first($e, $map['display_name']), 'email' => $this->first($e, $map['email']),
                    'employee_id' => $this->first($e, $map['employee_id']), 'department' => $this->first($e, $map['department']),
                    'title' => $this->first($e, $map['title']), 'location' => $this->first($e, $map['location']),
                    'enabled' => $enabled && $lock !== 'locked' && ! $expired,
                    'disabled_reason' => ! $enabled ? 'directory' : ($lock === 'locked' ? 'locked' : ($expired ? 'expired' : null)),
                    'lock' => $lock, 'expires_at' => $expires,
                    'gid' => $this->first($e, 'gidnumber'), 'attributes' => $attributes,
                    'ou' => self::ouPath($e['dn'], $base),
                ];
                if (count($users) > $max) {
                    throw new LdapException('The directory returned more than '.$max.' people; raise the safety limit if that is expected.');
                }
            }

            $groups = [];
            if ($syncGroups) {
                $memberAttrs = self::memberAttributes((string) $context->config('attr_group_member', ''));
                foreach ($this->ldap->search($base, $this->filter($context, 'group_filter', '(objectClass=group)'), array_merge(['cn', 'description', 'gidnumber', $attrId, 'entryuuid'], $memberAttrs), 'sub') as $e) {
                    $name = $this->first($e, 'cn');
                    if ($name === null) {
                        continue;
                    }
                    [$dns, $names] = self::splitMembers($e, $memberAttrs);
                    $groups[] = [
                        'dn' => $e['dn'], 'external_id' => $this->identifier($e, $attrId), 'name' => $name,
                        'description' => $this->first($e, 'description'),
                        'members' => $dns, 'member_names' => $names, 'gid' => $this->first($e, 'gidnumber'),
                        'ou' => self::ouPath($e['dn'], $base),
                    ];
                    if (count($groups) > $max) {
                        throw new LdapException('The directory returned more than '.$max.' groups; raise the safety limit if that is expected.');
                    }
                }
            }

            $computers = [];
            if ($syncComputers) {
                $nameAttr = $a('attr_computer_name', 'cn');
                foreach ($this->ldap->search($base, $this->filter($context, 'computer_filter', '(objectClass=computer)'), [$nameAttr, 'dnshostname', 'operatingsystem', $attrId, $attrDisabled, 'entryuuid'], 'sub') as $e) {
                    $name = $this->first($e, $nameAttr);
                    if ($name === null) {
                        continue;
                    }
                    $computers[] = [
                        'dn' => $e['dn'], 'external_id' => $this->identifier($e, $attrId), 'name' => rtrim($name, '$'),
                        'dns_name' => $this->first($e, 'dnshostname'), 'os' => $this->first($e, 'operatingsystem'),
                        'enabled' => $this->enabled($e, $attrDisabled), 'ou' => self::ouPath($e['dn'], $base),
                    ];
                    if (count($computers) > $max) {
                        throw new LdapException('The directory returned more than '.$max.' computers; raise the safety limit if that is expected.');
                    }
                }
            }
        } finally {
            $this->safeClose();
        }

        return new DirectorySnapshot($users, $groups, $computers, $syncGroups, $syncComputers);
    }

    /**
     * The member attributes to read: "member, uniqueMember" becomes ['member', 'uniquemember'] (default member).
     *
     * @return array<int,string>
     */
    public static function memberAttributes(string $configured): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', strtolower($configured)) ?: [] as $name) {
            if (preg_match('/^[a-z][a-z0-9-]{0,63}$/', $name)) {
                $out[$name] = $name;
            }
        }

        return $out === [] ? ['member'] : array_values($out);
    }

    /**
     * The extra person attributes to copy: at most 20, and never a password or key attribute.
     *
     * @return array<int,string>
     */
    public static function extraAttributes(string $configured): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', strtolower($configured)) ?: [] as $name) {
            if (! preg_match('/^[a-z][a-z0-9-]{0,63}$/', $name) || preg_match('/pass|pwd|secret|key|credential|hash/', $name)) {
                continue;
            }
            $out[$name] = $name;
            if (count($out) >= 20) {
                break;
            }
        }

        return array_values($out);
    }

    /**
     * Splits the member values of a group into DNs and plain user names. A uniqueMember value may carry an optional
     * "#'0101'B" uid suffix, which is removed.
     *
     * @param  array<string,mixed>  $entry
     * @param  array<int,string>  $attrs
     * @return array{0:array<int,string>,1:array<int,string>}
     */
    public static function splitMembers(array $entry, array $attrs): array
    {
        $dns = [];
        $names = [];
        foreach ($attrs as $attr) {
            foreach ((array) ($entry[$attr] ?? []) as $value) {
                $value = (string) preg_replace("/#'[01]*'B$/", '', trim((string) $value));
                if ($value === '') {
                    continue;
                }
                if (str_contains($value, '=')) {
                    $dns[strtolower($value)] = $value;
                } else {
                    $names[strtolower($value)] = strtolower($value);
                }
            }
        }

        return [array_values($dns), array_values($names)];
    }

    /**
     * OpenLDAP ppolicy pwdAccountLockedTime: "000001010000Z" is an administrator lock (stays until removed); any other value
     * is a temporary lockout after wrong passwords, which ends by itself and does not disable the person.
     *
     * @return 'none'|'locked'|'lockout'
     */
    public static function lockState(?string $value): string
    {
        if ($value === null || $value === '') {
            return 'none';
        }

        return str_starts_with($value, '000001010000') ? 'locked' : 'lockout';
    }

    /**
     * Reads an account expiry as a unix time (null = never). Understands Active Directory accountExpires (FILETIME; 0 and
     * 9223372036854775807 mean never), shadowExpire (days since 1970; -1 means never) and generalized time.
     */
    public static function expiryTime(?string $value, string $attr = ''): ?int
    {
        $value = $value === null ? '' : trim($value);
        if ($value === '') {
            return null;
        }
        $attr = strtolower($attr);
        if (preg_match('/^-?\d+$/', $value)) {
            if ($value === '9223372036854775807' || (int) $value <= 0) {
                return null;
            }
            $n = (int) $value;
            if ($attr === 'accountexpires' || $n > 100000000000000) {
                return intdiv($n, 10000000) - 11644473600;
            }
            if ($attr === 'shadowexpire' || $n < 1000000) {
                return $n * 86400;
            }

            return $n;
        }
        if (preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})?(?:[.,]\d+)?(Z|[+-]\d{4})?$/', $value, $m)) {
            $tz = (($m[7] ?? '') === '' || $m[7] === 'Z') ? 'UTC' : $m[7];
            try {
                return (new \DateTimeImmutable(sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], ($m[6] ?? '') !== '' ? $m[6] : '00'), new \DateTimeZone($tz)))->getTimestamp();
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * Turns the DN into an OU path below the search base: "CN=Ann,OU=Lab 1,OU=Campus,DC=x" becomes "/Campus/Lab 1".
     */
    public static function ouPath(string $dn, string $baseDn): string
    {
        $rdns = self::splitDn($dn);
        $baseCount = count(self::splitDn($baseDn));
        $parents = array_slice($rdns, 1, max(0, count($rdns) - 1 - $baseCount));
        $names = [];
        foreach (array_reverse($parents) as $rdn) {
            if (stripos($rdn, 'OU=') === 0 || stripos($rdn, 'CN=') === 0) {
                $names[] = trim(str_replace(['/', '\\,'], ['-', ','], substr($rdn, 3)));
            }
        }

        return $names === [] ? '' : '/'.implode('/', $names);
    }

    /**
     * @return array<int,string>
     */
    public static function splitDn(string $dn): array
    {
        $parts = preg_split('/(?<!\\\\),/', $dn) ?: [];

        return array_values(array_filter(array_map('trim', $parts), fn ($p) => $p !== ''));
    }

    /**
     * Refuses a filter that is not a single balanced parenthesised expression (stops the form being used to inject extra clauses).
     */
    public static function validFilter(string $filter): bool
    {
        $filter = trim($filter);
        if ($filter === '' || $filter[0] !== '(' || substr($filter, -1) !== ')') {
            return false;
        }
        $depth = 0;
        $len = strlen($filter);
        for ($i = 0; $i < $len; $i++) {
            $c = $filter[$i];
            if ($c === '\\') {
                $i++;
                continue;
            }
            if ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
                if ($depth < 0 || ($depth === 0 && $i < $len - 1)) {
                    return false;
                }
            }
        }

        return $depth === 0;
    }

    /**
     * @throws LdapException
     */
    private function connect(ConnectorContext $c): void
    {
        $encryption = (string) ($c->config('encryption') ?: 'ldaps');
        if (! in_array($encryption, ['ldaps', 'starttls', 'none'], true)) {
            throw new LdapException('Connection security must be ldaps, starttls or none.');
        }
        if ($encryption === 'none' && ! (bool) $c->config('allow_plaintext', false)) {
            throw new LdapException('An unencrypted connection is refused. Use LDAPS or StartTLS (or tick the lab override).');
        }
        $this->ldap->open([
            'host' => (string) $c->config('host'),
            'port' => $c->config('port') !== null ? (int) $c->config('port') : ($encryption === 'ldaps' ? 636 : 389),
            'encryption' => $encryption,
            'tls_verify' => ! (bool) $c->config('tls_skip_verify', false),
            'ca_file' => $c->config('ca_file'),
            'bind_dn' => (string) $c->config('bind_dn'),
            'bind_password' => (string) $c->secret('bind_password', ''),
            'timeout' => 10,
        ]);
    }

    private function filter(ConnectorContext $c, string $key, string $default): string
    {
        $filter = (string) ($c->config($key) ?: $default);
        if (! self::validFilter($filter)) {
            throw new LdapException('The filter for "'.$key.'" is not a single, balanced LDAP filter such as (objectClass=user).');
        }

        return $filter;
    }

    private function safeClose(): void
    {
        try {
            $this->ldap->close();
        } catch (Throwable) {
        }
    }

    /**
     * @param  array<string,mixed>  $entry
     */
    private function first(array $entry, string $attr): ?string
    {
        $v = $entry[strtolower($attr)] ?? null;
        $v = is_array($v) ? ($v[0] ?? null) : $v;
        $v = $v === null ? null : trim((string) $v);

        return $v === '' ? null : $v;
    }

    /**
     * @param  array<string,mixed>  $entry
     */
    private function identifier(array $entry, string $attrId): string
    {
        return $this->first($entry, $attrId) ?? $this->first($entry, 'entryuuid') ?? strtolower((string) $entry['dn']);
    }

    /**
     * @param  array<string,mixed>  $entry
     */
    private function enabled(array $entry, string $attr): bool
    {
        $v = $this->first($entry, $attr);
        if ($v === null) {
            return true;
        }
        if ($attr === 'useraccountcontrol') {
            return ((int) $v & 2) === 0;
        }
        if ($attr === 'nsaccountlock') {
            return strtolower($v) !== 'true';
        }

        return ! in_array(strtolower($v), ['true', '1', 'yes', 'disabled'], true);
    }
}
