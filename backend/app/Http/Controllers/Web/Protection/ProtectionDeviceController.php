<?php

namespace App\Http\Controllers\Web\Protection;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DeviceProtectionState;
use App\Models\Policy;
use App\Models\PolicyVersion;
use App\Models\User;
use App\Services\Protection\NativeInstallFacts;
use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\Queries\ProtectionCommandQuery;
use App\Services\Protection\Queries\ProtectionDeviceQuery;
use App\Services\Protection\Queries\ProtectionGroupQuery;
use App\Services\Protection\Queries\ProtectionVolumeQuery;
use App\Services\Protection\RecoveryCodeService;
use App\Support\Protection\UiOperations;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Protected Devices (list and detail), Groups (list and members), Volume Management and Persistent Storage.
 * Actions on devices and groups go through ProtectionActionController (review, confirm, submit).
 */
class ProtectionDeviceController extends ProtectionWebController
{
    private const DEVICES_PER_PAGE = 25;
    private const VOLUMES_PER_PAGE = 50;

    public function devices(Request $request, ProtectionDeviceQuery $devices): View
    {
        $filters = $this->deviceFilters($request);
        [$sort, $direction] = $this->sorting($request);

        $paginator = $this->linkable(
            $devices->paginate($filters, self::DEVICES_PER_PAGE, $sort, $direction, $this->pageNumber($request)),
            $request
        );
        $access = $this->access($request);

        return view('admin.protection.devices', [
            'can' => $access->flags(),
            'ops' => UiOperations::picker($access),
            'devices' => $paginator,
            'filters' => $filters,
            'sort' => $sort,
            'direction' => $direction,
            // Counts per status for the same filters except the status itself: they drive the status tabs.
            'statusCounts' => $devices->statusCounts(Arr::except($filters, ['status'])),
            'groups' => $this->groupOptions(),
            'engineVersions' => $this->engineVersions(),
        ]);
    }

    public function deviceDetail(Request $request, string $deviceId, ProtectionDeviceQuery $devices, ProtectionCommandQuery $commands, RecoveryCodeService $recovery): View
    {
        abort_unless(Str::isUuid($deviceId), 404);
        $detail = $devices->detail($deviceId);
        abort_if($detail === null, 404);

        $history = $this->linkable($commands->paginate(['device_id' => $deviceId], 15, $this->pageNumber($request, 'commands_page')), $request, 'commands_page');
        $userIds = collect($history->items())->pluck('requested_by')->filter()->unique()->values()->all();
        $access = $this->access($request);

        return view('admin.protection.device-detail', [
            'can' => $access->flags(),
            'ops' => UiOperations::picker($access),
            'detail' => $detail,
            'commandHistory' => $history,
            'users' => $userIds === [] ? collect() : User::query()->whereIn('id', $userIds)->pluck('name', 'id'),
            'appliedPolicy' => $this->appliedPolicy($detail['protection']['desired_config'] ?? null),
            // A key the device offered and the server refused; only then can the stored key be forgotten.
            'refusedRecoveryKeyId' => $access->recovery() ? $recovery->refusedKeyId(Device::query()->findOrFail($deviceId)) : null,
        ]);
    }

    /**
     * Polled by the Device Detail page while a pre-flight check or an install runs (progress bar, phase, outcome).
     */
    public function native(Request $request, string $deviceId): JsonResponse
    {
        abort_unless(Str::isUuid($deviceId), 404);
        $device = Device::query()->find($deviceId);
        abort_if($device === null, 404);

        return response()->json(NativeInstallFacts::forDevice($device))->header('Cache-Control', 'no-store');
    }

    public function groups(Request $request, ProtectionGroupQuery $groups): View
    {
        $search = trim(\App\Support\QueryText::get($request, 'search', ''));
        $summaries = $groups->summaries($search !== '' ? mb_substr($search, 0, 100) : null);
        $access = $this->access($request);

        return view('admin.protection.groups', [
            'can' => $access->flags(),
            'ops' => UiOperations::picker($access),
            'groups' => $this->paginateArray($summaries, $request, 25),
            'search' => $search,
        ]);
    }

    public function groupDetail(Request $request, string $groupId, ProtectionGroupQuery $groups, ProtectionDeviceQuery $devices): View
    {
        abort_unless(Str::isUuid($groupId), 404);
        $group = DeviceGroup::query()->find($groupId);
        abort_if($group === null, 404);

        $filters = Arr::except($this->deviceFilters($request), ['group_id']);
        [$sort, $direction] = $this->sorting($request);
        $access = $this->access($request);

        return view('admin.protection.group-detail', [
            'can' => $access->flags(),
            'ops' => UiOperations::picker($access),
            'group' => $group,
            'members' => $this->linkable($groups->members($groupId, $filters, self::DEVICES_PER_PAGE, $sort, $direction), $request),
            'filters' => $filters,
            'sort' => $sort,
            'direction' => $direction,
            'statusCounts' => $devices->statusCounts(['group_id' => $groupId] + Arr::except($filters, ['status'])),
            'engineVersions' => $this->engineVersions(),
        ]);
    }

