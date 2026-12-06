<?php

namespace App\Services\Identity\Lifecycle;

use App\Integrations\Contracts\ConnectorContext;

/**
 * Samba AD access of the account lifecycle: read the accounts of the managed OU, turn them off and on, move them into and out of
 * the quarantine OU, and delete an account DMS disabled long ago. Binds with the lifecycle account of the Samba AD connection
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

    public function close(): void;
}
