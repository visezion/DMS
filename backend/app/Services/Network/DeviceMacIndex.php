<?php

namespace App\Services\Network;

use App\Models\Device;
use App\Services\Protection\WakeOnLanPlanner;
use Illuminate\Support\Facades\Cache;

/**
 * MAC address to enrolled device, built from the network inventory the agents report. Cached briefly: the map is rebuilt from the devices table
 * (chunked), which is fine for a school or office fleet and keeps ingestion of discovery results cheap.
 */
class DeviceMacIndex
{
    private const KEY = 'network.device_mac_index';

    public function __construct(private readonly WakeOnLanPlanner $planner)
    {
    }

    /**
     * @return array<string,array{device_id:string,hostname:?string}> normalised MAC (AA-BB-..) => device
     */
    public function map(): array
    {
        return Cache::remember(self::KEY, 300, fn (): array => $this->build());
    }

    public function find(?string $mac): ?array
    {
        return $mac === null ? null : ($this->map()[$mac] ?? null);
    }

    public function forget(): void
    {
        Cache::forget(self::KEY);
    }

    /** @return array<string,array{device_id:string,hostname:?string}> */
    private function build(): array
    {
        $map = [];
        Device::query()->select(['id', 'hostname', 'tags'])->orderBy('id')->chunk(500, function ($devices) use (&$map): void {
            foreach ($devices as $device) {
                foreach ($this->planner->macAddresses(is_array($device->tags) ? $device->tags : []) as $mac) {
                    $map[$mac] ??= ['device_id' => (string) $device->id, 'hostname' => $device->hostname];
                }
            }
        });

        return $map;
    }
}
