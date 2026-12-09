<?php

namespace Tests\Feature\Printing;

use App\Models\AuditLog;
use App\Models\ConnectorInstance;
use App\Models\DeviceGroup;
use App\Models\Printing\Printer;
use App\Models\Printing\PrinterAssignment;
use App\Services\Printing\PrinterService;
use App\Services\Printing\PrintSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** PrinterService: validation with PrintingRules, assignments that mark PCs dirty, audit without secrets. */
class PrinterServiceTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function cups(array $secrets = []): ConnectorInstance
    {
        return ConnectorInstance::query()->create([
            'id' => (string) Str::uuid(), 'connector' => 'cups', 'name' => 'CUPS', 'enabled' => true,
            'config' => ['host' => 'print.example.org', 'ipp_port' => 631, 'use_tls' => true], 'secrets' => $secrets,
        ]);
    }

    private function valid(array $o = []): array
    {
        return $o + ['name' => 'Lab 1 Printer', 'kind' => 'tcpip', 'host' => '10.1.2.3', 'port' => 9100, 'protocol' => 'raw', 'driver_name' => 'Generic Text Only', 'enabled' => true];
    }

    /** @return iterable<string,array{0:array<string,mixed>,1:string}> */
    public static function injections(): iterable
    {
        yield 'name with shell' => [['name' => 'x; rm -rf /'], 'name'];
        yield 'name with newline' => [['name' => "Lab\n1"], 'name'];
        yield 'host with space and command' => [['host' => 'a b; calc'], 'host'];
        yield 'host with userinfo' => [['host' => 'user@10.0.0.1'], 'host'];
        yield 'ipv6 host' => [['host' => '[::1]'], 'host'];
        yield 'driver with quote' => [['driver_name' => 'X"; evil'], 'driver_name'];
        yield 'lpr queue with slash' => [['lpr_queue' => '../q', 'protocol' => 'lpr'], 'lpr_queue'];
        yield 'port zero' => [['port' => 0], 'port'];
        yield 'port text' => [['port' => '91a'], 'port'];
        yield 'protocol unknown' => [['protocol' => 'telnet'], 'protocol'];
        yield 'no driver' => [['driver_name' => ''], 'driver_name'];
    }

    /**
     * @dataProvider injections
     *
     * @param  array<string,mixed>  $override
     */
    public function test_validation_rejects_injection_strings(array $override, string $field): void
    {
        try {
            app(PrinterService::class)->create($this->valid($override));
            $this->fail('expected a validation error for '.$field);
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
        $this->assertSame(0, Printer::query()->count());
    }

    public function test_ipp_and_smb_queue_and_url_rules(): void
    {
        $cups = $this->cups();
        $service = app(PrinterService::class);
        foreach ([
            ['kind' => 'ipp', 'ipp_url' => 'ipps://u:p@print.example.org/x', 'name' => 'A1'],
            ['kind' => 'ipp', 'ipp_url' => 'http://print.example.org/x', 'name' => 'A2'],
            ['kind' => 'ipp', 'connector_instance_id' => $cups->id, 'queue_name' => "q'; id", 'name' => 'A3'],
            ['kind' => 'smb', 'connector_instance_id' => $cups->id, 'queue_name' => 'share', 'name' => 'A4'],
            ['kind' => 'smb', 'name' => 'A5', 'queue_name' => 'share'],
        ] as $bad) {
            try {
                $service->create($bad);
                $this->fail('expected a validation error for '.json_encode($bad));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, Printer::query()->count());

        $ok = $service->create(['kind' => 'ipp', 'connector_instance_id' => $cups->id, 'queue_name' => 'lab1', 'name' => 'Lab 1', 'enabled' => true]);
        $this->assertSame('ipps://print.example.org:631/printers/lab1', $ok->ipp_url, 'the backend builds the address for a CUPS queue');
    }

    public function test_a_name_is_unique_and_a_missing_package_is_refused(): void
    {
        $service = app(PrinterService::class);
        $service->create($this->valid());
        foreach ([$this->valid(), $this->valid(['name' => 'Other', 'driver_package_version_id' => (string) Str::uuid()])] as $bad) {
            try {
                $service->create($bad);
                $this->fail('expected a validation error');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(1, Printer::query()->count());
    }

    public function test_assigning_and_unassigning_sends_the_change_to_the_devices_at_once(): void
    {
        $printer = app(PrinterService::class)->create($this->valid());
        $device = $this->makeDevice();
        $inGroup = $this->makeDevice();
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2']);
        DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $inGroup->id]);

        $marked = [];
        $this->partialMock(PrintSyncService::class, function ($m) use (&$marked) {
            // Changes go out at once (syncNow marks and queues, bounded); the reconciler picks up the rest.
            $m->shouldReceive('syncNow')->andReturnUsing(function (array $ids) use (&$marked) {
                $marked[] = $ids;

                return 0;
            });
        });
        $service = app(PrinterService::class);

        $service->assign($printer, 'device', $device->id);
        $service->assign($printer, 'group', $group->id);
        $this->assertContains([$device->id], $marked);
        $this->assertContains([$inGroup->id], $marked);
        $this->assertSame(2, PrinterAssignment::query()->count());
        $this->assertSame(2, $service->affectedCount($printer));

        $marked = [];
        $groupAssignment = PrinterAssignment::query()->where('target_type', 'group')->firstOrFail();
        $service->unassign($printer, (string) $groupAssignment->id);
        $this->assertContains([$inGroup->id], $marked);
        $this->assertSame(1, PrinterAssignment::query()->count());

        $marked = [];
        $this->assertSame(1, $service->delete($printer));
        $this->assertContains([$device->id], $marked, 'a deleted printer marks the PCs it reached');
        $this->assertSame(0, PrinterAssignment::query()->count());
    }

    public function test_an_unknown_target_is_refused(): void
    {
        $printer = app(PrinterService::class)->create($this->valid());
        foreach ([['device', (string) Str::uuid()], ['group', (string) Str::uuid()], ['device', 'not-a-uuid'], ['user', (string) Str::uuid()]] as [$type, $id]) {
            try {
                app(PrinterService::class)->assign($printer, $type, $id);
                $this->fail('expected a validation error');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('target_id', $e->errors());
            }
        }
        $this->assertSame(0, PrinterAssignment::query()->count());
    }

    public function test_the_audit_trail_has_no_secrets(): void
    {
        $cups = $this->cups(['ssh_private_key' => 'SECRETKEYVALUE-123', 'ssh_private_key_passphrase' => 'SECRETPASS-456']);
        $service = app(PrinterService::class);
        $printer = $service->create(['kind' => 'ipp', 'connector_instance_id' => $cups->id, 'queue_name' => 'lab1', 'name' => 'Lab 1', 'enabled' => true]);
        $service->update($printer, ['location' => 'Room 4']);
        $service->assign($printer, 'device', $this->makeDevice()->id);
        $service->delete($printer);

        $rows = AuditLog::query()->where('action', 'like', 'printing.%')->get();
        $this->assertSame(['printing.assignment.created', 'printing.printer.created', 'printing.printer.deleted', 'printing.printer.updated'], $rows->pluck('action')->sort()->values()->all());
        $json = json_encode($rows->toArray());
        $this->assertStringNotContainsString('SECRETKEYVALUE', $json);
        $this->assertStringNotContainsString('SECRETPASS', $json);
    }
}
