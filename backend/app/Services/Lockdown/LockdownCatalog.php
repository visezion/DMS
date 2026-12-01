<?php

namespace App\Services\Lockdown;

/**
 * Policy catalog presets for lockdown. Used by the Policies catalog (AdminConsoleController::policyCatalog) and by the
 * Lockdown pages, so both create exactly the same rules.
 */
final class LockdownCatalog
{
    public const KEY_AUDIT = 'app_control_audit';
    public const KEY_ENFORCE = 'app_control_enforce';
    public const KEY_USB_BLOCK = 'usb_storage_block';
    public const KEY_USB_READONLY = 'usb_storage_read_only';

    /**
     * @return list<array<string,mixed>>
     */
    public static function presets(): array
    {
        $baseConfig = [
            'source' => 'template',
            'base_template' => 'allow_microsoft',
            'include_default_deny' => true,
            'min_audit_hours' => LockdownConfig::DEFAULT_MIN_AUDIT_HOURS,
            'advanced_boot_menu' => true,
            'revision' => 1,
        ];

        return [
            [
                'key' => self::KEY_ENFORCE,
                'label' => 'App Control — enforce (after audit)',
                'name' => 'App Control — enforce (after audit)',
                'slug' => 'lockdown-app-control-enforce',
                'category' => 'security/application_control',
                'rule_type' => 'app_control',
                'rule_json' => ['mode' => 'enforce'] + $baseConfig,
                'description' => 'Blocks programs that are not Windows, not signed by Microsoft and not approved. Needs a recorded approval by a second person and a finished audit; create it from Application control > Policies, not from here.',
                'applies_to' => 'both',
                'requires_approval' => true,
                'remove_mode' => 'json',
                'remove_rules' => [],
                'source' => 'default',
            ],
            [
                'key' => self::KEY_AUDIT,
                'label' => 'App Control — audit (recommended start)',
                'name' => 'App Control — audit (recommended start)',
                'slug' => 'lockdown-app-control-audit',
                'category' => 'security/application_control',
                'rule_type' => 'app_control',
                'rule_json' => ['mode' => 'audit'] + $baseConfig,
                'description' => 'Learns which programs the PCs really run and blocks nothing. Start here, review the list, approve the apps you need, then enforce.',
                'applies_to' => 'both',
                'remove_mode' => 'json',
                'remove_rules' => [],
                'source' => 'default',
            ],
            [
                'key' => self::KEY_USB_BLOCK,
                'label' => 'Block USB storage',
                'name' => 'Block USB storage (device control)',
                'slug' => 'lockdown-usb-storage-block',
                'category' => 'security/device_control',
                'rule_type' => 'device_control',
                'rule_json' => ['removable_storage' => ['removable_disks' => 'deny', 'wpd' => 'deny']],
                'description' => 'USB sticks and disks cannot be read or written. Keyboards, mice and other USB devices keep working.',
                'applies_to' => 'both',
                'remove_mode' => 'json',
                'remove_rules' => [['type' => 'device_control', 'config' => ['removable_storage' => ['removable_disks' => 'allow', 'wpd' => 'allow']], 'enforce' => true]],
                'source' => 'default',
            ],
            [
                'key' => self::KEY_USB_READONLY,
                'label' => 'Read-only USB storage',
                'name' => 'Read-only USB storage (device control)',
                'slug' => 'lockdown-usb-storage-read-only',
                'category' => 'security/device_control',
                'rule_type' => 'device_control',
                'rule_json' => ['removable_storage' => ['removable_disks' => 'read_only', 'wpd' => 'read_only']],
                'description' => 'Students can open files from a USB stick but cannot copy files onto it.',
                'applies_to' => 'both',
                'remove_mode' => 'json',
                'remove_rules' => [['type' => 'device_control', 'config' => ['removable_storage' => ['removable_disks' => 'allow', 'wpd' => 'allow']], 'enforce' => true]],
                'source' => 'default',
            ],
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function find(string $key): ?array
    {
        foreach (self::presets() as $preset) {
            if ($preset['key'] === $key) {
                return $preset;
            }
        }

        return null;
    }
}
