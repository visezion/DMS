<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Software and updates: the "App Store" desk, in English and Turkish, with the classic page kept underneath. */
class ModernDeskSoftwareTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_app_store_desk_renders_and_keeps_the_classic_grid(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.packages'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-software', $html);
        $this->assertStringContainsString('data-mu-desk="software"', $html);
        $this->assertStringContainsString('id="mu-software-q"', $html);
        $this->assertStringContainsString('data-open-package-modal', $html);
        $this->assertStringContainsString(route('admin.packages.catalog'), $html);
        // The classic page (search box, filter chips, create button) is still there for the desk to drive.
        $this->assertStringContainsString('id="package-catalog-search"', $html);
        $this->assertStringContainsString('id="open-package-create-modal"', $html);
    }

    public function test_the_app_store_desk_is_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.packages'))->assertOk()->getContent();

        $this->assertStringContainsString('Uygulama Mağazası', $html);
        $this->assertStringContainsString('Uygulama kataloğu', $html);
        $this->assertStringContainsString('Paket Oluştur', $html);
        $this->assertStringContainsString('Tüm yazılımlar', $html);
    }
}
