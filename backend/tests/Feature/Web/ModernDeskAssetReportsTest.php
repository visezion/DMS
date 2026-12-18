<?php

namespace Tests\Feature\Web;

use App\Models\Assets\Asset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Asset register > Reports: the report sheets, in English and Turkish, with the classic blocks kept underneath. */
class ModernDeskAssetReportsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_reports_are_sheets_with_headline_numbers_and_the_classic_blocks_stay_underneath(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        foreach ([['PC A', 'computer', 'deployed'], ['PC B', 'computer', 'in_stock'], ['Printer A', 'printer', 'deployed']] as [$name, $kind, $status]) {
            Asset::query()->create(['asset_tag' => 'T-'.$name, 'name' => $name, 'kind' => $kind, 'status' => $status, 'purchase_date' => now()->subYears(2), 'warranty_end' => now()->addYear()]);
        }

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.assets.reports'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-areports', $html);
        $this->assertSame(5, substr_count($html, 'class="mu-ar-sheet '));
        $this->assertStringContainsString('<p class="mu-ar-big"><strong translate="no">3</strong> <span>Assets</span></p>', $html);
        $this->assertStringContainsString('<strong translate="no">100%</strong> <span>under warranty</span>', $html);
        $this->assertStringContainsString('href="'.route('admin.assets.licences').'"', $html);
        $this->assertStringContainsString('href="'.route('admin.assets.register').'"', $html);
        // The classic page stays underneath and is hidden only in the modern view.
        $this->assertStringContainsString('data-reports-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-reports-classic] { display: none !important; }', $html);
        $this->assertStringContainsString('data-license-report', $html);

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.assets.reports'))->assertOk()->getContent();
        $this->assertStringContainsString('Masanızdaki raporlar', $tr);
        $this->assertStringContainsString('garantide', $tr);
        $this->assertStringContainsString('Lisansları aç', $tr);
    }

    public function test_an_empty_register_shows_empty_sheets(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.assets.reports'))->assertOk()->getContent();

        $this->assertStringContainsString('<p class="mu-ar-big"><strong translate="no">0</strong>', $html);
        $this->assertStringContainsString('No assets yet', $html);
        $this->assertStringContainsString('No assets in service.', $html);
        $this->assertStringContainsString('No licenses recorded yet.', $html);
    }

    public function test_the_page_still_needs_assets_view(): void
    {
        $this->actingAs($this->makeUser(['devices.read']))->get(route('admin.assets.reports'))->assertForbidden();
    }
}
