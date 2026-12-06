<?php

namespace App\Services\Identity\Lifecycle;

use App\Integrations\Connectors\SambaAdConnector;
use App\Integrations\Contracts\ConnectorContext;
use App\Services\GroupPolicy\Setup\PhpLdapSambaDirectoryAdmin;
use RuntimeException;

/** ext-ldap implementation: binds as the lifecycle account (else the sign-in account) over LDAPS or StartTLS, with certificate checks as configured. */
final class PhpLdapAdAccountDirectory implements AdAccountDirectory
{
    private const PAGE_SIZE = 500;
    private const USER_FILTER = '(&(objectCategory=person)(objectClass=user))';

    /** @var \LDAP\Connection|null */
    private $link = null;

    public function open(ConnectorContext $context): void
    {
        if (! extension_loaded('ldap')) {
            throw new RuntimeException('The PHP "ldap" extension is not installed on this server.');
        }
        [$bindDn, $password] = self::account($context);
        if ($bindDn === '' || $password === '') {
            throw new RuntimeException('The Samba AD connection has no account DMS can use. Run Group Policy > Domain connection > Set up automatically.');
        }
        $o = SambaAdConnector::connectionOptions($context, $bindDn, $password);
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
            throw new RuntimeException('StartTLS to the domain controller failed.');
        }
        if (! @ldap_bind($link, $bindDn, $password)) {
            throw new RuntimeException('The domain controller refused the DMS account: '.ldap_error($link));
        }
        $this->link = $link;
    }

    /**
     * The lifecycle account when one is set, else the sign-in account.
     *
     * @return array{0:string,1:string}
     */
    public static function account(ConnectorContext $context): array
    {
        $dn = trim((string) $context->config('sync_bind_dn'));
        $password = (string) $context->secret('sync_bind_password', '');
        if ($dn !== '' && $password !== '') {
            return [$dn, $password];
        }

        return [trim((string) $context->config('bind_dn')), (string) $context->secret('bind_password', '')];
    }

    public function accounts(string $baseDn, string $markerAttribute): array
    {
        $attributes = ['sAMAccountName', 'userAccountControl', 'objectGUID', 'objectSid', 'description', $markerAttribute];
        $out = [];
        $cookie = '';
        do {
            $controls = [['oid' => LDAP_CONTROL_PAGEDRESULTS, 'value' => ['size' => self::PAGE_SIZE, 'cookie' => $cookie]]];
            $r = @ldap_search($this->link, $baseDn, self::USER_FILTER, $attributes, 0, -1, -1, LDAP_DEREF_NEVER, $controls);
            if ($r === false) {
                throw new RuntimeException('Could not read the accounts in '.$baseDn.': '.ldap_error($this->link));
            }
            $responseControls = [];
            ldap_parse_result($this->link, $r, $code, $matched, $message, $referrals, $responseControls);
            for ($e = ldap_first_entry($this->link, $r); $e !== false; $e = ldap_next_entry($this->link, $e)) {
                $guid = @ldap_get_values_len($this->link, $e, 'objectGUID');
                $sid = @ldap_get_values_len($this->link, $e, 'objectSid');
                if (! is_array($guid) || ! isset($guid[0])) {
                    continue;
                }
                $out[] = new AdAccount(
                    dn: (string) ldap_get_dn($this->link, $e),
                    guid: self::guidToString($guid[0]),
                    sid: is_array($sid) && isset($sid[0]) ? PhpLdapSambaDirectoryAdmin::sidToString($sid[0]) : '',
                    sam: $this->first($e, 'sAMAccountName') ?? '',
                    uac: (int) ($this->first($e, 'userAccountControl') ?? 0),
                    marker: $this->first($e, $markerAttribute),
                    description: $this->first($e, 'description'),
                );
            }
            $cookie = $responseControls[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? '';
        } while (is_string($cookie) && $cookie !== '');

        return $out;
    }

    public function setEnabled(AdAccount $account, bool $enabled, string $markerAttribute, string $marker): void
    {
        $uac = $enabled ? ($account->uac & ~AdAccount::ACCOUNTDISABLE) : ($account->uac | AdAccount::ACCOUNTDISABLE);
        if (! @ldap_mod_replace($this->link, $account->dn, ['userAccountControl' => (string) $uac, $markerAttribute => $marker])) {
            throw new RuntimeException('Could not '.($enabled ? 'enable ' : 'disable ').$account->sam.': '.ldap_error($this->link));
        }
    }

    public function move(string $dn, string $newParentDn): string
    {
        $rdn = preg_match('/^((?:\\\\.|[^,])+),/s', $dn, $m) === 1 ? $m[1] : throw new RuntimeException('Not a DN: '.$dn);
        if (! @ldap_rename($this->link, $dn, $rdn, $newParentDn, true)) {
            throw new RuntimeException('Could not move '.$dn.' to '.$newParentDn.': '.ldap_error($this->link));
        }

        return $rdn.','.$newParentDn;
    }

    public function ensureOu(string $dn, string $description): bool
    {
        $r = @ldap_read($this->link, $dn, '(objectClass=*)', ['1.1']);
        if ($r !== false && ldap_count_entries($this->link, $r) > 0) {
            return false;
        }
        $name = preg_match('/^OU=((?:\\\\.|[^,])+)/i', $dn, $m) === 1 ? stripslashes($m[1]) : throw new RuntimeException('Not an OU: '.$dn);
        if (! @ldap_add($this->link, $dn, ['objectClass' => ['top', 'organizationalUnit'], 'ou' => $name, 'description' => $description])) {
            throw new RuntimeException('Could not create '.$dn.': '.ldap_error($this->link));
        }

        return true;
    }

    public function delete(string $dn): void
    {
        if (! @ldap_delete($this->link, $dn)) {
            throw new RuntimeException('Could not delete '.$dn.': '.ldap_error($this->link));
        }
    }

    public function groups(string $ouDn): array
    {
        $r = @ldap_search($this->link, $ouDn, '(objectClass=group)', ['sAMAccountName', 'objectGUID', 'member'], 0, -1, -1, LDAP_DEREF_NEVER);
        if ($r === false) {
            if (ldap_errno($this->link) === 32) { // no such object: the OU is not there yet
                return [];
            }
            throw new RuntimeException('Could not read the groups in '.$ouDn.': '.ldap_error($this->link));
        }
        $out = [];
        for ($e = ldap_first_entry($this->link, $r); $e !== false; $e = ldap_next_entry($this->link, $e)) {
            $dn = (string) ldap_get_dn($this->link, $e);
            $guid = @ldap_get_values_len($this->link, $e, 'objectGUID');
            $out[] = new AdGroup($dn, is_array($guid) && isset($guid[0]) ? self::guidToString($guid[0]) : '', $this->first($e, 'sAMAccountName') ?? '', $this->members($e, $dn));
        }

        return $out;
    }

    /**
     * The member values of a group entry. A directory returns at most MaxValRange values at once and then names the attribute
     * "member;range=0-1499"; the rest is read range by range.
     *
     * @return list<string>
     */
    private function members($entry, string $dn): array
    {
        $members = [];
        $rangeEnd = null;
        $attrs = ldap_get_attributes($this->link, $entry);
        for ($i = 0; $i < (int) ($attrs['count'] ?? 0); $i++) {
            $name = (string) $attrs[$i];
            if (strcasecmp($name, 'member') === 0 || stripos($name, 'member;range=') === 0) {
                $values = $attrs[$name];
                for ($j = 0; $j < (int) ($values['count'] ?? 0); $j++) {
                    $members[] = strtolower((string) $values[$j]);
                }
                if (preg_match('/;range=\d+-(\d+)$/i', $name, $m) === 1) {
                    $rangeEnd = (int) $m[1];
                }
            }
        }
        while ($rangeEnd !== null) {
            $start = $rangeEnd + 1;
            $rangeEnd = null;
            $r = @ldap_read($this->link, $dn, '(objectClass=*)', ['member;range='.$start.'-*']);
            $e = $r !== false ? ldap_first_entry($this->link, $r) : false;
            if ($e === false) {
                throw new RuntimeException('Could not read all members of '.$dn.': '.ldap_error($this->link));
            }
            $attrs = ldap_get_attributes($this->link, $e);
            for ($i = 0; $i < (int) ($attrs['count'] ?? 0); $i++) {
                $name = (string) $attrs[$i];
                if (stripos($name, 'member;range=') !== 0) {
                    continue;
                }
                $values = $attrs[$name];
                for ($j = 0; $j < (int) ($values['count'] ?? 0); $j++) {
                    $members[] = strtolower((string) $values[$j]);
                }
                if (preg_match('/;range=\d+-(\d+)$/i', $name, $m) === 1) {
                    $rangeEnd = (int) $m[1]; // "*" as the end means this was the last range
                }
            }
        }

        return array_values(array_unique($members));
    }

    public function ensureGroup(string $dn, string $sam, string $description): bool
    {
        $r = @ldap_read($this->link, $dn, '(objectClass=group)', ['1.1']);
        if ($r !== false && ldap_count_entries($this->link, $r) > 0) {
            return false;
        }
        $cn = preg_match('/^CN=((?:\\\\.|[^,])+)/i', $dn, $m) === 1 ? stripslashes($m[1]) : throw new RuntimeException('Not a group DN: '.$dn);
        // groupType: global (0x2) security (0x80000000) group.
        if (! @ldap_add($this->link, $dn, ['objectClass' => ['top', 'group'], 'cn' => $cn, 'sAMAccountName' => $sam, 'groupType' => '-2147483646', 'description' => $description])) {
            throw new RuntimeException('Could not create the group '.$dn.': '.ldap_error($this->link));
        }

        return true;
    }

    public function addMember(string $groupDn, string $memberDn): void
    {
        if (! @ldap_mod_add($this->link, $groupDn, ['member' => $memberDn]) && ! in_array(ldap_errno($this->link), [20, 68], true)) { // already a member (Samba and AD answer 68, OpenLDAP 20)
            throw new RuntimeException('Could not add '.$memberDn.' to '.$groupDn.': '.ldap_error($this->link));
        }
    }

    public function removeMember(string $groupDn, string $memberDn): void
    {
        if (! @ldap_mod_del($this->link, $groupDn, ['member' => $memberDn]) && ! in_array(ldap_errno($this->link), [16, 53], true)) { // not a member
            throw new RuntimeException('Could not remove '.$memberDn.' from '.$groupDn.': '.ldap_error($this->link));
        }
    }

    public function close(): void
    {
        if ($this->link !== null) {
            @ldap_unbind($this->link);
            $this->link = null;
        }
    }

    /** objectGUID (little-endian first three fields) as the usual 8-4-4-4-12 text. */
    public static function guidToString(string $binary): string
    {
        if (strlen($binary) !== 16) {
            return bin2hex($binary);
        }
        $hex = bin2hex($binary);
        $swap = fn (string $h) => implode('', array_reverse(str_split($h, 2)));

        return $swap(substr($hex, 0, 8)).'-'.$swap(substr($hex, 8, 4)).'-'.$swap(substr($hex, 12, 4)).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    private function first($entry, string $attribute): ?string
    {
        $v = @ldap_get_values($this->link, $entry, $attribute);

        return is_array($v) && isset($v[0]) ? (string) $v[0] : null;
    }
}
