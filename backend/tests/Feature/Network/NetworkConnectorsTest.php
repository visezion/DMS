<?php

namespace Tests\Feature\Network;

use App\Integrations\ConnectorRegistry;
use App\Integrations\Support\SafeUrl;
use App\Models\ConnectorInstance;
use App\Models\Network\NetworkAddress;
use App\Models\Network\NetworkSubnet;
use App\Services\Integrations\ConnectorManager;
use App\Services\Network\Ipv4Cidr;
use App\Services\Network\NetBoxSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NetworkConnectorsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        SafeUrl::useResolver(fn (string $host): array => ['10.1.1.10']);
    }

    protected function tearDown(): void
    {
        SafeUrl::useResolver(null);
        parent::tearDown();
    }

    private function makeInstance(string $connector, array $config = [], array $secrets = ['api_token' => 'tok-123456']): ConnectorInstance
    {
        $i = new ConnectorInstance(['connector' => $connector, 'name' => $connector, 'config' => $config + ['server_url' => 'https://tool.example.org', 'allow_private_network' => true], 'secrets' => $secrets, 'enabled' => true, 'scope' => 'platform']);
        $i->state = ConnectorInstance::STATE_ENABLED;
        $i->save();

        return $i;
    }

    public function test_the_three_connectors_are_registered_with_secret_tokens(): void
    {
        $registry = app(ConnectorRegistry::class);
        foreach (['netbox', 'librenms', 'zabbix'] as $id) {
            $this->assertTrue($registry->has($id), $id);
            $this->assertSame(['api_token'], $registry->manifest($id)->secretFields());
            $this->assertSame('network', $registry->manifest($id)->category);
        }
    }

    public function test_netbox_health_uses_the_token_and_reports_the_version(): void
    {
        Http::fake(['tool.example.org/api/status/' => Http::response(['netbox-version' => '4.1.0'], 200)]);
        $i = $this->makeInstance('netbox');

        $health = app(ConnectorManager::class)->checkHealth($i);

        $this->assertTrue($health->ok);
        $this->assertStringContainsString('4.1.0', (string) $health->message);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Token tok-123456'));
    }

    public function test_netbox_refusal_is_reported_without_echoing_the_token(): void
    {
        Http::fake(['*' => Http::response(['detail' => 'Invalid token tok-123456'], 403)]);
        $i = $this->makeInstance('netbox');

        $health = app(ConnectorManager::class)->checkHealth($i);

        $this->assertFalse($health->ok);
        $this->assertStringNotContainsString('tok-123456', (string) $health->message);
    }

    public function test_netbox_sync_pulls_pushes_and_is_idempotent(): void
    {
        $i = $this->makeInstance('netbox', ['push_addresses' => true]);
        NetworkSubnet::query()->create(['cidr' => '192.168.10.0/24', 'network_int' => Ipv4Cidr::parse('192.168.10.0/24')->network, 'prefix' => 24, 'name' => 'Labs']);
        $subnet = NetworkSubnet::query()->where('cidr', '192.168.10.0/24')->first();
        NetworkAddress::query()->create(['ip' => '192.168.10.5', 'ip_int' => 3232238085, 'mac' => 'AA-BB-CC-00-00-05', 'vendor' => 'Example', 'hostname' => 'printer.lab', 'subnet_id' => $subnet->id, 'status' => 'unknown', 'last_seen_at' => now()]);
        NetworkAddress::query()->create(['ip' => '192.168.10.6', 'ip_int' => 3232238086, 'mac' => 'AA-BB-CC-00-00-06', 'subnet_id' => $subnet->id, 'status' => 'ignored', 'last_seen_at' => now()]);

        Http::fake([
            'tool.example.org/api/ipam/prefixes/?limit=200' => Http::response(['count' => 1, 'next' => null, 'results' => [['id' => 7, 'prefix' => '10.50.0.0/24', 'description' => 'Staff', 'vlan' => ['vid' => 50]], ['id' => 8, 'prefix' => '2001:db8::/32']]], 200),
            'tool.example.org/api/ipam/prefixes/' => Http::response(['id' => 99], 201),
            'tool.example.org/api/ipam/ip-addresses/?address=*' => Http::response(['count' => 0, 'results' => []], 200),
            'tool.example.org/api/ipam/ip-addresses/' => Http::response(['id' => 5], 201),
        ]);

        $stats = app(NetBoxSync::class)->run($i);

        $this->assertSame(['pulled' => 1, 'pushed_prefixes' => 1, 'pushed_addresses' => 1, 'skipped' => 1], $stats);
        $pulled = NetworkSubnet::query()->where('cidr', '10.50.0.0/24')->firstOrFail();
        $this->assertSame('netbox', $pulled->origin);
        $this->assertSame('7', $pulled->external_id);
        $this->assertSame(50, (int) $pulled->vlan_id);
        $this->assertSame('99', $subnet->fresh()->external_id);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/api/ipam/ip-addresses/') && $r['address'] === '192.168.10.5/24' && $r['dns_name'] === 'printer.lab');
        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
        Http::assertNotSent(fn (Request $r) => str_contains((string) json_encode($r->data()), '192.168.10.6'));

        // second run: nothing new to create (a fresh fake: the first matching stub wins)
        Http::clearResolvedInstances();
        $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Http::fake([
            'tool.example.org/api/ipam/prefixes/?limit=200' => Http::response(['count' => 2, 'next' => null, 'results' => [['id' => 7, 'prefix' => '10.50.0.0/24'], ['id' => 99, 'prefix' => '192.168.10.0/24']]], 200),
            'tool.example.org/api/ipam/ip-addresses/?address=*' => Http::response(['count' => 1, 'results' => [['id' => 5]]], 200),
        ]);
        $again = app(NetBoxSync::class)->run($i);
        $this->assertSame(0, $again['pulled'] + $again['pushed_prefixes'] + $again['pushed_addresses']);
    }

    public function test_netbox_pagination_follows_only_the_path_of_the_next_link(): void
    {
        $i = $this->makeInstance('netbox');
        Http::fake([
            'tool.example.org/api/ipam/prefixes/?limit=200' => Http::response(['next' => 'https://evil.example.net/api/ipam/prefixes/?limit=200&offset=200', 'results' => [['id' => 1, 'prefix' => '10.1.0.0/24']]], 200),
            'tool.example.org/api/ipam/prefixes/?limit=200&offset=200' => Http::response(['next' => null, 'results' => [['id' => 2, 'prefix' => '10.2.0.0/24']]], 200),
            'tool.example.org/api/ipam/prefixes/' => Http::response(['id' => 3], 201),
        ]);

        app(NetBoxSync::class)->run($i);

        $this->assertTrue(NetworkSubnet::query()->where('cidr', '10.2.0.0/24')->exists());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'evil.example.net'));
    }

    public function test_a_public_or_plain_http_address_is_refused_before_any_request(): void
    {
        Http::fake();
        $i = $this->makeInstance('netbox', ['server_url' => 'https://tool.example.org', 'allow_private_network' => false]);

        $health = app(ConnectorManager::class)->checkHealth($i);

        $this->assertFalse($health->ok);
        Http::assertNothingSent();
    }

    public function test_librenms_is_read_only_and_maps_status(): void
    {
        Http::fake(['tool.example.org/api/v0/devices' => Http::response(['status' => 'ok', 'devices' => [['hostname' => '10.0.0.2', 'sysName' => 'sw1', 'status' => 1], ['hostname' => 'ap', 'ip' => '10.0.0.9', 'status' => 0]]], 200)]);
        $i = $this->makeInstance('librenms');

        $devices = app(ConnectorRegistry::class)->make('librenms')->devices(app(ConnectorManager::class)->context($i));

        $this->assertSame([['name' => 'sw1', 'ip' => '10.0.0.2', 'status' => 'up', 'source' => 'librenms'], ['name' => 'ap', 'ip' => '10.0.0.9', 'status' => 'down', 'source' => 'librenms']], $devices);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->hasHeader('X-Auth-Token', 'tok-123456'));
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
    }

    public function test_zabbix_uses_the_bearer_token_and_reads_hosts_only(): void
    {
        Http::fake(['tool.example.org/api_jsonrpc.php' => Http::response(['jsonrpc' => '2.0', 'result' => [['host' => 'h1', 'name' => 'Core switch', 'interfaces' => [['ip' => '10.0.0.2', 'available' => '1']]], ['host' => 'h2', 'interfaces' => []]], 'id' => 1], 200)]);
        $i = $this->makeInstance('zabbix');

        $devices = app(ConnectorRegistry::class)->make('zabbix')->devices(app(ConnectorManager::class)->context($i));

        $this->assertSame('Core switch', $devices[0]['name']);
        $this->assertSame('up', $devices[0]['status']);
        $this->assertSame('unknown', $devices[1]['status']);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer tok-123456') && $r['method'] === 'host.get');
        Http::assertNotSent(fn (Request $r) => in_array($r['method'], ['host.create', 'host.update', 'host.delete'], true));
    }

    public function test_a_zabbix_api_error_is_reported_as_a_failed_health_check(): void
    {
        Http::fake(['*' => Http::response(['jsonrpc' => '2.0', 'error' => ['code' => -32602, 'message' => 'Invalid params.', 'data' => 'Not authorised.'], 'id' => 1], 200)]);
        $i = $this->makeInstance('zabbix');

        $this->assertFalse(app(ConnectorManager::class)->checkHealth($i)->ok);
    }
}
