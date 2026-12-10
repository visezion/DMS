<?php

namespace App\Support\Admin;

/**
 * Job types shown as words ("Install package") instead of their raw keys ("install_package"). The English words are the
 * keys of the Turkish runtime translation, so both languages read naturally.
 */
final class JobTypeLabel
{
    private const LABELS = [
        'install_package' => 'Install package',
        'uninstall_package' => 'Uninstall package',
        'install_msi' => 'Install MSI',
        'uninstall_msi' => 'Uninstall MSI',
        'install_exe' => 'Install EXE',
        'uninstall_exe' => 'Uninstall EXE',
        'install_custom' => 'Install custom package',
        'install_archive' => 'Install archive',
        'uninstall_archive' => 'Uninstall archive',
        'apply_policy' => 'Apply policy',
        'run_command' => 'Run command',
        'create_snapshot' => 'Create snapshot',
        'restore_snapshot' => 'Restore snapshot',
        'update_agent' => 'Update agent',
        'uninstall_agent' => 'Uninstall agent',
        'reconcile_software_inventory' => 'Reconcile software inventory',
    ];

    public static function label(?string $type): string
    {
        $type = (string) $type;
        if ($type === '') {
            return '';
        }

        return self::LABELS[$type] ?? ucfirst(str_replace(['_', '.'], ' ', $type));
    }

    /** A job status as a word: "non_compliant" reads "Not compliant". Plain statuses (pending, running ...) stay as they are. */
    public static function statusLabel(?string $status): string
    {
        return match ((string) $status) {
            'non_compliant' => 'Not compliant',
            'awaiting_approval' => 'Awaiting approval',
            default => (string) $status,
        };
    }
}
