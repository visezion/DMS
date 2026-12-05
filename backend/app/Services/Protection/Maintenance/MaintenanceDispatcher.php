<?php

namespace App\Services\Protection\Maintenance;

use App\Exceptions\ProtectionException;
use App\Models\ControlPlaneSetting;
use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\MaintenanceExecution;
use App\Models\MaintenanceSchedule;
use App\Models\ProtectionCommand;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionCommandService;
use App\Services\Protection\ProtectionEventRecorder;
use App\Services\Protection\ProtectionSettings;
use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\ProtectionTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The scheduler tick behind `dms:protection:dispatch-maintenance` (run every minute).
 *
 *  1. Opens due windows: for every enabled schedule whose next_run_at has arrived it creates one execution per
 *     target device (status scheduled, or skipped with a reason: blackout, no engine, unsupported) and advances
 *     next_run_at / last_run_at. A window whose end already passed (scheduler was down) is recorded as missed and
 *     skipped, never run late.
 *  2. Dispatches scheduled executions in waves: at most `max_concurrency` devices of one run (and the global
 *     maximum) are in flight at once; later devices start as slots free up, until the window ends. Each dispatch is
 *     a normal `maintenance` protection command (so the usual job path, audit and result handling apply) whose job
 *     expires at the window end and whose duration is the time left in the window.
 *  3. Ends windows: still-scheduled executions are skipped; running ones that never reported get timed out after a grace period.
 *  4. Expires protection commands that were never picked up.
 */
class MaintenanceDispatcher
{
    /** A job needs this long to be worth starting (validator minimum) plus a delivery margin. */
    public const MIN_DURATION_MINUTES = 15;
    public const DELIVERY_MARGIN_MINUTES = 2;
    public const RUNNING_GRACE_MINUTES = 30;
    public const MAX_CATCH_UP_OCCURRENCES = 20;
    public const MAX_SCHEDULES_PER_TICK = 200;

    public function __construct(
        private readonly MaintenanceRecurrenceCalculator $calculator,
        private readonly BlackoutService $blackouts,
        private readonly ProtectionCommandService $commands,
        private readonly ProtectionSettings $settings,
        private readonly ProtectionEventRecorder $events,
    ) {
    }

    /**
     * @return array<string,int>
     */
    public function run(?CarbonInterface $now = null, bool $housekeeping = true): array
    {
        $now = CarbonImmutable::instance($now ?? ProtectionTime::now())->utc();
        $stats = ['windows_opened' => 0, 'windows_missed' => 0, 'skipped' => 0, 'dispatched' => 0, 'failed' => 0, 'windows_ended' => 0, 'timed_out' => 0, 'commands_expired' => 0];

        $this->openDueWindows($now, $stats);
        if (! $this->killSwitchOn()) {
            $this->dispatchScheduled($now, $stats);
        }
        $this->endWindows($now, $stats);
        if ($housekeeping) {
            $stats['commands_expired'] = $this->commands->expireStale();
        }

        return $stats;
    }

    // ------------------------------------------------------------------------------------------------
    // 1. Open windows
    // ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string,int>  $stats
     */
    private function openDueWindows(CarbonImmutable $now, array &$stats): void
    {
        $due = MaintenanceSchedule::query()
            ->withoutGlobalScopes()
            ->where('enabled', true)
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', ProtectionTime::toApp($now))
            ->orderBy('next_run_at')
            ->limit(self::MAX_SCHEDULES_PER_TICK)
            ->get();

        foreach ($due as $schedule) {
            // Catch up on several missed occurrences in one tick, bounded.
            for ($i = 0; $i < self::MAX_CATCH_UP_OCCURRENCES; $i++) {
                if ($schedule->next_run_at === null || CarbonImmutable::instance($schedule->next_run_at)->gt($now)) {
                    break;
                }
                DB::transaction(function () use ($schedule, $now, &$stats): void {
                    $this->openWindow($schedule, $now, $stats);
                });
            }
        }
    }

