<?php

namespace Tests\Support;

use App\Integrations\Contracts\ConnectorContext;
use App\Services\Identity\Lifecycle\AdAccount;
use App\Services\Identity\Lifecycle\AdAccountDirectory;
use RuntimeException;

/** In-memory managed OU for the account lifecycle tests: accounts by DN, every call recorded, failures on demand. */
final class FakeAdAccountDirectory implements AdAccountDirectory
{
    /** @var array<string,AdAccount> lower-case DN => account */
    public static array $accounts = [];
    /** @var list<array<int,mixed>> */
    public static array $calls = [];
    /** @var list<string> */
    public static array $ous = [];
    /** sAMAccountNames whose writes fail */
    public static array $failFor = [];
    public static ?string $bound = null;

    public static function reset(): void
    {
        self::$accounts = [];
        self::$calls = [];
        self::$ous = [];
        self::$failFor = [];
        self::$bound = null;
    }

    public static function add(string $sam, string $parent, bool $disabled = false, ?string $marker = 'dms-pwd:20260101000000Z', ?string $guid = null): AdAccount
    {
        $guid ??= sprintf('%08x-0000-4000-8000-%012x', crc32($sam), crc32(strrev($sam)));
        $a = new AdAccount('CN='.$sam.','.$parent, $guid, 'S-1-5-21-1-2-3-'.(1000 + count(self::$accounts)), $sam, $disabled ? 514 : 512, $marker);
        self::$accounts[strtolower($a->dn)] = $a;

        return $a;
    }

    public static function find(string $sam): ?AdAccount
    {
        foreach (self::$accounts as $a) {
            if (strcasecmp($a->sam, $sam) === 0) {
                return $a;
            }
        }

        return null;
    }

    public function open(ConnectorContext $context): void
    {
        self::$bound = trim((string) ($context->config('sync_bind_dn') ?: $context->config('bind_dn')));
        self::$calls[] = ['open', self::$bound];
    }

    public function accounts(string $baseDn, string $markerAttribute): array
    {
        self::$calls[] = ['accounts', $baseDn, $markerAttribute];

        return array_values(array_filter(self::$accounts, fn (AdAccount $a) => AdAccount::within($a->dn, $baseDn) && strcasecmp($a->dn, $baseDn) !== 0));
    }

    public function setEnabled(AdAccount $account, bool $enabled, string $markerAttribute, string $marker): void
    {
        $this->failIf($account->sam);
        $current = self::$accounts[strtolower($account->dn)] ?? throw new RuntimeException('No such account '.$account->dn);
        $uac = $enabled ? ($current->uac & ~AdAccount::ACCOUNTDISABLE) : ($current->uac | AdAccount::ACCOUNTDISABLE);
        self::$accounts[strtolower($account->dn)] = new AdAccount($current->dn, $current->guid, $current->sid, $current->sam, $uac, $marker);
        self::$calls[] = [$enabled ? 'enable' : 'disable', $account->sam, $markerAttribute, $marker];
    }

    public function move(string $dn, string $newParentDn): string
    {
        $current = self::$accounts[strtolower($dn)] ?? throw new RuntimeException('No such account '.$dn);
        $this->failIf($current->sam);
        unset(self::$accounts[strtolower($dn)]);
        $moved = new AdAccount('CN='.$current->sam.','.$newParentDn, $current->guid, $current->sid, $current->sam, $current->uac, $current->marker);
        self::$accounts[strtolower($moved->dn)] = $moved;
        self::$calls[] = ['move', $current->sam, $newParentDn];

        return $moved->dn;
    }

    public function ensureOu(string $dn, string $description): bool
    {
        self::$calls[] = ['ensureOu', $dn];
        if (in_array(strtolower($dn), self::$ous, true)) {
            return false;
        }
        self::$ous[] = strtolower($dn);

        return true;
    }

    public function delete(string $dn): void
    {
        $current = self::$accounts[strtolower($dn)] ?? throw new RuntimeException('No such account '.$dn);
        $this->failIf($current->sam);
        unset(self::$accounts[strtolower($dn)]);
        self::$calls[] = ['delete', $current->sam];
    }

    public function close(): void
    {
        self::$calls[] = ['close'];
    }

    private function failIf(string $sam): void
    {
        if (in_array($sam, self::$failFor, true)) {
            throw new RuntimeException('Insufficient access rights for '.$sam);
        }
    }
}
