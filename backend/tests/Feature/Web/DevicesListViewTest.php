<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Devices page: the devices can be shown as cards (default) or as a compact list. */
class DevicesListViewTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    public function test_the_page_offers_cards_and_a_list_with_one_row_and_the_same_actions_per_device(): void
    {
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LIST-PC-01', 'os_name' => 'Windows 11', 'agent_version' => '1.15.2', 'status' => 'online', 'last_seen_at' => now()]);

        $html = $this->get(route('admin.devices'))->assertOk()->getContent();

        $this->assertStringContainsString('data-devices-view="cards"', $html);
        $this->assertStringContainsString('data-devices-view="list"', $html);
        $this->assertStringContainsString('data-devices-list hidden', $html, 'cards stay the default view');
        $this->assertSame(1, substr_count($html, 'data-device-row'));
        $this->assertSame(1, substr_count($html, 'data-device-card'));

        $start = strpos($html, 'data-devices-list hidden>');
        $end = strpos($html, 'data-devices-cards>');
        $this->assertNotFalse($start);
        $this->assertGreaterThan($start, $end);
        $list = substr($html, $start, $end - $start);
        $this->assertStringContainsString('1.15.2', $list);
        $this->assertStringContainsString(route('admin.devices.show', $device->id), $list);
        $this->assertStringContainsString(route('admin.devices.reenroll', $device->id), $list);
        $this->assertStringContainsString(route('admin.devices.delete', $device->id), $list);
        $this->assertStringContainsString(route('admin.devices.force-delete', $device->id), $list);
        // Delete and Force Delete in the list still go through the password dialog.
        $this->assertSame(2, substr_count($list, 'handleDeviceDeleteSubmit(event)'));
        $this->assertSame(2, substr_count($list, 'name="admin_password"'));
    }

    public function test_the_device_page_shows_the_windows_logo_left_of_the_overview(): void
    {
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LOGO-PC-01', 'os_name' => 'Windows 11', 'agent_version' => '1.15.2', 'status' => 'online', 'last_seen_at' => now()]);

        $html = $this->get(route('admin.devices.show', $device->id))->assertOk()->getContent();

        $logo = strpos($html, 'data-device-os-icon');
        $this->assertNotFalse($logo);
        $this->assertSame(1, substr_count($html, 'data-device-os-icon'));
        $this->assertLessThan(strpos($html, 'id="agent-version-line"'), $logo, 'the logo comes before (left of) the overview text');
    }

    public function test_the_network_tile_shows_the_connected_adapter_not_the_first_address_of_any_adapter(): void
    {
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'NET-PC-01', 'os_name' => 'Windows 11', 'agent_version' => '1.15.2', 'status' => 'online', 'last_seen_at' => now()]);

        $html = $this->get(route('admin.devices.show', $device->id))->assertOk()->getContent();

        // The tile no longer prints the first two entries of the flat address list (a link-local address of an unplugged adapter).
        $this->assertStringNotContainsString("(net.ip_addresses || []).slice(0, 2)", $html);
        $this->assertStringContainsString('data-network-active', $html);
        $this->assertStringContainsString("String(a.status || '').toLowerCase() === 'up'", $html);
        $this->assertStringContainsString("v.startsWith('169.254.')", $html);
        $this->assertStringContainsString("v.startsWith('fe80:')", $html);
    }

    public function test_the_network_tile_words_are_turkish_in_turkish(): void
    {
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'NET-PC-02', 'os_name' => 'Windows 11', 'agent_version' => '1.15.2', 'status' => 'online', 'last_seen_at' => now()]);

        $html = $this->withSession(['locale' => 'tr'])->get(route('admin.devices.show', $device->id))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/window\.dmsDeviceI18n = (\{.*?\});/s', $html, $m));
        $dict = json_decode($m[1], true);
        $this->assertIsArray($dict);
        // The page translator may also rewrite the keys, so look at the values the script can print.
        $this->assertContains('Bağlı bağdaştırıcı yok', $dict);
        $this->assertContains('bağlı', $dict);
    }

    public function test_without_devices_there_is_no_list_and_the_empty_message_shows(): void
    {
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));

        $this->get(route('admin.devices'))->assertOk()
            ->assertDontSee('data-devices-list hidden>', false)
            ->assertSee('No devices found');
    }
}
