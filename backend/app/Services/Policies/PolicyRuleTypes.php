<?php

namespace App\Services\Policies;

/** The rule types a policy version can be published or edited with on the Policies page (one list for the form and its validation). */
final class PolicyRuleTypes
{
    public const FORM_TYPES = [
        'firewall',
        'remote_desktop',
        'dns',
        'network_adapter',
        'time',
        'registry',
        'bitlocker',
        'local_group',
        'windows_update',
        'scheduled_task',
        'command',
        'baseline_profile',
        'reboot_restore_mode',
        'uwf',
        'workstation_protection',
        'app_control',
        'device_control',
    ];

    public static function validationRule(): string
    {
        return 'in:'.implode(',', self::FORM_TYPES);
    }
}
