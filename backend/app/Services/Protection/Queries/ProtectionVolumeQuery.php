<?php

namespace App\Services\Protection\Queries;

use App\Models\DeviceProtectionState;
use App\Services\Protection\ProtectionTime;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Volume-level and persistent-space views across the fleet (Volume Management and Persistent Storage
 * pages). Volumes are stored as JSON on the device state, so they are flattened in PHP; the result set
 * is bounded by the number of devices that reported volumes.
 *
 * Volume filters: volume (e.g. "C:"), protected_current (bool), protected_next (bool), overlay_status,
 * search (hostname), status (effective display status).
 * Persistent-space filters: status (attached|detached|missing|error), search (hostname or label).
 */
class ProtectionVolumeQuery
{
    public function __construct(private readonly ProtectionDeviceQuery $devices)
    {
    }

    /**
     * @param  array<string,mixed>  $filters
     */
    public function volumes(array $filters = [], int $perPage = 50, int $page = 1): LengthAwarePaginator
    {
        $rows = [];
        foreach ($this->stateRows($filters) as $row) {
            foreach ((array) $row['state']->volumes as $volume) {
                if (! is_array($volume)) {
                    continue;
                }
                $entry = [
                    'device_id' => $row['device']->id,
                    'hostname' => $row['device']->hostname,
                    'display_status' => $row['status'],
                    'volume' => $volume['volume'] ?? null,
                    'protected_current' => $volume['protected_current'] ?? null,
                    'protected_next' => $volume['protected_next'] ?? null,
                    'filesystem' => $volume['filesystem'] ?? null,
                    'size_bytes' => $volume['size_bytes'] ?? null,
                    'free_bytes' => $volume['free_bytes'] ?? null,
                    'free_percent' => isset($volume['size_bytes'], $volume['free_bytes']) && $volume['size_bytes'] > 0
                        ? round($volume['free_bytes'] / $volume['size_bytes'] * 100, 1) : null,
                    'convergence_pending' => ($volume['protected_current'] ?? null) !== ($volume['protected_next'] ?? null)
                        && isset($volume['protected_current'], $volume['protected_next']),
                    'overlay_status' => $row['state']->overlay_status,
                    'reported_at' => ProtectionTime::iso($row['state']->reported_at),
                ];

                if (! empty($filters['volume']) && strtoupper((string) $entry['volume']) !== strtoupper((string) $filters['volume'])) {
                    continue;
                }
                foreach (['protected_current', 'protected_next'] as $flag) {
                    if (array_key_exists($flag, $filters) && $filters[$flag] !== null && $filters[$flag] !== ''
                        && $entry[$flag] !== filter_var($filters[$flag], FILTER_VALIDATE_BOOLEAN)) {
                        continue 2;
                    }
                }
                if (! empty($filters['overlay_status']) && $entry['overlay_status'] !== $filters['overlay_status']) {
                    continue;
                }
                $rows[] = $entry;
            }
        }

        usort($rows, fn (array $a, array $b) => [$a['hostname'], $a['volume']] <=> [$b['hostname'], $b['volume']]);

        return $this->paginate($rows, $perPage, $page);
    }

    /**
     * @param  array<string,mixed>  $filters
     */
    public function persistentSpaces(array $filters = [], int $perPage = 50, int $page = 1): LengthAwarePaginator
    {
        $rows = [];
        foreach ($this->stateRows($filters, deviceSearch: false) as $row) {
            foreach ((array) $row['state']->persistent_spaces as $space) {
                if (! is_array($space)) {
                    continue;
                }
                $entry = [
                    'device_id' => $row['device']->id,
                    'hostname' => $row['device']->hostname,
                    'display_status' => $row['status'],
                    'id' => $space['id'] ?? null,
                    'label' => $space['label'] ?? null,
                    'drive_letter' => $space['drive_letter'] ?? null,
                    'size_mb' => $space['size_mb'] ?? null,
                    'hidden' => $space['hidden'] ?? null,
                    'status' => $space['status'] ?? null,
                    'reported_at' => ProtectionTime::iso($row['state']->reported_at),
                ];

                if (! empty($filters['status']) && $entry['status'] !== $filters['status']) {
                    continue;
                }
                if (isset($filters['search']) && trim((string) $filters['search']) !== ''
                    && ! str_contains(strtolower($entry['label'].' '.$entry['hostname']), strtolower(trim((string) $filters['search'])))) {
                    continue;
                }
                $rows[] = $entry;
            }
        }

        usort($rows, fn (array $a, array $b) => [$a['hostname'], $a['label']] <=> [$b['hostname'], $b['label']]);

        return $this->paginate($rows, $perPage, $page);
    }

    /**
     * Fleet-wide protected/unprotected volume totals for the Volume Management header.
     *
     * @return array<string,int>
     */
    public function totals(): array
    {
        $totals = ['volumes' => 0, 'protected_current' => 0, 'unprotected_current' => 0, 'convergence_pending' => 0, 'devices' => 0];
        foreach ($this->stateRows([]) as $row) {
            $totals['devices']++;
            foreach ((array) $row['state']->volumes as $volume) {
                if (! is_array($volume)) {
                    continue;
                }
                $totals['volumes']++;
                if (($volume['protected_current'] ?? null) === true) {
                    $totals['protected_current']++;
                } elseif (($volume['protected_current'] ?? null) === false) {
                    $totals['unprotected_current']++;
                }
                if (isset($volume['protected_current'], $volume['protected_next']) && $volume['protected_current'] !== $volume['protected_next']) {
                    $totals['convergence_pending']++;
                }
            }
        }

        return $totals;
    }

    /**
     * Device + state pairs that reported any volumes / persistent spaces, honouring the device-level filters.
     *
     * @param  array<string,mixed>  $filters
     * @param  bool  $deviceSearch  apply "search" to device attributes (persistent spaces match labels themselves)
     * @return \Generator<int,array{device:object,state:DeviceProtectionState,status:string}>
     */
    private function stateRows(array $filters, bool $deviceSearch = true): \Generator
    {
        $deviceFilters = array_intersect_key($filters, array_flip($deviceSearch ? ['status', 'group_id', 'search'] : ['status', 'group_id']));

        $statesByDevice = DeviceProtectionState::query()
            ->whereNotNull('reported_at')
            ->get()
            ->keyBy('device_id');

        $query = $this->devices->builder($deviceFilters)
            ->whereIn('devices.id', DeviceProtectionState::query()->whereNotNull('reported_at')->select('device_id'))
            ->orderBy('devices.hostname');
        foreach ($query->cursor() as $device) {
            $state = $statesByDevice->get($device->id);
            if ($state !== null) {
                yield ['device' => $device, 'state' => $state, 'status' => (string) $device->effective_display_status];
            }
        }
    }

    /**
     * @param  list<array<string,mixed>>  $rows
     */
    private function paginate(array $rows, int $perPage, int $page): LengthAwarePaginator
    {
        $perPage = max(1, min(200, $perPage));
        $page = max(1, $page);

        return new LengthAwarePaginator(
            array_slice($rows, ($page - 1) * $perPage, $perPage),
            count($rows),
            $perPage,
            $page
        );
    }
}
