<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ActsAsPlatformInTests;
use Tests\Support\ForcesMultiTenantMode;
use Tests\TestCase;

/** Modern view, SaaS dashboard: the tenant skyline, with the classic fleet table kept underneath. (These routes exist only in multi-tenant mode.) */
class ModernDeskSaasDashboardTest extends TestCase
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

    private function makeDeviceFor(Tenant $tenant, bool $online): void
    {
        Device::query()->create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'hostname' => 'PC-'.strtoupper(Str::random(6)),
            'os_name' => 'Windows 11',
            'os_version' => '10.0.26100',
            'agent_version' => '2.0.0',
            'status' => $online ? 'online' : 'offline',
            'last_seen_at' => $online ? now() : now()->subDay(),
            'tags' => [],
        ]);
    }

    public function test_every_tenant_is_a_building_sized_by_its_devices_and_lit_by_the_online_ones(): void
    {
        $admin = $this->platformAdmin();
        $big = $this->makeTenant('Acme Corp', 'acme-corp');
        $paused = $this->makeTenant('Dormant Ltd', 'dormant', 'inactive');
        foreach ([true, true, false, false] as $online) {
            $this->makeDeviceFor($big, $online);
        }

        $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en', 'active_tenant_id' => $big->id])->get(route('admin.saas.dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-sk', $html);
        $this->assertStringContainsString('data-mu-desk="saas-dashboard"', $html);
        $this->assertSame(2, preg_match_all('/<li class="mu-sk-b" /', $html));
        $this->assertSame(1, preg_match_all('/<li class="mu-sk-b"[^>]*data-state="active"/', $html));
        $this->assertSame(1, preg_match_all('/<li class="mu-sk-b"[^>]*data-state="paused"/', $html));
        // The active context building carries the beam and flag marker; exactly the 2 online devices are lit windows.
        $this->assertSame(1, preg_match_all('/<li class="mu-sk-b"[^>]*data-ctx="1"/', $html));
        $this->assertSame(2, preg_match_all('/<i class="is-lit" ?><\/i>/', $html));
        $this->assertStringContainsString('<span class="mu-sk-count" translate="no">4</span>', $html);
        // The totals are the horizon.
        $this->assertStringContainsString('class="mu-sk-ground"', $html);
        // The panel keeps the classic forms and links: Switch Context only for an active tenant that is not the current context.
        $this->assertStringNotContainsString('action="'.route('admin.saas.tenants.switch', $big->id).'"', $html.'');
        $this->assertStringContainsString('action="'.route('admin.saas.tenants.switch.platform').'"', $html);
        $this->assertStringContainsString('href="'.route('admin.saas.tenants').'#tenant-'.$paused->id.'"', $html);
        $this->assertStringContainsString('data-sk-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-sk-classic] { display: none !important; }', $html);
    }

    public function test_the_switch_context_form_is_the_classic_one_for_an_active_tenant(): void
    {
        $admin = $this->platformAdmin();
        $tenant = $this->makeTenant('Acme Corp', 'acme-corp');

        $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get(route('admin.saas.dashboard'))->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, 'action="'.route('admin.saas.tenants.switch', $tenant->id).'"'));
        $this->assertSame(0, preg_match_all('/<li class="mu-sk-b"[^>]*data-ctx="1"/', $html));
    }

    public function test_tenant_text_is_escaped_and_the_empty_sky_points_to_tenant_management(): void
    {
        $admin = $this->platformAdmin();

        $empty = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get(route('admin.saas.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('class="mu-sk-empty"', $empty);
        $this->assertStringContainsString('href="'.route('admin.saas.tenants').'"', $empty);

        $this->makeTenant('<script>alert(1)</script>', 'xss');
        $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get(route('admin.saas.dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_the_skyline_is_in_turkish(): void
    {
        $admin = $this->platformAdmin();
        $tenant = $this->makeTenant('Acme Corp', 'acme-corp');
        $this->makeDeviceFor($tenant, true);

        $tr = (string) $this->actingAs($admin)->withSession(['locale' => 'tr'])->get(route('admin.saas.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('Kiracı silueti', $tr);
        $this->assertStringContainsString('Cihaz çevrimiçi', $tr);
        $this->assertStringContainsString('Bağlamı değiştir', $tr);

        $en = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get(route('admin.saas.dashboard'))->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')));
    }
}
