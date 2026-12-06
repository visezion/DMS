<?php

namespace App\Services\GroupPolicy;

use Throwable;

/**
 * Which computers each GPO reaches, from the OU tree and the links DMS reads from the domain (the same precedence rules as the
 * Organisation page: links of the OU and its parents, stopping at blocked inheritance, enforced links always). Computer-side
 * settings only: user-side settings follow the OU of the user, not of the PC.
 */
class GpoScope
{
    /** @var array<string,array<string,true>>|null */
    private ?array $byGpo = null;

    private bool $failed = false;

    public function __construct(private readonly GpoDirectoryReader $reader)
    {
    }

    /**
     * Host names (upper case) of the computer accounts a GPO reaches, or null when the domain could not be read.
     *
     * @return array<string,true>|null
     */
    public function computers(string $guid): ?array
    {
        $map = $this->map();
        if ($map === null) {
            return null;
        }
        $guid = GpoRules::normalizeGuid($guid) ?? $guid;

        return $map[$guid] ?? [];
    }

    /** @return array<string,array<string,true>>|null */
    private function map(): ?array
    {
        if ($this->byGpo !== null || $this->failed) {
            return $this->byGpo;
        }
        try {
            $tree = new OuTree($this->reader->containers(), $this->reader->computerContainers());
        } catch (Throwable) {
            $this->failed = true;

            return null;
        }
        $map = [];
        $places = [];
        foreach ($tree->ordered() as $key) {
            $places[] = [$key, $tree->computers($key)];
        }
        // Computers outside every OU (CN=Computers and other containers) get what is linked to the domain itself.
        if ($tree->root() !== null) {
            $places[] = [$tree->root(), array_merge(...array_values($tree->unplaced() ?: [[]]))];
        }
        foreach ($places as [$key, $hosts]) {
            if ($hosts === []) {
                continue;
            }
            foreach ($tree->effectiveLinks($key) as $effective) {
                $guid = $effective['link']->guid !== null ? (GpoRules::normalizeGuid($effective['link']->guid) ?? $effective['link']->guid) : null;
                if ($guid === null) {
                    continue;
                }
                foreach ($hosts as $host) {
                    $map[$guid][strtoupper((string) $host)] = true;
                }
            }
        }

        return $this->byGpo = $map;
    }
}
