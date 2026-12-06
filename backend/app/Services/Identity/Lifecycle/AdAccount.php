<?php

namespace App\Services\Identity\Lifecycle;

/** A user account read from the managed OU of Samba AD. Holds no password material. */
final class AdAccount
{
    public const ACCOUNTDISABLE = 0x2;

    public function __construct(
        public readonly string $dn,
        public readonly string $guid,
        public readonly string $sid,
        public readonly string $sam,
        public readonly int $uac,
        public readonly ?string $marker,
        public readonly ?string $description = null,
    ) {
    }

    public function disabled(): bool
    {
        return ($this->uac & self::ACCOUNTDISABLE) !== 0;
    }

    /** DMS disabled it (the lifecycle writes dms-off:<time> into the marker when it does). */
    public function disabledByDms(): bool
    {
        return $this->disabled() && str_starts_with((string) $this->marker, AdAccountLifecycleService::MARKER_OFF);
    }

    /** DMS has aligned its password at least once, so DMS manages it. */
    public function alignedByDms(): bool
    {
        return str_starts_with((string) $this->marker, 'dms-');
    }

    /** The DN of the container the account sits in. */
    public function parentDn(): string
    {
        return self::parentOf($this->dn);
    }

    public static function parentOf(string $dn): string
    {
        return preg_match('/^(?:\\\\.|[^,])+,(.+)$/s', $dn, $m) === 1 ? $m[1] : '';
    }

    /** True when $dn is $container or sits anywhere below it (DN comparison without case). */
    public static function within(string $dn, string $container): bool
    {
        $dn = strtolower(trim($dn));
        $container = strtolower(trim($container));

        return $container !== '' && ($dn === $container || str_ends_with($dn, ','.$container));
    }
}
