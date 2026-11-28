<?php

namespace Tests\Feature\Protection;

use App\Models\DeviceProtectionState;
use App\Models\MaintenanceExecution;
use App\Models\MaintenanceSchedule;
use App\Models\ProtectionBlackoutPeriod;
use App\Models\ProtectionEngineRelease;
use App\Services\Protection\Maintenance\BlackoutService;
use App\Services\Protection\Maintenance\MaintenanceScheduleService;
use App\Services\Protection\Queries\ProtectionReleaseQuery;
use App\Services\Protection\Queries\ProtectionScheduleQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * The query classes behind the Maintenance Schedules and Engine Releases pages. The REST endpoints delegate to them
 * (their behaviour is covered by ProtectionAdminApiTest); these tests pin the contract the dashboard pages rely on.
 */
class ProtectionScheduleAndReleaseQueryTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function schedule(array $overrides = []): MaintenanceSchedule
    {
        $group = $this->makeGroup([$this->makeDevice()->id], 'Lab 1');

        return app(MaintenanceScheduleService::class)->create(array_merge([
            'name' => 'Weekly patching', 'target_type' => 'group', 'target_id' => $group->id,
            'recurrence_type' => 'weekly', 'recurrence_interval' => 1, 'weekdays' => [3],
            'start_date' => now()->format('Y-m-d'), 'local_start_time' => '23:30', 'timezone' => 'Europe/Nicosia',
            'duration_minutes' => 120, 'tasks' => [['type' => 'inventory']],
        ], $overrides), null);
    }

    private function query(): ProtectionScheduleQuery
    {
        return app(ProtectionScheduleQuery::class);
    }

    public function test_schedules_are_listed_with_target_names_filters_and_a_stable_order(): void
    {
        $withGroup = $this->schedule(['name' => 'B group schedule']);
        $device = $this->makeDevice(['hostname' => 'LAB-PC-777']);
        $forDevice = $this->schedule(['name' => 'A device schedule', 'target_type' => 'device', 'target_id' => $device->id]);
        $forAll = $this->schedule(['name' => 'C all devices', 'target_type' => 'all', 'target_id' => null, 'enabled' => false]);

        $rows = $this->query()->schedules([], 25)->items();

        $this->assertCount(3, $rows);
        $this->assertSame('All devices', collect($rows)->firstWhere('id', $forAll->id)['target']['name']);
        $this->assertSame('LAB-PC-777', collect($rows)->firstWhere('id', $forDevice->id)['target']['name']);
        $this->assertStringStartsWith('Lab 1', (string) collect($rows)->firstWhere('id', $withGroup->id)['target']['name']);
        $this->assertSame($forAll->id, $rows[2]['id'], 'a schedule without a next run (disabled) sorts last');

        $this->assertSame([$forAll->id], array_column($this->query()->schedules(['enabled' => false])->items(), 'id'));
        $this->assertEqualsCanonicalizing([$withGroup->id, $forDevice->id], array_column($this->query()->schedules(['enabled' => 'true'])->items(), 'id'));
        $this->assertSame([$forDevice->id], array_column($this->query()->schedules(['target_type' => 'device'])->items(), 'id'));
        $this->assertSame([$forDevice->id], array_column($this->query()->schedules(['search' => 'a device'])->items(), 'id'));
        $this->assertSame([], $this->query()->schedules(['search' => '%'])->items(), 'LIKE wildcards are escaped');
    }

    public function test_one_schedule_comes_with_an_execution_summary_and_unknown_ids_are_null(): void
    {
        $schedule = $this->schedule();
        foreach (['completed', 'completed', 'failed'] as $status) {
            MaintenanceExecution::query()->create([
                'id' => (string) Str::orderedUuid(), 'schedule_id' => $schedule->id, 'device_id' => $this->makeDevice()->id,
                'maintenance_id' => (string) Str::uuid(), 'window_start' => now()->subDay(), 'window_end' => now()->subDay()->addHours(2), 'status' => $status,
            ]);
        }

        $found = $this->query()->find($schedule->id);

        $this->assertSame($schedule->id, $found['id']);
        $this->assertSame(['completed' => 2, 'failed' => 1], $found['execution_summary']);
        $this->assertNotEmpty($found['target']['name']);
        $this->assertNull($this->query()->find((string) Str::uuid()));
        $this->assertNotEmpty($this->query()->present($schedule)['target']['name'], 'a just created schedule is presented with its target name');
    }

    public function test_executions_are_filtered_and_ordered_newest_window_first(): void
    {
        $schedule = $this->schedule();
        $other = $this->schedule(['name' => 'Other']);
        $device = $this->makeDevice(['hostname' => 'LAB-PC-123']);
        $make = function (MaintenanceSchedule $s, string $status, int $daysAgo, ?string $deviceId = null) use ($device): MaintenanceExecution {
            return MaintenanceExecution::query()->create([
                'id' => (string) Str::orderedUuid(), 'schedule_id' => $s->id, 'device_id' => $deviceId ?? $device->id,
                'maintenance_id' => (string) Str::uuid(), 'window_start' => now()->subDays($daysAgo), 'window_end' => now()->subDays($daysAgo)->addHours(2), 'status' => $status,
            ]);
        };
        $old = $make($schedule, 'completed', 5);
        $recent = $make($schedule, 'failed', 1);
        $foreign = $make($other, 'completed', 2, $this->makeDevice()->id);

        $all = $this->query()->executions()->items();
        $this->assertSame([$recent->id, $foreign->id, $old->id], array_column($all, 'id'));
        $this->assertSame('LAB-PC-123', $all[0]['hostname']);
        $this->assertSame('Weekly patching', $all[0]['schedule_name']);

        $this->assertSame([$recent->id, $old->id], array_column($this->query()->executions([], 25, null, $schedule->id)->items(), 'id'));
        $this->assertSame([$recent->id], array_column($this->query()->executions(['status' => 'failed'])->items(), 'id'));
        $this->assertSame([$recent->id, $old->id], array_column($this->query()->executions(['device_id' => $device->id])->items(), 'id'));
        $this->assertSame([$foreign->id, $old->id], array_column($this->query()->executions(['status' => 'completed, cancelled'])->items(), 'id'));
        $this->assertSame([$recent->id, $foreign->id], array_column($this->query()->executions(['from' => now()->subDays(3)->toIso8601String()])->items(), 'id'));
    }

    public function test_blackouts_are_listed_with_target_names_and_the_active_filter(): void
    {
        $group = $this->makeGroup([$this->makeDevice()->id], 'Exam hall');
        $service = app(BlackoutService::class);
        $current = $service->create(['name' => 'Right now', 'starts_at' => now()->subHours(2)->toIso8601String(), 'ends_at' => now()->addHour()->toIso8601String(), 'target_type' => 'group', 'target_id' => $group->id], null);
        $future = $service->create(['name' => 'Later', 'starts_at' => now()->addDays(3)->toIso8601String(), 'ends_at' => now()->addDays(4)->toIso8601String()], null);
        $disabled = $service->create(['name' => 'Switched off', 'starts_at' => now()->subHour()->toIso8601String(), 'ends_at' => now()->addHour()->toIso8601String(), 'enabled' => false], null);

        $rows = $this->query()->blackouts()->items();
        $this->assertSame(['Right now', 'Switched off', 'Later'], array_column($rows, 'name'), 'ordered by start (distinct starts, so no tie-break on random ids)');
        $this->assertSame($group->name, collect($rows)->firstWhere('id', $current->id)['target']['name']);
        $this->assertSame('All devices', collect($rows)->firstWhere('id', $future->id)['target']['name']);

        $this->assertSame([$current->id], array_column($this->query()->blackouts(['active' => true])->items(), 'id'));
        $this->assertEqualsCanonicalizing([$future->id, $disabled->id], array_column($this->query()->blackouts(['active' => 'false'])->items(), 'id'));
        $this->assertSame([$future->id], array_column($this->query()->blackouts(['from' => now()->addDays(2)->toIso8601String()])->items(), 'id'));
        $this->assertSame('Exam hall', substr((string) $this->query()->presentBlackout($current)['target']['name'], 0, 9));
        $this->assertSame(0, ProtectionBlackoutPeriod::query()->where('name', 'nothing')->count());
    }

    // ------------------------------------------------------------------------------------------------

    private function release(string $version, string $status = 'draft', string $channel = 'stable', string $platform = 'windows-x64'): ProtectionEngineRelease
    {
        return ProtectionEngineRelease::query()->create([
            'id' => (string) Str::orderedUuid(), 'version' => $version, 'channel' => $channel, 'platform' => $platform,
            'file_name' => "dms-freeze-$version.msi", 'artifact_path' => "protection-engine-releases/$version.msi", 'size_bytes' => 1024,
            'sha256' => hash('sha256', $version), 'status' => $status,
        ]);
    }

    private function deviceRunning(string $version): void
    {
        $device = $this->makeDevice();
        DeviceProtectionState::query()->create([
            'id' => (string) Str::uuid(), 'device_id' => $device->id, 'engine_installed' => true, 'engine_version' => $version,
            'effective_state' => 'protected', 'display_status' => 'protected', 'reported_at' => now(),
        ]);
    }

    public function test_releases_are_listed_with_filters_and_installed_device_counts(): void
    {
        $old = $this->release('0.1.0', 'retired');
        $active = $this->release('0.2.0', 'active');
        $beta = $this->release('0.3.0-beta.1', 'draft', 'beta');
        $arm = $this->release('0.2.0', 'active', 'stable', 'windows-arm64');
        foreach (['0.1.0', '0.2.0', '0.2.0', '0.2.0'] as $version) {
            $this->deviceRunning($version);
        }
        DeviceProtectionState::query()->create(['id' => (string) Str::uuid(), 'device_id' => $this->makeDevice()->id, 'engine_installed' => false, 'effective_state' => 'unknown', 'display_status' => 'unknown']);

        $query = app(ProtectionReleaseQuery::class);
        $rows = collect($query->releases()->items());

        $this->assertCount(4, $rows);
        $this->assertSame(1, $rows->firstWhere('id', $old->id)['installed_devices']);
        $this->assertSame(3, $rows->firstWhere('id', $active->id)['installed_devices']);
        $this->assertSame(0, $rows->firstWhere('id', $beta->id)['installed_devices']);
        $this->assertArrayNotHasKey('artifact_path', $rows->first(), 'storage paths never leave the server');

        $this->assertEqualsCanonicalizing([$active->id, $arm->id], array_column($query->releases(['status' => 'active'])->items(), 'id'));
        $this->assertSame([$beta->id], array_column($query->releases(['channel' => 'beta'])->items(), 'id'));
        $this->assertSame([$arm->id], array_column($query->releases(['platform' => 'windows-arm64'])->items(), 'id'));

        $activeRows = $query->active();
        $this->assertEqualsCanonicalizing([$active->id, $arm->id], array_column($activeRows, 'id'));
        $this->assertSame(['stable', 'stable'], array_column($activeRows, 'channel'));
        $this->assertSame(['windows-arm64', 'windows-x64'], array_column($activeRows, 'platform'), 'ordered by channel then platform');
        $this->assertSame(['stable', 'beta', 'canary'], ProtectionReleaseQuery::channels());
        $this->assertSame(['windows-x64', 'windows-arm64'], ProtectionReleaseQuery::platforms());
    }

    public function test_the_release_api_lists_through_the_query_class_and_validates_the_platform_filter(): void
    {
        $this->release('0.2.0', 'active');
        $headers = $this->bearer($this->makeUser(['protection.view']));

        $response = $this->getJson('/api/v1/protection/releases?platform=windows-x64', $headers)->assertOk();
        $this->assertSame(1, $response->json('meta.total'));
        $this->assertSame(0, $response->json('data.0.installed_devices'));
        $this->getJson('/api/v1/protection/releases?platform=dos', $headers)->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    }
}
