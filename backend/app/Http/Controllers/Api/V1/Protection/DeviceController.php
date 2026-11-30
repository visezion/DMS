<?php

namespace App\Http\Controllers\Api\V1\Protection;

use App\Exceptions\ProtectionException;
use App\Models\DeviceGroup;
use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\Queries\ProtectionDeviceQuery;
use App\Services\Protection\Queries\ProtectionGroupQuery;
use App\Services\Protection\Queries\ProtectionVolumeQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Devices, device groups, volumes and persistent storage (read-only, `protection.view`).
 */
class DeviceController extends ProtectionApiController
{
    public function index(Request $request, ProtectionDeviceQuery $devices): JsonResponse
    {
        $params = $this->validated($request->query(), $this->deviceListRules() + [
            'sort' => ['nullable', 'string', 'in:'.implode(',', ProtectionDeviceQuery::SORTABLE)],
            'direction' => ['nullable', 'string', 'in:asc,desc'],
        ]);
        $paging = $this->paging($request);

        $paginator = $devices->paginate(
            $this->deviceFilters($params),
            $paging['per_page'],
            $params['sort'] ?? null,
            $params['direction'] ?? 'asc',
            $paging['page']
        );

        $response = $this->paginated($paginator)->getData(true);
        // Counts per status for the same filters except the status filter itself (drives the status tabs).
        $response['meta']['status_counts'] = $devices->statusCounts(array_diff_key($this->deviceFilters($params), ['status' => 1]));

        return response()->json($response);
    }

    public function show(string $deviceId, ProtectionDeviceQuery $devices): JsonResponse
    {
        $detail = $devices->detail($deviceId);
        if ($detail === null) {
            throw ProtectionException::notFound('Device not found.');
        }

        return response()->json($detail);
    }

    public function groups(Request $request, ProtectionGroupQuery $groups): JsonResponse
    {
        $params = $this->validated($request->query(), ['search' => ['nullable', 'string', 'max:100']]);

        return response()->json(['data' => $groups->summaries($params['search'] ?? null)]);
    }

    public function groupDevices(Request $request, string $groupId, ProtectionGroupQuery $groups): JsonResponse
    {
        if (! DeviceGroup::query()->whereKey($groupId)->exists()) {
            throw ProtectionException::notFound('Group not found.');
        }

        $params = $this->validated($request->query(), $this->deviceListRules() + [
            'sort' => ['nullable', 'string', 'in:'.implode(',', ProtectionDeviceQuery::SORTABLE)],
            'direction' => ['nullable', 'string', 'in:asc,desc'],
        ]);
        $paging = $this->paging($request);

        return $this->paginated($groups->members($groupId, $this->deviceFilters($params), $paging['per_page'], $params['sort'] ?? null, $params['direction'] ?? 'asc'));
    }

    public function volumes(Request $request, ProtectionVolumeQuery $volumes): JsonResponse
    {
        $params = $this->validated($request->query(), [
            'volume' => ['nullable', 'string', 'regex:/^[A-Za-z]:$/'],
            'protected_current' => ['nullable', 'boolean'],
            'protected_next' => ['nullable', 'boolean'],
            'overlay_status' => ['nullable', 'string', 'in:'.implode(',', ProtectionStatus::OVERLAY_STATUSES)],
            'driver_state' => ['nullable', 'string', 'in:'.implode(',', ProtectionStatus::DRIVER_STATES)],
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string'],
            'group_id' => ['nullable', 'uuid'],
        ]);
        $paging = $this->paging($request, 50);

        return $this->paginated($volumes->volumes($params, $paging['per_page'], $paging['page']));
    }

    public function volumeTotals(ProtectionVolumeQuery $volumes): JsonResponse
    {
        return response()->json($volumes->totals());
    }

    public function persistentSpaces(Request $request, ProtectionVolumeQuery $volumes): JsonResponse
    {
        $params = $this->validated($request->query(), [
            'status' => ['nullable', 'string', 'in:attached,detached,missing,error'],
            'search' => ['nullable', 'string', 'max:100'],
            'group_id' => ['nullable', 'uuid'],
        ]);
        $paging = $this->paging($request, 50);

        return $this->paginated($volumes->persistentSpaces($params, $paging['per_page'], $paging['page']));
    }

    /**
     * @return array<string,mixed>
     */
    private function deviceListRules(): array
    {
        return [
            'status' => ['nullable', 'string'],
            'group_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:100'],
            'provider' => ['nullable', 'string', 'in:'.implode(',', ProtectionDeviceQuery::PROVIDERS)],
            'engine_version' => ['nullable', 'string', 'max:64'],
            'engine_installed' => ['nullable', 'boolean'],
            'capable' => ['nullable', 'boolean'],
            'restart_required' => ['nullable', 'boolean'],
            'has_recovery_key' => ['nullable', 'boolean'],
            'overlay_status' => ['nullable', 'string', 'in:'.implode(',', ProtectionStatus::OVERLAY_STATUSES)],
            'requested_mode' => ['nullable', 'string', 'in:'.implode(',', ProtectionStatus::REQUESTED_MODES)],
        ];
    }

    /**
     * Validated list parameters reduced to the device query's filter keys; invalid statuses are a 422.
     *
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function deviceFilters(array $params): array
    {
        $filters = array_intersect_key($params, array_flip([
            'status', 'group_id', 'search', 'provider', 'engine_version', 'engine_installed', 'capable',
            'restart_required', 'has_recovery_key', 'overlay_status', 'requested_mode',
        ]));

        if (! empty($filters['status'])) {
            $requested = array_filter(array_map('trim', explode(',', (string) $filters['status'])));
            $unknown = array_diff($requested, ProtectionStatus::DISPLAY_STATUSES);
            if ($unknown !== []) {
                throw ProtectionException::validation(['status' => ['Unknown status: '.implode(', ', $unknown).'. Allowed: '.implode(', ', ProtectionStatus::DISPLAY_STATUSES).'.']]);
            }
            $filters['status'] = array_values($requested);
        }

        return $filters;
    }
}
