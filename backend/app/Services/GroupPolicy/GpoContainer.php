<?php

namespace App\Services\GroupPolicy;

/** The domain root or an OU: where GPOs are linked, and whether it blocks inheritance from above. */
final class GpoContainer
{
    /** @param list<GpLink> $links ordered by link order (1 first) */
    public function __construct(
        public readonly string $dn,
        public readonly string $name,
        public readonly string $type, // domain | ou
        public readonly string $gpLink,
        public readonly array $links,
        public readonly bool $blocksInheritance,
        public readonly int $depth,
    ) {
    }

    public function linkFor(string $guid): ?GpLink
    {
        foreach ($this->links as $link) {
            if ($link->guid === GpoRules::normalizeGuid($guid)) {
                return $link;
            }
        }

        return null;
    }

    public function toArray(): array
    {
        return ['dn' => $this->dn, 'name' => $this->name, 'type' => $this->type, 'gplink' => $this->gpLink, 'block' => $this->blocksInheritance, 'depth' => $this->depth];
    }

    public static function fromArray(array $a): self
    {
        return new self((string) $a['dn'], (string) $a['name'], (string) $a['type'], (string) $a['gplink'], GpLinkParser::parse((string) $a['gplink']), (bool) $a['block'], (int) $a['depth']);
    }
}
