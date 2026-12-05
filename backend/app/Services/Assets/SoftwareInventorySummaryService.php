<?php

namespace App\Services\Assets;

use App\Models\Device;
use App\Models\PackageModel;
use Illuminate\Support\Str;

class SoftwareInventorySummaryService
{
    /**
     * Tolerate arch/edition suffixes in inventory names, e.g. "Notepad++ (64-bit x64)" vs package "Remote Notepad++".
     * Matches when the suffix-stripped inventory name equals a package name or appears in it on word boundaries.
     *
     * @param  array<int,string|int>  $managedNames  lower-cased package names/slugs
     */
    private function inventoryNameMatchesManagedPackage(string $normalizedName, array $managedNames): bool
    {
        $stripped = trim((string) preg_replace('/\s*[\(\[][^\)\]]*[\)\]]\s*/', ' ', $normalizedName));
        $stripped = trim((string) preg_replace('/\s+(x64|x86|amd64|win64|win32|64-bit|32-bit)$/i', '', $stripped));
        if (strlen($stripped) < 4) {
            return false;
        }
        $pattern = '/(?<![a-z0-9])'.preg_quote($stripped, '/').'(?![a-z0-9])/i';
        foreach ($managedNames as $name) {
            $name = (string) $name;
            if ($name === $stripped || preg_match($pattern, $name) === 1) {
                return true;
            }
        }

        return false;
    }

    public function collectSoftwareInventorySummary(string $search = ''): array
    {
        $normalizedSearch = Str::lower(trim($search));

        $managedNameLookup = PackageModel::query()
            ->get(['name', 'slug'])
            ->flatMap(function (PackageModel $package) {
                return [
                    Str::lower(trim((string) ($package->name ?? ''))),
                    Str::lower(trim((string) ($package->slug ?? ''))),
                ];
            })
            ->filter(fn (string $value) => $value !== '')
            ->unique()
            ->values()
            ->flip()
            ->all();

        $softwareByName = [];
        $devicesWithSoftware = 0;

        foreach (Device::query()->select(['id', 'tags'])->cursor() as $device) {
            $tags = is_array($device->tags) ? $device->tags : [];
            $inventory = is_array($tags['inventory'] ?? null) ? $tags['inventory'] : [];
            $installedSoftware = collect(data_get($inventory, 'installed_software', []))
                ->filter(fn ($row) => is_array($row))
                ->values();

            if ($installedSoftware->isNotEmpty()) {
                $devicesWithSoftware++;
            }

            foreach ($installedSoftware as $entry) {
                $name = trim((string) ($entry['name'] ?? $entry['display_name'] ?? ''));
                if ($name === '') {
                    continue;
                }

                $normalizedName = Str::lower($name);
                $normalizedSlug = Str::lower(Str::slug($name));
                $publisher = trim((string) ($entry['publisher'] ?? ''));
                $version = trim((string) ($entry['version'] ?? ''));
                $isManaged = isset($managedNameLookup[$normalizedName]) || ($normalizedSlug !== '' && isset($managedNameLookup[$normalizedSlug]));
                if (! $isManaged) {
                    $isManaged = $this->inventoryNameMatchesManagedPackage($normalizedName, array_keys($managedNameLookup));
                }

                if (! isset($softwareByName[$normalizedName])) {
                    $softwareByName[$normalizedName] = [
                        'name' => $name,
                        'publisher' => $publisher !== '' ? $publisher : null,
                        'installations' => 0,
                        'device_ids' => [],
                        'versions' => [],
                        'managed' => $isManaged,
                    ];
                }

                $softwareByName[$normalizedName]['installations']++;
                $softwareByName[$normalizedName]['device_ids'][$device->id] = true;
                if ($publisher !== '' && $softwareByName[$normalizedName]['publisher'] === null) {
                    $softwareByName[$normalizedName]['publisher'] = $publisher;
                }
                if ($version !== '' && count($softwareByName[$normalizedName]['versions']) < 8) {
                    $softwareByName[$normalizedName]['versions'][$version] = true;
                }
                if ($isManaged) {
                    $softwareByName[$normalizedName]['managed'] = true;
                }
            }
        }

        $rows = collect($softwareByName)
            ->map(function (array $row) {
                return [
                    'name' => (string) $row['name'],
                    'publisher' => is_string($row['publisher']) ? $row['publisher'] : '',
                    'installations' => (int) $row['installations'],
                    'devices' => count($row['device_ids']),
                    'versions' => array_keys($row['versions']),
                    'managed' => (bool) $row['managed'],
                ];
            })
            ->sortByDesc('installations')
            ->values();

        if ($normalizedSearch !== '') {
            $rows = $rows
                ->filter(function (array $row) use ($normalizedSearch) {
                    if (str_contains(Str::lower((string) ($row['name'] ?? '')), $normalizedSearch)) {
                        return true;
                    }
                    if (str_contains(Str::lower((string) ($row['publisher'] ?? '')), $normalizedSearch)) {
                        return true;
                    }

                    $versions = collect($row['versions'] ?? [])
                        ->map(fn ($version) => Str::lower((string) $version))
                        ->implode(' ');

                    return $versions !== '' && str_contains($versions, $normalizedSearch);
                })
                ->values();
        }

        return [
            'rows' => $rows,
            'devices_with_software' => $devicesWithSoftware,
            'total_installations' => (int) $rows->sum('installations'),
        ];
    }
}
