<?php

namespace App\Services\Network;

use App\Integrations\Connectors\NetBoxConnector;
use App\Models\ConnectorInstance;
use App\Models\Network\NetworkAddress;
use App\Models\Network\NetworkSubnet;
use App\Services\Integrations\ConnectorManager;
use RuntimeException;

/**
 * Two-way sync of subnets (and optionally seen addresses) with NetBox. Idempotent: prefixes are matched by CIDR and remembered by NetBox id; addresses
 * already in NetBox are left alone. Nothing is ever deleted in NetBox, and nothing is deleted in DMS.
 */
class NetBoxSync
{
    public const MAX_ADDRESSES = 200;

    public function __construct(private readonly NetBoxConnector $netbox, private readonly ConnectorManager $connectors)
    {
    }

    /** @return array{pulled:int,pushed_prefixes:int,pushed_addresses:int,skipped:int} */
    public function run(ConnectorInstance $instance): array
    {
        if ($instance->connector !== 'netbox' || ! $instance->enabled) {
            throw new RuntimeException('Enable the NetBox integration first.');
        }
        $ctx = $this->connectors->context($instance);
        $stats = ['pulled' => 0, 'pushed_prefixes' => 0, 'pushed_addresses' => 0, 'skipped' => 0];

        // pull
        $remote = [];
        foreach ($this->netbox->all($ctx, '/api/ipam/prefixes/') as $row) {
            $cidr = Ipv4Cidr::tryParse((string) ($row['prefix'] ?? ''));
            if ($cidr === null) {
                $stats['skipped']++;

                continue;
            }
            $remote[(string) $cidr] = $row;
            $vlan = is_array($row['vlan'] ?? null) && isset($row['vlan']['vid']) ? (int) $row['vlan']['vid'] : null;
            $subnet = NetworkSubnet::query()->where('cidr', (string) $cidr)->first();
            if ($subnet === null) {
                NetworkSubnet::query()->create([
                    'cidr' => (string) $cidr, 'network_int' => $cidr->network, 'prefix' => $cidr->prefix, 'origin' => 'netbox', 'external_id' => (string) $row['id'],
                    'name' => mb_substr((string) ($row['description'] ?? '') ?: 'From NetBox', 0, 190), 'vlan_id' => $vlan, 'description' => 'Imported from NetBox.',
                ]);
                $stats['pulled']++;
            } elseif ($subnet->external_id === null) {
                $subnet->forceFill(['external_id' => (string) $row['id']])->save();
            }
        }

        // push prefixes DMS knows and NetBox does not
        foreach (NetworkSubnet::query()->whereNull('external_id')->get() as $subnet) {
            if (isset($remote[$subnet->cidr])) {
                continue;
            }
            $created = $this->netbox->call($ctx, 'POST', '/api/ipam/prefixes/', array_filter([
                'prefix' => $subnet->cidr, 'status' => 'active', 'description' => mb_substr((string) ($subnet->name ?? ''), 0, 200),
            ], fn ($v) => $v !== ''));
            $subnet->forceFill(['external_id' => isset($created['id']) ? (string) $created['id'] : null])->save();
            $stats['pushed_prefixes']++;
        }

        if ((bool) ($instance->config['push_addresses'] ?? false)) {
            $addresses = NetworkAddress::query()->where('status', '!=', NetworkRules::STATUS_IGNORED)->whereNotNull('subnet_id')
                ->orderByDesc('last_seen_at')->limit(self::MAX_ADDRESSES)->get();
            $prefixes = NetworkSubnet::query()->whereIn('id', $addresses->pluck('subnet_id')->unique())->pluck('prefix', 'id');
            foreach ($addresses as $a) {
                $with = $a->ip.'/'.($prefixes[$a->subnet_id] ?? 32);
                $existing = $this->netbox->call($ctx, 'GET', '/api/ipam/ip-addresses/?address='.rawurlencode($a->ip).'&limit=1');
                if ((int) ($existing['count'] ?? 0) > 0) {
                    $stats['skipped']++;

                    continue;
                }
                $this->netbox->call($ctx, 'POST', '/api/ipam/ip-addresses/', array_filter([
                    'address' => $with, 'status' => 'active', 'dns_name' => $this->dns($a->hostname),
                    'description' => mb_substr('Seen by DMS'.($a->mac ? ', MAC '.$a->mac : '').($a->vendor ? ', '.$a->vendor : ''), 0, 200),
                ], fn ($v) => $v !== null && $v !== ''));
                $stats['pushed_addresses']++;
            }
        }

        return $stats;
    }

    private function dns(?string $name): ?string
    {
        return $name !== null && preg_match('/^[A-Za-z0-9.-]{1,200}$/', $name) === 1 ? strtolower($name) : null;
    }
}
