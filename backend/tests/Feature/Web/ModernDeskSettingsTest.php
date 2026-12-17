<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Settings app: the System Preferences desk on All settings (tiles, search, account card). */
class ModernDeskSettingsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_settings_desk_renders_tiles_for_every_classic_link(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.settings.all'))->assertOk()->getContent();

        $this->assertStringContainsString('class="mu-only mu-desk-settings"', $html);
        $this->assertStringContainsString('data-mu-desk="settings"', $html);
        $this->assertStringContainsString('data-mu-settings-q', $html);
        $this->assertStringContainsString('No settings match', $html);
        $this->assertStringContainsString('Super Admin', $html);
        $this->assertStringContainsString('href="'.route('admin.profile').'"', $html);

        preg_match_all('/<a class="hub-link" href="([^"]+)"/', $html, $classic);
        preg_match_all('/<a class="mu-settings-tile" href="([^"]+)"/', $html, $tiles);
        $this->assertNotEmpty($tiles[1]);
        $this->assertEqualsCanonicalizing($classic[1], $tiles[1]);
    }

    public function test_the_settings_desk_is_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.settings.all'))->assertOk()->getContent();

        $this->assertStringContainsString('Eşleşen ayar yok', $html);
        $this->assertStringContainsString('Ayarlarda ara', $html);
        $this->assertStringContainsString('Profilim ve MFA', $html);
    }
}
