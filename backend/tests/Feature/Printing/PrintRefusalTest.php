<?php

namespace Tests\Feature\Printing;

use App\Models\DeviceDecommission;
use App\Models\Printing\PrintDeviceSync;
use App\Services\Printing\PrintReconciler;
use App\Services\Printing\PrintSyncService;
use App\Services\Printing\PrintingSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A PC that cannot run print_sync is refused with a stored reason, and picked up again when the reason goes away. */
class PrintRefusalTest extends TestCase
{
    use PrintingSyncFixtures;
    use RefreshDatabase;

    private function sync($device): PrintDeviceSync
    {
        return PrintDeviceSync::query()->where('device_id', $device->id)->firstOrFail();
    }

    public function test_an_old_agent_is_refused_and_picked_up_after_the_upgrade(): void
    {
        $this->printingOn();
        $device = $this->makeDevice(['agent_version' => '1.9.4']);
        $this->assign($this->ippPrinter('Lab', 'lab'), 'device', $device->id);
        $service = app(PrintSyncService::class);

        $this->assertNull($service->queueFor($device));
        $this->assertSame('refused', $this->sync($device)->status);
        $this->assertStringContainsString('1.10.0', (string) $this->sync($device)->refusal);
        $this->assertSame([], $this->syncJobs($device));

        $device->update(['agent_version' => '1.10.0']);
        $stats = app(PrintReconciler::class)->run();

        $this->assertSame(1, $stats['queued']);
        $this->assertCount(1, $this->syncJobs($device));
        $this->assertSame('queued', $this->sync($device)->status);
        $this->assertNull($this->sync($device)->refusal);
    }

    public function test_an_agent_version_with_a_suffix_is_parsed_like_group_policy_does(): void
    {
        $this->printingOn();
        $device = $this->makeDevice(['agent_version' => '1.10.0-beta.1']);

        $this->assertNull(app(PrintSyncService::class)->refusal($device));
    }

    public function test_the_module_switch_and_a_non_windows_pc_refuse(): void
    {
        $device = $this->makeDevice();
        $this->assertStringContainsString('turned off', (string) app(PrintSyncService::class)->refusal($device));

        $this->printingOn();
        $linux = $this->makeDevice(['os_name' => 'Ubuntu 24.04']);
        $this->assertStringContainsString('does not run Windows', (string) app(PrintSyncService::class)->refusal($linux));
        $this->assertNull(app(PrintSyncService::class)->refusal($device));
    }

    public function test_a_pc_being_removed_from_dms_is_refused(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        DeviceDecommission::query()->create([
            'id' => (string) Str::uuid(), 'device_id' => $device->id, 'hostname' => $device->hostname, 'status' => 'running',
            'current_step' => 'remove_settings', 'steps' => [], 'reason' => 'test',
        ]);

        $this->assertStringContainsString('being removed', (string) app(PrintSyncService::class)->refusal($device));
    }

    public function test_the_tick_does_nothing_while_printing_is_off_and_finds_assigned_pcs_when_it_is_on(): void
    {
        $device = $this->makeDevice();
        $this->assign($this->ippPrinter('Lab', 'lab'), 'device', $device->id);

        $this->assertSame(0, app(PrintReconciler::class)->run()['checked']);
        $this->assertSame(0, PrintDeviceSync::query()->count());

        app(PrintingSettings::class)->setEnabled(true);
        $stats = app(PrintReconciler::class)->run();

        $this->assertSame(1, $stats['discovered']);
        $this->assertSame(1, $stats['queued']);
    }

    public function test_the_tick_command_runs_for_every_organization(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $this->assign($this->ippPrinter('Lab', 'lab'), 'device', $device->id);

        $this->artisan('dms:printing:tick')->assertSuccessful();

        $this->assertCount(1, $this->syncJobs($device));
    }
}
