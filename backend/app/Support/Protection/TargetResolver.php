<?php

namespace App\Support\Protection;

use App\Exceptions\ProtectionException;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Services\Protection\ProtectionCommandService;
use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\Queries\ProtectionDeviceQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Turns "what the operator selected" into a concrete, bounded list of device ids.
 *
 * Request shapes (all pages share them):
 *   device_ids[]            explicitly selected devices
 *   all_matching=1 + filters[...]   every device matching the list filters that were on screen
 *   scope=group|filter|all  the target picker of pages that have no device list (group_id, search, status)
 *
 * Nothing is submitted unresolved: the review page shows the exact count and the confirm step sends exactly
 * these ids, so what the operator confirmed is what runs.
 */
final class TargetResolver
{
    public const SAMPLE_SIZE = 12;

    private const FILTER_KEYS = [
        'status', 'group_id', 'search', 'provider', 'engine_version', 'engine_installed', 'capable',
        'restart_required', 'has_recovery_key', 'overlay_status', 'requested_mode',
    ];

    private const BOOLEAN_FILTERS = ['engine_installed', 'capable', 'restart_required', 'has_recovery_key'];

    public function __construct(private readonly ProtectionDeviceQuery $devices)
    {
    }

    /**
     * @throws ProtectionException
     */
    public function fromRequest(Request $request): ResolvedTargets
    {
        $scope = $request->input('scope');

        if ($scope === 'group') {
            $groupId = strtolower(trim((string) $request->input('group_id', '')));
            if (! Str::isUuid($groupId)) {
                throw ProtectionException::validation(['group_id' => ['Choose a group.']]);
            }

            return $this->byFilters(['group_id' => $groupId], 'filter');
        }

        if ($scope === 'filter') {
            $filters = $this->sanitizeFilters(['search' => $request->input('search'), 'status' => $request->input('status')]);
            if ($filters === []) {
                throw ProtectionException::validation(['search' => ['Enter a search text or choose a status, or choose "All enrolled devices".']]);
            }

            return $this->byFilters($filters, 'filter');
        }

        if ($scope === 'all') {
            return $this->byFilters([], 'all');
        }

        if ($request->boolean('all_matching')) {
            return $this->byFilters($this->sanitizeFilters((array) $request->input('filters', [])), 'filter');
        }

        return $this->byIds((array) $request->input('device_ids', []));
    }

    /**
     * @param  array<string,mixed>  $filters
     * @param  string  $kind  filter | all
     */
    public function byFilters(array $filters, string $kind): ResolvedTargets
    {
        $max = ProtectionCommandService::MAX_TARGETS;
        $rows = $this->devices->builder($filters)->orderBy('devices.hostname')->limit($max + 1)->get();

        if ($rows->count() > $max) {
            throw ProtectionException::rule('too_many_targets', sprintf('More than %d devices match. Narrow the selection: one request can target at most %d devices.', $max, $max), 422, ['count' => $rows->count()]);
        }
        if ($rows->isEmpty()) {
            throw ProtectionException::rule('no_targets', 'No device matches the selection.');
        }

        $groupName = isset($filters['group_id']) ? DeviceGroup::query()->whereKey($filters['group_id'])->value('name') : null;
        $description = $kind === 'all' || $filters === []
            ? 'All enrolled devices'
            : (array_keys($filters) === ['group_id'] ? 'Group: '.($groupName ?? $filters['group_id']) : 'Devices matching '.ProtectionFormat::filterSummary($filters, $groupName));

        return new ResolvedTargets(
            ids: $rows->pluck('id')->map(fn ($id) => (string) $id)->all(),
            description: $description,
            sample: $rows->take(self::SAMPLE_SIZE)->map(fn ($row) => ['id' => (string) $row->id, 'hostname' => $row->hostname])->values()->all(),
            kind: $kind,
            filters: $filters,
            groupId: $kind !== 'all' && array_keys($filters) === ['group_id'] ? (string) $filters['group_id'] : null,
        );
    }

