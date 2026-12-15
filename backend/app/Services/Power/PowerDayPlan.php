<?php

declare(strict_types=1);

namespace App\Services\Power;

use App\Models\Power\PowerSchedule;
use Carbon\CarbonImmutable;

/**
 * What a power schedule does on one calendar day, for the day timeline of the Power schedules page: the minute of the wake-up and
 * the shutdown on that day and the stretches in which the schedule keeps its PCs on. Minutes count from midnight in the display
 * time zone (the organization's), so schedules in other time zones still line up on one ruler.
 */
final class PowerDayPlan
{
    public const DAY_MINUTES = 1440;

    /**
     * @return array{acts_today:bool,wake:?int,shutdown:?int,segments:list<array{0:int,1:int}>,on_at_start:bool}
     */
    public static function forDay(PowerSchedule $s, CarbonImmutable $now, string $displayZone): array
    {
        $dayStart = $now->setTimezone($displayZone)->startOfDay();
        $dayEnd = $dayStart->addDay();

        // Every wake-up and shutdown from a week before until the end of the day, in order.
        $events = [];
        $zone = PowerScheduleTimes::zone($s);
        $from = $dayStart->setTimezone($zone)->subDays(8)->startOfDay();
        for ($i = 0; $i <= 9; $i++) {
            $date = $from->addDays($i)->toDateString();
            foreach (PowerScheduleTimes::ACTIONS as $action) {
                $at = PowerScheduleTimes::instantOn($s, $action, $date);
                if ($at !== null && $at->lt($dayEnd)) {
                    $events[] = ['action' => $action, 'at' => $at];
                }
            }
        }
        usort($events, fn ($a, $b) => $a['at'] <=> $b['at']);

        // Before any shutdown the PCs are simply on (the schedule never turned them off).
        $on = true;
        $today = [];
        foreach ($events as $e) {
            if ($e['at']->lt($dayStart)) {
                $on = $e['action'] === 'wake';
            } else {
                $today[] = $e;
            }
        }
        $onAtStart = $on;

        $minute = fn (CarbonImmutable $at): int => max(0, min(self::DAY_MINUTES, (int) floor($dayStart->diffInSeconds($at, false) / 60)));
        $segments = [];
        $openedAt = $on ? 0 : null;
        $wake = null;
        $shutdown = null;
        foreach ($today as $e) {
            $m = $minute($e['at']);
            if ($e['action'] === 'wake') {
                $wake ??= $m;
                $openedAt ??= $m;
            } else {
                $shutdown ??= $m;
                if ($openedAt !== null && $m > $openedAt) {
                    $segments[] = [$openedAt, $m];
                }
                $openedAt = null;
            }
        }
        if ($openedAt !== null && $openedAt < self::DAY_MINUTES) {
            $segments[] = [$openedAt, self::DAY_MINUTES];
        }

        return ['acts_today' => $today !== [], 'wake' => $wake, 'shutdown' => $shutdown, 'segments' => $segments, 'on_at_start' => $onAtStart];
    }

    /** Minutes since midnight of $now in the display time zone. */
    public static function nowMinute(CarbonImmutable $now, string $displayZone): int
    {
        $local = $now->setTimezone($displayZone);

        return $local->hour * 60 + $local->minute;
    }

    /** A share of the day as a CSS percentage with two decimals, for left/width of the timeline bars. */
    public static function percent(int $minute): string
    {
        return number_format(max(0, min(self::DAY_MINUTES, $minute)) / self::DAY_MINUTES * 100, 2, '.', '');
    }

    /** @return array{hours:int,minutes:int} the time left until $at, rounded down to whole minutes (never negative) */
    public static function timeLeft(CarbonImmutable $now, CarbonImmutable $at): array
    {
        $minutes = max(0, (int) floor($now->diffInSeconds($at, false) / 60));

        return ['hours' => intdiv($minutes, 60), 'minutes' => $minutes % 60];
    }
}
