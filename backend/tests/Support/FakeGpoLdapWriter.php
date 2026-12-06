<?php

namespace Tests\Support;

use App\Services\GroupPolicy\GpoLdapWriter;
use RuntimeException;

/** Records LDAP compare-and-swap writes and applies them to FakeLdapAdapter's scripted entries. */
final class FakeGpoLdapWriter implements GpoLdapWriter
{
    /** @var list<array{dn:string,attribute:string,old:?string,new:?string}> */
    public static array $writes = [];
    public static ?string $fail = null;
    /** The password verifyLogin() accepts. */
    public static string $adminPassword = 'Administrator-Pass-1';
    public static int $verifications = 0;

    public static function reset(): void
    {
        self::$writes = [];
        self::$fail = null;
        self::$adminPassword = 'Administrator-Pass-1';
        self::$verifications = 0;
    }

    public function verifyLogin(#[\SensitiveParameter] string $password): void
    {
        self::$verifications++;
        if (! hash_equals(self::$adminPassword, $password)) {
            throw new RuntimeException('The domain controller refused the Group Policy admin account: Invalid credentials');
        }
    }

    public function deleteIncompleteGpo(string $dn): void
    {
        self::$writes[] = ['dn' => $dn, 'attribute' => '(delete)', 'old' => null, 'new' => null];
        FakeLdapAdapter::$entries['gpos'] = array_values(array_filter(FakeLdapAdapter::$entries['gpos'], fn ($e) => strcasecmp($e['dn'], $dn) !== 0));
    }

    public function addWmiFilter(string $dn, array $attributes): void
    {
        self::$writes[] = ['dn' => $dn, 'attribute' => '(add)', 'old' => null, 'new' => json_encode($attributes)];
        if (self::$fail !== null) {
            throw new RuntimeException(self::$fail);
        }
        FakeLdapAdapter::$entries['wmi'][] = FakeLdapAdapter::entry($dn, $attributes);
    }

    public function deleteWmiFilter(string $dn): void
    {
        self::$writes[] = ['dn' => $dn, 'attribute' => '(delete)', 'old' => null, 'new' => null];
        FakeLdapAdapter::$entries['wmi'] = array_values(array_filter(FakeLdapAdapter::$entries['wmi'], fn ($e) => strcasecmp($e['dn'], $dn) !== 0));
    }

    public function replace(string $dn, string $attribute, ?string $oldValue, ?string $newValue): void
    {
        self::$writes[] = ['dn' => $dn, 'attribute' => $attribute, 'old' => $oldValue, 'new' => $newValue];
        if (self::$fail !== null) {
            throw new RuntimeException(self::$fail);
        }
        $attr = strtolower($attribute);
        foreach (['gpos', 'ous'] as $bucket) {
            foreach (FakeLdapAdapter::$entries[$bucket] as $i => $entry) {
                if (strcasecmp($entry['dn'], $dn) === 0) {
                    FakeLdapAdapter::$entries[$bucket][$i][$attr] = $newValue === null ? [] : [$newValue];
                }
            }
        }
        if (isset(FakeLdapAdapter::$baseEntries[strtolower($dn)])) {
            FakeLdapAdapter::$baseEntries[strtolower($dn)][$attr] = $newValue === null ? [] : [$newValue];
        }
    }
}
