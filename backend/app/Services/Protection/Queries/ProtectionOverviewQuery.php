<?php

namespace App\Services\Protection\Queries;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DeviceProtectionState;
use App\Models\MaintenanceSchedule;
use App\Models\ProtectionEngineRelease;
use App\Models\ProtectionEvent;
use App\Services\Protection\ProtectionPresenter;
use App\Services\Protection\ProtectionStatus;

/**
 * Data behind the Protection Overview page: fleet metrics, engine version distribution, upcoming
 * maintenance and the recent event feed.
 */
class ProtectionOverviewQuery
{
    public function __construct(private readonly ProtectionDeviceQuery $devices)
    {
    }

    /**
     * @return array<string,mixed>
     */
    public function overview(int $recentEvents = 15, int $upcomingSchedules = 5): array
    {
        return [
            'metrics' => $this->metrics(),
            'engine_versions' => $this->engineVersionDistribution(),
            'upcoming_schedules' => $this->upcomingSchedules($upcomingSchedules),
            'recent_events' => $this->recentEvents($recentEvents),
            'generated_at' => \App\Services\Protection\ProtectionTime::iso(\App\Services\Protection\ProtectionTime::now()),
        ];
    }

    /**
     * Counts of devices. Status counts use the effective display status (offline computed from
     * devices.last_seen_at), so every enrolled device is counted in exactly one status.
     *
     * @return array<string,mixed>
     */
    public function metrics(): array
    {
        $byStatus = $this->devices->statusCounts();

        $stateCounts = DeviceProtectionState::query()
            ->selectRaw('count(*) as reported_count')
            ->selectRaw('sum(case when protection_capable = ? then 1 else 0 end) as capable_count', [true])
            ->selectRaw('sum(case when engine_installed = ? then 1 else 0 end) as engine_installed_count', [true])
            ->whereNotNull('reported_at')
            ->first();

        $overlayWarnings = DeviceProtectionState::query()
            ->whereIn('overlay_status', ProtectionStatus::OVERLAY_WARNING_STATUSES)
            ->count();

        return [
            'total_enrolled' => array_sum($byStatus),
            'protection_capable' => (int) ($stateCounts->capable_count ?? 0),
            'protected' => $byStatus['protected'],
            'unprotected' => $byStatus['unprotected'],
            'maintenance' => $byStatus['maintenance'],
            'offline' => $byStatus['offline'],
            'unsupported' => $byStatus['unsupported'],
            'pending_restart' => $byStatus['pending_restart'],
            'error' => $byStatus['error'],
            'unknown' => $byStatus['unknown'],
            'overlay_warnings' => $overlayWarnings,
            'engine_installed' => (int) ($stateCounts->engine_installed_count ?? 0),
            'reported' => (int) ($stateCounts->reported_count ?? 0),
            'by_status' => $byStatus,
        ];
    }

    /**
     * Installed engine versions across the fleet, newest first, plus devices without an engine and how
     * many installed devices differ from the active release.
     *
     * @return array<string,mixed>
     */
    public function engineVersionDistribution(): array
    {
        $rows = DeviceProtectionState::query()
            ->where('engine_installed', true)
            ->selectRaw('engine_version, count(*) as total')
            ->groupBy('engine_version')
            ->get();

        $versions = $rows
            ->map(fn ($row) => ['version' => $row->engine_version ?? 'unknown', 'count' => (int) $row->total])
            ->sort(fn (array $a, array $b) => version_compare($b['version'] === 'unknown' ? '0' : $b['version'], $a['version'] === 'unknown' ? '0' : $a['version']))
            ->values()
            ->all();

        $notInstalled = DeviceProtectionState::query()->where('engine_installed', false)->count();
        $neverReported = max(0, Device::query()->count() - DeviceProtectionState::query()->whereNotNull('reported_at')->count());
        $active = ProtectionEngineRelease::query()->where('status', ProtectionEngineRelease::STATUS_ACTIVE)->orderByDesc('activated_at')->first();
        $outdated = $active === null ? 0 : (int) DeviceProtectionState::query()
            ->where('engine_installed', true)
            ->where(fn ($q) => $q->whereNull('engine_version')->orWhere('engine_version', '!=', $active->version))
            ->count();

        return [
            'versions' => $versions,
            'not_installed' => $notInstalled,
            'never_reported' => $neverReported,
            'active_release' => $active !== null ? ['id' => $active->id, 'version' => $active->version, 'channel' => $active->channel] : null,
            'outdated' => $outdated,
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function upcomingSchedules(int $limit = 5): array
    {
        $schedules = MaintenanceSchedule::query()
            ->where('enabled', true)
            ->whereNotNull('next_run_at')
            ->orderBy('next_run_at')
            ->limit(max(1, min(50, $limit)))
            ->get();

        $groupNames = DeviceGroup::query()->whereIn('id', $schedules->where('target_type', 'group')->pluck('target_id')->filter()->all())->pluck('name', 'id');
        $deviceNames = Device::query()->whereIn('id', $schedules->where('target_type', 'device')->pluck('target_id')->filter()->all())->pluck('hostname', 'id');

        return $schedules->map(function (MaintenanceSchedule $s) use ($groupNames, $deviceNames) {
            $name = match ($s->target_type) {
                'group' => $groupNames[$s->target_id] ?? null,
                'device' => $deviceNames[$s->target_id] ?? null,
                default => 'All devices',
            };

            return [
                'id' => $s->id,
                'name' => $s->name,
                'target' => ['type' => $s->target_type, 'id' => $s->target_id, 'name' => $name],
                'next_run_at' => \App\Services\Protection\ProtectionTime::iso($s->next_run_at),
                'timezone' => $s->timezone,
                'local_start_time' => $s->local_start_time,
                'duration_minutes' => $s->duration_minutes,
                'task_count' => count((array) $s->tasks),
            ];
        })->all();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function recentEvents(int $limit = 15): array
    {
        $events = ProtectionEvent::query()->orderByDesc('occurred_at')->orderByDesc('id')->limit(max(1, min(100, $limit)))->get();
        $hostnames = Device::query()->whereIn('id', $events->pluck('device_id')->unique()->all())->pluck('hostname', 'id');

        return $events->map(fn (ProtectionEvent $e) => ProtectionPresenter::event($e, $hostnames[$e->device_id] ?? null))->all();
    }
}
