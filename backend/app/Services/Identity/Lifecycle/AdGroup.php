<?php

namespace App\Services\Identity\Lifecycle;

/** A security group read from OU=DMS Groups, with the DNs of its direct members (lower case). */
final class AdGroup
{
    /**
     * @param  list<string>  $members  lower-case member DNs
     */
    public function __construct(
        public readonly string $dn,
        public readonly string $guid,
        public readonly string $sam,
        public readonly array $members,
    ) {
    }

    public function has(string $memberDn): bool
    {
        return in_array(strtolower($memberDn), $this->members, true);
    }
}
