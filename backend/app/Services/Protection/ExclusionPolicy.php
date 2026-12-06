<?php

namespace App\Services\Protection;

/**
 * Server-side enforcement of the exclusion deny-list (contract section 3). The engine rejects the
 * same exclusions with `exclusion_denied`; checking here too means an unsafe policy can never be
 * created, versioned or assigned in the first place.
 *
 * File exclusions are denied when they are:
 *  - not absolute local paths (relative, UNC, containing "..", wildcards or invalid characters);
 *  - an alternate data stream (a colon after the drive letter) or a segment that looks like an 8.3 short name
 *    (PROGRA~1): the engine resolves short names on the device, the server cannot, so it refuses them;
 *  - a volume root;
 *  - inside (or equal to) \Windows, \Boot, \EFI, \Recovery, \System Volume Information or the DMS security/binary folders;
 *  - one of the broad roots \Program Files, \Program Files (x86), \ProgramData, \Users, a user profile root;
 *  - a boot-critical file (pagefile, hiberfil, swapfile, bootmgr) or, wherever it sits, one of Microsoft's
 *    never-exclude files (NTUSER.DAT, UsrClass.dat, BOOTSTAT.DAT, pagefile/swapfile/hiberfil).
 *
 * Registry exclusions are denied when they are:
 *  - outside HKLM / HKCU / HKU, or shallower than two key levels below the hive;
 *  - inside HKLM\SYSTEM, HKLM\SAM, HKLM\SECURITY or HKLM\BCD00000000;
 *  - an autorun / logon / image-hijack key (Run, RunOnce, RunServices, Winlogon, Image File Execution Options,
 *    Session Manager) in any hive, or anything below those keys (HKLM\SYSTEM, including its Services key, is
 *    denied as a whole).
 */
final class ExclusionPolicy
{
    /** Directory trees that may never be excluded (the path itself or anything below it). */
    private const DENIED_FILE_TREES = [
        '\\WINDOWS',
        '\\BOOT',
        '\\EFI',
        '\\RECOVERY',
        '\\SYSTEM VOLUME INFORMATION',
        '\\PROGRAMDATA\\DMS\\SECURITY',
        '\\PROGRAM FILES\\DMS',
        '\\PROGRAM FILES\\DMS AGENT',
        '\\PROGRAM FILES\\DMS FREEZE',
        '\\PROGRAM FILES (X86)\\DMS',
        '\\PROGRAM FILES (X86)\\DMS AGENT',
        '\\PROGRAM FILES (X86)\\DMS FREEZE',
    ];

    /** Broad roots that may not be excluded themselves (narrower paths below them may be). */
    private const DENIED_FILE_ROOTS = [
        '\\PROGRAM FILES',
        '\\PROGRAM FILES (X86)',
        '\\PROGRAMDATA',
        '\\USERS',
        '\\DOCUMENTS AND SETTINGS',
    ];

    private const DENIED_FILE_NAMES = [
        '\\PAGEFILE.SYS', '\\HIBERFIL.SYS', '\\SWAPFILE.SYS', '\\BOOTMGR', '\\BOOTNXT', '\\$RECYCLE.BIN',
    ];

    /**
     * Microsoft's never-exclude files (contract section 3, amendment C-3), denied wherever they sit: per-user registry
     * hives (excluding them corrupts logons), BOOTSTAT.DAT (excluding it causes stop error 0x7E) and the paging,
     * swap and hibernation files.
     */
    private const DENIED_FILE_LEAVES = [
        'NTUSER.DAT', 'USRCLASS.DAT', 'BOOTSTAT.DAT', 'PAGEFILE.SYS', 'SWAPFILE.SYS', 'HIBERFIL.SYS',
    ];

