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
        'codesign_trust' => 'Trust DMS code signing',
    ];

    public static function label(?string $type): string
    {
        $type = (string) $type;
        if ($type === '') {
            return '';
        }

        return self::LABELS[$type] ?? ucfirst(str_replace(['_', '.'], ' ', $type));
    }

    private const STATUS_WORDS = [
        'pending' => 'Pending',
        'queued' => 'Queued',
        'acked' => 'Received',
        'running' => 'Running',
        'completed' => 'Completed',
        'success' => 'Succeeded',
        'succeeded' => 'Succeeded',
        'failed' => 'Failed',
        'error' => 'Error',
        'cancelled' => 'Canceled',
        'canceled' => 'Canceled',
        'expired' => 'Expired',
        'non_compliant' => 'Not compliant',
        'awaiting_approval' => 'Awaiting approval',
        'online' => 'Online',
        'offline' => 'Offline',
        'quarantined' => 'Quarantined',
        'unknown' => 'Unknown',
    ];

    /** A job (or run, or device) status as a capitalised word: "non_compliant" reads "Not compliant", "acked" reads "Received". */
    public static function statusLabel(?string $status): string
    {
        $status = (string) $status;
        if ($status === '') {
            return '';
        }

        return self::STATUS_WORDS[strtolower($status)] ?? ucfirst(str_replace('_', ' ', $status));
    }

    /** The kind of target of a job as a word ("device" reads "Device"). */
    public static function targetTypeLabel(?string $type): string
    {
        return match (strtolower((string) $type)) {
            'device' => 'Device',
            'group' => 'Group',
            '' => '',
            default => ucfirst(str_replace('_', ' ', (string) $type)),
        };
    }
}
