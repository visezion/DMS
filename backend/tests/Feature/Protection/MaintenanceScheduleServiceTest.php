<?php

namespace Tests\Feature\Protection;

use App\Exceptions\ProtectionException;
use App\Models\AuditLog;
use App\Models\ControlPlaneSetting;
use App\Models\MaintenanceExecution;
use App\Models\MaintenanceSchedule;
use App\Services\Protection\Maintenance\BlackoutService;
use App\Services\Protection\Maintenance\MaintenanceScheduleService;
use App\Services\Protection\ProtectionTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class MaintenanceScheduleServiceTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function service(): MaintenanceScheduleService
    {
        return app(MaintenanceScheduleService::class);
    }

    /**
     * @return array<string,mixed>
     */
    private function valid(array $overrides = []): array
    {
        $device = $this->makeDevice();

        return array_merge([
            'name' => 'Weekly patching',
            'target_type' => 'device',
            'target_id' => $device->id,
            'recurrence_type' => 'weekly',
            'weekdays' => [2, 4],
            'start_date' => '2026-11-01',
            'local_start_time' => '02:30',
            'timezone' => 'Europe/Nicosia',
            'duration_minutes' => 120,
            'tasks' => [['type' => 'inventory']],
        ], $overrides);
    }

    private function freezeClock(string $isoUtc): void
    {
        $this->travelTo(CarbonImmutable::parse($isoUtc, 'UTC')->setTimezone((string) config('app.timezone')));
    }

    public function test_creating_a_schedule_stores_it_and_computes_the_next_run_in_the_schedule_timezone(): void
    {
        $this->freezeClock('2026-11-27T10:00:00Z'); // a Friday
        $user = $this->makeUser(['protection.manage']);

        $schedule = $this->service()->create($this->valid(), $user->id);

        $this->assertSame('Weekly patching', $schedule->name);
        $this->assertSame([2, 4], $schedule->weekdays);
        $this->assertSame('2026-12-01T00:30:00Z', ProtectionTime::iso($schedule->next_run_at), 'Tuesday 02:30 Nicosia (EET, UTC+2) = 00:30Z');
        $this->assertTrue($schedule->enabled);
        $this->assertSame('refreeze', $schedule->on_failure);
        $this->assertFalse($schedule->lock_users, 'the engine refuses lock_users in this build, so it is off unless asked for');
        $this->assertSame(10, $schedule->max_concurrency);
        $this->assertSame($user->id, (int) $schedule->created_by);
        $this->assertTrue(AuditLog::query()->where('action', 'protection.schedule.create')->where('entity_id', $schedule->id)->exists());
    }

    public function test_next_run_honours_daylight_saving_in_the_schedule_zone(): void
    {
        $this->freezeClock('2026-03-27T10:00:00Z'); // Cyprus switches to summer time on 2026-03-29
        $schedule = $this->service()->create($this->valid(['recurrence_type' => 'daily', 'weekdays' => null, 'start_date' => '2026-03-01', 'local_start_time' => '02:00']), null);

        $this->assertSame('2026-03-28T00:00:00Z', ProtectionTime::iso($schedule->next_run_at), '02:00 EET');
        $after = $this->service()->computeNextRun($schedule, CarbonImmutable::parse('2026-03-29T12:00:00Z'));
        $this->assertSame('2026-03-29T23:00:00Z', ProtectionTime::iso($after), 'the 30th at 02:00 EEST (UTC+3) = 23:00Z on the 29th');
    }

    /**
     * @return array<string,array{0:array<string,mixed>,1:string}>
     */
    public static function invalidSchedules(): array
    {
        return [
            'blank name' => [['name' => '  '], 'name'],
            'unknown target type' => [['target_type' => 'cluster'], 'target_type'],
            'device target without id' => [['target_id' => null], 'target_id'],
            'unknown device' => [['target_id' => '00000000-0000-4000-8000-000000000000'], 'target_id'],
            'unknown recurrence' => [['recurrence_type' => 'yearly'], 'recurrence_type'],
            'weekly without weekdays' => [['weekdays' => []], 'weekdays'],
            'weekday 8' => [['weekdays' => [1, 8]], 'weekdays'],
            'weekday zero' => [['weekdays' => [0]], 'weekdays'],
            'weekday as string' => [['weekdays' => ['monday']], 'weekdays'],
            'monthly without day' => [['recurrence_type' => 'monthly', 'weekdays' => null], 'day_of_month'],
            'monthly day 32' => [['recurrence_type' => 'monthly', 'day_of_month' => 32], 'day_of_month'],
            'interval zero' => [['recurrence_interval' => 0], 'recurrence_interval'],
            'weekly interval 53' => [['recurrence_interval' => 53], 'recurrence_interval'],
            'bad date' => [['start_date' => '2026-13-45'], 'start_date'],
            'bad date format' => [['start_date' => '27/11/2026'], 'start_date'],
            'end before start' => [['end_date' => '2026-10-01'], 'end_date'],
            'bad time' => [['local_start_time' => '25:00'], 'local_start_time'],
            'time without minutes' => [['local_start_time' => '2'], 'local_start_time'],
            'unknown timezone' => [['timezone' => 'Mars/Olympus'], 'timezone'],
            'offset instead of zone' => [['timezone' => '+02:00'], 'timezone'],
            'duration too short' => [['duration_minutes' => 14], 'duration_minutes'],
            'duration too long' => [['duration_minutes' => 1441], 'duration_minutes'],
            'duration as string' => [['duration_minutes' => '120'], 'duration_minutes'],
            'no tasks' => [['tasks' => []], 'tasks'],
            'unknown task type' => [['tasks' => [['type' => 'format_disk']]], 'tasks.0.type'],
            'package task for a missing version' => [['tasks' => [['type' => 'package', 'package_version_id' => '00000000-0000-4000-8000-000000000000']]], 'tasks.0.package_version_id'],
            'uninstall tasks are not offered' => [['tasks' => [['type' => 'package', 'package_version_id' => '00000000-0000-4000-8000-000000000000', 'action' => 'uninstall']]], 'tasks.0.action'],
            'unapproved script' => [['tasks' => [['type' => 'script', 'script' => 'format c:']]], 'tasks.0.script'],
            'on_failure other than refreeze' => [['on_failure' => 'stay_thawed'], 'on_failure'],
            'restart delay too long' => [['restart_delay_seconds' => 4000], 'restart_delay_seconds'],
            'concurrency zero' => [['max_concurrency' => 0], 'max_concurrency'],
            'concurrency too high' => [['max_concurrency' => 501], 'max_concurrency'],
            'enabled as string' => [['enabled' => 'yes'], 'enabled'],
            'notify title too long' => [['notify' => ['title' => str_repeat('x', 121)]], 'notify.title'],
            'one-off in the past' => [['recurrence_type' => 'once', 'weekdays' => null, 'start_date' => '2020-01-01'], 'start_date'],
            'recurring schedule that already ended' => [['end_date' => '2026-11-05'], 'end_date'],
        ];
    }

    #[DataProvider('invalidSchedules')]
    public function test_invalid_schedules_are_rejected_with_field_errors(array $overrides, string $errorKey): void
    {
        $this->freezeClock('2026-11-27T10:00:00Z');

        try {
            $this->service()->create($this->valid($overrides), null);
            $this->fail('Expected validation error');
        } catch (ProtectionException $e) {
            $this->assertSame('validation_failed', $e->errorCode);
            $this->assertArrayHasKey($errorKey, $e->errors, json_encode($e->errors));
        }

        $this->assertSame(0, MaintenanceSchedule::query()->count());
    }

    public function test_a_monthly_schedule_on_day_31_is_accepted_and_clamps(): void
    {
        $this->freezeClock('2026-11-27T10:00:00Z');

        $schedule = $this->service()->create($this->valid(['recurrence_type' => 'monthly', 'weekdays' => null, 'day_of_month' => 31, 'timezone' => 'UTC', 'local_start_time' => '03:00']), null);

        $this->assertSame('2026-11-30T03:00:00Z', ProtectionTime::iso($schedule->next_run_at), 'November has 30 days');
        $this->assertNull($schedule->weekdays);
    }

    public function test_group_all_and_once_schedules_are_supported(): void
    {
        $this->freezeClock('2026-11-27T10:00:00Z');
        $group = $this->makeGroup([$this->makeDevice()->id]);

        $forGroup = $this->service()->create($this->valid(['target_type' => 'group', 'target_id' => $group->id]), null);
        $forAll = $this->service()->create($this->valid(['target_type' => 'all', 'target_id' => 'ignored-for-all']), null);
        $once = $this->service()->create($this->valid(['recurrence_type' => 'once', 'weekdays' => ['ignored'], 'start_date' => '2026-12-24', 'timezone' => 'UTC', 'local_start_time' => '23:30']), null);

        $this->assertSame($group->id, $forGroup->target_id);
        $this->assertNull($forAll->target_id);
        $this->assertSame('2026-12-24T23:30:00Z', ProtectionTime::iso($once->next_run_at));
        $this->assertNull($once->weekdays);
    }

    public function test_update_recomputes_the_next_run_and_a_paused_schedule_has_none(): void
    {
        $this->freezeClock('2026-11-27T10:00:00Z');
        $schedule = $this->service()->create($this->valid(['timezone' => 'UTC', 'local_start_time' => '02:00']), null);
        $this->assertSame('2026-12-01T02:00:00Z', ProtectionTime::iso($schedule->next_run_at));

        $updated = $this->service()->update($schedule, ['local_start_time' => '12:00', 'weekdays' => [5]], null);
        $this->assertSame('2026-11-27T12:00:00Z', ProtectionTime::iso($updated->next_run_at), 'Friday 12:00 is still ahead at 10:00Z today');

        $paused = $this->service()->setEnabled($updated, false, null);
        $this->assertNull($paused->next_run_at);
        $this->assertFalse($paused->enabled);

        $resumed = $this->service()->setEnabled($paused, true, null);
        $this->assertSame('2026-11-27T12:00:00Z', ProtectionTime::iso($resumed->next_run_at));
        $this->assertSame(3, AuditLog::query()->whereIn('action', ['protection.schedule.update'])->count());
    }

    public function test_a_partial_update_keeps_the_other_fields_and_validates_the_result(): void
    {
        $this->freezeClock('2026-11-27T10:00:00Z');
        $schedule = $this->service()->create($this->valid(), null);

        $renamed = $this->service()->update($schedule, ['name' => 'Renamed'], null);
        $this->assertSame('Renamed', $renamed->name);
        $this->assertSame([2, 4], $renamed->weekdays);
        $this->assertSame('Europe/Nicosia', $renamed->timezone);

        $this->expectException(ProtectionException::class);
        $this->service()->update($renamed, ['duration_minutes' => 5], null);
    }

    public function test_a_finished_one_off_schedule_can_still_be_renamed(): void
    {
        $this->freezeClock('2026-11-20T10:00:00Z');
        $schedule = $this->service()->create($this->valid(['recurrence_type' => 'once', 'weekdays' => null, 'start_date' => '2026-11-25', 'timezone' => 'UTC']), null);

        $this->freezeClock('2026-12-01T10:00:00Z'); // the one-off date is now in the past
        $renamed = $this->service()->update($schedule, ['name' => 'Historic run'], null);

        $this->assertSame('Historic run', $renamed->name);
        $this->assertNull($renamed->next_run_at);
    }

    public function test_deleting_a_schedule_skips_its_pending_executions_and_keeps_history(): void
    {
        $this->freezeClock('2026-11-27T10:00:00Z');
        $schedule = $this->service()->create($this->valid(), null);
        $device = $this->makeDevice();
        $pending = MaintenanceExecution::query()->create(['id' => (string) Str::uuid(), 'schedule_id' => $schedule->id, 'device_id' => $device->id, 'maintenance_id' => (string) Str::uuid(), 'status' => 'scheduled', 'window_start' => now(), 'window_end' => now()->addHour()]);
        $done = MaintenanceExecution::query()->create(['id' => (string) Str::uuid(), 'schedule_id' => $schedule->id, 'device_id' => $device->id, 'maintenance_id' => (string) Str::uuid(), 'status' => 'completed', 'window_start' => now()->subDay(), 'window_end' => now()->subDay()->addHour()]);

        $this->service()->delete($schedule, null);

        $this->assertSame(0, MaintenanceSchedule::query()->count());
        $this->assertSame('skipped', $pending->fresh()->status);
        $this->assertSame('schedule_deleted', $pending->fresh()->outcome);
        $this->assertSame('completed', $done->fresh()->status);
        $this->assertTrue(AuditLog::query()->where('action', 'protection.schedule.delete')->exists());
    }

    public function test_preview_lists_upcoming_runs_with_their_windows(): void
    {
        $this->freezeClock('2026-11-27T10:00:00Z');

        $preview = $this->service()->preview($this->valid(['timezone' => 'UTC', 'weekdays' => [1, 3], 'local_start_time' => '22:00', 'duration_minutes' => 90]), 3, CarbonImmutable::parse('2026-11-27T10:00:00Z'));

        $this->assertCount(3, $preview);
        $this->assertSame('2026-11-30T22:00:00Z', $preview[0]['starts_at']);
        $this->assertSame('2026-11-30T23:30:00Z', $preview[0]['ends_at']);
        $this->assertSame('2026-12-02T22:00:00Z', $preview[1]['starts_at']);
        $this->assertStringStartsWith('2026-11-30 22:00', $preview[0]['local_start']);

        $this->expectException(ProtectionException::class);
        $this->service()->preview(['recurrence_type' => 'weekly', 'weekdays' => [], 'start_date' => '2026-11-01', 'local_start_time' => '02:00', 'timezone' => 'UTC', 'duration_minutes' => 60]);
    }

    public function test_approved_scripts_are_accepted_as_tasks(): void
    {
        $this->freezeClock('2026-11-27T10:00:00Z');
        $script = 'Get-Date';
        ControlPlaneSetting::query()->updateOrCreate(['key' => 'scripts.allowed_sha256'], ['value' => ['value' => [hash('sha256', $script)]]]);

        $schedule = $this->service()->create($this->valid(['tasks' => [['type' => 'script', 'script' => $script, 'run_as' => 'system', 'timeout_seconds' => 120, 'continue_on_error' => true]]]), null);

        $this->assertSame('script', $schedule->tasks[0]['type']);
        $this->assertTrue($schedule->tasks[0]['continue_on_error']);
    }

    // ------------------------------------------------------------------------------------------------
    // Blackout periods
    // ------------------------------------------------------------------------------------------------

    public function test_blackout_periods_are_validated_and_audited(): void
    {
        $service = app(BlackoutService::class);
        $user = $this->makeUser(['protection.manage']);

        $blackout = $service->create(['name' => 'Exams', 'starts_at' => '2026-12-01T06:00:00Z', 'ends_at' => '2026-12-05T18:00:00Z', 'reason' => 'Finals'], $user->id);

        $this->assertSame('all', $blackout->target_type);
        $this->assertSame('2026-12-01T06:00:00Z', ProtectionTime::iso($blackout->starts_at));
        $this->assertSame('Finals', $blackout->reason);
        $this->assertTrue(AuditLog::query()->where('action', 'protection.blackout.create')->exists());

        foreach ([
            ['name' => '', 'starts_at' => '2026-12-01T06:00:00Z', 'ends_at' => '2026-12-02T06:00:00Z'],
            ['name' => 'x', 'starts_at' => 'tomorrow-ish', 'ends_at' => '2026-12-02T06:00:00Z'],
            ['name' => 'x', 'starts_at' => '2026-12-02T06:00:00Z', 'ends_at' => '2026-12-01T06:00:00Z'],
            ['name' => 'x', 'starts_at' => '2026-12-01T06:00:00Z', 'ends_at' => '2026-12-01T06:00:00Z'],
            ['name' => 'x', 'starts_at' => '2026-12-01T06:00:00Z', 'ends_at' => '2028-12-01T06:00:00Z'],
            ['name' => 'x', 'starts_at' => '2026-12-01T06:00:00Z', 'ends_at' => '2026-12-02T06:00:00Z', 'target_type' => 'group'],
            ['name' => 'x', 'starts_at' => '2026-12-01T06:00:00Z', 'ends_at' => '2026-12-02T06:00:00Z', 'target_type' => 'device', 'target_id' => '00000000-0000-4000-8000-000000000000'],
        ] as $invalid) {
            try {
                $service->create($invalid, null);
                $this->fail('Expected rejection of '.json_encode($invalid));
            } catch (ProtectionException $e) {
                $this->assertSame('validation_failed', $e->errorCode);
            }
        }
        $this->assertSame(1, \App\Models\ProtectionBlackoutPeriod::query()->count());
    }

    public function test_blackout_times_with_offsets_are_stored_as_the_same_instant(): void
    {
        $service = app(BlackoutService::class);

        $blackout = $service->create(['name' => 'Exam', 'starts_at' => '2026-12-01T09:00:00+02:00', 'ends_at' => '2026-12-01T17:00:00+02:00'], null);

        $this->assertSame('2026-12-01T07:00:00Z', ProtectionTime::iso($blackout->fresh()->starts_at));
        $this->assertSame('2026-12-01T15:00:00Z', ProtectionTime::iso($blackout->fresh()->ends_at));
    }

    public function test_blackout_overlap_uses_exclusive_boundaries_and_target_rules(): void
    {
        $service = app(BlackoutService::class);
        $device = $this->makeDevice();
        $other = $this->makeDevice();
        $group = $this->makeGroup([$device->id]);
        $all = $service->create(['name' => 'All', 'starts_at' => '2026-12-01T10:00:00Z', 'ends_at' => '2026-12-01T12:00:00Z'], null);
        $forGroup = $service->create(['name' => 'Group', 'starts_at' => '2026-12-01T20:00:00Z', 'ends_at' => '2026-12-01T22:00:00Z', 'target_type' => 'group', 'target_id' => $group->id], null);
        $forDevice = $service->create(['name' => 'Device', 'starts_at' => '2026-12-02T20:00:00Z', 'ends_at' => '2026-12-02T22:00:00Z', 'target_type' => 'device', 'target_id' => $other->id], null);
        $t = fn (string $iso) => CarbonImmutable::parse($iso, 'UTC');

        // Overlap of the window and the blackout is required; touching ends do not count.
        $this->assertNull($service->firstBlocking($t('2026-12-01T08:00:00Z'), $t('2026-12-01T10:00:00Z'), $device->id, [$group->id]));
        $this->assertNull($service->firstBlocking($t('2026-12-01T12:00:00Z'), $t('2026-12-01T14:00:00Z'), $device->id, [$group->id]));
        $this->assertSame($all->id, $service->firstBlocking($t('2026-12-01T09:59:00Z'), $t('2026-12-01T10:01:00Z'), $device->id, [])->id);
        $this->assertSame($all->id, $service->firstBlocking($t('2026-12-01T10:30:00Z'), $t('2026-12-01T11:00:00Z'), $device->id, [])->id, 'window inside the blackout');
        $this->assertSame($all->id, $service->firstBlocking($t('2026-12-01T09:00:00Z'), $t('2026-12-01T13:00:00Z'), $device->id, [])->id, 'blackout inside the window');

        // Targets.
        $this->assertSame($forGroup->id, $service->firstBlocking($t('2026-12-01T21:00:00Z'), $t('2026-12-01T21:30:00Z'), $device->id, [$group->id])->id);
        $this->assertNull($service->firstBlocking($t('2026-12-01T21:00:00Z'), $t('2026-12-01T21:30:00Z'), $other->id, []), 'not a member of the group');
        $this->assertSame($forDevice->id, $service->firstBlocking($t('2026-12-02T21:00:00Z'), $t('2026-12-02T21:30:00Z'), $other->id, [])->id);
        $this->assertNull($service->firstBlocking($t('2026-12-02T21:00:00Z'), $t('2026-12-02T21:30:00Z'), $device->id, [$group->id]));
    }
}
