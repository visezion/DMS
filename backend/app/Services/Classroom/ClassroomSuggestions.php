<?php

namespace App\Services\Classroom;

use App\Models\Classroom\ClassroomRoom;
use App\Models\Classroom\ClassroomRoomDevice;
use App\Models\Classroom\ClassroomRun;
use App\Models\Device;

/**
 * Read-only hints for the console ("2 PCs in Lab 3 are offline and session starts in 20 minutes"). A suggestion has no action behind it:
 * nothing here, and no AI path, can lock a screen, log a user off or turn strict mode on (see ClassroomRules and ProtectionJobGuard).
 */
class ClassroomSuggestions
{
    /** @return list<string> */
    public function suggestions(): array
    {
        $out = [];
        $online = now()->subMinutes((int) config('classroom.online_minutes', 10));
        $runs = ClassroomRun::query()->where('state', 'scheduled')->where('starts_at', '>', now())->where('starts_at', '<=', now()->addMinutes(45))->orderBy('starts_at')->get();
        foreach ($runs as $run) {
            $room = ClassroomRoom::query()->find($run->room_id);
            if ($room === null) {
                continue;
            }
            $ids = ClassroomRoomDevice::query()->where('room_id', $room->id)->pluck('device_id');
            $offline = Device::query()->whereIn('id', $ids)->where(fn ($q) => $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', $online))->count();
            if ($offline > 0) {
                $out[] = $offline.' of '.$ids->count().' PC(s) in '.$room->name.' are offline and "'.$run->title.'" starts at '.$run->starts_at->setTimezone((string) config('app.timezone', 'UTC'))->format('H:i').'. Check power and network, or wake them.';
            }
            if ($run->exam_mode && $ids->isEmpty()) {
                $out[] = '"'.$run->title.'" is a strict session but '.$room->name.' has no PCs, so strict mode will apply to nothing.';
            }
        }

        return $out;
    }
}
