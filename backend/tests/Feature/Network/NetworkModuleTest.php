<?php

namespace Tests\Feature\Network;

use App\Domain\Remediation\ProtectionJobGuard;
use App\Models\DmsJob;
use App\Models\Network\NetworkAddress;
use App\Models\Network\NetworkMacPort;
use App\Models\Network\NetworkPort;
use App\Models\Network\NetworkSnmpCredential;
use App\Models\Network\NetworkSubnet;
use App\Models\Network\NetworkSwitch;
use App\Services\Network\DeviceMacIndex;
use App\Services\Network\DiscoveryIngestor;
use App\Services\Network\Ipv4Cidr;
use App\Services\Network\NetworkActions;
use App\Services\Network\NetworkInventory;
use App\Services\Network\NetworkJobs;
use App\Services\Network\NetworkResultIngestor;
use App\Services\Network\OuiRegistry;
use App\Services\Network\SwitchIngestor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class NetworkModuleTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function sensor(array $tags = []): \App\Models\Device
    {
        return $this->makeDevice(['hostname' => 'SENSOR-1', 'tags' => $tags ?: ['inventory' => ['network' => ['adapters' => [['name' => 'Ethernet', 'mac' => '001122334455', 'ips' => ['192.168.10.20']]], 'ip_addresses' => ['192.168.10.20']]]]]);
    }

    private function discoveryResult(array $neighbors = [], array $extra = []): array
    {
        return $extra + [
            'hostname' => 'SENSOR-1',
            'interfaces' => [['name' => 'Ethernet', 'status' => 'Up', 'mac' => '00-11-22-33-44-55', 'addresses' => [['ip' => '192.168.10.20', 'prefix' => 24]], 'gateways' => ['192.168.10.1'], 'vlan_id' => 20]],
            'neighbors' => $neighbors,
            'sweep' => ['ran' => false],
        ];
    }

    public function test_discovery_creates_the_subnet_marks_the_sensor_enrolled_and_unknown_neighbours_unknown(): void
    {
        $sensor = $this->sensor();
        $other = $this->makeDevice(['tags' => ['inventory' => ['network' => ['adapters' => [['name' => 'Ethernet', 'mac' => 'AABBCC000007', 'ips' => ['192.168.10.7']]]]]]]);

        $stats = app(DiscoveryIngestor::class)->ingest($sensor, $this->discoveryResult([
            ['ip' => '192.168.10.7', 'mac' => 'AA-BB-CC-00-00-07', 'state' => 'reachable'],
            ['ip' => '192.168.10.50', 'mac' => 'AA-BB-CC-00-00-50', 'state' => 'stale'],
            ['ip' => '192.168.10.51', 'mac' => 'FF-FF-FF-FF-FF-FF', 'state' => 'permanent'],
            ['ip' => '169.254.4.4', 'mac' => 'AA-BB-CC-00-00-51', 'state' => 'stale'],
        ]));

        $subnet = NetworkSubnet::query()->where('cidr', '192.168.10.0/24')->firstOrFail();
        $this->assertSame('auto', $subnet->origin);
        $this->assertSame('192.168.10.1', $subnet->gateway);
        $this->assertSame(20, (int) $subnet->vlan_id);
        $this->assertSame(1, $stats['subnets']);
        $this->assertSame(3, $stats['seen']);
        $this->assertSame(1, $stats['new_unknown']);

        $self = NetworkAddress::query()->where('ip', '192.168.10.20')->firstOrFail();
        $this->assertSame('enrolled', $self->status);
        $this->assertSame($sensor->id, $self->device_id);
        $this->assertSame($subnet->id, $self->subnet_id);
        $enrolled = NetworkAddress::query()->where('ip', '192.168.10.7')->firstOrFail();
        $this->assertSame($other->id, $enrolled->device_id, 'matched by MAC to the enrolled device');
        $unknown = NetworkAddress::query()->where('ip', '192.168.10.50')->firstOrFail();
        $this->assertSame('unknown', $unknown->status);
        $this->assertNull($unknown->device_id);
        $this->assertSame(0, NetworkAddress::query()->whereIn('ip', ['192.168.10.51', '169.254.4.4'])->count());

        $listed = app(NetworkInventory::class)->unknownQuery()->pluck('ip')->all();
        $this->assertSame(['192.168.10.50'], $listed);
    }

    public function test_a_second_mac_for_the_same_address_inside_the_window_is_a_conflict_but_not_after_it(): void
    {
        $sensor = $this->sensor();
        $ingest = fn (string $mac) => app(DiscoveryIngestor::class)->ingest($sensor, $this->discoveryResult([['ip' => '192.168.10.60', 'mac' => $mac, 'state' => 'reachable']]));

        $ingest('AA-BB-CC-00-00-60');
        $this->assertSame(0, $ingest('AA-BB-CC-00-00-60')['conflicts']);
        $this->assertSame(1, $ingest('AA-BB-CC-00-00-61')['conflicts']);

        $row = NetworkAddress::query()->where('ip', '192.168.10.60')->firstOrFail();
        $this->assertSame('AA-BB-CC-00-00-60', $row->previous_mac);
        $this->assertSame('AA-BB-CC-00-00-61', $row->conflict_mac);
        $this->assertSame(1, app(NetworkInventory::class)->conflictsQuery()->count());

        // a lease that changed hands long ago is not a conflict
        $row->forceFill(['last_seen_at' => now()->subHours(3)])->save();
        $this->assertSame(0, $ingest('AA-BB-CC-00-00-62')['conflicts']);
    }

    public function test_ipam_statistics_and_search(): void
    {
        $sensor = $this->sensor();
        NetworkSubnet::query()->create(['cidr' => '192.168.10.0/28', 'network_int' => Ipv4Cidr::parse('192.168.10.0/28')->network, 'prefix' => 28, 'origin' => 'manual']);
        app(DiscoveryIngestor::class)->ingest($sensor, $this->discoveryResult([['ip' => '192.168.10.5', 'mac' => 'AA-BB-CC-00-00-05', 'state' => 'reachable']], ['names' => ['192.168.10.5' => 'printer.lab']]));

        $small = app(NetworkInventory::class)->subnetStats()->first(fn ($r) => $r['subnet']->cidr === '192.168.10.0/28');
        $this->assertSame(14, $small['hosts']);
        $this->assertSame(1, $small['seen']); // .5 only: the sensor at .20 is in the /24
        $this->assertSame(1, $small['unknown']);
        $this->assertSame(7, $small['utilisation']);

        $inv = app(NetworkInventory::class);
        $this->assertSame(['192.168.10.5'], $inv->search('printer')->pluck('ip')->all());
        $this->assertSame(['192.168.10.5'], $inv->search('aa:bb:cc:00:00:05')->pluck('ip')->all());
        $this->assertSame(['192.168.10.5'], $inv->search('192.168.10.5')->pluck('ip')->all());
        $this->assertCount(0, $inv->search('zzzz'));
    }

    public function test_oui_import_understands_both_ieee_formats_and_fills_the_vendor(): void
    {
        $oui = app(OuiRegistry::class);
        $this->assertNull($oui->lookup('AA-BB-CC-00-00-01'));

        $count = $oui->import("MA-L,AABBCC,\"Example Networks, Inc.\",Somewhere\r\n28-6F-B9   (hex)\t\tNokia Shanghai Bell Co., Ltd.\r\n  junk line\r\n");
        $this->assertSame(2, $count);
        $this->assertSame('Example Networks, Inc.', $oui->lookup('aa:bb:cc:01:02:03'));
        $this->assertSame('Nokia Shanghai Bell Co., Ltd.', $oui->lookup('28-6F-B9-00-00-01'));

        app(DiscoveryIngestor::class)->ingest($this->sensor(), $this->discoveryResult([['ip' => '192.168.10.9', 'mac' => 'AA-BB-CC-00-00-09', 'state' => 'reachable']]));
        $this->assertSame('Example Networks, Inc.', NetworkAddress::query()->where('ip', '192.168.10.9')->value('vendor'));

        $this->expectException(\InvalidArgumentException::class);
        $oui->import('nothing useful');
    }

    public function test_switch_ingest_stores_ports_neighbours_rates_and_the_mac_to_port_map(): void
    {
        $sw = NetworkSwitch::query()->create(['name' => 'sw1', 'address' => '192.168.10.2']);
        $poll = fn (int $in, array $fdb) => [
            'system' => ['name' => 'sw-lab-1', 'descr' => 'Lab switch', 'uptime_seconds' => 3600],
            'interfaces' => [
                ['if_index' => 1, 'name' => 'Gi1/0/1', 'oper_status' => 'up', 'admin_status' => 'up', 'speed_mbps' => 1000, 'in_octets' => $in, 'out_octets' => 100],
                ['if_index' => 24, 'name' => 'Gi1/0/24', 'oper_status' => 'up', 'speed_mbps' => 10000],
            ],
            'neighbors' => [['local_port' => 24, 'chassis_id' => 'AA-BB-CC-00-00-99', 'port_id' => 'Gi0/1', 'system_name' => 'core-1']],
            'fdb' => $fdb, 'warnings' => ['lldp: none'],
        ];
        $ingestor = app(SwitchIngestor::class);

        $stats = $ingestor->ingest($sw, $poll(1000, [['mac' => '00-11-22-33-44-55', 'vlan' => 20, 'if_index' => 1], ['mac' => 'FF-FF-FF-FF-FF-FF', 'if_index' => 1], ['mac' => 'AA-BB-CC-00-00-05', 'if_index' => 24]]));

        $this->assertSame(['ports' => 2, 'neighbors' => 1, 'macs' => 2], $stats);
        $sw->refresh();
        $this->assertSame('ok', $sw->last_poll_status);
        $this->assertSame('sw-lab-1', $sw->sys_name);
        $uplink = NetworkPort::query()->where('switch_id', $sw->id)->where('if_index', 24)->firstOrFail();
        $this->assertSame('core-1', $uplink->neighbor_name);
        $this->assertSame('Gi0/1', $uplink->neighbor_port);

        // second poll: rate is computed, the forwarding table is replaced as a whole
        NetworkPort::query()->where('switch_id', $sw->id)->where('if_index', 1)->update(['polled_at' => now()->subSeconds(10)]);
        $ingestor->ingest($sw, $poll(1000 + 12500, [['mac' => '00-11-22-33-44-55', 'vlan' => 20, 'if_index' => 1]]));
        $port = NetworkPort::query()->where('switch_id', $sw->id)->where('if_index', 1)->firstOrFail();
        $this->assertEqualsWithDelta(10000, (int) $port->in_bps, 1000); // 12500 bytes in 10 s = 10 kbit/s
        $this->assertSame(1, NetworkMacPort::query()->where('switch_id', $sw->id)->count());

        $ingestor->recordFailure($sw, 'timeout');
        $this->assertSame('failed', $sw->fresh()->last_poll_status);
    }

    public function test_topology_maps_devices_to_ports_and_flags_uplinks(): void
    {
        $sensor = $this->sensor();
        app(DiscoveryIngestor::class)->ingest($sensor, $this->discoveryResult([['ip' => '192.168.10.5', 'mac' => 'AA-BB-CC-00-00-05', 'state' => 'reachable']]));
        $sw = NetworkSwitch::query()->create(['name' => 'sw1', 'address' => '192.168.10.2']);
        app(SwitchIngestor::class)->ingest($sw, [
            'interfaces' => [['if_index' => 1, 'name' => 'Gi1'], ['if_index' => 24, 'name' => 'Gi24']],
            'neighbors' => [['local_port' => 24, 'system_name' => 'core-1', 'chassis_id' => 'AA-BB-CC-00-00-99']],
            'fdb' => [['mac' => 'AA-BB-CC-00-00-05', 'vlan' => 20, 'if_index' => 1], ['mac' => '02-00-00-00-00-77', 'if_index' => 24]],
        ]);

        $topology = app(NetworkInventory::class)->topology($sw);

        $access = $topology['ports']->first(fn ($r) => $r['port']->if_index === 1);
        $this->assertFalse($access['uplink']);
        $this->assertSame('192.168.10.5', $access['devices'][0]['address']->ip);
        $this->assertSame(20, $access['devices'][0]['vlan']);
        $this->assertTrue($topology['ports']->first(fn ($r) => $r['port']->if_index === 24)['uplink']);
    }

    public function test_snmp_jobs_carry_the_credentials_and_they_are_removed_when_the_result_arrives(): void
    {
        $probe = $this->sensor();
        $cred = NetworkSnmpCredential::query()->create(['name' => 'ro', 'version' => 'v3', 'secrets' => ['user' => 'dms', 'auth_protocol' => 'sha256', 'auth_secret' => 'authpassphrase', 'priv_protocol' => 'aes128', 'priv_secret' => 'privpassphrase']]);
        $sw = NetworkSwitch::query()->create(['name' => 'sw1', 'address' => '192.168.10.2', 'snmp_credential_id' => $cred->id]);

        $job = app(NetworkJobs::class)->queueSwitchPoll($sw, null);

        $this->assertSame('network_snmp_poll', $job->job_type);
        $this->assertSame($probe->id, $job->target_id);
        $this->assertSame('authpassphrase', $job->payload['v3']['auth_secret']);
        $this->assertSame('192.168.10.2', $job->payload['target']['host']);
        $this->assertSame($job->id, $sw->fresh()->last_job_id);
        $this->assertStringNotContainsString('authpassphrase', json_encode(\App\Services\Protection\ProtectionPresenter::jobPayload($job->job_type, $job->payload)));
        $this->assertStringNotContainsString('authpassphrase', json_encode($cred->toArray()), 'secrets are hidden from serialisation');

        app(NetworkResultIngestor::class)->ingestJobResult($probe, $job, ['system' => ['name' => 'sw-x'], 'interfaces' => [], 'fdb' => []]);

        $this->assertStringNotContainsString('authpassphrase', json_encode($job->fresh()->payload));
        $this->assertSame('sw-x', $sw->fresh()->sys_name);
    }

    public function test_a_result_from_another_device_is_not_trusted_and_a_failure_is_recorded(): void
    {
        $probe = $this->sensor();
        $intruder = $this->makeDevice();
        $cred = NetworkSnmpCredential::query()->create(['name' => 'ro', 'version' => 'v2c', 'secrets' => ['community' => 'public-ish']]);
        $sw = NetworkSwitch::query()->create(['name' => 'sw1', 'address' => '192.168.10.2', 'snmp_credential_id' => $cred->id]);
        $job = app(NetworkJobs::class)->queueSwitchPoll($sw, null);

        app(NetworkResultIngestor::class)->ingestJobResult($intruder, $job, ['system' => ['name' => 'fake'], 'interfaces' => []]);
        $this->assertNull($sw->fresh()->sys_name);

        app(NetworkResultIngestor::class)->ingestJobResult($probe, $job, ['error_code' => 'snmp_failed', 'message' => 'The device did not answer in time.']);
        $this->assertSame('failed', $sw->fresh()->last_poll_status);
        $this->assertStringContainsString('did not answer', $sw->fresh()->last_error);
    }

    public function test_a_poll_without_credentials_or_an_online_probe_is_refused_with_a_reason(): void
    {
        $sw = NetworkSwitch::query()->create(['name' => 'sw1', 'address' => '172.16.0.2']);
        try {
            app(NetworkJobs::class)->queueSwitchPoll($sw, null);
            $this->fail('no probe');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No online computer', $e->getMessage());
        }
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_a_sweep_is_never_queued_for_a_subnet_that_was_not_opted_in(): void
    {
        $sensor = $this->sensor();
        $subnet = NetworkSubnet::query()->create(['cidr' => '192.168.10.0/24', 'network_int' => Ipv4Cidr::parse('192.168.10.0/24')->network, 'prefix' => 24]);

        try {
            app(NetworkJobs::class)->queueDiscover($sensor, $subnet);
            $this->fail('sweep must be opt-in');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Turn on the sweep', $e->getMessage());
        }
        $plain = app(NetworkJobs::class)->queueDiscover($sensor);
        $this->assertArrayNotHasKey('sweep', $plain->payload, 'passive discovery never asks for a sweep');

        $subnet->forceFill(['sweep_enabled' => true])->save();
        $swept = app(NetworkJobs::class)->queueDiscover($sensor, $subnet);
        $this->assertTrue($swept->payload['sweep']['enabled']);
        $this->assertSame('192.168.10.0/24', $swept->payload['sweep']['cidr']);
    }

    public function test_network_jobs_are_closed_to_ai_and_the_generic_job_endpoint(): void
    {
        foreach (['network_discover', 'network_snmp_poll'] as $type) {
            $violation = ProtectionJobGuard::violation($type, []);
            $this->assertSame('network_probe_person_only', $violation['code']);
        }
        $user = $this->makeUser(['jobs.write', 'jobs.read', 'devices.write']);
        $device = $this->makeDevice();
        $response = $this->postJson('/api/v1/admin/jobs', ['job_type' => 'network_discover', 'payload' => [], 'target_type' => 'device', 'target_id' => $device->id], $this->bearer($user));
        $this->assertContains($response->status(), [403, 404, 422]);
        if ($response->status() === 403) {
            $this->assertSame('network_job_type_reserved', $response->json('code'));
        }
    }

    public function test_the_subnets_page_says_when_a_sweep_is_running(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.network.subnets'))->assertOk()->assertDontSee('data-sweep-running', false);
        $device = $this->makeDevice(['hostname' => 'SWEEPER-01']);
        \App\Models\DmsJob::query()->create([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'job_type' => 'network_discover', 'status' => 'queued', 'priority' => 30,
            'payload' => ['source' => 'operator', 'sweep' => ['enabled' => true, 'cidr' => '10.20.30.0/24']], 'target_type' => 'device', 'target_id' => $device->id,
            'expires_at' => now()->addMinutes(20),
        ]);
        $this->get(route('admin.network.subnets'))->assertOk()->assertSee('data-sweep-running', false)->assertSee('10.20.30.0/24')->assertSee('SWEEPER-01');
    }

    public function test_the_pages_need_the_network_permissions(): void
    {
        $this->actingAs($this->makeUser(['devices.read']))->get('/admin/network')->assertForbidden();

        $viewer = $this->makeUser(['network.view']);
        $this->actingAs($viewer);
        foreach (['/admin/network', '/admin/network/subnets', '/admin/network/unknown', '/admin/network/switches', '/admin/network/search?q=x', '/admin/network/settings'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->post('/admin/network/subnets', ['cidr' => '10.9.0.0/24'])->assertForbidden();
        $this->post('/admin/network/switches/'.Str::uuid().'/poll')->assertForbidden();
    }

    public function test_a_manager_can_add_a_subnet_and_a_switch_and_cannot_sweep_without_probe(): void
    {
        $manager = $this->makeUser(['network.view', 'network.manage']);
        $this->actingAs($manager);

        $this->post('/admin/network/subnets', ['cidr' => '10.9.0.77/24', 'name' => 'Labs'])->assertRedirect();
        $subnet = NetworkSubnet::query()->where('cidr', '10.9.0.0/24')->firstOrFail();
        $this->post('/admin/network/subnets', ['cidr' => '10.9.0.0/24'])->assertSessionHas('network_error');

        $this->post('/admin/network/subnets/'.$subnet->id, ['name' => 'Labs', 'sweep_enabled' => 1])->assertSessionHas('network_error');
        $this->assertFalse((bool) $subnet->fresh()->sweep_enabled);

        $this->post('/admin/network/switches', ['name' => 'sw', 'address' => '127.0.0.1'])->assertSessionHas('network_error');
        $this->post('/admin/network/switches', ['name' => 'sw', 'address' => '10.9.0.2'])->assertSessionHas('status');
        $this->assertSame(1, NetworkSwitch::query()->count());
    }

    public function test_a_prober_can_enable_a_sweep_only_on_a_private_slash24_or_smaller(): void
    {
        $this->actingAs($this->makeUser(['network.view', 'network.manage', 'network.probe']));
        $big = NetworkSubnet::query()->create(['cidr' => '10.0.0.0/16', 'network_int' => Ipv4Cidr::parse('10.0.0.0/16')->network, 'prefix' => 16]);
        $public = NetworkSubnet::query()->create(['cidr' => '8.8.8.0/24', 'network_int' => Ipv4Cidr::parse('8.8.8.0/24')->network, 'prefix' => 24]);
        $ok = NetworkSubnet::query()->create(['cidr' => '10.5.5.0/24', 'network_int' => Ipv4Cidr::parse('10.5.5.0/24')->network, 'prefix' => 24]);

        $this->post('/admin/network/subnets/'.$big->id, ['sweep_enabled' => 1])->assertSessionHas('network_error');
        $this->post('/admin/network/subnets/'.$public->id, ['sweep_enabled' => 1])->assertSessionHas('network_error');
        $this->post('/admin/network/subnets/'.$ok->id, ['sweep_enabled' => 1])->assertSessionHas('status');

        $this->assertFalse((bool) $big->fresh()->sweep_enabled);
        $this->assertFalse((bool) $public->fresh()->sweep_enabled);
        $this->assertTrue((bool) $ok->fresh()->sweep_enabled);
    }

    public function test_ignore_unignore_and_the_unknown_list(): void
    {
        $manager = $this->makeUser(['network.view', 'network.manage']);
        $this->actingAs($manager);
        app(DiscoveryIngestor::class)->ingest($this->sensor(), $this->discoveryResult([['ip' => '192.168.10.70', 'mac' => 'AA-BB-CC-00-00-70', 'state' => 'reachable']]));
        $row = NetworkAddress::query()->where('ip', '192.168.10.70')->firstOrFail();

        $this->get('/admin/network/unknown')->assertOk()->assertSee('192.168.10.70');
        $this->post('/admin/network/addresses/'.$row->id.'/ignore')->assertSessionHas('status');
        $this->assertSame('ignored', $row->fresh()->status);
        $this->assertSame(0, app(NetworkInventory::class)->unknownCount());
        $this->post('/admin/network/addresses/'.$row->id.'/unignore');
        $this->assertSame(1, app(NetworkInventory::class)->unknownCount());
        $this->assertTrue(\App\Models\AuditLog::query()->where('action', 'network.address.ignored')->exists());

        // a later sighting does not bring an ignored address back
        $this->post('/admin/network/addresses/'.$row->id.'/ignore');
        app(DiscoveryIngestor::class)->ingest($this->sensor(), $this->discoveryResult([['ip' => '192.168.10.70', 'mac' => 'AA-BB-CC-00-00-70', 'state' => 'reachable']]));
        $this->assertSame('ignored', $row->fresh()->status);
    }

    public function test_how_to_enroll_opens_the_enroll_page_with_the_picked_address(): void
    {
        app(DiscoveryIngestor::class)->ingest($this->sensor(), $this->discoveryResult([['ip' => '192.168.10.71', 'mac' => 'AA-BB-CC-00-00-71', 'state' => 'reachable']]));

        // only people who may enroll see the link; it only links, nothing is queued
        $this->actingAs($this->makeUser(['network.view']))->get('/admin/network/unknown')->assertOk()->assertDontSee('data-enroll-help', false);
        $this->actingAs($this->makeUser(['network.view', 'devices.write']))->get('/admin/network/unknown')->assertOk()
            ->assertSee('How to enroll')->assertDontSee('>Enroll<', false)
            ->assertSee(e(route('admin.enroll-devices', ['ip' => '192.168.10.71', 'mac' => 'AA-BB-CC-00-00-71'])), false);

        $this->get(route('admin.enroll-devices', ['ip' => '192.168.10.71', 'mac' => 'aa-bb-cc-00-00-71']))->assertOk()
            ->assertSee('data-enroll-from-network', false)->assertSee('192.168.10.71')->assertSee('AA-BB-CC-00-00-71')->assertSee('Nothing has been sent to that device');
        $this->get(route('admin.enroll-devices', ['ip' => '<script>x</script>', 'mac' => 'zz']))->assertOk()->assertDontSee('data-enroll-from-network', false);
        $this->get(route('admin.enroll-devices'))->assertOk()->assertDontSee('data-enroll-from-network', false);
    }

    public function test_create_asset_links_the_address_when_the_asset_register_exists(): void
    {
        if (! NetworkActions::assetsAvailable()) {
            $this->markTestSkipped('The asset register is not installed.');
        }
        $manager = $this->makeUser(['network.view', 'network.manage']);
        app(DiscoveryIngestor::class)->ingest($this->sensor(), $this->discoveryResult([['ip' => '192.168.10.71', 'mac' => 'AA-BB-CC-00-00-71', 'state' => 'reachable']], ['names' => ['192.168.10.71' => 'projector-1']]));
        $row = NetworkAddress::query()->where('ip', '192.168.10.71')->firstOrFail();

        $assetId = app(NetworkActions::class)->createAsset($row, $manager, 'projector');

        $this->assertSame($assetId, $row->fresh()->asset_id);
        $this->assertSame('asset', $row->fresh()->status);
        $asset = \App\Models\Assets\Asset::query()->findOrFail($assetId);
        $this->assertSame('projector-1', $asset->name);
        $this->assertSame('projector', $asset->kind);
        $this->expectException(\RuntimeException::class);
        app(NetworkActions::class)->createAsset($row->fresh(), $manager);
    }

    public function test_credentials_are_validated_stored_encrypted_and_never_rendered(): void
    {
        $this->actingAs($this->makeUser(['network.view', 'network.manage']));

        $this->post('/admin/network/credentials', ['name' => 'weak', 'version' => 'v3', 'user' => 'u', 'auth_protocol' => 'md5', 'auth_secret' => 'longenough1', 'priv_protocol' => 'aes128', 'priv_secret' => 'longenough2'])->assertSessionHasErrors('auth_protocol');
        $this->post('/admin/network/credentials', ['name' => 'short', 'version' => 'v3', 'user' => 'u', 'auth_protocol' => 'sha256', 'auth_secret' => 'short', 'priv_protocol' => 'aes128', 'priv_secret' => 'longenough2'])->assertSessionHasErrors('auth_secret');
        $this->post('/admin/network/credentials', ['name' => 'good', 'version' => 'v2c', 'community' => 'Sup3rSecretCommunity'])->assertSessionHas('status');

        $this->assertStringNotContainsString('Sup3rSecretCommunity', (string) \DB::table('network_snmp_credentials')->value('secrets'), 'encrypted at rest');
        $this->get('/admin/network/settings')->assertOk()->assertDontSee('Sup3rSecretCommunity');
    }

    public function test_the_device_mac_index_matches_every_known_mac_form(): void
    {
        Cache::flush();
        $device = $this->makeDevice(['tags' => ['inventory' => ['windows_telemetry' => ['basic_device_identity' => ['mac_addresses' => ['AA-BB-CC-DD-EE-01']]]]]]);

        $this->assertSame($device->id, app(DeviceMacIndex::class)->find('AA-BB-CC-DD-EE-01')['device_id']);
        $this->assertNull(app(DeviceMacIndex::class)->find('AA-BB-CC-DD-EE-02'));
    }

    public function test_the_tick_queues_due_polls_and_sweeps_once_and_scrubs_expired_jobs(): void
    {
        $probe = $this->sensor();
        $cred = NetworkSnmpCredential::query()->create(['name' => 'ro', 'version' => 'v2c', 'secrets' => ['community' => 'tick-secret-1']]);
        NetworkSwitch::query()->create(['name' => 'sw1', 'address' => '192.168.10.2', 'snmp_credential_id' => $cred->id]);
        NetworkSwitch::query()->create(['name' => 'far', 'address' => '172.30.0.2', 'snmp_credential_id' => $cred->id]); // no probe near it
        NetworkSubnet::query()->create(['cidr' => '192.168.10.0/24', 'network_int' => Ipv4Cidr::parse('192.168.10.0/24')->network, 'prefix' => 24, 'sweep_enabled' => true, 'sweep_agent_device_id' => $probe->id]);

        $this->artisan('dms:network:tick')->assertSuccessful();
        $this->artisan('dms:network:tick')->assertSuccessful();

        $this->assertSame(1, DmsJob::query()->where('job_type', 'network_snmp_poll')->count(), 'one poll, not repeated within the interval');
        $swept = DmsJob::query()->where('job_type', 'network_discover')->get()->filter(fn ($j) => isset($j->payload['sweep']));
        $this->assertCount(1, $swept);
        $far = NetworkSwitch::query()->where('name', 'far')->firstOrFail();
        $this->assertSame('failed', $far->last_poll_status);

        $poll = DmsJob::query()->where('job_type', 'network_snmp_poll')->firstOrFail();
        $poll->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->artisan('dms:network:tick')->assertSuccessful();
        $this->assertStringNotContainsString('tick-secret-1', json_encode($poll->fresh()->payload));
    }

    public function test_the_wake_planner_uses_the_ipam_subnet_for_relay_and_directed_broadcast(): void
    {
        NetworkSubnet::query()->create(['cidr' => '10.20.0.0/23', 'network_int' => Ipv4Cidr::parse('10.20.0.0/23')->network, 'prefix' => 23]);
        $target = $this->makeDevice(['last_seen_at' => now()->subHours(2), 'tags' => ['inventory' => ['network' => ['adapters' => [['name' => 'Ethernet', 'mac' => '001122334466', 'ips' => ['10.20.0.15']]]]]]]);
        $relay = $this->makeDevice(['tags' => ['inventory' => ['network' => ['adapters' => [['name' => 'Ethernet', 'mac' => '0011223344FF', 'ips' => ['10.20.1.40']]]]]]]);
        $elsewhere = $this->makeDevice(['tags' => ['inventory' => ['network' => ['adapters' => [['name' => 'Ethernet', 'mac' => '0011223344EE', 'ips' => ['10.20.2.40']]]]]]]);

        $plan = app(\App\Services\Protection\WakeOnLanPlanner::class)->plan($target);

        $this->assertTrue($plan['ok'], json_encode($plan));
        $this->assertSame($relay->id, $plan['relay']->id, 'the relay is in the same /23 although in another /24');
        $this->assertNotSame($elsewhere->id, $plan['relay']->id);
        $this->assertSame('10.20.1.255', $plan['target']['broadcast']);
    }
}
