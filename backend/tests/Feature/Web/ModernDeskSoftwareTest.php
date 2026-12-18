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

    public function test_every_package_is_one_card_with_open_and_a_delete_that_uses_the_package_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $package = \App\Models\PackageModel::query()->create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'Notepad++',
            'slug' => 'notepadplusplus.notepadplusplus',
            'publisher' => 'Notepad++ Team',
            'package_type' => 'winget',
            'is_active' => true,
        ]);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.packages'))->assertOk()->getContent();

        // One card per package (no Popular row repeating them; Featured only for a library of six or more).
        $this->assertSame(1, substr_count($html, 'class="mu-software-card"'));
        $this->assertStringNotContainsString('mu-software-row', $html);
        $this->assertStringNotContainsString('class="mu-software-featured"', $html);
        $this->assertStringContainsString(route('admin.packages.show', $package->id), $html);
        // Delete in the card's menu presses the package's own Delete form, which asks first with the package name.
        $this->assertStringContainsString('data-mu-software-delete="'.route('admin.packages.delete', $package->id).'"', $html);
        $this->assertStringContainsString('data-confirm-message="Delete package Notepad++ and all versions/files/jobs?"', $html);
        // The classic grid is hidden in this view, not removed.
        $this->assertStringContainsString('.ds-card:has(#package-catalog-grid', $html);
        $this->assertStringContainsString('id="package-catalog-grid"', $html);

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.packages'))->assertOk()->getContent();
        $this->assertStringContainsString('Notepad++ paketi ile tüm sürümleri, dosyaları ve görevleri silinsin mi?', $tr);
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
