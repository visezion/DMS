<?php

namespace Tests\Feature\Web;

use App\Models\Role;
use App\Models\User;
use App\Services\Identity\DirectoryService;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Round 6 GUI findings (security and identity): release and policy messages, access flashes, directory texts, date filters. */
class SecurityIdentityRound6Test extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));
    }

    /** @param list<string> $ignore */
    private function untranslated(string $html, array $ignore = []): array
    {
        return app(UiTextLocalizer::class)->untranslated($html, 'tr', array_merge(['DMS', 'PC', 'LAB', 'Lab'], $ignore));
    }

    public function test_the_artifact_path_message_is_turkish(): void
    {
        $this->from(route('admin.protection.releases'))->post(route('admin.protection.releases.store'), ['version' => '9.9.9', 'artifact_path' => '../../.env']);
        $tr = $this->followingRedirects()->withSession(['locale' => 'tr'])->get(route('admin.protection.releases'))->getContent();

        $this->assertStringContainsString('storage/app/protection-engine-releases/ içindeki bir dosyayı göstermelidir.', $tr);
        $this->assertStringNotContainsString('Must point to', $tr);
        $this->assertStringContainsString('Paket yolu', $tr);
    }

    public function test_policy_validation_is_turkish_and_a_typed_key_stays_as_typed(): void
    {
        $this->from(route('admin.protection.policies'))->post(route('admin.protection.policies.validate'), ['config' => '{"mode":"zzz","unknown":1}']);
        $tr = $this->followingRedirects()->withSession(['locale' => 'tr'])->get(route('admin.protection.policies'))->getContent();

        $this->assertStringContainsString('Bilinmeyen workstation_protection ayarı &quot;unknown&quot;.', $tr);
        $this->assertStringContainsString('Bilinmeyen workstation_protection ayarı &quot;mode&quot;.', $tr);
        $this->assertStringNotContainsString('bilinmiyor', $tr);
        $this->assertStringNotContainsString('Unknown workstation_protection', $tr);
        $this->assertStringContainsString('<span class="pr-mono" translate="no">unknown</span>', $tr);
    }

    public function test_access_flash_messages_are_turkish(): void
    {
        $role = $this->withSession(['locale' => 'tr'])->followingRedirects()
            ->post(route('admin.access.roles.create'), ['name' => 'Lab helpers', 'slug' => 'lab-helpers'])->getContent();
        $this->assertStringContainsString('Rol oluşturuldu.', $role);
        $this->assertStringNotContainsString('Role created.', $role);

        $victim = User::factory()->create();
        $deleted = $this->withSession(['locale' => 'tr'])->followingRedirects()
            ->delete(route('admin.access.users.delete', $victim->id))->getContent();
        $this->assertStringContainsString('Kullanıcı silindi.', $deleted);
        $this->assertStringNotContainsString('User deleted.', $deleted);

        $other = User::factory()->create();
        $this->from(route('admin.access.users'))->patch(route('admin.access.users.update', $other->id), ['edited_user_id' => (string) $other->id, 'display_name' => '', 'login_email' => 'bad']);
        $failed = $this->followingRedirects()->withSession(['locale' => 'tr'])->get(route('admin.access.users'))->getContent();
        $this->assertStringContainsString('Kullanıcı güncellemesi kaydedilemedi.', $failed);

        $updated = $this->withSession(['locale' => 'tr'])->followingRedirects()
            ->patch(route('admin.access.users.update', $other->id), ['display_name' => 'Yeni Ad', 'login_email' => 'yeni@example.test', 'is_active' => '1'])->getContent();
        $this->assertStringNotContainsString('User updated.', $updated);
        $this->assertStringContainsString('Kullanıcı güncellendi.', $updated);
    }

    public function test_a_user_without_a_role_has_one_consistent_scope(): void
    {
        User::factory()->create(['tenant_id' => null]);
        $html = $this->withSession(['locale' => 'tr'])->get(route('admin.access.users'))->assertOk()->getContent();

        $this->assertStringNotContainsString('Platform Kullanıcıları', $html);
        $this->assertStringContainsString('Rolü olmayan kullanıcılar', $html);
        $this->assertStringNotContainsString('Kuruluş kullanıcıları', $html);
    }

    public function test_the_unit_parent_option_reads_naturally_in_turkish_and_english(): void
    {
        app(DirectoryService::class)->createOu('QA OU Ğ', null);

        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.directory.users.index'))->assertOk()->getContent();
        $this->assertStringContainsString('içinde', $tr);
        $this->assertStringNotContainsString('inside /', $tr);
        $this->assertMatchesRegularExpression('/>\s*\/?QA OU Ğ içinde/u', $tr);

        $en = $this->withSession(['locale' => 'en'])->get(route('admin.directory.users.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/inside \/?QA OU Ğ/u', $en);
    }

    public function test_a_refused_details_line_is_explained_in_turkish_and_kept_as_typed(): void
    {
        $person = app(DirectoryService::class)->createUser(['username' => 'ayse', 'display_name' => 'Ayşe', 'email' => 'ayse@example.test']);

        $this->from(route('admin.directory.users.show', $person->id))->post(route('admin.directory.users.update', $person->id), [
            'username' => 'ayse', 'display_name' => 'Ayşe', 'email' => 'ayse@example.test', 'custom_attributes' => 'Bölüm = İş',
        ]);
        $tr = $this->followingRedirects()->withSession(['locale' => 'tr'])->get(route('admin.directory.users.show', $person->id))->getContent();

        $this->assertMatchesRegularExpression('/Şu satırlar (&quot;|")ad = değer(&quot;|") biçiminde değil/', $tr);
        $this->assertStringContainsString('<span translate="no">Bölüm = İş</span>', $tr);
        $this->assertStringNotContainsString('These lines are not', $tr);
    }

    public function test_the_security_keys_help_names_the_turkish_button(): void
    {
        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.account.keys'))->assertOk()->getContent();

        $this->assertStringContainsString('Anahtar ekle', $tr);
        $this->assertStringContainsString('&quot;Anahtar ekle&quot; düğmesine basın', $tr);
        $this->assertStringNotContainsString('&quot;Add key&quot;', $tr);
    }

    public function test_audit_reports_every_invalid_date(): void
    {
        $html = $this->withSession(['locale' => 'en'])->get('/admin/audit?from=2026-13-45&to=abc')->assertOk()->getContent();
        $this->assertStringContainsString('The &quot;From&quot; date is not a valid date', $html);
        $this->assertStringContainsString('The &quot;To&quot; date is not a valid date', $html);

        $tr = $this->withSession(['locale' => 'tr'])->get('/admin/audit?from=2026-13-45&to=abc')->assertOk()->getContent();
        $this->assertStringContainsString('&quot;Başlangıç&quot; tarihi geçerli bir tarih değil', $tr);
        $this->assertStringContainsString('&quot;Bitiş&quot; tarihi geçerli bir tarih değil', $tr);
    }

    public function test_logon_activity_says_so_when_the_range_is_reversed_or_a_date_is_bad(): void
    {
        $en = $this->get('/admin/identity/logon/activity?from=2026-12-31T10:00&to=2026-12-01T10:00')->assertOk()->getContent();
        $this->assertStringContainsString('data-logon-filter-errors', $en);
        $this->assertStringContainsString('is before the &quot;From&quot; date', $en);
        $this->assertStringContainsString('value="2026-12-01T10:00"', $en);

        $tr = $this->withSession(['locale' => 'tr'])->get('/admin/identity/logon/activity?from=abc&to=xyz')->assertOk()->getContent();
        $this->assertStringContainsString('&quot;Başlangıç&quot; tarihi geçerli bir tarih değil', $tr);
        $this->assertStringContainsString('&quot;Bitiş&quot; tarihi geçerli bir tarih değil', $tr);

        $reversed = $this->withSession(['locale' => 'tr'])->get('/admin/identity/logon/activity?from=2026-12-31T10:00&to=2026-12-01T10:00')->assertOk()->getContent();
        $this->assertStringContainsString('önce olduğu için', $reversed);
    }

    public function test_logon_activity_to_only_filter_is_applied_without_a_false_range_error(): void
    {
        $page = $this->get('/admin/identity/logon/activity?from=&to=2026-12-01T10:00')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-logon-filter-errors', $page);
        $this->assertStringNotContainsString('is before the &quot;From&quot; date', $page);
        $this->assertStringContainsString('value="2026-12-01T10:00"', $page);

        $absent = $this->get('/admin/identity/logon/activity?to=2026-12-01T10:00')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-logon-filter-errors', $absent);
    }
}
