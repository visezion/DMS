<?php

namespace App\Services\Identity\Sync;

/**
 * A normalised read of an external directory. Entries are plain arrays so a connector never needs the DMS models:
 *  users:     dn, external_id, username, display_name, email, employee_id, department, title, location, enabled(bool), ou(path)
 *  groups:    dn, external_id, name, description, members(list of DNs), ou
 *  computers: dn, external_id, name, dns_name, os, enabled(bool), ou
 */
final class DirectorySnapshot
{
    /**
     * @param  array<int,array<string,mixed>>  $users
     * @param  array<int,array<string,mixed>>  $groups
     * @param  array<int,array<string,mixed>>  $computers
     */
    public function __construct(
        public readonly array $users = [],
        public readonly array $groups = [],
        public readonly array $computers = [],
        public readonly bool $groupsIncluded = true,
        public readonly bool $computersIncluded = true,
    ) {
    }
}
