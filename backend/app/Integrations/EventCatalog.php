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
    public const PATCH_FAILED = 'patch.failed';
    public const REMOTE_SESSION_STARTED = 'remote.session_started';
    public const AUTOMATION_NOTICE = 'automation.notice';
    public const TICKET_CREATED = 'ticket.created';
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
            self::REMOTE_SESSION_STARTED => ['label' => 'Remote support sessions', 'description' => 'A technician opened a remote support session on a computer (who, which computer, why, and whether the person at the PC agreed).'],
            self::PATCH_FAILED => ['label' => 'Patch failures', 'description' => 'A device could not be patched or verified inside a patch window; protected devices stay unfrozen until someone looks.'],
            self::AUTOMATION_NOTICE => ['label' => 'Automation notices', 'description' => 'Messages sent by workflow steps (for example "device offline", maintenance reports, failed self-healing).'],
            self::TICKET_CREATED => ['label' => 'New tickets', 'description' => 'A helpdesk ticket was opened. Can also start an automation workflow.'],
        ];
    }

    public static function isKnown(string $type): bool
    {
        return isset(self::all()[$type]);
    }
}
