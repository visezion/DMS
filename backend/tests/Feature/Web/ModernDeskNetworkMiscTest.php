<?php

namespace Tests\Feature\Web;

use App\Models\Network\NetworkAddress;
use App\Models\Network\NetworkPort;
use App\Models\Network\NetworkSubnet;
use App\Models\Network\NetworkSwitch;
use App\Models\Remote\RemoteDeviceLink;
use App\Models\Remote\RemoteSession;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Modern view, Network, Remote support, Profile, Security keys, Endpoint file backup and Automation runs: every page has its own bespoke layout
 * (topology map, rack, Spotlight, ID badge, keychain, switchboard, vault, flight recorder) on top of the same forms, routes and field names.
 */
class ModernDeskNetworkMiscTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function seedNetwork(): array
    {
        $subnet = NetworkSubnet::query()->create(['cidr' => '10.20.0.0/24', 'network_int' => ip2long('10.20.0.0'), 'prefix' => 24, 'name' => 'LAB-A', 'vlan_id' => 20, 'origin' => 'manual']);
        $addr = NetworkAddress::query()->create(['subnet_id' => $subnet->id, 'ip' => '10.20.0.7', 'ip_int' => ip2long('10.20.0.7'), 'mac' => 'AA:BB:CC:00:07:06', 'vendor' => 'HP', 'status' => 'unknown', 'first_seen_at' => now(), 'last_seen_at' => now(), 'seen_count' => 1]);
        $switch = NetworkSwitch::query()->create(['name' => 'CORE-SW-1', 'address' => '10.20.0.2', 'port' => 161, 'enabled' => true, 'poll_interval_minutes' => 60, 'last_poll_status' => 'ok', 'last_polled_at' => now()]);
        foreach ([1, 2, 3] as $i) {
            NetworkPort::query()->create(['switch_id' => $switch->id, 'if_index' => $i, 'name' => 'GI1/0/'.$i, 'speed_mbps' => 1000, 'oper_status' => $i === 3 ? 'down' : 'up', 'in_bps' => 2000000, 'out_bps' => 500000, 'polled_at' => now()]);
        }
        \Illuminate\Support\Facades\DB::table('network_mac_ports')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $switch->tenant_id, 'switch_id' => $switch->id, 'if_index' => 1, 'mac' => 'AA:BB:CC:00:07:06', 'vlan_key' => 20, 'seen_at' => now()]);

        return [$subnet, $addr, $switch];
    }

    /** Every visible English text of the page has a Turkish entry (the English page is checked against the Turkish dictionary). */
    private function assertTurkishComplete(string $url): void
    {
        $html = (string) $this->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($html, 'tr', ['gbit', 'mbit'])), $url);
    }

    public function test_the_network_pages_have_their_own_layouts_and_keep_every_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        [$subnet, $addr, $switch] = $this->seedNetwork();

        $index = (string) $this->withSession(['locale' => 'en'])->get(route('admin.network.index'))->assertOk()->getContent();
        $this->assertStringContainsString('mu-only nt-root', $index);
        $this->assertStringContainsString('data-mu-desk="network-index"', $index);
        $this->assertStringContainsString('data-net-switches', $index);
        $this->assertStringContainsString('data-net-subnets', $index);
        $this->assertStringContainsString('html[data-ui="modern"] [data-net-classic] { display: none !important; }', $index);
        $this->assertStringContainsString('data-count-subnets', $index); // the classic page stays underneath

        $subnets = (string) $this->withSession(['locale' => 'en'])->get(route('admin.network.subnets'))->assertOk()->getContent();
        $this->assertStringContainsString('data-net-space', $subnets);
        $this->assertStringContainsString('id="subnet-'.$subnet->id.'"', $subnets);
        $this->assertStringContainsString('action="'.route('admin.network.subnets.update', ['subnetId' => $subnet->id]).'"', $subnets);
        $this->assertStringContainsString('action="'.route('admin.network.subnets.delete', ['subnetId' => $subnet->id]).'"', $subnets);
        $this->assertStringContainsString('action="'.route('admin.network.subnets.store').'"', $subnets);

        $unknown = (string) $this->withSession(['locale' => 'en'])->get(route('admin.network.unknown'))->assertOk()->getContent();
        $this->assertStringContainsString('data-net-unknown', $unknown);
        $this->assertStringContainsString('action="'.route('admin.network.addresses.ignore', ['addressId' => $addr->id]).'"', $unknown);
        $this->assertStringContainsString('name="_token"', $unknown);

        $switches = (string) $this->withSession(['locale' => 'en'])->get(route('admin.network.switches'))->assertOk()->getContent();
        $this->assertStringContainsString('data-net-rack', $switches);
        $this->assertStringContainsString('2 of 3 ports up', $switches);
        $this->assertStringContainsString('action="'.route('admin.network.switches.poll', ['switchId' => $switch->id]).'"', $switches);
        $this->assertStringContainsString('action="'.route('admin.network.switches.store').'"', $switches);

        $one = (string) $this->withSession(['locale' => 'en'])->get(route('admin.network.switches.show', ['switchId' => $switch->id]))->assertOk()->getContent();
        $this->assertStringContainsString('data-net-faceplate', $one);
        $this->assertStringContainsString('href="#port-2"', $one);
        $this->assertStringContainsString('id="port-3"', $one);
        $this->assertStringContainsString('action="'.route('admin.network.switches.delete', ['switchId' => $switch->id]).'"', $one);
        $this->assertStringContainsString('action="'.route('admin.network.switches.update', ['switchId' => $switch->id]).'"', $one);

        $search = (string) $this->withSession(['locale' => 'en'])->get(route('admin.network.search', ['q' => 'HP']))->assertOk()->getContent();
        $this->assertStringContainsString('data-mu-desk="network-search"', $search);
        $this->assertStringContainsString('name="q"', $search);
        $this->assertStringContainsString('data-search-results', $search);
        $this->assertStringContainsString('10.20.0.7', $search);

        $settings = (string) $this->withSession(['locale' => 'en'])->get(route('admin.network.settings'))->assertOk()->getContent();
        $this->assertStringContainsString('data-mu-desk="network-settings"', $settings);
        $this->assertStringContainsString('action="'.route('admin.network.credentials.store').'"', $settings);
        $this->assertStringContainsString('action="'.route('admin.network.oui.import').'"', $settings);
    }

    public function test_the_network_pages_are_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        [, , $switch] = $this->seedNetwork();

        $this->assertTurkishComplete(route('admin.network.index'));
        $this->assertTurkishComplete(route('admin.network.subnets'));
        $this->assertTurkishComplete(route('admin.network.unknown'));
        $this->assertTurkishComplete(route('admin.network.switches'));
        $this->assertTurkishComplete(route('admin.network.switches.show', ['switchId' => $switch->id]));
        $this->assertTurkishComplete(route('admin.network.search', ['q' => 'HP']));
        $this->assertTurkishComplete(route('admin.network.search', ['q' => 'zzzz-nothing']));
        $this->assertTurkishComplete(route('admin.network.settings'));
    }

    public function test_the_network_empty_states_render(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.network.index'))->assertOk()->getContent();
        $this->assertStringContainsString('No subnets yet', $html);
        $this->assertStringContainsString('Nothing unknown right now.', (string) $this->get(route('admin.network.unknown'))->getContent());
        $this->assertStringContainsString('No switches added yet.', (string) $this->get(route('admin.network.switches'))->getContent());
        $this->assertTurkishComplete(route('admin.network.index'));
        $this->assertTurkishComplete(route('admin.network.unknown'));
        $this->assertTurkishComplete(route('admin.network.switches'));
    }

    public function test_the_profile_is_an_id_badge_with_the_same_forms(): void
    {
        $user = $this->makeSuperAdmin();
        $this->actingAs($user);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.profile'))->assertOk()->getContent();
        $this->assertStringContainsString('mu-only pf-badge', $html);
        $this->assertStringContainsString('data-pf-mfa="off"', $html);
        $this->assertStringContainsString('href="#pf-mfa"', $html);
        $this->assertStringContainsString('id="pf-preferences"', $html);
        $this->assertStringContainsString('id="pf-password"', $html);
        $this->assertStringContainsString('action="'.route('admin.profile.update').'"', $html);
        $this->assertStringContainsString('name="current_password"', $html);
        $this->assertStringContainsString('action="'.route('admin.profile.mfa.setup').'"', $html);
        $this->assertStringContainsString('action="'.route('admin.profile.mfa.enable').'"', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-pf-classic] { display: none !important; }', $html);
        $this->assertTurkishComplete(route('admin.profile'));
    }

    public function test_the_security_keys_page_is_a_keychain_and_keeps_the_password_confirmations(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.account.keys'))->assertOk()->getContent();
        $this->assertStringContainsString('mu-only kc-ring', $html);
        $this->assertStringContainsString('data-kc-count>0<', $html);
        $this->assertStringContainsString('action="'.route('admin.account.recovery').'"', $html);
        $this->assertStringContainsString('name="current_password"', $html);
        $this->assertStringContainsString('id="key-add"', $html);
        $this->assertTurkishComplete(route('admin.account.keys'));
    }

    public function test_remote_support_is_a_switchboard(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice(['hostname' => 'LAB1-PC01']);
        $session = RemoteSession::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'provider' => 'GUACAMOLE', 'method' => 'RDP', 'reason' => 'FIX', 'policy_mode' => 'consent_required', 'unattended' => false, 'consent_result' => 'pending', 'status' => 'awaiting_approval', 'max_minutes' => 60]);
        RemoteDeviceLink::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'provider' => 'GUACAMOLE', 'external_id' => 'node//abc', 'match_method' => 'hostname', 'status' => 'suggested']);

        $list = (string) $this->withSession(['locale' => 'en'])->get(route('admin.remote.sessions'))->assertOk()->getContent();
        $this->assertStringContainsString('data-mu-desk="remote-sessions"', $list);
        $this->assertStringContainsString('data-rm-live', $list);
        $this->assertStringContainsString('href="'.route('admin.remote.sessions.show', ['id' => $session->id]).'"', $list);
        $this->assertStringContainsString('data-rm-filter', $list);

        $one = (string) $this->withSession(['locale' => 'en'])->get(route('admin.remote.sessions.show', ['id' => $session->id]))->assertOk()->getContent();
        $this->assertStringContainsString('data-rm-steps', $one);
        $this->assertStringContainsString('action="'.route('admin.remote.sessions.approve', ['id' => $session->id]).'"', $one);
        $this->assertStringContainsString('name="confirm_password"', $one);
        $this->assertStringContainsString('action="'.route('admin.remote.sessions.decline', ['id' => $session->id]).'"', $one);

        $links = (string) $this->withSession(['locale' => 'en'])->get(route('admin.remote.links'))->assertOk()->getContent();
        $this->assertStringContainsString('data-rm-pairs', $links);
        $this->assertStringContainsString('action="'.route('admin.remote.links.confirm', ['id' => RemoteDeviceLink::query()->value('id')]).'"', $links);

        $rules = (string) $this->withSession(['locale' => 'en'])->get(route('admin.remote.rules'))->assertOk()->getContent();
        $this->assertStringContainsString('data-mu-desk="remote-rules"', $rules);
        $this->assertStringContainsString('action="'.route('admin.remote.rules.save').'"', $rules);

        foreach ([route('admin.remote.sessions'), route('admin.remote.sessions.show', ['id' => $session->id]), route('admin.remote.links'), route('admin.remote.rules')] as $url) {
            $this->assertTurkishComplete($url);
        }
    }

    public function test_endpoint_file_backup_is_a_vault_and_automation_runs_a_flight_recorder(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $ep = (string) $this->withSession(['locale' => 'en'])->get(route('admin.backups.endpoints'))->assertOk()->getContent();
        $this->assertStringContainsString('data-mu-desk="backups-endpoints"', $ep);
        $this->assertStringContainsString('data-mu-desk="backups-endpoints-activity"', $ep);
        $this->assertStringContainsString('action="'.route('admin.backups.endpoints.policies.store').'"', $ep);
        $this->assertStringContainsString('name="env_values[]"', $ep);

        $runs = (string) $this->withSession(['locale' => 'en'])->get(route('admin.automation.runs'))->assertOk()->getContent();
        $this->assertStringContainsString('data-mu-desk="automation-runs"', $runs);
        $this->assertStringContainsString('data-runs', $runs);

        $this->assertTurkishComplete(route('admin.backups.endpoints'));
        $this->assertTurkishComplete(route('admin.automation.runs'));
    }
}
