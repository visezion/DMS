<?php

namespace Tests\Feature\Web;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Identity\DirectoryService;
use App\Support\Protection\ProtectionFormat;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Round 5 GUI findings (security and identity): pagination text, group page, add person form, release errors. */
class SecurityIdentityRound5Test extends TestCase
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

    public function test_the_pagination_line_is_one_turkish_sentence_on_every_paginated_page(): void
    {
        for ($i = 0; $i < 80; $i++) {
            app(AuditLogger::class)->log('test.event'.$i, 'user', (string) $i);
        }

        $tr = $this->withSession(['locale' => 'tr'])->get('/admin/audit?page=9999')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/Toplam \d+ sonuçtan 0 gösteriliyor/u', $tr);
        $this->assertStringNotContainsString('Showing', $tr);

        $first = $this->withSession(['locale' => 'tr'])->get('/admin/audit')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/Toplam \d+ sonuçtan 1-\d+ arası gösteriliyor/u', $first);
        $this->assertStringNotContainsString('Showing', $first);
        $this->assertStringNotContainsString('pagination.', $first);

        $en = $this->withSession(['locale' => 'en'])->get('/admin/audit?page=9999')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/Showing 0 of \d+ results/', $en);
        $this->assertMatchesRegularExpression('/Showing 1 to \d+ of \d+ results/', $this->get('/admin/audit')->getContent());
    }

    public function test_the_group_page_is_turkish(): void
    {
        $group = app(DirectoryService::class)->createGroup('Lab teachers');

        $en = $this->get(route('admin.directory.groups.show', $group->id))->assertOk()->getContent();
        $this->assertSame([], $this->untranslated($en, ['Lab', 'teachers']));

        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.directory.groups.show', $group->id))->assertOk()->getContent();
        $this->assertStringContainsString('Üye yok.', $tr);
    }

    public function test_the_units_text_reads_naturally_in_turkish(): void
    {
        $html = $this->withSession(['locale' => 'tr'])->get(route('admin.directory.users.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Birimler, kişiler, gruplar ve bilgisayarlar için klasörlerdir', $html);
        $this->assertStringNotContainsString('bilgisayarları gruplar', $html);
    }

    public function test_add_person_keeps_the_typed_values_and_lists_every_problem(): void
    {
        $response = $this->from(route('admin.directory.users.index'))->post(route('admin.directory.users.store'), [
            'username' => 'a b ü', 'display_name' => 'Ayşe Öztürk', 'email' => 'notanemail', 'department' => 'Fen',
        ]);

        $response->assertRedirect(route('admin.directory.users.index'));
        $response->assertSessionHasErrors(['username', 'email']);

        $html = $this->followingRedirects()->withSession(['locale' => 'tr'])->get(route('admin.directory.users.index'))->getContent();
        $this->assertStringContainsString('value="a b ü"', $html);
        $this->assertStringContainsString('value="Ayşe Öztürk"', $html);
        $this->assertStringContainsString('value="notanemail"', $html);
        $this->assertStringContainsString('value="Fen"', $html);
    }

    public function test_a_valid_person_is_still_added(): void
    {
        $this->post(route('admin.directory.users.store'), ['username' => 'Ayse.Ozturk', 'display_name' => 'Ayşe Öztürk', 'email' => 'ayse@example.test'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('directory_users', ['username' => 'ayse.ozturk']);
    }

    public function test_release_form_errors_use_field_labels_without_raw_keys(): void
    {
        $response = $this->from(route('admin.protection.releases'))->post(route('admin.protection.releases.store'), ['version' => 'bad version', 'artifact_path' => '../../.env']);
        $response->assertRedirect(route('admin.protection.releases'));

        $en = $this->followingRedirects()->get(route('admin.protection.releases'))->getContent();
        $this->assertStringContainsString('<span class="font-medium">Version</span>: Must look like 1.2.3', $en);

        $this->from(route('admin.protection.releases'))->post(route('admin.protection.releases.store'), ['version' => '9.9.9', 'artifact_path' => '../../.env']);
        $path = $this->followingRedirects()->get(route('admin.protection.releases'))->getContent();
        $this->assertStringContainsString('<span class="font-medium">Artifact path</span>: Must point to a file inside storage/app/', $path);
        $this->assertStringNotContainsString('artifact_path must', $path);
    }

    public function test_the_error_list_label_is_capitalised_the_turkish_way(): void
    {
        app()->setLocale('tr');
        $this->assertSame('Sürüm', ProtectionFormat::fieldLabel('version'));
        $this->assertSame('Paket yolu', ProtectionFormat::fieldLabel('artifact_path'));
        app()->setLocale('en');
        $this->assertSame('Artifact path', ProtectionFormat::fieldLabel('artifact_path'));
    }

    public function test_the_default_schedule_notification_is_turkish_on_the_turkish_form(): void
    {
        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.protection.schedules.create'))->assertOk()->getContent();
        $this->assertStringContainsString('value="Zamanlanmış bakım"', $tr);
        $this->assertStringContainsString('Bu bilgisayar bakım için yeniden başlatılacak.', $tr);

        $en = $this->withSession(['locale' => 'en'])->get(route('admin.protection.schedules.create'))->assertOk()->getContent();
        $this->assertStringContainsString('value="Scheduled maintenance"', $en);
    }

    public function test_the_config_validator_note_is_turkish(): void
    {
        $response = $this->from(route('admin.protection.policies'))->withSession(['locale' => 'tr'])->post(route('admin.protection.policies.validate'), ['config' => '{"provider":"vhdx"}']);
        $html = (string) $this->followRedirects($response)->getContent();

        $this->assertStringContainsString('Yapılandırma geçerli.', $html);
        $this->assertStringContainsString('Normalleştirilmiş kopya', $html);
        $this->assertStringNotContainsString('Normalised copy', $html);
    }

    public function test_the_units_text_in_the_source_is_not_the_ambiguous_sentence(): void
    {
        $this->assertStringNotContainsString('Units group people', (string) file_get_contents(resource_path('views/admin/directory/users.blade.php')));
        $this->assertStringContainsString('Ajan 1.9.6', app(UiTextLocalizer::class)->translatePlain('Agent 1.9.6', 'tr')['text']);
    }
}
