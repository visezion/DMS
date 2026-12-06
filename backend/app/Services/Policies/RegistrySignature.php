<?php

namespace App\Services\Policies;

use App\Services\GroupPolicy\GpoRegistryEntry;

/**
 * One way to name a registry value across DMS policies and Group Policy, so the two can be compared: hive (HKLM/HKCU), key and
 * value name, upper-case, single backslashes. "full" includes the hive; "loose" leaves it out (DMS writes some per-user settings
 * under HKLM, which is the same setting in spirit).
 */
final class RegistrySignature
{
    private const HIVES = [
        'HKEY_LOCAL_MACHINE' => 'HKLM', 'HKLM' => 'HKLM', 'REGISTRY::HKEY_LOCAL_MACHINE' => 'HKLM',
        'HKEY_CURRENT_USER' => 'HKCU', 'HKCU' => 'HKCU', 'REGISTRY::HKEY_CURRENT_USER' => 'HKCU',
    ];

    /** @return array{hive:string,key:string,name:string,full:string,loose:string}|null */
    public static function normalize(string $path, string $name): ?array
    {
        $path = strtoupper(trim((string) preg_replace('/\\\\+/', '\\', str_replace('/', '\\', $path)), '\\ '));
        $name = strtoupper(trim($name));
        if ($path === '' || $name === '') {
            return null;
        }
        $parts = explode('\\', $path, 2);
        $hive = self::HIVES[rtrim($parts[0], ':')] ?? null;
        if ($hive === null || ! isset($parts[1]) || $parts[1] === '') {
            return null;
        }

        return ['hive' => $hive, 'key' => $parts[1], 'name' => $name, 'full' => $hive.'\\'.$parts[1].'|'.$name, 'loose' => $parts[1].'|'.$name];
    }

    /** @return array{hive:string,key:string,name:string,full:string,loose:string}|null */
    public static function fromGpo(GpoRegistryEntry $entry): ?array
    {
        return self::normalize($entry->hive().'\\'.$entry->keyname, $entry->valuename);
    }
}
