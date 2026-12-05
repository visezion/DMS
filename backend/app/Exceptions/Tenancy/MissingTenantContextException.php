<?php

namespace App\Exceptions\Tenancy;

use RuntimeException;

/**
 * A tenant-scoped model was queried or created while no tenant context was resolved.
 * Multi-tenancy fails closed: this is thrown instead of returning every organisation's rows.
 */
class MissingTenantContextException extends RuntimeException
{
    public function __construct(string $model = '', ?string $detail = null)
    {
        parent::__construct(sprintf(
            'No tenant context is resolved%s. %s',
            $model !== '' ? ' for '.$model : '',
            $detail ?? 'Resolve a tenant (Tenancy::runForTenant) or run explicitly as platform (Tenancy::runAsPlatform).'
        ));
    }
}
