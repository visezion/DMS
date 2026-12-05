<?php

namespace App\Services\Protection\Queries;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DeviceProtectionState;
use App\Models\MaintenanceSchedule;
use App\Models\ProtectionEngineRelease;
use App\Models\ProtectionEvent;
use App\Services\Protection\NativeDriverFacts;
use App\Services\Protection\ProtectionPresenter;
use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\VhdxProviderFacts;
use App\Support\Protection\ProtectionProviders;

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
            'native_driver' => $this->nativeFleet(),
            'provider_fleet' => $this->providerFleet(),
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

        $native = $this->nativeFleet();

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
            'native_devices' => $native['native_devices'],
            'native_failed_devices' => $native['failed_devices'],
            'engine_installed' => (int) ($stateCounts->engine_installed_count ?? 0),
            'reported' => (int) ($stateCounts->reported_count ?? 0),
            'by_status' => $byStatus,
        ];
    }

    /**
     * How the fleet uses the native kernel driver (Phase 5) versus UWF: devices whose active provider is each one, how many
     * of those are confirmed protected right now (effective display status, so offline never counts), the driver versions
     * devices report, and the devices with a failed volume or a driver that cannot load (test signing off while required).
     *
     * @return array<string,mixed>
     */
    public function nativeFleet(): array
    {
        $native = $this->devices->statusCounts(['provider' => 'native']);
        $uwf = $this->devices->statusCounts(['provider' => 'uwf']);

        $versions = [];
        $failed = 0;
        $testSigningOff = 0;
        $exhausted = 0;
        $systemProtected = 0;
        $notReady = 0;
        $layoutMoved = 0;
        $stateSpaceDown = 0;
        DeviceProtectionState::query()
            ->whereNotNull('providers')
            ->get(['device_id', 'active_provider', 'providers', 'volumes', 'overlay', 'desired_config', 'errors'])
            ->each(function (DeviceProtectionState $state) use (&$versions, &$failed, &$testSigningOff, &$exhausted, &$systemProtected, &$notReady, &$layoutMoved, &$stateSpaceDown): void {
                $facts = NativeDriverFacts::summarize($state->active_provider, $state->providers, $state->volumes, $state->overlay, $state->desired_config);
                if (! $facts['present']) {
                    return;
                }
                if ($facts['driver_version'] !== null) {
                    $versions[$facts['driver_version']] = ($versions[$facts['driver_version']] ?? 0) + 1;
                }
                $codes = array_column($facts['warnings'], 'code');
                $failed += in_array('protection_failed', $codes, true) ? 1 : 0;
                $testSigningOff += in_array('test_signing_off', $codes, true) ? 1 : 0;
                $exhausted += array_intersect(['overlay_exhausted', 'overlay_critical'], $codes) !== [] && $facts['active'] ? 1 : 0;
                // Phase 6: the system volume, readiness and the two critical report-only errors.
                $systemProtected += $facts['active'] && $facts['system_volume_protected'] ? 1 : 0;
                $notReady += $facts['system_volume_not_ready'] ? 1 : 0;
                $reported = array_column((array) $state->errors, 'code');
                $layoutMoved += in_array('layout_moved', $reported, true) ? 1 : 0;
                $stateSpaceDown += in_array('state_space_unavailable', $reported, true) ? 1 : 0;
            });

        uksort($versions, fn (string $a, string $b) => version_compare($b, $a));

        return [
            'native_devices' => array_sum($native),
            'native_protected' => (int) ($native['protected'] ?? 0),
            'uwf_devices' => array_sum($uwf),
            'uwf_protected' => (int) ($uwf['protected'] ?? 0),
            'driver_versions' => collect($versions)->map(fn (int $count, string $version) => ['version' => $version, 'count' => $count])->values()->all(),
            'failed_devices' => $failed,
            'test_signing_off_devices' => $testSigningOff,
            'overlay_problem_devices' => $exhausted,
            'system_protected_devices' => $systemProtected,
            'system_not_ready_devices' => $notReady,
            'layout_moved_devices' => $layoutMoved,
            'state_space_unavailable_devices' => $stateSpaceDown,
        ];
    }

    /**
     * Devices per protection provider (every provider of the catalog plus "no provider"), each with how many are confirmed protected
     * right now (effective display status, so offline never counts), and the DMS Native Protection (`vhdx`, experimental) counters:
     * devices actually booted from the DMS virtual disk, devices low on host free space and devices with a tamper alert
     * (boot configuration or baseline integrity). Counters come from each device's last report.
     *
     * @return array<string,mixed>
     */
    public function providerFleet(): array
    {
        $providers = [];
        foreach (array_merge(ProtectionProviders::ids(), [ProtectionProviders::NONE]) as $id) {
            $counts = $this->devices->statusCounts(['provider' => $id]);
            $providers[] = [
                'id' => $id,
                'label' => ProtectionProviders::label($id),
                'stability' => ProtectionProviders::stability($id),
                'stability_tone' => ProtectionProviders::stabilityTone($id),
                'devices' => array_sum($counts),
                'protected' => (int) ($counts['protected'] ?? 0),
            ];
        }

        $nativeBoot = $lowSpace = $criticalSpace = $tamper = $notActive = $rotationFailed = 0;
        DeviceProtectionState::query()
            ->where(fn ($q) => $q->where('active_provider', ProtectionProviders::VHDX)->orWhereNotNull('boot'))
            ->get(['device_id', 'active_provider', 'providers', 'boot', 'errors', 'desired_config'])
            ->each(function (DeviceProtectionState $state) use (&$nativeBoot, &$lowSpace, &$criticalSpace, &$tamper, &$notActive, &$rotationFailed): void {
                $facts = VhdxProviderFacts::summarize($state->active_provider, $state->providers, $state->boot, $state->errors, $state->desired_config);
                $codes = array_column($facts['warnings'], 'code');
                $nativeBoot += $facts['native_boot'] === true || ($facts['has_boot'] && in_array($facts['booted_from'], ['child_a', 'child_b', 'base'], true)) ? 1 : 0;
                $lowSpace += $facts['low_host_space'] ? 1 : 0;
                $criticalSpace += $facts['host_status'] === 'critical' ? 1 : 0;
                $tamper += $facts['has_tamper_alert'] ? 1 : 0;
                $notActive += in_array('native_boot_not_active', $codes, true) ? 1 : 0;
                $rotationFailed += in_array('child_rotation_failed', $codes, true) || in_array('next_child_not_ready', $codes, true) ? 1 : 0;
            });

        return [
            'providers' => $providers,
            'vhdx' => [
                'native_boot_devices' => $nativeBoot,
                'low_host_space_devices' => $lowSpace,
                'critical_host_space_devices' => $criticalSpace,
                'tamper_alert_devices' => $tamper,
                'not_active_devices' => $notActive,
                'rotation_problem_devices' => $rotationFailed,
            ],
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
