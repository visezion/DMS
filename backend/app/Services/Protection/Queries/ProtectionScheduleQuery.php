<?php

namespace App\Services\Protection\Queries;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\MaintenanceExecution;
use App\Models\MaintenanceSchedule;
use App\Models\ProtectionBlackoutPeriod;
use App\Services\Protection\ProtectionPresenter;
use App\Services\Protection\ProtectionTime;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Data behind the Maintenance Schedules page: schedules, their executions (history) and blackout periods, shaped by
 * ProtectionPresenter (so target names are resolved and no model internals leak).
 *
 * Schedule filters: enabled (bool), target_type (device|group|all), search (name).
 * Execution filters: device_id, status (csv or list), from, to (on window_start).
 * Blackout filters: active (bool: enabled and covering now / not), from, to.
 *
 * Creating, updating and deleting go through MaintenanceScheduleService and BlackoutService.
 */
class ProtectionScheduleQuery
{
    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator<int,array<string,mixed>>
     */
    public function schedules(array $filters = [], int $perPage = 25, ?int $page = null): LengthAwarePaginator
    {
        $query = MaintenanceSchedule::query();

        if (array_key_exists('enabled', $filters) && $filters['enabled'] !== null && $filters['enabled'] !== '') {
            $query->where('enabled', filter_var($filters['enabled'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['target_type'])) {
            $query->where('target_type', (string) $filters['target_type']);
        }
        if (isset($filters['search']) && trim((string) $filters['search']) !== '') {
            $like = Like::contains((string) $filters['search']);
            $query->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like]);
        }

        $paginator = $query
            ->orderByRaw('next_run_at IS NULL')
            ->orderBy('next_run_at')
            ->orderBy('name')
            ->paginate(max(1, min(200, $perPage)), ['*'], 'page', $page);

        $names = $this->scheduleTargetNames($paginator->getCollection());
        $paginator->setCollection($paginator->getCollection()->map(
            fn (MaintenanceSchedule $s) => ProtectionPresenter::schedule($s, $this->scheduleTargetName($s, $names))
        ));

        return $paginator;
    }

    /**
     * One schedule with a count of its executions per status, or null when it does not exist.
     *
     * @return array<string,mixed>|null
     */
    public function find(string $scheduleId): ?array
    {
        $schedule = MaintenanceSchedule::query()->find($scheduleId);
        if ($schedule === null) {
            return null;
        }

        $summary = $schedule->executions()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($v) => (int) $v)
            ->all();

