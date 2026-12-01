<?php

namespace Tests\Feature\Tenancy;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Permission;
use App\Models\Policy;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ForcesMultiTenantMode;
use Tests\TestCase;

/** Web, API-token and device endpoints in multi-tenant mode: tenant A can neither see nor change tenant B. */
class TenantIsolationHttpTest extends TestCase
{
    use ForcesMultiTenantMode;
    use RefreshDatabase;

    private Tenant $a;

    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = Tenant::query()->create(['name' => 'Org A', 'slug' => 'org-a', 'status' => 'active']);
        $this->b = Tenant::query()->create(['name' => 'Org B', 'slug' => 'org-b', 'status' => 'active']);
    }

    /** @param array<int,string> $permissions */
    private function user(?Tenant $tenant, array $permissions): User
    {
        $user = User::query()->create([
            'name' => 'U '.Str::random(4), 'email' => Str::lower(Str::random(10)).'@example.com', 'password' => 'password',
            'is_active' => true, 'tenant_id' => $tenant?->id,
        ]);
        $role = Role::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant?->id, 'name' => 'r'.Str::random(5), 'slug' => 'r-'.Str::lower(Str::random(8)),
        ]);
        foreach ($permissions as $slug) {
            $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug])->id]);
        }
        $user->roles()->sync([$role->id]);

        return $user->refresh();
    }

    private function bearer(User $user): array
    {
        app('auth')->forgetGuards(); // the test app keeps the guard of the previous request; production requests start clean

        return ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken];
    }

    private function device(Tenant $tenant, string $host): Device
    {
        return Tenancy::runForTenant($tenant, fn () => Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => $host, 'os_name' => 'Windows 11', 'agent_version' => '2.0.0', 'status' => 'online', 'tags' => [],
        ]));
    }

    public function test_api_lists_and_reads_only_own_devices_and_cannot_update_foreign_ones(): void
    {
        $deviceA = $this->device($this->a, 'a-pc');
        $deviceB = $this->device($this->b, 'b-pc');
        $headers = $this->bearer($this->user($this->a, ['devices.read', 'devices.write']));

        $list = $this->getJson('/api/v1/admin/devices', $headers)->assertOk();
        $this->assertSame([$deviceA->id], array_column($list->json('data'), 'id'));
        $this->getJson('/api/v1/admin/devices/'.$deviceB->id, $headers)->assertNotFound();
        $this->patchJson('/api/v1/admin/devices/'.$deviceB->id, ['status' => 'offline'], $headers)->assertNotFound();
        $this->assertSame('online', Tenancy::runAsPlatform(fn () => Device::query()->findOrFail($deviceB->id)->status));
    }

    public function test_api_policies_jobs_and_audit_logs_are_tenant_scoped(): void
    {
        $policyB = Tenancy::runForTenant($this->b, fn () => Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'B policy', 'slug' => 'b-policy', 'category' => 'general']));
        $policyA = Tenancy::runForTenant($this->a, fn () => Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'A policy', 'slug' => 'a-policy', 'category' => 'general']));
        $headers = $this->bearer($this->user($this->a, ['policies.read', 'audit.read', 'jobs.read']));

        $names = array_column($this->getJson('/api/v1/admin/policies', $headers)->assertOk()->json('data'), 'name');
        $this->assertSame(['A policy'], $names);
        $this->assertNotContains($policyB->name, $names);
        $this->assertNotNull($policyA);

        Tenancy::runForTenant($this->b, fn () => app(\App\Services\AuditLogger::class)->log('b.only', 'x', '1'));
        $actions = array_column($this->getJson('/api/v1/admin/audit-logs', $headers)->assertOk()->json('data'), 'action');
        $this->assertNotContains('b.only', $actions);
    }

    public function test_a_token_of_a_user_moved_to_another_tenant_fails_closed(): void
    {
        $user = $this->user($this->a, ['devices.read']);
        $headers = $this->bearer($user);
        $this->getJson('/api/v1/admin/devices', $headers)->assertOk();

        Tenancy::runAsPlatform(fn () => $user->forceFill(['tenant_id' => $this->b->id])->save()); // token still bound to tenant A
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/admin/devices', $headers)->assertStatus(409)->assertJsonPath('code', 'tenant_context_required');
    }

    public function test_unresolved_context_gives_a_409_not_data_for_a_tenantless_user(): void
    {
        $this->device($this->a, 'a-pc');
        $platformUser = $this->user(null, ['devices.read']);

        $this->getJson('/api/v1/admin/devices', $this->bearer($platformUser))
            ->assertStatus(409)
            ->assertJsonPath('code', 'tenant_context_required');
    }

    public function test_platform_admin_can_switch_by_header_and_the_switch_is_audited(): void
    {
        $deviceA = $this->device($this->a, 'a-pc');
        $this->device($this->b, 'b-pc');
        $platformAdmin = $this->user(null, ['platform.admin']);
        // Inside an organisation only that organisation's roles count: the operator holds a role there.
        $tenantRole = Role::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => $this->a->id, 'name' => 'ops', 'slug' => 'ops-a']);
        $tenantRole->permissions()->sync([Permission::query()->firstOrCreate(['slug' => 'devices.read'], ['id' => (string) Str::uuid(), 'name' => 'devices.read'])->id]);
        $platformAdmin->roles()->attach($tenantRole->id);

        $response = $this->getJson('/api/v1/admin/devices', $this->bearer($platformAdmin) + ['X-Tenant-Id' => $this->a->id])->assertOk();
        $this->assertSame([$deviceA->id], array_column($response->json('data'), 'id'));

        $audit = Tenancy::runAsPlatform(fn () => AuditLog::query()->where('action', 'tenant.context.switch')->get());
        $this->assertCount(1, $audit);
        $this->assertSame($this->a->id, $audit->first()->tenant_id);
        $this->assertSame($platformAdmin->id, (int) $audit->first()->actor_user_id);
    }

    public function test_tenant_users_and_non_admin_platform_users_cannot_switch_tenant(): void
    {
        $this->device($this->b, 'b-pc');
        $tenantUser = $this->user($this->a, ['devices.read']);
        $this->getJson('/api/v1/admin/devices', $this->bearer($tenantUser) + ['X-Tenant-Id' => $this->b->id])
            ->assertOk()->assertJsonCount(0, 'data');

        $plainPlatformUser = $this->user(null, ['devices.read']);
        $this->getJson('/api/v1/admin/devices', $this->bearer($plainPlatformUser) + ['X-Tenant-Id' => $this->b->id])->assertStatus(409);
    }

    public function test_device_endpoints_resolve_the_devices_own_tenant_and_cannot_touch_foreign_job_runs(): void
    {
        $deviceA = $this->device($this->a, 'a-pc');
        $deviceB = $this->device($this->b, 'b-pc');
        $runB = Tenancy::runForTenant($this->b, function () use ($deviceB) {
            $job = DmsJob::query()->create([
                'id' => (string) Str::uuid(), 'job_type' => 'run_script', 'target_type' => 'device', 'target_id' => $deviceB->id, 'status' => 'queued', 'payload' => [],
            ]);

            return JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $deviceB->id, 'status' => 'pending']);
        });

        $this->postJson('/api/v1/device/heartbeat', ['device_id' => $deviceA->id, 'agent_version' => '9.9.9'])->assertOk();
        $this->assertSame('9.9.9', Tenancy::runAsPlatform(fn () => Device::query()->findOrFail($deviceA->id)->agent_version));

        // Device A names B's run: B's run is invisible in A's tenant.
        $this->postJson('/api/v1/device/job-ack', ['device_id' => $deviceA->id, 'job_run_id' => $runB->id])->assertNotFound();
        $this->assertSame('pending', Tenancy::runAsPlatform(fn () => JobRun::query()->findOrFail($runB->id)->status));

        // Device A claiming to be B in the body while the request is signed as A is refused outright.
        $this->postJson('/api/v1/device/job-ack', ['device_id' => $deviceB->id, 'job_run_id' => $runB->id], ['X-DMS-Device-Id' => $deviceA->id])->assertStatus(401);
    }

    public function test_unauthenticated_requests_never_get_data(): void
    {
        $this->device($this->a, 'a-pc');
        $this->getJson('/api/v1/admin/devices')->assertUnauthorized();
        $this->postJson('/api/v1/device/heartbeat', ['device_id' => (string) Str::uuid()])->assertStatus(401);
    }
}
