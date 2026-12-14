<?php

namespace App\Services\Power;

use App\Models\Device;
use App\Models\Power\PowerSchedule;
use App\Models\Power\PowerScheduleTarget;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Which PCs a power schedule covers: its groups' members plus its single PCs, each PC once. */
final class PowerTargets
{
    /** @return list<string> device ids, sorted */
    public function deviceIds(PowerSchedule $schedule): array
    {
        $targets = PowerScheduleTarget::query()->where('schedule_id', $schedule->id)->get(['target_type', 'target_id']);

        return $this->idsFor($targets->where('target_type', 'group')->pluck('target_id')->all(), $targets->where('target_type', 'device')->pluck('target_id')->all());
    }

    /**
     * @param  list<string>  $groupIds
     * @param  list<string>  $deviceIds
     * @return list<string>
     */
    public function idsFor(array $groupIds, array $deviceIds): array
    {
        $ids = array_map('strval', $deviceIds);
        if ($groupIds !== []) {
            $tenant = \App\Support\Tenancy::currentId();
            $members = DB::table('device_group_memberships')
                ->join('device_groups', 'device_groups.id', '=', 'device_group_memberships.device_group_id')
                ->whereIn('device_group_memberships.device_group_id', $groupIds)
                ->when($tenant !== null, fn ($q) => $q->where('device_groups.tenant_id', $tenant))
                ->pluck('device_group_memberships.device_id')->all();
            $ids = array_merge($ids, array_map('strval', $members));
        }
        // Only PCs that exist in this organization (a stale target id must never reach a command).
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $valid = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $valid = array_merge($valid, Device::query()->whereIn('id', $chunk)->pluck('id')->map(fn ($id) => (string) $id)->all());
        }
        sort($valid);

        return $valid;
    }

    /**
     * PCs that two or more of the given schedules cover.
     *
     * @param  Collection<int,PowerSchedule>  $schedules
     * @return array<string,list<string>> device id => names of the schedules covering it (only devices covered more than once)
     */
    public function overlaps(Collection $schedules): array
    {
        $byDevice = [];
        foreach ($schedules as $s) {
            foreach ($this->deviceIds($s) as $id) {
                $byDevice[$id][] = (string) $s->name;
            }
        }

        return array_filter($byDevice, fn ($names) => count($names) > 1);
    }

    /** Power schedules that cover a group or a PC (the group page and PC page show them). @return Collection<int,PowerSchedule> */
    public function schedulesCovering(string $type, string $id): Collection
    {
        $ids = PowerScheduleTarget::query()->where('target_type', $type)->where('target_id', $id)->pluck('schedule_id')->all();
        if ($type === 'device') {
            $groupIds = DB::table('device_group_memberships')->where('device_id', $id)->pluck('device_group_id')->all();
            if ($groupIds !== []) {
                $ids = array_merge($ids, PowerScheduleTarget::query()->where('target_type', 'group')->whereIn('target_id', $groupIds)->pluck('schedule_id')->all());
            }
        }

        return PowerSchedule::query()->whereIn('id', array_unique($ids))->orderBy('name')->get();
    }
}
