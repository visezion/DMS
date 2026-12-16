<?php

namespace App\Services\Protection\Queries;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DeviceProtectionState;
use App\Models\MaintenanceExecution;
use App\Models\MaintenanceSchedule;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEvent;
use App\Services\Protection\NativeInstallFacts;
use App\Services\Protection\ProtectionPresenter;
use App\Services\Protection\ProtectionSettings;
use App\Support\Protection\ProtectionProviders;
use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\ProtectionTime;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Filtered, sortable, paginated device lists and device detail for the protection UI/API.
 *
 * "Offline" is always computed here from devices.last_seen_at and protection.offline_after_minutes; the
 * status stored on device_protection_states is the last *reported* status (contract 1.5 rules 2-10).
 *
 * Filters (all optional): status (display status or list), group_id, search, provider (uwf|native|vhdx|recovery|none),
 * engine_version, engine_installed (bool), capable (bool), restart_required (bool), overlay_status,
 * requested_mode, has_recovery_key (bool).
 * Sorting: hostname, display_status, last_seen_at, reported_at, engine_version, overlay_used_percent,
 * os_name, agent_version (direction asc|desc).
 */
class ProtectionDeviceQuery
{
    public const PROVIDERS = ProtectionProviders::FILTER_IDS;
    public const SORTABLE = ['hostname', 'display_status', 'last_seen_at', 'reported_at', 'engine_version', 'overlay_used_percent', 'os_name', 'agent_version'];

    public function __construct(private readonly ProtectionSettings $settings)
    {
    }

    /**
     * SQL expression that yields the effective display status; bind it with offlineCutoff().
     */
    public function statusExpression(): string
    {
        return "CASE WHEN devices.last_seen_at IS NULL OR devices.last_seen_at < ? THEN 'offline' "
            ."WHEN dps.reported_at IS NULL THEN 'unknown' ELSE dps.display_status END";
    }

    public function offlineCutoff(): \Carbon\CarbonInterface
    {
        return ProtectionTime::now()->subMinutes(max(1, $this->settings->offlineAfterMinutes()));
    }

