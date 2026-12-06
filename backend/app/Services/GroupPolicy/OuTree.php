<?php

namespace App\Services\GroupPolicy;

/**
 * The domain and its OUs as a tree, with the computer accounts in each one, for the Organisation page. Also works out which GPOs
 * reach an OU and in which precedence (as Group Policy Management shows it): enforced links first, from the domain down, then the
 * normal links from the OU itself up to the domain (or up to the first OU that blocks inheritance); within one container link
 * order 1 first. Precedence 1 wins when two GPOs set the same thing. Turned-off links are left out.
 */
final class OuTree
{
    /** @var array<string,array{container:GpoContainer,parent:?string,children:list<string>,computers:list<string>,total:int}> */
    private array $nodes = [];

    /** @var array<string,list<string>> computers outside every OU (the default Computers container and other CN= containers) */
    private array $unplaced = [];

    private string $root = '';

    /**
     * @param  list<GpoContainer>  $containers  parents before children (GpoDirectoryReader::containers)
     * @param  array<string,string>  $computers  host name => DN of the container it sits in
     */
    public function __construct(array $containers, array $computers)
    {
        foreach ($containers as $container) {
            $key = self::key($container->dn);
            $parent = $container->type === 'domain' ? null : self::key(self::parentDn($container->dn));
            if ($container->type === 'domain') {
                $this->root = $key;
            }
            $this->nodes[$key] = ['container' => $container, 'parent' => $parent, 'children' => [], 'computers' => [], 'total' => 0];
        }
        foreach ($this->nodes as $key => $node) {
            if ($node['parent'] !== null) {
                // An OU whose parent is not an OU (it sits in a CN= container) hangs under the domain.
                $parent = isset($this->nodes[$node['parent']]) ? $node['parent'] : $this->root;
                $this->nodes[$key]['parent'] = $parent;
                if (isset($this->nodes[$parent])) {
                    $this->nodes[$parent]['children'][] = $key;
                }
            }
        }
        ksort($computers);
        foreach ($computers as $host => $where) {
            $key = self::key($where);
            if (isset($this->nodes[$key]) && $key !== $this->root) {
                $this->nodes[$key]['computers'][] = $host;
                for ($k = $key; $k !== null; $k = $this->nodes[$k]['parent']) {
                    $this->nodes[$k]['total']++;
                }
            } else {
                $this->unplaced[$where][] = $host;
            }
        }
        foreach ($this->nodes as $key => $node) {
            usort($this->nodes[$key]['children'], fn ($a, $b) => strnatcasecmp($this->nodes[$a]['container']->name, $this->nodes[$b]['container']->name));
        }
    }

    public static function key(string $dn): string
    {
        return strtolower(GpoRules::squash($dn));
    }

    public static function parentDn(string $dn): string
    {
        $parts = preg_split('/(?<!\\\\),/', GpoRules::squash($dn), 2) ?: [];

        return $parts[1] ?? '';
    }

    public function root(): ?string
    {
        return $this->root !== '' ? $this->root : null;
    }

    public function has(string $key): bool
    {
        return isset($this->nodes[$key]);
    }

    public function container(string $key): GpoContainer
    {
        return $this->nodes[$key]['container'];
    }

    /** @return list<string> */
    public function children(string $key): array
    {
        return $this->nodes[$key]['children'] ?? [];
    }

    /** @return list<string> host names directly in this OU */
    public function computers(string $key): array
    {
        return $this->nodes[$key]['computers'] ?? [];
    }

    /** Computers in this OU and every OU below it. */
    public function total(string $key): int
    {
        return $this->nodes[$key]['total'] ?? 0;
    }

    /** @return array<string,list<string>> container DN => host names, for computers that are in no OU */
    public function unplaced(): array
    {
        return $this->unplaced;
    }

    /** True when $key is $ancestor or lies below it. */
    public function within(string $key, string $ancestor): bool
    {
        for ($k = $key; $k !== null; $k = $this->nodes[$k]['parent'] ?? null) {
            if ($k === $ancestor) {
                return true;
            }
        }

        return false;
    }

    /** @return list<GpoContainer> from the domain down to this container */
    public function path(string $key): array
    {
        $out = [];
        for ($k = $key; $k !== null && isset($this->nodes[$k]); $k = $this->nodes[$k]['parent']) {
            array_unshift($out, $this->nodes[$k]['container']);
        }

        return $out;
    }

    /** Every node key in tree order (parents first, children by name). @return list<string> */
    public function ordered(): array
    {
        $out = [];
        $walk = function (string $key) use (&$walk, &$out) {
            $out[] = $key;
            foreach ($this->children($key) as $child) {
                $walk($child);
            }
        };
        if ($this->root !== '' && isset($this->nodes[$this->root])) {
            $walk($this->root);
        }

        return $out;
    }

    /**
     * The GPO links that reach computers in this container, precedence 1 (wins) first.
     *
     * @return list<array{link:GpLink,container:GpoContainer,inherited:bool}>
     */
    public function effectiveLinks(string $key): array
    {
        $path = $this->path($key);
        $enforced = [];
        foreach ($path as $container) {
            foreach ($container->links as $link) {
                if (! $link->disabled() && $link->enforced()) {
                    $enforced[] = ['link' => $link, 'container' => $container, 'inherited' => self::key($container->dn) !== $key];
                }
            }
        }
        $normal = [];
        foreach (array_reverse($path) as $container) {
            foreach ($container->links as $link) {
                if (! $link->disabled() && ! $link->enforced()) {
                    $normal[] = ['link' => $link, 'container' => $container, 'inherited' => self::key($container->dn) !== $key];
                }
            }
            if ($container->blocksInheritance) {
                break;
            }
        }

        return array_merge($enforced, $normal);
    }
}
