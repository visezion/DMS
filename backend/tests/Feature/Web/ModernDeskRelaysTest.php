<?php

namespace Tests\Feature\Web;

use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesRelayFixtures;
use Tests\TestCase;

/** Modern view, Branch relays: the branch map, with the classic page kept underneath and every form on its old route. */
class ModernDeskRelaysTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesRelayFixtures;
    use RefreshDatabase;

    public function test_every_relay_is_a_card_on_the_map_with_the_same_forms_as_the_classic_page(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        [$active] = $this->relay('branch-north', null, ['name' => 'North branch', 'last_seen_at' => now()->subSeconds(10), 'queue_pending' => 4, 'queue_rejected' => 2]);
        [$pending] = $this->relay('branch-east', null, ['name' => 'East branch', 'status' => 'pending', 'enrolled_at' => null]);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.relays.index'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-rl', $html);
        $this->assertSame(1, substr_count($html, 'data-mu-relay="branch-north"'));
        $this->assertSame(1, substr_count($html, 'data-mu-relay="branch-east"'));
        foreach ([route('admin.relays.disable', ['relayId' => $active->id]), route('admin.relays.token', ['relayId' => $active->id]), route('admin.relays.revoke', ['relayId' => $active->id]), route('admin.relays.update', ['relayId' => $active->id]), route('admin.relays.token', ['relayId' => $pending->id]), route('admin.relays.store')] as $url) {
            $this->assertGreaterThanOrEqual(2, substr_count($html, 'action="'.$url.'"'), $url);
        }
        $this->assertStringContainsString("return confirm('Revoke this relay for good?", $html);
        $this->assertStringContainsString('name="relay_id"', $html);
        $this->assertStringContainsString('data-mu-new-relay', $html);
        // The classic page stays underneath and is hidden only in the modern view.
        $this->assertStringContainsString('data-relays-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-relays-classic], html[data-ui="modern"] [data-relays-page] > [data-page-header] { display: none !important; }', $html);
        $this->assertStringContainsString('data-relay-row', $html);
    }

    public function test_a_viewer_gets_no_action_or_register_controls_on_the_map(): void
    {
        $this->relay('branch-north', null, ['name' => 'North branch']);
        $html = (string) $this->actingAs($this->makeUser(['relays.view']))->withSession(['locale' => 'en'])->get(route('admin.relays.index'))->assertOk()->getContent();

        $mu = explode('<style>', explode('mu-only mu-rl', $html, 2)[1])[0];
        $this->assertStringContainsString('data-mu-relay="branch-north"', $html);
        $this->assertStringNotContainsString('<form', $mu);
        $this->assertStringNotContainsString('data-mu-new-relay', $mu);
    }

    public function test_no_relays_shows_the_empty_map_and_the_register_sheet_open(): void
    {
        $html = (string) $this->actingAs($this->makeSuperAdmin())->withSession(['locale' => 'en'])->get(route('admin.relays.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-relays-empty', $html);
        $this->assertMatchesRegularExpression('/data-mu-new-relay\s+open/', $html);
    }

    public function test_the_map_is_fully_turkish(): void
    {
        $this->relay('branch-north', null, ['name' => 'North branch', 'last_seen_at' => now()->subSeconds(10), 'queue_rejected' => 1, 'upstream_online' => true, 'cache_bytes' => 1024, 'uptime_seconds' => 4000, 'site' => 'Library', 'version' => '1.0.0']);
        $this->relay('branch-old', null, ['name' => 'Old', 'status' => 'revoked', 'revoked_at' => now()]);
        $this->actingAs($this->makeSuperAdmin());
        $en = (string) $this->get(route('admin.relays.index'))->assertOk()->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr', ['DMS', 'PC', 'PCs', 'kWh'])));
        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.relays.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Çalışma süresi', $tr);
    }
}
