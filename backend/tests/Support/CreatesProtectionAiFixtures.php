<?php

namespace Tests\Support;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\MaintenanceExecution;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Models\ProtectionEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fixtures for the tests that cover the AI integration of Workstation Protection (risk signals, assistant,
 * remediation, autonomous response). Protection data is stored directly (the way the ingestion service leaves it),
 * so each test controls exactly what the AI modules read.
 */
trait CreatesProtectionAiFixtures
{
    /**
     * A protected, healthy, frozen device row; override columns to create the situation under test.
     *
     * @param  array<string,mixed>  $overrides
     */
    protected function makeProtectionState(Device $device, array $overrides = []): DeviceProtectionState
    {
        $attributes = array_merge([
            'id' => (string) Str::uuid(),
            'tenant_id' => $device->tenant_id,
            'device_id' => $device->id,
            'schema_version' => 'dms.protection-report.v1',
            'source' => 'engine',
            'engine_installed' => true,
            'engine_reachable' => true,
            'engine_version' => '0.1.0',
            'active_provider' => 'uwf',
            'protection_capable' => true,
            'requested_mode' => 'frozen',
            'effective_state' => 'protected',
            'display_status' => 'protected',
            'restart_required' => false,
            'overlay_status' => 'normal',
            'overlay_used_mb' => 300.0,
            'overlay_max_mb' => 4096.0,
            'errors' => [],
            'has_critical_error' => false,
            'collected_at' => now(),
            'reported_at' => now(),
            'last_report_channel' => 'checkin',
        ], $overrides);

        // The ingestion service stores the overlay object and its denormalised columns together.
        if (! array_key_exists('overlay', $overrides)) {
            $attributes['overlay'] = [
                'type' => 'disk',
                'max_size_mb' => $attributes['overlay_max_mb'],
                'used_mb' => $attributes['overlay_used_mb'],
                'status' => $attributes['overlay_status'],
            ];
        }

        return DeviceProtectionState::query()->create($attributes);
    }

    /**
     * An "unprotected" device whose protection is expected (requested mode frozen), reported unprotected `$minutes` ago.
     *
     * @param  array<string,mixed>  $overrides
     */
    protected function makeUnprotectedState(Device $device, int $minutes = 600, array $overrides = []): DeviceProtectionState
    {
        $state = $this->makeProtectionState($device, array_merge([
            'requested_mode' => 'frozen',
            'effective_state' => 'unprotected',
            'display_status' => 'unprotected',
        ], $overrides));
        $this->makeProtectionEvent($device, 'display_status_changed', ['from' => 'protected', 'to' => 'unprotected'], now()->subMinutes($minutes));

        return $state;
    }

    /**
     * @param  array<string,mixed>  $details
     */
    protected function makeProtectionEvent(Device $device, string $type, array $details, \DateTimeInterface $at, string $severity = 'warning'): ProtectionEvent
    {
        return ProtectionEvent::query()->create([
            'id' => (string) Str::orderedUuid(),
            'tenant_id' => $device->tenant_id,
            'device_id' => $device->id,
            'type' => $type,
            'severity' => $severity,
            'source' => 'server',
            'message' => null,
            'details' => $details,
            'occurred_at' => $at,
            'received_at' => $at,
        ]);
    }

    protected function makeMaintenanceRun(Device $device, string $status, int $minutesAgo): MaintenanceExecution
    {
        $start = now()->subMinutes($minutesAgo);

        return MaintenanceExecution::query()->create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $device->tenant_id,
            'device_id' => $device->id,
            'maintenance_id' => (string) Str::uuid(),
            'window_start' => $start,
            'window_end' => $start->copy()->addHours(2),
            'status' => $status,
            'finished_at' => in_array($status, ['completed', 'failed', 'timed_out', 'cancelled', 'skipped'], true) ? $start->copy()->addHour() : null,
        ]);
    }

    /**
     * Assigns an active workstation_protection policy (directly to the device, or through a group when given).
     *
     * @param  array<string,mixed>  $config
     */
    protected function assignProtectionPolicy(Device $device, array $config = [], ?string $groupId = null, string $versionStatus = 'active'): PolicyVersion
    {
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab protection '.Str::random(4), 'slug' => 'lab-protection-'.Str::lower(Str::random(6)), 'category' => 'education', 'status' => 'active']);
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => $versionStatus, 'published_at' => now()]);
        PolicyRule::query()->create([
            'id' => (string) Str::uuid(),
            'policy_version_id' => $version->id,
            'order_index' => 0,
            'rule_type' => 'workstation_protection',
            'enforce' => true,
            'rule_config' => $config + ['provider' => 'auto', 'volumes' => [['volume' => 'C:', 'protect' => true]]],
        ]);
        DB::table('policy_assignments')->insert([
            'id' => (string) Str::uuid(),
            'policy_version_id' => $version->id,
            'target_type' => $groupId !== null ? 'group' : 'device',
            'target_id' => $groupId ?? $device->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $version;
    }
}
