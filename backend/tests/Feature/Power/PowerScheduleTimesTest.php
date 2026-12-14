<?php

namespace Tests\Feature\Power;

use App\Models\Power\PowerSchedule;
use App\Services\Power\PowerEnergyEstimator;
use App\Services\Power\PowerScheduleTimes;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** When a power schedule acts: local wall-clock times per time zone, weekdays, holidays, the catch-up window and the energy math. */
class PowerScheduleTimesTest extends TestCase
{
    use RefreshDatabase;

    private function schedule(array $over = []): PowerSchedule
    {
        return new PowerSchedule($over + [
            'days' => [1, 2, 3, 4, 5], 'wake_at' => '07:30', 'shutdown_at' => '21:00', 'timezone' => 'Europe/Istanbul',
            'exclude_dates' => [], 'armed_at' => CarbonImmutable::parse('2027-01-01 00:00:00 UTC'),
        ]);
    }

    public function test_times_are_wall_clock_in_the_schedules_time_zone(): void
    {
        $s = $this->schedule();
        $this->assertSame('2027-03-01 18:00:00', PowerScheduleTimes::instantOn($s, 'shutdown', '2027-03-01')->format('Y-m-d H:i:s')); // Istanbul is UTC+3
        $this->assertSame('2027-03-01 04:30:00', PowerScheduleTimes::instantOn($s, 'wake', '2027-03-01')->format('Y-m-d H:i:s'));
        $ny = $this->schedule(['timezone' => 'America/New_York']);
        $this->assertSame('2027-03-02 02:00:00', PowerScheduleTimes::instantOn($ny, 'shutdown', '2027-03-01')->format('Y-m-d H:i:s')); // UTC-5, next UTC day
    }

    public function test_daylight_saving_moves_the_instant_not_the_wall_clock_time(): void
    {
        $ny = $this->schedule(['timezone' => 'America/New_York', 'days' => [1, 2, 3, 4, 5, 6, 7], 'shutdown_at' => '21:00']);
        $winter = PowerScheduleTimes::instantOn($ny, 'shutdown', '2027-03-13'); // before the change
        $summer = PowerScheduleTimes::instantOn($ny, 'shutdown', '2027-03-15'); // after the change on 14 March
        $this->assertSame('02:00', $winter->format('H:i'));
        $this->assertSame('01:00', $summer->format('H:i'));
        $this->assertSame('21:00', $summer->setTimezone('America/New_York')->format('H:i'));
        // 02:30 does not exist on 14 March 2027 in New York: it becomes the first valid time after the gap, never a skipped action.
        $gap = $this->schedule(['timezone' => 'America/New_York', 'days' => [1, 2, 3, 4, 5, 6, 7], 'wake_at' => '02:30']);
        $this->assertSame('2027-03-14 07:30:00', PowerScheduleTimes::instantOn($gap, 'wake', '2027-03-14')->format('Y-m-d H:i:s'));
    }

    public function test_weekdays_and_holidays_are_respected(): void
    {
        $s = $this->schedule(['exclude_dates' => ['2027-03-03']]);
        $this->assertNotNull(PowerScheduleTimes::instantOn($s, 'shutdown', '2027-03-01')); // Monday
        $this->assertNull(PowerScheduleTimes::instantOn($s, 'shutdown', '2027-03-06'), 'Saturday is not a chosen day');
        $this->assertNull(PowerScheduleTimes::instantOn($s, 'shutdown', '2027-03-03'), 'a holiday');
        $this->assertNull(PowerScheduleTimes::instantOn($s, 'wake', '2027-03-03'), 'a holiday also skips the wake-up');
        $this->assertNull(PowerScheduleTimes::instantOn($this->schedule(['shutdown_at' => null]), 'shutdown', '2027-03-01'));
    }

    public function test_an_action_is_due_for_ten_minutes_and_not_before_or_after(): void
    {
        $s = $this->schedule(); // shutdown 21:00 Istanbul = 18:00 UTC
        $at = fn (string $t) => CarbonImmutable::parse('2027-03-01 '.$t.' UTC');
        $this->assertSame([], PowerScheduleTimes::due($s, $at('17:59:59')));
        $this->assertSame('shutdown', PowerScheduleTimes::due($s, $at('18:00:00'))[0]['action']);
        $this->assertSame('shutdown', PowerScheduleTimes::due($s, $at('18:09:59'))[0]['action'], 'a late tick still catches up');
        $this->assertSame([], PowerScheduleTimes::due($s, $at('18:10:01')), 'more than ten minutes late is dropped');
    }

    public function test_the_catch_up_window_crosses_local_midnight(): void
    {
        $s = $this->schedule(['shutdown_at' => '23:58', 'days' => [1, 2, 3, 4, 5, 6, 7]]);
        // 23:58 Istanbul on 1 March = 20:58 UTC; at 21:03 UTC it is 00:03 local on 2 March: the instant belongs to the previous local day.
        $due = PowerScheduleTimes::due($s, CarbonImmutable::parse('2027-03-01 21:03:00 UTC'));
        $this->assertCount(1, $due);
        $this->assertSame('2027-03-01 20:58:00', $due[0]['at']->format('Y-m-d H:i:s'));
    }

    public function test_an_action_before_the_schedule_was_armed_is_never_caught_up(): void
    {
        $s = $this->schedule(['armed_at' => CarbonImmutable::parse('2027-03-01 18:05:00 UTC')]);
        $this->assertSame([], PowerScheduleTimes::due($s, CarbonImmutable::parse('2027-03-01 18:06:00 UTC')));
    }

    public function test_the_next_action_skips_weekends_and_holidays(): void
    {
        $s = $this->schedule(['exclude_dates' => ['2027-03-08']]);
        $next = PowerScheduleTimes::next($s, 'wake', CarbonImmutable::parse('2027-03-05 10:00:00 UTC')); // Friday after the wake time
        $this->assertSame('2027-03-09 04:30:00', $next->format('Y-m-d H:i:s'), 'Monday 8 March is a holiday, so Tuesday');
    }

    public function test_energy_hours_stop_at_the_next_wake_the_first_check_in_or_24_hours(): void
    {
        $down = CarbonImmutable::parse('2027-03-01 18:10:00 UTC');
        $later = CarbonImmutable::parse('2027-03-10 00:00:00 UTC');
        $s = $this->schedule(); // wake 04:30 UTC on weekdays
        $this->assertEqualsWithDelta(10 + 1 / 3, PowerEnergyEstimator::hoursOff($down, null, [$s], $later), 0.01, 'until the next wake: 18:10 to 04:30');
        $this->assertEqualsWithDelta(2.0, PowerEnergyEstimator::hoursOff($down, $down->addHours(2), [$s], $later), 0.001, 'back online earlier');
        $this->assertEqualsWithDelta(24.0, PowerEnergyEstimator::hoursOff($down, null, [], $later), 0.001, 'no wake-up: capped at 24 hours');
        $this->assertEqualsWithDelta(1.0, PowerEnergyEstimator::hoursOff($down, null, [], $down->addHour()), 0.001, 'only the time that has really passed');
    }
}
