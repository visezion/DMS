<?php

namespace Tests\Feature\Web;

use App\Models\Role;
use App\Models\User;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Access Control > Users: the badge wall, with the classic cards, forms and dialogs kept (restyled) underneath. */
class ModernDeskAccessUsersTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function makeStaff(string $name, string $email, bool $mfa = false, bool $active = true): User
    {
        $user = User::query()->create(['name' => $name, 'email' => $email, 'password' => 'password', 'is_active' => $active]);
        $user->forceFill(['mfa_enabled' => $mfa, 'mfa_secret' => $mfa ? 'JBSWY3DPEHPK3PXP-SECRET' : null])->save();

        return $user;
    }

    public function test_every_user_is_a_badge_whose_forms_use_the_same_routes_and_fields_as_the_classic_page(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'Desk Staff', 'slug' => 'desk-staff', 'tenant_id' => null]);
        $other = $this->makeStaff('Ayse Demir', 'ayse@example.test', true);
        $other->roles()->sync([$role->id]);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.access.users'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-ub', $html);
        $this->assertStringContainsString('data-mu-desk="access-users"', $html);
        // One badge per account, each with its own edit and (for others) delete form.
        $this->assertSame(2, preg_match_all('/<article id="access-user-card-[^"]+" [^>]*data-ub /', $html));
        $this->assertStringContainsString('method="POST" action="'.route('admin.access.users.update', $other->id).'"', $html);
        $this->assertStringContainsString('<input type="hidden" name="_method" value="PATCH"', $html);
        $this->assertStringContainsString('name="display_name"', $html);
        $this->assertStringContainsString('name="login_email"', $html);
        $this->assertStringContainsString('name="new_password"', $html);
        $this->assertStringContainsString('name="role_ids[]" value="'.$role->id.'"', $html);
        // Delete keeps its confirmation, and the signed-in account has no delete form.
        $this->assertStringContainsString('action="'.route('admin.access.users.delete', $other->id).'" onsubmit="return confirm(', $html);
        $this->assertStringNotContainsString('action="'.route('admin.access.users.delete', $admin->id).'" onsubmit=', $html);
        $this->assertStringContainsString('data-ub-self', $html);
        // The create popup is the classic one, opened by the new header button.
        $this->assertStringContainsString('method="POST" action="'.route('admin.access.users.create').'"', $html);
        $this->assertStringContainsString('data-open-access-user-modal', $html);
        $this->assertStringContainsString('href="'.route('admin.access.roles').'"', $html);
        // The classic hero, tools and table are hidden in the modern view only.
        $this->assertStringContainsString('data-ub-classic', $html);
        $this->assertMatchesRegularExpression('/html\[data-ui="modern"\][^{]*\[data-ub-classic\][^{]*\[data-ub-table\] \{ display: none !important; \}/', $html);
    }

    public function test_the_lights_show_active_and_mfa_state_and_no_secret_is_printed(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->makeStaff('Ayse Demir', 'ayse@example.test', true);
        $this->makeStaff('Old Timer', 'old@example.test', false, false);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.access.users'))->assertOk()->getContent();

        $this->assertStringContainsString('data-ub-on="1"', $html);
        $this->assertStringContainsString('data-ub-on="0"', $html);
        $this->assertSame(1, preg_match_all('/class="mu-only mu-ub-mfa" data-on="1"/', $html));
        $this->assertStringContainsString('<span>MFA on</span>', $html);
        $this->assertStringContainsString('<span>MFA off</span>', $html);
        $this->assertStringNotContainsString('JBSWY3DPEHPK3PXP', $html);
        $this->assertStringNotContainsString('$2y$', $html);
    }

    public function test_user_text_is_escaped(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->makeStaff('<script>alert(1)</script>', 'x@example.test');

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.access.users'))->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_the_badge_wall_is_in_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->makeStaff('Ayse Demir', 'ayse@example.test', true);

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.access.users'))->assertOk()->getContent();

        $this->assertStringContainsString('Rozet duvarı', $tr);
        $this->assertStringContainsString('MFA açık', $tr);
        $this->assertStringContainsString('MFA kapalı', $tr);

        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.access.users'))->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')));
    }
}
