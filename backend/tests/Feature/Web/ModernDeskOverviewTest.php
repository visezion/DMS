<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Overview: the board (once the Command Center page) in the Overview window. */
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
        // The hero buttons open the Fleet orbit on the Groups page and download the report.
        $this->assertStringContainsString('href="'.route('admin.groups').'#fleet-orbit"', $html);
        $this->assertStringContainsString('href="'.route('admin.dashboard.export').'"', $html);
        // The classic page stays in the markup and is hidden whole in the modern view: the board shows all of it once.
        $this->assertStringContainsString('html[data-ui="modern"] .ov { display: none !important; }', $html);
    }

    public function test_every_part_of_the_classic_page_is_on_the_board_once(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.dashboard'))->assertOk()->getContent();
        $start = strpos($html, '<section class="mu-only mu-ccboard"');
        $board = substr($html, $start, strpos($html, '<style>', $start) - $start);

        foreach (['<span>Quick actions</span>', '<span>Security posture</span>', '<span>Scheduled power</span>', '<span>Job run activity</span>', 'data-health-card', 'data-security-gauge', 'data-job-chart', 'data-audit-card', 'id="cc-t-devices"', 'id="cc-t-health"', 'id="cc-t-jobs"'] as $needle) {
            $this->assertSame(1, substr_count($board, $needle), $needle);
        }
        // The Fleet tab of the console repeated the numbers of other panels; it is gone.
        $this->assertStringNotContainsString('id="cc-t-fleet"', $board);
        $this->assertStringContainsString(route('admin.security-hardening'), $board);
        // The fleet map and fleet health share one panel, and everything refreshes with the board.
        $this->assertStringContainsString('name="scope"', $board);
        $this->assertGreaterThan(strpos($board, 'data-cc-refresh'), strpos($board, 'data-job-chart'));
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
