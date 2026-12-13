<?php

namespace App\Services\Automation;

/**
 * The workflows that ship with DMS. Each is a plain definition built only from registry actions; creating one makes a DRAFT that a
 * person reviews, edits (devices, group, thresholds) and publishes.
 */
final class WorkflowTemplates
{
    /** @return array<string,array{name:string,summary:string}> */
    public static function catalog(): array
    {
        return [
            'protected_maintenance' => ['name' => 'Protected maintenance', 'summary' => 'On a schedule: ask for approval, thaw the group, install approved updates, verify, re-freeze, report. A failed verification rolls back with "discard maintenance".'],
            'self_heal_protected_pc' => ['name' => 'Self-heal an unhealthy protected PC', 'summary' => 'On a critical protection alert: collect diagnostics, open a ticket, ask for approval, restart into the clean baseline, verify, then close the ticket or escalate.'],
            'device_offline' => ['name' => 'Device offline for N hours', 'summary' => 'Every six hours: find devices that have not checked in for N hours, notify, and open one summary ticket. Changes nothing on devices.'],
        ];
    }

    /** @return array<string,mixed> */
    public static function definition(string $key, array $options = []): array
    {
        return match ($key) {
            'protected_maintenance' => self::protectedMaintenance($options),
            'self_heal_protected_pc' => self::selfHeal(),
            'device_offline' => self::deviceOffline((int) ($options['hours'] ?? 24)),
            default => throw new \InvalidArgumentException("Unknown template [{$key}]."),
        };
    }

    /**
     * Ready workflows for the "Start from an example" picker on the new-workflow page: the shipped templates plus two small ones.
     * Each is built only from registry actions. "template" is the shipped template key (kept as the draft's origin), or null.
     *
     * @return list<array{key:string,label:string,summary:string,template:?string,definition:array<string,mixed>}>
     */
    public static function examples(): array
    {
        $examples = [
            ['key' => 'hello', 'label' => 'Say hello (manual)', 'summary' => 'One notification when someone starts it. The smallest workflow, good for trying a dry run.', 'template' => null, 'definition' => [
                'name' => 'Say hello', 'description' => 'Sends one notification when started by hand.', 'trigger' => ['type' => 'manual'], 'targets' => [], 'limits' => ['max_devices' => 10],
                'steps' => [['id' => 'tell', 'action' => 'notify', 'params' => ['title' => 'Hello', 'message' => 'A workflow ran.']]],
            ]],
            ['key' => 'weekly_reminder', 'label' => 'Weekly reminder and ticket', 'summary' => 'Every Monday at 08:00: notify the team and open one ticket. Changes nothing on devices.', 'template' => null, 'definition' => [
                'name' => 'Weekly check reminder', 'description' => 'A reminder and a ticket every Monday morning.', 'trigger' => ['type' => 'schedule', 'cron' => '0 8 * * 1'], 'targets' => [], 'limits' => ['max_devices' => 10, 'max_active_runs' => 1],
                'steps' => [
                    ['id' => 'tell', 'action' => 'notify', 'params' => ['title' => 'Weekly check', 'message' => 'Time for the weekly check of the lab PCs.', 'severity' => 'info']],
                    ['id' => 'ticket', 'action' => 'ticket.create', 'params' => ['subject' => 'Weekly check of the lab PCs', 'description' => 'Created by the weekly reminder workflow.', 'priority' => 'low', 'dedupe_key' => 'weekly-check']],
                ],
            ]],
        ];
        foreach (self::catalog() as $key => $meta) {
            $examples[] = ['key' => $key, 'label' => $meta['name'], 'summary' => $meta['summary'], 'template' => $key, 'definition' => self::definition($key)];
        }

        return $examples;
    }

