<?php

namespace App\Services\GroupPolicy\Setup;

use App\Integrations\Connectors\SambaAdConnector;
use App\Services\GroupPolicy\GroupPolicyAvailability;
use RuntimeException;

/** ext-ldap implementation, bound as the administrator (user@realm) over LDAPS or StartTLS with certificate checks as configured. */
final class PhpLdapSambaDirectoryAdmin implements SambaDirectoryAdmin
{
    private const UAC_NORMAL_NO_EXPIRY = 66048; // NORMAL_ACCOUNT | DONT_EXPIRE_PASSWORD

    /** @var \LDAP\Connection|null */
    private $link = null;
    private string $base = '';
    private string $realm = '';

    public function __construct(private readonly GroupPolicyAvailability $availability)
    {
    }

    public function open(string $adminUser, #[\SensitiveParameter] string $adminPassword): void
    {
        if (! extension_loaded('ldap')) {
            throw new RuntimeException('The PHP "ldap" extension is not installed on this server.');
        }
        $context = $this->availability->context() ?? throw new RuntimeException('Enable the Samba AD connection first.');
        $this->base = trim((string) $context->config('base_dn'));
        $this->realm = strtolower(trim((string) $context->config('realm')));
        $bind = str_contains($adminUser, '@') || str_contains($adminUser, '\\') || str_contains($adminUser, '=') ? $adminUser : $adminUser.'@'.$this->realm;
        $o = SambaAdConnector::connectionOptions($context, $bind, $adminPassword);
        ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, $o['tls_verify'] ? LDAP_OPT_X_TLS_DEMAND : LDAP_OPT_X_TLS_NEVER);
        if (! empty($o['ca_file']) && is_readable((string) $o['ca_file'])) {
            ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, (string) $o['ca_file']);
        }
        $link = @ldap_connect(($o['encryption'] === 'ldaps' ? 'ldaps://' : 'ldap://').$o['host'].':'.$o['port']);
        if ($link === false) {
            throw new RuntimeException('Could not connect to the domain controller.');
        }
        ldap_set_option($link, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($link, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($link, LDAP_OPT_NETWORK_TIMEOUT, 10);
        if ($o['encryption'] === 'starttls' && ! @ldap_start_tls($link)) {
            throw new RuntimeException('StartTLS to the domain controller failed, so DMS will not send passwords.');
        }
        if (! @ldap_bind($link, $bind, $adminPassword)) {
            throw new RuntimeException('The domain controller refused the administrator login: '.ldap_error($link));
        }
        $this->link = $link;
    }

    public function ensureOu(string $dn, string $description): bool
    {
        if ($this->exists($dn)) {
            return false;
        }
        $name = preg_match('/^OU=((?:\\\\.|[^,])+)/i', $dn, $m) === 1 ? stripslashes($m[1]) : throw new RuntimeException('Not an OU: '.$dn);
        if (! @ldap_add($this->link, $dn, ['objectClass' => ['top', 'organizationalUnit'], 'ou' => $name, 'description' => $description])) {
            throw new RuntimeException('Could not create '.$dn.': '.ldap_error($this->link));
        }

        return true;
    }

    public function ensureAccount(string $sam, string $ouDn, string $description, #[\SensitiveParameter] string $password): array
    {
        $existing = $this->findDn('(&(objectClass=user)(sAMAccountName='.ldap_escape($sam, '', LDAP_ESCAPE_FILTER).'))');
        $pwd = mb_convert_encoding('"'.$password.'"', 'UTF-16LE', 'UTF-8');
        if ($existing === null) {
            $dn = 'CN='.ldap_escape($sam, '', LDAP_ESCAPE_DN).','.$ouDn;
            $ok = @ldap_add($this->link, $dn, [
                'objectClass' => ['top', 'person', 'organizationalPerson', 'user'],
                'cn' => $sam, 'sAMAccountName' => $sam, 'userPrincipalName' => $sam.'@'.$this->realm,
                'description' => $description, 'unicodePwd' => $pwd, 'userAccountControl' => (string) self::UAC_NORMAL_NO_EXPIRY,
            ]);
            if (! $ok) {
                throw new RuntimeException('Could not create the account '.$sam.': '.ldap_error($this->link));
            }
            $created = true;
        } else {
            $dn = $existing;
            if (! @ldap_mod_replace($this->link, $dn, ['unicodePwd' => $pwd, 'userAccountControl' => (string) self::UAC_NORMAL_NO_EXPIRY, 'description' => $description])) {
                throw new RuntimeException('Could not reset the account '.$sam.': '.ldap_error($this->link));
            }
            $created = false;
        }

        return ['dn' => $dn, 'sid' => $this->sid($dn), 'created' => $created];
    }

    public function ensureGroup(string $dn, string $sam, string $description): bool
    {
        if ($this->exists($dn)) {
            return false;
        }
        $cn = preg_match('/^CN=((?:\\\\.|[^,])+)/i', $dn, $m) === 1 ? stripslashes($m[1]) : throw new RuntimeException('Not a group DN: '.$dn);
        // groupType: GLOBAL_GROUP | SECURITY_ENABLED
        if (! @ldap_add($this->link, $dn, ['objectClass' => ['top', 'group'], 'cn' => $cn, 'sAMAccountName' => $sam, 'groupType' => '-2147483646', 'description' => $description])) {
            throw new RuntimeException('Could not create the group '.$dn.': '.ldap_error($this->link));
        }

        return true;
    }

    public function schemaGuid(string $attribute): ?string
    {
        $root = @ldap_read($this->link, '', '(objectClass=*)', ['schemaNamingContext']);
        $e = $root === false ? false : ldap_first_entry($this->link, $root);
        $schema = $e === false ? false : @ldap_get_values($this->link, $e, 'schemaNamingContext');
        if (! is_array($schema) || ! isset($schema[0])) {
            return null;
        }
        $r = @ldap_search($this->link, (string) $schema[0], '(lDAPDisplayName='.ldap_escape($attribute, '', LDAP_ESCAPE_FILTER).')', ['schemaIDGUID'], 0, 1);
        $e = $r === false ? false : ldap_first_entry($this->link, $r);
        $guid = $e === false ? false : @ldap_get_values_len($this->link, $e, 'schemaIDGUID');

        return is_array($guid) && isset($guid[0]) ? \App\Services\Identity\Lifecycle\PhpLdapAdAccountDirectory::guidToString($guid[0]) : null;
    }

    public function usersIn(string $ouDn): array
    {
        $r = @ldap_search($this->link, $ouDn, '(&(objectCategory=person)(objectClass=user))', ['1.1']);
        $out = [];
        for ($e = $r === false ? false : ldap_first_entry($this->link, $r); $e !== false; $e = ldap_next_entry($this->link, $e)) {
            $out[] = (string) ldap_get_dn($this->link, $e);
        }

        return $out;
    }

    public function addToGroup(string $groupSam, string $memberDn): void
    {
        $group = $this->findDn('(&(objectClass=group)(sAMAccountName='.ldap_escape($groupSam, '', LDAP_ESCAPE_FILTER).'))')
            ?? throw new RuntimeException('The group "'.$groupSam.'" was not found.');
        if (! @ldap_mod_add($this->link, $group, ['member' => $memberDn])) {
            $error = ldap_error($this->link);
            if (stripos($error, 'exists') === false) {
                throw new RuntimeException('Could not add the account to "'.$groupSam.'": '.$error);
            }
        }
    }

    public function accountSid(string $sam): ?string
    {
        $dn = $this->findDn('(&(objectClass=user)(sAMAccountName='.ldap_escape($sam, '', LDAP_ESCAPE_FILTER).'))');

        return $dn === null ? null : $this->sid($dn);
    }

    public function deleteDmsAccount(string $sam, string $ouDn, string $descriptionPrefix): bool
    {
        $r = @ldap_search($this->link, $ouDn, '(&(objectClass=user)(sAMAccountName='.ldap_escape($sam, '', LDAP_ESCAPE_FILTER).'))', ['description'], 0, 1);
        $e = $r === false ? false : ldap_first_entry($this->link, $r);
        if ($e === false) {
            return false;
        }
        $description = (array) (@ldap_get_values($this->link, $e, 'description') ?: []);
        if (! str_starts_with((string) ($description[0] ?? ''), $descriptionPrefix)) {
            return false;
        }
        $dn = (string) ldap_get_dn($this->link, $e);
        if (! @ldap_delete($this->link, $dn)) {
            throw new RuntimeException('Could not remove '.$dn.': '.ldap_error($this->link));
        }

        return true;
    }

    public function close(): void
    {
        if ($this->link !== null) {
            @ldap_unbind($this->link);
            $this->link = null;
        }
    }

    private function exists(string $dn): bool
    {
        $r = @ldap_read($this->link, $dn, '(objectClass=*)', ['1.1']);

        return $r !== false && ldap_count_entries($this->link, $r) > 0;
    }

    private function findDn(string $filter): ?string
    {
        $r = @ldap_search($this->link, $this->base, $filter, ['1.1'], 0, 1);
        if ($r === false) {
            return null;
        }
        $e = ldap_first_entry($this->link, $r);

        return $e === false ? null : (string) ldap_get_dn($this->link, $e);
    }

    /** objectSid as S-1-5-21-…, read from the account. */
    private function sid(string $dn): string
    {
        $r = @ldap_read($this->link, $dn, '(objectClass=*)', ['objectSid']);
        $e = $r === false ? false : ldap_first_entry($this->link, $r);
        $values = $e === false ? false : @ldap_get_values_len($this->link, $e, 'objectSid');
        if ($values === false || ! isset($values[0])) {
            throw new RuntimeException('Could not read the security identifier of '.$dn.'.');
        }

        return self::sidToString($values[0]);
    }

    public static function sidToString(string $binary): string
    {
        $revision = ord($binary[0]);
        $count = ord($binary[1]);
        $authority = hexdec(bin2hex(substr($binary, 2, 6)));
        $sid = 'S-'.$revision.'-'.$authority;
        for ($i = 0; $i < $count; $i++) {
            $sid .= '-'.unpack('V', substr($binary, 8 + 4 * $i, 4))[1];
        }

        return $sid;
    }
}
