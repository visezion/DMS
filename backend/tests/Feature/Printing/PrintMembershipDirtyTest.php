<?php

namespace Tests\Feature\Printing;

use App\Models\Printing\PrintDeviceSync;
use App\Services\Groups\DeviceGroupMembership;
use App\Services\Printing\PrintSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Joining and leaving a group makes the PC's printers be looked at again. */
class PrintMembershipDirtyTest extends TestCase
{
    use PrintingSyncFixtures;
    use RefreshDatabase;

    private function row($device): ?PrintDeviceSync
    {
        return PrintDeviceSync::query()->where('device_id', $device->id)->first();
    }

    public function test_join_marks_the_device_dirty_and_the_group_printer_follows(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $group = $this->makeGroup([], 'Lab');
        $this->assign($this->ippPrinter('Lab', 'lab'), 'group', $group->id);

        app(DeviceGroupMembership::class)->join($group->id, $device->id, null);

        $this->assertTrue($this->row($device)->dirty);
        $job = app(PrintSyncService::class)->queueFor($device);
        $this->assertCount(1, $job->payload['printers']);
    }

    public function test_leave_marks_the_device_dirty_and_the_next_sync_drops_the_printer(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $group = $this->makeGroup([$device->id], 'Lab');
        $this->assign($this->ippPrinter('Lab', 'lab'), 'group', $group->id);
        $service = app(PrintSyncService::class);
        $first = $service->queueFor($device);
        $this->assertCount(1, $first->payload['printers']);
        $this->assertFalse($this->row($device)->dirty);

        app(DeviceGroupMembership::class)->leave($group->id, $device->id, null);

        $this->assertTrue($this->row($device)->dirty);
        $second = $service->queueFor($device);
        $this->assertSame([], $second->payload['printers']);
        $this->assertSame('cancelled', $first->fresh()->status);
    }

    public function test_a_join_that_changes_nothing_does_not_mark_anything(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $group = $this->makeGroup([$device->id], 'Lab');

        app(DeviceGroupMembership::class)->join($group->id, $device->id, null);

        $this->assertNull($this->row($device));
    }

    public function test_devices_for_group_and_printer_resolve_direct_and_group_targets(): void
    {
        $this->printingOn();
        $a = $this->makeDevice();
        $b = $this->makeDevice();
        $c = $this->makeDevice();
        $group = $this->makeGroup([$a->id, $b->id], 'Lab');
        $printer = $this->ippPrinter('Lab', 'lab');
        $this->assign($printer, 'group', $group->id);
        $this->assign($printer, 'device', $c->id);
        $service = app(PrintSyncService::class);

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $service->devicesForGroup($group->id));
        $this->assertEqualsCanonicalizing([$a->id, $b->id, $c->id], $service->devicesForPrinter($printer));
    }

    public function test_a_membership_change_never_fails_because_of_printing(): void
    {
        $device = $this->makeDevice(); // module off, no row
        $group = $this->makeGroup([], 'Lab');

        $result = app(DeviceGroupMembership::class)->join($group->id, $device->id, null);

        $this->assertTrue($result['added']);
        $this->assertNull($this->row($device));
    }
}
