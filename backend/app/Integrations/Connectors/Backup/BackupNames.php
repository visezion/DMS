<?php

namespace App\Integrations\Connectors\Backup;

use InvalidArgumentException;

/** File-name rules shared by the backup targets: only names DMS itself creates are ever uploaded, listed or deleted. */
final class BackupNames
{
    public const PATTERN = '/^dms-backup-[A-Za-z0-9._-]{1,100}$/';

    public static function assert(string $name): string
    {
        if (preg_match(self::PATTERN, $name) !== 1 || str_contains($name, '..')) {
            throw new InvalidArgumentException('Not a DMS backup file name.');
        }

        return $name;
    }

    public static function is(string $name): bool
    {
        return preg_match(self::PATTERN, $name) === 1 && ! str_contains($name, '..');
    }
}
