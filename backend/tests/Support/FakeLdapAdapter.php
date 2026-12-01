<?php

namespace Tests\Support;

use App\Integrations\Connectors\Ldap\LdapAdapter;
use App\Integrations\Connectors\Ldap\LdapException;

/**
 * Scripted directory for tests: no network. Entries are arrays with 'dn' and lower-case attribute => list<string>.
 */
final class FakeLdapAdapter implements LdapAdapter
{
    /** @var array{users:array<int,array<string,mixed>>,groups:array<int,array<string,mixed>>,computers:array<int,array<string,mixed>>} */
    public static array $entries = ['users' => [], 'groups' => [], 'computers' => []];
    /** @var array<int,array<string,mixed>> */
    public static array $opened = [];
    /** @var array<int,array{base:string,filter:string,scope:string}> */
    public static array $searches = [];
    public static ?string $failOpen = null;

    public static function reset(): void
    {
        self::$entries = ['users' => [], 'groups' => [], 'computers' => []];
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
            yield ['dn' => $baseDn];

            return;
        }
        $key = str_contains($filter, 'computer') ? 'computers' : (str_contains($filter, 'group') ? 'groups' : 'users');
        foreach (self::$entries[$key] as $e) {
            yield $e;
        }
    }

    public function close(): void
    {
    }
}
