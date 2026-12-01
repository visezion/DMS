<?php

namespace App\Services\Integrations;

use App\Integrations\Contracts\Health;
use App\Models\ConnectorInstance;
use Illuminate\Support\Collection;

/**
 * State machine for connector health.
 *
 *   disabled      the administrator switched it off (kill switch); nothing is delivered, nothing is checked, nothing is lost
 *   unconfigured  required settings are missing or invalid
 *   enabled       healthy (or not checked yet)
 *   degraded      the last check or delivery failed
 *
 * Circuit breaker: after CIRCUIT_THRESHOLD consecutive failures the circuit opens and delivery pauses until the next
 * probe (exponential back-off from 5 minutes, capped at 60). The scheduled check is the probe; success closes the circuit.
 */
class HealthMonitor
{
    public const INTERVAL_MINUTES = 5;
    public const MAX_BACKOFF_MINUTES = 60;
    public const CIRCUIT_THRESHOLD = 3;

    public static function backoffMinutes(int $failures): int
    {
        if ($failures <= 0) {
            return self::INTERVAL_MINUTES;
        }

        return (int) min(self::MAX_BACKOFF_MINUTES, self::INTERVAL_MINUTES * (2 ** ($failures - 1)));
    }

    public function recordHealth(ConnectorInstance $instance, Health $health): ConnectorInstance
    {
        return $health->ok ? $this->recordSuccess($instance) : $this->recordFailure($instance, (string) $health->message);
    }

    public function recordSuccess(ConnectorInstance $instance): ConnectorInstance
    {
        $instance->forceFill([
            'consecutive_failures' => 0,
            'last_error' => null,
            'last_checked_at' => now(),
            'last_ok_at' => now(),
            'next_check_at' => now()->addMinutes(self::INTERVAL_MINUTES),
            'circuit_open_until' => null,
        ]);
        $instance->state = $this->resolve((bool) $instance->enabled, true, 0);
        $instance->save();

        return $instance;
    }

    public function recordFailure(ConnectorInstance $instance, string $message): ConnectorInstance
    {
        $failures = (int) $instance->consecutive_failures + 1;
        $wait = now()->addMinutes(self::backoffMinutes($failures));
        $instance->forceFill([
            'consecutive_failures' => $failures,
            'last_error' => mb_substr($message, 0, 500),
            'last_checked_at' => now(),
            'next_check_at' => $wait,
            'circuit_open_until' => $failures >= self::CIRCUIT_THRESHOLD ? $wait : null,
        ]);
        $instance->state = $this->resolve((bool) $instance->enabled, true, $failures);
        $instance->save();

        return $instance;
    }

    /**
     * Recompute the state after the enabled flag or the configuration changed.
     */
    public function refreshState(ConnectorInstance $instance, bool $configured): ConnectorInstance
    {
        $instance->state = $this->resolve((bool) $instance->enabled, $configured, (int) $instance->consecutive_failures);
        if (! $instance->enabled) {
            $instance->circuit_open_until = null;
        }
        $instance->save();

        return $instance;
    }

    public function resolve(bool $enabled, bool $configured, int $failures): string
    {
        if (! $enabled) {
            return ConnectorInstance::STATE_DISABLED;
        }
        if (! $configured) {
            return ConnectorInstance::STATE_UNCONFIGURED;
        }

        return $failures > 0 ? ConnectorInstance::STATE_DEGRADED : ConnectorInstance::STATE_ENABLED;
    }

    /**
     * Enabled instances whose scheduled probe is due.
     *
     * @return Collection<int,ConnectorInstance>
     */
    public function due(): Collection
    {
        return ConnectorInstance::query()->withoutGlobalScopes()
            ->where('enabled', true)
            ->where('state', '!=', ConnectorInstance::STATE_UNCONFIGURED)
            ->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
            ->get();
    }
}
