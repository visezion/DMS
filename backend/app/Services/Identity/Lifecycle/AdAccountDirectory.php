<?php

namespace App\Services\Identity\Lifecycle;

use App\Integrations\Contracts\ConnectorContext;

/**
 * Samba AD access of the account lifecycle: read the accounts of the managed OU, turn them off and on, move them into and out of
 * the quarantine OU and the role OUs, delete an account DMS disabled long ago, and keep the membership of the DMS security
 * groups (OU=DMS Groups) that role rules give. Binds with the lifecycle account of the Samba AD connection
 * (falling back to the sign-in account) over LDAPS or StartTLS. Tests bind Tests\Support\FakeAdAccountDirectory.
 */
interface AdAccountDirectory
{
    public function open(ConnectorContext $context): void;

    /**
     * Every user account below $baseDn (subtree), read in pages.
     *
     * @return list<AdAccount>
     */
    public function accounts(string $baseDn, string $markerAttribute): array;

    /** Sets or clears ACCOUNTDISABLE in userAccountControl and writes the marker, in one modify. */
    public function setEnabled(AdAccount $account, bool $enabled, string $markerAttribute, string $marker): void;

    /** Moves the account into $newParentDn, keeping its name. Returns the new DN. */
    public function move(string $dn, string $newParentDn): string;

    /** Creates the OU when it is missing. Returns true when it was created. */
    public function ensureOu(string $dn, string $description): bool;

    public function delete(string $dn): void;

    /**
     * The security groups below $ouDn (subtree) with their direct members. Large groups are read in ranges.
     *
     * @return list<AdGroup>
     */
    public function groups(string $ouDn): array;

    /** Creates a global security group when it is missing. Returns true when it was created. */
    public function ensureGroup(string $dn, string $sam, string $description): bool;

    /** Adds the member to the group; nothing happens when it is already a member. */
    public function addMember(string $groupDn, string $memberDn): void;

    /** Removes the member from the group; nothing happens when it is not a member. */
    public function removeMember(string $groupDn, string $memberDn): void;

    public function close(): void;
}
