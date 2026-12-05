<?php

namespace App\Services\Integrations;

use App\Integrations\ConnectorRegistry;
use App\Integrations\Contracts\ConnectorEvent;
use App\Integrations\Contracts\Notifier;
use App\Integrations\Contracts\Outcome;
use App\Integrations\Contracts\SiemSink;
use App\Integrations\Contracts\WebhookSink;
use App\Models\ConnectorInstance;
use App\Models\IntegrationOutbox;
use App\Services\AuditLogger;
use Throwable;

/**
 * Delivers due outbox rows through the connector capability interface.
 *
 * Retry: exponential back-off 30 s, 60 s, 2 min ... capped at 1 h. After MAX_ATTEMPTS (or a non-retryable outcome) the row
 * becomes `dead` (dead-letter) and stays visible/retryable in the UI. Rows for a disabled connector or an open circuit
 * are left untouched (no attempt is burned) and are delivered when the connector is enabled/healthy again.
 */
class OutboxDispatcher
{
    public const MAX_ATTEMPTS = 8;
    private const CLAIM_SECONDS = 120;

    public function __construct(
        private readonly ConnectorRegistry $registry,
        private readonly ConnectorManager $manager,
        private readonly HealthMonitor $health,
        private readonly AuditLogger $audit,
    ) {
    }

    public static function backoffSeconds(int $attempts): int
    {
        return (int) min(3600, 30 * (2 ** max(0, $attempts - 1)));
    }

    /**
     * @return array{delivered:int,failed:int,dead:int,skipped:int}
     */
    public function deliverDue(int $limit = 50): array
    {
        $stats = ['delivered' => 0, 'failed' => 0, 'dead' => 0, 'skipped' => 0];
        $ids = IntegrationOutbox::query()->withoutGlobalScopes()
            ->where('status', IntegrationOutbox::PENDING)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('created_at')->limit($limit)->pluck('id');

        foreach ($ids as $id) {
            // Claim: push the next attempt out so a second worker does not pick the same row up.
            $claimed = IntegrationOutbox::query()->withoutGlobalScopes()
                ->where('id', $id)->where('status', IntegrationOutbox::PENDING)
                ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
                ->update(['next_attempt_at' => now()->addSeconds(self::CLAIM_SECONDS)]);
            if ($claimed !== 1) {
                continue;
            }
            $row = IntegrationOutbox::query()->withoutGlobalScopes()->find($id);
            if ($row === null) {
                continue;
            }
            $result = $this->deliverRow($row);
            $stats[$result]++;
        }

        return $stats;
    }

    /**
     * @return 'delivered'|'failed'|'dead'|'skipped'
     */
    public function deliverRow(IntegrationOutbox $row): string
    {
        $instance = ConnectorInstance::query()->withoutGlobalScopes()->find($row->connector_instance_id);
        if ($instance === null) {
            return $this->fail($row, null, Outcome::failed('The connector no longer exists.', false));
        }
        if (! $instance->enabled || $instance->circuit_open_until?->isFuture()) {
            $row->forceFill(['next_attempt_at' => $instance->circuit_open_until?->isFuture() ? $instance->circuit_open_until : now()->addMinutes(HealthMonitor::INTERVAL_MINUTES)])->save();

            return 'skipped';
        }

        $payload = (array) $row->payload;
        $event = new ConnectorEvent(
            (string) ($payload['id'] ?? $row->id),
            (string) $row->event_type,
            (string) $row->severity,
            (string) ($payload['title'] ?? ''),
            (string) ($payload['body'] ?? ''),
            (array) ($payload['data'] ?? []),
            $payload['occurred_at'] ?? null,
        );

        try {
            $connector = $this->registry->make($instance->connector);
            $context = $this->manager->context($instance);
            $outcome = match (true) {
                $connector instanceof Notifier => $connector->notify($context, $event),
                $connector instanceof SiemSink => $connector->emit($context, $event),
                $connector instanceof WebhookSink => $connector->post($context, $event),
                default => Outcome::failed('The connector has no delivery capability.', false),
            };
        } catch (Throwable $e) {
            $outcome = Outcome::failed($e->getMessage());
        }

        if ($outcome->ok) {
            $row->forceFill(['status' => IntegrationOutbox::DELIVERED, 'delivered_at' => now(), 'attempts' => $row->attempts + 1, 'last_error' => null, 'next_attempt_at' => null])->save();
            if ($instance->consecutive_failures > 0 || $instance->state !== ConnectorInstance::STATE_ENABLED) {
                $this->health->recordSuccess($instance);
            }

            return 'delivered';
        }

        return $this->fail($row, $instance, Outcome::failed($this->manager->scrub($instance, (string) $outcome->message), $outcome->retryable));
    }

    /**
     * Put a dead-lettered row back in the queue (admin action).
     */
    public function retry(IntegrationOutbox $row, ?int $userId = null): void
    {
        if ($row->status === IntegrationOutbox::DELIVERED) {
            return;
        }
        $row->forceFill(['status' => IntegrationOutbox::PENDING, 'attempts' => 0, 'next_attempt_at' => now(), 'last_error' => null])->save();
        $this->audit->log('integration.outbox.retried', 'integration_outbox', $row->id, null, ['event_type' => $row->event_type, 'connector_instance_id' => $row->connector_instance_id], $userId);
    }

    /**
     * @return 'failed'|'dead'
     */
    private function fail(IntegrationOutbox $row, ?ConnectorInstance $instance, Outcome $outcome): string
    {
        $attempts = (int) $row->attempts + 1;
        $dead = ! $outcome->retryable || $attempts >= self::MAX_ATTEMPTS;
        $row->forceFill([
            'attempts' => $attempts,
            'last_error' => mb_substr((string) $outcome->message, 0, 500),
            'status' => $dead ? IntegrationOutbox::DEAD : IntegrationOutbox::PENDING,
            'next_attempt_at' => $dead ? null : now()->addSeconds(self::backoffSeconds($attempts)),
        ])->save();

        if ($instance !== null) {
            $this->health->recordFailure($instance, (string) $outcome->message);
        }
        if ($dead) {
            $this->audit->log('integration.outbox.dead', 'integration_outbox', $row->id, null, [
                'event_type' => $row->event_type,
                'connector_instance_id' => $row->connector_instance_id,
                'attempts' => $attempts,
                'error' => $row->last_error,
            ]);
        }

        return $dead ? 'dead' : 'failed';
    }
}
