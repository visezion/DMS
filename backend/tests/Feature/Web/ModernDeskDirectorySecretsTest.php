<?php

namespace Tests\Feature\Web;

use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Directory: the keychain, the vault door and the boarding passes keep every route, field and confirmation. */
class ModernDeskDirectorySecretsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_laps_keychain_keeps_enroll_form_and_classic_hidden(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.directory.laps.index'))->assertOk()->getContent();
        $this->assertStringContainsString('mu-only mud mud-laps', $html);
        $this->assertStringContainsString('action="'.route('admin.directory.laps.enroll').'"', $html);
        foreach (['device_id', 'account_name', 'interval_hours'] as $f) {
            $this->assertStringContainsString('name="'.$f.'"', $html);
        }
        $this->assertStringContainsString('data-dir-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-dir-classic] { display: none !important; }', $html);
        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.directory.laps.index'))->getContent();
        $this->assertStringContainsString('Anahtarlık', $tr);
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($html, 'tr')));
    }

    public function test_access_passes_keep_request_form_with_password_confirmation(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.directory.access.index'))->assertOk()->getContent();
        $this->assertStringContainsString('mu-only mud mud-pass', $html);
        $this->assertStringContainsString('action="'.route('admin.directory.access.request').'"', $html);
        $this->assertStringContainsString('name="confirm_password"', $html);
        foreach (['device_id', 'minutes', 'reason', 'account', 'ticket', 'directory_user_id'] as $f) {
            $this->assertStringContainsString('name="'.$f.'"', $html);
        }
        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.directory.access.index'))->getContent();
        $this->assertStringContainsString('Geçici yönetici hakları', $tr);
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($html, 'tr')));
    }
}
