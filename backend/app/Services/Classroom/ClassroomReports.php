<?php

namespace App\Services\Classroom;

use App\Models\Classroom\ClassroomAttendance;
use App\Models\Classroom\ClassroomRoom;
use App\Models\Classroom\ClassroomRoomDevice;
use App\Models\Classroom\ClassroomRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Lab usage: occupancy per room and hour, and who signed in per class. Built only from the agents' sign-in reports. */
class ClassroomReports
{
    /**
     * Peak number of PCs in use per room and hour of the day over the window (0..23), plus total sign-ins.
     *
     * @return list<array{room:ClassroomRoom,pcs:int,hours:array<int,int>,signins:int,peak:int}>
     */
    public function occupancy(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rooms = ClassroomRoom::query()->orderBy('name')->get();
        $pcs = ClassroomRoomDevice::query()->selectRaw('room_id, count(*) as c')->groupBy('room_id')->pluck('c', 'room_id');
        $rows = ClassroomAttendance::query()->where('last_seen_at', '>=', $from)->where('first_seen_at', '<=', $to)->get();
        $byRoom = $rows->groupBy('room_id');
        $out = [];
        foreach ($rooms as $room) {
            $attendance = $byRoom->get($room->id, new Collection());
            // Distinct PCs per concrete hour, then the peak of that per hour of day.
            $perHour = [];
            foreach ($attendance as $a) {
                $start = CarbonImmutable::instance($a->first_seen_at)->startOfHour();
                $end = CarbonImmutable::instance($a->last_seen_at);
                for ($t = $start, $n = 0; $t->lessThanOrEqualTo($end) && $n < 48; $t = $t->addHour(), $n++) {
                    $perHour[$t->format('Y-m-d H')][$a->device_id] = true;
                }
            }
            $hours = array_fill(0, 24, 0);
            foreach ($perHour as $key => $devices) {
                $h = (int) substr((string) $key, 11, 2);
                $hours[$h] = max($hours[$h], count($devices));
            }
            $out[] = ['room' => $room, 'pcs' => (int) ($pcs[$room->id] ?? 0), 'hours' => $hours, 'signins' => $attendance->count(), 'peak' => max($hours)];
        }

        return $out;
    }

    /** @return Collection<int,ClassroomRun> */
    public function recentRuns(int $limit = 30): Collection
    {
        return ClassroomRun::query()->whereIn('state', ['active', 'ended'])->orderByDesc('starts_at')->limit($limit)->get();
    }

    /** @return array<string,array{pcs:int,students:int}> run id => counts */
    public function runSummary(Collection $runs): array
    {
        $rows = ClassroomAttendance::query()->whereIn('run_id', $runs->pluck('id'))->get()->groupBy('run_id');
        $out = [];
        foreach ($runs as $run) {
            $r = $rows->get($run->id, new Collection());
            $out[$run->id] = ['pcs' => $r->pluck('device_id')->unique()->count(), 'students' => $r->pluck('username')->unique()->count()];
        }

        return $out;
    }
}