    private const ENV_EXPANSIONS = [
        '%SYSTEMROOT%' => 'C:\\WINDOWS',
        '%WINDIR%' => 'C:\\WINDOWS',
        '%SYSTEMDRIVE%' => 'C:',
        '%PROGRAMFILES%' => 'C:\\PROGRAM FILES',
        '%PROGRAMFILES(X86)%' => 'C:\\PROGRAM FILES (X86)',
        '%PROGRAMDATA%' => 'C:\\PROGRAMDATA',
        '%ALLUSERSPROFILE%' => 'C:\\PROGRAMDATA',
        '%PUBLIC%' => 'C:\\USERS\\PUBLIC',
    ];

    private const REGISTRY_HIVES = [
        'HKLM' => 'HKLM', 'HKEY_LOCAL_MACHINE' => 'HKLM',
        'HKCU' => 'HKCU', 'HKEY_CURRENT_USER' => 'HKCU',
        'HKU' => 'HKU', 'HKEY_USERS' => 'HKU',
    ];

    /** Key names that are autorun / logon / hijack points when they appear anywhere in the path. */
    private const DENIED_REGISTRY_SEGMENTS = [
        'RUN', 'RUNONCE', 'RUNONCEEX', 'RUNSERVICES', 'RUNSERVICESONCE', 'WINLOGON',
        'IMAGE FILE EXECUTION OPTIONS', 'SESSION MANAGER',
    ];

    private const DENIED_HKLM_TOP_LEVEL = ['SYSTEM', 'SAM', 'SECURITY', 'BCD00000000'];

    /**
     * @return string|null a human-readable reason when the file exclusion is denied, null when it is acceptable
     */
    public static function denyFileExclusion(string $path): ?string
    {
        $path = trim($path);
        if ($path === '') {
            return 'Exclusion path is empty.';
        }

        if (preg_match('/[\x00-\x1F<>"|*?]/', $path) === 1) {
            return 'Exclusion path contains wildcards or characters that are not valid in Windows paths.';
        }

        $normalized = self::normalizeFilePath($path);
        if ($normalized === null) {
            return 'Exclusion must be an absolute local path such as C:\\ProgramData\\Vendor\\Data.';
        }

        if (preg_match('/(^|\\\\)[. ]+(\\\\|$)/', $normalized) === 1) {
            return 'Exclusion path may not contain "." or ".." segments.';
        }

        $rest = substr($normalized, 2); // everything after the drive letter and colon
        if (str_contains($rest, ':')) {
            return 'Exclusion path may not name an alternate data stream (a colon after the drive letter).';
        }

        if ($rest === '' || $rest === '\\') {
            return 'A volume root can never be excluded from protection.';
        }

        foreach (explode('\\', ltrim($rest, '\\')) as $segment) {
            if (preg_match('/^[^~]{1,8}~[0-9]+(\.[^.]{0,3})?$/', $segment) === 1) {
                return sprintf('%s looks like an 8.3 short name, which only the device can resolve; use the long name.', $segment);
            }
        }

        $rest = rtrim($rest, '\\');

        foreach (self::DENIED_FILE_TREES as $tree) {
            if ($rest === $tree || str_starts_with($rest, $tree.'\\')) {
                return sprintf('Exclusions inside %s are not allowed because they would let system or protection files persist.', self::display($tree));
            }
        }

        foreach (self::DENIED_FILE_ROOTS as $root) {
            if ($rest === $root) {
                return sprintf('%s is too broad to exclude; exclude a specific sub-folder instead.', self::display($root));
            }
        }

        // User profile roots: \Users\<name>
        if (preg_match('/^\\\\USERS\\\\[^\\\\]+$/', $rest) === 1) {
            return 'A user profile root is too broad to exclude; exclude a specific sub-folder instead.';
        }

        foreach (self::DENIED_FILE_NAMES as $name) {
            if ($rest === $name) {
                return sprintf('%s is boot-critical and cannot be excluded.', ltrim($name, '\\'));
            }
        }

        $leaf = substr($rest, ((int) strrpos($rest, '\\')) + 1);
        if (in_array($leaf, self::DENIED_FILE_LEAVES, true)) {
            return sprintf('%s is a registry hive, boot or paging file and cannot be excluded.', $leaf);
        }

        return null;
    }

