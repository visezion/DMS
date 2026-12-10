<?php

namespace App\Services\Printing;

/**
 * Refuses registry writes that would weaken Windows Point and Print or the print spooler RPC protection.
 *
 * Why: since the PrintNightmare fixes (CVE-2021-34527 and related, Microsoft KB5005010) and the spooler RPC hardening
 * (CVE-2021-1678), a few registry values decide whether a normal user can make a PC load a driver from a print server
 * without an administrator, and whether the spooler talks over an unauthenticated or unencrypted channel. The Windows
 * defaults are secure, so DMS never writes the insecure values, whatever the source (policy rule, Group Policy entry,
 * baseline, catalog entry). Removing a value is always allowed: it returns the PC to the secure default.
 *
 * Refused:
 *  - Printers\PointAndPrint: NoWarningNoElevationOnInstall other than 0, UpdatePromptSettings other than 0,
 *    RestrictDriverInstallationToAdministrators equal to 0.
 *  - Printers\RPC: RpcUseNamedPipeProtocol other than 0.
 *  - Control\Print: RpcAuthnLevelPrivacyEnabled equal to 0.
 *
 * DMS never offers the named-pipe workaround (RpcUseNamedPipeProtocol, RpcAuthnLevelPrivacyEnabled=0) that some guides
 * suggest for old print servers. The answer for such servers is IPP or a server update, not a weaker PC.
 */
final class PointAndPrintGuard
{
    private const POINT_AND_PRINT = 'SOFTWARE\\POLICIES\\MICROSOFT\\WINDOWS NT\\PRINTERS\\POINTANDPRINT';
    private const RPC = 'SOFTWARE\\POLICIES\\MICROSOFT\\WINDOWS NT\\PRINTERS\\RPC';
    private const PRINT_CONTROL = 'SYSTEM\\CURRENTCONTROLSET\\CONTROL\\PRINT';

    /** key => value name => 'nonzero' (any value but 0 is refused) or 'zero' (0 is refused). */
    private const RULES = [
        self::POINT_AND_PRINT => [
            'NOWARNINGNOELEVATIONONINSTALL' => 'nonzero',
            'UPDATEPROMPTSETTINGS' => 'nonzero',
            'RESTRICTDRIVERINSTALLATIONTOADMINISTRATORS' => 'zero',
        ],
        self::RPC => ['RPCUSENAMEDPIPEPROTOCOL' => 'nonzero'],
        self::PRINT_CONTROL => ['RPCAUTHNLEVELPRIVACYENABLED' => 'zero'],
    ];

    /**
     * A human-readable refusal, or null when the write is fine.
     *
     * @param  string  $hivePath  Key path with a machine hive prefix (HKLM, HKEY_LOCAL_MACHINE, HKLM:, Registry::...) or relative to HKLM
     * @param  string|null  $ensure  'absent' (or delete/remove) means the value is removed, which is always allowed
     */
    public static function violation(string $hivePath, string $valueName, mixed $data, ?string $ensure = null): ?string
    {
        if (in_array(strtolower(trim((string) $ensure)), ['absent', 'delete', 'remove', 'removed'], true)) {
            return null;
        }
        $key = self::normaliseKey($hivePath);
        if ($key === null) {
            return null; // a user hive or a path with no machine hive: not a printing value
        }
        $mode = self::RULES[$key][strtoupper(trim($valueName))] ?? null;
        if ($mode === null) {
            return null;
        }
        $label = trim($valueName);
        $number = self::number($data);
        if ($number === null) {
            return '"'.$label.'" is a Point and Print security setting and takes a number. DMS does not write it otherwise.';
        }
        if ($mode === 'nonzero' && $number !== 0) {
            return '"'.$label.'" must stay 0: any other value weakens Point and Print and allows driver installation without an administrator. DMS does not write it.';
        }
        if ($mode === 'zero' && $number === 0) {
            return '"'.$label.'" must not be 0: that weakens print spooler security and lets standard users install print drivers. DMS does not write it (PrintNightmare, KB5005010).';
        }

        return null;
    }

    /** Upper-case key path without hive prefix, or null when the path is not under HKLM. */
    private static function normaliseKey(string $path): ?string
    {
        $path = strtoupper(trim(str_replace('/', '\\', $path)));
        $path = (string) preg_replace('/^(MICROSOFT\.POWERSHELL\.CORE\\\\)?REGISTRY::/', '', $path);
        $path = ltrim($path, '\\');
        if (preg_match('/^(HKEY_LOCAL_MACHINE|HKLM):?(\\\\|$)/', $path, $m) === 1) {
            $path = substr($path, strlen($m[0]));
        } elseif (preg_match('/^(HKEY_|HKCU|HKCR|HKU|HKCC)/', $path) === 1) {
            return null;
        }
        $path = trim((string) preg_replace('/\\\\+/', '\\', $path), '\\ ');
        $path = (string) preg_replace('/^SOFTWARE\\\\WOW6432NODE(?=\\\\|$)/', 'SOFTWARE', $path);
        $path = (string) preg_replace('/^SYSTEM\\\\(CONTROLSET\d+|CURRENTCONTROLSET)(?=\\\\|$)/', 'SYSTEM\\CURRENTCONTROLSET', $path);

        return $path;
    }

    private static function number(mixed $data): ?int
    {
        if (is_bool($data)) {
            return $data ? 1 : 0;
        }
        if (is_int($data)) {
            return $data;
        }
        if (is_float($data) && is_finite($data) && floor($data) === $data) {
            return (int) $data;
        }
        if (! is_string($data)) {
            return null;
        }
        $s = trim($data);
        if (preg_match('/^0x([0-9a-f]{1,16})$/i', $s, $m) === 1) {
            return (int) hexdec($m[1]);
        }
        if (preg_match('/^[+-]?\d{1,18}$/', $s) === 1) {
            return (int) $s;
        }

        return null;
    }
}
