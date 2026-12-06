<?php

namespace Tests\Feature\Protection;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class ProtectionRbacTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private const SLUGS = ['protection.view', 'protection.operate', 'protection.manage', 'protection.recovery', 'protection.releases'];

    private function migration(): object
    {
        return require database_path('migrations/2026_11_27_100500_add_protection_permissions.php');
    }

    public function test_the_five_contract_permissions_exist_after_migration_for_upgraded_installs(): void
    {
        $this->assertEqualsCanonicalizing(self::SLUGS, Permission::query()->whereIn('slug', self::SLUGS)->pluck('slug')->all());
        $this->assertSame(5, Permission::query()->whereIn('slug', self::SLUGS)->count());
    }

    public function test_the_migration_is_idempotent_and_grants_every_permission_to_existing_super_admin_roles(): void
    {
        $superAdmin = Role::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => null, 'name' => 'Super Admin', 'slug' => 'super-admin']);
        $tenantSuperAdmin = Role::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => null, 'name' => 'Other', 'slug' => 'regular-role']);
        $existingPermission = Permission::query()->create(['id' => (string) Str::uuid(), 'name' => 'devices.read', 'slug' => 'devices.read']);
        $superAdmin->permissions()->sync([$existingPermission->id]);
        $tenantSuperAdmin->permissions()->sync([$existingPermission->id]);
        $permissionCount = Permission::query()->count();

        $this->migration()->up();
        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame($permissionCount, Permission::query()->count(), 'nothing is duplicated');
        $this->assertEqualsCanonicalizing(
            array_merge(['devices.read'], self::SLUGS),
            $superAdmin->permissions()->pluck('slug')->all(),
            'super-admin keeps everything it had and gains the protection permissions'
        );
        $this->assertSame(['devices.read'], $tenantSuperAdmin->permissions()->pluck('slug')->all(), 'other roles are not touched');
        $this->assertSame(5, DB::table('permission_role')->where('role_id', $superAdmin->id)->whereIn('permission_id', Permission::query()->whereIn('slug', self::SLUGS)->pluck('id'))->count(), 'no duplicate role links');
    }

    public function test_the_migration_restores_missing_permissions_on_an_install_that_predates_them(): void
    {
        $superAdmin = Role::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => null, 'name' => 'Super Admin', 'slug' => 'super-admin']);
        $ids = Permission::query()->whereIn('slug', self::SLUGS)->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        Permission::query()->whereIn('slug', self::SLUGS)->delete();
        $this->assertSame(0, Permission::query()->whereIn('slug', self::SLUGS)->count());

        $this->migration()->up();

        $this->assertSame(5, Permission::query()->whereIn('slug', self::SLUGS)->count());
        $this->assertEqualsCanonicalizing(self::SLUGS, $superAdmin->permissions()->pluck('slug')->all());
    }

    public function test_the_seeder_creates_the_permissions_and_gives_the_seeded_super_admin_all_of_them(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class); // seeding twice is safe

        $this->assertSame(5, Permission::query()->whereIn('slug', self::SLUGS)->count());
        $role = Role::query()->where('slug', 'super-admin')->firstOrFail();
        $this->assertEqualsCanonicalizing(self::SLUGS, $role->permissions()->whereIn('slug', self::SLUGS)->pluck('slug')->all());
        $admin = User::query()->where('email', 'admin@example.com')->firstOrFail();
        foreach (self::SLUGS as $slug) {
            $this->assertTrue($admin->hasPermission($slug), $slug);
        }
        $this->getJson('/api/v1/protection/overview', $this->bearer($admin))->assertOk();
    }

    public function test_the_rollback_removes_only_the_protection_permissions(): void
    {
        $other = Permission::query()->create(['id' => (string) Str::uuid(), 'name' => 'devices.read', 'slug' => 'devices.read']);

        $this->migration()->down();

        $this->assertSame(0, Permission::query()->whereIn('slug', self::SLUGS)->count());
        $this->assertNotNull(Permission::query()->find($other->id));
        $this->migration()->up();
        $this->assertSame(5, Permission::query()->whereIn('slug', self::SLUGS)->count());
    }

    public function test_roles_grant_exactly_the_slugs_they_contain(): void
    {
        $viewer = $this->makeUser(['protection.view']);
        $operator = $this->makeUser(['protection.view', 'protection.operate']);
        $none = $this->makeUser(['devices.read']);

        $this->assertTrue($viewer->hasPermission('protection.view'));
        $this->assertFalse($viewer->hasPermission('protection.operate'));
        $this->assertTrue($operator->hasPermission('protection.operate'));
        $this->assertFalse($operator->hasPermission('protection.manage'));
        $this->assertFalse($none->hasPermission('protection.view'));

        // The existing admin API still behaves as before for the unrelated slug.
        $this->getJson('/api/v1/admin/devices', $this->bearer($none))->assertOk();
        $this->getJson('/api/v1/admin/devices', $this->bearer($viewer))->assertStatus(403);
    }

    public function test_protection_job_types_cannot_be_created_through_the_generic_job_api(): void
    {
        $device = $this->makeDevice();
        $headers = $this->bearer($this->makeUser(['jobs.write', 'jobs.read']));

        foreach (['protection_set_mode', 'protection_engine_uninstall', 'protection_maintenance', 'protection_set_local_password', 'power_action', 'notify_users', 'wake_on_lan'] as $jobType) {
            $this->postJson('/api/v1/admin/jobs', ['job_type' => $jobType, 'payload' => ['mode' => 'thawed'], 'target_type' => 'device', 'target_id' => $device->id], $headers)
                ->assertStatus(403)
                ->assertJsonPath('code', 'protection_job_type_reserved');
        }
        $this->assertSame(0, DmsJob::query()->count());

        // Other job types are unaffected.
        $this->postJson('/api/v1/admin/jobs', ['job_type' => 'reconcile_software_inventory', 'payload' => ['full' => true], 'target_type' => 'device', 'target_id' => $device->id], $headers)->assertStatus(201);
    }
}
