<?php

namespace Tests\Feature\Web;

use App\Models\ProtectionEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Modern view, Workstation Protection admin pages: the status strip, room tiles, room view, readiness checklist and flight recorder
 * carry the same data, links and forms as the classic blocks they stand in for.
 */
class ModernDeskProtectionAdminTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function page(string $route, array $params = [], string $locale = 'en'): string
    {
        return (string) $this->withSession(['locale' => $locale])->get(route($route, $params))->assertOk()->getContent();
    }

    public function test_rooms_show_a_tile_per_group_with_the_same_links(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice();
        $group = $this->makeGroup([$device->id], 'Room A');

        $html = $this->page('admin.protection.groups');

        $this->assertStringContainsString('data-mu-desk="protection-groups"', $html);
        $this->assertStringContainsString('data-mu-group-row="'.$group->id.'"', $html);
        $this->assertStringContainsString('data-x-classic-groups', $html);
        $this->assertStringContainsString('data-group-row="'.$group->id.'"', $html);
        $this->assertStringContainsString(route('admin.protection.groups.show', ['groupId' => $group->id]), $html);
        $this->assertStringContainsString(route('admin.protection.devices', ['group_id' => $group->id]), $html);
        $this->assertStringContainsString('data-mu-desk="protection-admin"', $html);
        $this->assertStringContainsString('prefers-reduced-motion', $html);
    }

    public function test_a_room_view_filters_by_state_and_keeps_the_member_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice();
        $group = $this->makeGroup([$device->id], 'Room B');

        $html = $this->page('admin.protection.groups.show', ['groupId' => $group->id]);

        $this->assertStringContainsString('data-mu-desk="protection-group-detail"', $html);
        $this->assertStringContainsString('data-seg-status="offline"', $html);
        $this->assertStringContainsString('data-x-classic-gd', $html);
        $this->assertStringContainsString('id="bulk-members"', $html);
        $this->assertStringContainsString(route('admin.protection.actions.start'), $html);
    }

    public function test_readiness_keeps_every_criterion_and_the_experimental_wording(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = $this->page('admin.protection.readiness');

        $this->assertStringContainsString('data-mu-desk="protection-readiness"', $html);
        $this->assertStringContainsString('data-readiness-criterion-modern=', $html);
        $this->assertStringContainsString('data-readiness-criterion=', $html);
        $this->assertStringContainsString('Still experimental', $html);
        $this->assertStringContainsString('DMS Native Protection stays experimental', $html);
    }

    public function test_history_lists_events_with_severity_filters_and_device_links(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice();
        $event = ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'type' => 'overlay_warning', 'severity' => 'warning', 'source' => 'engine', 'message' => 'Overlay at 80 percent', 'details' => ['used' => 80], 'occurred_at' => now(), 'received_at' => now()]);

        $html = $this->page('admin.protection.events');

        $this->assertStringContainsString('data-mu-desk="protection-events"', $html);
        $this->assertStringContainsString('data-mu-event-row="'.$event->id.'"', $html);
        $this->assertStringContainsString('data-event-row="'.$event->id.'"', $html);
        $this->assertStringContainsString('Overlay at 80 percent', $html);
        $this->assertStringContainsString(route('admin.protection.devices.show', ['deviceId' => $device->id]), $html);
        $this->assertStringContainsString('data-seg-severity="critical"', $html);
        $this->assertStringContainsString(route('admin.protection.events', ['severity' => 'critical']), $html);
    }

    public function test_the_other_admin_pages_carry_the_status_strip(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        foreach (['admin.protection.policies', 'admin.protection.schedules', 'admin.protection.settings', 'admin.protection.reports', 'admin.protection.releases', 'admin.protection.storage'] as $name) {
            $html = $this->page($name);
            $this->assertStringContainsString('class="mu-only mu-pa-strip mu-lg"', $html, $name);
            $this->assertStringContainsString('mu-pa-cell', $html, $name);
        }
    }

    public function test_the_modern_blocks_are_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice();
        $this->makeGroup([$device->id], 'Room C');

        $groups = $this->page('admin.protection.groups', [], 'tr');
        $this->assertStringContainsString('Tamamen korunan', $groups);
        $this->assertStringContainsString('korumalı', $groups);

        $readiness = $this->page('admin.protection.readiness', [], 'tr');
        $this->assertStringContainsString('Hâlâ deneysel', $readiness);

        $settings = $this->page('admin.protection.settings', [], 'tr');
        $this->assertStringContainsString('Çevrimdışı sayılma süresi', $settings);

        $overview = $this->page('admin.protection.overview', [], 'tr');
        $this->assertStringContainsString('Sonraki bakım penceresi', $overview);
    }
}