    public function volumes(Request $request, ProtectionVolumeQuery $volumes): View
    {
        $filters = $this->volumeFilters($request);
        $access = $this->access($request);

        return view('admin.protection.volumes', [
            'can' => $access->flags(),
            'volumes' => $this->linkable($volumes->volumes($filters, self::VOLUMES_PER_PAGE, $this->pageNumber($request)), $request),
            'totals' => $volumes->totals(),
            'secondaryVolumes' => $volumes->secondaryVolumeLetters(),
            'driverFailed' => $volumes->driverFailedCount(),
            'nativeAdvice' => \App\Support\Protection\NativeTargetAdvisor::assess(null),
            'filters' => $filters,
            'groups' => $this->groupOptions(),
            'restartChoices' => UiOperations::find('configure_volume')?->restartChoices ?? [],
        ]);
    }

    public function storage(Request $request, ProtectionVolumeQuery $volumes): View
    {
        // "status" means the status of the persistent space here (attached, detached, ...), not a device display status.
        $filters = Arr::only($this->volumeFilters($request), ['search', 'group_id']);
        $spaceStatus = \App\Support\QueryText::get($request, 'space_status', '');
        if (in_array($spaceStatus, ['attached', 'detached', 'missing', 'error'], true)) {
            $filters['status'] = $spaceStatus;
        }
        $access = $this->access($request);

        return view('admin.protection.storage', [
            'can' => $access->flags(),
            'spaces' => $this->linkable($volumes->persistentSpaces($filters, self::VOLUMES_PER_PAGE, $this->pageNumber($request)), $request),
            'filters' => $filters,
            'groups' => $this->groupOptions(),
        ]);
    }

    // ------------------------------------------------------------------------------------------------

    /**
     * @return array{0:string,1:string}
     */
    private function sorting(Request $request): array
    {
        $sort = \App\Support\QueryText::get($request, 'sort', 'hostname');
        $direction = strtolower(\App\Support\QueryText::get($request, 'direction', 'asc')) === 'desc' ? 'desc' : 'asc';

        return [in_array($sort, ProtectionDeviceQuery::SORTABLE, true) ? $sort : 'hostname', $direction];
    }

    /**
     * @return list<string>
     */
    private function engineVersions(): array
    {
        return DeviceProtectionState::query()
            ->where('engine_installed', true)
            ->whereNotNull('engine_version')
            ->distinct()
            ->orderBy('engine_version')
            ->limit(100)
            ->pluck('engine_version')
            ->all();
    }

    /**
     * @return array<string,mixed>
     */
    private function volumeFilters(Request $request): array
    {
        $filters = Arr::only($this->deviceFilters($request), ['status', 'group_id', 'search']);
        if (isset($filters['status'])) {
            $filters['status'] = implode(',', $filters['status']);
        }

        $volume = strtoupper(trim(\App\Support\QueryText::get($request, 'volume', '')));
        if (preg_match('/^[A-Z]:$/', $volume) === 1) {
            $filters['volume'] = $volume;
        }
        foreach (['protected_current', 'protected_next'] as $flag) {
            $value = $request->query($flag);
            if (in_array($value, ['1', '0', 'true', 'false'], true)) {
                $filters[$flag] = $value;
            }
        }
        $driverState = \App\Support\QueryText::get($request, 'driver_state', '');
        if (in_array($driverState, ProtectionStatus::DRIVER_STATES, true)) {
            $filters['driver_state'] = $driverState;
        }
        $overlay = \App\Support\QueryText::get($request, 'overlay_status', '');
        if (in_array($overlay, ProtectionStatus::OVERLAY_STATUSES, true)) {
            $filters['overlay_status'] = $overlay;
        }

        return $filters;
    }

    /**
     * Name of the policy version a device's desired configuration came from, for the detail page.
     *
     * @param  array<string,mixed>|null  $desired
     * @return array{policy_id:string,policy_name:string,version_number:int}|null
     */
    private function appliedPolicy(?array $desired): ?array
    {
        $versionId = is_array($desired) ? ($desired['policy_version_id'] ?? null) : null;
        if (! is_string($versionId) || ! Str::isUuid($versionId)) {
            return null;
        }

        $version = PolicyVersion::query()->find($versionId);
        $policy = $version !== null ? Policy::query()->find($version->policy_id) : null;

        return $version !== null && $policy !== null
            ? ['policy_id' => (string) $policy->id, 'policy_name' => (string) $policy->name, 'version_number' => (int) $version->version_number]
            : null;
    }
}