    /**
     * @param  array<int,mixed>  $rawIds
     */
    public function byIds(array $rawIds): ResolvedTargets
    {
        $ids = [];
        foreach ($rawIds as $id) {
            $id = is_string($id) ? strtolower(trim($id)) : '';
            if ($id === '') {
                continue;
            }
            if (! Str::isUuid($id)) {
                throw ProtectionException::validation(['device_ids' => ['A selected device id is not valid.']]);
            }
            $ids[$id] = $id;
        }

        if ($ids === []) {
            throw ProtectionException::validation(['targets' => ['Select at least one device.']]);
        }
        if (count($ids) > ProtectionCommandService::MAX_TARGETS) {
            throw ProtectionException::rule('too_many_targets', sprintf('One request can target at most %d devices.', ProtectionCommandService::MAX_TARGETS), 422, ['count' => count($ids)]);
        }

        $devices = Device::query()->whereIn('id', array_values($ids))->orderBy('hostname')->get(['id', 'hostname']);
        if ($devices->count() !== count($ids)) {
            $missing = array_values(array_diff(array_values($ids), $devices->pluck('id')->all()));
            throw ProtectionException::rule('unknown_devices', 'Some of the selected devices no longer exist.', 422, ['device_ids' => $missing]);
        }

        $count = $devices->count();

        return new ResolvedTargets(
            ids: $devices->pluck('id')->map(fn ($id) => (string) $id)->all(),
            description: $count === 1 ? '1 selected device' : $count.' selected devices',
            sample: $devices->take(self::SAMPLE_SIZE)->map(fn ($device) => ['id' => (string) $device->id, 'hostname' => $device->hostname])->values()->all(),
            kind: 'devices',
        );
    }

    /**
     * Only known filter keys with valid values survive; an unknown status is an error, not silently ignored (it
     * would widen the selection).
     *
     * @param  array<string,mixed>  $raw
     * @return array<string,mixed>
     */
    public function sanitizeFilters(array $raw): array
    {
        $filters = [];
        foreach (self::FILTER_KEYS as $key) {
            $value = $raw[$key] ?? null;
            if ($value === null || $value === '' || is_array($value) && $key !== 'status') {
                continue;
            }

            switch ($key) {
                case 'status':
                    $list = is_array($value) ? $value : explode(',', (string) $value);
                    $list = array_values(array_filter(array_map(fn ($s) => trim((string) $s), $list)));
                    if ($list === []) {
                        break;
                    }
                    $unknown = array_diff($list, ProtectionStatus::DISPLAY_STATUSES);
                    if ($unknown !== []) {
                        throw ProtectionException::validation(['status' => ['Unknown status: '.implode(', ', $unknown).'.']]);
                    }
                    $filters['status'] = $list;
                    break;

                case 'group_id':
                    if (! Str::isUuid((string) $value)) {
                        throw ProtectionException::validation(['group_id' => ['The group filter is not valid.']]);
                    }
                    $filters['group_id'] = strtolower((string) $value);
                    break;

                case 'provider':
                    if (! in_array($value, ProtectionDeviceQuery::PROVIDERS, true)) {
                        throw ProtectionException::validation(['provider' => ['Unknown provider filter.']]);
                    }
                    $filters['provider'] = (string) $value;
                    break;

                case 'overlay_status':
                    if (! in_array($value, ProtectionStatus::OVERLAY_STATUSES, true)) {
                        throw ProtectionException::validation(['overlay_status' => ['Unknown overlay status filter.']]);
                    }
                    $filters['overlay_status'] = (string) $value;
                    break;

                case 'requested_mode':
                    if (! in_array($value, ProtectionStatus::REQUESTED_MODES, true)) {
                        throw ProtectionException::validation(['requested_mode' => ['Unknown mode filter.']]);
                    }
                    $filters['requested_mode'] = (string) $value;
                    break;

                case 'search':
                case 'engine_version':
                    $text = trim((string) $value);
                    if ($text !== '') {
                        $filters[$key] = mb_substr($text, 0, 100);
                    }
                    break;

                default:
                    if (in_array($key, self::BOOLEAN_FILTERS, true)) {
                        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                        if ($parsed !== null) {
                            $filters[$key] = $parsed;
                        }
                    }
            }
        }

        return $filters;
    }
}
