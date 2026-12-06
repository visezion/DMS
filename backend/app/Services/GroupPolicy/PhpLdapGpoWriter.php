<?php

namespace App\Services\GroupPolicy;

use App\Integrations\Connectors\SambaAdConnector;
use RuntimeException;

/**
 * ext-ldap writer that binds as the Group Policy admin (user@realm) over LDAPS or StartTLS with the connection's certificate
 * checks; the password exists only in memory. Replacements are one atomic modify: remove the exact old value, add the new one.
 */
final class PhpLdapGpoWriter implements GpoLdapWriter
{
    private const ATTRIBUTES = ['displayname', 'flags', 'gplink', 'gpcwqlfilter'];

    private const WMI_ATTRIBUTES = ['objectclass', 'mswmi-id', 'mswmi-name', 'mswmi-parm1', 'mswmi-parm2', 'mswmi-author', 'mswmi-changedate', 'mswmi-creationdate', 'instancetype', 'showinadvancedviewonly'];

    public function __construct(private readonly GroupPolicyAvailability $availability)
    {
    }

    public function replace(string $dn, string $attribute, ?string $oldValue, ?string $newValue): void
    {
        if (! in_array(strtolower($attribute), self::ATTRIBUTES, true)) {
            throw new RuntimeException('DMS only changes the name, the status, the links and the WMI filter of Group Policy objects.');
        }
        $link = $this->connect();
        try {
            $changes = [];
            if ($oldValue !== null && $oldValue !== '') {
                $changes[] = ['attrib' => $attribute, 'modtype' => LDAP_MODIFY_BATCH_REMOVE, 'values' => [$oldValue]];
            }
            if ($newValue !== null && $newValue !== '') {
                $changes[] = ['attrib' => $attribute, 'modtype' => LDAP_MODIFY_BATCH_ADD, 'values' => [$newValue]];
            }
            if ($changes !== [] && ! @ldap_modify_batch($link, $dn, $changes)) {
                $error = ldap_error($link);
                throw new RuntimeException(stripos($error, 'no such attribute') !== false
                    ? 'This was changed in the directory since the page was loaded. Reload and try again.'
                    : 'The domain controller refused the change: '.$error);
            }
        } finally {
            @ldap_unbind($link);
        }
    }

    public function deleteIncompleteGpo(string $dn): void
    {
        $base = GpoRules::squash($this->availability->baseDn());
        if ($base === '' || preg_match('/^CN=(\{[0-9A-F-]{36}\}),CN=Policies,CN=System,(.+)$/i', GpoRules::squash($dn), $m) !== 1
            || strcasecmp($m[2], $base) !== 0 || GpoRules::normalizeGuid($m[1]) === null || GpoRules::isProtected($m[1])) {
            throw new RuntimeException('DMS only removes incomplete Group Policy objects.');
        }
        $link = $this->connect();
        try {
            $this->deleteTree($link, $dn, 0);
        } finally {
            @ldap_unbind($link);
        }
    }

    /** @param \LDAP\Connection $link */
    private function deleteTree($link, string $dn, int $depth): void
    {
        if ($depth > 4) {
            throw new RuntimeException('The Group Policy object is nested deeper than expected; DMS stopped.');
        }
        $children = @ldap_list($link, $dn, '(objectClass=*)', ['1.1']);
        if ($children !== false) {
            for ($e = ldap_first_entry($link, $children); $e !== false; $e = ldap_next_entry($link, $e)) {
                $this->deleteTree($link, (string) ldap_get_dn($link, $e), $depth + 1);
            }
        }
        if (! @ldap_delete($link, $dn)) {
            throw new RuntimeException('The domain controller refused to remove '.$dn.': '.ldap_error($link));
        }
    }

    public function addWmiFilter(string $dn, array $attributes): void
    {
        $this->assertWmiDn($dn);
        $entry = [];
        foreach ($attributes as $name => $value) {
            if (! in_array(strtolower($name), self::WMI_ATTRIBUTES, true) || ! is_string($value) || $value === '' || strlen($value) > 8000) {
                throw new RuntimeException('DMS refused a WMI filter attribute it did not build.');
            }
            $entry[$name] = $value;
        }
        $link = $this->connect();
        try {
            if (! @ldap_add($link, $dn, $entry)) {
                throw new RuntimeException('The domain controller refused the WMI filter: '.ldap_error($link));
            }
        } finally {
            @ldap_unbind($link);
        }
    }

    public function deleteWmiFilter(string $dn): void
    {
        $this->assertWmiDn($dn);
        $link = $this->connect();
        try {
            if (! @ldap_delete($link, $dn)) {
                throw new RuntimeException('The domain controller refused to remove the WMI filter: '.ldap_error($link));
            }
        } finally {
            @ldap_unbind($link);
        }
    }

    private function assertWmiDn(string $dn): void
    {
        $base = GpoRules::squash($this->availability->baseDn());
        if ($base === '' || preg_match('/^CN=(\{[0-9A-F-]{36}\}),CN=SOM,CN=WMIPolicy,CN=System,(.+)$/i', GpoRules::squash($dn), $m) !== 1
            || strcasecmp($m[2], $base) !== 0 || GpoRules::normalizeGuid($m[1]) === null) {
            throw new RuntimeException('DMS only adds and removes WMI filters.');
        }
    }

    public function verifyLogin(#[\SensitiveParameter] string $password): void
    {
        @ldap_unbind($this->connect($password));
    }

    /** @return \LDAP\Connection */
    private function connect(#[\SensitiveParameter] ?string $withPassword = null)
    {
        if (! extension_loaded('ldap')) {
            throw new RuntimeException('The PHP "ldap" extension is not installed on this server.');
        }
        $context = $this->availability->context() ?? throw new GpoUnavailableException(GpoCapability::unavailable(GpoCapability::MODULE_OFF)->message);
        $user = trim((string) $context->config('gpo_admin_user'));
        $password = $withPassword ?? $this->availability->adminPassword();
        if ($user === '' || $password === '') {
            throw new GpoUnavailableException(GpoCapability::unavailable($user === '' ? GpoCapability::CREDENTIALS_MISSING : GpoCapability::LOCKED)->message);
        }
        $options = SambaAdConnector::connectionOptions($context, $user.'@'.strtolower(trim((string) $context->config('realm'))), $password);

        ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, $options['tls_verify'] ? LDAP_OPT_X_TLS_DEMAND : LDAP_OPT_X_TLS_NEVER);
        if (! empty($options['ca_file']) && is_readable((string) $options['ca_file'])) {
            ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, (string) $options['ca_file']);
        }
        $link = @ldap_connect(($options['encryption'] === 'ldaps' ? 'ldaps://' : 'ldap://').$options['host'].':'.$options['port']);
        if ($link === false) {
            throw new RuntimeException('Could not connect to the domain controller.');
        }
        ldap_set_option($link, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($link, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($link, LDAP_OPT_NETWORK_TIMEOUT, 10);
        if ($options['encryption'] === 'starttls' && ! @ldap_start_tls($link)) {
            @ldap_unbind($link);
            throw new RuntimeException('StartTLS to the domain controller failed.');
        }
        if (! @ldap_bind($link, (string) $options['bind_dn'], $password)) {
            $error = ldap_error($link);
            @ldap_unbind($link);
            throw new RuntimeException('The domain controller refused the Group Policy admin account: '.$error);
        }

        return $link;
    }
}
