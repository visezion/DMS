<?php

namespace App\Services\Policies;

use App\Models\Device;
use Illuminate\Support\Facades\DB;

/**
 * Which devices each DMS policy reaches now: the devices its active versions are assigned to directly, plus the members of the
 * groups they are assigned to. Used to tell a real conflict (same PCs) from one that only could happen.
 */
class PolicyScope
{
    /** @var array<string,array<string,true>>|null policy id => device ids */
    private ?array $devices = null;

    /** @var array<string,string>|null device id => upper-case host name */
    private ?array $hosts = null;

    /** @return array<string,true> device ids */
    public function devices(string $policyId): array
    {
        return $this->map()[$policyId] ?? [];
    }

    /** @return array<string,true> upper-case host names */
    public function hostnames(string $policyId): array
    {
        $this->hosts ??= Device::query()->get(['id', 'hostname'])->mapWithKeys(fn (Device $d) => [(string) $d->id => strtoupper(explode('.', (string) $d->hostname)[0])])->all();
        $out = [];
        foreach (array_keys($this->devices($policyId)) as $id) {
            if (($this->hosts[$id] ?? '') !== '') {
                $out[$this->hosts[$id]] = true;
            }
        }

        return $out;
    }

    /** Number of devices both policies reach. */
    public function overlap(string $policyA, string $policyB): int
    {
        return count(array_intersect_key($this->devices($policyA), $this->devices($policyB)));
    }

    /** @return array<string,array<string,true>> */
    private function map(): array
    {
        if ($this->devices !== null) {
            return $this->devices;
        }
        $rows = DB::table('policy_assignments as a')
            ->join('policy_versions as v', 'v.id', '=', 'a.policy_version_id')
            ->where('v.status', 'active')
            ->get(['v.policy_id', 'a.target_type', 'a.target_id']);
        $groupIds = $rows->where('target_type', 'group')->pluck('target_id')->unique()->values()->all();
        $members = $groupIds === [] ? collect() : DB::table('device_group_memberships')->whereIn('device_group_id', $groupIds)
            ->get(['device_group_id', 'device_id'])->groupBy('device_group_id');
        $map = [];
        foreach ($rows as $row) {
            if ($row->target_type === 'device') {
                $map[(string) $row->policy_id][(string) $row->target_id] = true;
            } elseif ($row->target_type === 'group') {
                foreach ($members->get($row->target_id, collect()) as $m) {
                    $map[(string) $row->policy_id][(string) $m->device_id] = true;
                }
            }
        }

        return $this->devices = $map;
    }
}
