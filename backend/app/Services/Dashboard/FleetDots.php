<?php

namespace App\Services\Dashboard;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * One entry per managed PC (the first 400 by name), with the same online rule as the Devices page and the PC's device group
 * (the first by name when it is in several). Read-only. Used by the fleet map of the Overview board and by the Fleet orbit
 * of the Groups page (FleetOrbit::layout). Null for people without devices.read, so neither shows a PC they may not see.
 */
final class FleetDots
{
    public const LIMIT = 400;

    /**
     * @return ?list<array{id: string, name: string, seen: ?string, os: string, agent: string, state: string, group_id: ?string, group: ?string}>
     */
    public function read(?User $user): ?array
    {
        if (! $user?->hasPermission('devices.read')) {
            return null;
        }

        $threshold = now()->subMinutes(Device::onlineWindowMinutes());
        $dots = Device::query()->orderBy('hostname')->limit(self::LIMIT)->get(['id', 'hostname', 'status', 'last_seen_at', 'os_name', 'agent_version'])->map(fn (Device $d) => [
            'id' => (string) $d->id,
            'name' => (string) $d->hostname,
            'seen' => $d->last_seen_at?->toIso8601String(),
            'os' => (string) ($d->os_name ?? ''),
            'agent' => (string) ($d->agent_version ?? ''),
            'state' => match (true) {
                $d->status === 'pending' => 'pending',
                $d->status === 'quarantined' => 'quarantined',
                $d->last_seen_at !== null && $d->last_seen_at->gt($threshold) => 'on',
                default => 'off',
            },
        ])->all();
        if ($dots === []) {
            return [];
        }

        $members = DB::table('device_group_memberships')->whereIn('device_id', array_column($dots, 'id'))->get(['device_group_id', 'device_id']);
        $names = DeviceGroup::query()->whereIn('id', $members->pluck('device_group_id')->unique()->all())->pluck('name', 'id');
        $groupOf = [];
        foreach ($members as $row) {
            $name = $names[$row->device_group_id] ?? null;
            if ($name !== null && (! isset($groupOf[$row->device_id]) || strcasecmp($name, $groupOf[$row->device_id][1]) < 0)) {
                $groupOf[$row->device_id] = [(string) $row->device_group_id, (string) $name];
            }
        }

        return array_map(fn (array $d) => $d + ['group_id' => $groupOf[$d['id']][0] ?? null, 'group' => $groupOf[$d['id']][1] ?? null], $dots);
    }
}
