<?php

namespace Tests\Support;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\MaintenanceSchedule;
use App\Models\ProtectionEngineRelease;
use App\Models\User;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\Maintenance\MaintenanceScheduleService;
use App\Services\Protection\ProtectionCommandService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Records the Workstation Protection web tests work with. Builds on CreatesProtectionFixtures (use both).
 */
trait CreatesProtectionWebFixtures
{
    /**
     * A device with a protection state (a healthy, reporting, protected device by default).
     *
     * @param  array<string,mixed>  $state  device_protection_states columns
     * @param  array<string,mixed>  $device  devices columns
     */
    protected function deviceWithState(string $hostname, array $state = [], array $device = []): Device
    {
        $model = $this->makeDevice(array_merge(['hostname' => $hostname, 'last_seen_at' => now()->subMinute()], $device));
        DeviceProtectionState::query()->create(array_merge([
            'id' => (string) Str::uuid(),
            'device_id' => $model->id,
            'tenant_id' => $model->tenant_id,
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
            'overlay_used_mb' => 300,
            'overlay_max_mb' => 4096,
            'volumes' => [['volume' => 'C:', 'protected_current' => true, 'protected_next' => true, 'filesystem' => 'NTFS', 'size_bytes' => 255000000000, 'free_bytes' => 90000000000]],
            'overlay' => ['type' => 'disk', 'max_size_mb' => 4096, 'used_mb' => 300, 'warning_threshold_mb' => 3072, 'critical_threshold_mb' => 3584, 'status' => 'normal'],
            'providers' => [['id' => 'uwf', 'available' => true, 'reason' => 'ok', 'details' => []]],
            'reported_at' => now()->subMinute(),
            'collected_at' => now()->subMinute(),
        ], $state));

        return $model;
    }

    /**
     * A weekly schedule on a group (the service validates it, so it is a valid one).
     */
    protected function makeSchedule(string $groupId, ?int $userId = null, array $overrides = []): MaintenanceSchedule
    {
        return app(MaintenanceScheduleService::class)->create(array_merge([
            'name' => 'Friday refresh',
            'target_type' => 'group',
            'target_id' => $groupId,
            'recurrence_type' => 'weekly',
            'weekdays' => [5],
            'start_date' => now()->format('Y-m-d'),
            'local_start_time' => '19:00',
            'timezone' => 'Europe/Nicosia',
            'duration_minutes' => 120,
            'tasks' => [['type' => 'inventory']],
        ], $overrides), $userId);
    }

    /**
     * A draft engine release whose artifact exists on the (faked) local disk.
     */
    protected function makeRelease(array $overrides = []): ProtectionEngineRelease
    {
        Storage::fake('local');
        $path = 'protection-engine-releases/engine-0.2.0.zip';
        Storage::disk('local')->put($path, 'engine-package');

        return ProtectionEngineRelease::query()->create(array_merge([
            'id' => (string) Str::uuid(),
            'version' => '0.2.0',
            'channel' => 'stable',
            'platform' => 'windows-x64',
            'file_name' => 'engine-0.2.0.zip',
            'artifact_path' => $path,
            'size_bytes' => 14,
            'sha256' => hash('sha256', 'engine-package'),
            'status' => ProtectionEngineRelease::STATUS_DRAFT,
        ], $overrides));
    }

    /**
     * Creates one `status` command for the devices (the cheapest command) and returns its batch id.
     *
     * @param  list<string>  $deviceIds
     */
    protected function makeBatch(array $deviceIds, ?User $by = null): string
    {
        $result = app(ProtectionCommandService::class)->submit(new CommandSubmission(action: 'status', deviceIds: $deviceIds, requestedBy: $by?->id));

        return (string) $result->batchId;
    }
}
