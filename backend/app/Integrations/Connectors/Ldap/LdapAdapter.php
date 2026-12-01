<?php

namespace App\Integrations\Connectors\Ldap;

/**
 * Network seam for the LDAP connector. Production uses PHP's ext-ldap (PhpLdapAdapter); tests bind a fake, so no test
 * touches the network. One instance serves one connection.
 */
interface LdapAdapter
{
    /**
     * Connect and bind. $options: host, port, encryption (ldaps|starttls|none), tls_verify, ca_file, bind_dn, bind_password, timeout.
     *
     * @param  array<string,mixed>  $options
     *
     * @throws LdapException
     */
    public function open(array $options): void;

    /**
     * Entries are arrays: 'dn' => string and every requested attribute (lower-case name) => list<string>. Binary identifiers
     * (objectGUID, objectSid) are returned as lower-case hex.
     *
     * @param  array<int,string>  $attributes
     * @return iterable<int,array<string,mixed>>
     *
     * @throws LdapException
     */
    public function search(string $baseDn, string $filter, array $attributes, string $scope = 'sub', int $limit = 0): iterable;

    public function close(): void;
}
