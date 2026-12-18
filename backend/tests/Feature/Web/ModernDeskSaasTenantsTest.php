<?php

namespace Tests\Feature\Web;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ActsAsPlatformInTests;
use Tests\Support\ForcesMultiTenantMode;
use Tests\TestCase;

/** Modern view, SaaS tenants: the departures board, with the classic forms kept (restyled). (These routes exist only in multi-tenant mode.) */
class ModernDeskSaasTenantsTest extends TestCase
{
    use ActsAsPlatformInTests;
    use ForcesMultiTenantMode;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // A default tenant can already exist when other tests ran first in the same process; these tests count tenants.
        Tenant::query()->delete();
    }

    private function platformAdmin(): User
    {
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'Super Admin', 'slug' => 'super-admin', 'tenant_id' => null]);
        $user = User::query()->create(['name' => 'Platform Admin', 'email' => 'platform-admin@example.com', 'password' => 'password', 'tenant_id' => null]);
        $user->roles()->sync([$role->id]);

        return $user;
    }

    private function makeTenant(string $name, string $slug, string $status = 'active'): Tenant
    {
        return Tenant::query()->create(['id' => (string) Str::uuid(), 'name' => $name, 'slug' => $slug, 'status' => $status]);
    }

    public function test_each_tenant_is_a_board_row_with_split_flap_tiles_and_the_classic_forms(): void
    {
        $admin = $this->platformAdmin();
        $a = $this->makeTenant('Acme Corp', 'acme-corp');
        $b = $this->makeTenant('Dormant Ltd', 'dormant', 'inactive');

        $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get(route('admin.saas.tenants'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-bd', $html);
        $this->assertStringContainsString('data-mu-desk="saas-tenants"', $html);
        $this->assertSame(2, preg_match_all('/<tr id="tenant-[^"]+" data-bd-row /', $html));
        $this->assertSame(1, preg_match_all('/<tr [^>]*data-bd-state="hold"/', $html));
        // Name and state are on tiles; the real text stays for screen readers.
        $this->assertStringContainsString('<i style="--c: 0">A</i><i style="--c: 1">C</i><i style="--c: 2">M</i><i style="--c: 3">E</i>', $html);
        $this->assertStringContainsString('<i style="--c: 0">I</i><i style="--c: 1">N</i><i style="--c: 2">A</i>', $html);
        $this->assertStringContainsString('data-bd-plain', $html);
        // Forms: create, switch, update, and the user assignment use the classic routes and field names.
        $this->assertStringContainsString('method="POST" action="'.route('admin.saas.tenants.create').'"', $html);
        $this->assertStringContainsString('action="'.route('admin.saas.tenants.update', $a->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.saas.tenants.switch', $a->id).'"', $html);
        $this->assertStringNotContainsString('action="'.route('admin.saas.tenants.switch', $b->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.saas.users.tenant.assign').'"', $html);
        $this->assertStringContainsString('<input type="hidden" name="_method" value="PATCH"', $html);
        $this->assertStringContainsString('name="slug"', $html);
        $this->assertStringContainsString('name="status"', $html);
        $this->assertStringContainsString('name="tenant_id"', $html);
        $this->assertStringContainsString('action="'.route('admin.saas.tenants.switch.platform').'"', $html);
        $this->assertStringContainsString('href="'.route('admin.saas.dashboard').'"', $html);
    }

    public function test_tenant_text_is_escaped_on_the_tiles_and_in_the_rows(): void
    {
        $admin = $this->platformAdmin();
        $this->makeTenant('<script>alert(1)</script>', 'xss');

        $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get(route('admin.saas.tenants'))->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('<i style="--c: 0">&lt;</i>', $html);
    }

    public function test_the_board_is_in_turkish(): void
    {
        $admin = $this->platformAdmin();
        $this->makeTenant('Acme Corp', 'acme-corp');

        $tr = (string) $this->actingAs($admin)->withSession(['locale' => 'tr'])->get(route('admin.saas.tenants'))->assertOk()->getContent();
        $this->assertStringContainsString('Kalkışlar', $tr);
        $this->assertStringContainsString('Yerel saat', $tr);
        $this->assertStringContainsString('Kiracı oluştur', $tr);

        $en = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get(route('admin.saas.tenants'))->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')));

    }

    public function test_with_no_tenants_the_board_is_empty_and_the_create_form_is_there(): void
    {
        $html = (string) $this->actingAs($this->platformAdmin())->withSession(['locale' => 'en'])->get(route('admin.saas.tenants'))->assertOk()->getContent();

        $this->assertStringContainsString('<h2>Departures</h2>', $html);
        $this->assertStringContainsString('Use the form above to create the first tenant.', $html);
        $this->assertStringNotContainsString('data-bd-row', $html);
        $this->assertStringContainsString('method="POST" action="'.route('admin.saas.tenants.create').'"', $html);
    }
}
