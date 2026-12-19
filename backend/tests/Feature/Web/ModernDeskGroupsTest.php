<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Devices > Groups: every group as an orbit of its PCs, in English and Turkish, with the classic page kept underneath. */
class ModernDeskGroupsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_each_group_is_an_orbit_with_one_lit_dot_per_online_pc_and_a_delete_that_asks(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $on = $this->makeDevice(['hostname' => 'ORBIT-ON-01']);
        $off = $this->makeDevice(['hostname' => 'ORBIT-OFF-02', 'status' => 'offline', 'last_seen_at' => now()->subDay()]);
        $group = $this->makeGroup([$on->id, $off->id], 'Orbit Lab');
        $this->makeGroup([], 'Empty Ring');

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.groups'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-groups', $html);
        $this->assertSame(2, substr_count($html, 'data-mu-orbit '));
        // One dot per PC, named by its hostname; only the online one is lit.
        $this->assertSame(1, preg_match_all('/class="mu-orbit__pc"[^>]*data-on="1"[^>]*><title>ORBIT-ON-01<\/title>/', $html));
        $this->assertSame(1, preg_match_all('/class="mu-orbit__pc"[^>]*data-on="0"[^>]*><title>ORBIT-OFF-02<\/title>/', $html));
        $this->assertStringContainsString('<strong translate="no">1 / 2</strong> <span>PCs online</span>', $html);
        $this->assertStringContainsString('<span>No PCs yet</span>', $html);
        // Open, and Delete through the group's own form with the dashboard's confirmation.
        $this->assertStringContainsString('href="'.route('admin.groups.show', $group->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.groups.delete', $group->id).'" data-confirm-message="Delete group &quot;'.$group->name.'&quot;?', $html);
        // The classic page stays underneath and is hidden only in the modern view.
        $this->assertStringContainsString('data-groups-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-groups-classic] { display: none !important; }', $html);
        $this->assertStringContainsString('id="groups-grid"', $html);

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.groups'))->assertOk()->getContent();
        $this->assertStringContainsString('Her grup bir yörüngedir', $tr);
        $this->assertStringContainsString('Gruplardaki bilgisayarlar', $tr);
        $this->assertStringContainsString('Henüz bilgisayar yok', $tr);
    }

    public function test_more_than_sixty_pcs_show_sixty_dots_and_the_rest_as_a_number(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $ids = [];
        for ($i = 1; $i <= 63; $i++) {
            $ids[] = $this->makeDevice(['hostname' => sprintf('BIG-%02d', $i)])->id;
        }
        $this->makeGroup($ids, 'Big Hall');

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.groups'))->assertOk()->getContent();

        $this->assertSame(60, substr_count($html, 'class="mu-orbit__pc"'));
        $this->assertStringContainsString('<text class="mu-orbit__more" x="100" y="119" text-anchor="middle" translate="no">+3</text>', $html);
    }

    public function test_no_groups_shows_the_empty_orbit_and_create_first_group(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.groups'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-orbits-empty', $html);
        $this->assertStringContainsString('<h3>No groups yet</h3>', $html);
        $this->assertStringContainsString(route('admin.groups.create-page'), $html);
    }

    public function test_cards_show_health_and_quick_actions_and_the_orbit_has_no_repeated_group_list(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $on = $this->makeDevice(['hostname' => 'HEALTH-ON-01']);
        $group = $this->makeGroup([$on->id], 'Health Lab');

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.groups'))->assertOk()->getContent();

        $this->assertStringContainsString('class="mu-orbit__bar" role="img" aria-label="1 / 1" data-full="1"', $html);
        $this->assertStringContainsString('href="'.route('admin.groups.show', $group->id).'#pcs"', $html);
        $this->assertStringContainsString('data-mu-orbit-focus="'.$group->id.'"', $html);
        // The orbit keeps its Selected panel but no longer repeats the groups as a list (the cards say it).
        $this->assertStringContainsString('cc-ov-sel-h', $html);
        $this->assertStringNotContainsString('data-cc-ov-glist', $html);

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.groups'))->assertOk()->getContent();
        $this->assertStringContainsString('Yörüngede göster', $tr);
    }

    public function test_group_page_has_a_hero_with_the_online_ring_and_keeps_its_delete_confirmation(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $on = $this->makeDevice(['hostname' => 'HERO-ON-01']);
        $off = $this->makeDevice(['hostname' => 'HERO-OFF-02', 'status' => 'offline', 'last_seen_at' => now()->subDay()]);
        $group = $this->makeGroup([$on->id, $off->id], 'Hero Lab');

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.groups.show', $group->id))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-gd', $html);
        $this->assertStringContainsString('role="img" aria-label="1 / 2"', $html);
        $this->assertStringContainsString('action="'.route('admin.groups.delete', $group->id).'" onsubmit="return confirm(', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-gd-classic] { display: none !important; }', $html);
        $this->assertStringContainsString('action="'.route('admin.groups.members.add', $group->id).'"', $html);

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.groups.show', $group->id))->assertOk()->getContent();
        $this->assertStringContainsString('Bilgisayar ekle', $tr);
        $this->assertStringContainsString('Son güncelleme', $tr);
    }

    public function test_create_page_keeps_its_form_and_gets_the_modern_sheet(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.groups.create-page'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-gc', $html);
        $this->assertStringContainsString('action="'.route('admin.groups.create').'"', $html);
        foreach (['name="name"', 'name="description"', 'name="mode" value="static"', 'name="mode" value="dynamic"', 'name="device_ids[]"', 'name="rule_attribute[]"'] as $field) {
            $this->assertStringContainsString($field, $html);
        }
        $this->assertStringContainsString('html[data-ui="modern"] [data-gc-classic] { display: none !important; }', $html);
    }
}