    /**
     * @param  array<string,int>  $stats
     */
    private function openWindow(MaintenanceSchedule $schedule, CarbonImmutable $now, array &$stats): void
    {
        $rule = RecurrenceRule::fromSchedule($schedule);
        $start = CarbonImmutable::instance($schedule->next_run_at)->utc();
        [, $end] = $this->calculator->window($rule, $start);

        $devices = $this->targetDevices($schedule);
        $missed = $now->gte($end);

        $states = DeviceProtectionState::query()->withoutGlobalScopes()->whereIn('device_id', $devices->pluck('id')->all())->get()->keyBy('device_id');
        $groupIds = $this->groupIdsByDevice($devices->pluck('id')->all());
        $blackouts = $missed ? collect() : $this->blackouts->overlapping($start, $end);

        foreach ($devices as $device) {
            [$status, $outcome, $details] = match (true) {
                $missed => [MaintenanceExecution::STATUS_SKIPPED, 'window_missed', ['reason' => 'The maintenance window had already ended when the scheduler reached it.']],
                default => $this->eligibility($device, $states->get($device->id), $start, $end, $groupIds[$device->id] ?? [], $blackouts),
            };

            $execution = MaintenanceExecution::query()->create([
                'id' => (string) Str::orderedUuid(),
                'tenant_id' => $schedule->tenant_id ?? $device->tenant_id,
                'schedule_id' => $schedule->id,
                'device_id' => $device->id,
                'maintenance_id' => (string) Str::orderedUuid(),
                'window_start' => ProtectionTime::toApp($start),
                'window_end' => ProtectionTime::toApp($end),
                'status' => $status,
                'outcome' => $outcome,
                'finished_at' => $status === MaintenanceExecution::STATUS_SKIPPED ? ProtectionTime::now() : null,
                'details' => ['schedule_name' => $schedule->name] + $details,
            ]);

            if ($status === MaintenanceExecution::STATUS_SKIPPED) {
                $this->recordSkip($device, $schedule, $execution, $outcome, $details);
                $stats[$missed ? 'windows_missed' : 'skipped']++;
            }
        }

        $next = $rule->type === 'once' ? null : $this->calculator->nextAfter($rule, $start);
        $schedule->forceFill([
            'last_run_at' => ProtectionTime::toApp($start),
            'last_run_status' => $missed ? 'missed' : ($devices->isEmpty() ? 'no_targets' : 'scheduled'),
            'next_run_at' => $next !== null ? ProtectionTime::toApp($next) : null,
        ])->save();

        if (! $missed) {
            $stats['windows_opened']++;
        }
    }

    /**
     * @param  Collection<int,\App\Models\ProtectionBlackoutPeriod>  $blackouts
     * @param  list<string>  $groupIds
     * @return array{0:string,1:?string,2:array<string,mixed>}
     */
    private function eligibility(Device $device, ?DeviceProtectionState $state, CarbonImmutable $start, CarbonImmutable $end, array $groupIds, Collection $blackouts): array
    {
        if ($state === null || $state->reported_at === null) {
            return [MaintenanceExecution::STATUS_SKIPPED, 'no_protection_report', ['reason' => 'The device has never reported its protection state.']];
        }
        if ($state->engine_installed !== true) {
            return [MaintenanceExecution::STATUS_SKIPPED, 'engine_not_installed', ['reason' => 'The protection engine is not installed on this device.']];
        }
        if ($state->effective_state === 'unsupported') {
            return [MaintenanceExecution::STATUS_SKIPPED, 'unsupported', ['reason' => 'Protection is not supported on this device.']];
        }

        $blocking = $this->blackouts->firstBlocking($start, $end, $device->id, $groupIds, $blackouts);
        if ($blocking !== null) {
            return [MaintenanceExecution::STATUS_SKIPPED, 'blackout', [
                'reason' => 'The window overlaps a blackout period.',
                'blackout_id' => $blocking->id,
                'blackout_name' => $blocking->name,
            ]];
        }

        return [MaintenanceExecution::STATUS_SCHEDULED, null, []];
    }

