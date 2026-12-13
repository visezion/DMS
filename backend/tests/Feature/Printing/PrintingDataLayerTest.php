<?php

namespace Tests\Feature\Printing;

use App\Exceptions\Tenancy\CrossTenantViolationException;
use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\Printing\PrintDeviceState;
use App\Models\Printing\PrintDeviceSync;
use App\Models\Printing\Printer;
use App\Models\Printing\PrinterAssignment;
use App\Models\Printing\PrintServerChange;
use App\Models\Tenant;
use App\Services\Printing\PrintingSettings;
use App\Support\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\ForcesMultiTenantMode;
use Tests\TestCase;

/** Printing tables, models, permissions and settings: tenant scoping and reversibility. */
class PrintingDataLayerTest extends TestCase
{
    use ForcesMultiTenantMode;
    use RefreshDatabase;

    private const TABLES = ['printers', 'printer_assignments', 'print_device_syncs', 'print_device_states', 'print_server_changes'];

    private function tenant(string $slug): Tenant
    {
        return Tenant::query()->create(['name' => 'Org '.$slug, 'slug' => $slug, 'status' => 'active']);
    }

    private function connector(Tenant $t): ConnectorInstance
    {
        return Tenancy::runForTenant($t, fn () => ConnectorInstance::query()->create([
            'id' => (string) Str::uuid(), 'connector' => 'cups', 'name' => 'CUPS', 'enabled' => true, 'config' => ['host' => 'print.example.org'], 'secrets' => [],
        ]));
    }

