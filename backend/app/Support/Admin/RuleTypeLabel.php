<?php

namespace App\Support\Admin;

/**
 * Policy rule types, "applies to" scopes and remove modes shown as words ("Network adapter", "Both", "Automatic") instead of the
 * raw keys the agent contract uses ("network_adapter", "both", "auto"). The English words are keys of the Turkish runtime dictionary.
 */
final class RuleTypeLabel
{
    private const TYPES = [
        'registry' => 'Registry',
        'firewall' => 'Firewall',
        'remote_desktop' => 'Remote Desktop',
        'dns' => 'DNS',
        'network_adapter' => 'Network adapter',
        'time' => 'Time',
        'bitlocker' => 'BitLocker',
        'local_group' => 'Local group',
        'windows_update' => 'Windows Update',
        'scheduled_task' => 'Scheduled task',
        'command' => 'Command',
        'baseline_profile' => 'Baseline profile',
        'reboot_restore_mode' => 'Reboot restore mode',
        'uwf' => 'Write filter (UWF)',
    ];

    public static function label(?string $type): string
    {
        $type = (string) $type;
        if ($type === '') {
            return '';
        }

        return self::TYPES[strtolower($type)] ?? ucfirst(str_replace('_', ' ', $type));
    }

    public static function appliesToLabel(?string $scope): string
    {
        return match (strtolower((string) $scope)) {
            'device' => 'Device',
            'group' => 'Group',
            'both', '' => 'Both',
            default => ucfirst((string) $scope),
        };
    }

    public static function removeModeLabel(?string $mode): string
    {
        return match (strtolower((string) $mode)) {
            'auto' => 'Automatic',
            'json' => 'JSON rule',
            'command' => 'Command',
            default => ucfirst((string) $mode),
        };
    }
}
