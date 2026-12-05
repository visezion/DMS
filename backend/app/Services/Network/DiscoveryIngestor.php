<?php

namespace App\Services\Network;

use App\Models\Device;
use App\Models\Network\NetworkAddress;
use App\Models\Network\NetworkSubnet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stores what a sensor agent reports (the network_discover result): its own interfaces and addresses, the neighbours in its ARP table and the optional
 * sweep outcome. Every address is matched to an enrolled device by MAC; the rest are "unknown devices". Two different MACs answering for one address
 * within the conflict window are recorded as a conflict. Nothing here sends a packet or contacts a device.
 */
class DiscoveryIngestor
{
    /** @var list<array{id:string,network:int,prefix:int}>|null most specific first */
    private ?array $subnets = null;

    public function __construct(private readonly OuiRegistry $oui, private readonly DeviceMacIndex $macs)
    {
    }

    /**
     * @param  array<string,mixed>  $result
     * @return array{seen:int,new_unknown:int,conflicts:int,subnets:int}
     */
    public function ingest(Device $sensor, array $result): array
    {
        $stats = ['seen' => 0, 'new_unknown' => 0, 'conflicts' => 0, 'subnets' => 0];
        $this->subnets = null;
        $now = now();
        $sweep = is_array($result['sweep'] ?? null) ? $result['sweep'] : [];
        $source = ($sweep['ran'] ?? false) === true ? 'sweep' : 'arp';
        $names = is_array($result['names'] ?? null) ? $result['names'] : [];
        $touched = [];

        DB::transaction(function () use ($sensor, $result, $now, $source, $names, &$stats, &$touched, $sweep): void {
            foreach ((array) ($result['interfaces'] ?? []) as $iface) {
                if (! is_array($iface) || ($iface['status'] ?? '') !== 'Up') {
                    continue;
                }
                $mac = NetworkRules::normalizeMac($iface['mac'] ?? null);
                foreach ((array) ($iface['addresses'] ?? []) as $address) {
                    $ip = is_array($address) ? (string) ($address['ip'] ?? '') : '';
                    if (! NetworkRules::isUsableIpv4($ip)) {
                        continue;
                    }
                    $prefix = (int) ($address['prefix'] ?? 0);
                    if ($prefix >= 16 && $prefix <= 30 && NetworkRules::isPrivateIpv4($ip)) {
                        $subnet = $this->ensureSubnet($ip, $prefix, $iface, $stats);
                        $touched[$subnet->id] = $subnet;
                    }
                    $this->observe($ip, $mac, (string) ($result['hostname'] ?? $sensor->hostname ?? ''), 'self', $sensor->id, $sensor->id, $now, $stats);
                }
            }

            foreach ((array) ($result['neighbors'] ?? []) as $n) {
                if (! is_array($n)) {
                    continue;
                }
                $ip = (string) ($n['ip'] ?? '');
                $mac = NetworkRules::normalizeMac($n['mac'] ?? null);
                if ($mac === null || ! NetworkRules::isUsableIpv4($ip)) {
                    continue;
                }
                $name = isset($names[$ip]) && is_string($names[$ip]) ? $names[$ip] : null;
                $row = $this->observe($ip, $mac, $name, $source, null, $sensor->id, $now, $stats);
                if ($row->subnet_id !== null && ! isset($touched[$row->subnet_id])) {
                    $touched[$row->subnet_id] = NetworkSubnet::query()->find($row->subnet_id);
                }
            }

            foreach ($touched as $subnet) {
                if ($subnet instanceof NetworkSubnet) {
                    $subnet->forceFill(['last_discovered_at' => $now] + (($sweep['ran'] ?? false) === true && ($sweep['cidr'] ?? null) === $subnet->cidr ? ['last_sweep_at' => $now] : []))->save();
                }
            }
        });

        return $stats;
    }

