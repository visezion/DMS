<?php

namespace Tests\Feature\Backup;

use App\Models\Backup\ConfigVersion;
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

/** Multi-tenant mode: server backups are platform-only; configuration versions and endpoint backup stay inside their organisation. */
class BackupTenancyTest extends TestCase
{
    use ForcesMultiTenantMode;
    use RefreshDatabase;

    private function user(?Tenant $tenant, array $permissions): User
    {
        $user = User::query()->create(['name' => 'U', 'email' => Str::lower(Str::random(10)).'@example.com', 'password' => 'password', 'is_active' => true, 'tenant_id' => $tenant?->id]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => $tenant?->id, 'name' => 'r'.Str::random(5), 'slug' => 'r-'.Str::lower(Str::random(8))]);
        foreach ($permissions as $slug) {
            $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug])->id]);
        }
        $user->roles()->sync([$role->id]);

        return $user->refresh();
    }

    public function test_a_tenant_user_cannot_open_or_run_server_backups_even_with_the_permission(): void
    {
        $a = Tenant::query()->create(['name' => 'Org A', 'slug' => 'org-a', 'status' => 'active']);
        $tenantUser = $this->user($a, ['backup.view', 'backup.manage']);

        $this->actingAs($tenantUser)->get(route('admin.backups.index'))->assertForbidden();
        $this->actingAs($tenantUser)->post(route('admin.backups.run'))->assertForbidden();
        $this->assertSame(0, \App\Models\Backup\BackupRun::query()->count());
    }

    public function test_configuration_versions_of_one_organisation_are_invisible_to_another(): void
    {
        $a = Tenant::query()->create(['name' => 'Org A', 'slug' => 'org-a', 'status' => 'active']);
        $b = Tenant::query()->create(['name' => 'Org B', 'slug' => 'org-b', 'status' => 'active']);
        $policy = Tenancy::runForTenant($a, fn () => Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Secret policy of A', 'slug' => 'a-pol', 'category' => 'security', 'status' => 'active']));
        $versionId = Tenancy::runForTenant($a, fn () => ConfigVersion::query()->where('entity_id', $policy->id)->value('id'));
        $this->assertNotNull($versionId);

        $userB = $this->user($b, ['config.history.view', 'config.history.rollback', 'policies.write']);
        $this->actingAs($userB)->get(route('admin.config-history.index'))->assertOk()->assertDontSee('Secret policy of A');
        $this->actingAs($userB)->post(route('admin.config-history.rollback', ['id' => $versionId]))->assertNotFound();

        $userA = $this->user($a, ['config.history.view']);
        $this->actingAs($userA)->get(route('admin.config-history.index'))->assertOk()->assertSee('Secret policy of A');
    }
}
