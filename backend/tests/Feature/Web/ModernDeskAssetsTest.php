<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Inventory and assets > Overview: the stockroom of drawers, in English and Turkish, with the classic page kept underneath. */
class ModernDeskAssetsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_overview_is_a_cabinet_of_drawers_with_the_classic_links_and_the_classic_page_underneath(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->makeDevice(['hostname' => 'STOCK-ON-01']);
        $this->makeDevice(['hostname' => 'STOCK-OFF-02', 'status' => 'offline', 'last_seen_at' => now()->subDay()]);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.assets'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-assets', $html);
        $this->assertStringContainsString('<h2>The stockroom</h2>', $html);
        foreach (['devices', 'hardware', 'deployment', 'software', 'register', 'licences', 'planning', 'reports'] as $key) {
            $this->assertStringContainsString('data-mu-drawer="'.$key.'"', $html);
        }
        // Every link of the classic page is reachable from a drawer.
        foreach (['admin.assets.clients', 'admin.assets.hardware', 'admin.assets.software', 'admin.assets.register', 'admin.assets.licences', 'admin.assets.planning', 'admin.assets.reports', 'admin.packages', 'admin.jobs', 'admin.devices'] as $name) {
            $this->assertStringContainsString('class="mu-st-link" href="'.route($name).'"', $html);
        }
        // 2 PCs tracked, 1 active: 10 of the 20 blocks on the Devices drawer are filled.
        $this->assertMatchesRegularExpression('/<strong translate="no">2<\/strong> <span>tracked<\/span>/', $html);
        $this->assertSame(10, substr_count(explode('data-mu-drawer="hardware"', explode('data-mu-drawer="devices"', $html)[1])[0], 'class="is-full"'));
        // The classic page stays underneath and is hidden only in the modern view.
        $this->assertStringContainsString('data-assets-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-assets-classic], html[data-ui="modern"] .ds-page-header:has(~ .mu-desk-assets) { display: none !important; }', $html);
        $this->assertStringContainsString('data-asset-register-card', $html);
        $this->assertStringContainsString('A. Track Devices', $html);

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.assets'))->assertOk()->getContent();
        $this->assertStringContainsString('Her envanter türünün kendi çekmecesi vardır', $tr);
        $this->assertStringContainsString('Tüm çekmeceleri aç', $tr);
        $this->assertStringContainsString('Veri tazeliği', $tr);
    }

    public function test_a_user_without_asset_permission_gets_no_register_licence_planning_or_reports_drawers(): void
    {
        $this->actingAs($this->makeUser(['devices.read']));

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.assets'))->getContent();

        $this->assertStringContainsString('data-mu-drawer="devices"', $html);
        foreach (['register', 'licences', 'planning', 'reports'] as $key) {
            $this->assertStringNotContainsString('data-mu-drawer="'.$key.'"', $html);
        }
    }

    public function test_no_inventory_shows_the_empty_stockroom_message(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.assets'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-st-empty', $html);
        $this->assertStringContainsString('<h3>The stockroom is empty</h3>', $html);
        $this->assertStringContainsString('No software inventory reported yet.', $html);
    }
}
