<?php

namespace App\Integrations;

/**
 * Event types an administrator can route to connectors. Add a type here and publish it with NotificationRouter::publish().
 */
final class EventCatalog
{
    public const PROTECTION_ALERT = 'protection.alert';
    public const SECURITY_EVENT = 'security.event';
    public const APPROVAL_REQUESTED = 'approval.requested';
    public const TEST = 'integration.test';

    /**
     * @return array<string,array{label:string,description:string}>
     */
    public static function all(): array
    {
        return [
            self::PROTECTION_ALERT => ['label' => 'Workstation Protection alerts', 'description' => 'Warning and critical protection events, for example boot-configuration tampering or an engine failure.'],
            self::SECURITY_EVENT => ['label' => 'Agent security events', 'description' => 'Warning and critical agent events, for example a device that stopped checking in.'],
            self::APPROVAL_REQUESTED => ['label' => 'Approval requests', 'description' => 'A new approval is waiting for someone to decide.'],
        ];
    }

    public static function isKnown(string $type): bool
    {
        return isset(self::all()[$type]);
    }
}
