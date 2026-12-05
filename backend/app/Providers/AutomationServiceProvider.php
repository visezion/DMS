<?php

namespace App\Providers;

use App\Ai\LlmGateway;
use App\Integrations\EventCatalog;
use App\Models\DeviceSecurityEvent;
use App\Models\Helpdesk\Ticket;
use App\Models\ProtectionEvent;
use App\Services\Automation\ActionRegistry;
use App\Services\Automation\EventBridge;
use App\Services\Integrations\NotificationRouter;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Automation wiring: the closed action registry (a singleton, so tests and modules can add actions), the LLM gateway, and the
 * domain-event hooks that start event-triggered workflows. The hooks only create run rows; they never throw and never act.
 */
class AutomationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ActionRegistry::class);
        $this->app->singleton(LlmGateway::class);
    }

    public function boot(): void
    {
        ProtectionEvent::created(function (ProtectionEvent $event): void {
            $this->bridge(EventCatalog::PROTECTION_ALERT, (string) $event->severity, [
                'device_id' => $event->device_id, 'event_type' => $event->type, 'message' => mb_substr((string) $event->message, 0, 300),
            ], 'protection:'.$event->id, $event->tenant_id);
        });

        DeviceSecurityEvent::created(function (DeviceSecurityEvent $event): void {
            $this->bridge(EventCatalog::SECURITY_EVENT, (string) $event->severity, [
                'device_id' => $event->device_id, 'kind' => $event->kind, 'event_type' => $event->kind,
            ], 'security:'.$event->id, $event->tenant_id);
        });

        Ticket::created(function (Ticket $ticket): void {
            $data = ['ticket_id' => $ticket->id, 'device_id' => $ticket->device_id, 'priority' => $ticket->priority, 'source' => $ticket->source, 'event_type' => 'ticket'];
            $this->bridge(EventCatalog::TICKET_CREATED, (string) $ticket->priority, $data, 'ticket:'.$ticket->id, $ticket->tenant_id);
            try {
                if (app(NotificationRouter::class)->hasRoutes(EventCatalog::TICKET_CREATED) && $ticket->source !== 'automation') {
                    app(NotificationRouter::class)->publish(EventCatalog::TICKET_CREATED, 'info', 'New ticket: '.$ticket->subject, mb_substr((string) $ticket->description, 0, 500), ['ticket_id' => $ticket->id, 'priority' => $ticket->priority], 'ticket:'.$ticket->id, $ticket->tenant_id);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /** @param array<string,mixed> $data */
    private function bridge(string $type, string $severity, array $data, string $key, ?string $tenantId): void
    {
        try {
            app(EventBridge::class)->dispatch($type, $severity, $data, $key, $tenantId);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
