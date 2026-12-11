<?php

namespace App\Services\Packages;

/**
 * Explains a failed winget install or uninstall (job types install_package / uninstall_package) from its exit code.
 *
 * winget prints its reason only to standard output, in the PC's language, and leaves the result's `error` empty, so the job
 * page said "No explicit error message was captured". Its exit codes are the APPINSTALLER_CLI_ERROR_* HRESULTs 0x8A15xxxx.
 * Some of them never resolve by retrying a few minutes later: those runs are not retried automatically (field report:
 * Google.Chrome failed four times in ten minutes with 0x8A150011, installer hash mismatch).
 */
final class WingetFailure
{
    /** APPINSTALLER_CLI_ERROR_INSTALLER_HASH_MISMATCH */
    public const HASH_MISMATCH = -1978335215; // 0x8A150011

    /** APPINSTALLER_CLI_ERROR_NO_APPLICATIONS_FOUND */
    public const NO_PACKAGE_FOUND = -1978335212; // 0x8A150014

    private const RANGE_LOW = -1978335232; // 0x8A150000

    private const RANGE_HIGH = -1978269697; // 0x8A15FFFF

    private const JOB_TYPES = ['install_package', 'uninstall_package'];

    /**
     * @param  array<string, mixed>|null  $result
     * @return array{message: string, permanent: bool}|null null when the job is not a winget job or the code is not winget's
     */
    public static function describe(?string $jobType, mixed $exitCode, ?array $result): ?array
    {
        if (! in_array($jobType, self::JOB_TYPES, true) || ! is_numeric($exitCode)) {
            return null;
        }
        $code = (int) $exitCode;
        if ($code < self::RANGE_LOW || $code > self::RANGE_HIGH) {
            return null;
        }
        if (is_array($result) && array_key_exists('winget_path', $result) && ($result['winget_path'] === null || $result['winget_path'] === '')) {
            return null; // the agent ran an MSI or EXE, not winget
        }
        $hex = '0x'.strtoupper(str_pad(dechex($code & 0xFFFFFFFF), 8, '0', STR_PAD_LEFT));

        return match ($code) {
            self::HASH_MISMATCH => [
                'message' => 'winget refused the download: the installer does not match the SHA-256 in the winget catalog ('.$hex.'). The publisher replaced the file behind the same link before the catalog was updated. Retrying now does not help (not retried automatically); it usually works again within a day or two. To install at once, add the publisher\'s installer to Software packages as an MSI or EXE package: DMS checks and signs it.',
                'permanent' => true,
            ],
            self::NO_PACKAGE_FOUND => [
                'message' => 'winget found no package with this id ('.$hex.'). Check the winget id of the package (not retried automatically).',
                'permanent' => true,
            ],
            default => [
                'message' => 'winget failed with '.$hex.'. The output below shows its reason.',
                'permanent' => false,
            ],
        };
    }
}
