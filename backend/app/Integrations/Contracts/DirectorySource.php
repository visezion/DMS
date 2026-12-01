<?php

namespace App\Integrations\Contracts;

use App\Services\Identity\Sync\DirectorySnapshot;

/**
 * An identity provider that can list its objects. The snapshot is normalised (see DirectorySnapshot); the sync service
 * owns all writes into the DMS directory model, so a connector never touches the database.
 */
interface DirectorySource extends IdentityProvider
{
    public function snapshot(ConnectorContext $context): DirectorySnapshot;
}