    // ------------------------------------------------------------------------------------------------
    // 2. Dispatch waves
    // ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string,int>  $stats
     */
    private function dispatchScheduled(CarbonImmutable $now, array &$stats): void
    {
        $nowApp = ProtectionTime::toApp($now);
        $pending = MaintenanceExecution::query()
            ->withoutGlobalScopes()
            ->where('status', MaintenanceExecution::STATUS_SCHEDULED)
            ->where('window_start', '<=', $nowApp)
            ->where('window_end', '>', $nowApp)
            ->orderBy('window_start')
            ->orderBy('created_at')
            ->get();
        if ($pending->isEmpty()) {
            return;
        }

        $globalActive = MaintenanceExecution::query()->withoutGlobalScopes()->whereIn('status', MaintenanceExecution::ACTIVE_STATUSES)->count();
        $globalMax = $this->settings->maxMaintenanceConcurrency();

        foreach ($pending->groupBy(fn (MaintenanceExecution $e) => $e->schedule_id.'|'.$e->window_start->toIso8601String()) as $group) {
            $first = $group->first();
            $schedule = MaintenanceSchedule::query()->withoutGlobalScopes()->find($first->schedule_id);
            if ($schedule === null) {
                foreach ($group as $execution) {
                    $this->finish($execution, MaintenanceExecution::STATUS_SKIPPED, 'schedule_deleted', ['reason' => 'The schedule no longer exists.']);
                }
                continue;
            }

            $active = MaintenanceExecution::query()->withoutGlobalScopes()
                ->where('schedule_id', $schedule->id)
                ->where('window_start', $first->window_start)
                ->whereIn('status', MaintenanceExecution::ACTIVE_STATUSES)
                ->count();
            $slots = min(max(1, (int) $schedule->max_concurrency) - $active, $globalMax - $globalActive);

            foreach ($group as $execution) {
                if ($slots <= 0) {
                    break;
                }
                if ($this->dispatchExecution($schedule, $execution, $now, $stats)) {
                    $slots--;
                    $globalActive++;
                }
            }
        }
    }

