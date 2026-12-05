<?php

namespace App\Integrations\Contracts;

/**
 * Capability marker for connectors that bring identities into DMS. Core code depends on this (and the two kinds below),
 * never on a vendor. 'directory' connectors fill the directory model on a schedule; 'sso' connectors sign console
 * administrators in. A connector may be one or both.
 */
interface IdentityProvider
{
    /** @return array<int,string> any of 'directory', 'sso' */
    public function identityKinds(): array;
}
