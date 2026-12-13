<?php

namespace App\Integrations\Connectors\Ldap;

/**
 * ext-ldap implementation. Not exercised by the test suite (no network, and the extension is optional on the host);
 * it must be verified against a real directory (docs/strategy/IDENTITY.md, "What needs a real AD to verify").
 */
final class PhpLdapAdapter implements LdapAdapter
{
    private const BINARY = ['objectguid', 'objectsid'];

    /** @var \LDAP\Connection|resource|null */
    private $link = null;

    public function open(array $options): void
    {
        if (! extension_loaded('ldap')) {
            throw new LdapException('The PHP "ldap" extension is not installed on this server. Enable extension=ldap in php.ini.');
        }
        $encryption = (string) ($options['encryption'] ?? 'ldaps');
        $host = (string) $options['host'];
        $port = (int) ($options['port'] ?? ($encryption === 'ldaps' ? 636 : 389));
        $verify = (bool) ($options['tls_verify'] ?? true);

        // Process-wide TLS options must be set before ldap_connect().
        ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, $verify ? LDAP_OPT_X_TLS_DEMAND : LDAP_OPT_X_TLS_NEVER);
        if (! empty($options['ca_file']) && is_readable((string) $options['ca_file'])) {
            ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, (string) $options['ca_file']);
        }
        $uri = ($encryption === 'ldaps' ? 'ldaps://' : 'ldap://').$host.':'.$port;
        $link = @ldap_connect($uri);
        if ($link === false) {
            throw new LdapException('Could not create an LDAP connection to '.$host.'.');
        }
        ldap_set_option($link, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($link, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($link, LDAP_OPT_NETWORK_TIMEOUT, (int) ($options['timeout'] ?? 10));
        if ($encryption === 'starttls' && ! @ldap_start_tls($link)) {
            throw new LdapException('StartTLS failed: '.ldap_error($link));
        }
        $dn = (string) ($options['bind_dn'] ?? '');
        $password = (string) ($options['bind_password'] ?? '');
        if ($dn === '' || $password === '') {
            // An empty password turns a simple bind into an anonymous ("unauthenticated") bind that "succeeds".
            throw new LdapException('A bind account and password are required.');
        }
        if (! @ldap_bind($link, $dn, $password)) {
            $errno = ldap_errno($link);
            // -1 server down, -5 timeout, -11 connect error, -2 local error (DNS or TLS handshake): the server was never reached,
            // which is a different problem from a server that answered and said no.
            if (in_array($errno, [-1, -2, -5, -11], true)) {
                throw new LdapException('Could not reach the directory server '.$host.':'.$port.' ('.ldap_error($link).'). Check the address, the port, the firewall and DNS.');
            }
            throw new LdapException('The directory refused the bind account: '.ldap_error($link));
        }
        $this->link = $link;
    }

    public function search(string $baseDn, string $filter, array $attributes, string $scope = 'sub', int $limit = 0): iterable
    {
        $fn = $scope === 'base' ? 'ldap_read' : 'ldap_search';
        $cookie = '';
        $count = 0;
        do {
            $controls = [['oid' => LDAP_CONTROL_PAGEDRESULTS, 'iscritical' => false, 'value' => ['size' => 500, 'cookie' => $cookie]]];
            $result = @$fn($this->link, $baseDn, $filter, $attributes, 0, $limit, 0, LDAP_DEREF_NEVER, $controls);
            if ($result === false) {
                throw new LdapException('Directory search failed: '.ldap_error($this->link));
            }
            $entries = ldap_get_entries($this->link, $result);
            for ($i = 0; $i < ($entries['count'] ?? 0); $i++) {
                yield $this->normalise($entries[$i]);
                if ($limit > 0 && ++$count >= $limit) {
                    return;
                }
            }
            $cookie = '';
            if (@ldap_parse_result($this->link, $result, $code, $matched, $message, $referrals, $responseControls)) {
                $cookie = (string) ($responseControls[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? '');
            }
        } while ($cookie !== '');
    }

    public function close(): void
    {
        if ($this->link !== null) {
            @ldap_unbind($this->link);
            $this->link = null;
        }
    }

    /**
     * @param  array<string|int,mixed>  $entry
     * @return array<string,mixed>
     */
    private function normalise(array $entry): array
    {
        $out = ['dn' => (string) $entry['dn']];
        for ($i = 0; $i < ($entry['count'] ?? 0); $i++) {
            $name = strtolower((string) $entry[$i]);
            $values = [];
            for ($j = 0; $j < ($entry[$name]['count'] ?? 0); $j++) {
                $v = (string) $entry[$name][$j];
                $values[] = in_array($name, self::BINARY, true) ? bin2hex($v) : $v;
            }
            $out[$name] = $values;
        }

        return $out;
    }
}
