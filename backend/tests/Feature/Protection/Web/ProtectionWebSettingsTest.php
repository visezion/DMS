<?php

namespace Tests\Feature\Protection\Web;

use App\Models\AuditLog;
use App\Models\ControlPlaneSetting;
use App\Services\Protection\LocalPasswordService;
use App\Services\Protection\ProtectionSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

class ProtectionWebSettingsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    private const PASSWORD = 'correct horse battery staple';

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function form(array $overrides = []): array
    {
        return array_merge([
            'offline_after_minutes' => 20,
            'default_command_expiry_minutes' => 90,
            'max_maintenance_concurrency' => 30,
            'recovery_max_codes_per_device_per_hour' => 5,
            'event_retention_days' => 180,
            'artifact_base_url' => 'http://dms.school.test',
        ], $overrides);
    }

    public function test_the_settings_page_shows_the_stored_values_and_is_read_only_without_manage(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.manage']));
        $this->get(route('admin.protection.settings'))->assertOk()
            ->assertSee('name="offline_after_minutes" min="1" max="1440" value="15"', false)
            ->assertSee('Save settings')
            ->assertDontSee('require_distinct_approver', false)
            ->assertDontSee('A second person must approve');

        $this->actingAs($this->makeUser(['protection.view']));
        $html = $this->get(route('admin.protection.settings'))->assertOk()->getContent();
        $this->assertStringContainsString('Changing them needs the protection.manage permission', $html);
        $this->assertStringNotContainsString('Save settings', $html);
        $this->assertStringNotContainsString('Save password', $html);
        $this->assertSame(0, substr_count($html, 'name="password"'));
    }

    public function test_changing_the_settings_stores_them_and_writes_the_audit_entry(): void
    {
        $user = $this->makeUser(['protection.view', 'protection.manage']);
        $this->actingAs($user);

        $this->post(route('admin.protection.settings.update'), $this->form())->assertRedirect(route('admin.protection.settings'))->assertSessionHasNoErrors();

        $settings = app(ProtectionSettings::class);
        $this->assertSame(20, $settings->offlineAfterMinutes());
        $this->assertSame(90, $settings->defaultCommandExpiryMinutes());
        $this->assertSame(30, $settings->maxMaintenanceConcurrency());
        $this->assertSame(5, $settings->recoveryMaxCodesPerDevicePerHour());
        $this->assertSame(180, $settings->eventRetentionDays());
        $this->assertArrayNotHasKey('require_distinct_approver', $settings->all());
        $this->assertSame('http://dms.school.test', $settings->artifactBaseUrl());
        $audit = AuditLog::query()->where('action', 'protection.settings.update')->firstOrFail();
        $this->assertSame($user->id, (int) $audit->actor_user_id);
        $this->assertSame(15, $audit->before['offline_after_minutes']);
        $this->assertSame(20, $audit->after['offline_after_minutes']);

        // An empty URL clears the setting; a leftover distinct-approver field from an old form is ignored.
        $this->post(route('admin.protection.settings.update'), $this->form(['require_distinct_approver' => 1, 'artifact_base_url' => '']));
        $this->assertNull($settings->artifactBaseUrl());
    }

    public function test_out_of_range_settings_are_refused_with_field_errors_and_nothing_is_saved(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.manage']));

        $response = $this->from(route('admin.protection.settings'))->post(route('admin.protection.settings.update'), $this->form([
            'offline_after_minutes' => 0, 'default_command_expiry_minutes' => 2, 'max_maintenance_concurrency' => 501,
            'recovery_max_codes_per_device_per_hour' => 101, 'event_retention_days' => 3, 'artifact_base_url' => 'not a url',
        ]));

        $response->assertRedirect(route('admin.protection.settings'));
        $response->assertSessionHasErrors(['offline_after_minutes', 'default_command_expiry_minutes', 'max_maintenance_concurrency', 'recovery_max_codes_per_device_per_hour', 'event_retention_days', 'artifact_base_url']);
        $this->assertSame(15, app(ProtectionSettings::class)->offlineAfterMinutes());
        $this->assertSame(0, AuditLog::query()->where('action', 'protection.settings.update')->count());

        // A link to localhost is refused when it is saved, as the page says (GUI test).
        $this->post(route('admin.protection.settings.update'), $this->form(['artifact_base_url' => 'http://localhost:9304']))->assertSessionHasErrors('artifact_base_url');
        $this->post(route('admin.protection.settings.update'), $this->form(['artifact_base_url' => 'http://127.0.0.1']))->assertSessionHasErrors('artifact_base_url');
        $this->assertSame(0, AuditLog::query()->where('action', 'protection.settings.update')->count());
    }

    public function test_a_password_mismatch_is_shown_under_its_field_in_plain_words(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.manage']));
        $this->from(route('admin.protection.settings'))->post(route('admin.protection.settings.password'), ['password' => 'correct horse battery', 'password_confirmation' => 'something else entirely'])
            ->assertRedirect(route('admin.protection.settings'));

        $html = $this->get(route('admin.protection.settings'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<input id="cp-confirm"[^>]*>\s*<p class="pr-error">The two passwords do not match\.#', $html);
        $this->assertStringNotContainsString('something else entirely', $html);
    }

    public function test_changing_settings_needs_the_manage_permission(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.operate', 'protection.releases', 'protection.recovery']));

        $this->post(route('admin.protection.settings.update'), $this->form())->assertForbidden();
        $this->post(route('admin.protection.settings.password'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])->assertForbidden();
        $this->delete(route('admin.protection.settings.password.clear'))->assertForbidden();
        $this->assertSame(15, app(ProtectionSettings::class)->offlineAfterMinutes());
        $this->assertFalse(app(ProtectionSettings::class)->localPasswordMeta()['configured']);
    }

    public function test_the_console_password_is_hashed_and_never_stored_shown_or_remembered_in_plaintext(): void
    {
        $user = $this->makeUser(['protection.view', 'protection.manage']);
        $this->actingAs($user);

        $response = $this->post(route('admin.protection.settings.password'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]);

        $response->assertRedirect(route('admin.protection.settings'))->assertSessionHasNoErrors();
        $record = app(ProtectionSettings::class)->localPasswordRecord();
        $this->assertNotNull($record);
        $this->assertTrue(LocalPasswordService::verify(self::PASSWORD, $record['hash']));
        $this->assertStringStartsWith('pbkdf2-sha256$600000$', $record['hash']);

        // Not in the database, the session, the audit trail or any page.
        $this->assertStringNotContainsString(self::PASSWORD, json_encode(ControlPlaneSetting::query()->get()->toArray()));
        $this->assertStringNotContainsString(self::PASSWORD, json_encode(session()->all()));
        $this->assertStringNotContainsString(self::PASSWORD, json_encode(AuditLog::query()->get()->toArray()));
        $this->assertStringNotContainsString($record['hash'], json_encode(AuditLog::query()->get()->toArray()));
        $this->assertTrue(AuditLog::query()->where('action', 'protection.local_password.set')->exists());

        $page = $this->get(route('admin.protection.settings'))->assertOk()->assertSee('A console password is stored on the server.')->assertSee('data-password-status="configured"', false)->getContent();
        $this->assertStringNotContainsString(self::PASSWORD, $page);
        $this->assertStringNotContainsString($record['hash'], $page);
        $this->assertStringNotContainsString('pbkdf2-sha256$', $page);
        $this->assertStringContainsString('600,000 PBKDF2 iterations', $page);
    }

    public function test_the_password_form_uses_new_password_autocomplete_and_the_service_minimum(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.manage']));

        $html = $this->get(route('admin.protection.settings'))->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, 'autocomplete="new-password"'));
        $this->assertStringContainsString('minlength="'.LocalPasswordService::MIN_LENGTH.'"', $html);
        $this->assertStringContainsString('maxlength="'.LocalPasswordService::MAX_LENGTH.'"', $html);
        $this->assertMatchesRegularExpression('/<input id="cp-password" type="password" name="password"/', $html);
    }

    public function test_the_password_can_only_be_set_with_post_and_is_not_echoed_after_a_failure(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.manage']));

        $this->get('/admin/protection/settings/local-password')->assertStatus(405);
        $this->put('/admin/protection/settings/local-password', ['password' => self::PASSWORD])->assertStatus(405);

        $response = $this->from(route('admin.protection.settings'))->post(route('admin.protection.settings.password'), ['password' => self::PASSWORD, 'password_confirmation' => 'something else entirely']);
        $response->assertRedirect(route('admin.protection.settings'));
        $response->assertSessionHasErrors('password_confirmation', null, 'password');
        $this->assertFalse(app(ProtectionSettings::class)->localPasswordMeta()['configured']);
        $this->assertSame([], (array) session()->getOldInput(), 'nothing typed into the password form is remembered');
        $this->assertStringNotContainsString(self::PASSWORD, json_encode(session()->all()));

        $page = $this->get(route('admin.protection.settings'))->assertOk()->getContent();
        $this->assertStringNotContainsString(self::PASSWORD, $page);
        $this->assertStringNotContainsString('something else entirely', $page);
    }

    public function test_short_long_and_whitespace_padded_passwords_are_refused_without_being_stored(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.manage']));

        foreach (['short', str_repeat('x', 129)] as $password) {
            $this->from(route('admin.protection.settings'))
                ->post(route('admin.protection.settings.password'), ['password' => $password, 'password_confirmation' => $password])
                ->assertSessionHasErrors('password', null, 'password');
        }

        $this->from(route('admin.protection.settings'))
            ->post(route('admin.protection.settings.password'), ['password' => ' padded password ', 'password_confirmation' => ' padded password '])
            ->assertRedirect(route('admin.protection.settings'));
        $this->assertSame('validation_failed', session('protection_error')['code']);
        $this->assertFalse(app(ProtectionSettings::class)->localPasswordMeta()['configured']);
    }

    public function test_removing_the_password_clears_the_stored_hash_only(): void
    {
        $user = $this->makeUser(['protection.view', 'protection.manage']);
        $this->actingAs($user);
        app(LocalPasswordService::class)->set(self::PASSWORD, $user->id);
        $this->assertTrue(app(ProtectionSettings::class)->localPasswordMeta()['configured']);

        $this->delete(route('admin.protection.settings.password.clear'))->assertRedirect(route('admin.protection.settings'));

        $this->assertFalse(app(ProtectionSettings::class)->localPasswordMeta()['configured']);
        $this->assertTrue(AuditLog::query()->where('action', 'protection.local_password.cleared')->exists());
        $this->get(route('admin.protection.settings'))->assertOk()->assertSee('data-password-status="not-configured"', false)->assertSee('No console password is stored.');
    }

    public function test_the_page_states_what_the_operator_must_set_up(): void
    {
        $this->actingAs($this->makeUser(['protection.view']));

        $this->get(route('admin.protection.settings'))->assertOk()
            ->assertSee('php artisan migrate')
            ->assertSee('php artisan schedule:run')
            ->assertSee('every minute')
            ->assertSee('The native kernel driver is test-signed and lab only');
    }
}
