<?php

namespace App\Services\Protection;

use App\Models\Device;
use App\Models\ProtectionEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

class ProtectionEventRecorder
{
    /**
     * Server-side event types (source = server). Engine events keep the type the engine reports.
     */
    public const TYPE_FIRST_REPORT = 'first_report';
    public const TYPE_REPORT_INVALID = 'protection_report_invalid';
    public const TYPE_EFFECTIVE_STATE_CHANGED = 'effective_state_changed';
    public const TYPE_DISPLAY_STATUS_CHANGED = 'display_status_changed';
    public const TYPE_RESTART_REQUIRED_CHANGED = 'restart_required_changed';
    public const TYPE_OVERLAY_STATUS_CHANGED = 'overlay_status_changed';
    public const TYPE_DRIVER_VOLUME_FAILED = 'driver_volume_failed';
    public const TYPE_MAINTENANCE_PHASE_CHANGED = 'maintenance_phase_changed';
    public const TYPE_ENGINE_INSTALLED = 'engine_installed';
    public const TYPE_ENGINE_REMOVED = 'engine_removed';
    public const TYPE_ENGINE_VERSION_CHANGED = 'engine_version_changed';
    public const TYPE_RECOVERY_KEY_RECEIVED = 'recovery_key_received';
    public const TYPE_RECOVERY_KEY_ROTATED = 'recovery_key_rotated';
    public const TYPE_RECOVERY_KEY_REFUSED = 'recovery_key_refused';
    public const TYPE_RECOVERY_KEY_FORGOTTEN = 'recovery_key_forgotten';
    public const TYPE_COMMAND_FINISHED = 'command_finished';
    public const TYPE_MAINTENANCE_WINDOW_MISSED = 'maintenance_window_missed';
    public const TYPE_MAINTENANCE_BLOCKED = 'maintenance_blocked';
    public const TYPE_MAINTENANCE_SKIPPED = 'maintenance_skipped';
    public const TYPE_MAINTENANCE_DISPATCHED = 'maintenance_dispatched';
    public const TYPE_MAINTENANCE_FINISHED = 'maintenance_finished';
    public const TYPE_PROTECTION_NOTICE = 'protection_notice';
    public const TYPE_JOB_STATE_CONFLICT = 'job_state_conflict';
    public const TYPE_LATE_RESULT_IGNORED = 'late_result_ignored';

    /**
     * Server event types, for filter dropdowns.
     *
     * @return list<string>
     */
    public static function serverTypes(): array
    {
        return [
            self::TYPE_FIRST_REPORT,
            self::TYPE_REPORT_INVALID,
            self::TYPE_EFFECTIVE_STATE_CHANGED,
            self::TYPE_DISPLAY_STATUS_CHANGED,
            self::TYPE_RESTART_REQUIRED_CHANGED,
            self::TYPE_OVERLAY_STATUS_CHANGED,
            self::TYPE_DRIVER_VOLUME_FAILED,
            self::TYPE_MAINTENANCE_PHASE_CHANGED,
            self::TYPE_ENGINE_INSTALLED,
            self::TYPE_ENGINE_REMOVED,
            self::TYPE_ENGINE_VERSION_CHANGED,
            self::TYPE_RECOVERY_KEY_RECEIVED,
            self::TYPE_RECOVERY_KEY_ROTATED,
            self::TYPE_RECOVERY_KEY_REFUSED,
            self::TYPE_RECOVERY_KEY_FORGOTTEN,
            self::TYPE_COMMAND_FINISHED,
            self::TYPE_MAINTENANCE_WINDOW_MISSED,
            self::TYPE_MAINTENANCE_BLOCKED,
            self::TYPE_MAINTENANCE_SKIPPED,
            self::TYPE_MAINTENANCE_DISPATCHED,
            self::TYPE_MAINTENANCE_FINISHED,
            self::TYPE_PROTECTION_NOTICE,
            self::TYPE_JOB_STATE_CONFLICT,
            self::TYPE_LATE_RESULT_IGNORED,
        ];
    }

    public function record(
        Device|string $device,
        string $type,
        string $severity = 'info',
        ?string $message = null,
        ?array $details = null,
        ?CarbonInterface $occurredAt = null,
        string $source = 'server',
    ): ProtectionEvent {
        $deviceModel = $device instanceof Device ? $device : Device::query()->withoutGlobalScopes()->find($device);
        $deviceId = $device instanceof Device ? $device->id : $device;

        return ProtectionEvent::query()->create([
            'id' => (string) Str::orderedUuid(),
            'tenant_id' => $deviceModel?->tenant_id,
            'device_id' => $deviceId,
            'engine_event_id' => null,
            'type' => mb_substr($type, 0, 64),
            'severity' => in_array($severity, ProtectionStatus::SEVERITIES, true) ? $severity : 'info',
            'source' => $source,
            'message' => $message !== null ? mb_substr($message, 0, 500) : null,
            'details' => $details,
            'occurred_at' => $occurredAt !== null ? ProtectionTime::toApp($occurredAt) : ProtectionTime::now(),
            'received_at' => ProtectionTime::now(),
        ]);
    }

