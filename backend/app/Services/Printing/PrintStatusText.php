<?php

declare(strict_types=1);

namespace App\Services\Printing;

/**
 * Plain words for the per-printer status a PC reports, and for the short codes the agent uses as a message. Messages that come
 * from Windows itself are shown as they are.
 */
final class PrintStatusText
{
    private const STATUS = [
        'installed' => 'Installed',
        'pending_logon' => 'Appears at the next sign-in',
        'refused_wpp' => 'Refused: Windows protected print mode is on',
        'conflict_existing' => 'Left alone: a printer with this name already exists',
        'failed' => 'Failed',
        'removed' => 'Removed',
    ];

    private const MESSAGE = [
        'driver not installed' => 'The driver named in DMS is not installed on this PC. Choose a package that installs it, or type the exact name of a driver that is installed.',
        'printui timed out' => 'Windows did not finish adding the shared printer in time. DMS tries again at the next sync.',
    ];

    /** True for the built-in default connector names, which are translated; a name an administrator typed is shown as it is. */
    public static function isDefaultServerName(?string $name): bool
    {
        return in_array($name, ['CUPS print server', 'SMB print server (Samba or Windows)'], true);
    }

    /** The kind of a printer in plain words. */
    public static function kind(?string $kind): string
    {
        return ['ipp' => 'IPP', 'smb' => 'Shared (SMB)', 'tcpip' => 'Direct TCP/IP'][(string) $kind] ?? (string) $kind;
    }

    public static function status(?string $status): string
    {
        if ($status === null || $status === '') {
            return 'Not reported yet';
        }

        return self::STATUS[$status] ?? $status;
    }

    public static function message(?string $message): ?string
    {
        if ($message === null || trim($message) === '') {
            return null;
        }

        return self::MESSAGE[trim($message)] ?? $message;
    }
}
