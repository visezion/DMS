<?php

namespace App\Services\Assets;

use App\Models\Assets\SoftwareLicense;
use App\Models\Device;
use Illuminate\Support\Collection;

/**
 * Software assets: installed software aggregated from agent inventory (devices.tags['inventory']['installed_software']),
 * and licence compliance (devices with a matching title versus licensed seats). One pass over the devices.
 */
class SoftwareCompliance
{
    /**
     * @return array{titles:Collection<int,array{name:string,publisher:?string,installs:int,versions:array<int,string>}>,devices:int,device_names:array<string,array<int,string>>}
     */
    public function installed(): array
    {
        $titles = [];
        $devicesWithSoftware = 0;
        $deviceNames = [];
        foreach (Device::query()->select(['id', 'tags'])->cursor() as $device) {
            $tags = is_array($device->tags) ? $device->tags : [];
            $rows = data_get($tags, 'inventory.installed_software', []);
            if (! is_array($rows) || $rows === []) {
                continue;
            }
            $seen = [];
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $name = trim((string) ($row['name'] ?? $row['display_name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $key = mb_strtolower($name);
                $titles[$key] ??= ['name' => $name, 'publisher' => null, 'installs' => 0, 'versions' => []];
                $publisher = trim((string) ($row['publisher'] ?? ''));
                if ($publisher !== '' && $titles[$key]['publisher'] === null) {
                    $titles[$key]['publisher'] = $publisher;
                }
                $version = trim((string) ($row['version'] ?? ''));
                if ($version !== '') {
                    $titles[$key]['versions'][$version] = $version;
                }
                if (! isset($seen[$key])) {
                    $seen[$key] = true;
                    $titles[$key]['installs']++;
                }
            }
            if ($seen !== []) {
                $devicesWithSoftware++;
                $deviceNames[$device->id] = array_keys($seen);
            }
        }

        return [
            'titles' => collect($titles)->map(fn ($t) => ['versions' => array_values($t['versions'])] + $t)->sortByDesc('installs')->values(),
            'devices' => $devicesWithSoftware,
            'device_names' => $deviceNames,
        ];
    }

    /**
     * @return Collection<int,array{license:SoftwareLicense,installed:int,seats:int,over_by:int,status:string,expires_in_days:?int}>
     */
    public function compliance(): Collection
    {
        $deviceNames = $this->installed()['device_names'];
        $warn = Settings::get('assets.replacement')['license_warn_days'] ?? null;

        return SoftwareLicense::query()->orderBy('name')->get()->map(function (SoftwareLicense $license) use ($deviceNames, $warn): array {
            $needle = mb_strtolower(trim($license->match_pattern));
            $installed = 0;
            if ($needle !== '') {
                foreach ($deviceNames as $names) {
                    foreach ($names as $name) {
                        if (str_contains($name, $needle)) {
                            $installed++;
                            break;
                        }
                    }
                }
            }
            $days = $license->expires_at ? (int) floor(now()->startOfDay()->diffInDays($license->expires_at->copy()->startOfDay(), false)) : null;
            $status = 'compliant';
            if ($days !== null && $days < 0) {
                $status = 'expired';
            } elseif ($installed > $license->seats) {
                $status = 'over';
            } elseif ($days !== null && $warn !== null && $days <= (int) $warn) {
                $status = 'expiring';
            }

            return [
                'license' => $license, 'installed' => $installed, 'seats' => (int) $license->seats,
                'over_by' => max(0, $installed - (int) $license->seats), 'status' => $status, 'expires_in_days' => $days,
            ];
        });
    }
}
