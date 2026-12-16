<?php

namespace App\Services\Power;

use App\Models\Power\PowerSchedule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * When a schedule's wake and shutdown fall, as UTC instants. Times are local wall-clock times of the schedule's own time zone and are
 * resolved with Carbon per calendar day, so daylight saving changes move the instant, not the wall-clock time (a time that does not
 * exist on a spring-forward day becomes the first valid time after the gap).
 */
final class PowerScheduleTimes
{
    /** An action more than this many minutes late is dropped (the server was down), never run hours late. */
    public const CATCH_UP_MINUTES = 10;

    public const ACTIONS = ['wake', 'shutdown'];

    /** The due instant of $action on the local calendar day $date (Y-m-d), or null when the schedule does not act that day. */
    public static function instantOn(PowerSchedule $s, string $action, string $date): ?CarbonImmutable
    {
        $time = $action === 'wake' ? $s->wake_at : $s->shutdown_at;
        if (! is_string($time) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            return null;
        }
        $zone = self::zone($s);
        try {
            $day = CarbonImmutable::createFromFormat('Y-m-d', $date, $zone)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
        if (! in_array((int) $day->dayOfWeekIso, $s->dayList(), true) || in_array($date, $s->excludedDates(), true)) {
            return null;
        }
        [$h, $m] = array_map('intval', explode(':', $time));

        return $day->setTime($h, $m)->utc();
    }

    /**
     * Actions of an enabled schedule that are due now: instants in (now - catch-up, now], not before the schedule was armed.
     *
     * @return list<array{action:string,at:CarbonImmutable}>
     */
    public static function due(PowerSchedule $s, CarbonInterface $now): array
    {
        $now = CarbonImmutable::instance($now)->utc();
        $zone = self::zone($s);
        $dates = [$now->setTimezone($zone)->toDateString(), $now->setTimezone($zone)->subDay()->toDateString()];
        $armed = $s->armed_at ? CarbonImmutable::instance($s->armed_at)->utc() : null;
        $out = [];
        foreach (self::ACTIONS as $action) {
            foreach ($dates as $date) {
                $at = self::instantOn($s, $action, $date);
                if ($at === null || $at->gt($now) || $at->lt($now->subMinutes(self::CATCH_UP_MINUTES))) {
                    continue;
                }
                if ($armed !== null && $at->lt($armed)) {
                    continue;
                }
                $out[] = ['action' => $action, 'at' => $at];
            }
        }

        return $out;
    }

    /** The next instant after $after at which $action happens, within the next 14 days, or null. */
    public static function next(PowerSchedule $s, string $action, CarbonInterface $after): ?CarbonImmutable
    {
        $after = CarbonImmutable::instance($after)->utc();
        $zone = self::zone($s);
        $start = $after->setTimezone($zone)->startOfDay();
        for ($i = 0; $i <= 14; $i++) {
            $at = self::instantOn($s, $action, $start->addDays($i)->toDateString());
            if ($at !== null && $at->gt($after)) {
                return $at;
            }
        }

        return null;
    }

    public static function zone(PowerSchedule $s): string
    {
        $tz = (string) $s->timezone;

        return in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : 'UTC';
    }
}
