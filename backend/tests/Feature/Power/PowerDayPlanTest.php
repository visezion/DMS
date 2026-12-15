<?php

namespace Tests\Feature\Power;

use App\Models\Power\PowerSchedule;
use App\Models\User;
use App\Services\Power\PowerDayPlan;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The day timeline of the Power schedules page: when a schedule keeps its PCs on today, in the organization's time zone. */
class PowerDayPlanTest extends TestCase
{
    use RefreshDatabase;

    private function schedule(array $over = []): PowerSchedule
    {
        return new PowerSchedule($over + [
            'days' => [1, 2, 3, 4, 5], 'wake_at' => '07:30', 'shutdown_at' => '21:00', 'timezone' => 'Europe/Istanbul', 'exclude_dates' => [],
        ]);
    }

    public function test_a_normal_school_day_is_on_from_the_wake_up_to_the_shutdown(): void
    {
        $now = CarbonImmutable::parse('2027-03-02 10:00', 'Europe/Istanbul'); // Tuesday
        $p = PowerDayPlan::forDay($this->schedule(), $now, 'Europe/Istanbul');
        $this->assertTrue($p['acts_today']);
        $this->assertSame(450, $p['wake']);
        $this->assertSame(1260, $p['shutdown']);
        $this->assertSame([[450, 1260]], $p['segments']);
        $this->assertFalse($p['on_at_start'], 'the PCs were shut down the evening before');
    }

    public function test_a_shutdown_before_the_wake_up_keeps_the_pcs_on_around_it(): void
    {
        // The lab test schedule: shutdown 08:10, wake-up 08:20 — on until 08:10, off for ten minutes, on again.
        $s = $this->schedule(['wake_at' => '08:20', 'shutdown_at' => '08:10', 'timezone' => 'Europe/Athens']);
        $p = PowerDayPlan::forDay($s, CarbonImmutable::parse('2026-12-15 12:00', 'Europe/Athens'), 'Europe/Athens');
        $this->assertSame([[0, 490], [500, 1440]], $p['segments']);
    }

    public function test_a_day_without_actions_shows_the_state_left_by_the_last_action(): void
    {
        $saturday = CarbonImmutable::parse('2027-03-06 12:00', 'Europe/Istanbul');
        $p = PowerDayPlan::forDay($this->schedule(), $saturday, 'Europe/Istanbul');
        $this->assertFalse($p['acts_today']);
        $this->assertSame([], $p['segments'], 'shut down on Friday evening, off all Saturday');
        $noShutdown = PowerDayPlan::forDay($this->schedule(['shutdown_at' => null]), $saturday, 'Europe/Istanbul');
        $this->assertSame([[0, 1440]], $noShutdown['segments'], 'a schedule that only wakes PCs never turns them off');
    }

    public function test_other_time_zones_are_drawn_on_the_organizations_clock(): void
    {
        // 07:30 in Istanbul is 06:30 in Athens in March.
        $p = PowerDayPlan::forDay($this->schedule(), CarbonImmutable::parse('2027-03-02 10:00', 'Europe/Athens'), 'Europe/Athens');
        $this->assertSame(390, $p['wake']);
        $this->assertSame('27.08', PowerDayPlan::percent(390));
        $this->assertSame(['hours' => 1, 'minutes' => 5], PowerDayPlan::timeLeft(CarbonImmutable::parse('2027-03-02 10:00 UTC'), CarbonImmutable::parse('2027-03-02 11:05:59 UTC')));
        $this->assertSame(['hours' => 0, 'minutes' => 0], PowerDayPlan::timeLeft(CarbonImmutable::parse('2027-03-02 10:00 UTC'), CarbonImmutable::parse('2027-03-02 09:00 UTC')));
    }
}