    /**
     * @param  array<string,int>  $stats
     * @return bool whether a slot was used (a job was created)
     */
    private function dispatchExecution(MaintenanceSchedule $schedule, MaintenanceExecution $execution, CarbonImmutable $now, array &$stats): bool
    {
        $device = Device::query()->withoutGlobalScopes()->find($execution->device_id);
        if ($device === null) {
            $this->finish($execution, MaintenanceExecution::STATUS_SKIPPED, 'device_missing', ['reason' => 'The device no longer exists.']);
            $stats['skipped']++;

            return false;
        }

        $end = CarbonImmutable::instance($execution->window_end)->utc();
        $remainingSeconds = $end->getTimestamp() - $now->getTimestamp();
        $durationMinutes = intdiv($remainingSeconds, 60) - self::DELIVERY_MARGIN_MINUTES;
        if ($durationMinutes < self::MIN_DURATION_MINUTES) {
            $this->finish($execution, MaintenanceExecution::STATUS_SKIPPED, 'window_too_short', ['reason' => 'Too little time was left in the window to start maintenance on this device.'], $device, $schedule);
            $stats['skipped']++;

            return false;
        }

        // A blackout that started after the window opened still blocks the run.
        $groupIds = $this->groupIdsByDevice([$device->id])[$device->id] ?? [];
        $blocking = $this->blackouts->firstBlocking($now, $end, $device->id, $groupIds);
        if ($blocking !== null) {
            $this->finish($execution, MaintenanceExecution::STATUS_SKIPPED, 'blackout', ['reason' => 'The window overlaps a blackout period.', 'blackout_id' => $blocking->id, 'blackout_name' => $blocking->name], $device, $schedule);
            $stats['skipped']++;

            return false;
        }

        // Offline devices keep their place in the queue; they start when they check in within the window.
        if (ProtectionStatus::isOffline($device->last_seen_at, $this->settings->offlineAfterMinutes(), ProtectionTime::toApp($now))) {
            return false;
        }

        // One maintenance at a time per device.
        $busy = MaintenanceExecution::query()->withoutGlobalScopes()
            ->where('device_id', $device->id)
            ->where('id', '!=', $execution->id)
            ->whereIn('status', MaintenanceExecution::ACTIVE_STATUSES)
            ->exists();
        if ($busy) {
            return false;
        }

        $params = [
            'duration_minutes' => $durationMinutes,
            'lock_users' => (bool) $schedule->lock_users,
            'require_no_users' => (bool) $schedule->require_no_users,
            'restart_delay_seconds' => (int) $schedule->restart_delay_seconds,
            'on_failure' => (string) $schedule->on_failure,
            'tasks' => (array) $schedule->tasks,
        ];
        if (is_array($schedule->notify)) {
            $params['notify'] = $schedule->notify;
        }

        try {
            $result = $this->commands->submit(new CommandSubmission(
                action: ProtectionActionCatalog::MAINTENANCE,
                params: $params,
                deviceIds: [$device->id],
                reason: 'Scheduled maintenance: '.$schedule->name,
                origin: 'system',
                requestedBy: $schedule->created_by !== null ? (int) $schedule->created_by : null,
                idempotencyKey: 'maintenance-'.$execution->id,
                // The job must not be delivered after the window has ended.
                expiresInMinutes: max(1, min(1440, intdiv($remainingSeconds + 59, 60))),
                maintenanceContext: [
                    'execution_id' => $execution->id,
                    'maintenance_id' => $execution->maintenance_id,
                    'schedule_id' => $schedule->id,
                    'window_start' => ProtectionTime::iso($execution->window_start),
                    'window_end' => ProtectionTime::iso($execution->window_end),
                ],
            ));
        } catch (ProtectionException $e) {
            $this->finish($execution, MaintenanceExecution::STATUS_FAILED, 'dispatch_rejected', ['reason' => $e->getMessage(), 'errors' => $e->errors], $device, $schedule);
            $stats['failed']++;

            return false;
        }

        $command = $result->commands[0] ?? null;
        if ($command === null) {
            $this->finish($execution, MaintenanceExecution::STATUS_SKIPPED, $result->skipped[0]['code'] ?? 'skipped', ['reason' => $result->skipped[0]['reason'] ?? 'Not dispatched.'], $device, $schedule);
            $stats['skipped']++;

            return false;
        }

        if ($command->status === ProtectionCommand::STATUS_FAILED) {
            $this->finish($execution, MaintenanceExecution::STATUS_FAILED, (string) ($command->error_code ?? 'dispatch_failed'), ['reason' => $command->result_summary['message'] ?? 'The maintenance job could not be created.', 'command_id' => $command->id], $device, $schedule);
            $stats['failed']++;

            return false;
        }

        $this->events->record($device, ProtectionEventRecorder::TYPE_MAINTENANCE_DISPATCHED, 'info', sprintf('Scheduled maintenance "%s" dispatched.', $schedule->name), [
            'schedule_id' => $schedule->id,
            'maintenance_id' => $execution->maintenance_id,
            'command_id' => $command->id,
            'duration_minutes' => $durationMinutes,
            'window_end' => ProtectionTime::iso($execution->window_end),
        ]);
        $stats['dispatched']++;

        return true;
    }

    // ------------------------------------------------------------------------------------------------
    // 3. End windows
    // ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string,int>  $stats
     */
    private function endWindows(CarbonImmutable $now, array &$stats): void
    {
        $nowApp = ProtectionTime::toApp($now);

        $ended = MaintenanceExecution::query()->withoutGlobalScopes()
            ->where('status', MaintenanceExecution::STATUS_SCHEDULED)
            ->where('window_end', '<=', $nowApp)
            ->get();
        foreach ($ended as $execution) {
            $device = Device::query()->withoutGlobalScopes()->find($execution->device_id);
            $schedule = $execution->schedule_id !== null ? MaintenanceSchedule::query()->withoutGlobalScopes()->find($execution->schedule_id) : null;
            $this->finish($execution, MaintenanceExecution::STATUS_SKIPPED, 'window_ended', ['reason' => 'The window ended before the device could be maintained (offline or concurrency limit).'], $device, $schedule);
            $stats['windows_ended']++;
        }

        // A device that never reported back (hardware failure, disk swap) must not stay "running" forever.
        $stale = MaintenanceExecution::query()->withoutGlobalScopes()
            ->where('status', MaintenanceExecution::STATUS_RUNNING)
            ->where('window_end', '<=', ProtectionTime::toApp($now->subMinutes(self::RUNNING_GRACE_MINUTES)))
            ->get();
        foreach ($stale as $execution) {
            $device = Device::query()->withoutGlobalScopes()->find($execution->device_id);
            $this->finish($execution, MaintenanceExecution::STATUS_TIMED_OUT, 'no_result', ['reason' => 'No result was reported within the grace period after the window ended.'], $device, null, 'warning');
            $stats['timed_out']++;
        }
    }

    // ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $details
     */
    private function finish(MaintenanceExecution $execution, string $status, string $outcome, array $details, ?Device $device = null, ?MaintenanceSchedule $schedule = null, string $severity = 'info'): void
    {
        $execution->forceFill([
            'status' => $status,
            'outcome' => $outcome,
            'finished_at' => ProtectionTime::now(),
            'details' => array_merge(is_array($execution->details) ? $execution->details : [], $details),
        ])->save();

        if ($device !== null && $status !== MaintenanceExecution::STATUS_COMPLETED) {
            $this->recordSkip($device, $schedule, $execution, $outcome, $details, $severity);
        }
    }

    /**
     * @param  array<string,mixed>  $details
     */
    private function recordSkip(Device $device, ?MaintenanceSchedule $schedule, MaintenanceExecution $execution, string $outcome, array $details, string $severity = 'info'): void
    {
        $missed = $outcome === 'window_missed';
        $type = match ($outcome) {
            'window_missed' => ProtectionEventRecorder::TYPE_MAINTENANCE_WINDOW_MISSED,
            'blackout' => ProtectionEventRecorder::TYPE_MAINTENANCE_BLOCKED,
            default => ProtectionEventRecorder::TYPE_MAINTENANCE_SKIPPED,
        };

        $this->events->record(
            $device,
            $type,
            $missed || in_array($outcome, ['dispatch_rejected', 'dispatch_failed', 'no_result'], true) ? 'warning' : $severity,
            sprintf('Scheduled maintenance%s %s (%s).', $schedule !== null ? ' "'.$schedule->name.'"' : '', $missed ? 'was missed' : 'was not run', str_replace('_', ' ', $outcome)),
            [
                'schedule_id' => $execution->schedule_id,
                'maintenance_id' => $execution->maintenance_id,
                'outcome' => $outcome,
                'window_start' => ProtectionTime::iso($execution->window_start),
                'window_end' => ProtectionTime::iso($execution->window_end),
            ] + array_diff_key($details, ['errors' => 1])
        );
    }

    /**
     * @return Collection<int,Device>
     */
    private function targetDevices(MaintenanceSchedule $schedule): Collection
    {
        $query = Device::query()->withoutGlobalScopes();
        if ($schedule->tenant_id !== null && ! (bool) config('dms.standalone_mode', true)) {
            $query->where('tenant_id', $schedule->tenant_id);
        }

        return match ($schedule->target_type) {
            'device' => $query->where('id', $schedule->target_id)->get(),
            'group' => $query->whereIn('id', fn ($sub) => $sub->from('device_group_memberships')->select('device_id')->where('device_group_id', $schedule->target_id))->get(),
            default => $query->get(),
        };
    }

    /**
     * @param  list<string>  $deviceIds
     * @return array<string,list<string>> device id => group ids
     */
    private function groupIdsByDevice(array $deviceIds): array
    {
        $map = [];
        foreach (array_chunk($deviceIds, 500) as $chunk) {
            foreach (DB::table('device_group_memberships')->whereIn('device_id', $chunk)->get(['device_id', 'device_group_id']) as $row) {
                $map[$row->device_id][] = $row->device_group_id;
            }
        }

        return $map;
    }

    private function killSwitchOn(): bool
    {
        $setting = ControlPlaneSetting::query()->find('jobs.kill_switch');

        return $setting !== null && is_array($setting->value) && (bool) ($setting->value['value'] ?? false);
    }
}
