<?php

namespace Tests\Feature\Web;

use App\Models\DeviceDecommission;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Modern view, Devices app: the Fleet roster (cards with state, quick actions on hover), the device object view (hero, dock, section
 * tabs) and the removal checklist, all over the unchanged classic pages and forms.
 */
class ModernDeskDevicesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_fleet_roster_shows_a_card_per_device_and_keeps_the_list(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice();
        $groupId = (string) Str::uuid();
        DB::table('device_groups')->insert(['id' => $groupId, 'tenant_id' => $device->tenant_id, 'name' => 'Lab Floor 9', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('device_group_memberships')->insert(['device_id' => $device->id, 'device_group_id' => $groupId]);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.devices'))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-desk="devices"', $html);
        $this->assertStringContainsString('class="mu-only mu-desk-devices"', $html);
        $this->assertStringContainsString('mu-dv-card', $html);
        $this->assertStringContainsString('data-mu-dv-card', $html);
        $this->assertStringContainsString(route('admin.devices.show', $device->id), $html);
        // The group of the device is on its card (one bounded query for the page).
        $this->assertStringContainsString('Lab Floor 9', $html);
        // The segmented status filter keeps the page's own ?status= links.
        $this->assertStringContainsString(route('admin.devices', ['status' => 'quarantined']), $html);
        // The search form keeps the classic field names; the tray has every action of the classic cards (same routes).
        $this->assertStringContainsString('class="mu-dv-filter"', $html);
        $this->assertStringContainsString('name="q"', $html);
        $this->assertStringContainsString('name="sort"', $html);
        $this->assertStringContainsString('name="dir"', $html);
        $this->assertStringContainsString(route('admin.devices.reenroll', $device->id), $html);
        $this->assertStringContainsString(route('admin.devices.delete', $device->id), $html);
        $this->assertStringContainsString(route('admin.devices.force-delete', $device->id), $html);
        $this->assertStringContainsString(route('admin.devices.update', $device->id), $html);
        $this->assertStringContainsString('handleDeviceDeleteSubmit', $html);
        $this->assertStringContainsString('name="admin_password"', $html);
        // The classic list, search and pagination stay (hidden in the modern view).
        $this->assertStringContainsString('devices-classic-card', $html);
        $this->assertStringContainsString('data-devices-cards', $html);
        $this->assertStringContainsString('device-toolbar-form', $html);
        // Every rule is scoped to the modern view and no CSS comment is sent.
        $from = (int) strpos($html, 'mu-dv-head');
        $mine = substr($html, $from, (int) strpos($html, '</style>', $from) - $from);
        $this->assertStringNotContainsString('/*', $mine);
    }

    public function test_the_status_filter_and_search_still_narrow_the_roster(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->makeDevice(['hostname' => 'ZED-ROSTER-ONE', 'status' => 'pending']);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.devices', ['q' => 'ZED-ROSTER', 'status' => 'pending']))->assertOk()->getContent();

        $this->assertStringContainsString('ZED-ROSTER-ONE', $html);
        $this->assertStringContainsString('<input type="hidden" name="status" value="pending" />', $html);
        $empty = (string) $this->withSession(['locale' => 'en'])->get(route('admin.devices', ['q' => 'no-such-pc-anywhere']))->assertOk()->getContent();
        $this->assertStringContainsString('No device matches your search', $empty);
    }

    public function test_the_device_page_is_an_object_view_with_the_same_actions(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice();

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.devices.show', $device->id))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-desk="device-detail"', $html);
        $this->assertStringContainsString('class="dd-hero mu-lg"', $html);
        $this->assertStringContainsString('data-dd-tabs', $html);
        foreach (['overview', 'software', 'policies', 'activity', 'protection', 'remote'] as $tab) {
            $this->assertStringContainsString('data-dd-tab="'.$tab.'"', $html, $tab);
            $this->assertStringContainsString('data-dd-sec="'.$tab.'"', $html, $tab);
        }
        // The dock posts to the same routes with the same fields and the same password sheet as the classic Danger Zone.
        foreach ([route('admin.devices.reboot', $device->id), route('admin.devices.agent.uninstall', $device->id)] as $action) {
            $this->assertGreaterThanOrEqual(2, substr_count($html, 'action="'.$action.'"'), $action);
        }
        $this->assertStringContainsString('data-action-confirm="Confirm Reboot"', $html);
        $this->assertStringContainsString('data-action-confirm="Confirm Uninstall"', $html);
        $this->assertStringContainsString('name="priority" value="95"', $html);
        $this->assertStringContainsString('name="priority" value="90"', $html);
        $this->assertStringContainsString('href="'.route('admin.devices.decommission.review', $device->id).'"', $html);
        // The live poll feeds the hero, and the classic hero and Danger Zone stay in the page (hidden in the modern view).
        $this->assertStringContainsString('window.ddHeroUpdate', $html);
        $this->assertStringContainsString('data-device-hero', $html);
        $this->assertStringContainsString('Danger Zone: Remote Agent Uninstall', $html);
        $this->assertStringContainsString('data-dd-classic', $html);
        $from = (int) strpos($html, '.ds-page-header:has(~ .device-detail-shell)');
        $mine = substr($html, $from, (int) strpos($html, '</style>', $from) - $from);
        $this->assertStringNotContainsString('/*', $mine);
    }

    public function test_the_removal_checklist_keeps_its_forms(): void
    {
        $user = $this->makeUser(['devices.read', 'devices.write', 'devices.decommission']);
        $this->actingAs($user);
        $device = $this->makeDevice(['hostname' => 'LAB-PC-CHECKLIST', 'last_seen_at' => now()->subMinute(), 'status' => 'online']);

        $review = (string) $this->withSession(['locale' => 'en'])->get(route('admin.devices.decommission.review', $device->id))->assertOk()->getContent();
        $this->assertStringContainsString('data-mu-desk="device-decommission"', $review);
        $this->assertStringContainsString('class="dc-line"', $review);
        $this->assertStringContainsString('data-dc-classic', $review);
        $this->assertStringContainsString('What happens, in this order', $review);

        $run = DeviceDecommission::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => $device->tenant_id, 'device_id' => $device->id, 'hostname' => $device->hostname,
            'status' => 'failed', 'current_step' => 1, 'reason' => 'PC goes back to the supplier', 'requested_by' => $user->id,
            'steps' => [
                ['key' => 'remove_protection', 'status' => 'done', 'message' => 'Removed.'],
                ['key' => 'revoke_admin_rights', 'status' => 'failed', 'message' => "The PC reported an error\nRetry or skip."],
                ['key' => 'remove_software', 'status' => 'pending', 'message' => ''],
            ],
        ]);
        $show = (string) $this->withSession(['locale' => 'en'])->get(route('admin.devices.decommission.show', [$device->id, $run->id]))->assertOk()->getContent();
        $this->assertStringContainsString('data-dc-state="failed"', $show);
        foreach (['retry', 'skip', 'cancel'] as $action) {
            $this->assertStringContainsString(route('admin.devices.decommission.act', [$device->id, $run->id, $action]), $show, $action);
        }
        $this->assertStringContainsString('data-decommission-retry', $show);
    }

    public function test_every_page_is_translated(): void
    {
        $user = $this->makeUser(['devices.read', 'devices.write', 'devices.decommission', 'groups.read']);
        $this->actingAs($user);
        $device = $this->makeDevice(['hostname' => 'LAB-PC-TR', 'last_seen_at' => now()->subMinute(), 'status' => 'online']);
        $other = $this->makeDevice(['hostname' => 'LAB-PC-RUNNING']);
        $run = DeviceDecommission::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => $other->tenant_id, 'device_id' => $other->id, 'hostname' => $other->hostname,
            'status' => 'running', 'current_step' => 0, 'reason' => 'PC goes back to the supplier', 'requested_by' => $user->id,
            'steps' => [['key' => 'remove_protection', 'status' => 'running', 'message' => '']],
        ]);

        $loc = app(UiTextLocalizer::class);
        $list = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.devices'))->assertOk()->getContent();
        $this->assertStringContainsString('Durum filtreleri', $list);
        $this->assertStringContainsString('Bu sayfada', $list);
        $enList = (string) $this->withSession(['locale' => 'en'])->get(route('admin.devices'))->getContent();
        $missing = $loc->untranslated($enList, 'tr');

        $detail = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.devices.show', $device->id))->assertOk()->getContent();
        $this->assertStringContainsString('Uzak ve güç', $detail);
        $enDetail = (string) $this->withSession(['locale' => 'en'])->get(route('admin.devices.show', $device->id))->getContent();
        $missing = array_merge($missing, $loc->untranslated($enDetail, 'tr'));

        $enReview = (string) $this->withSession(['locale' => 'en'])->get(route('admin.devices.decommission.review', $device->id))->assertOk()->getContent();
        $missing = array_merge($missing, $loc->untranslated($enReview, 'tr'));

        $enShow = (string) $this->withSession(['locale' => 'en'])->get(route('admin.devices.decommission.show', [$other->id, $run->id]))->assertOk()->getContent();
        $missing = array_merge($missing, $loc->untranslated($enShow, 'tr'));
        $this->assertSame([], array_values(array_unique($missing)));
    }
}
