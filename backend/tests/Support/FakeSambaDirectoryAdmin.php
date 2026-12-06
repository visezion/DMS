<?php

namespace Tests\Support;

use App\Services\GroupPolicy\Setup\SambaDirectoryAdmin;
use RuntimeException;

/** Records the automatic setup's directory changes instead of making them. */
final class FakeSambaDirectoryAdmin implements SambaDirectoryAdmin
{
    public static array $calls = [];
    public static ?string $failOpen = null;
    /** Accounts that "exist": sam => dn */
    public static array $accounts = [];
    public static int $nextRid = 1105;

    public static function reset(): void
    {
        self::$calls = [];
        self::$failOpen = null;
        self::$accounts = [];
        self::$nextRid = 1105;
        self::$users = [];
    }

    public function open(string $adminUser, #[\SensitiveParameter] string $adminPassword): void
    {
        self::$calls[] = ['open', $adminUser, strlen($adminPassword)];
        if (self::$failOpen !== null) {
            throw new RuntimeException(self::$failOpen);
        }
    }

    public function ensureOu(string $dn, string $description): bool
    {
        self::$calls[] = ['ou', $dn];

        return true;
    }

    public function ensureAccount(string $sam, string $ouDn, string $description, #[\SensitiveParameter] string $password): array
    {
        self::$calls[] = ['account', $sam, $ouDn, strlen($password)];
        $created = ! isset(self::$accounts[$sam]);
        self::$accounts[$sam] ??= 'CN='.$sam.','.$ouDn;

        return ['dn' => self::$accounts[$sam], 'sid' => 'S-1-5-21-1778993832-1908058300-2445660630-'.self::$nextRid++, 'created' => $created];
    }

    /** DNs usersIn() returns for any OU. */
    public static array $users = [];

    public function ensureGroup(string $dn, string $sam, string $description): bool
    {
        self::$calls[] = ['ensureGroup', $dn, $sam];

        return true;
    }

    public function schemaGuid(string $attribute): ?string
    {
        self::$calls[] = ['schemaGuid', $attribute];

        return strcasecmp($attribute, 'adminDescription') === 0 ? 'bf967919-0de6-11d0-a285-00aa003049e2' : null;
    }

    public function usersIn(string $ouDn): array
    {
        self::$calls[] = ['usersIn', $ouDn];

        return self::$users;
    }

    public function addToGroup(string $groupSam, string $memberDn): void
    {
        self::$calls[] = ['group', $groupSam, $memberDn];
    }

    public function accountSid(string $sam): ?string
    {
        self::$calls[] = ['sid', $sam];

        return strcasecmp($sam, 'Administrator') === 0 ? 'S-1-5-21-1778993832-1908058300-2445660630-500' : 'S-1-5-21-1778993832-1908058300-2445660630-1199';
    }

    public function deleteDmsAccount(string $sam, string $ouDn, string $descriptionPrefix): bool
    {
        self::$calls[] = ['delete', $sam, $ouDn, $descriptionPrefix];

        return false;
    }

    public function close(): void
    {
        self::$calls[] = ['close'];
    }
}
