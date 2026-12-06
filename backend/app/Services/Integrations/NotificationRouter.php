<?php

namespace App\Services\Integrations;

use App\Integrations\EventCatalog;
use App\Models\ConnectorInstance;
use App\Models\IntegrationOutbox;
use App\Models\IntegrationRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns a domain event into outbox rows, one per connector instance the administrator routed that event type to.
 *
 * publish() only writes to the local database, so it joins the caller's transaction (the outbox row commits or rolls
 * back together with the domain event) and never calls an external system. It never throws: a broken integrations
 * schema must not break the core flow that raised the event.
 */
class NotificationRouter
{
    /**
     * @param  array<string,mixed>  $data  small, non-secret facts about the event
     * @param  string  $eventKey  stable id of the domain event; makes publishing idempotent per connector instance
     * @return int number of outbox rows created
     */
    public function publish(string $type, string $severity, string $title, string $body, array $data, string $eventKey, ?string $tenantId = null, ?string $occurredAt = null): int
    {
        // Events raised inside a tenant context belong to that tenant (routes are tenant routes or platform routes).
        $tenantId ??= app(\App\Support\TenantContext::class)->tenantId();

        // Workflows listening for this event (patch.failed, approval.requested, ...). Protection, security and ticket events reach the
        // bridge from their model hooks; automation notices never start workflows (no loops).
        if (! in_array($type, [EventCatalog::PROTECTION_ALERT, EventCatalog::SECURITY_EVENT, EventCatalog::TICKET_CREATED, EventCatalog::AUTOMATION_NOTICE, EventCatalog::TEST], true)) {
            app(\App\Services\Automation\EventBridge::class)->dispatch($type, $severity, $data, $eventKey, $tenantId);
        }

        try {
            return (int) DB::transaction(function () use ($type, $severity, $title, $body, $data, $eventKey, $tenantId, $occurredAt): int {
                $instanceIds = IntegrationRoute::query()->withoutGlobalScopes()
                    ->where('event_type', $type)
                    ->where(fn ($q) => $q->whereNull('tenant_id')->when($tenantId !== null, fn ($q2) => $q2->orWhere('tenant_id', $tenantId)))
                    ->pluck('connector_instance_id');
                if ($instanceIds->isEmpty()) {
                    return 0;
                }

                $instances = ConnectorInstance::query()->withoutGlobalScopes()
                    ->whereIn('id', $instanceIds)->where('enabled', true)->get();

                $created = 0;
                foreach ($instances as $instance) {
                    $key = mb_substr($eventKey, 0, 120);
                    $exists = IntegrationOutbox::query()->withoutGlobalScopes()
                        ->where('connector_instance_id', $instance->id)->where('event_key', $key)->exists();
                    if ($exists) {
                        continue;
                    }
                    IntegrationOutbox::query()->withoutGlobalScopes()->create([
                        'id' => (string) Str::orderedUuid(),
                        'tenant_id' => $tenantId,
                        'connector_instance_id' => $instance->id,
                        'event_type' => $type,
                        'event_key' => $key,
                        'severity' => $severity,
                        'payload' => [
                            'id' => $key,
                            'type' => $type,
                            'severity' => $severity,
                            'title' => mb_substr($title, 0, 200),
                            'body' => mb_substr($body, 0, 2000),
                            'data' => $data,
                            'occurred_at' => $occurredAt ?? now()->toIso8601String(),
                        ],
                        'status' => IntegrationOutbox::PENDING,
                        'next_attempt_at' => now(),
                    ]);
                    $created++;
                }

                return $created;
            });
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * Cheap pre-check so domain events nobody routed cost one indexed query and nothing else.
     */
    public function hasRoutes(string $type): bool
    {
        try {
            return IntegrationRoute::query()->withoutGlobalScopes()->where('event_type', $type)->exists();
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Replace the instances an event type is routed to.
     *
     * @param  array<int,string>  $instanceIds
     */
    public function setRoutes(string $type, array $instanceIds): void
    {
        $valid = ConnectorInstance::query()->withoutGlobalScopes()->whereIn('id', $instanceIds)->pluck('id')->all();
        DB::transaction(function () use ($type, $valid): void {
            IntegrationRoute::query()->withoutGlobalScopes()->where('event_type', $type)->whereNotIn('connector_instance_id', $valid)->delete();
            foreach ($valid as $id) {
                IntegrationRoute::query()->withoutGlobalScopes()->firstOrCreate(
                    ['event_type' => $type, 'connector_instance_id' => $id],
                    ['id' => (string) Str::orderedUuid()]
                );
            }
        });
    }
}
