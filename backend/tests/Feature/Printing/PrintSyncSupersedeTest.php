<?php

namespace Tests\Feature\Printing;

use App\Models\Printing\PrintDeviceState;
use App\Models\Printing\PrintDeviceSync;
use App\Services\Printing\PrintResultIngestor;
use App\Services\Printing\PrintSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Queueing: one job per device, a newer state supersedes pending ones, the same state is not queued twice. */
class PrintSyncSupersedeTest extends TestCase
{
    use PrintingSyncFixtures;
    use RefreshDatabase;

    public function test_a_device_without_printers_gets_no_job(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();

        $this->assertNull(app(PrintSyncService::class)->queueFor($device));
        $this->assertSame([], $this->syncJobs($device));
        $this->assertSame('idle', PrintDeviceSync::query()->where('device_id', $device->id)->first()->status);
    }

    public function test_the_job_carries_the_payload_and_the_sync_row_follows(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $this->assign($this->ippPrinter('Lab', 'lab'), 'device', $device->id);

        $job = app(PrintSyncService::class)->queueFor($device);

        $this->assertNotNull($job);
        $this->assertSame('print_sync', $job->job_type);
        $this->assertSame('device', $job->target_type);
        $this->assertSame($device->id, $job->target_id);
        $this->assertSame(1, $job->payload['schema']);
        $this->assertSame('pending', $this->runOf($job)->status);
        $sync = PrintDeviceSync::query()->where('device_id', $device->id)->first();
        $this->assertSame('queued', $sync->status);
        $this->assertSame($job->id, $sync->last_job_id);
        $this->assertSame($job->payload['desired_hash'], $sync->queued_hash);
        $this->assertFalse($sync->dirty);
    }

    public function test_the_same_desired_hash_is_not_queued_twice(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $this->assign($this->ippPrinter('Lab', 'lab'), 'device', $device->id);
        $service = app(PrintSyncService::class);

        $this->assertNotNull($service->queueFor($device));
        $service->markDirty([$device->id]);
        $this->assertNull($service->queueFor($device));
        $this->assertNull($service->queueFor($device));

        $this->assertCount(1, $this->syncJobs($device));
    }

    public function test_a_changed_state_cancels_the_pending_job_as_superseded(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $printer = $this->ippPrinter('Lab', 'lab');
        $this->assign($printer, 'device', $device->id);
        $service = app(PrintSyncService::class);
        $first = $service->queueFor($device);

        $this->assign($this->ippPrinter('Second', 'second'), 'device', $device->id);
        $service->markDirty([$device->id]);
        $second = $service->queueFor($device);

        $this->assertNotNull($second);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('cancelled', $first->fresh()->status);
        $this->assertSame('cancelled', $this->runOf($first)->status);
        $this->assertSame('queued', $second->fresh()->status);
        $this->assertSame('pending', $this->runOf($second)->status);
        $this->assertSame($second->id, PrintDeviceSync::query()->where('device_id', $device->id)->first()->last_job_id);
    }

    public function test_a_late_result_of_a_cancelled_job_changes_nothing(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $this->assign($this->ippPrinter('Lab', 'lab'), 'device', $device->id);
        $service = app(PrintSyncService::class);
        $first = $service->queueFor($device);
        $this->assign($this->ippPrinter('Second', 'second'), 'device', $device->id);
        $service->markDirty([$device->id]);
        $second = $service->queueFor($device);

        app(PrintResultIngestor::class)->ingestJobResult($device, $first, ['printers' => [['name' => 'Lab', 'status' => 'installed']]], 'success');

        $sync = PrintDeviceSync::query()->where('device_id', $device->id)->first();
        $this->assertSame('queued', $sync->status);
        $this->assertNull($sync->applied_hash);
        $this->assertSame($second->id, $sync->last_job_id);
        $this->assertSame(0, PrintDeviceState::query()->count());
    }

    public function test_after_the_result_the_same_state_is_up_to_date_and_removing_the_assignment_queues_a_removal(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $printer = $this->ippPrinter('Lab', 'lab');
        $assignment = $this->assign($printer, 'device', $device->id);
        $service = app(PrintSyncService::class);
        $job = $service->queueFor($device);
        app(PrintResultIngestor::class)->ingestJobResult($device, $job, ['printers' => [['key' => $printer->id, 'name' => 'Lab', 'status' => 'installed']]], 'success');

        $service->markDirty([$device->id]);
        $this->assertNull($service->queueFor($device), 'applied and unchanged: nothing to send');

        $assignment->delete();
        $service->markDirty([$device->id]);
        $removal = $service->queueFor($device);

        $this->assertNotNull($removal);
        $this->assertSame([], $removal->payload['printers']);
        $this->assertTrue($removal->payload['manage_printers']);
    }

    public function test_a_failed_state_waits_for_the_back_off_and_an_edit_overrides_it(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $this->assign($this->ippPrinter('Lab', 'lab'), 'device', $device->id);
        $service = app(PrintSyncService::class);
        $job = $service->queueFor($device);
        app(PrintResultIngestor::class)->ingestJobResult($device, $job, ['printers' => [['name' => 'Lab', 'status' => 'failed', 'message' => 'no']]], 'success');
        $this->runOf($job)->update(['status' => 'success']);
        $job->update(['status' => 'completed']);

        $this->assertSame('failed', PrintDeviceSync::query()->first()->status);
        $this->assertNull($service->queueFor($device), 'back-off not over');

        $service->markDirty([$device->id]);
        $this->assertNotNull($service->queueFor($device));
    }

    public function test_mark_dirty_ignores_devices_of_other_organizations_and_makes_rows_only_while_enabled(): void
    {
        $device = $this->makeDevice();
        $service = app(PrintSyncService::class);

        $service->markDirty([$device->id]); // module off: no row is created
        $this->assertSame(0, PrintDeviceSync::query()->count());

        $this->printingOn();
        $service->markDirty([$device->id, (string) \Illuminate\Support\Str::uuid()]);
        $this->assertSame(1, PrintDeviceSync::query()->count());
    }
}