        return ProtectionPresenter::schedule($schedule, $this->targetName($schedule)) + ['execution_summary' => $summary];
    }

    /**
     * Presented form of a schedule that was just created or changed (target name resolved).
     *
     * @return array<string,mixed>
     */
    public function present(MaintenanceSchedule $schedule): array
    {
        return ProtectionPresenter::schedule($schedule, $this->targetName($schedule));
    }

    /**
     * Executions (one per device and window), newest window first; all schedules or just one.
     *
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator<int,array<string,mixed>>
     */
    public function executions(array $filters = [], int $perPage = 25, ?int $page = null, ?string $scheduleId = null): LengthAwarePaginator
    {
        $query = MaintenanceExecution::query();

        if ($scheduleId !== null) {
            $query->where('schedule_id', $scheduleId);
        }
        if (! empty($filters['device_id'])) {
            $query->where('device_id', (string) $filters['device_id']);
        }
        if (! empty($filters['status'])) {
            $statuses = is_array($filters['status']) ? $filters['status'] : explode(',', (string) $filters['status']);
            $query->whereIn('status', array_values(array_filter(array_map('trim', $statuses))));
        }
        if (! empty($filters['from'])) {
            $query->where('window_start', '>=', ProtectionTime::parse($filters['from']) ?? now()->subYears(50));
        }
        if (! empty($filters['to'])) {
            $query->where('window_start', '<=', ProtectionTime::parse($filters['to']) ?? now()->addYears(50));
        }

        $paginator = $query
            ->orderByDesc('window_start')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(max(1, min(200, $perPage)), ['*'], 'page', $page);

        $hostnames = Device::query()->whereIn('id', $paginator->getCollection()->pluck('device_id')->unique()->all())->pluck('hostname', 'id');
        $scheduleNames = MaintenanceSchedule::query()->whereIn('id', $paginator->getCollection()->pluck('schedule_id')->filter()->unique()->all())->pluck('name', 'id');
        $paginator->setCollection($paginator->getCollection()->map(fn (MaintenanceExecution $e) => ProtectionPresenter::execution(
            $e,
            $hostnames[$e->device_id] ?? null,
            $scheduleNames[$e->schedule_id] ?? ($e->details['schedule_name'] ?? null)
        )));

        return $paginator;
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator<int,array<string,mixed>>
     */
    public function blackouts(array $filters = [], int $perPage = 25, ?int $page = null): LengthAwarePaginator
    {
        $query = ProtectionBlackoutPeriod::query();

        if (array_key_exists('active', $filters) && $filters['active'] !== null && $filters['active'] !== '') {
            $now = now();
            filter_var($filters['active'], FILTER_VALIDATE_BOOLEAN)
                ? $query->where('enabled', true)->where('starts_at', '<=', $now)->where('ends_at', '>', $now)
                : $query->where(fn ($q) => $q->where('enabled', false)->orWhere('ends_at', '<=', $now)->orWhere('starts_at', '>', $now));
        }
        if (! empty($filters['from'])) {
            $query->where('ends_at', '>=', ProtectionTime::parse($filters['from']) ?? now()->subYears(50));
        }
        if (! empty($filters['to'])) {
            $query->where('starts_at', '<=', ProtectionTime::parse($filters['to']) ?? now()->addYears(50));
        }

        $paginator = $query->orderBy('starts_at')->orderBy('id')->paginate(max(1, min(200, $perPage)), ['*'], 'page', $page);

        $groupNames = DeviceGroup::query()->whereIn('id', $paginator->getCollection()->where('target_type', 'group')->pluck('target_id')->filter()->all())->pluck('name', 'id');
        $deviceNames = Device::query()->whereIn('id', $paginator->getCollection()->where('target_type', 'device')->pluck('target_id')->filter()->all())->pluck('hostname', 'id');
        $paginator->setCollection($paginator->getCollection()->map(fn (ProtectionBlackoutPeriod $b) => ProtectionPresenter::blackout(
            $b,
            match ($b->target_type) {
                'group' => $groupNames[$b->target_id] ?? null,
                'device' => $deviceNames[$b->target_id] ?? null,
                default => 'All devices',
            }
        )));

        return $paginator;
    }

    /**
     * Presented form of a blackout that was just created or changed (target name resolved).
     *
     * @return array<string,mixed>
     */
    public function presentBlackout(ProtectionBlackoutPeriod $blackout): array
    {
        return ProtectionPresenter::blackout($blackout, match ($blackout->target_type) {
            'group' => DeviceGroup::query()->whereKey($blackout->target_id)->value('name'),
            'device' => Device::query()->whereKey($blackout->target_id)->value('hostname'),
            default => 'All devices',
        });
    }

    /**
     * @param  array<string,string>|null  $names  pre-resolved names keyed "type:id" (see scheduleTargetNames())
     */
    private function targetName(MaintenanceSchedule $schedule, ?array $names = null): ?string
    {
        return $this->scheduleTargetName($schedule, $names ?? $this->scheduleTargetNames(new Collection([$schedule])));
    }

    /**
     * @param  array<string,string>  $names
     */
    private function scheduleTargetName(MaintenanceSchedule $schedule, array $names): ?string
    {
        return $names[$schedule->target_type.':'.$schedule->target_id] ?? ($schedule->target_type === 'all' ? 'All devices' : null);
    }

    /**
     * @param  Collection<int,MaintenanceSchedule>  $schedules
     * @return array<string,string> "group:<id>" / "device:<id>" => name
     */
    private function scheduleTargetNames(Collection $schedules): array
    {
        $names = [];
        foreach (DeviceGroup::query()->whereIn('id', $schedules->where('target_type', 'group')->pluck('target_id')->filter()->all())->get(['id', 'name']) as $group) {
            $names['group:'.$group->id] = $group->name;
        }
        foreach (Device::query()->whereIn('id', $schedules->where('target_type', 'device')->pluck('target_id')->filter()->all())->get(['id', 'hostname']) as $device) {
            $names['device:'.$device->id] = $device->hostname;
        }

        return $names;
    }
}
