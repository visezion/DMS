<?php

namespace Tests\Feature\Web;

use App\Services\AuditLogger;
use App\Models\Role;
use App\Models\User;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Round 3 GUI findings (security and identity): array query values, Turkish texts, password errors, hardening percentages. */
class SecurityIdentityRound3Test extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->admin = $this->grantSuperAdmin(User::factory()->create(['password' => Hash::make('current-pass-123')]));
        $this->actingAs($this->admin);
    }

    private function tr(string $english): string
    {
        return app(UiTextLocalizer::class)->translatePlain($english, 'tr')['text'];
    }

    public function test_array_query_values_never_cause_a_server_error(): void
    {
        $this->get('/admin/audit?action[]=x&from[]=x&to[]=y&user[]=1')->assertOk();
        $this->get('/admin/protection/events?type[]=x&from[]=1&search[]=a&device_id[]=b')->assertOk();
        $this->get('/admin/protection/devices?search[]=x&sort[]=y&volume[]=C')->assertOk();
    }

    public function test_the_english_word_of_the_pagination_line_is_turkish_on_the_audit_page(): void
    {
        $this->assertSame('Toplam 9 sonuçtan 1-5 arası gösteriliyor', $this->tr('Showing 1 to 5 of 9 results'));
        $this->assertSame('Toplam 9 sonuçtan 0 gösteriliyor', $this->tr('Showing 0 of 9 results'));
    }

    public function test_audit_object_types_read_as_words_in_both_languages(): void
    {
        app(AuditLogger::class)->log('ring.create', 'patch_ring', '1');
        app(AuditLogger::class)->log('group.create', 'device_group', '2');

        $en = $this->get('/admin/audit')->assertOk()->getContent();
        $this->assertStringContainsString('patch ring', $en);
        $this->assertStringContainsString('device group', $en);

        $tr = $this->withSession(['locale' => 'tr'])->get('/admin/audit')->assertOk()->getContent();
        $this->assertStringContainsString('yama halkası', $tr);
        $this->assertStringContainsString('cihaz grubu', $tr);
    }

    public function test_delete_confirmations_for_roles_and_users_are_turkish_and_keep_the_name(): void
    {
        $this->assertSame('Rol "QA Role" silinsin mi? Bu işlem rolü atanmış tüm kullanıcılardan kaldırır.', $this->tr('Delete role "QA Role"? This removes it from all assigned users.'));
        $this->assertSame('Kullanıcı "qa1@sandbox.test" silinsin mi? Bu işlem erişimini hemen kaldırır.', $this->tr('Delete user "qa1@sandbox.test"? This removes their access immediately.'));

        Role::query()->create(['name' => 'QA Role', 'slug' => 'qa-role']);
        $html = $this->withSession(['locale' => 'tr'])->get(route('admin.access.roles'))->assertOk()->getContent();
        $this->assertStringContainsString('Rol &quot;QA Role&quot; silinsin mi?', $html);
        $this->assertStringNotContainsString('This removes it from all assigned users', $html);
    }

    public function test_the_percent_sign_and_decimals_follow_the_language_on_security_hardening(): void
    {
        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.security-hardening'))->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('/>\s*\d+%\s*</', $tr);
        $this->assertMatchesRegularExpression('/>\s*%\d+\s*</', $tr);
        $this->assertDoesNotMatchRegularExpression('/\d+\.\d+%/', $tr);
        $this->assertMatchesRegularExpression('/Uyarı oranı: %\d+(,\d+)?/', $tr);
        $this->assertStringNotContainsString('sertleştir', mb_strtolower($tr));
    }

    public function test_the_daily_events_heading_keeps_the_number_and_the_date_in_order(): void
    {
        $this->assertSame('Son 30 gün, 2026-12-10 tarihine kadar', $this->tr('Last 30 days, up to 2026-12-10'));
        $this->assertSame('Son 1 gün, 2026-12-10 tarihine kadar', $this->tr('Last 1 day, up to 2026-12-10'));
    }

    public function test_password_errors_of_the_profile_form_show_beside_the_password_fields_not_in_the_mfa_card(): void
    {
        $response = $this->from(route('admin.profile'))->post(route('admin.profile.update'), [
            '_form' => 'profile', 'name' => $this->admin->name, 'email' => $this->admin->email,
            'password' => 'abc1', 'password_confirmation' => 'abc1', 'current_password' => 'current-pass-123',
        ]);
        $response->assertSessionHasErrors('password');

        $html = $this->followingRedirects()->get(route('admin.profile'))->getContent();
        $position = strpos($html, 'id="profile-password-error"');
        $this->assertNotFalse($position, 'the error sits next to the new password field');
        $this->assertLessThan(strpos($html, 'Setup Secret'), $position);
        $this->assertSame(1, substr_count($html, 'id="profile-password-error"'));
    }

    public function test_the_mfa_forms_keep_their_own_password_error_in_the_mfa_card(): void
    {
        $this->from(route('admin.profile'))->post(route('admin.profile.mfa.disable'), ['password' => ''])->assertSessionHasErrors('password');

        $html = $this->followingRedirects()->get(route('admin.profile'))->getContent();
        $this->assertStringNotContainsString('id="profile-password-error"', $html);
    }

    public function test_texts_of_the_protection_result_the_group_button_and_the_validator_are_turkish(): void
    {
        $this->assertSame('Teslimat için kuyruğa alındı', $this->tr('Queued for delivery'));
        $this->assertSame('3 seçili', $this->tr('3 selected'));
        $this->assertSame('Grubu sil', $this->tr('Delete group'));
        $this->assertSame('Yapılandırma geçerli değil.', $this->tr('The configuration is not valid.'));
        $this->assertSame('Sürüm dosyası', $this->tr('Artifact'));
        $this->assertSame('%33', $this->tr('33%'));
    }

    public function test_the_release_form_lists_the_version_problem_together_with_the_missing_file(): void
    {
        $response = $this->post(route('admin.protection.releases.store'), ['version' => '', 'channel' => 'stable', 'platform' => 'win-x64']);

        $response->assertRedirect();
        $errors = session('protection_error')['errors'] ?? [];
        $this->assertArrayHasKey('version', $errors);
        $this->assertArrayHasKey('artifact', $errors);
    }

    public function test_the_policy_validator_hides_the_experimental_notice_until_the_provider_is_chosen_and_shows_no_raw_codes(): void
    {
        $html = $this->get(route('admin.protection.policies'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/class="hidden [^"]*"[^>]*data-vhdx-policy-notice/', $html);

        $this->post(route('admin.protection.policies.validate'), ['config' => '{bad'])->assertRedirect();
        $html = $this->withSession(['locale' => 'tr'])->followingRedirects()->get(route('admin.protection.policies'))->getContent();
        $this->assertStringNotContainsString('invalid_json</span>', $html);
    }

    public function test_event_types_read_as_words(): void
    {
        $html = $this->withSession(['locale' => 'tr'])->get(route('admin.protection.events'))->assertOk()->getContent();

        $this->assertStringContainsString('Komut tamamlandı', $html);
        $this->assertStringContainsString('Bakım penceresi kaçırıldı', $html);
        $this->assertStringNotContainsString('>maintenance_window_missed<', $html);
    }

    public function test_the_release_notes_have_no_raw_capability_key(): void
    {
        $html = $this->get(route('admin.protection.releases'))->assertOk()->getContent();

        $this->assertStringNotContainsString('system_volume', $html);
        $this->assertStringNotContainsString('Phase 6', $html);
    }
}
