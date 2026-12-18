<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Overview: the Command Center board in the Overview window, drawn from the same partial as Command Center. */
class ModernDeskOverviewTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_overview_window_shows_the_command_center_board_with_its_buttons(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('class="mu-only mu-ccboard" data-mu-desk="overview"', $html);
        $this->assertSame(1, substr_count($html, 'data-cc-view="overview"'));
        $this->assertStringContainsString('data-cc-refresh', $html);
        $this->assertStringContainsString('<span>Control graph</span>', $html);
        $this->assertStringContainsString('data-cc-wires', $html);
        $this->assertStringContainsString('<span>Fleet map</span>', $html);
        $this->assertStringContainsString('<span>Activity stream</span>', $html);
        $this->assertStringContainsString('<span>Server resources</span>', $html);
        // The hero buttons open Command Center and download the report.
        $this->assertStringContainsString('href="'.route('admin.command-center').'"', $html);
        $this->assertStringContainsString('href="'.route('admin.dashboard.export').'"', $html);
        // The classic page stays and is hidden only in the modern view.
        $this->assertStringContainsString('html[data-ui="modern"] .ov [data-quick-actions] { display: none !important; }', $html);
    }

    public function test_command_center_draws_the_same_board_without_the_overview_buttons(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.command-center'))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-cc-view="overview"'));
        $this->assertStringContainsString('<span>Control graph</span>', $html);
        $this->assertStringNotContainsString('class="cc-hero-actions"', $html);
        $this->assertStringNotContainsString('mu-ccboard', $html);
    }

    public function test_the_board_is_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('Denetim grafiği', $html);
        $this->assertStringContainsString('Filo haritası', $html);
        $this->assertStringContainsString('Raporu dışa aktar', $html);
    }
}