    /**
     * @param  array<string,int>  $stats
     */
    private function observe(string $ip, ?string $mac, ?string $name, string $source, ?string $knownDeviceId, string $sensorId, $now, array &$stats): NetworkAddress
    {
        $stats['seen']++;
        $ipInt = NetworkRules::ipToInt($ip);
        $device = $knownDeviceId !== null ? ['device_id' => $knownDeviceId] : $this->macs->find($mac);
        $deviceId = $device['device_id'] ?? null;
        $name = $name !== null && trim($name) !== '' ? mb_substr(trim($name), 0, 253) : null;
        $row = NetworkAddress::query()->where('ip', $ip)->first();

        if ($row === null) {
            $row = new NetworkAddress(['ip' => $ip, 'first_seen_at' => $now, 'seen_count' => 0, 'status' => NetworkRules::STATUS_UNKNOWN]);
            if ($deviceId === null) {
                $stats['new_unknown']++;
            }
        } elseif ($row->mac !== null && $mac !== null && $row->mac !== $mac) {
            $row->previous_mac = $row->mac;
            $row->mac_changed_at = $now;
            if ($row->last_seen_at !== null && $row->last_seen_at->gte($now->copy()->subMinutes((int) config('network.conflict_window_minutes', 30)))) {
                $row->conflict_mac = $mac;
                $row->conflict_at = $now;
                $stats['conflicts']++;
            }
        }

        $row->ip_int = $ipInt;
        $row->mac = $mac ?? $row->mac;
        $row->vendor = $row->mac !== null ? ($this->oui->lookup($row->mac) ?? $row->vendor) : $row->vendor;
        $row->hostname = $name ?? $row->hostname ?? ($device['hostname'] ?? null);
        $row->subnet_id = $this->subnetIdFor($ipInt);
        $row->last_seen_at = $now;
        $row->last_seen_by_device_id = $sensorId;
        $row->last_seen_source = $source;
        $row->seen_count = ((int) $row->seen_count) + 1;

        if ($deviceId !== null) {
            $row->device_id = $deviceId;
            $row->status = NetworkRules::STATUS_ENROLLED;
        } elseif ($row->status === NetworkRules::STATUS_ENROLLED) {
            // the enrolled device's MAC no longer answers for this address
            $row->device_id = null;
            $row->status = NetworkRules::STATUS_UNKNOWN;
        }
        if ($row->id === null) {
            $row->id = (string) Str::orderedUuid();
        }
        $row->save();

        return $row;
    }

    /**
     * @param  array<string,mixed>  $iface
     * @param  array<string,int>  $stats
     */
    private function ensureSubnet(string $ip, int $prefix, array $iface, array &$stats): NetworkSubnet
    {
        $cidr = Ipv4Cidr::parse($ip.'/'.$prefix);
        $subnet = NetworkSubnet::query()->where('cidr', (string) $cidr)->first();
        $gateway = null;
        foreach ((array) ($iface['gateways'] ?? []) as $g) {
            if (is_string($g) && $cidr->contains($g)) {
                $gateway = $g;
            }
        }
        $vlan = isset($iface['vlan_id']) && is_int($iface['vlan_id']) ? $iface['vlan_id'] : null;
        if ($subnet === null) {
            $subnet = NetworkSubnet::query()->create([
                'cidr' => (string) $cidr, 'network_int' => $cidr->network, 'prefix' => $prefix, 'origin' => 'auto', 'gateway' => $gateway, 'vlan_id' => $vlan,
                'name' => 'Found by '.($iface['name'] ?? 'an agent'),
            ]);
            $stats['subnets']++;
            $this->subnets = null;
        } else {
            $subnet->forceFill(['gateway' => $subnet->gateway ?? $gateway, 'vlan_id' => $subnet->vlan_id ?? $vlan])->save();
        }

        return $subnet;
    }

    /** The most specific subnet that contains the address. */
    private function subnetIdFor(?int $ipInt): ?string
    {
        if ($ipInt === null) {
            return null;
        }
        $this->subnets ??= NetworkSubnet::query()->orderByDesc('prefix')->get(['id', 'network_int', 'prefix'])
            ->map(fn ($s) => ['id' => (string) $s->id, 'network' => (int) $s->network_int, 'prefix' => (int) $s->prefix])->all();
        $best = null;
        foreach ($this->subnets as $subnet) {
            if (($ipInt & Ipv4Cidr::mask($subnet['prefix'])) === $subnet['network']) {
                $best = $subnet['id'];
                break;
            }
        }

        return $best;
    }
}
