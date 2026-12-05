<?php

namespace Tests\Unit\Protection;

use App\Services\Protection\Maintenance\MaintenanceRecurrenceCalculator;
use App\Services\Protection\Maintenance\RecurrenceRule;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MaintenanceRecurrenceCalculatorTest extends TestCase
{
    private MaintenanceRecurrenceCalculator $calc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calc = new MaintenanceRecurrenceCalculator();
    }

    private function utc(string $iso): CarbonImmutable
    {
        return CarbonImmutable::parse($iso, 'UTC');
    }

    /**
     * @param  list<int>  $weekdays
     */
    private function rule(string $type, string $start = '2026-11-02', string $time = '02:00', string $tz = 'UTC', int $interval = 1, array $weekdays = [], ?int $dayOfMonth = null, ?string $end = null, int $duration = 120): RecurrenceRule
    {
        return new RecurrenceRule($type, $interval, $weekdays, $dayOfMonth, $start, $end, $time, $tz, $duration);
    }

    /**
     * @param  list<CarbonImmutable>  $instants
     * @return list<string>
     */
    private function iso(array $instants): array
    {
        return array_map(fn (CarbonImmutable $i) => $i->utc()->format('Y-m-d\TH:i\Z'), $instants);
    }

    // ------------------------------------------------------------------------------------------------
    // once
    // ------------------------------------------------------------------------------------------------

    public function test_a_once_schedule_has_exactly_one_occurrence(): void
    {
        $rule = $this->rule('once', '2026-12-24', '23:30');

        $this->assertSame('2026-12-24T23:30Z', $this->calc->nextAfter($rule, $this->utc('2026-11-27T10:00'))->format('Y-m-d\TH:i\Z'));
        $this->assertNull($this->calc->nextAfter($rule, $this->utc('2026-12-24T23:30')), 'strictly after the occurrence itself');
        $this->assertNull($this->calc->nextAfter($rule, $this->utc('2027-01-01T00:00')));
        $this->assertSame(['2026-12-24T23:30Z'], $this->iso($this->calc->between($rule, $this->utc('2026-01-01T00:00'), $this->utc('2030-01-01T00:00'))));
    }

    public function test_a_once_schedule_ignores_the_end_date(): void
    {
        $rule = $this->rule('once', '2026-12-24', '10:00', end: '2026-12-01');

        $this->assertNotNull($this->calc->nextAfter($rule, $this->utc('2026-11-01T00:00')));
    }

    // ------------------------------------------------------------------------------------------------
    // daily
    // ------------------------------------------------------------------------------------------------

    public function test_daily_runs_every_day_at_the_local_time(): void
    {
        $rule = $this->rule('daily', '2026-11-27', '02:00');

        $this->assertSame('2026-11-27T02:00Z', $this->iso([$this->calc->nextAfter($rule, $this->utc('2026-11-27T01:00'))])[0]);
        $this->assertSame('2026-11-28T02:00Z', $this->iso([$this->calc->nextAfter($rule, $this->utc('2026-11-27T02:00'))])[0], 'exclusive at the instant');
        $this->assertSame('2026-11-27T02:00Z', $this->iso([$this->calc->nextAfter($rule, $this->utc('2026-11-27T02:00'), inclusive: true)])[0]);
        $this->assertSame('2026-11-29T02:00Z', $this->iso([$this->calc->nextAfter($rule, $this->utc('2026-11-28T02:00:01'))])[0]);
    }

    public function test_daily_never_produces_occurrences_before_the_start_date(): void
    {
        $rule = $this->rule('daily', '2026-12-01', '02:00');

        $this->assertSame('2026-12-01T02:00Z', $this->iso([$this->calc->nextAfter($rule, $this->utc('2026-01-01T00:00'))])[0]);
    }

    public function test_daily_with_an_interval_keeps_its_phase_from_the_start_date(): void
    {
        $rule = $this->rule('daily', '2026-11-01', '04:00', interval: 3);

        $this->assertSame(
            ['2026-11-01T04:00Z', '2026-11-04T04:00Z', '2026-11-07T04:00Z', '2026-11-10T04:00Z'],
            $this->iso($this->calc->between($rule, $this->utc('2026-11-01T00:00'), $this->utc('2026-11-11T00:00')))
        );
        // Far in the future the phase is unchanged: 2026-11-01 + 3k days (+120 days = 2027-03-01).
        $this->assertSame('2027-03-01T04:00Z', $this->iso([$this->calc->nextAfter($rule, $this->utc('2027-02-27T12:00'))])[0]);
    }

    public function test_daily_stops_after_the_inclusive_end_date(): void
    {
        $rule = $this->rule('daily', '2026-11-27', '02:00', end: '2026-11-29');

        $this->assertSame(
            ['2026-11-27T02:00Z', '2026-11-28T02:00Z', '2026-11-29T02:00Z'],
            $this->iso($this->calc->between($rule, $this->utc('2026-11-01T00:00'), $this->utc('2026-12-31T00:00')))
        );
        $this->assertNull($this->calc->nextAfter($rule, $this->utc('2026-11-29T02:00')));
    }

    public function test_the_local_time_is_converted_with_the_zones_offset(): void
    {
        // Europe/Nicosia: UTC+2 in winter (EET), UTC+3 in summer (EEST).
        $rule = $this->rule('daily', '2026-01-01', '02:00', 'Europe/Nicosia');

        $this->assertSame('2026-01-14T00:00Z', $this->iso([$this->calc->nextAfter($rule, $this->utc('2026-01-13T12:00'))])[0], 'winter: 02:00 EET = 00:00Z');
        $this->assertSame('2026-07-14T23:00Z', $this->iso([$this->calc->nextAfter($rule, $this->utc('2026-07-14T12:00'))])[0], 'summer: 02:00 EEST on the 15th = 23:00Z on the 14th');
    }

    // ------------------------------------------------------------------------------------------------
    // weekly
    // ------------------------------------------------------------------------------------------------

    public function test_weekly_runs_on_the_selected_weekdays(): void
    {
        // Monday, Wednesday, Friday at 22:00 UTC. 2026-11-27 is a Friday.
        $rule = $this->rule('weekly', '2026-11-02', '22:00', weekdays: [5, 1, 3]);

        $this->assertSame(
            ['2026-11-27T22:00Z', '2026-11-30T22:00Z', '2026-12-02T22:00Z', '2026-12-04T22:00Z', '2026-12-07T22:00Z'],
            $this->iso($this->calc->upcoming($rule, $this->utc('2026-11-27T12:00'), 5))
        );
    }

    public function test_weekly_sunday_is_weekday_seven_and_weeks_start_on_monday(): void
    {
        $rule = $this->rule('weekly', '2026-11-02', '08:00', weekdays: [7]);

        $this->assertSame('2026-11-08T08:00Z', $this->iso([$this->calc->nextAfter($rule, $this->utc('2026-11-02T00:00'))])[0]);
        $this->assertSame('2026-11-15T08:00Z', $this->iso([$this->calc->nextAfter($rule, $this->utc('2026-11-08T08:00'))])[0]);
    }

    public function test_weekly_does_not_run_on_weekdays_before_the_start_date_in_the_first_week(): void
    {
        // Start on Wednesday 2026-11-04; Monday of that week (2026-11-02) must be skipped.
        $rule = $this->rule('weekly', '2026-11-04', '08:00', weekdays: [1, 3, 5]);

        $this->assertSame(
            ['2026-11-04T08:00Z', '2026-11-06T08:00Z', '2026-11-09T08:00Z'],
            $this->iso($this->calc->upcoming($rule, $this->utc('2026-11-01T00:00'), 3))
        );
    }

    public function test_weekly_with_an_interval_runs_every_nth_week(): void
    {
        $rule = $this->rule('weekly', '2026-11-02', '08:00', interval: 2, weekdays: [2, 4]);

        $this->assertSame(
            ['2026-11-03T08:00Z', '2026-11-05T08:00Z', '2026-11-17T08:00Z', '2026-11-19T08:00Z', '2026-12-01T08:00Z'],
            $this->iso($this->calc->upcoming($rule, $this->utc('2026-11-01T00:00'), 5))
        );
    }

    public function test_weekly_ignores_duplicate_and_invalid_weekdays(): void
    {
        $rule = $this->rule('weekly', '2026-11-02', '08:00', weekdays: [3, 3, 9, 0]);

        $this->assertSame(['2026-11-04T08:00Z', '2026-11-11T08:00Z'], $this->iso($this->calc->upcoming($rule, $this->utc('2026-11-01T00:00'), 2)));
        $this->assertNull($this->calc->nextAfter($this->rule('weekly', '2026-11-02', '08:00', weekdays: []), $this->utc('2026-11-01T00:00')));
    }

    // ------------------------------------------------------------------------------------------------
    // monthly
    // ------------------------------------------------------------------------------------------------

    public function test_monthly_runs_on_the_given_day(): void
    {
        $rule = $this->rule('monthly', '2026-01-01', '03:00', dayOfMonth: 15);

        $this->assertSame(
            ['2026-11-15T03:00Z', '2026-12-15T03:00Z', '2027-01-15T03:00Z'],
            $this->iso($this->calc->upcoming($rule, $this->utc('2026-11-01T00:00'), 3))
        );
    }

    public function test_monthly_does_not_run_in_the_start_month_before_the_start_date(): void
    {
        $rule = $this->rule('monthly', '2026-01-20', '03:00', dayOfMonth: 15);

        $this->assertSame('2026-02-15T03:00Z', $this->iso([$this->calc->nextAfter($rule, $this->utc('2025-12-01T00:00'))])[0]);
    }

    /**
     * @return array<string,array{0:int,1:list<string>}>
     */
    public static function monthEndCases(): array
    {
        return [
            'day 31 clamps to the last day of shorter months' => [31, ['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30', '2026-07-31', '2026-08-31', '2026-09-30', '2026-10-31', '2026-11-30', '2026-12-31']],
            'day 30 clamps only in february' => [30, ['2026-01-30', '2026-02-28', '2026-03-30', '2026-04-30', '2026-05-30', '2026-06-30', '2026-07-30', '2026-08-30', '2026-09-30', '2026-10-30', '2026-11-30', '2026-12-30']],
            'day 29 is the 28th in a common february' => [29, ['2026-01-29', '2026-02-28', '2026-03-29']],
        ];
    }

    #[DataProvider('monthEndCases')]
    public function test_monthly_days_beyond_the_end_of_a_month_run_on_its_last_day(int $day, array $expectedDates): void
    {
        $rule = $this->rule('monthly', '2026-01-01', '12:00', dayOfMonth: $day);
        $occurrences = $this->calc->upcoming($rule, $this->utc('2025-12-31T00:00'), count($expectedDates));

        $this->assertSame(array_map(fn ($d) => $d.'T12:00Z', $expectedDates), $this->iso($occurrences));
    }

    public function test_monthly_day_29_runs_on_the_29th_of_a_leap_february(): void
    {
        $rule = $this->rule('monthly', '2028-01-01', '12:00', dayOfMonth: 29);

        $this->assertSame(['2028-01-29T12:00Z', '2028-02-29T12:00Z', '2028-03-29T12:00Z'], $this->iso($this->calc->upcoming($rule, $this->utc('2027-12-31T00:00'), 3)));
        $this->assertSame('2029-02-28T12:00Z', $this->iso([$this->calc->nextAfter($rule, $this->utc('2029-01-30T00:00'))])[0], 'the next non-leap february');
    }

    public function test_monthly_with_an_interval_counts_months_from_the_start_month(): void
    {
        $rule = $this->rule('monthly', '2026-01-01', '12:00', interval: 3, dayOfMonth: 31);

        $this->assertSame(
            ['2026-01-31T12:00Z', '2026-04-30T12:00Z', '2026-07-31T12:00Z', '2026-10-31T12:00Z', '2027-01-31T12:00Z'],
            $this->iso($this->calc->upcoming($rule, $this->utc('2025-12-01T00:00'), 5))
        );
    }

    public function test_a_monthly_end_date_stops_the_series(): void
    {
        $rule = $this->rule('monthly', '2026-01-01', '12:00', dayOfMonth: 10, end: '2026-03-10');

        $this->assertSame(['2026-01-10T12:00Z', '2026-02-10T12:00Z', '2026-03-10T12:00Z'], $this->iso($this->calc->between($rule, $this->utc('2026-01-01T00:00'), $this->utc('2027-01-01T00:00'))));
    }

    // ------------------------------------------------------------------------------------------------
    // Daylight saving time
    // ------------------------------------------------------------------------------------------------

    public function test_a_local_time_inside_the_spring_forward_gap_runs_after_the_gap(): void
    {
        // America/New_York, 2026-03-08: 02:00 EST jumps to 03:00 EDT, so 02:30 does not exist.
        $rule = $this->rule('daily', '2026-03-07', '02:30', 'America/New_York');

        $this->assertSame(
            ['2026-03-07T07:30Z', '2026-03-08T07:30Z', '2026-03-09T06:30Z'],
            $this->iso($this->calc->upcoming($rule, $this->utc('2026-03-07T00:00'), 3)),
            '03-07 02:30 EST; 03-08 02:30 does not exist -> 03:30 EDT (07:30Z); 03-09 02:30 EDT (06:30Z)'
        );
    }

    public function test_a_local_time_in_the_fall_back_overlap_runs_exactly_once_at_its_first_occurrence(): void
    {
        // America/New_York, 2026-11-01: 02:00 EDT falls back to 01:00 EST, so 01:30 happens twice.
        $rule = $this->rule('daily', '2026-10-31', '01:30', 'America/New_York');
        $occurrences = $this->calc->between($rule, $this->utc('2026-10-31T00:00'), $this->utc('2026-11-03T00:00'));

        $this->assertSame(['2026-10-31T05:30Z', '2026-11-01T05:30Z', '2026-11-02T06:30Z'], $this->iso($occurrences), '11-01 01:30 EDT (05:30Z) once, not again at 06:30Z');
        $this->assertCount(3, $occurrences);
    }

    /**
     * @return array<string,array{0:string,1:string,2:string,3:string}>
     */
    public static function ambiguousTimes(): array
    {
        // zone, date, local time, expected first occurrence (UTC)
        return [
            'New York' => ['America/New_York', '2026-11-01', '01:30', '2026-11-01T05:30Z'],
            'London' => ['Europe/London', '2026-10-25', '01:30', '2026-10-25T00:30Z'],
            'Berlin' => ['Europe/Berlin', '2026-10-25', '02:30', '2026-10-25T00:30Z'],
            'Nicosia' => ['Europe/Nicosia', '2026-10-25', '03:30', '2026-10-25T00:30Z'],
            'Sydney (southern hemisphere)' => ['Australia/Sydney', '2026-04-05', '02:30', '2026-04-04T15:30Z'],
        ];
    }

    #[DataProvider('ambiguousTimes')]
    public function test_ambiguous_times_always_resolve_to_the_first_occurrence_in_every_zone(string $zone, string $date, string $time, string $expectedFirst): void
    {
        $rule = $this->rule('once', $date, $time, $zone);

        $this->assertSame($expectedFirst, $this->iso([$this->calc->nextAfter($rule, $this->utc('2026-01-01T00:00'))])[0]);
    }

    /**
     * @return array<string,array{0:string,1:string,2:string,3:string}>
     */
    public static function skippedTimes(): array
    {
        return [
            'New York' => ['America/New_York', '2026-03-08', '02:30', '2026-03-08T07:30Z'],
            'London' => ['Europe/London', '2026-03-29', '01:30', '2026-03-29T01:30Z'],
            'Berlin' => ['Europe/Berlin', '2026-03-29', '02:30', '2026-03-29T01:30Z'],
            'Nicosia' => ['Europe/Nicosia', '2026-03-29', '03:30', '2026-03-29T01:30Z'],
            'Sydney (southern hemisphere)' => ['Australia/Sydney', '2026-10-04', '02:30', '2026-10-03T16:30Z'],
        ];
    }

    #[DataProvider('skippedTimes')]
    public function test_skipped_times_run_at_the_same_offset_after_the_gap(string $zone, string $date, string $time, string $expected): void
    {
        $rule = $this->rule('once', $date, $time, $zone);
        $instant = $this->calc->nextAfter($rule, $this->utc('2026-01-01T00:00'));

        $this->assertSame($expected, $this->iso([$instant])[0]);
        // 02:30 -> 03:30 etc.: the wall clock reads one hour later than requested.
        $this->assertSame(
            (int) substr($time, 0, 2) + 1,
            (int) $instant->setTimezone($zone)->format('G'),
            'the run lands on the first valid wall-clock hour after the gap'
        );
    }

    public function test_cyprus_dst_transitions_follow_the_zone_database(): void
    {
        // Europe/Nicosia 2026: clocks go 03:00 -> 04:00 on 03-29 and 04:00 -> 03:00 on 10-25.
        $spring = $this->rule('daily', '2026-03-28', '03:30', 'Europe/Nicosia');
        $this->assertSame(
            ['2026-03-28T01:30Z', '2026-03-29T01:30Z', '2026-03-30T00:30Z'],
            $this->iso($this->calc->upcoming($spring, $this->utc('2026-03-28T00:00'), 3)),
            '03-29 03:30 does not exist -> 04:30 EEST (01:30Z)'
        );

        $fall = $this->rule('daily', '2026-10-24', '03:30', 'Europe/Nicosia');
        $this->assertSame(
            ['2026-10-24T00:30Z', '2026-10-25T00:30Z', '2026-10-26T01:30Z'],
            $this->iso($this->calc->upcoming($fall, $this->utc('2026-10-24T00:00'), 3)),
            '10-25 03:30 is ambiguous -> the first (EEST, 00:30Z) only'
        );
    }

    public function test_the_wall_clock_time_is_stable_across_a_transition_so_utc_shifts_by_an_hour(): void
    {
        $rule = $this->rule('daily', '2026-03-05', '09:00', 'America/New_York');
        $instants = $this->calc->upcoming($rule, $this->utc('2026-03-05T00:00'), 6);

        foreach ($instants as $instant) {
            $this->assertSame('09:00', $instant->setTimezone('America/New_York')->format('H:i'));
        }
        $this->assertSame('14:00', $instants[0]->format('H:i'), 'EST: 09:00 = 14:00Z');
        $this->assertSame('13:00', $instants[5]->format('H:i'), 'EDT: 09:00 = 13:00Z');
    }

    public function test_weekly_and_monthly_schedules_follow_dst_too(): void
    {
        $weekly = $this->rule('weekly', '2026-03-02', '01:30', 'America/New_York', weekdays: [7]);
        $this->assertSame(
            ['2026-03-08T06:30Z', '2026-03-15T05:30Z'],
            $this->iso($this->calc->upcoming($weekly, $this->utc('2026-03-02T00:00'), 2)),
            'Sunday 03-08 01:30 EST (before the jump), Sunday 03-15 01:30 EDT'
        );

        $monthly = $this->rule('monthly', '2026-10-01', '02:30', 'Europe/London', dayOfMonth: 25);
        $this->assertSame('2026-10-25T02:30Z', $this->iso([$this->calc->nextAfter($monthly, $this->utc('2026-10-01T00:00'))])[0], 'UK clocks go back 02:00 BST -> 01:00 GMT on 10-25; 02:30 happens once, as GMT');
    }

    public function test_the_window_length_is_absolute_across_a_transition(): void
    {
        // 01:00 EDT on the fall-back night + 180 minutes ends at 03:00 EST... 04:00Z+... verified in UTC.
        $rule = $this->rule('daily', '2026-10-31', '00:30', 'America/New_York', duration: 180);
        $start = $this->calc->nextAfter($rule, $this->utc('2026-11-01T00:00'));
        [$s, $e] = $this->calc->window($rule, $start);

        $this->assertSame('2026-11-01T04:30Z', $s->format('Y-m-d\TH:i\Z'), '00:30 EDT');
        $this->assertSame('2026-11-01T07:30Z', $e->format('Y-m-d\TH:i\Z'));
        $this->assertSame(180, (int) $s->diffInMinutes($e), 'three real hours even though the wall clock repeated an hour');
        $this->assertSame('02:30', $e->setTimezone('America/New_York')->format('H:i'), '07:30Z is 02:30 EST: only 2 wall-clock hours later');
    }

    // ------------------------------------------------------------------------------------------------
    // Properties
    // ------------------------------------------------------------------------------------------------

    /**
     * Brute-force reference: every candidate day from the start date, filtered by the rule.
     *
     * @return list<CarbonImmutable>
     */
    private function bruteForce(RecurrenceRule $rule, int $days): array
    {
        $tz = new \DateTimeZone($rule->timezone);
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $rule->startDate, $tz);
        $anchorMonday = $day->subDays($day->isoWeekday() - 1);
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $d = $day->addDays($i);
            $match = match ($rule->type) {
                'daily' => $i % $rule->interval === 0,
                'weekly' => in_array($d->isoWeekday(), $rule->weekdays, true)
                    && intdiv((int) $anchorMonday->diffInDays($d->subDays($d->isoWeekday() - 1)), 7) % $rule->interval === 0,
                'monthly' => $d->day === min($rule->dayOfMonth, $d->daysInMonth)
                    && (($d->year - $day->year) * 12 + $d->month - $day->month) % $rule->interval === 0,
                default => false,
            };
            if ($match) {
                $out[] = $this->calc->instantFor($d, $rule);
            }
        }

        return $out;
    }

    /**
     * @return array<string,array{0:RecurrenceRule}>
     */
    public static function propertyRules(): array
    {
        $r = fn (string $type, string $start, string $time, string $tz, int $interval, array $weekdays, ?int $dom) => new RecurrenceRule($type, $interval, $weekdays, $dom, $start, null, $time, $tz, 60);

        return [
            'daily every 3 days in Cyprus' => [$r('daily', '2025-02-10', '03:30', 'Europe/Nicosia', 3, [], null)],
            'weekly Tue/Thu every 2 weeks in New York' => [$r('weekly', '2025-03-05', '02:30', 'America/New_York', 2, [2, 4], null)],
            'weekly Sunday every week in London' => [$r('weekly', '2025-10-20', '01:30', 'Europe/London', 1, [7], null)],
            'monthly day 31 every 2 months in Sydney' => [$r('monthly', '2025-01-15', '02:30', 'Australia/Sydney', 2, [], 31)],
            'monthly day 29 every month in Berlin' => [$r('monthly', '2027-12-01', '02:30', 'Europe/Berlin', 1, [], 29)],
        ];
    }

    #[DataProvider('propertyRules')]
    public function test_nextAfter_matches_a_brute_force_enumeration_including_jump_start(RecurrenceRule $rule): void
    {
        $reference = $this->bruteForce($rule, 1400);
        $this->assertGreaterThan(20, count($reference));

        // Probe many "after" instants, including ones years after the start date (exercises the jump-start).
        $probes = [];
        for ($i = 0; $i < count($reference) - 1; $i += max(1, intdiv(count($reference), 40))) {
            $probes[] = $reference[$i]->subSecond();
            $probes[] = $reference[$i];
            $probes[] = $reference[$i]->addMinutes(1);
        }

        foreach ($probes as $probe) {
            $expected = null;
            foreach ($reference as $candidate) {
                if ($candidate->gt($probe)) {
                    $expected = $candidate;
                    break;
                }
            }

            $actual = $this->calc->nextAfter($rule, $probe);
            $this->assertSame($expected?->format('Y-m-d\TH:i:s\Z'), $actual?->format('Y-m-d\TH:i:s\Z'), 'after '.$probe->format('c'));
        }
    }

    public function test_occurrences_from_between_are_strictly_increasing_and_unique(): void
    {
        $rule = $this->rule('weekly', '2026-01-01', '02:30', 'America/New_York', weekdays: [1, 2, 3, 4, 5, 6, 7]);
        $occurrences = $this->calc->between($rule, $this->utc('2026-01-01T00:00'), $this->utc('2027-01-01T00:00'), 1000);

        $this->assertCount(365, $occurrences, 'one per day, DST gap and overlap included');
        for ($i = 1; $i < count($occurrences); $i++) {
            $this->assertTrue($occurrences[$i]->gt($occurrences[$i - 1]));
        }
    }

    public function test_between_respects_the_limit_and_inclusive_bounds(): void
    {
        $rule = $this->rule('daily', '2026-11-01', '02:00');

        $this->assertCount(3, $this->calc->between($rule, $this->utc('2026-11-01T00:00'), $this->utc('2026-12-01T00:00'), 3));
        $this->assertSame(['2026-11-05T02:00Z'], $this->iso($this->calc->between($rule, $this->utc('2026-11-05T02:00'), $this->utc('2026-11-05T02:00'))), 'both bounds are inclusive');
        $this->assertSame([], $this->calc->between($rule, $this->utc('2026-11-05T02:00:01'), $this->utc('2026-11-06T01:59')));
    }

    public function test_the_window_is_start_plus_the_duration(): void
    {
        $rule = $this->rule('daily', '2026-11-01', '02:00', duration: 90);

        [$start, $end] = $this->calc->window($rule, $this->utc('2026-11-27T02:00'));

        $this->assertSame('2026-11-27T02:00Z', $start->format('Y-m-d\TH:i\Z'));
        $this->assertSame('2026-11-27T03:30Z', $end->format('Y-m-d\TH:i\Z'));
    }
}
