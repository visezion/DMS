<?php

namespace Tests\Feature\Protection;

use App\Models\ControlPlaneSetting;
use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\MaintenanceExecution;
use App\Models\MaintenanceSchedule;
use App\Models\PackageFile;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\ProtectionBlackoutPeriod;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEvent;
use App\Services\Protection\Maintenance\BlackoutService;
use App\Services\Protection\Maintenance\MaintenanceDispatcher;
use App\Services\Protection\Maintenance\MaintenanceScheduleService;
use App\Services\Protection\ProtectionSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class MaintenanceDispatcherTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    /**
     * Moves the clock. Unless told otherwise the managed agents keep checking in (every device is seen "now").
     */
    private function at(string $isoUtc, bool $agentsOnline = true): CarbonImmutable
    {
        $time = CarbonImmutable::parse($isoUtc, 'UTC');
        // Test time must carry the application timezone (like the real clock): Eloquent re-parses stored wall-clock
        // strings in the timezone of the mocked "now".
        $this->travelTo($time->setTimezone((string) config('app.timezone')));
        if ($agentsOnline) {
            Device::query()->update(['last_seen_at' => now()]);
        }

        return $time;
    }

    private function dispatcher(): MaintenanceDispatcher
    {
        return app(MaintenanceDispatcher::class);
    }

    private function protectedDevice(array $overrides = [], array $stateOverrides = []): Device
    {
        $device = $this->makeDevice($overrides);
        DeviceProtectionState::query()->create(array_merge([
            'id' => (string) Str::uuid(),
            'device_id' => $device->id,
            'engine_installed' => true,
            'engine_version' => '0.1.0',
            'effective_state' => 'protected',
            'display_status' => 'protected',
            'reported_at' => now(),
        ], $stateOverrides));

        return $device;
    }

    /**
     * @param  array<string,mixed>  $overrides
     */
    private function schedule(string $targetType, ?string $targetId, array $overrides = []): MaintenanceSchedule
    {
        return app(MaintenanceScheduleService::class)->create(array_merge([
            'name' => 'Nightly patching',
            'target_type' => $targetType,
            'target_id' => $targetId,
            'recurrence_type' => 'daily',
            'start_date' => '2026-11-01',
            'local_start_time' => '02:00',
            'timezone' => 'UTC',
            'duration_minutes' => 120,
            'tasks' => [['type' => 'inventory']],
        ], $overrides), null);
    }

    private function executionsOf(MaintenanceSchedule $schedule): \Illuminate\Support\Collection
    {
        return MaintenanceExecution::query()->where('schedule_id', $schedule->id)->orderBy('created_at')->get();
    }

    // ------------------------------------------------------------------------------------------------
    // Opening and dispatching a window
    // ------------------------------------------------------------------------------------------------

    public function test_a_due_schedule_dispatches_a_maintenance_job_with_the_contract_payload(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $schedule = $this->schedule('device', $device->id, ['restart_delay_seconds' => 90, 'lock_users' => false, 'require_no_users' => true, 'notify' => ['title' => 'Patching', 'message' => 'Restart soon']]);
        $this->assertSame('2026-11-27T02:00:00Z', \App\Services\Protection\ProtectionTime::iso($schedule->next_run_at));

        $this->at('2026-11-27T01:59:59Z');
        $idle = $this->dispatcher()->run();
        $this->assertSame(0, $idle['windows_opened']);
        $this->assertSame(0, MaintenanceExecution::query()->count());

        $this->at('2026-11-27T02:00:00Z');
        $stats = $this->dispatcher()->run();

        $this->assertSame(1, $stats['windows_opened']);
        $this->assertSame(1, $stats['dispatched']);

        $execution = $this->executionsOf($schedule)->sole();
        $this->assertSame('dispatched', $execution->status);
        $this->assertSame($device->id, $execution->device_id);
        $this->assertSame('2026-11-27T02:00:00Z', \App\Services\Protection\ProtectionTime::iso($execution->window_start));
        $this->assertSame('2026-11-27T04:00:00Z', \App\Services\Protection\ProtectionTime::iso($execution->window_end));

        $command = ProtectionCommand::query()->findOrFail($execution->protection_command_id);
        $this->assertSame('maintenance', $command->action);
        $this->assertSame('system', $command->origin);
        $this->assertSame('queued', $command->status);
        $this->assertSame('Scheduled maintenance: Nightly patching', $command->reason);
        $this->assertSame($execution->job_run_id, $command->job_run_id);

        $job = DmsJob::query()->findOrFail($execution->job_id);
        $this->assertSame('protection_maintenance', $job->job_type);
        $this->assertSame($device->id, $job->target_id);
        $this->assertSame('2026-11-27T04:00:00Z', \App\Services\Protection\ProtectionTime::iso($job->expires_at), 'the job expires at the window end');
        $this->assertSame('pending', JobRun::query()->findOrFail($execution->job_run_id)->status);

        $payload = $job->payload;
        $this->assertSame($execution->maintenance_id, $payload['maintenance_id']);
        $this->assertSame($command->id, $payload['command_id']);
        $this->assertSame(118, $payload['duration_minutes'], '120 minute window minus the 2 minute delivery margin');
        $this->assertFalse($payload['lock_users']);
        $this->assertTrue($payload['require_no_users']);
        $this->assertSame(90, $payload['restart_delay_seconds']);
        $this->assertSame(['title' => 'Patching', 'message' => 'Restart soon'], $payload['notify']);
        $this->assertSame('refreeze', $payload['on_failure']);
        $this->assertCount(1, $payload['tasks']);
        $this->assertSame('reconcile_software_inventory', $payload['tasks'][0]['job_type']);
        $this->assertSame(['reason' => 'protection_maintenance'], $payload['tasks'][0]['payload'], 'task payloads are never empty: an empty PHP array would be sent as [] where the agent expects an object');
        $this->assertFalse($payload['tasks'][0]['continue_on_error']);

        $schedule->refresh();
        $this->assertSame('2026-11-27T02:00:00Z', \App\Services\Protection\ProtectionTime::iso($schedule->last_run_at));
        $this->assertSame('2026-11-28T02:00:00Z', \App\Services\Protection\ProtectionTime::iso($schedule->next_run_at));
        $this->assertTrue(ProtectionEvent::query()->where('device_id', $device->id)->where('type', 'maintenance_dispatched')->exists());
    }

    public function test_cancelling_the_command_marks_its_maintenance_run_cancelled(): void
    {
        // GUI test: a cancelled maintenance command stayed "dispatched" in the run history and the reports.
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $schedule = $this->schedule('device', $device->id);
        $this->at('2026-11-27T02:00:00Z');
        $this->dispatcher()->run();
        $execution = $this->executionsOf($schedule)->sole();

        app(\App\Services\Protection\ProtectionCommandService::class)->cancel(ProtectionCommand::query()->findOrFail($execution->protection_command_id), null);

        $this->assertSame('cancelled', $execution->refresh()->status);
        $this->assertSame('cancelled', $execution->outcome);
    }

    public function test_the_payload_is_the_existing_package_payload_with_a_fresh_signed_link(): void
    {
        config(['app.url' => 'https://dms.school.example']);
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $package = PackageModel::query()->create(['id' => (string) Str::uuid(), 'name' => 'Office', 'slug' => 'office', 'package_type' => 'msi', 'is_active' => true]);
        $version = PackageVersion::query()->create(['id' => (string) Str::uuid(), 'package_id' => $package->id, 'version' => '1.0', 'channel' => 'stable', 'install_args' => ['msi_args' => '/qn ALLUSERS=1'], 'detection_rules' => ['type' => 'product_code', 'product_code' => '{ABC}']]);
        PackageFile::query()->create(['id' => (string) Str::uuid(), 'package_version_id' => $version->id, 'file_name' => 'office.msi', 'source_uri' => 'uploaded://package-artifacts/office.msi', 'size_bytes' => 100, 'sha256' => str_repeat('b', 64), 'signature_metadata' => ['storage_path' => 'package-artifacts/office.msi']]);
        $this->schedule('device', $device->id, ['tasks' => [
            ['type' => 'package', 'package_version_id' => $version->id, 'action' => 'install', 'continue_on_error' => true],
        ]]);

        $this->at('2026-11-27T02:00:00Z');
        $this->dispatcher()->run();

        $task = DmsJob::query()->where('job_type', 'protection_maintenance')->firstOrFail()->payload['tasks'][0];
        $this->assertSame('install_msi', $task['job_type']);
        $this->assertTrue($task['continue_on_error']);
        $this->assertSame($package->id, $task['payload']['package_id']);
        $this->assertSame($version->id, $task['payload']['package_version_id']);
        $this->assertSame('/qn ALLUSERS=1', $task['payload']['msi_args']);
        $this->assertSame(str_repeat('b', 64), $task['payload']['sha256']);
        $this->assertSame('office.msi', $task['payload']['file_name']);
        $this->assertSame(['type' => 'product_code', 'product_code' => '{ABC}'], $task['payload']['detection']);
        $this->assertStringStartsWith('https://dms.school.example/packages/files/', $task['payload']['download_url']);
        $this->assertStringContainsString('signature=', $task['payload']['download_url']);
    }

    public function test_approved_scripts_become_run_command_tasks_with_their_hash(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $script = 'Write-Output "cleanup"';
        ControlPlaneSetting::query()->updateOrCreate(['key' => 'scripts.allowed_sha256'], ['value' => ['value' => [hash('sha256', $script)]]]);
        $this->schedule('device', $device->id, ['tasks' => [['type' => 'script', 'script' => $script, 'run_as' => 'system', 'timeout_seconds' => 600]]]);

        $this->at('2026-11-27T02:00:00Z');
        $this->dispatcher()->run();

        $task = DmsJob::query()->where('job_type', 'protection_maintenance')->firstOrFail()->payload['tasks'][0];
        $this->assertSame('run_command', $task['job_type']);
        $this->assertSame($script, $task['payload']['script']);
        $this->assertSame(hash('sha256', $script), $task['payload']['script_sha256']);
        $this->assertSame('system', $task['payload']['run_as']);
        $this->assertSame(600, $task['payload']['timeout_seconds']);
    }

    public function test_running_the_tick_twice_never_duplicates_work(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $schedule = $this->schedule('device', $device->id);

        $this->at('2026-11-27T02:00:00Z');
        $this->dispatcher()->run();
        $second = $this->dispatcher()->run();

        $this->assertSame(0, $second['windows_opened']);
        $this->assertSame(0, $second['dispatched']);
        $this->assertSame(1, $this->executionsOf($schedule)->count());
        $this->assertSame(1, DmsJob::query()->where('job_type', 'protection_maintenance')->count());
        $this->assertSame(1, ProtectionCommand::query()->where('action', 'maintenance')->count());
    }

    public function test_the_artisan_command_runs_a_tick_and_reports_it(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $schedule = $this->schedule('device', $device->id);

        $this->at('2026-11-27T02:00:00Z');
        $this->artisan('dms:protection:dispatch-maintenance', ['--now' => '2026-11-27T02:00:00Z'])
            ->expectsOutputToContain('windows opened: 1')
            ->expectsOutputToContain('dispatched: 1')
            ->assertExitCode(0);

        $this->assertSame(1, $this->executionsOf($schedule)->count());
        $this->artisan('dms:protection:dispatch-maintenance', ['--now' => 'not a date'])->assertExitCode(2);
    }

    // ------------------------------------------------------------------------------------------------
    // Concurrency
    // ------------------------------------------------------------------------------------------------

    public function test_dispatch_is_limited_to_max_concurrency_and_continues_in_waves(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $devices = collect(range(1, 5))->map(fn () => $this->protectedDevice());
        $group = $this->makeGroup($devices->pluck('id')->all());
        $schedule = $this->schedule('group', $group->id, ['max_concurrency' => 2]);

        $this->at('2026-11-27T02:00:00Z');
        $first = $this->dispatcher()->run();
        $this->assertSame(2, $first['dispatched']);
        $this->assertSame(2, MaintenanceExecution::query()->where('status', 'dispatched')->count());
        $this->assertSame(3, MaintenanceExecution::query()->where('status', 'scheduled')->count());

        // Nothing frees up: the next ticks must not exceed the cap.
        $this->at('2026-11-27T02:01:00Z');
        $this->assertSame(0, $this->dispatcher()->run()['dispatched']);

        // Two devices finish; the next wave starts exactly two more.
        MaintenanceExecution::query()->where('status', 'dispatched')->update(['status' => 'completed', 'finished_at' => now()]);
        $this->at('2026-11-27T02:20:00Z');
        $second = $this->dispatcher()->run();
        $this->assertSame(2, $second['dispatched']);
        $this->assertSame(1, MaintenanceExecution::query()->where('status', 'scheduled')->count());

        // Completed + running never exceed the cap at any one time.
        $this->assertLessThanOrEqual(2, MaintenanceExecution::query()->whereIn('status', ['dispatched', 'running'])->count());

        // The last device never got a slot before the window ended: it is skipped, not run late.
        $this->at('2026-11-27T04:00:00Z');
        $end = $this->dispatcher()->run();
        $this->assertSame(1, $end['windows_ended']);
        $leftover = MaintenanceExecution::query()->where('outcome', 'window_ended')->sole();
        $this->assertSame('skipped', $leftover->status);
        $this->assertTrue(ProtectionEvent::query()->where('device_id', $leftover->device_id)->where('type', 'maintenance_skipped')->exists());
    }

    public function test_the_global_maintenance_concurrency_setting_caps_all_schedules_together(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        app(ProtectionSettings::class)->update(['max_maintenance_concurrency' => 1], null);
        $a = $this->protectedDevice();
        $b = $this->protectedDevice();
        $this->schedule('device', $a->id, ['name' => 'A']);
        $this->schedule('device', $b->id, ['name' => 'B']);

        $this->at('2026-11-27T02:00:00Z');
        $stats = $this->dispatcher()->run();

        $this->assertSame(2, $stats['windows_opened']);
        $this->assertSame(1, $stats['dispatched'], 'only one maintenance may be in flight across schedules');
        $this->assertSame(1, MaintenanceExecution::query()->where('status', 'scheduled')->count());
    }

    public function test_a_device_never_runs_two_maintenances_at_once(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $this->schedule('device', $device->id, ['name' => 'A']);
        $this->schedule('device', $device->id, ['name' => 'B']);

        $this->at('2026-11-27T02:00:00Z');
        $stats = $this->dispatcher()->run();

        $this->assertSame(1, $stats['dispatched']);
        $this->assertSame(1, MaintenanceExecution::query()->where('status', 'dispatched')->count());
        $this->assertSame(1, MaintenanceExecution::query()->where('status', 'scheduled')->count());
    }

    // ------------------------------------------------------------------------------------------------
    // Blackout periods
    // ------------------------------------------------------------------------------------------------

    private function blackout(string $start, string $end, string $targetType = 'all', ?string $targetId = null): ProtectionBlackoutPeriod
    {
        return app(BlackoutService::class)->create([
            'name' => 'Exam week', 'starts_at' => $start, 'ends_at' => $end, 'target_type' => $targetType, 'target_id' => $targetId, 'reason' => 'Final exams',
        ], null);
    }

    public function test_a_blackout_overlapping_the_window_blocks_dispatch_and_records_an_event(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $schedule = $this->schedule('device', $device->id);
        $blackout = $this->blackout('2026-11-27T00:00:00Z', '2026-11-27T02:30:00Z');

        $this->at('2026-11-27T02:00:00Z');
        $stats = $this->dispatcher()->run();

        $this->assertSame(0, $stats['dispatched']);
        $this->assertSame(1, $stats['skipped']);
        $execution = $this->executionsOf($schedule)->sole();
        $this->assertSame('skipped', $execution->status);
        $this->assertSame('blackout', $execution->outcome);
        $this->assertSame($blackout->id, $execution->details['blackout_id']);
        $this->assertSame(0, DmsJob::query()->where('job_type', 'protection_maintenance')->count());
        $event = ProtectionEvent::query()->where('device_id', $device->id)->where('type', 'maintenance_blocked')->firstOrFail();
        $this->assertSame($blackout->id, $event->details['blackout_id']);
        $this->assertSame('2026-11-28T02:00:00Z', \App\Services\Protection\ProtectionTime::iso($schedule->fresh()->next_run_at), 'the schedule moves on to its next occurrence');
    }

    public function test_blackout_boundaries_are_exclusive(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $this->schedule('device', $device->id);
        // Ends exactly when the window starts, and starts exactly when it ends: no overlap either way.
        $this->blackout('2026-11-26T20:00:00Z', '2026-11-27T02:00:00Z');
        $this->blackout('2026-11-27T04:00:00Z', '2026-11-27T08:00:00Z');

        $this->at('2026-11-27T02:00:00Z');
        $this->assertSame(1, $this->dispatcher()->run()['dispatched']);
    }

    public function test_a_blackout_targeting_a_group_only_blocks_its_members(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $blocked = $this->protectedDevice();
        $free = $this->protectedDevice();
        $group = $this->makeGroup([$blocked->id]);
        $schedule = $this->schedule('all', null);
        $this->blackout('2026-11-27T00:00:00Z', '2026-11-27T05:00:00Z', 'group', $group->id);

        $this->at('2026-11-27T02:00:00Z');
        $this->dispatcher()->run();

        $byDevice = $this->executionsOf($schedule)->keyBy('device_id');
        $this->assertSame('blackout', $byDevice[$blocked->id]->outcome);
        $this->assertSame('dispatched', $byDevice[$free->id]->status);
    }

    public function test_a_blackout_that_starts_during_the_window_stops_later_waves(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $devices = collect(range(1, 3))->map(fn () => $this->protectedDevice());
        $group = $this->makeGroup($devices->pluck('id')->all());
        $schedule = $this->schedule('group', $group->id, ['max_concurrency' => 1]);

        $this->at('2026-11-27T02:00:00Z');
        $this->assertSame(1, $this->dispatcher()->run()['dispatched']);

        // An exam is added later: it starts at 02:40, inside the window that is still open.
        $this->blackout('2026-11-27T02:40:00Z', '2026-11-27T03:30:00Z');
        MaintenanceExecution::query()->where('status', 'dispatched')->update(['status' => 'completed', 'finished_at' => now()]);

        $this->at('2026-11-27T02:20:00Z');
        $stats = $this->dispatcher()->run();

        $this->assertSame(0, $stats['dispatched'], 'a run starting now would run into the blackout');
        $this->assertSame(2, $stats['skipped'], 'both remaining devices are blocked, none is started');
        $this->assertSame('blackout', MaintenanceExecution::query()->where('outcome', 'blackout')->firstOrFail()->outcome);
    }

    public function test_disabled_blackouts_are_ignored(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $this->schedule('device', $device->id);
        $blackout = $this->blackout('2026-11-27T00:00:00Z', '2026-11-27T05:00:00Z');
        app(BlackoutService::class)->update($blackout, ['enabled' => false], null);

        $this->at('2026-11-27T02:00:00Z');
        $this->assertSame(1, $this->dispatcher()->run()['dispatched']);
    }

    // ------------------------------------------------------------------------------------------------
    // Missed windows, offline devices, eligibility
    // ------------------------------------------------------------------------------------------------

    public function test_a_missed_window_is_skipped_with_an_event_and_never_run_late(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $schedule = $this->schedule('device', $device->id);

        // The scheduler was down; it wakes up at 05:00, after the 02:00-04:00 window.
        $this->at('2026-11-27T05:00:00Z');
        $device->forceFill(['last_seen_at' => now()])->save();
        $stats = $this->dispatcher()->run();

        $this->assertSame(0, $stats['dispatched']);
        $this->assertSame(1, $stats['windows_missed']);
        $execution = $this->executionsOf($schedule)->sole();
        $this->assertSame('skipped', $execution->status);
        $this->assertSame('window_missed', $execution->outcome);
        $this->assertSame(0, DmsJob::query()->where('job_type', 'protection_maintenance')->count());
        $event = ProtectionEvent::query()->where('device_id', $device->id)->where('type', 'maintenance_window_missed')->firstOrFail();
        $this->assertSame('warning', $event->severity);
        $schedule->refresh();
        $this->assertSame('missed', $schedule->last_run_status);
        $this->assertSame('2026-11-28T02:00:00Z', \App\Services\Protection\ProtectionTime::iso($schedule->next_run_at));
    }

    public function test_several_missed_occurrences_are_caught_up_in_one_tick_without_running_any_late(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $schedule = $this->schedule('device', $device->id);

        $this->at('2026-11-30T10:00:00Z');
        $device->forceFill(['last_seen_at' => now()])->save();
        $stats = $this->dispatcher()->run();

        $this->assertSame(4, $stats['windows_missed'], '27th, 28th, 29th and 30th');
        $this->assertSame(0, $stats['dispatched']);
        $this->assertSame('2026-12-01T02:00:00Z', \App\Services\Protection\ProtectionTime::iso($schedule->fresh()->next_run_at));
    }

    public function test_offline_devices_wait_in_the_queue_and_start_when_they_come_online_inside_the_window(): void
    {
        $this->at('2026-11-27T01:00:00Z', false);
        $device = $this->protectedDevice(['last_seen_at' => now()->subHours(5)]);
        $schedule = $this->schedule('device', $device->id);

        $this->at('2026-11-27T02:00:00Z', false);
        $first = $this->dispatcher()->run();
        $this->assertSame(1, $first['windows_opened']);
        $this->assertSame(0, $first['dispatched']);
        $this->assertSame('scheduled', $this->executionsOf($schedule)->sole()->status);

        $this->at('2026-11-27T02:30:00Z', false);
        $device->forceFill(['last_seen_at' => now()])->save();
        $second = $this->dispatcher()->run();

        $this->assertSame(1, $second['dispatched']);
        $execution = $this->executionsOf($schedule)->sole();
        $this->assertSame('dispatched', $execution->status);
        $payload = DmsJob::query()->findOrFail($execution->job_id)->payload;
        $this->assertSame(88, $payload['duration_minutes'], 'only 90 minutes remain, minus the delivery margin: maintenance never runs past the window');
    }

    public function test_a_device_that_stays_offline_is_skipped_when_the_window_ends(): void
    {
        $this->at('2026-11-27T01:00:00Z', false);
        $device = $this->protectedDevice(['last_seen_at' => now()->subDay()]);
        $schedule = $this->schedule('device', $device->id);

        $this->at('2026-11-27T02:00:00Z', false);
        $this->dispatcher()->run();
        $this->at('2026-11-27T04:00:00Z', false);
        $stats = $this->dispatcher()->run();

        $this->assertSame(1, $stats['windows_ended']);
        $this->assertSame('window_ended', $this->executionsOf($schedule)->sole()->outcome);
    }

    public function test_devices_that_cannot_be_maintained_are_skipped_with_a_reason(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $good = $this->protectedDevice();
        $noEngine = $this->protectedDevice([], ['engine_installed' => false, 'engine_version' => null]);
        $unsupported = $this->protectedDevice([], ['effective_state' => 'unsupported', 'display_status' => 'unsupported']);
        $neverReported = $this->makeDevice();
        $group = $this->makeGroup([$good->id, $noEngine->id, $unsupported->id, $neverReported->id]);
        $schedule = $this->schedule('group', $group->id);

        $this->at('2026-11-27T02:00:00Z');
        $stats = $this->dispatcher()->run();

        $byDevice = $this->executionsOf($schedule)->keyBy('device_id');
        $this->assertSame('dispatched', $byDevice[$good->id]->status);
        $this->assertSame('engine_not_installed', $byDevice[$noEngine->id]->outcome);
        $this->assertSame('unsupported', $byDevice[$unsupported->id]->outcome);
        $this->assertSame('no_protection_report', $byDevice[$neverReported->id]->outcome);
        $this->assertSame(3, $stats['skipped']);
    }

    public function test_too_little_time_left_in_the_window_skips_instead_of_starting_a_doomed_run(): void
    {
        $this->at('2026-11-27T01:00:00Z', false);
        $device = $this->protectedDevice(['last_seen_at' => now()->subDay()]);
        $schedule = $this->schedule('device', $device->id);
        $this->at('2026-11-27T02:00:00Z', false);
        $this->dispatcher()->run();

        $this->at('2026-11-27T03:50:00Z', false); // 10 minutes left
        $device->forceFill(['last_seen_at' => now()])->save();
        $stats = $this->dispatcher()->run();

        $this->assertSame(0, $stats['dispatched']);
        $this->assertSame('window_too_short', $this->executionsOf($schedule)->sole()->outcome);
    }

    public function test_the_kill_switch_pauses_dispatch_without_losing_the_window(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $schedule = $this->schedule('device', $device->id);
        ControlPlaneSetting::query()->updateOrCreate(['key' => 'jobs.kill_switch'], ['value' => ['value' => true]]);

        $this->at('2026-11-27T02:00:00Z');
        $paused = $this->dispatcher()->run();
        $this->assertSame(0, $paused['dispatched']);
        $this->assertSame('scheduled', $this->executionsOf($schedule)->sole()->status);

        ControlPlaneSetting::query()->updateOrCreate(['key' => 'jobs.kill_switch'], ['value' => ['value' => false]]);
        $this->at('2026-11-27T02:05:00Z');
        $this->assertSame(1, $this->dispatcher()->run()['dispatched']);
    }

    public function test_once_schedules_run_once_and_disabled_schedules_never(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $once = $this->schedule('device', $device->id, ['name' => 'One off', 'recurrence_type' => 'once', 'start_date' => '2026-11-27', 'local_start_time' => '02:00']);
        $disabled = $this->schedule('device', $this->protectedDevice()->id, ['name' => 'Paused', 'enabled' => false]);
        $this->assertNull($disabled->next_run_at);

        $this->at('2026-11-27T02:00:00Z');
        $this->dispatcher()->run();

        $this->assertSame(1, $this->executionsOf($once)->count());
        $this->assertNull($once->fresh()->next_run_at, 'a one-time schedule has no next run after it fired');
        $this->assertSame(0, $this->executionsOf($disabled)->count());

        $this->at('2026-11-28T02:00:00Z');
        $this->dispatcher()->run();
        $this->assertSame(1, $this->executionsOf($once)->count());
    }

    public function test_running_executions_time_out_only_after_the_grace_period(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $schedule = $this->schedule('device', $device->id);
        $this->at('2026-11-27T02:00:00Z');
        $this->dispatcher()->run();
        MaintenanceExecution::query()->where('schedule_id', $schedule->id)->update(['status' => 'running', 'started_at' => now()]);

        $this->at('2026-11-27T04:20:00Z'); // 20 minutes after the window: still within the 30 minute grace
        $this->assertSame(0, $this->dispatcher()->run(housekeeping: false)['timed_out']);
        $this->assertSame('running', $this->executionsOf($schedule)->sole()->status);

        $this->at('2026-11-27T04:31:00Z');
        $this->assertSame(1, $this->dispatcher()->run(housekeeping: false)['timed_out']);
        $execution = $this->executionsOf($schedule)->sole();
        $this->assertSame('timed_out', $execution->status);
        $this->assertSame('no_result', $execution->outcome);
    }

    public function test_dispatched_jobs_that_were_never_picked_up_expire_at_the_window_end(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $schedule = $this->schedule('device', $device->id);
        $this->at('2026-11-27T02:00:00Z');
        $this->dispatcher()->run();

        $this->at('2026-11-27T04:00:01Z');
        $stats = $this->dispatcher()->run();

        $this->assertSame(1, $stats['commands_expired']);
        $execution = $this->executionsOf($schedule)->sole();
        $this->assertSame('skipped', $execution->status);
        $this->assertSame('expired', $execution->outcome);
        $this->assertSame('expired', ProtectionCommand::query()->findOrFail($execution->protection_command_id)->status);
    }

    public function test_a_schedule_with_an_invalid_task_fails_the_execution_with_a_reason_instead_of_crashing(): void
    {
        $this->at('2026-11-27T01:00:00Z');
        $device = $this->protectedDevice();
        $script = 'Write-Output ok';
        ControlPlaneSetting::query()->updateOrCreate(['key' => 'scripts.allowed_sha256'], ['value' => ['value' => [hash('sha256', $script)]]]);
        $schedule = $this->schedule('device', $device->id, ['tasks' => [['type' => 'script', 'script' => $script]]]);
        // The script is un-approved afterwards.
        ControlPlaneSetting::query()->updateOrCreate(['key' => 'scripts.allowed_sha256'], ['value' => ['value' => []]]);

        $this->at('2026-11-27T02:00:00Z');
        $stats = $this->dispatcher()->run();

        $this->assertSame(1, $stats['failed']);
        $execution = $this->executionsOf($schedule)->sole();
        $this->assertSame('failed', $execution->status);
        $this->assertSame('dispatch_rejected', $execution->outcome);
        $this->assertStringContainsString('not approved', json_encode($execution->details));
        $this->assertSame(0, DmsJob::query()->where('job_type', 'protection_maintenance')->count());
    }
}
