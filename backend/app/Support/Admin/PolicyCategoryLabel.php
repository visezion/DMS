<?php

namespace App\Support\Admin;

/**
 * Policy categories shown as words ("Security / device control") instead of the stored path ("security/device_control").
 * The shipped categories are translated; a category an admin made up is their own text and is shown as typed.
 */
final class PolicyCategoryLabel
{
    private const SHIPPED = [
        'education/application_control', 'education/lab_lockdown', 'education/local_accounts', 'education/maintenance',
        'education/network_security', 'education/non_persistent', 'education/shared_device',
        'operations/baseline', 'operations/maintenance', 'operations/restore', 'operations/time',
        'security/antimalware', 'security/application_control', 'security/device_control', 'security/encryption',
        'security/endpoint_hardening', 'security/local_accounts', 'security/network', 'security/privacy', 'security/remote_access',
        'update/windows_update',
    ];

    public static function isShipped(?string $category): bool
    {
        return in_array((string) $category, self::SHIPPED, true);
    }

    public static function label(?string $category): string
    {
        $category = (string) $category;
        if ($category === '') {
            return '';
        }
        if ($category === 'update/windows_update') {
            return 'Update / Windows Update';
        }

        return ucfirst(str_replace(['_', '/'], [' ', ' / '], $category));
    }

    /** HTML attribute that keeps the browser translator away from a category the admin typed. */
    public static function translateAttribute(?string $category): string
    {
        return self::isShipped($category) ? '' : 'translate="no"';
    }
}
