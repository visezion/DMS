<?php

namespace App\Providers;

use App\Integrations\ConnectorRegistry;
use App\Integrations\Connectors\Transport\SmtpGateway;
use App\Integrations\Connectors\Transport\SocketSyslogTransport;
use App\Integrations\Connectors\Transport\SymfonySmtpGateway;
use App\Integrations\Connectors\Transport\SyslogTransport;
use App\Integrations\EventCatalog;
use App\Jobs\DeliverIntegrationOutboxJob;
use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\DeviceSecurityEvent;
use App\Models\ProtectionEvent;
use App\Services\Integrations\NotificationRouter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Wires the integrations framework: connector registry, default transports, and the domain-event hooks that feed the
 * outbox. The hooks are model "created" listeners, so each runs inside the same database transaction as the row that
 * raised the event and does no I/O beyond a local insert.
 */
class IntegrationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ConnectorRegistry::class);
        $this->app->bind(SmtpGateway::class, SymfonySmtpGateway::class);
        $this->app->bind(SyslogTransport::class, SocketSyslogTransport::class);
    }

    public function boot(): void
    {
        ProtectionEvent::created(function (ProtectionEvent $event): void {
            if (! in_array($event->severity, ['warning', 'critical'], true) || ! $this->wanted(EventCatalog::PROTECTION_ALERT)) {
                return;
            }
            $this->publish(EventCatalog::PROTECTION_ALERT, (string) $event->severity, 'Protection alert: '.$event->type, (string) ($event->message ?? $event->type), [
                'device_id' => $event->device_id,
                'device' => $this->hostname($event->device_id),
                'event_type' => $event->type,
            ], 'protection:'.$event->id, $event->tenant_id, optional($event->occurred_at)->toIso8601String());
        });

        DeviceSecurityEvent::created(function (DeviceSecurityEvent $event): void {
            if (! in_array($event->severity, ['warning', 'critical'], true) || ! $this->wanted(EventCatalog::SECURITY_EVENT)) {
                return;
            }
            $host = $this->hostname($event->device_id);
            $this->publish(EventCatalog::SECURITY_EVENT, (string) $event->severity, 'Security event: '.$event->kind.($host ? " on {$host}" : ''), (string) ($event->detail ?? $event->kind), [
                'device_id' => $event->device_id,
                'device' => $host,
                'kind' => $event->kind,
            ], 'security:'.$event->id, $event->tenant_id, optional($event->occurred_at)->toIso8601String());
        });

        ApprovalRequest::created(function (ApprovalRequest $approval): void {
            if (($approval->status ?? 'pending') !== 'pending' || ! $this->wanted(EventCatalog::APPROVAL_REQUESTED)) {
                return;
            }
            $this->publish(EventCatalog::APPROVAL_REQUESTED, in_array($approval->risk_level, ['critical', 'high'], true) ? 'warning' : 'info', 'Approval waiting: '.$approval->request_type, (string) ($approval->reason ?? 'A new approval request needs a decision.'), [
                'approval_id' => $approval->id,
                'request_type' => $approval->request_type,
                'risk_level' => $approval->risk_level,
                'required_role' => $approval->required_role,
            ], 'approval:'.$approval->id, $approval->tenant_id);
        });
    }

    private function wanted(string $type): bool
    {
        return app(NotificationRouter::class)->hasRoutes($type);
    }

    /**
     * @param  array<string,mixed>  $data
     */
    private function publish(string $type, string $severity, string $title, string $body, array $data, string $key, ?string $tenantId, ?string $occurredAt = null): void
    {
        $created = app(NotificationRouter::class)->publish($type, $severity, $title, $body, $data, $key, $tenantId, $occurredAt);
        if ($created > 0 && config('queue.default') !== 'sync') {
            // Nudge a worker after commit; the scheduler delivers anyway if no worker runs.
            DB::afterCommit(function (): void {
                try {
                    DeliverIntegrationOutboxJob::dispatch();
                } catch (Throwable $e) {
                    report($e);
                }
            });
        }
    }

    private function hostname(?string $deviceId): ?string
    {
        if ($deviceId === null) {
            return null;
        }
        try {
            return Device::query()->withoutGlobalScopes()->whereKey($deviceId)->value('hostname');
        } catch (Throwable) {
            return null;
        }
    }
}
