<?php

namespace Tests\Feature\Web;

use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Printing: the Print Room rail on every page, the paper path and trays on the overview; the classic markup stays. */
class ModernDeskPrintingTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_every_printing_page_has_the_rail_and_keeps_its_classic_tabs_hidden_in_the_modern_view(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        foreach (['admin.printing.index', 'admin.printing.printers.index', 'admin.printing.profiles.index', 'admin.printing.servers', 'admin.printing.papercut-client', 'admin.printing.settings', 'admin.printing.pcs'] as $name) {
            $html = (string) $this->withSession(['locale' => 'en'])->get(route($name))->assertOk()->getContent();
            $this->assertStringContainsString('data-pr-rail', $html, $name);
            $this->assertStringContainsString('data-pr-nav="admin.printing.printers.index"', $html, $name);
            $this->assertStringContainsString('html[data-ui="modern"] [data-pr-classic] { display: none !important; }', $html, $name);
            $this->assertStringContainsString('data-printing-page', $html, $name);
        }
    }

    public function test_the_overview_draws_the_paper_path_and_trays_with_the_same_routes_as_the_classic_cards(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.printing.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-pr-overview', $html);
        $this->assertStringContainsString('data-pr-step="server"', $html);
        $this->assertStringContainsString('action="'.route('admin.printing.servers.no-server').'"', $html);
        $this->assertStringContainsString('name="_token"', $html);
        // The classic cards stay underneath and are hidden only in the modern view.
        $this->assertStringContainsString('data-printing-setup', $html);
        $this->assertStringContainsString('data-sync-status', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-printing-setup], html[data-ui="modern"] [data-sync-status] { display: none !important; }', $html);
    }

    public function test_the_room_is_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        foreach (['admin.printing.index', 'admin.printing.printers.index', 'admin.printing.profiles.index', 'admin.printing.pcs'] as $name) {
            $tr = (string) $this->withSession(['locale' => 'tr'])->get(route($name))->assertOk()->getContent();
            $this->assertStringContainsString('Yazdırma odası', $tr, $name);
            $en = (string) $this->withSession(['locale' => 'en'])->get(route($name))->getContent();
            $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')), $name);
        }
    }
}