    /**
     * Devices left-joined with their protection state, tenant-scoped through the Device model.
     *
     * @param  array<string,mixed>  $filters
     */
    public function builder(array $filters = []): Builder
    {
        $cutoff = $this->offlineCutoff();
        $expression = $this->statusExpression();

        $query = Device::query()
            ->leftJoin('device_protection_states as dps', 'dps.device_id', '=', 'devices.id')
            ->select([
                'devices.id', 'devices.hostname', 'devices.os_name', 'devices.os_version', 'devices.agent_version',
                'devices.status', 'devices.last_seen_at', 'devices.tenant_id',
                'dps.engine_installed', 'dps.engine_reachable', 'dps.engine_problem_since', 'dps.engine_version', 'dps.active_provider',
                'dps.protection_capable', 'dps.requested_mode', 'dps.effective_state', 'dps.display_status',
                'dps.restart_required', 'dps.thaw_restarts_remaining', 'dps.overlay_status', 'dps.overlay_used_mb',
                'dps.overlay_max_mb', 'dps.maintenance_phase', 'dps.recovery_key_id', 'dps.providers', 'dps.volumes', 'dps.boot', 'dps.desired_config', 'dps.reported_at', 'dps.collected_at',
            ])
            ->selectRaw($expression.' as effective_display_status', [$cutoff]);

        $this->applyFilters($query, $filters, $expression, $cutoff);

        return $query;
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator<int,array<string,mixed>>
     */
    public function paginate(array $filters = [], int $perPage = 25, ?string $sort = null, string $direction = 'asc', ?int $page = null): LengthAwarePaginator
    {
        $perPage = max(1, min(200, $perPage));
        $direction = strtolower($direction) === 'desc' ? 'desc' : 'asc';
        $sort = in_array($sort, self::SORTABLE, true) ? $sort : 'hostname';

        $query = $this->builder($filters);
        $cutoff = $this->offlineCutoff();

        match ($sort) {
            'display_status' => $query->orderByRaw($this->statusExpression().' '.$direction, [$cutoff]),
            'overlay_used_percent' => $query->orderByRaw('CASE WHEN dps.overlay_max_mb > 0 THEN dps.overlay_used_mb / dps.overlay_max_mb END '.$direction),
            'engine_version' => $query->orderBy('dps.engine_version', $direction),
            'reported_at' => $query->orderBy('dps.reported_at', $direction),
            default => $query->orderBy('devices.'.$sort, $direction),
        };
        $query->orderBy('devices.id');

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $paginator->setCollection($paginator->getCollection()->map(fn ($row) => ProtectionPresenter::deviceRow($row->getAttributes())));

        return $paginator;
    }

    /**
     * Effective display status of every device, e.g. ['protected' => 12, 'offline' => 3, ...].
     *
     * @param  array<string,mixed>  $filters
     * @return array<string,int>
     */
    public function statusCounts(array $filters = []): array
    {
        $cutoff = $this->offlineCutoff();
        $expression = $this->statusExpression();

        $base = Device::query()
            ->leftJoin('device_protection_states as dps', 'dps.device_id', '=', 'devices.id')
            ->selectRaw($expression.' as st', [$cutoff]);
        $this->applyFilters($base, $filters, $expression, $cutoff);

        $rows = DB::query()->fromSub($base, 't')->selectRaw('st, count(*) as total')->groupBy('st')->pluck('total', 'st');

        $counts = array_fill_keys(ProtectionStatus::DISPLAY_STATUSES, 0);
        foreach ($rows as $status => $total) {
            $counts[(string) $status] = (int) $total;
        }

        return $counts;
    }

    /**
     * When the PC went silent within 30 minutes after a successful "Recovery boot (once)", the time that command finished (ISO 8601):
     * the PC is then most likely running the original Windows, where the DMS agent and engine services are disabled on purpose, so DMS
     * cannot reach it and cannot send the restart back. Null otherwise.
     */
    private function recoveryBootBeforeSilence(Device $device): ?string
    {
        if ($device->last_seen_at === null) {
            return null;
        }
        $finished = ProtectionCommand::query()
            ->where('device_id', $device->id)
            ->where('action', \App\Services\Protection\ProtectionActionCatalog::NATIVE_BOOT_ONCE)
            ->where('status', ProtectionCommand::STATUS_SUCCEEDED)
            ->whereNotNull('finished_at')
            ->orderByDesc('finished_at')
            ->value('finished_at');
        if ($finished === null) {
            return null;
        }
        $finishedAt = \Illuminate\Support\Carbon::parse($finished);
        $lastSeen = \Illuminate\Support\Carbon::parse($device->last_seen_at);

        return $lastSeen->greaterThanOrEqualTo($finishedAt->copy()->subMinute()) && $lastSeen->lessThanOrEqualTo($finishedAt->copy()->addMinutes(30))
            ? $finishedAt->toIso8601String()
            : null;
    }

    /**
     * Complete detail of one device: identity, state, groups, recent events, commands and maintenance.
     *
     * @return array<string,mixed>|null
     */
    public function detail(string $deviceId, int $recentEvents = 25, int $recentCommands = 15): ?array
    {
        $device = Device::query()->find($deviceId);
        if ($device === null) {
            return null;
        }

        $state = DeviceProtectionState::query()->where('device_id', $device->id)->first();
        $offline = ProtectionStatus::isOffline($device->last_seen_at, $this->settings->offlineAfterMinutes());
        $effective = ProtectionStatus::deriveDisplayStatus(
            $offline,
            $state !== null && $state->reported_at !== null,
            $state?->effective_state,
            (bool) $state?->restart_required,
            (bool) $state?->has_critical_error,
            $state !== null && \App\Support\Protection\NativeEngineHealth::unhealthy($state->engine_installed, $state->engine_reachable, $state->active_provider, is_array($state->boot) ? $state->boot : null, $state->engine_problem_since),
        );

        $groups = DeviceGroup::query()
            ->whereIn('id', DB::table('device_group_memberships')->where('device_id', $device->id)->pluck('device_group_id'))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($g) => ['id' => $g->id, 'name' => $g->name])
            ->all();

        $events = ProtectionEvent::query()
            ->where('device_id', $device->id)
            ->orderByDesc('occurred_at')
            ->limit(max(1, min(200, $recentEvents)))
            ->get()
            ->map(fn (ProtectionEvent $e) => ProtectionPresenter::event($e, $device->hostname))
            ->all();

        $commands = ProtectionCommand::query()
            ->where('device_id', $device->id)
            ->orderByDesc('created_at')
            ->limit(max(1, min(100, $recentCommands)))
            ->get()
            ->map(fn (ProtectionCommand $c) => ProtectionPresenter::command($c, $device->hostname))
            ->all();

        $executions = MaintenanceExecution::query()
            ->where('device_id', $device->id)
            ->orderByDesc('window_start')
            ->limit(10)
            ->get();
        $scheduleNames = MaintenanceSchedule::query()->whereIn('id', $executions->pluck('schedule_id')->filter()->unique()->all())->pluck('name', 'id');
        $executions = $executions
            ->map(fn (MaintenanceExecution $e) => ProtectionPresenter::execution(
                $e,
                $device->hostname,
                $scheduleNames[$e->schedule_id] ?? ($e->details['schedule_name'] ?? null)
            ))
            ->all();

        return [
            'device' => ProtectionPresenter::deviceIdentity($device) + ['online' => ! $offline],
            'recovery_boot_at' => $offline ? $this->recoveryBootBeforeSilence($device) : null,
            'protection' => ProtectionPresenter::state($state, $effective),
            'groups' => $groups,
            'events' => $events,
            'commands' => $commands,
            'maintenance_executions' => $executions,
            // DMS Native Protection (experimental): pre-flight result, install progress and outcome, what may be done next.
            'native' => NativeInstallFacts::forDevice($device, $state),
        ];
    }

