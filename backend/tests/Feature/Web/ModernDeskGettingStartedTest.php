<?php

namespace Tests\Feature\Web;

use App\Services\Setup\GettingStartedGuide;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Getting started: the setup journey as waypoints with mission cards, with the classic page kept underneath. */
class ModernDeskGettingStartedTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_every_step_is_a_waypoint_with_a_mission_card_using_the_same_routes_as_the_classic_page(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.getting-started'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-gs', $html);
        foreach (GettingStartedGuide::stepKeys() as $key) {
            $this->assertSame(1, preg_match_all('/data-gs-pick="'.$key.'"/', $html), $key);
            $this->assertSame(1, preg_match_all('/data-gs-card="'.$key.'"/', $html), $key);
        }
        // Skip is offered to an administrator who manages settings, with the same route and CSRF token.
        $this->assertStringContainsString('method="POST" action="'.route('admin.getting-started.skip', ['step' => 'https']).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.getting-started.production').'"', $html);
        $this->assertStringContainsString('name="ready" value="1"', $html);
        $this->assertStringContainsString('action="'.route('admin.getting-started.banner').'"', $html);
        $this->assertStringContainsString('name="hidden" value="1"', $html);
        $this->assertStringContainsString('href="'.route('admin.getting-started.go', ['step' => 'groups']).'"', $html);
        $this->assertStringContainsString('name="_token"', $html);
        // The classic page stays underneath and is hidden only in the modern view.
        $this->assertStringContainsString('data-gs-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-gs-classic] { display: none !important; }', $html);
        $this->assertStringContainsString('data-getting-started-status="not_ready"', $html);
    }

    public function test_the_page_is_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.getting-started'))->assertOk()->getContent();
        $this->assertStringContainsString('Görev kontrolü', $tr);
        $this->assertStringContainsString('Ana rota', $tr);
        $this->assertStringContainsString('Yan rotalar', $tr);
        $this->assertStringContainsString('Neden önemli', $tr);

        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.getting-started'))->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')));
    }
}
