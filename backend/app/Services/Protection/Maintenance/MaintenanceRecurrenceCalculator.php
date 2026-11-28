<?php

namespace App\Services\Protection\Maintenance;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Timezone-aware recurrence maths for maintenance schedules. Every returned instant is UTC.
 *
 * Wall-clock semantics (the schedule is "02:30 local time in <zone>"):
 *  - a local time that does not exist (spring-forward gap, e.g. 02:30 on the night clocks jump 02:00 -> 03:00)
 *    runs at the same offset after the gap (03:30);
 *  - a local time that occurs twice (fall-back overlap) runs once, at its first occurrence. This is resolved here
 *    explicitly because PHP picks the first occurrence for some zones (America/New_York) and the second for
 *    others (Europe/*, Australia/*);
 *  - the window length is absolute minutes, so a window crossing a transition keeps its true duration.
 *
 * Recurrence:
 *  - once     the single local date + time;
 *  - daily    every `interval` days from the start date;
 *  - weekly   the given ISO weekdays in every `interval`-th ISO week (weeks start on Monday) counted from the
 *             week of the start date;
 *  - monthly  `day_of_month` in every `interval`-th month from the start month; days that do not exist in a
 *             month (29-31) fall on that month's last day.
 * Occurrences before the start date or after the (inclusive) end date are never produced.
 */
final class MaintenanceRecurrenceCalculator
{
    private const MAX_CANDIDATES = 5000;

    /**
     * The first occurrence start strictly after $after (or at/after when $inclusive).
     */
    public function nextAfter(RecurrenceRule $rule, CarbonInterface $after, bool $inclusive = false): ?CarbonImmutable
    {
        $after = CarbonImmutable::instance($after)->utc();

        foreach ($this->localDates($rule, $after) as $date) {
            $instant = $this->instantFor($date, $rule);
            if ($inclusive ? $instant->gte($after) : $instant->gt($after)) {
                return $instant;
            }
        }

        return null;
    }

    /**
     * Occurrence starts within [$from, $to], oldest first.
     *
     * @return list<CarbonImmutable>
     */
    public function between(RecurrenceRule $rule, CarbonInterface $from, CarbonInterface $to, int $limit = 100): array
    {
        $to = CarbonImmutable::instance($to)->utc();
        $occurrences = [];
        $cursor = CarbonImmutable::instance($from)->utc();
        $inclusive = true;

        while (count($occurrences) < $limit) {
            $next = $this->nextAfter($rule, $cursor, $inclusive);
            if ($next === null || $next->gt($to)) {
                break;
            }
            $occurrences[] = $next;
            $cursor = $next;
            $inclusive = false;
        }

        return $occurrences;
    }

    /**
     * The next $count occurrence starts after $after.
     *
     * @return list<CarbonImmutable>
     */
    public function upcoming(RecurrenceRule $rule, CarbonInterface $after, int $count = 5): array
    {
        $occurrences = [];
        $cursor = CarbonImmutable::instance($after)->utc();
        for ($i = 0; $i < $count; $i++) {
            $next = $this->nextAfter($rule, $cursor);
            if ($next === null) {
                break;
            }
            $occurrences[] = $next;
            $cursor = $next;
        }

        return $occurrences;
    }

    /**
     * Window of the occurrence that starts at $start: [start, start + duration].
     *
     * @return array{0:CarbonImmutable,1:CarbonImmutable}
     */
    public function window(RecurrenceRule $rule, CarbonInterface $start): array
    {
        $start = CarbonImmutable::instance($start)->utc();

        return [$start, $start->addMinutes($rule->durationMinutes)];
    }

    /**
     * UTC instant of a local date at the rule's wall-clock time (DST rules in the class docblock).
     */
    public function instantFor(CarbonImmutable $localDate, RecurrenceRule $rule): CarbonImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $rule->localTime) + [0, 0]);
        $zone = new \DateTimeZone($rule->timezone);

        // The wall-clock reading as if it were UTC; subtracting a UTC offset turns it into a real instant.
        $wall = (new \DateTimeImmutable(sprintf('%s %02d:%02d:00', $localDate->format('Y-m-d'), $hour, $minute), new \DateTimeZone('UTC')))->getTimestamp();

        // PHP resolves ambiguous local times inconsistently between zones, so resolve explicitly: look at the
        // offsets in effect around that day and keep those that really apply at the instant they imply.
        $offsets = array_values(array_unique(array_column($zone->getTransitions($wall - 2 * 86400, $wall + 2 * 86400) ?: [], 'offset')));
        if ($offsets === []) {
            $offsets = [$zone->getOffset(new \DateTimeImmutable('@'.$wall))];
        }

        $valid = [];
        foreach ($offsets as $offset) {
            $candidate = $wall - $offset;
            if ($zone->getOffset(new \DateTimeImmutable('@'.$candidate)) === $offset) {
                $valid[] = $candidate;
            }
        }

        if ($valid !== []) {
            // One match: a normal local time. Two matches: it occurs twice (fall-back); run at the first occurrence.
            return CarbonImmutable::createFromTimestampUTC(min($valid));
        }

        // No match: the local time was skipped (spring-forward). Applying the pre-transition (smaller) offset
        // lands on the same offset after the gap, e.g. 02:30 -> 03:30.
        return CarbonImmutable::createFromTimestampUTC($wall - min($offsets));
    }

    /**
     * Local dates (midnight, schedule zone) of occurrences in increasing order, starting a little before
     * $after so that DST shifts around the boundary cannot hide an occurrence.
     *
     * @return \Generator<int,CarbonImmutable>
     */
    private function localDates(RecurrenceRule $rule, CarbonImmutable $after): \Generator
    {
        $tz = new \DateTimeZone($rule->timezone);
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $rule->startDate, $tz);
        if ($start === false) {
            return;
        }
        $end = $rule->endDate !== null ? CarbonImmutable::createFromFormat('!Y-m-d', $rule->endDate, $tz) : null;
        $from = $after->setTimezone($tz)->startOfDay()->subDay();
        if ($from->lt($start)) {
            $from = $start;
        }

        $produced = 0;
        $emit = function (CarbonImmutable $date) use ($start, $end, &$produced): ?CarbonImmutable {
            if ($date->lt($start)) {
                return null;
            }
            if ($end instanceof CarbonImmutable && $date->gt($end)) {
                return null;
            }
            $produced++;

            return $date;
        };

        switch ($rule->type) {
            case 'once':
                yield $start;

                return;

            case 'daily':
                $step = max(1, $rule->interval);
                $first = $start->addDays(intdiv($this->daysBetween($start, $from), $step) * $step);
                for ($i = 0; $i < self::MAX_CANDIDATES; $i++) {
                    $date = $first->addDays($i * $step);
                    if ($end instanceof CarbonImmutable && $date->gt($end)) {
                        return;
                    }
                    if (($candidate = $emit($date)) !== null) {
                        yield $candidate;
                    }
                }

                return;

            case 'weekly':
                $weekdays = array_values(array_unique(array_filter($rule->weekdays, fn (int $d) => $d >= 1 && $d <= 7)));
                sort($weekdays);
                if ($weekdays === []) {
                    return;
                }
                $step = max(1, $rule->interval);
                $anchorMonday = $start->subDays($start->isoWeekday() - 1);
                $weeksSince = intdiv($this->daysBetween($anchorMonday, $from), 7);
                $firstWeek = max(0, intdiv($weeksSince, $step) - 1) * $step;
                for ($w = $firstWeek, $guard = 0; $guard < self::MAX_CANDIDATES; $w += $step, $guard++) {
                    $monday = $anchorMonday->addDays($w * 7);
                    if ($end instanceof CarbonImmutable && $monday->gt($end)) {
                        return;
                    }
                    foreach ($weekdays as $weekday) {
                        if (($candidate = $emit($monday->addDays($weekday - 1))) !== null) {
                            yield $candidate;
                        }
                    }
                }

                return;

            case 'monthly':
                $dayOfMonth = max(1, min(31, (int) ($rule->dayOfMonth ?? $start->day)));
                $step = max(1, $rule->interval);
                $monthsSince = ($from->year - $start->year) * 12 + ($from->month - $start->month);
                $firstIndex = max(0, intdiv(max(0, $monthsSince), $step) - 1) * $step;
                $startMonth = $start->startOfMonth();
                for ($i = $firstIndex, $guard = 0; $guard < self::MAX_CANDIDATES; $i += $step, $guard++) {
                    $month = $startMonth->addMonthsNoOverflow($i);
                    if ($end instanceof CarbonImmutable && $month->gt($end)) {
                        return;
                    }
                    $date = $month->day(min($dayOfMonth, $month->daysInMonth));
                    if (($candidate = $emit($date)) !== null) {
                        yield $candidate;
                    }
                }

                return;
        }
    }

    /**
     * Whole calendar days from $a to $b (both local midnights); negative when $b precedes $a.
     */
    private function daysBetween(CarbonImmutable $a, CarbonImmutable $b): int
    {
        $da = new \DateTimeImmutable($a->format('Y-m-d'), new \DateTimeZone('UTC'));
        $db = new \DateTimeImmutable($b->format('Y-m-d'), new \DateTimeZone('UTC'));

        return (int) $da->diff($db)->format('%r%a');
    }
}
