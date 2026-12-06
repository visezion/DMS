<?php

namespace Tests\Support;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Shared fixtures for the Workstation Protection tests. Users are always created WITH the roles and
 * permissions they need (never role-less), so authorization behaviour is exercised for real.
 */
trait CreatesProtectionFixtures
{
    protected function makeDevice(array $overrides = []): Device
    {
        return Device::query()->create(array_merge([
            'id' => (string) Str::uuid(),
            'hostname' => 'LAB-PC-'.strtoupper(Str::random(5)),
            'os_name' => 'Windows 11 Enterprise',
            'os_version' => '10.0.26100',
            'agent_version' => '2.0.0',
            'status' => 'online',
            'last_seen_at' => now(),
            'tags' => [],
        ], $overrides));
    }

    protected function makeGroup(array $deviceIds = [], string $name = 'Lab Group'): DeviceGroup
    {
        $group = DeviceGroup::query()->create([
            'id' => (string) Str::uuid(),
            'name' => $name.' '.Str::random(4),
        ]);
        foreach ($deviceIds as $deviceId) {
            DB::table('device_group_memberships')->insert([
                'device_group_id' => $group->id,
                'device_id' => $deviceId,
                'created_at' => now(),
            ]);
        }

        return $group;
    }

    /**
     * @param  list<string>  $permissions
     */
    protected function makeUser(array $permissions, ?string $tenantId = null): User
    {
        $user = User::query()->create([
            'name' => 'Protection Test User',
            'email' => 'protection-'.Str::random(10).'@example.com',
            'password' => 'password',
            'is_active' => true,
            'tenant_id' => $tenantId,
        ]);

        $role = Role::query()->create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'name' => 'Protection role '.Str::random(5),
            'slug' => 'protection-role-'.Str::lower(Str::random(8)),
        ]);

        foreach ($permissions as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                ['id' => (string) Str::uuid(), 'name' => $slug]
            );
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }

        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user;
    }

    protected function makeSuperAdmin(): User
    {
        $user = User::query()->create([
            'name' => 'Super Admin',
            'email' => 'super-'.Str::random(10).'@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $role = Role::query()->firstOrCreate(
            ['slug' => 'super-admin', 'tenant_id' => null],
            ['id' => (string) Str::uuid(), 'name' => 'Super Admin']
        );
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user;
    }

    /**
     * @param  array<string,mixed>  $overrides  merged over the baseline (use the string '__unset__' to drop a key)
     * @return array<string,mixed>
     */
    protected function protectionReport(array $overrides = []): array
    {
        $report = [
            'schema' => 'dms.protection-report.v1',
            'collected_at' => '2026-11-27T10:00:00Z',
            'source' => 'engine',
            'engine' => [
                'installed' => true,
                'reachable' => true,
                'version' => '0.1.0',
                'api_version' => 1,
                'install_id' => '11111111-1111-4111-8111-111111111111',
                'operating_mode' => 'managed',
            ],
            'active_provider' => 'uwf',
            'providers' => [
                ['id' => 'uwf', 'available' => true, 'reason' => 'ok', 'details' => []],
                ['id' => 'native', 'available' => false, 'reason' => 'driver_not_installed', 'details' => []],
            ],
            'requested_mode' => 'frozen',
            'effective_state' => 'protected',
            'restart_required' => false,
            'pending' => null,
            'thaw_restarts_remaining' => null,
            'maintenance' => null,
            'volumes' => [
                ['volume' => 'C:', 'protected_current' => true, 'protected_next' => true, 'filesystem' => 'NTFS', 'size_bytes' => 255000000000, 'free_bytes' => 90000000000],
            ],
            'overlay' => [
                'type' => 'disk', 'max_size_mb' => 4096, 'used_mb' => 312.5, 'available_mb' => 3783.5,
                'warning_threshold_mb' => 3072, 'critical_threshold_mb' => 3584, 'status' => 'normal',
            ],
            'exclusions' => ['files' => ['C:\\ProgramData\\DMS\\Freeze\\state'], 'registry' => []],
            'persistent_spaces' => [],
            'compatibility' => [
                'os_caption' => 'Microsoft Windows 11 Enterprise', 'edition_id' => 'Enterprise', 'build' => '26100',
                'architecture' => 'x64', 'firmware' => 'uefi', 'secure_boot' => true, 'bitlocker' => ['C:' => 'on'],
                'fast_startup_enabled' => false, 'hibernation_enabled' => false, 'domain_joined' => true,
            ],
            'recovery_key' => null,
            'events' => [],
            'errors' => [],
            'state_revision' => 42,
        ];

        foreach ($overrides as $key => $value) {
            if ($value === '__unset__') {
                unset($report[$key]);
                continue;
            }
            $report[$key] = $value;
        }

        return $report;
    }

    protected function postCheckin(Device $device, mixed $protection = '__omit__', array $extra = []): \Illuminate\Testing\TestResponse
    {
        $body = array_merge(['device_id' => $device->id, 'agent_version' => '2.0.0'], $extra);
        if ($protection !== '__omit__') {
            $body['protection'] = $protection;
        }

        return $this->postJson('/api/v1/device/checkin', $body);
    }

    protected function postHeartbeat(Device $device, mixed $protection = '__omit__', array $extra = []): \Illuminate\Testing\TestResponse
    {
        $body = array_merge(['device_id' => $device->id, 'agent_version' => '2.0.0'], $extra);
        if ($protection !== '__omit__') {
            $body['protection'] = $protection;
        }

        return $this->postJson('/api/v1/device/heartbeat', $body);
    }

    /**
     * Sanctum's request guard remembers the first authenticated user for the lifetime of the app instance, so a
     * test that calls the API as several users (or anonymously) would silently keep using the first one. Resetting
     * the guards before each protection API request makes every request resolve its own token, like production.
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        if (str_contains((string) $uri, '/api/v1/protection') || str_contains((string) $uri, '/api/v1/admin')) {
            $this->app['auth']->forgetGuards();
            // The tenant context is a per-request singleton in production; here it would leak the previous caller's tenant.
            $this->app->make(\App\Support\TenantContext::class)->setTenantId(null);
        }

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    protected function bearer(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('protection-test')->plainTextToken];
    }
}