    /** @return array<string,mixed> */
    private static function protectedMaintenance(array $options): array
    {
        return [
            'name' => 'Protected maintenance',
            'description' => 'Weekly maintenance window for a group of protected PCs.',
            'trigger' => ['type' => 'schedule', 'cron' => (string) ($options['cron'] ?? '0 2 * * 0')],
            'targets' => ['group_id' => $options['group_id'] ?? null, 'device_ids' => $options['device_ids'] ?? []],
            'limits' => ['max_devices' => 25, 'stop_on_error_percent' => 40, 'max_active_runs' => 1, 'run_timeout_minutes' => 720],
            'steps' => [
                ['id' => 'approve', 'action' => 'approval.require', 'params' => ['reason' => 'Thaw the group, install approved updates and re-freeze it during this window.', 'risk' => 'high']],
                ['id' => 'notify-start', 'action' => 'notify', 'params' => ['title' => 'Protected maintenance started', 'message' => 'Maintenance started on {{ run.id }}.', 'severity' => 'info']],
                // The Updates module thaws, installs, restarts, verifies and re-freezes. Its own rules and approvals still apply.
                ['id' => 'patch', 'action' => 'patch.run', 'params' => ['name' => 'Protected maintenance', 'window_minutes' => 240, 'allow_reboot' => true, 'on_failure' => 'keep_maintenance'], 'on_error' => 'goto:rollback'],
                ['id' => 'verify', 'action' => 'device.verify', 'params' => ['check' => 'protection_state', 'expect' => 'protected', 'timeout_minutes' => 60], 'on_error' => 'goto:rollback'],
                ['id' => 'check', 'action' => 'condition', 'params' => ['if' => ['path' => 'steps.patch.ok', 'op' => 'eq', 'value' => true], 'then' => 'report-ok', 'else' => 'rollback']],
                ['id' => 'rollback', 'action' => 'protection.discard_maintenance', 'params' => ['reason' => 'Verification failed: discard the maintenance changes and re-freeze.', 'device_ids' => '{{ steps.patch.failed_device_ids }}'], 'on_error' => 'goto:report-failed'],
                ['id' => 'report-failed', 'action' => 'ticket.create', 'params' => ['subject' => 'Protected maintenance needs attention', 'description' => 'Verification failed or updates did not finish; the maintenance changes were rolled back where possible.', 'priority' => 'high', 'dedupe_key' => 'maintenance']],
                ['id' => 'notify-failed', 'action' => 'notify', 'params' => ['title' => 'Protected maintenance did not finish cleanly', 'message' => 'See the run {{ run.id }} and the ticket.', 'severity' => 'warning']],
                ['id' => 'stop-failed', 'action' => 'end', 'params' => ['outcome' => 'failed', 'message' => 'Rolled back after a failed verification.']],
                ['id' => 'report-ok', 'action' => 'notify', 'params' => ['title' => 'Protected maintenance finished', 'message' => 'All devices were updated, verified and frozen again (run {{ run.id }}).', 'severity' => 'info']],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private static function selfHeal(): array
    {
        return [
            'name' => 'Self-heal an unhealthy protected PC',
            'description' => 'Reacts to a critical protection alert on one PC.',
            'trigger' => ['type' => 'event', 'event' => 'protection.alert', 'conditions' => ['path' => 'trigger.severity', 'op' => 'eq', 'value' => 'critical']],
            'targets' => ['from_trigger' => true],
            'limits' => ['max_devices' => 1, 'stop_on_error_percent' => 100, 'max_active_runs' => 5, 'run_timeout_minutes' => 480],
            'steps' => [
                ['id' => 'diagnose', 'action' => 'protection.diagnostics', 'params' => ['reason' => 'Automatic diagnostics after a critical protection alert'], 'retries' => 1, 'on_error' => 'continue'],
                ['id' => 'ticket', 'action' => 'ticket.create', 'params' => ['subject' => 'Protection alert: {{ trigger.data.event_type }}', 'description' => 'A critical protection alert was raised. Diagnostics were requested. Automation will propose a restart into the clean baseline.', 'priority' => 'high', 'dedupe_key' => 'self-heal']],
                ['id' => 'approve', 'action' => 'approval.require', 'params' => ['reason' => 'Restart this PC so it returns to its clean baseline.', 'risk' => 'medium']],
                ['id' => 'restart', 'action' => 'protection.restart', 'params' => ['reason' => 'Self-heal: restart into the clean baseline', 'params' => ['message' => 'This computer will restart to repair itself.', 'delay_seconds' => 60]], 'on_error' => 'goto:escalate'],
                ['id' => 'back-online', 'action' => 'device.verify', 'params' => ['check' => 'online', 'within_minutes' => 10, 'timeout_minutes' => 30], 'on_error' => 'goto:escalate'],
                ['id' => 'verify', 'action' => 'device.verify', 'params' => ['check' => 'protection_state', 'expect' => 'protected', 'timeout_minutes' => 20], 'on_error' => 'goto:escalate'],
                ['id' => 'close', 'action' => 'ticket.resolve', 'params' => ['ticket_id' => '{{ steps.ticket.ticket_id }}', 'note' => 'The PC restarted into its clean baseline and reports as protected.']],
                ['id' => 'done', 'action' => 'end', 'params' => ['outcome' => 'succeeded', 'message' => 'Healed.']],
                ['id' => 'escalate', 'action' => 'ticket.escalate', 'params' => ['ticket_id' => '{{ steps.ticket.ticket_id }}', 'priority' => 'critical', 'note' => 'Self-healing did not restore the PC. A technician needs to look.']],
                ['id' => 'notify-escalate', 'action' => 'notify', 'params' => ['title' => 'Self-heal failed, technician needed', 'message' => 'The PC did not recover after the restart. See the ticket.', 'severity' => 'critical']],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private static function deviceOffline(int $hours): array
    {
        $hours = max(1, min(8760, $hours));

        return [
            'name' => "Device offline for more than {$hours} hours",
            'description' => 'Check every six hours for devices that stopped checking in.',
            'trigger' => ['type' => 'schedule', 'cron' => '0 */6 * * *'],
            'targets' => [],
            'limits' => ['max_devices' => 10, 'stop_on_error_percent' => 100, 'max_active_runs' => 1],
            'steps' => [
                ['id' => 'find', 'action' => 'devices.find_offline', 'params' => ['hours' => $hours, 'limit' => 10]],
                ['id' => 'any', 'action' => 'condition', 'params' => ['if' => ['path' => 'steps.find.any', 'op' => 'eq', 'value' => true], 'then' => 'tell', 'else' => 'end']],
                ['id' => 'tell', 'action' => 'notify', 'params' => ['title' => 'Devices offline for more than '.$hours.' hours', 'message' => '{{ steps.find.found }} device(s), for example: {{ steps.find.hostnames }}', 'severity' => 'warning']],
                ['id' => 'ticket', 'action' => 'ticket.create', 'params' => ['subject' => 'Devices offline for more than '.$hours.' hours', 'description' => '{{ steps.find.found }} device(s) have not checked in. Examples: {{ steps.find.hostnames }}', 'priority' => 'medium', 'dedupe_key' => 'offline']],
                ['id' => 'finish', 'action' => 'end', 'params' => ['outcome' => 'succeeded']],
            ],
        ];
    }
}
