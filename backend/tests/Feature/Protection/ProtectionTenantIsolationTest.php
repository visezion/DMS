<?php

namespace Tests\Feature\Protection;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\MaintenanceExecution;
use App\Models\MaintenanceSchedule;
use App\Models\Permission;
use App\Models\ProtectionBlackoutPeriod;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEngineRelease;
use App\Models\ProtectionEvent;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Protection\Maintenance\MaintenanceDispatcher;
use App\Services\Protection\Maintenance\MaintenanceScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Tenant isolation of the protection module. Like the existing multi-tenant tests it only runs when the
 * application is not in standalone mode:  DMS_STANDALONE_MODE=false php artisan test --filter=ProtectionTenantIsolationTest
 */
class ProtectionTenantIsolationTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private Tenant $a;
    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();

        if ((bool) config('dms.standalone_mode', true)) {
            $this->markTestSkipped('Multi-tenant scope tests are disabled in standalone mode.');
        }

        $this->a = Tenant::query()->create(['id' => (string) Str::uuid(), 'name' => 'School A', 'slug' => 'school-a', 'status' => 'active']);
        $this->b = Tenant::query()->create(['id' => (string) Str::uuid(), 'name' => 'School B', 'slug' => 'school-b', 'status' => 'active']);
    }

    private function tenantUser(Tenant $tenant, array $permissions): User
    {
        return $this->makeUser($permissions, $tenant->id);
    }

    private function deviceOf(Tenant $tenant, string $hostname): Device
    {
        $device = Device::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'hostname' => $hostname, 'os_name' => 'Windows 11', 'agent_version' => '2.0.0',
            'status' => 'online', 'last_seen_at' => now(), 'tags' => [],
        ]);
        DeviceProtectionState::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'device_id' => $device->id, 'engine_installed' => true, 'engine_version' => '0.1.0',
            'effective_state' => 'protected', 'display_status' => 'protected', 'protection_capable' => true, 'reported_at' => now(),
        ]);

        return $device;
    }

    public function test_lists_and_overview_only_show_the_callers_tenant(): void
    {
        $deviceA = $this->deviceOf($this->a, 'A-PC');
        $deviceB = $this->deviceOf($this->b, 'B-PC');
        ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => $this->a->id, 'device_id' => $deviceA->id, 'type' => 'a_event', 'severity' => 'info', 'source' => 'server', 'occurred_at' => now()]);
        ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => $this->b->id, 'device_id' => $deviceB->id, 'type' => 'b_event', 'severity' => 'info', 'source' => 'server', 'occurred_at' => now()]);
        $headersA = $this->bearer($this->tenantUser($this->a, ['protection.view']));

        $devices = $this->getJson('/api/v1/protection/devices', $headersA)->assertOk();
        $this->assertSame(['A-PC'], array_column($devices->json('data'), 'hostname'));
        $this->assertSame(1, $this->getJson('/api/v1/protection/overview', $headersA)->json('metrics.total_enrolled'));
        $this->assertSame(['a_event'], array_column($this->getJson('/api/v1/protection/events', $headersA)->json('data'), 'type'));
        $this->assertSame(1, $this->getJson('/api/v1/protection/groups', $headersA)->json('data.0.device_count'), 'the ungrouped bucket counts only tenant A devices');

        $this->getJson("/api/v1/protection/devices/{$deviceB->id}", $headersA)->assertStatus(404);
        $this->getJson('/api/v1/protection/events?device_id='.$deviceB->id, $headersA)->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_commands_cannot_target_or_read_another_tenants_devices(): void
    {
        $deviceA = $this->deviceOf($this->a, 'A-PC');
        $deviceB = $this->deviceOf($this->b, 'B-PC');
        $groupB = $this->makeGroup([$deviceB->id]);
        DeviceGroupTenantHelper::assign($groupB, $this->b);
        $headersA = $this->bearer($this->tenantUser($this->a, ['protection.operate', 'protection.view']));
        $headersB = $this->bearer($this->tenantUser($this->b, ['protection.operate', 'protection.view']));

        $this->postJson('/api/v1/protection/commands', ['action' => 'status', 'targets' => ['device_ids' => [$deviceB->id]]], $headersA)
            ->assertStatus(422)->assertJsonPath('code', 'unknown_devices');
        $this->postJson('/api/v1/protection/commands', ['action' => 'status', 'targets' => ['group_ids' => [$groupB->id]]], $headersA)
            ->assertStatus(422)->assertJsonPath('code', 'unknown_groups');
        $this->assertSame(0, ProtectionCommand::query()->withoutGlobalScopes()->count());

        // "all devices" means all of the caller's tenant.
        $all = $this->postJson('/api/v1/protection/commands', ['action' => 'status', 'targets' => ['all' => true]], $headersA)->assertStatus(201);
        $this->assertSame(1, $all->json('summary.created'));
        $commandA = ProtectionCommand::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame($deviceA->id, $commandA->device_id);
        $this->assertSame($this->a->id, $commandA->tenant_id);
        $this->assertSame($this->a->id, DmsJob::query()->withoutGlobalScopes()->firstOrFail()->tenant_id, 'jobs carry the device tenant');

        // The other tenant neither sees nor can cancel it.
        $this->getJson("/api/v1/protection/commands/{$commandA->id}", $headersB)->assertStatus(404);
        $this->assertSame(0, $this->getJson('/api/v1/protection/commands', $headersB)->json('meta.total'));
        $this->postJson("/api/v1/protection/commands/{$commandA->id}/cancel", [], $headersB)->assertStatus(404);
        $this->assertSame(1, $this->getJson('/api/v1/protection/commands', $headersA)->json('meta.total'));
    }

    public function test_schedules_blackouts_releases_and_settings_are_tenant_scoped(): void
    {
        $deviceA = $this->deviceOf($this->a, 'A-PC');
        $deviceB = $this->deviceOf($this->b, 'B-PC');
        $managerA = $this->bearer($this->tenantUser($this->a, ['protection.manage', 'protection.view', 'protection.releases']));
        $managerB = $this->bearer($this->tenantUser($this->b, ['protection.manage', 'protection.view', 'protection.releases']));
        $body = fn (Device $d) => [
            'name' => 'Nightly', 'target_type' => 'device', 'target_id' => $d->id, 'recurrence_type' => 'daily', 'start_date' => '2026-11-01',
            'local_start_time' => '02:00', 'timezone' => 'UTC', 'duration_minutes' => 60, 'tasks' => [['type' => 'inventory']],
        ];

        // A cannot schedule maintenance for B's device.
        $this->postJson('/api/v1/protection/schedules', $body($deviceB), $managerA)->assertStatus(422)->assertJsonStructure(['errors' => ['target_id']]);
        $schedule = $this->postJson('/api/v1/protection/schedules', $body($deviceA), $managerA)->assertStatus(201);
        $this->assertSame($this->a->id, MaintenanceSchedule::query()->withoutGlobalScopes()->firstOrFail()->tenant_id);
        $this->getJson('/api/v1/protection/schedules/'.$schedule->json('id'), $managerB)->assertStatus(404);
        $this->assertSame(0, $this->getJson('/api/v1/protection/schedules', $managerB)->json('meta.total'));
        $this->putJson('/api/v1/protection/schedules/'.$schedule->json('id'), ['name' => 'hijack'], $managerB)->assertStatus(404);
        $this->deleteJson('/api/v1/protection/schedules/'.$schedule->json('id'), [], $managerB)->assertStatus(404);

        // Blackouts.
        $blackout = $this->postJson('/api/v1/protection/blackouts', ['name' => 'Exam', 'starts_at' => '2026-12-01T00:00:00Z', 'ends_at' => '2026-12-02T00:00:00Z'], $managerA)->assertStatus(201);
        $this->assertSame($this->a->id, ProtectionBlackoutPeriod::query()->withoutGlobalScopes()->firstOrFail()->tenant_id);
        $this->assertSame(0, $this->getJson('/api/v1/protection/blackouts', $managerB)->json('meta.total'));
        $this->deleteJson('/api/v1/protection/blackouts/'.$blackout->json('id'), [], $managerB)->assertStatus(404);

        // Settings are per tenant (tenant-scoped control-plane keys).
        $this->putJson('/api/v1/protection/settings', ['offline_after_minutes' => 99], $managerA)->assertOk();
        $this->assertSame(99, $this->getJson('/api/v1/protection/settings', $managerA)->json('offline_after_minutes'));
        $this->assertSame(15, $this->getJson('/api/v1/protection/settings', $managerB)->json('offline_after_minutes'), 'tenant B keeps the default');

        // Releases.
        ProtectionEngineRelease::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => $this->a->id, 'version' => '1.0.0', 'channel' => 'stable', 'platform' => 'windows-x64', 'file_name' => 'x.msi', 'artifact_path' => 'protection-engine-releases/x.msi', 'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'status' => 'draft']);
        $this->assertSame(1, $this->getJson('/api/v1/protection/releases', $managerA)->json('meta.total'));
        $this->assertSame(0, $this->getJson('/api/v1/protection/releases', $managerB)->json('meta.total'));
        $releaseId = ProtectionEngineRelease::query()->withoutGlobalScopes()->firstOrFail()->id;
        $this->postJson("/api/v1/protection/releases/{$releaseId}/retire", [], $managerB)->assertStatus(404);
    }

    public function test_checkin_reports_are_stored_under_the_devices_tenant(): void
    {
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => $this->b->id, 'hostname' => 'B-NEW', 'os_name' => 'Windows 11', 'agent_version' => '2.0.0', 'status' => 'online', 'last_seen_at' => now(), 'tags' => []]);

        $this->postCheckin($device, $this->protectionReport(['recovery_key' => ['key_id' => 'k', 'secret_b64' => base64_encode(random_bytes(32))]]))->assertOk();

        $state = DeviceProtectionState::query()->withoutGlobalScopes()->where('device_id', $device->id)->firstOrFail();
        $this->assertSame($this->b->id, $state->tenant_id);
        $this->assertSame([$this->b->id], ProtectionEvent::query()->withoutGlobalScopes()->where('device_id', $device->id)->pluck('tenant_id')->unique()->all());

        // Tenant A cannot get a recovery code for tenant B's device.
        $headersA = $this->bearer($this->tenantUser($this->a, ['protection.recovery']));
        $this->postJson('/api/v1/protection/recovery/response', ['device_id' => $device->id, 'challenge' => '123456789', 'purpose' => 'thaw_next_restart', 'reason' => 'trying my luck'], $headersA)->assertStatus(404);
    }

    public function test_the_scheduler_runs_without_a_tenant_context_but_never_crosses_tenants(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-27T01:00:00Z')->setTimezone((string) config('app.timezone')));
        $deviceA = $this->deviceOf($this->a, 'A-PC');
        $deviceB = $this->deviceOf($this->b, 'B-PC');
        $managerA = $this->bearer($this->tenantUser($this->a, ['protection.manage', 'protection.view']));
        $this->postJson('/api/v1/protection/schedules', [
            'name' => 'All of A', 'target_type' => 'all', 'recurrence_type' => 'daily', 'start_date' => '2026-11-01', 'local_start_time' => '02:00', 'timezone' => 'UTC',
            'duration_minutes' => 120, 'tasks' => [['type' => 'inventory']],
        ], $managerA)->assertStatus(201);
        $this->assertSame($this->a->id, MaintenanceSchedule::query()->withoutGlobalScopes()->firstOrFail()->tenant_id);

        $this->travelTo(CarbonImmutable::parse('2026-11-27T02:00:00Z')->setTimezone((string) config('app.timezone')));
        Device::query()->withoutGlobalScopes()->update(['last_seen_at' => now()]);
        $stats = app(MaintenanceDispatcher::class)->run();

        $this->assertSame(1, $stats['dispatched']);
        $executions = MaintenanceExecution::query()->withoutGlobalScopes()->get();
        $this->assertSame([$deviceA->id], $executions->pluck('device_id')->all(), "only the schedule's tenant is maintained");
        $this->assertSame($this->a->id, $executions->first()->tenant_id);
        $this->assertSame($this->a->id, DmsJob::query()->withoutGlobalScopes()->where('job_type', 'protection_maintenance')->firstOrFail()->tenant_id);
        $this->assertSame(0, DmsJob::query()->withoutGlobalScopes()->where('target_id', $deviceB->id)->count());
    }
}

/**
 * Test helper: DeviceGroup is tenant scoped; the shared fixture creates groups without a tenant.
 */
final class DeviceGroupTenantHelper
{
    public static function assign(\App\Models\DeviceGroup $group, Tenant $tenant): void
    {
        \Illuminate\Support\Facades\DB::table('device_groups')->where('id', $group->id)->update(['tenant_id' => $tenant->id]);
    }
}
