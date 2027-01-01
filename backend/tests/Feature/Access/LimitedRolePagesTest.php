<?php

namespace Tests\Feature\Access;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\Navigation\DeniedRoutes;
use App\Support\Navigation\NavContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Pages for limited roles (found by the end-to-end test of users and roles): no link or button that only ends in
 * "Access denied", a disabled user is signed out and told why, and the 403 page says no bare "Forbidden".
 */
class LimitedRolePagesTest extends TestCase
{
    use RefreshDatabase;

    /** @param list<string> $slugs */
    private function userWith(array $slugs, string $roleSlug = 'limited'): User
    {
        $user = User::query()->create(['name' => 'Limited', 'email' => $roleSlug.'@example.com', 'password' => 'password123456', 'is_active' => true]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => ucfirst($roleSlug), 'slug' => $roleSlug]);
        $ids = [];
        foreach ($slugs as $slug) {
            $ids[] = (Permission::query()->where('slug', $slug)->first() ?? Permission::query()->create(['id' => (string) Str::uuid(), 'name' => $slug, 'slug' => $slug]))->id;
        }
        $role->permissions()->sync($ids);
        $user->roles()->sync([$role->id]);

        return $user;
    }

    /** @param list<array{0:string,1:string,2:int}> $rows */
    private function deniedFor(array $rows, string $method, string $path): bool
    {
        foreach ($rows as [$methods, $regex, $denied]) {
            if (in_array($method, explode('|', $methods), true) && preg_match('#'.str_replace('#', '\#', $regex).'#', $path) === 1) {
                return $denied === 1;
            }
        }

        return false;
    }

    public function test_super_admin_gets_no_denied_list_and_no_guard_script(): void
    {
        $this->actingAs($this->userWith([], 'super-admin'));

        $this->assertSame([], DeniedRoutes::forContext(NavContext::forRequest()));
        $this->get('/admin')->assertOk()->assertDontSee('data-perm-guard', false);
    }

    public function test_read_only_user_gets_write_routes_denied_and_read_routes_allowed(): void
    {
        $this->actingAs($this->userWith(['devices.read', 'groups.read', 'policies.read']));
        $rows = DeniedRoutes::forContext(NavContext::forRequest());
        $device = (string) Str::uuid();
        $group = (string) Str::uuid();

        $this->assertTrue($this->deniedFor($rows, 'GET', '/admin/enroll-devices'));
        $this->assertTrue($this->deniedFor($rows, 'DELETE', '/admin/devices/'.$device));
        $this->assertTrue($this->deniedFor($rows, 'POST', '/admin/devices/'.$device.'/reenroll'));
        $this->assertTrue($this->deniedFor($rows, 'POST', '/admin/groups'));
        $this->assertTrue($this->deniedFor($rows, 'GET', '/admin/agent'));
        // Super Admin only pages (checked in their controllers) count as denied through their menu entries.
        $this->assertTrue($this->deniedFor($rows, 'GET', '/admin/security-hardening'));
        $this->assertTrue($this->deniedFor($rows, 'GET', '/admin/access/users'));

        $this->assertFalse($this->deniedFor($rows, 'GET', '/admin/devices'));
        $this->assertFalse($this->deniedFor($rows, 'GET', '/admin/devices/'.$device));
        $this->assertFalse($this->deniedFor($rows, 'GET', '/admin/groups/'.$group));
        $this->assertFalse($this->deniedFor($rows, 'GET', '/admin/policies'));
        $this->assertFalse($this->deniedFor($rows, 'POST', '/admin/logout'));
    }

    public function test_settings_pages_that_check_permissions_in_their_controller_are_denied_too(): void
    {
        $this->actingAs($this->userWith(['backup.view']));
        $rows = DeniedRoutes::forContext(NavContext::forRequest());

        $this->assertTrue($this->deniedFor($rows, 'GET', '/admin/backups/endpoints'));
        $this->assertFalse($this->deniedFor($rows, 'GET', '/admin/backups'));
    }

    public function test_every_denied_pattern_is_a_valid_javascript_style_regex(): void
    {
        $this->actingAs($this->userWith([]));
        $rows = DeniedRoutes::forContext(NavContext::forRequest());

        $this->assertNotEmpty($rows);
        foreach ($rows as [$methods, $regex]) {
            $this->assertNotSame('', $methods);
            $this->assertStringStartsWith('^/admin', $regex);
            $this->assertNotFalse(@preg_match('#'.str_replace('#', '\#', $regex).'#', '/admin'), $regex);
        }
    }

    public function test_overview_offers_no_link_a_user_without_permissions_cannot_open(): void
    {
        $this->actingAs($this->userWith([]));

        $html = $this->get('/admin')->assertOk()->assertSee('data-perm-guard', false)->getContent();

        $this->assertStringNotContainsString('href="'.route('admin.agent').'"', $html);
        $this->assertStringNotContainsString('href="'.route('admin.security-hardening').'"', $html);
    }

    public function test_agent_delivery_stays_on_the_overview_for_users_who_may_open_it(): void
    {
        $this->actingAs($this->userWith(['jobs.write']));

        $this->assertStringContainsString('href="'.route('admin.agent').'"', $this->get('/admin')->assertOk()->getContent());
    }

    public function test_a_disabled_user_who_is_signed_in_is_signed_out_and_told_why(): void
    {
        $user = $this->userWith(['devices.read']);
        $this->actingAs($user);
        $user->forceFill(['is_active' => false])->save();

        $this->get('/admin/devices')->assertRedirect(route('admin.login'))->assertSessionHasErrors(['email' => 'Account is disabled.']);
        $this->assertGuest('web');
        $this->getJson('/admin/devices')->assertStatus(401);
    }

    public function test_the_403_page_shows_no_bare_forbidden(): void
    {
        $this->actingAs($this->userWith([]));

        $response = $this->get('/admin/devices')->assertForbidden();
        $response->assertSee('Access denied');
        $response->assertDontSee('data-error-detail', false);
    }

    public function test_a_first_visit_follows_the_browser_language_and_a_chosen_language_wins(): void
    {
        $this->get('/admin/login', ['Accept-Language' => 'tr-TR,tr;q=0.9,en;q=0.8'])->assertOk()->assertCookie('dms_locale', 'tr', false);
        $this->get('/admin/login', ['Accept-Language' => 'de-DE,de;q=0.9'])->assertOk()->assertCookie('dms_locale', config('app.locale', 'en'), false);
        $this->withUnencryptedCookie('dms_locale', 'en')->get('/admin/login', ['Accept-Language' => 'tr-TR'])->assertOk()->assertCookieMissing('dms_locale');
    }
}