    /**
     * @return string|null reason when the registry exclusion is denied, null when acceptable
     */
    public static function denyRegistryExclusion(string $path): ?string
    {
        $path = trim($path);
        if ($path === '') {
            return 'Registry exclusion is empty.';
        }

        if (preg_match('/[\x00-\x1F*?]/', $path) === 1) {
            return 'Registry exclusion contains wildcards or control characters.';
        }

        $normalized = strtoupper(str_replace('/', '\\', $path));
        $normalized = trim((string) preg_replace('/\\\\{2,}/', '\\', $normalized), '\\');
        $segments = $normalized === '' ? [] : explode('\\', $normalized);

        $hive = self::REGISTRY_HIVES[$segments[0] ?? ''] ?? null;
        if ($hive === null) {
            return 'Registry exclusions must start with HKLM, HKCU or HKU.';
        }

        $keys = array_slice($segments, 1);
        if (in_array('..', $keys, true) || in_array('.', $keys, true)) {
            return 'Registry exclusion may not contain "." or ".." segments.';
        }

        if (count($keys) < 2) {
            return 'Registry exclusion is too broad; exclude a specific application key such as HKLM\\SOFTWARE\\Vendor.';
        }

        if ($hive === 'HKLM' && in_array($keys[0], self::DENIED_HKLM_TOP_LEVEL, true)) {
            return sprintf('Exclusions inside HKLM\\%s are not allowed.', $keys[0]);
        }

        // Control sets can be addressed directly, e.g. HKLM\SYSTEM\ControlSet001 is already covered above.
        foreach ($keys as $segment) {
            if (in_array($segment, self::DENIED_REGISTRY_SEGMENTS, true)) {
                return sprintf('Exclusions on or below the "%s" key are not allowed because they could persist autorun or service changes.', $segment);
            }
        }

        return null;
    }

    /**
     * Canonical form used for duplicate detection: upper-case, single backslashes, no trailing backslash.
     */
    public static function canonicalFileKey(string $path): string
    {
        return rtrim(self::normalizeFilePath($path) ?? strtoupper(trim($path)), '\\');
    }

    public static function canonicalRegistryKey(string $path): string
    {
        $normalized = strtoupper(str_replace('/', '\\', trim($path)));
        $normalized = trim((string) preg_replace('/\\\\{2,}/', '\\', $normalized), '\\');
        $segments = explode('\\', $normalized);
        if (isset(self::REGISTRY_HIVES[$segments[0]])) {
            $segments[0] = self::REGISTRY_HIVES[$segments[0]];
        }

        return implode('\\', $segments);
    }

    /**
     * Upper-cases, expands well-known environment variables, unifies separators and requires a drive letter.
     * Returns null for relative, UNC or otherwise non-local paths.
     */
    private static function normalizeFilePath(string $path): ?string
    {
        $path = strtoupper(trim($path));
        $path = str_replace('/', '\\', $path);

        foreach (self::ENV_EXPANSIONS as $variable => $expansion) {
            $path = str_ireplace($variable, $expansion, $path);
        }

        if (str_contains($path, '%')) {
            return null; // unresolved environment variable: cannot be evaluated safely
        }

        if (str_starts_with($path, '\\\\')) {
            return null; // UNC and device paths (\\?\, \\.\) are not local volume paths
        }

        $path = (string) preg_replace('/\\\\{2,}/', '\\', $path);

        if (preg_match('/^[A-Z]:(\\\\.*)?$/', $path) !== 1) {
            return null;
        }

        // Windows drops trailing dots and spaces from a path segment (C:\Windows. is C:\Windows), and so does the engine.
        // Segments made only of dots and spaces are left as they are for the dot-segment check.
        return (string) preg_replace('/(?<=[^\\\\. ])[. ]+(?=\\\\|$)/', '', $path);
    }

    private static function display(string $upper): string
    {
        return 'C:'.$upper;
    }
}
