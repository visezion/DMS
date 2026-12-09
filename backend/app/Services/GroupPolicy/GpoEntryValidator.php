<?php

namespace App\Services\GroupPolicy;

use App\Services\Printing\PointAndPrintGuard;
use InvalidArgumentException;

/**
 * Checks a registry setting before it is written to a GPO. Keys are relative to the hive (a leading HKLM\ or HKCU\ is accepted
 * and sets the class); only text, expandable text and numbers are written; everything else is shown read-only.
 */
final class GpoEntryValidator
{
    private const POLICY_BRANCHES = ['software\\policies\\', 'software\\microsoft\\windows\\currentversion\\policies\\'];

    /** A clean entry, or InvalidArgumentException with a message for the admin. */
    public static function validate(array $input): GpoRegistryEntry
    {
        $class = strtoupper(trim((string) ($input['class'] ?? '')));
        $keyname = str_replace('/', '\\', trim((string) ($input['keyname'] ?? '')));
        foreach (['HKEY_LOCAL_MACHINE\\' => 'MACHINE', 'HKLM\\' => 'MACHINE', 'HKLM:\\' => 'MACHINE', 'HKEY_CURRENT_USER\\' => 'USER', 'HKCU\\' => 'USER', 'HKCU:\\' => 'USER'] as $prefix => $hiveClass) {
            if (stripos($keyname, $prefix) === 0) {
                $keyname = substr($keyname, strlen($prefix));
                $class = $class === '' ? $hiveClass : $class;
                if ($class !== $hiveClass) {
                    throw new InvalidArgumentException('The key starts with '.rtrim($prefix, '\\').' but the setting is marked '.($class === 'USER' ? 'User' : 'Computer').'.');
                }
            }
        }
        $keyname = trim((string) preg_replace('/\\\\+/', '\\', $keyname), '\\');
        if (! in_array($class, ['MACHINE', 'USER'], true)) {
            throw new InvalidArgumentException('Choose Computer (MACHINE) or User (USER).');
        }
        if ($keyname === '' || strlen($keyname) > 512 || preg_match('/^HKEY_|^HK[A-Z]{2}:?\\\\/i', $keyname) === 1) {
            throw new InvalidArgumentException('Give the registry key relative to the hive, for example Software\\Policies\\Microsoft\\Windows\\System.');
        }
        foreach (explode('\\', $keyname) as $segment) {
            if ($segment === '' || strlen($segment) > 255 || preg_match('/[\x00-\x1F\x7F]/', $segment) === 1) {
                throw new InvalidArgumentException('The registry key has an empty or invalid part.');
            }
        }
        $valuename = trim((string) ($input['valuename'] ?? ''));
        if ($valuename === '' || strlen($valuename) > 255 || preg_match('/[\x00-\x1F\x7F]/', $valuename) === 1) {
            throw new InvalidArgumentException('Give the value name (up to 255 characters).');
        }
        if (str_starts_with($valuename, '**')) {
            throw new InvalidArgumentException('Value names starting with ** are Group Policy markers and cannot be written from DMS.');
        }
        $type = strtoupper(trim((string) ($input['type'] ?? '')));
        $data = $input['data'] ?? null;
        switch ($type) {
            case 'REG_DWORD':
            case 'REG_QWORD':
                if (is_string($data) && preg_match('/^\d+$/', trim($data)) === 1) {
                    $data = trim($data);
                }
                $max = $type === 'REG_DWORD' ? 4294967295 : PHP_INT_MAX;
                if (! (is_int($data) || (is_string($data) && preg_match('/^\d{1,19}$/', $data) === 1)) || (float) $data > $max) {
                    throw new InvalidArgumentException($type === 'REG_DWORD' ? 'A DWORD value is a whole number from 0 to 4294967295.' : 'A QWORD value is a whole non-negative number.');
                }
                $data = (int) $data;
                break;
            case 'REG_SZ':
            case 'REG_EXPAND_SZ':
                $data = (string) $data;
                if (strlen($data) > 2048 || str_contains($data, "\0")) {
                    throw new InvalidArgumentException('Text values are up to 2048 characters.');
                }
                break;
            default:
                throw new InvalidArgumentException('DMS writes text (REG_SZ, REG_EXPAND_SZ) and numbers (REG_DWORD, REG_QWORD).');
        }

        if ($class === 'MACHINE' && ($refusal = PointAndPrintGuard::violation('HKLM\\'.$keyname, $valuename, $data)) !== null) {
            throw new InvalidArgumentException($refusal);
        }

        return new GpoRegistryEntry($class, $keyname, $valuename, $type, $data);
    }

    /** Settings outside the Policies branches stay on PCs after the GPO is removed ("tattooing"). */
    public static function tattoos(GpoRegistryEntry $entry): bool
    {
        $key = strtolower($entry->keyname).'\\';
        foreach (self::POLICY_BRANCHES as $branch) {
            if (str_starts_with($key, $branch)) {
                return false;
            }
        }

        return true;
    }
}
