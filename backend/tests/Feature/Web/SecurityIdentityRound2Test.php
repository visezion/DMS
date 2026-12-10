<?php

namespace Tests\Feature\Web;

use App\Http\Controllers\Web\Audit\AuditController;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Access\PermissionLabels;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Round 2 GUI findings: own password change, local account password strength, audit details, permission names. */
class SecurityIdentityRound2Test extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    private function profileUser(): User
    {
        return User::factory()->create(['password' => Hash::make('current-pass-123')]);
    }

    private function profileData(User $user, array $extra): array
    {
        return array_merge(['name' => $user->name, 'email' => $user->email], $extra);
    }

    public function test_changing_your_own_password_needs_the_current_password(): void
    {
        $user = $this->profileUser();
        $new = ['password' => 'a-much-better-pass-42', 'password_confirmation' => 'a-much-better-pass-42'];

        $this->actingAs($user)->post(route('admin.profile.update'), $this->profileData($user, $new))->assertSessionHasErrors('current_password');
        $this->actingAs($user)->post(route('admin.profile.update'), $this->profileData($user, $new + ['current_password' => 'wrong']))->assertSessionHasErrors('current_password');
        $this->assertTrue(Hash::check('current-pass-123', $user->fresh()->password));

        $this->actingAs($user)->post(route('admin.profile.update'), $this->profileData($user, $new + ['current_password' => 'current-pass-123']))->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('a-much-better-pass-42', $user->fresh()->password));
    }

    public function test_a_weak_new_password_is_refused_and_a_profile_save_without_one_needs_no_current_password(): void
    {
        $user = $this->profileUser();

        foreach (['12345678', 'short1', 'onlylettersonlyletters', 'aaaaaaaaaaaa'] as $weak) {
            $this->actingAs($user)->post(route('admin.profile.update'), $this->profileData($user, ['password' => $weak, 'password_confirmation' => $weak, 'current_password' => 'current-pass-123']))->assertSessionHasErrors('password');
        }
        $this->assertTrue(Hash::check('current-pass-123', $user->fresh()->password));

        $this->actingAs($user)->post(route('admin.profile.update'), $this->profileData($user, ['name' => 'Renamed Person']))->assertSessionHasNoErrors();
        $this->assertSame('Renamed Person', $user->fresh()->name);
        $this->actingAs($user)->get(route('admin.profile'))->assertOk()->assertSee('name="current_password"', false);
    }

    public function test_local_accounts_made_in_the_access_pages_need_a_strong_password(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $weak = ['name' => 'Weak Person', 'email' => 'weak@example.com', 'password' => '12345678', 'password_confirmation' => '12345678', 'is_active' => 1];
        $this->post(route('admin.access.users.create'), $weak)->assertSessionHasErrors('password');
        $this->assertNull(User::query()->where('email', 'weak@example.com')->first());

        $strong = ['password' => 'long-enough-pass-77', 'password_confirmation' => 'long-enough-pass-77'];
        $this->post(route('admin.access.users.create'), array_merge($weak, $strong))->assertSessionHasNoErrors();
        $created = User::query()->where('email', 'weak@example.com')->firstOrFail();

        $this->patch(route('admin.access.users.update', $created->id), ['display_name' => 'Weak Person', 'login_email' => 'weak@example.com', 'new_password' => '12345678', 'new_password_confirmation' => '12345678', 'is_active' => 1])->assertSessionHasErrors('new_password');
        $this->assertTrue(Hash::check('long-enough-pass-77', $created->fresh()->password));
    }

    public function test_the_audit_log_shows_details_and_explains_a_bad_date_filter(): void
    {
        $user = $this->makeUser(['audit.read']);
        $this->actingAs($user);
        app(\App\Services\AuditLogger::class)->log('policy.update.web', 'policy', 'p1', ['name' => 'Old name', 'api_token' => 'tok-should-not-show'], ['name' => 'New name'], $user->id);

        $this->get(route('admin.audit'))->assertOk()
            ->assertSee('Show details')->assertSee('New name')->assertSee('Old name')
            ->assertSee('[hidden]')->assertDontSee('tok-should-not-show')
            ->assertDontSee('data-audit-date-error', false);

        $this->get(route('admin.audit', ['from' => 'garbage']))->assertOk()->assertSee('data-audit-date-error', false)->assertSee('is not a valid date');
        $this->get(route('admin.audit', ['to' => '2026-13-45']))->assertOk()->assertSee('data-audit-date-error', false);
        $this->get(route('admin.audit', ['from' => '2026-12-10', 'to' => '2026-12-01']))->assertOk()->assertSee('is after the', false);
        $this->get(route('admin.audit', ['from' => '2026-12-01', 'to' => '2026-12-31']))->assertOk()->assertDontSee('data-audit-date-error', false);
        $this->assertSame(1, AuditLog::query()->count());
    }

    public function test_audit_details_mask_secret_looking_values(): void
    {
        $json = AuditController::pretty(['password' => 'x', 'nested' => ['client_secret' => 'y', 'name' => 'z']]);
        $this->assertStringNotContainsString('"x"', (string) $json);
        $this->assertStringNotContainsString('"y"', (string) $json);
        $this->assertStringContainsString('"z"', (string) $json);
        $this->assertNull(AuditController::pretty(null));
        $this->assertNull(AuditController::pretty([]));
    }

    public function test_permission_names_are_readable(): void
    {
        $this->assertSame('Manage Windows sign-in', PermissionLabels::label('identity.logon.manage'));
        $this->assertSame('Approve role rules', PermissionLabels::label('identity.roles.approve'));
        $this->assertSame('Reveal local administrator passwords', PermissionLabels::label('directory.laps.reveal'));
        $this->assertSame('Assign printers to computers', PermissionLabels::label('printing.deploy'));
        $this->assertNotNull(PermissionLabels::description('printing.manage'));
        $this->assertSame('View assets', PermissionLabels::label('assets.view'));
        $this->assertSame('Group Policy', PermissionLabels::group('gpo'));
    }

    public function test_every_permission_has_a_short_name_and_a_description_and_no_raw_key_in_the_help(): void
    {
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        foreach (\App\Models\Permission::query()->pluck('slug') as $slug) {
            $words = str_word_count(PermissionLabels::label((string) $slug));
            $this->assertGreaterThanOrEqual(2, $words, $slug.' has a one-word name');
            $this->assertLessThanOrEqual(5, $words, $slug.' has a long name');
            $this->assertNotEmpty(PermissionLabels::description((string) $slug), $slug.' has no description');
        }

        $help = (string) file_get_contents(resource_path('page-help/directory-access-settings.php'));
        $this->assertStringNotContainsString('access write permission', $help);
    }

    public function test_a_too_short_new_password_gets_a_clear_message_in_both_languages(): void
    {
        $user = $this->profileUser();
        $data = $this->profileData($user, ['password' => 'short1', 'password_confirmation' => 'short1', 'current_password' => 'current-pass-123']);

        $this->withSession(['locale' => 'en'])->actingAs($user)->post(route('admin.profile.update'), $data)->assertSessionHasErrors(['password' => 'The password field must be at least 12 characters.']);

        $this->withSession(['locale' => 'tr'])->actingAs($user)->post(route('admin.profile.update'), $data)->assertSessionHasErrors(['password' => 'Parola alanı en az 12 karakter olmalıdır.']);
    }

    public function test_schedule_and_blackout_name_errors_use_a_human_name(): void
    {
        try {
            app(\App\Services\Protection\Maintenance\BlackoutService::class)->create(['name' => ''], null);
            $this->fail('An empty name must be refused.');
        } catch (\App\Exceptions\ProtectionException $e) {
            $this->assertSame(['Enter a name of up to 160 characters.'], $e->errors['name']);
        }

        try {
            app(\App\Services\Protection\Maintenance\MaintenanceScheduleService::class)->create(['name' => ''], 1);
            $this->fail('An empty name must be refused.');
        } catch (\App\Exceptions\ProtectionException $e) {
            $this->assertSame(['Enter a name of up to 160 characters.'], $e->errors['name']);
        }
    }

    public function test_a_blackout_date_range_has_a_space_after_the_dash(): void
    {
        $view = (string) file_get_contents(resource_path('views/admin/protection/schedules.blade.php'));
        $this->assertStringContainsString('&ndash;</span> <span>', $view);
        $this->assertStringNotContainsString('&ndash;</span><span>', $view);
    }
}
