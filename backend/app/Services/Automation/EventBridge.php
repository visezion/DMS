<?php

namespace App\Services\Automation;

use App\Models\Automation\AutomationWorkflow;
use App\Support\Tenancy;
use Throwable;

/**
 * Turns a DMS event (protection alert, security event, patch failure, new ticket ...) into runs of the published workflows that listen for it.
 * Called from model hooks and NotificationRouter::publish(); it never throws and never touches a device: it only creates run rows (idempotent
 * per event key) and queues a job to advance them.
 */
class EventBridge
{
    public function __construct(private readonly WorkflowService $workflows)
    {
    }

    /**
     * @param  array<string,mixed>  $data  small facts about the event (device_id, event_type, ...)
     * @return int runs created
     */
    public function dispatch(string $type, string $severity, array $data, string $eventKey, ?string $tenantId = null): int
    {
        try {
            $work = function () use ($type, $severity, $data, $eventKey): int {
                $count = 0;
                $workflows = AutomationWorkflow::query()->where('status', 'published')->where('trigger_type', 'event')->where('trigger_event', $type)->get();
                foreach ($workflows as $workflow) {
                    $context = ['trigger' => ['type' => 'event', 'event' => $type, 'severity' => $severity, 'data' => $data]];
                    if (! Conditions::evaluate((array) ($workflow->definition['trigger']['conditions'] ?? []), $context)) {
                        continue;
                    }
                    try {
                        $before = \App\Models\Automation\AutomationRun::query()->where('workflow_id', $workflow->id)->where('trigger_key', 'event:'.$eventKey)->exists();
                        $run = $this->workflows->start($workflow, 'event', 'event:'.$eventKey, $data, null, false, $severity);
                        if (! $before) {
                            $count++;
                            $this->workflows->dispatch($run);
                        }
                    } catch (AutomationException $e) {
                        report($e);
                    }
                }

                return $count;
            };

            if ($tenantId !== null && $tenantId !== Tenancy::currentId()) {
                return (int) Tenancy::runForTenant($tenantId, $work);
            }

            return $work();
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }
}
