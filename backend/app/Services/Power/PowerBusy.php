<?php

namespace App\Services\Power;

use App\Models\Classroom\ClassroomRoomDevice;
use App\Models\Classroom\ClassroomRun;
use App\Models\Imaging\ImageDeployment;
use App\Models\MaintenanceExecution;
use App\Models\Patch\PatchRunDevice;
use App\Services\Protection\Maintenance\BlackoutService;
use App\Services\Protection\ProtectionTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Why a PC must not be shut down right now: a class is running in its room, a maintenance window, patch run or image deployment is working on it,
 * or a protection blackout period (for example exam week) covers it. A PC that is not busy returns no reason.
 */
final class PowerBusy
{
    public function __construct(private readonly BlackoutService $blackouts)
    {
    }

    /**
     * @param  list<string>  $deviceIds
     * @return array<string,string> device id => plain-English reason (only busy PCs)
     */
    public function reasons(array $deviceIds, CarbonInterface $now): array
    {
        if ($deviceIds === []) {
            return [];
        }
        $reasons = [];
        $nowApp = ProtectionTime::toApp($now);

        // A class is running in the PC's room.
        $activeRooms = ClassroomRun::query()->where('state', 'active')->pluck('room_id')->all();
        if ($activeRooms !== []) {
            foreach (ClassroomRoomDevice::query()->whereIn('room_id', $activeRooms)->whereIn('device_id', $deviceIds)->pluck('device_id') as $id) {
                $reasons[(string) $id] = 'A class is running in this PC\'s room.';
            }
        }

        // A maintenance execution is running, or its window is open right now.
        $maintenance = MaintenanceExecution::query()->whereIn('device_id', $deviceIds)
            ->where(function ($q) use ($nowApp): void {
                $q->whereIn('status', MaintenanceExecution::ACTIVE_STATUSES)
                    ->orWhere(fn ($w) => $w->where('status', MaintenanceExecution::STATUS_SCHEDULED)->where('window_start', '<=', $nowApp)->where('window_end', '>', $nowApp));
            })->pluck('device_id');
        foreach ($maintenance as $id) {
            $reasons[(string) $id] ??= 'A maintenance window is active on this PC.';
        }

        // A patch run is working on it.
        $patching = PatchRunDevice::query()->whereIn('device_id', $deviceIds)
            ->whereNotIn('state', ['done', 'failed', 'attention', 'skipped', 'deferred', 'queued'])->pluck('device_id');
        foreach ($patching as $id) {
            $reasons[(string) $id] ??= 'An update run is working on this PC.';
        }

        // An image deployment is working on it.
        foreach (ImageDeployment::query()->whereIn('device_id', $deviceIds)->whereIn('status', ImageDeployment::ACTIVE)->pluck('device_id') as $id) {
            $reasons[(string) $id] ??= 'An image deployment is running on this PC.';
        }

        // A blackout period covers it.
        $blackouts = $this->blackouts->overlapping($now, $now->copy()->addMinute());
        if ($blackouts->isNotEmpty()) {
            $groups = DB::table('device_group_memberships')->whereIn('device_id', $deviceIds)->get(['device_id', 'device_group_id'])->groupBy('device_id');
            foreach ($deviceIds as $id) {
                if (isset($reasons[$id])) {
                    continue;
                }
                $groupIds = ($groups->get($id) ?? collect())->pluck('device_group_id')->map(fn ($g) => (string) $g)->all();
                if ($this->blackouts->firstBlocking($now, $now->copy()->addMinute(), $id, $groupIds, $blackouts) !== null) {
                    $reasons[$id] = 'A blackout period (for example exam week) covers this PC.';
                }
            }
        }

        return $reasons;
    }
}