    /**
     * Records a server event at most once per (device, type, dedupe key): a result that the agent posts twice (a
     * network retry) must not produce two events. The key is mapped to a deterministic UUID stored in
     * `engine_event_id`, so the table's unique index (device, engine_event_id) enforces it even under concurrency.
     *
     * @return bool whether the event was recorded (false when it already existed)
     */
    public function recordOnce(
        Device|string $device,
        string $dedupeKey,
        string $type,
        string $severity = 'info',
        ?string $message = null,
        ?array $details = null,
        ?CarbonInterface $occurredAt = null,
    ): bool {
        $deviceModel = $device instanceof Device ? $device : Device::query()->withoutGlobalScopes()->find($device);
        $deviceId = $device instanceof Device ? $device->id : $device;
        $now = ProtectionTime::now();

        return DB::table('protection_events')->insertOrIgnore([
            'id' => (string) Str::orderedUuid(),
            'tenant_id' => $deviceModel?->tenant_id,
            'device_id' => $deviceId,
            'engine_event_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, 'dms-protection-event:'.$deviceId.':'.$type.':'.$dedupeKey)->toString(),
            'type' => mb_substr($type, 0, 64),
            'severity' => in_array($severity, ProtectionStatus::SEVERITIES, true) ? $severity : 'info',
            'source' => 'server',
            'message' => $message !== null ? mb_substr($message, 0, 500) : null,
            'details' => $details !== null ? json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'occurred_at' => $occurredAt !== null ? ProtectionTime::toApp($occurredAt) : $now,
            'received_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]) > 0;
    }

    /**
     * Records an event unless the same (device, type, signature) was recorded within the throttle window.
     * Used for noisy conditions such as an agent that keeps sending a malformed report.
     */
    public function recordThrottled(
        Device $device,
        string $type,
        string $signature,
        string $severity,
        ?string $message,
        ?array $details,
        int $windowMinutes = 30,
    ): ?ProtectionEvent {
        $key = sprintf('protection:event-throttle:%s:%s:%s', $device->id, $type, $signature);
        if (! Cache::add($key, 1, now()->addMinutes(max(1, $windowMinutes)))) {
            return null;
        }

        return $this->record($device, $type, $severity, $message, $details);
    }

    /**
     * Idempotent insert of engine events (unique per device + engine event id).
     *
     * @param  list<array{id:string,raw_id:string,type:string,severity:string,occurred_at:CarbonInterface,details:?array}>  $events
     * @return array{acknowledged:list<string>,inserted:int}  acknowledged = every valid event id received, including duplicates
     */
    public function insertEngineEvents(Device $device, array $events): array
    {
        if ($events === []) {
            return ['acknowledged' => [], 'inserted' => 0];
        }

        $byId = [];
        foreach ($events as $event) {
            $byId[$event['id']] ??= $event;
        }

        $existing = ProtectionEvent::query()
            ->withoutGlobalScopes()
            ->where('device_id', $device->id)
            ->whereIn('engine_event_id', array_keys($byId))
            ->pluck('engine_event_id')
            ->map(fn ($id) => strtolower((string) $id))
            ->all();

        $now = ProtectionTime::now();
        $rows = [];
        foreach ($byId as $id => $event) {
            if (in_array($id, $existing, true)) {
                continue;
            }
            $rows[] = [
                'id' => (string) Str::orderedUuid(),
                'tenant_id' => $device->tenant_id,
                'device_id' => $device->id,
                'engine_event_id' => $id,
                'type' => mb_substr($event['type'], 0, 64),
                'severity' => $event['severity'],
                'source' => 'engine',
                'message' => null,
                'details' => $event['details'] !== null ? json_encode($event['details'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
                'occurred_at' => ProtectionTime::toApp($event['occurred_at']),
                'received_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $inserted = 0;
        foreach (array_chunk($rows, 50) as $chunk) {
            // insertOrIgnore keeps concurrent duplicate deliveries harmless (unique index).
            $inserted += (int) DB::table('protection_events')->insertOrIgnore($chunk);
        }

        return [
            'acknowledged' => array_values(array_map(fn (array $e) => $e['raw_id'], $events)),
            'inserted' => $inserted,
        ];
    }
}
