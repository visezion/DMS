<?php

namespace App\Services\Protection\Queries;

use App\Models\DeviceProtectionState;
use App\Models\MaintenanceExecution;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEvent;
use App\Services\Protection\ProtectionTime;

/**
 * Aggregates for the Reports and Analytics page. All ranges are inclusive [from, to] in the
 * application timezone; defaults to the last 30 days.
 */
class ProtectionReportQuery
{
    public function __construct(
        private readonly ProtectionDeviceQuery $devices,
        private readonly ProtectionEventQuery $events,
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function summary(?string $from = null, ?string $to = null): array
    {
        [$start, $end] = $this->range($from, $to);

        return [
            'range' => ['from' => ProtectionTime::iso($start), 'to' => ProtectionTime::iso($end)],
            'status_distribution' => $this->devices->statusCounts(),
            'maintenance_outcomes' => $this->maintenanceOutcomes($from, $to),
            'command_outcomes' => $this->commandOutcomes($from, $to),
            'event_trend' => $this->events->dailyTrend(max(1, min(365, (int) $start->startOfDay()->diffInDays($end->startOfDay()) + 1)), $end),
            'native_driver' => app(ProtectionOverviewQuery::class)->nativeFleet(),
            'provider_fleet' => app(ProtectionOverviewQuery::class)->providerFleet(),
            'top_overlay_usage' => $this->topOverlayUsage(10),
            'devices_needing_attention' => $this->devicesNeedingAttention(),
        ];
    }

    /**
     * Maintenance executions by final status, with a success rate over finished runs.
     *
     * @return array<string,mixed>
     */
    public function maintenanceOutcomes(?string $from = null, ?string $to = null): array
    {
        [$start, $end] = $this->range($from, $to);
        $counts = MaintenanceExecution::query()
            ->whereBetween('window_start', [$start, $end])
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($v) => (int) $v)
            ->all();

        $finished = ($counts['completed'] ?? 0) + ($counts['failed'] ?? 0) + ($counts['timed_out'] ?? 0) + ($counts['cancelled'] ?? 0);

        return [
            'by_status' => $counts,
            'total' => array_sum($counts),
            'success_rate_percent' => $finished > 0 ? round(($counts['completed'] ?? 0) / $finished * 100, 1) : null,
        ];
    }

    /**
     * Commands by action and final status.
     *
     * @return array<string,mixed>
     */
    public function commandOutcomes(?string $from = null, ?string $to = null): array
    {
        [$start, $end] = $this->range($from, $to);
        $rows = ProtectionCommand::query()
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw('action, status, count(*) as total')
            ->groupBy('action', 'status')
            ->get();

        $byAction = [];
        foreach ($rows as $row) {
            $byAction[$row->action][$row->status] = (int) $row->total;
        }

        $succeeded = (int) $rows->where('status', ProtectionCommand::STATUS_SUCCEEDED)->sum('total');
        $failed = (int) $rows->where('status', ProtectionCommand::STATUS_FAILED)->sum('total');

        $topErrors = ProtectionCommand::query()
            ->whereBetween('created_at', [$start, $end])
            ->where('status', ProtectionCommand::STATUS_FAILED)
            ->whereNotNull('error_code')
            ->selectRaw('error_code, count(*) as total')
            ->groupBy('error_code')
            ->orderByDesc('total')
            ->limit(5)
            ->get()
            ->map(fn ($r) => ['error_code' => $r->error_code, 'count' => (int) $r->total])
            ->all();

        return [
            'by_action' => $byAction,
            'total' => (int) $rows->sum('total'),
            'success_rate_percent' => $succeeded + $failed > 0 ? round($succeeded / ($succeeded + $failed) * 100, 1) : null,
            'top_errors' => $topErrors,
        ];
    }

    /**
     * Devices with the fullest overlay (fills up first, needs a restart soonest).
     *
     * @return list<array<string,mixed>>
     */
    public function topOverlayUsage(int $limit = 10): array
    {
        return DeviceProtectionState::query()
            ->whereNotNull('overlay_max_mb')
            ->where('overlay_max_mb', '>', 0)
            ->whereNotNull('overlay_used_mb')
            ->orderByRaw('overlay_used_mb / overlay_max_mb DESC')
            ->limit(max(1, min(100, $limit)))
            ->get(['device_id', 'overlay_used_mb', 'overlay_max_mb', 'overlay_status'])
            ->map(function (DeviceProtectionState $s) {
                $hostname = \App\Models\Device::query()->whereKey($s->device_id)->value('hostname');

                return [
                    'device_id' => $s->device_id,
                    'hostname' => $hostname,
                    'used_mb' => $s->overlay_used_mb,
                    'max_mb' => $s->overlay_max_mb,
                    'used_percent' => round($s->overlay_used_mb / $s->overlay_max_mb * 100, 1),
                    'status' => $s->overlay_status,
                ];
            })
            ->all();
    }

    /**
     * Devices in a state an administrator should look at: error, pending restart, critical overlay,
     * not reporting for more than a day.
     *
     * @return array<string,int>
     */
    public function devicesNeedingAttention(): array
    {
        $staleBefore = ProtectionTime::now()->subDay();

        return [
            'error' => DeviceProtectionState::query()->where('display_status', 'error')->count(),
            'pending_restart' => DeviceProtectionState::query()->where('restart_required', true)->count(),
            'overlay_critical_or_exhausted' => DeviceProtectionState::query()->whereIn('overlay_status', ['critical', 'exhausted'])->count(),
            'not_reporting_24h' => DeviceProtectionState::query()->whereNotNull('reported_at')->where('reported_at', '<', $staleBefore)->count(),
            'critical_events_24h' => ProtectionEvent::query()->where('severity', 'critical')->where('occurred_at', '>=', $staleBefore)->count(),
        ];
    }

    /**
     * @return array{0:\Carbon\CarbonImmutable,1:\Carbon\CarbonImmutable}
     */
    private function range(?string $from, ?string $to): array
    {
        $end = ($to !== null ? ProtectionTime::parse($to) : null) ?? ProtectionTime::now();
        $start = ($from !== null ? ProtectionTime::parse($from) : null) ?? $end->subDays(29)->startOfDay();
        if ($start->gt($end)) {
            [$start, $end] = [$end, $start];
        }

        return [$start, $end];
    }
}
