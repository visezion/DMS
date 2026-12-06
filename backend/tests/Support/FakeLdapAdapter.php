<?php

namespace Tests\Support;

use App\Integrations\Connectors\Ldap\LdapAdapter;
use App\Integrations\Connectors\Ldap\LdapException;

/**
 * Scripted directory for tests: no network. Entries are arrays with 'dn' and lower-case attribute => list<string>.
 */
final class FakeLdapAdapter implements LdapAdapter
{
    /** @var array{users:array<int,array<string,mixed>>,groups:array<int,array<string,mixed>>,computers:array<int,array<string,mixed>>,gpos:array<int,array<string,mixed>>,ous:array<int,array<string,mixed>>} */
    public static array $entries = ['users' => [], 'groups' => [], 'computers' => [], 'gpos' => [], 'ous' => [], 'wmi' => []];
    /** Entries returned for a base-scope read of exactly that DN (lower-case key); other base reads return just the DN. */
    public static array $baseEntries = [];
    /** @var array<int,array<string,mixed>> */
    public static array $opened = [];
    /** @var array<int,array{base:string,filter:string,scope:string}> */
    public static array $searches = [];
    public static ?string $failOpen = null;

    public static function reset(): void
    {
        self::$entries = ['users' => [], 'groups' => [], 'computers' => [], 'gpos' => [], 'ous' => [], 'wmi' => []];
        self::$baseEntries = [];
        self::$opened = [];
        self::$searches = [];
        self::$failOpen = null;
    }

    /**
     * @param  array<string,mixed>  $attrs
     * @return array<string,mixed>
     */
    public static function entry(string $dn, array $attrs): array
    {
        $out = ['dn' => $dn];
        foreach ($attrs as $k => $v) {
            $out[strtolower($k)] = is_array($v) ? array_values($v) : [(string) $v];
        }

        return $out;
    }

    public function open(array $options): void
    {
        self::$opened[] = $options;
        if (self::$failOpen !== null) {
            throw new LdapException(self::$failOpen);
        }
    }

    public function search(string $baseDn, string $filter, array $attributes, string $scope = 'sub', int $limit = 0): iterable
    {
        self::$searches[] = ['base' => $baseDn, 'filter' => $filter, 'scope' => $scope];
        if ($scope === 'base') {
            yield self::$baseEntries[strtolower($baseDn)] ?? ['dn' => $baseDn];

            return;
        }
        // Group Policy filters first: "groupPolicyContainer" also contains "group".
        $key = match (true) {
            str_contains($filter, 'groupPolicyContainer') => 'gpos',
            str_contains($filter, 'msWMI-Som') => 'wmi',
            str_contains($filter, 'organizationalUnit') => 'ous',
            str_contains($filter, 'computer') => 'computers',
            str_contains($filter, 'group') => 'groups',
            default => 'users',
        };
        foreach (self::$entries[$key] as $e) {
            yield $e;
        }
    }

    public function close(): void
    {
    }
}
