<?php

namespace Tests\Feature\Web;

use App\Models\Permission;
use App\Models\Role;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Access Control > Roles: the keycards, with the classic permission checkboxes, forms and dialogs kept (restyled) underneath. */
class ModernDeskAccessRolesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function makePermission(string $slug): Permission
    {
        return Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug]);
    }

    public function test_every_role_is_a_keycard_with_its_permissions_grouped_by_area(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $a = $this->makePermission('devices.read');
        $b = $this->makePermission('devices.write');
        $c = $this->makePermission('assets.view');
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab Operator', 'slug' => 'lab-operator', 'description' => 'Runs the lab.', 'tenant_id' => null]);
        $role->permissions()->sync([$a->id, $b->id, $c->id]);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.access.roles'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-kc', $html);
        $this->assertStringContainsString('data-mu-desk="access-roles"', $html);
        $this->assertSame(2, preg_match_all('/<article [^>]*data-kc[ >]/', $html));
        $this->assertSame(1, preg_match_all('/data-kc-master/', $html) > 0 ? 1 : 0);
        // The chips are grouped by area and use the readable permission names.
        $this->assertStringContainsString('class="mu-kc-area__name"', $html);
        $this->assertStringContainsString('<span class="mu-kc-pill">View devices</span>', $html);
        $this->assertStringContainsString('<span class="mu-kc-pill">Change devices</span>', $html);
        $this->assertStringContainsString('<span class="mu-kc-pill">View assets</span>', $html);
        // The master role is one card of full access and has no delete form.
        $this->assertStringContainsString('Full access to everything', $html);
        // The real permission checkboxes, the update form and the delete confirmation are the classic ones.
        $this->assertStringContainsString('method="POST" action="'.route('admin.access.roles.permissions.update', $role->id).'"', $html);
        $this->assertStringContainsString('<input type="hidden" name="_method" value="PATCH"', $html);
        $this->assertStringContainsString('name="permission_ids[]" value="'.$a->id.'"', $html);
        $this->assertStringContainsString('action="'.route('admin.access.roles.delete', $role->id).'" onsubmit="return confirm(', $html);
        $this->assertStringContainsString('method="POST" action="'.route('admin.access.roles.create').'"', $html);
        $this->assertStringContainsString('name="slug"', $html);
        $this->assertStringContainsString('id="access-roles-create-toggle"', $html);
        $this->assertStringContainsString('href="'.route('admin.access.users').'"', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-kc-classic], html[data-ui="modern"] [data-kc-caption] { display: none !important; }', $html);
    }

    public function test_role_text_is_escaped(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        Role::query()->create(['id' => (string) Str::uuid(), 'name' => '<script>alert(1)</script>', 'slug' => 'xss-role', 'description' => '</p><script>alert(2)</script>', 'tenant_id' => null]);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.access.roles'))->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<script>alert(2)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_a_role_without_permissions_says_so(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'Empty Role', 'slug' => 'empty-role', 'tenant_id' => null]);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.access.roles'))->assertOk()->getContent();

        $this->assertStringContainsString('No permissions yet', $html);
    }

    public function test_the_keycards_are_in_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $a = $this->makePermission('devices.read');
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab Operator', 'slug' => 'lab-operator', 'tenant_id' => null]);
        $role->permissions()->sync([$a->id]);

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.access.roles'))->assertOk()->getContent();

        $this->assertStringContainsString('Anahtar kartlar', $tr);
        $this->assertStringContainsString('Her şeye tam erişim', $tr);

        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.access.roles'))->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')));
    }
}
