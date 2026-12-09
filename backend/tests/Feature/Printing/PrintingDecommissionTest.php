<?php

namespace Tests\Feature\Printing;

use App\Models\Printing\PrintDeviceState;
use App\Models\Printing\PrintDeviceSync;
use App\Services\Devices\DeviceDecommissionService;
use App\Services\Printing\PrintSyncService;
use App\Services\Printing\PrintingSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionClass;
use Tests\TestCase;

/** Removing a PC from DMS takes the printers DMS added off it first (a remove-all print_sync in the remove_settings step). */
class PrintingDecommissionTest extends TestCase
{
    use PrintingSyncFixtures;
    use RefreshDatabase;

    public function test_print_sync_is_one_of_the_jobs_the_remove_settings_step_waits_for(): void
    {
        $steps = (new ReflectionClass(DeviceDecommissionService::class))->getReflectionConstant('STEP_JOB_TYPES')->getValue();

        $this->assertContains('print_sync', $steps['remove_settings']);
    }

    public function test_a_pc_with_dms_printers_gets_a_remove_all_job(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        PrintDeviceState::query()->create(['device_id' => $device->id, 'local_name' => 'Lab', 'status' => 'installed', 'observed_at' => now()]);

        $job = app(PrintSyncService::class)->queueRemoveAll($device, 7);

        $this->assertNotNull($job);
        $this->assertSame('print_sync', $job->job_type);
        $this->assertSame(7, (int) $job->created_by);
        $this->assertTrue($job->payload['manage_printers']);
        $this->assertSame([], $job->payload['printers']);
        $this->assertNull($job->payload['papercut']);
        $this->assertSame('pending', $this->runOf($job)->status);
        $this->assertSame($job->id, PrintDeviceSync::query()->where('device_id', $device->id)->first()->last_job_id);
    }

    public function test_a_pc_without_dms_printers_gets_nothing(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();

        $this->assertNull(app(PrintSyncService::class)->queueRemoveAll($device));
        $this->assertSame([], $this->syncJobs($device));
    }

    public function test_the_removal_supersedes_a_pending_normal_sync_and_removes_papercut_only_when_it_was_managed(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        app(PrintingSettings::class)->setPapercutPackageVersionId((string) \Illuminate\Support\Str::uuid());
        $this->connector('papercut', ['server_host' => 'papercut.example.org', 'client_port' => 9191]);
        $this->assign($this->ippPrinter('Lab', 'lab'), 'device', $device->id);
        $normal = app(PrintSyncService::class)->queueFor($device);
        $this->assertTrue($normal->payload['papercut']['present']);
        PrintDeviceState::query()->create(['device_id' => $device->id, 'local_name' => 'Lab', 'status' => 'installed', 'observed_at' => now()]);

        $removal = app(PrintSyncService::class)->queueRemoveAll($device);

        $this->assertSame(['present' => false], $removal->payload['papercut']);
        $this->assertSame('cancelled', $normal->fresh()->status);
    }

    public function test_the_removal_still_goes_out_while_a_removal_run_is_active_and_printing_is_off(): void
    {
        $device = $this->makeDevice(); // module off
        PrintDeviceState::query()->create(['device_id' => $device->id, 'local_name' => 'Lab', 'status' => 'installed', 'observed_at' => now()]);

        $this->assertNotNull(app(PrintSyncService::class)->queueRemoveAll($device));
        $this->assertNull(app(PrintSyncService::class)->queueRemoveAll($device), 'the same removal is not queued twice');
    }

    public function test_an_old_agent_cannot_get_the_removal(): void
    {
        $device = $this->makeDevice(['agent_version' => '1.9.0']);
        PrintDeviceState::query()->create(['device_id' => $device->id, 'local_name' => 'Lab', 'status' => 'installed', 'observed_at' => now()]);

        $this->assertNull(app(PrintSyncService::class)->queueRemoveAll($device));
    }
}
