<?php

namespace App\Services\Protection\Queries;

use App\Models\DeviceGroup;
use App\Services\Protection\ProtectionStatus;
use Illuminate\Support\Facades\DB;

/**
 * Protection summary per device group (Protection Groups page): member counts per effective display
 * status, with an extra "ungrouped" bucket for devices that belong to no group.
 */
class ProtectionGroupQuery
{
    public function __construct(private readonly ProtectionDeviceQuery $devices)
    {
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function summaries(?string $search = null): array
    {
        $cutoff = $this->devices->offlineCutoff();
        $expression = $this->devices->statusExpression();

        $groups = DeviceGroup::query()
            ->when($search !== null && trim($search) !== '', function ($q) use ($search): void {
                $like = Like::contains((string) $search);
                $q->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like]);
            })
            ->orderBy('name')
            ->get(['id', 'name', 'description']);

        // One grouped query: (group, effective status) -> count.
        // The status expression is bound (cutoff), so it is computed in a sub-query and grouped outside:
        // PostgreSQL does not treat a parameterised expression in SELECT and GROUP BY as the same expression.
        $base = DB::table('device_group_memberships as m')
            ->join('devices', 'devices.id', '=', 'm.device_id')
            ->leftJoin('device_protection_states as dps', 'dps.device_id', '=', 'devices.id')
            ->whereIn('m.device_id', \App\Models\Device::query()->select('id'))
            ->whereIn('m.device_group_id', $groups->pluck('id')->all())
            ->selectRaw('m.device_group_id as group_id, '.$expression.' as st', [$cutoff]);
        $rows = DB::query()->fromSub($base, 't')->selectRaw('group_id, st, count(*) as total')->groupBy('group_id', 'st')->get();

        $byGroup = [];
        foreach ($rows as $row) {
            $byGroup[$row->group_id][$row->st] = (int) $row->total;
        }

        $summaries = [];
        foreach ($groups as $group) {
            $summaries[] = $this->summary($group->id, $group->name, $group->description, $byGroup[$group->id] ?? []);
        }

        if ($search === null || trim($search) === '') {
            $summaries[] = $this->summary(null, 'Ungrouped devices', null, $this->ungroupedCounts());
        }

        return $summaries;
    }

    /**
     * Members of one group with their protection status (delegates to the shared device query).
     *
     * @param  array<string,mixed>  $filters
     */
    public function members(string $groupId, array $filters = [], int $perPage = 25, ?string $sort = null, string $direction = 'asc')
    {
        return $this->devices->paginate(['group_id' => $groupId] + $filters, $perPage, $sort, $direction);
    }

    /**
     * @return array<string,int>
     */
    private function ungroupedCounts(): array
    {
        $cutoff = $this->devices->offlineCutoff();
        $expression = $this->devices->statusExpression();

        $base = \App\Models\Device::query()
            ->leftJoin('device_protection_states as dps', 'dps.device_id', '=', 'devices.id')
            ->whereNotIn('devices.id', DB::table('device_group_memberships')->select('device_id'))
            ->selectRaw($expression.' as st', [$cutoff]);

        return DB::query()->fromSub($base, 't')->selectRaw('st, count(*) as total')->groupBy('st')->pluck('total', 'st')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * @param  array<string,int>  $counts
     * @return array<string,mixed>
     */
    private function summary(?string $id, string $name, ?string $description, array $counts): array
    {
        $byStatus = array_fill_keys(ProtectionStatus::DISPLAY_STATUSES, 0);
        foreach ($counts as $status => $total) {
            $byStatus[$status] = (int) $total;
        }
        $total = array_sum($byStatus);

        return [
            'group_id' => $id,
            'name' => $name,
            'description' => $description,
            'device_count' => $total,
            'by_status' => $byStatus,
            'protected_percent' => $total > 0 ? round($byStatus['protected'] / $total * 100, 1) : null,
        ];
    }
}
