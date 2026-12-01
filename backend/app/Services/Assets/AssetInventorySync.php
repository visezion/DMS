<?php

namespace App\Services\Assets;

use App\Models\Assets\Asset;
use App\Models\Device;
use Illuminate\Support\Facades\DB;

/**
 * Keeps one asset per managed device in step with the agent inventory (devices.tags['inventory']): manufacturer, model,
 * serial, CPU, RAM, disk, OS, BIOS and MAC addresses. A person's edit of manufacturer/model/serial is kept (manual
 * override). History only records material changes, so a monthly Windows build bump does not flood it.
 */
class AssetInventorySync
{
    public function __construct(private readonly AssetRegistry $registry)
    {
    }

    /** @return array{asset:?Asset,created:bool,changed:bool} */
    public function syncDevice(Device $device): array
    {
        $facts = $this->extract($device);
        $asset = Asset::query()->withoutGlobalScopes()->where('device_id', $device->id)->first();
        $hash = sha1((string) json_encode($facts));

        if ($asset === null) {
            $asset = DB::transaction(function () use ($device, $facts, $hash): Asset {
                $asset = $this->registry->create([
                    'name' => $device->hostname, 'kind' => 'computer', 'status' => 'deployed',
                    'manufacturer' => $facts['manufacturer'], 'model' => $facts['model'], 'serial_number' => $facts['serial_number'],
                ], null, $device->tenant_id);
                $asset->forceFill([
                    'device_id' => $device->id, 'specs' => $facts['specs'] + ['_hash' => $hash],
                    'last_inventory_at' => $this->inventoryAt($device),
                ])->save();
                $this->registry->log($asset, 'linked', 'Created from the managed device '.($device->hostname ?: $device->id).'.', ['device_id' => $device->id]);

                return $asset;
            });

            return ['asset' => $asset, 'created' => true, 'changed' => true];
        }

        if (($asset->specs['_hash'] ?? null) === $hash) {
            return ['asset' => $asset, 'created' => false, 'changed' => false];
        }

        $overrides = (array) ($asset->manual_overrides ?? []);
        $changes = [];
        foreach (AssetRegistry::INVENTORY_FIELDS as $field) {
            if (isset($overrides[$field]) || $facts[$field] === null) {
                continue;
            }
            if ((string) $asset->{$field} !== (string) $facts[$field]) {
                $changes[$field] = ['from' => $asset->{$field}, 'to' => $facts[$field]];
                $asset->{$field} = $facts[$field];
            }
        }
        $old = (array) ($asset->specs ?? []);
        foreach (['cpu', 'ram_gb', 'disk_gb', 'bios', 'macs', 'os'] as $key) {
            if (($old[$key] ?? null) !== ($facts['specs'][$key] ?? null) && ! ($key === 'os' && ($old['os'] ?? null) !== null && $this->osFamily($old['os']) === $this->osFamily($facts['specs']['os'] ?? null))) {
                $changes[$key] = ['from' => $old[$key] ?? null, 'to' => $facts['specs'][$key] ?? null];
            }
        }
        if ($asset->name === null || $asset->name === '') {
            $asset->name = $device->hostname;
        }
        $asset->forceFill(['specs' => $facts['specs'] + ['_hash' => $hash], 'last_inventory_at' => $this->inventoryAt($device)])->save();
        $material = array_diff_key($changes, ['os' => 1]) + (isset($changes['os']) ? ['os' => $changes['os']] : []);
        if ($old !== [] && $material !== []) {
            $this->registry->log($asset, 'inventory', 'Hardware inventory changed: '.implode(', ', array_keys($material)).'.', ['changes' => $material]);
        }

        return ['asset' => $asset, 'created' => false, 'changed' => true];
    }

    /** Backfill: every device without an asset gets one. @return array{created:int,updated:int} */
    public function syncAll(): array
    {
        $created = $updated = 0;
        foreach (Device::query()->withoutGlobalScopes()->cursor() as $device) {
            $r = $this->syncDevice($device);
            $created += $r['created'] ? 1 : 0;
            $updated += (! $r['created'] && $r['changed']) ? 1 : 0;
        }

        return compact('created', 'updated');
    }

    /** @return array{manufacturer:?string,model:?string,serial_number:?string,specs:array<string,mixed>} */
    public function extract(Device $device): array
    {
        $tags = is_array($device->tags) ? $device->tags : [];
        $inv = is_array($tags['inventory'] ?? null) ? $tags['inventory'] : [];
        $identity = is_array($inv['device_identity'] ?? null) ? $inv['device_identity'] : [];
        $tagIdentity = is_array($tags['device_identity'] ?? null) ? $tags['device_identity'] : [];
        $pick = function (string $key) use ($identity, $tagIdentity): ?string {
            foreach ([$identity, $tagIdentity] as $src) {
                $v = trim((string) ($src[$key] ?? ''));
                if ($v !== '') {
                    return mb_substr($v, 0, 190);
                }
            }

            return null;
        };
        $serial = $pick('serial_number') ?? (trim((string) $device->serial_number) !== '' ? mb_substr(trim((string) $device->serial_number), 0, 190) : null);

        $ram = (int) data_get($inv, 'memory.total_bytes', 0);
        $disk = 0;
        foreach ((array) ($inv['disks'] ?? []) as $d) {
            $disk += is_array($d) ? (int) ($d['total_bytes'] ?? 0) : 0;
        }
        $macs = [];
        foreach ((array) data_get($inv, 'network.adapters', []) as $nic) {
            $mac = is_array($nic) ? strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) ($nic['mac'] ?? ''))) : '';
            if (strlen($mac) === 12 && $mac !== '000000000000') {
                $macs[] = implode(':', str_split($mac, 2));
            }
        }
        sort($macs);
        $cpu = trim((string) data_get($inv, 'cpu.model', ''));

        return [
            'manufacturer' => $pick('manufacturer'),
            'model' => $pick('model'),
            'serial_number' => $serial,
            'specs' => array_filter([
                'cpu' => $cpu !== '' ? $cpu : null,
                'cpu_cores' => ((int) data_get($inv, 'cpu.logical_cores', 0)) ?: null,
                'ram_gb' => $ram > 0 ? round($ram / 1073741824, 1) : null,
                'disk_gb' => $disk > 0 ? round($disk / 1073741824) : null,
                'os' => trim((string) $device->os_name) !== '' ? trim($device->os_name.' '.$device->os_version) : null,
                'bios' => $pick('bios_uefi_version'),
                'macs' => array_values(array_unique($macs)) ?: null,
            ], fn ($v) => $v !== null),
        ];
    }

    private function inventoryAt(Device $device): ?\Illuminate\Support\Carbon
    {
        $at = is_array($device->tags) ? ($device->tags['inventory_updated_at'] ?? null) : null;
        try {
            return $at ? \Illuminate\Support\Carbon::parse($at) : now();
        } catch (\Throwable) {
            return now();
        }
    }

    private function osFamily(?string $os): string
    {
        return strtolower(preg_replace('/[\d.\s]+$/', '', (string) $os) ?? '');
    }
}
