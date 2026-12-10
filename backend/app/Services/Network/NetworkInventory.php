<?php

namespace App\Services\Network;

use App\Models\Network\NetworkAddress;
use App\Models\Network\NetworkMacPort;
use App\Models\Network\NetworkPort;
use App\Models\Network\NetworkSubnet;
use App\Models\Network\NetworkSwitch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Read side of the Network pages: unknown devices, IPAM-lite figures, address search and the switch topology. */
class NetworkInventory
{
    /** Devices seen on the network that are not enrolled and that nobody has decided about yet. */
    public function unknownQuery(): Builder
    {
        return NetworkAddress::query()
            ->where('status', NetworkRules::STATUS_UNKNOWN)
            ->whereNull('device_id')
            ->whereNotNull('mac')
            ->where('last_seen_at', '>=', now()->subDays((int) config('network.unknown_visible_days', 30)))
            ->orderByDesc('last_seen_at');
    }

    public function unknownCount(): int
    {
        return $this->unknownQuery()->count();
    }

    public function conflictsQuery(): Builder
    {
        return NetworkAddress::query()->whereNotNull('conflict_at')->where('conflict_at', '>=', now()->subDay())->orderByDesc('conflict_at');
    }

    /**
     * Per subnet: how many of its usable addresses were seen, how many belong to enrolled devices, how many are unknown, and the utilisation.
     * "Seen" means seen in the last 30 days; the figure is what agents observed, not a DHCP lease count.
     *
     * @return Collection<int,array<string,mixed>>
     */
    public function subnetStats(): Collection
    {
        $since = now()->subDays((int) config('network.unknown_visible_days', 30));
        $counts = NetworkAddress::query()->where('last_seen_at', '>=', $since)->whereNotNull('subnet_id')
            ->selectRaw('subnet_id, count(*) as seen, sum(case when device_id is not null then 1 else 0 end) as enrolled, sum(case when status = ? and device_id is null then 1 else 0 end) as unknown', [NetworkRules::STATUS_UNKNOWN])
            ->groupBy('subnet_id')->get()->keyBy('subnet_id');
        $conflicts = $this->conflictsQuery()->whereNotNull('subnet_id')->get(['subnet_id'])->countBy('subnet_id');

        return NetworkSubnet::query()->orderBy('network_int')->orderBy('prefix')->get()->map(function (NetworkSubnet $s) use ($counts, $conflicts): array {
            $row = $counts->get($s->id);
            $hosts = Ipv4Cidr::parse($s->cidr)->hostCount();
            $seen = (int) ($row->seen ?? 0);

            return [
                'subnet' => $s, 'hosts' => $hosts, 'seen' => $seen, 'enrolled' => (int) ($row->enrolled ?? 0), 'unknown' => (int) ($row->unknown ?? 0),
                'utilisation' => $hosts > 0 ? min(100, (int) round($seen * 100 / $hosts)) : null, 'conflicts' => (int) ($conflicts[$s->id] ?? 0),
            ];
        });
    }

    /**
     * Search by IP (prefix), MAC (any separator, partial), host name or vendor.
     *
     * @return Collection<int,NetworkAddress>
     */
    public function search(string $term, int $limit = 100): Collection
    {
        $term = trim($term);
        if ($term === '') {
            return collect();
        }
        $hex = strtoupper((string) preg_replace('/[^0-9A-Fa-f]/', '', $term));
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';

        return NetworkAddress::query()->where(function (Builder $q) use ($term, $hex, $like): void {
            $q->where('ip', 'like', $like)->orWhere('hostname', 'like', $like)->orWhere('vendor', 'like', $like);
            // The name of the enrolled computer an address belongs to (its network name can differ from the name DMS shows).
            $q->orWhereIn('device_id', \App\Models\Device::query()->where('hostname', 'like', $like)->select('id'));
            if (strlen($hex) >= 4 && preg_match('/^[0-9A-Fa-f:.\- ]+$/', $term) === 1) {
                $q->orWhere('mac', 'like', '%'.implode('-', str_split(substr($hex, 0, strlen($hex) - (strlen($hex) % 2)), 2)).'%');
            }
        })->orderBy('ip_int')->limit($limit)->get();
    }

    /**
     * Enrolled computers whose name matches the search, so a known PC is found even before its address was seen on the network.
     *
     * @return Collection<int,\App\Models\Device>
     */
    public function searchDevices(string $term, int $limit = 25): Collection
    {
        $term = trim($term);
        if ($term === '') {
            return collect();
        }
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';

        return \App\Models\Device::query()->where('hostname', 'like', $like)->orderBy('hostname')->limit($limit)->get(['id', 'hostname']);
    }

    /**
     * Switch, its ports and the devices learned on each port. A port that has an LLDP neighbour or that carries many MACs is an uplink.
     *
     * @return array{ports:Collection<int,array<string,mixed>>,unmapped:int}
     */
    public function topology(NetworkSwitch $switch): array
    {
        $ports = NetworkPort::query()->where('switch_id', $switch->id)->orderBy('if_index')->get();
        $macPorts = NetworkMacPort::query()->where('switch_id', $switch->id)->get()->groupBy('if_index');
        $addresses = NetworkAddress::query()->whereIn('mac', $macPorts->flatten()->pluck('mac')->unique()->take(5000)->all())->orderBy('ip_int')->get()->groupBy('mac');

        $known = $ports->pluck('if_index')->all();
        $rows = $ports->map(function (NetworkPort $port) use ($macPorts, $addresses): array {
            $entries = $macPorts->get($port->if_index, collect());
            $devices = $entries->map(function (NetworkMacPort $e) use ($addresses): array {
                $a = $addresses->get($e->mac)?->first();

                return ['mac' => $e->mac, 'vlan' => $e->vlan_key ?: null, 'address' => $a];
            })->values();

            return ['port' => $port, 'devices' => $devices, 'uplink' => $port->neighbor_name !== null || $port->neighbor_chassis !== null || $devices->count() > 40];
        })->values();

        return ['ports' => $rows, 'unmapped' => $macPorts->keys()->diff($known)->count()];
    }
}