    private function ippPrinter(Tenant $t, string $name, string $suffix = 'a'): Printer
    {
        return Tenancy::runForTenant($t, fn () => Printer::query()->create(['id' => (string) Str::uuid(), 'name' => $name, 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org:631/printers/'.$suffix]));
    }

    public function test_tables_and_permissions_exist(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
            $this->assertTrue(Schema::hasColumn($table, 'tenant_id'), $table);
        }
        foreach (['printing.view', 'printing.manage', 'printing.deploy'] as $slug) {
            $this->assertTrue(DB::table('permissions')->where('slug', $slug)->exists(), $slug);
        }
    }

    public function test_the_printing_migrations_roll_back_and_come_back(): void
    {
        $files = [];
        foreach (glob(base_path('database/migrations').'/2026_12_17_1000*.php') as $f) {
            $files[] = 'database/migrations/'.basename($f);
        }
        sort($files);
        $this->assertGreaterThanOrEqual(6, count($files));
        foreach (array_reverse($files) as $file) {
            Artisan::call('migrate:rollback', ['--path' => $file, '--force' => true]);
        }
        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), $table.' should be gone');
        }
        $this->assertFalse(DB::table('permissions')->where('slug', 'printing.view')->exists());
        foreach ($files as $file) {
            Artisan::call('migrate', ['--path' => $file, '--force' => true]);
        }
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table.' should be back');
        }
    }

    public function test_the_print_profile_migrations_roll_back_and_come_back(): void
    {
        $tables = ['print_profiles', 'print_profile_printers', 'print_profile_assignments', 'print_tickets', 'print_captures'];
        $files = [];
        foreach (glob(base_path('database/migrations').'/2026_12_20_1000*.php') as $f) {
            $files[] = 'database/migrations/'.basename($f);
        }
        sort($files);
        $this->assertCount(4, $files);
        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'tenant_id'), $table);
        }
        foreach (array_reverse($files) as $file) {
            Artisan::call('migrate:rollback', ['--path' => $file, '--force' => true]);
        }
        foreach ($tables as $table) {
            $this->assertFalse(Schema::hasTable($table), $table.' should be gone');
        }
        $this->assertFalse(Schema::hasColumn('print_device_states', 'settings_status'));
        $this->assertFalse(Schema::hasColumn('print_device_syncs', 'default_printer_status'));
        $this->assertFalse(Schema::hasColumn('print_device_syncs', 'papercut_status'));
        $this->assertTrue(Schema::hasTable('printers'), 'the printers stay');
        foreach ($files as $file) {
            Artisan::call('migrate', ['--path' => $file, '--force' => true]);
        }
        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table), $table.' should be back');
        }
        $this->assertTrue(Schema::hasColumn('print_device_states', 'settings_status'));
    }

    public function test_a_printer_cannot_point_at_another_tenants_connector(): void
    {
        $a = $this->tenant('org-a');
        $b = $this->tenant('org-b');
        $connectorA = $this->connector($a);

        $this->expectException(CrossTenantViolationException::class);
        Tenancy::runForTenant($b, fn () => Printer::query()->create(['id' => (string) Str::uuid(), 'name' => 'Bad', 'kind' => 'smb', 'queue_name' => 'q', 'connector_instance_id' => $connectorA->id]));
    }

    public function test_an_assignment_cannot_use_another_tenants_printer(): void
    {
        $a = $this->tenant('org-a');
        $b = $this->tenant('org-b');
        $printerA = $this->ippPrinter($a, 'Lab A');

        $this->expectException(CrossTenantViolationException::class);
        Tenancy::runForTenant($b, fn () => PrinterAssignment::query()->create(['id' => (string) Str::uuid(), 'printer_id' => $printerA->id, 'target_type' => 'group', 'target_id' => (string) Str::uuid()]));
    }

    public function test_rows_are_invisible_across_tenants_and_the_name_is_unique_per_tenant(): void
    {
        $a = $this->tenant('org-a');
        $b = $this->tenant('org-b');
        $this->ippPrinter($a, 'Lab 1', 'a');
        $this->ippPrinter($b, 'Lab 1', 'b'); // the same display name in another organisation is fine
        $this->assertSame(1, Tenancy::runForTenant($a, fn () => Printer::query()->count()));
        $this->assertSame(1, Tenancy::runForTenant($b, fn () => Printer::query()->count()));

        $this->expectException(QueryException::class);
        $this->ippPrinter($a, 'Lab 1', 'a2');
    }

    public function test_sync_state_and_change_rows_work_with_casts_and_unique_keys(): void
    {
        $a = $this->tenant('org-a');
        $connector = $this->connector($a);
        Tenancy::runForTenant($a, function () use ($connector) {
            $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB-1', 'os_name' => 'Windows 11', 'agent_version' => '1.10.0', 'status' => 'online', 'tags' => []]);
            $sync = PrintDeviceSync::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id]);
            $sync->refresh();
            $this->assertTrue($sync->dirty);
            $this->assertSame('idle', $sync->status);
            $this->assertSame(0, $sync->attempts);

            PrintDeviceState::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'local_name' => 'Lab 1', 'status' => 'installed', 'observed_at' => now()]);
            $this->assertInstanceOf(\Carbon\Carbon::class, PrintDeviceState::query()->first()->observed_at);

            $change = PrintServerChange::query()->create(['id' => (string) Str::uuid(), 'connector_instance_id' => $connector->id, 'action' => 'create_queue', 'queue_name' => 'lab1', 'after' => ['uri' => 'ipp://x'], 'status' => 'ok', 'duration_ms' => 12]);
            $this->assertSame(['uri' => 'ipp://x'], $change->fresh()->after);

            try {
                PrintDeviceState::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'local_name' => 'Lab 1', 'status' => 'failed']);
                $this->fail('device_id + local_name must be unique');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    public function test_settings_default_off_dms_authority_and_round_trip(): void
    {
        $a = $this->tenant('org-a');
        Tenancy::runForTenant($a, function () {
            $s = new PrintingSettings;
            $this->assertFalse($s->enabled());
            $this->assertSame('dms', $s->printerAuthority());
            $this->assertTrue($s->managesPrinters());
            $this->assertNull($s->papercutPackageVersionId());

            $s->setEnabled(true);
            $s->setPrinterAuthority('papercut_print_deploy');
            $s->setPapercutPackageVersionId('11111111-1111-1111-1111-111111111111');
            $this->assertTrue($s->enabled());
            $this->assertFalse($s->managesPrinters());
            $this->assertSame('11111111-1111-1111-1111-111111111111', $s->papercutPackageVersionId());

            $this->expectException(\InvalidArgumentException::class);
            $s->setPrinterAuthority('anything');
        });
    }
}