    /**
     * @param  array<string,mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters, string $expression, \Carbon\CarbonInterface $cutoff): void
    {
        if (! empty($filters['status'])) {
            $statuses = array_values(array_intersect(
                is_array($filters['status']) ? $filters['status'] : explode(',', (string) $filters['status']),
                ProtectionStatus::DISPLAY_STATUSES
            ));
            if ($statuses !== []) {
                $query->whereRaw('('.$expression.') IN ('.implode(',', array_fill(0, count($statuses), '?')).')', [$cutoff, ...$statuses]);
            }
        }

        if (! empty($filters['group_id'])) {
            $groupId = (string) $filters['group_id'];
            $query->whereIn('devices.id', fn ($q) => $q->from('device_group_memberships')->select('device_id')->where('device_group_id', $groupId));
        }

        if (isset($filters['search']) && trim((string) $filters['search']) !== '') {
            $term = trim((string) $filters['search']);
            // Portable case-insensitive contains-search (see Like).
            $like = Like::contains($term);
            $query->where(function ($q) use ($like, $term): void {
                $q->whereRaw("LOWER(devices.hostname) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(devices.serial_number) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(devices.os_name) LIKE ? ESCAPE '!'", [$like])
                    ->orWhere('devices.id', $term);
            });
        }

        if (! empty($filters['provider'])) {
            $provider = (string) $filters['provider'];
            if ($provider === 'none') {
                $query->whereNull('dps.active_provider');
            } elseif (in_array($provider, self::PROVIDERS, true)) {
                $query->where('dps.active_provider', $provider);
            }
        }

        if (! empty($filters['engine_version'])) {
            $query->where('dps.engine_version', (string) $filters['engine_version']);
        }
        foreach (['engine_installed' => 'dps.engine_installed', 'capable' => 'dps.protection_capable', 'restart_required' => 'dps.restart_required'] as $filter => $column) {
            if (array_key_exists($filter, $filters) && $filters[$filter] !== null && $filters[$filter] !== '') {
                $query->where($column, filter_var($filters[$filter], FILTER_VALIDATE_BOOLEAN));
            }
        }
        if (array_key_exists('has_recovery_key', $filters) && $filters['has_recovery_key'] !== null && $filters['has_recovery_key'] !== '') {
            filter_var($filters['has_recovery_key'], FILTER_VALIDATE_BOOLEAN)
                ? $query->whereNotNull('dps.recovery_key_id')
                : $query->whereNull('dps.recovery_key_id');
        }
        if (! empty($filters['overlay_status'])) {
            $query->where('dps.overlay_status', (string) $filters['overlay_status']);
        }
        if (! empty($filters['requested_mode'])) {
            $query->where('dps.requested_mode', (string) $filters['requested_mode']);
        }
    }
}
