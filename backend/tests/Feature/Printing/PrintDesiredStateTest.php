<?php

namespace Tests\Feature\Printing;

use App\Services\Printing\PrintDesiredState;
use App\Services\Printing\PrintingSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The per-device desired state: union over direct and group assignments, enabled printers only, authority, canonical hash. */
class PrintDesiredStateTest extends TestCase
{
    use PrintingSyncFixtures;
    use RefreshDatabase;

    private function state($device): array
    {
        return app(PrintDesiredState::class)->forDevice($device);
    }

    public function test_the_union_over_direct_and_group_assignments_lists_each_printer_once_sorted_by_key(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $groupA = $this->makeGroup([$device->id], 'A');
        $groupB = $this->makeGroup([$device->id], 'B');
        $other = $this->makeGroup([], 'Other');
        $shared = $this->ippPrinter('Shared', 'shared');
        $onlyA = $this->ippPrinter('Only A', 'a');
        $direct = $this->ippPrinter('Direct', 'direct');
        $elsewhere = $this->ippPrinter('Elsewhere', 'else');
        $this->assign($shared, 'group', $groupA->id);
        $this->assign($shared, 'group', $groupB->id);
        $this->assign($shared, 'device', $device->id);
        $this->assign($onlyA, 'group', $groupA->id);
        $this->assign($direct, 'device', $device->id);
        $this->assign($elsewhere, 'group', $other->id);

        $payload = $this->state($device)['payload'];

        $keys = array_column($payload['printers'], 'key');
        $expected = [$shared->id, $onlyA->id, $direct->id];
        sort($expected);
        $this->assertSame($expected, $keys);
        $this->assertTrue($payload['manage_printers']);
        $this->assertSame(1, $payload['schema']);
        $this->assertNull($payload['papercut']);
    }

    public function test_a_disabled_printer_is_left_out(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $on = $this->ippPrinter('On', 'on');
        $off = $this->ippPrinter('Off', 'off', ['enabled' => false]);
        $this->assign($on, 'device', $device->id);
        $this->assign($off, 'device', $device->id);

        $this->assertSame([$on->id], array_column($this->state($device)['payload']['printers'], 'key'));
    }

    public function test_papercut_print_deploy_sends_no_printers_and_manage_printers_false(): void
    {
        $this->printingOn('papercut_print_deploy');
        $device = $this->makeDevice();
        $this->assign($this->ippPrinter('Lab', 'lab'), 'device', $device->id);

        $payload = $this->state($device)['payload'];

        $this->assertFalse($payload['manage_printers']);
        $this->assertSame([], $payload['printers']);
    }

    public function test_entries_follow_the_contract_for_each_kind(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $cups = $this->connector('cups', ['host' => 'print.example.org', 'ipp_port' => 631, 'use_tls' => true]);
        $smb = $this->connector('smb_print_server', ['host' => 'smb.example.org']);
        $viaCups = $this->ippPrinter('Via CUPS', 'x', ['ipp_url' => null, 'connector_instance_id' => $cups->id, 'queue_name' => 'lab1']);
        $share = $this->ippPrinter('Share', 'x', ['kind' => 'smb', 'ipp_url' => null, 'connector_instance_id' => $smb->id, 'queue_name' => 'lab1-laser', 'driver_name' => 'HP Universal Printing PCL 6']);
        $direct = $this->ippPrinter('Room 204', 'x', ['kind' => 'tcpip', 'ipp_url' => null, 'host' => '10.1.2.3', 'port' => 9100, 'protocol' => 'raw', 'driver_name' => 'Generic Text Only']);
        foreach ([$viaCups, $share, $direct] as $p) {
            $this->assign($p, 'device', $device->id);
        }

        $byName = collect($this->state($device)['payload']['printers'])->keyBy('name');

        $this->assertSame(['key' => $viaCups->id, 'name' => 'Via CUPS', 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org:631/printers/lab1'], $byName['Via CUPS']);
        $this->assertSame(['key' => $share->id, 'name' => 'Share', 'kind' => 'smb', 'host' => 'smb.example.org', 'queue' => 'lab1-laser', 'driver' => 'HP Universal Printing PCL 6'], $byName['Share']);
        $this->assertSame(['key' => $direct->id, 'name' => 'Room 204', 'kind' => 'tcpip', 'host' => '10.1.2.3', 'port' => 9100, 'protocol' => 'raw', 'lpr_queue' => '', 'driver' => 'Generic Text Only'], $byName['Room 204']);
    }

    public function test_an_incomplete_printer_is_skipped_not_sent(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $bad = $this->ippPrinter('Bad', 'x', ['kind' => 'smb', 'ipp_url' => null, 'connector_instance_id' => null, 'queue_name' => 'q']);
        $this->assign($bad, 'device', $device->id);

        $state = $this->state($device);

        $this->assertSame([], $state['payload']['printers']);
        $this->assertSame(['Bad'], $state['skipped']);
    }

    public function test_the_hash_is_stable_canonical_and_changes_with_the_content(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $printer = $this->ippPrinter('Lab', 'lab');
        $this->assign($printer, 'device', $device->id);

        $first = $this->state($device);
        $second = $this->state($device);
        $this->assertSame($first['hash'], $second['hash']);
        $this->assertSame($first['hash'], $first['payload']['desired_hash']);
        $this->assertSame(64, strlen($first['hash']));

        // The core is every payload field except schema and desired_hash (default_printer is there for agents 1.13.0 and newer).
        $core = array_diff_key($first['payload'], ['schema' => true, 'desired_hash' => true]);
        $this->assertSame(hash('sha256', PrintDesiredState::canonical($core)), $first['hash']);
        // Key order of the input never matters.
        $this->assertSame(PrintDesiredState::canonical(['b' => 1, 'a' => ['y' => 2, 'x' => 1]]), PrintDesiredState::canonical(['a' => ['x' => 1, 'y' => 2], 'b' => 1]));
        $this->assertSame('{"a":"ü/x"}', PrintDesiredState::canonical(['a' => 'ü/x']));

        $printer->update(['ipp_url' => 'ipps://print.example.org:631/printers/other']);
        $this->assertNotSame($first['hash'], $this->state($device)['hash']);
    }

    public function test_papercut_block_is_null_without_connector_or_package_and_present_with_both(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();

        $this->assertNull($this->state($device)['payload']['papercut']);

        app(PrintingSettings::class)->setPapercutPackageVersionId((string) \Illuminate\Support\Str::uuid());
        $this->assertNull($this->state($device)['payload']['papercut']); // package but no connector

        $this->connector('papercut', ['server_host' => 'papercut.example.org', 'client_port' => 9191]);
        $this->assertSame(
            ['present' => true, 'config' => ['server-name' => 'papercut.example.org', 'server-ip' => '', 'server-port' => '9191']],
            $this->state($device)['payload']['papercut'],
        );
    }

    public function test_papercut_ip_host_goes_to_server_ip_and_never_carries_secrets(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        app(PrintingSettings::class)->setPapercutPackageVersionId((string) \Illuminate\Support\Str::uuid());
        $instance = $this->connector('papercut', ['server_host' => '10.0.0.5', 'server_name' => 'pc.example.org', 'client_port' => 9191]);
        $instance->update(['secrets' => ['xmlrpc_token' => 'super-secret-token', 'health_key' => 'health-secret']]);

        $json = json_encode($this->state($device)['payload']);

        $this->assertStringContainsString('"server-ip":"10.0.0.5"', $json);
        $this->assertStringContainsString('"server-name":"pc.example.org"', $json);
        $this->assertStringNotContainsString('secret', $json);
    }
}
