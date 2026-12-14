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
        'agent_too_old' => 'Needs a newer DMS agent',
    ];

    private const MESSAGE = [
        'driver not installed' => 'The driver named in DMS is not installed on this PC. Choose a package that installs it, or type the exact name of a driver that is installed.',
        'printui timed out' => 'Windows did not finish adding the shared printer in time. DMS tries again at the next sync.',
    ];

    /** Built-in default connector names. A default saved while the interface was Turkish carries the Turkish text (the form is pre-filled in the page language). */
    private const DEFAULT_SERVER_NAMES = [
        'CUPS print server' => ['CUPS yazdırma sunucusu'],
        'SMB print server (Samba or Windows)' => ['SMB yazdırma sunucusu (Samba veya Windows)'],
    ];

    /** The English built-in name for a default name saved in any language, or null for a name an administrator typed. */
    private static function canonicalServerName(?string $name): ?string
    {
        foreach (self::DEFAULT_SERVER_NAMES as $english => $others) {
            if ($name === $english || in_array($name, $others, true)) {
                return $english;
            }
        }

        return null;
    }

    /** True for the built-in default connector names, which are translated; a name an administrator typed is shown as it is. */
    public static function isDefaultServerName(?string $name): bool
    {
        return self::canonicalServerName($name) !== null;
    }

    /** The name to show: a built-in default is always the English text (translated on display), so it follows the interface language. */
    public static function serverName(?string $name): string
    {
        return self::canonicalServerName($name) ?? (string) $name;
    }

    /**
     * The text of a print server choice (a dropdown option): the name in the page language plus the address, so two servers with the
     * same default name can be told apart. Meant for an element marked translate="no" (it is translated here).
     */
    public static function serverChoice(?string $name, ?string $host): string
    {
        $text = self::serverName($name);
        if (self::isDefaultServerName($name)) {
            $text = (string) app(\App\Support\UiTextLocalizer::class)->translatePlain($text, app()->getLocale())['text'];
        }
        $host = trim((string) $host);

        return $host !== '' ? $text.' ('.$host.')' : $text;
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

    /** The result of applying a profile's settings to one printer, in plain words. */
    public static function settings(?string $status): string
    {
        return [
            '' => 'No settings asked',
            'applied' => 'Applied',
            'unchanged' => 'Already as asked',
            'partial' => 'Partly applied',
            'not_supported' => 'Not supported by this printer',
            'not_installed' => 'Printer not installed yet',
            'failed' => 'Failed',
            'settings_on_server' => 'Set on the print server',
            'agent_too_old' => 'Needs a newer DMS agent',
        ][(string) $status] ?? (string) $status;
    }

    /** The result of setting the default printer on one PC, in plain words. */
    public static function defaultPrinter(?string $status): string
    {
        return [
            '' => 'Not reported yet',
            'set' => 'Set',
            'unchanged' => 'Already set',
            'removed' => 'No longer managed',
            'not_managed' => 'Not managed',
            'failed' => 'Failed',
            'agent_too_old' => 'Needs a newer DMS agent',
        ][(string) $status] ?? (string) $status;
    }

    public static function message(?string $message): ?string
    {
        if ($message === null || trim($message) === '') {
            return null;
        }

        return self::MESSAGE[trim($message)] ?? $message;
    }
}
