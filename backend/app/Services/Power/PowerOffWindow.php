<?php

namespace App\Services\Power;

use App\Models\Power\PowerSchedule;
use App\Models\Power\PowerScheduleRun;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Is a PC switched off on purpose right now? True while an enabled power schedule that covers it has told it to shut down
 * (the command was sent or confirmed) and its next wake has not come yet.
 */
final class PowerOffWindow
{
    public function __construct(private readonly PowerTargets $targets)
    {
    }

    /** The schedule whose off-window the PC is in, or null. */
    public function scheduleFor(string $deviceId, ?CarbonInterface $now = null): ?PowerSchedule
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();
        foreach (PowerSchedule::query()->where('enabled', true)->whereNotNull('wake_at')->get() as $schedule) {
            $wake = PowerScheduleTimes::next($schedule, 'wake', $now);
            if ($wake === null || ! in_array($deviceId, $this->targets->deviceIds($schedule), true)) {
                continue;
            }
            $runs = PowerScheduleRun::query()->where('schedule_id', $schedule->id)->where('action', 'shutdown')
                ->where('scheduled_for', '<=', $now)->where('scheduled_for', '>=', $now->subHours(PowerEnergyEstimator::CAP_HOURS))
                ->orderByDesc('scheduled_for')->limit(3)->get();
            foreach ($runs as $run) {
                $e = $run->entries()[$deviceId] ?? null;
                if ($e !== null && in_array($e['outcome'] ?? '', [PowerScheduleRunner::SENT, PowerScheduleRunner::CONFIRMED], true) && empty($e['back_online_at'])) {
                    return $schedule;
                }
            }
        }

        return null;
    }
}
