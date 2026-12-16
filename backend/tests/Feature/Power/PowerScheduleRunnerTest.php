<?php

namespace Tests\Feature\Power;

use App\Models\Classroom\ClassroomRoom;
use App\Models\Classroom\ClassroomRoomDevice;
use App\Models\Classroom\ClassroomRun;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\MaintenanceExecution;
use App\Models\Patch\PatchRunDevice;
use App\Models\Power\PowerSchedule;
use App\Models\Power\PowerScheduleRun;
use App\Models\ProtectionBlackoutPeriod;
use App\Models\ProtectionCommand;
use App\Services\Power\PowerEnergyEstimator;
use App\Services\Power\PowerScheduleRunner;
use App\Services\Power\PowerScheduleService;
use App\Services\Power\PowerSettings;
use App\Services\Power\PowerTargets;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** The tick: due actions run once, shutdowns spare busy and signed-in PCs, wake-ups go through a relay, the outcome per PC is recorded. */
class PowerScheduleRunnerTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private const MONDAY_21_ISTANBUL = '2027-03-01 18:00:30'; // UTC

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(CarbonImmutable::parse(self::MONDAY_21_ISTANBUL.' UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<string,mixed> $over */
    private function schedule(array $groupIds, array $deviceIds = [], array $over = []): PowerSchedule
    {
        $svc = app(PowerScheduleService::class);
        $data = $svc->validated($over + [
            'name' => 'Lab '.Str::random(5), 'days' => [1, 2, 3, 4, 5], 'wake_at' => '07:30', 'shutdown_at' => '21:00', 'timezone' => 'Europe/Istanbul',
            'skip_if_signed_in' => true, 'warn_minutes' => 10, 'enabled' => true, 'group_ids' => $groupIds, 'device_ids' => $deviceIds, 'exclude_dates' => [],
        ]);
        $s = $svc->create($data, null);
        $s->forceFill(['armed_at' => CarbonImmutable::parse('2027-01-01 00:00:00 UTC')])->save();

        return $s->refresh();
    }

    private function runner(): PowerScheduleRunner
    {
        return app(PowerScheduleRunner::class);
    }

    /** @return array<string,mixed> */
    private function networkTags(string $ip, string $mac, string $gateway = '192.168.10.1'): array
    {
        return ['inventory' => [
            'network' => ['ip_addresses' => [$ip], 'adapters' => [['name' => 'Ethernet', 'description' => 'Intel', 'status' => 'Up', 'mac' => $mac, 'ips' => [$ip]]]],
            'windows_telemetry' => ['network_telemetry' => ['gateway' => [['NextHop' => $gateway, 'InterfaceAlias' => 'Ethernet']]]],
        ]];
    }

    public function test_the_tick_shuts_down_online_pcs_with_the_safe_payload_and_only_once(): void
    {
        $a = $this->makeDevice();
        $b = $this->makeDevice();
        $s = $this->schedule([$this->makeGroup([$a->id, $b->id])->id]);

        $started = $this->runner()->tick();
        $this->assertCount(1, $started);
        $this->assertSame('shutdown', $started[0]['action']);

        $jobs = DmsJob::query()->where('job_type', 'power_action')->get();
        $this->assertCount(2, $jobs);
        $payload = $jobs->first()->payload;
        $this->assertSame('shutdown', $payload['action']);
        $this->assertTrue($payload['only_if_no_users'], 'a signed-in user is never shut down by default');
        $this->assertSame(60, $payload['delay_seconds'], 'signed-in people are checked on arrival, so the gap after the check stays one minute');
        $this->assertFalse($payload['force']);
        $this->assertStringContainsString('shuts down in 1 minute', $payload['message']);
        $this->assertSame(2, ProtectionCommand::query()->where('action', 'power')->where('origin', 'system')->count());

        // A second tick (and a third, a minute later) changes nothing.
        $this->assertSame([], $this->runner()->tick());
        Carbon::setTestNow(Carbon::now()->addMinute());
        $this->assertSame([], $this->runner()->tick());
        $this->assertSame(1, PowerScheduleRun::query()->count());
        $this->assertSame(2, DmsJob::query()->where('job_type', 'power_action')->count());
        $this->assertSame(2, PowerScheduleRun::query()->first()->sent);
    }

    public function test_signing_users_out_is_only_possible_when_the_box_is_unticked_and_confirmed(): void
    {
        $a = $this->makeDevice();
        $s = $this->schedule([$this->makeGroup([$a->id])->id], [], ['skip_if_signed_in' => false, 'confirm_sign_out' => true, 'warn_minutes' => 0]);
        $this->runner()->tick();
        $payload = DmsJob::query()->where('job_type', 'power_action')->firstOrFail()->payload;
        $this->assertFalse($payload['only_if_no_users']);
        $this->assertSame(0, $payload['delay_seconds']);
        $this->assertStringContainsString('sign out', $payload['message']);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(PowerScheduleService::class)->validated(['name' => 'x', 'days' => [1], 'shutdown_at' => '21:00', 'timezone' => 'UTC', 'warn_minutes' => 5, 'skip_if_signed_in' => false, 'group_ids' => [$this->makeGroup([])->id]]);
    }

    public function test_a_disabled_schedule_a_holiday_and_the_wrong_weekday_do_nothing(): void
    {
        $a = $this->makeDevice();
        $g = $this->makeGroup([$a->id])->id;
        $this->schedule([$g], [], ['enabled' => false]);
        $this->schedule([$g], [], ['exclude_dates' => ['2027-03-01']]);
        $this->schedule([$g], [], ['days' => [2, 3]]);
        $this->assertSame([], $this->runner()->tick());
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_targets_from_groups_and_single_pcs_are_deduplicated(): void
    {
        $a = $this->makeDevice();
        $b = $this->makeDevice();
        $c = $this->makeDevice();
        $g1 = $this->makeGroup([$a->id, $b->id]);
        $g2 = $this->makeGroup([$b->id, $c->id]);
        $s = $this->schedule([$g1->id, $g2->id], [$a->id, $c->id]);
        $ids = app(PowerTargets::class)->deviceIds($s);
        $this->assertCount(3, $ids);
        $this->runner()->tick();
        $this->assertSame(3, DmsJob::query()->where('job_type', 'power_action')->count(), 'each PC gets one command');

        $other = $this->schedule([$g1->id]);
        $overlaps = app(PowerTargets::class)->overlaps(PowerSchedule::query()->get());
        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_keys($overlaps), 'PCs in two schedules are reported');
    }

    public function test_pcs_that_are_offline_or_busy_are_left_alone_and_the_reason_is_recorded(): void
    {
        $online = $this->makeDevice();
        $off = $this->makeDevice(['last_seen_at' => now()->subDay()]);
        $inClass = $this->makeDevice();
        $maintenance = $this->makeDevice();
        $patching = $this->makeDevice();
        $blackout = $this->makeDevice();

        $room = ClassroomRoom::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 9', 'active' => true]);
        ClassroomRoomDevice::query()->create(['id' => (string) Str::uuid(), 'room_id' => $room->id, 'device_id' => $inClass->id, 'seat' => 'S1']);
        ClassroomRun::query()->create(['id' => (string) Str::uuid(), 'session_id' => (string) Str::uuid(), 'room_id' => $room->id, 'title' => 'Class', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(), 'state' => 'active']);
        MaintenanceExecution::query()->create(['id' => (string) Str::uuid(), 'device_id' => $maintenance->id, 'maintenance_id' => (string) Str::uuid(), 'status' => 'running', 'window_start' => now()->subHour(), 'window_end' => now()->addHour()]);
        PatchRunDevice::query()->create(['id' => (string) Str::uuid(), 'run_id' => (string) Str::uuid(), 'device_id' => $patching->id, 'state' => 'installing']);
        ProtectionBlackoutPeriod::query()->create(['id' => (string) Str::uuid(), 'name' => 'Exams', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'target_type' => 'device', 'target_id' => $blackout->id, 'enabled' => true]);

        $s = $this->schedule([$this->makeGroup([$online->id, $off->id, $inClass->id, $maintenance->id, $patching->id, $blackout->id])->id]);
        $this->runner()->tick();

        $run = PowerScheduleRun::query()->firstOrFail();
        $e = $run->entries();
        $this->assertSame('sent', $this->outcomeBase($e[$online->id]['outcome']));
        $this->assertSame('offline', $e[$off->id]['outcome']);
        foreach ([$inClass, $maintenance, $patching, $blackout] as $d) {
            $this->assertSame('skipped_busy', $e[$d->id]['outcome'], $d->hostname);
        }
        $this->assertStringContainsString('room session', $e[$inClass->id]['reason']);
        $this->assertStringContainsString('maintenance', $e[$maintenance->id]['reason']);
        $this->assertSame(1, $run->sent);
        $this->assertSame(4, $run->skipped_busy);
        $this->assertSame(1, $run->offline);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'power_action')->count(), 'only the free PC is told to shut down');
    }

    private function outcomeBase(string $o): string
    {
        return $o === 'confirmed' ? 'sent' : $o;
    }

    public function test_results_update_the_run_signed_in_pcs_are_reported_as_skipped(): void
    {
        $done = $this->makeDevice();
        $busyUser = $this->makeDevice();
        $this->schedule([$this->makeGroup([$done->id, $busyUser->id])->id]);
        $this->runner()->tick();

        ProtectionCommand::query()->where('device_id', $done->id)->update(['status' => 'succeeded', 'finished_at' => now()]);
        ProtectionCommand::query()->where('device_id', $busyUser->id)->update(['status' => 'failed', 'error_code' => 'state_conflict', 'finished_at' => now()]);
        $this->runner()->tick();

        $run = PowerScheduleRun::query()->firstOrFail();
        $this->assertSame('confirmed', $run->entries()[$done->id]['outcome']);
        $this->assertNotEmpty($run->entries()[$done->id]['down_at']);
        $this->assertSame('skipped_signed_in', $run->entries()[$busyUser->id]['outcome']);
        $this->assertSame(1, $run->sent);
        $this->assertSame(1, $run->skipped_signed_in);
    }

    public function test_wake_goes_through_a_relay_and_says_plainly_when_there_is_none(): void
    {
        $target = $this->makeDevice(['last_seen_at' => now()->subHours(8), 'tags' => $this->networkTags('192.168.10.50', '001A2B3C4D5E')]);
        $stranded = $this->makeDevice(['last_seen_at' => now()->subHours(8), 'tags' => $this->networkTags('172.20.5.50', '001A2B3C4D5F', '172.20.5.1')]);
        $already = $this->makeDevice(['last_seen_at' => now()->subMinute(), 'tags' => $this->networkTags('192.168.10.7', 'AABBCCDDEE01')]);
        $s = $this->schedule([$this->makeGroup([$target->id, $stranded->id, $already->id])->id]);
        $s->forceFill(['shutdown_at' => null])->save();

        // 07:30 Istanbul = 04:30 UTC
        Carbon::setTestNow(CarbonImmutable::parse('2027-03-02 04:31:00 UTC'));
        Device::query()->whereKey($already->id)->update(['last_seen_at' => now()->subMinute()]);
        $this->assertCount(1, $this->runner()->tick());

        $run = PowerScheduleRun::query()->firstOrFail();
        $this->assertSame('wake', $run->action);
        $e = $run->entries();
        $this->assertSame('sent', $e[$target->id]['outcome'], 'the wake command was queued');
        $this->assertSame('failed', $e[$stranded->id]['outcome']);
        $this->assertSame('No PC to relay the wake signal on that network.', $e[$stranded->id]['reason']);
        $this->assertSame('already_on', $e[$already->id]['outcome']);
        $job = DmsJob::query()->where('job_type', 'wake_on_lan')->firstOrFail();
        $this->assertSame($already->id, $job->target_id, 'the PC that is on relays the signal');
        $this->assertSame($target->id, $job->payload['targets'][0]['device_id']);
        $this->assertSame(1, $run->failed);
        $this->assertSame(1, $run->already_on);
    }

    public function test_a_late_tick_catches_up_but_a_very_late_one_does_not(): void
    {
        $a = $this->makeDevice();
        $this->schedule([$this->makeGroup([$a->id])->id]);
        Carbon::setTestNow(CarbonImmutable::parse('2027-03-01 18:09:00 UTC'));
        $this->assertCount(1, $this->runner()->tick());

        PowerScheduleRun::query()->delete();
        Carbon::setTestNow(CarbonImmutable::parse('2027-03-01 18:11:00 UTC'));
        $this->assertSame([], $this->runner()->tick());
    }

    public function test_a_schedule_edited_after_its_time_does_not_fire_the_missed_action(): void
    {
        $a = $this->makeDevice();
        $s = $this->schedule([$this->makeGroup([$a->id])->id]);
        $s->forceFill(['armed_at' => now()])->save(); // saved at 18:00:30, after the 18:00:00 shutdown
        $this->assertSame([], $this->runner()->tick());
    }

    public function test_a_pc_that_checks_in_again_after_its_shutdown_stops_the_saving(): void
    {
        $a = $this->makeDevice();
        $this->schedule([$this->makeGroup([$a->id])->id]);
        $this->runner()->tick();
        ProtectionCommand::query()->where('device_id', $a->id)->update(['status' => 'succeeded', 'finished_at' => now()]);
        $this->runner()->tick();
        $run = PowerScheduleRun::query()->firstOrFail();
        $this->assertArrayNotHasKey('back_online_at', $run->entries()[$a->id]);

        // Down at 18:10:30; it checks in at 18:20 (cancelled shutdown or started again).
        Carbon::setTestNow(CarbonImmutable::parse('2027-03-01 18:20:00 UTC'));
        Device::query()->whereKey($a->id)->update(['last_seen_at' => now()]);
        $this->runner()->tick();
        $this->assertNotEmpty(PowerScheduleRun::query()->firstOrFail()->entries()[$a->id]['back_online_at']);
    }

    public function test_energy_estimate_uses_confirmed_shutdowns_and_the_admins_assumptions(): void
    {
        $a = $this->makeDevice();
        $b = $this->makeDevice();
        $this->schedule([$this->makeGroup([$a->id, $b->id])->id]);
        $this->runner()->tick();
        ProtectionCommand::query()->where('device_id', $a->id)->update(['status' => 'succeeded', 'finished_at' => now()]); // $b is not confirmed
        $this->runner()->tick();

        app(PowerSettings::class)->save(100, 0.5, 'EUR');
        // Down at 18:01:30 UTC (one minute after the check), next wake 04:30 UTC on Tuesday: about 10.5 hours, only counted up to "now".
        Carbon::setTestNow(CarbonImmutable::parse('2027-03-02 12:00:00 UTC'));
        $e = app(PowerEnergyEstimator::class)->lastDays(30);
        $this->assertSame(1, $e['shutdowns'], 'a shutdown nobody confirmed saves nothing');
        $this->assertEqualsWithDelta(10.5, $e['pc_hours'], 0.1);
        $this->assertEqualsWithDelta(1.0, $e['kwh'], 0.1, '10.5 h x 100 W');
        $this->assertEqualsWithDelta(0.52, $e['cost'], 0.06);
        $this->assertSame('EUR', $e['currency']);
        $this->assertSame(60, PowerSettings::DEFAULT_WATTS);
    }

    public function test_every_start_and_every_run_is_audited(): void
    {
        $a = $this->makeDevice();
        $s = $this->schedule([$this->makeGroup([$a->id])->id]);
        $this->runner()->tick();
        $this->assertDatabaseHas('audit_logs', ['action' => 'power.schedule.create']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'power.run.shutdown']);
    }

    public function test_a_shutdown_command_expires_soon_but_a_wake_keeps_an_hour(): void
    {
        $a = $this->makeDevice();
        $this->schedule([$this->makeGroup([$a->id])->id], [], ['skip_if_signed_in' => true]);
        $this->runner()->tick();
        $command = ProtectionCommand::query()->where('device_id', $a->id)->firstOrFail();
        $minutes = (int) round(now()->diffInSeconds($command->expires_at, false) / 60);
        $this->assertLessThanOrEqual(10, $minutes, 'a PC that picks a shutdown up an hour late must not shut down');
        $this->assertGreaterThanOrEqual(5, $minutes);
    }

    public function test_a_pc_with_an_active_image_deployment_is_left_on(): void
    {
        $a = $this->makeDevice();
        \Illuminate\Support\Facades\DB::table('image_deployments')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => \App\Support\Tenancy::currentId(), 'device_id' => $a->id, 'status' => 'staging', 'reason' => 'Term image', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->schedule([$this->makeGroup([$a->id])->id]);
        $this->runner()->tick();
        $e = PowerScheduleRun::query()->firstOrFail()->entries()[$a->id];
        $this->assertSame('skipped_busy', $e['outcome']);
        $this->assertStringContainsString('image deployment', $e['reason']);
    }

    public function test_a_schedule_that_throws_is_recorded_and_the_others_still_run(): void
    {
        $a = $this->makeDevice();
        $b = $this->makeDevice();
        $bad = $this->schedule([$this->makeGroup([$a->id])->id], [], ['name' => 'AAA bad']);
        $good = $this->schedule([$this->makeGroup([$b->id])->id], [], ['name' => 'ZZZ good']);
        ProtectionCommand::creating(function (ProtectionCommand $c) use ($a): void {
            if ((string) $c->device_id === (string) $a->id) {
                throw new \RuntimeException('Targets exploded');
            }
        });
        $started = app(PowerScheduleRunner::class)->tick();
        $badRun = PowerScheduleRun::query()->where('schedule_id', $bad->id)->first();
        $this->assertNotNull($badRun, 'no silent missing run');
        $this->assertStringContainsString('Targets exploded', (string) $badRun->error);
        $this->assertNotNull(PowerScheduleRun::query()->where('schedule_id', $good->id)->first(), 'the other schedule still ran');
        $this->assertNotEmpty($started);
    }

    public function test_the_energy_estimate_is_cached_and_dropped_when_a_run_changes(): void
    {
        $a = $this->makeDevice();
        $this->schedule([$this->makeGroup([$a->id])->id]);
        $this->runner()->tick();
        $est = app(PowerEnergyEstimator::class);
        $this->assertSame(0, $est->lastDays(30)['shutdowns']);
        ProtectionCommand::query()->where('device_id', $a->id)->update(['status' => 'succeeded', 'finished_at' => now()]);
        Carbon::setTestNow(CarbonImmutable::parse('2027-03-01 22:00:00 UTC'));
        $this->assertSame(0, $est->lastDays(30)['shutdowns'], 'served from the cache');
        $this->runner()->tick(); // the command is picked up: the run changes and the cache is dropped
        $this->assertSame(1, $est->lastDays(30)['shutdowns']);
    }

    public function test_runs_older_than_a_day_or_fully_settled_are_not_refreshed(): void
    {
        $a = $this->makeDevice();
        $s = $this->schedule([$this->makeGroup([$a->id])->id]);
        $old = PowerScheduleRun::query()->create([
            'id' => (string) Str::uuid(), 'schedule_id' => $s->id, 'action' => 'shutdown', 'trigger' => 'schedule', 'scheduled_for' => now()->subHours(30),
            'details' => [$a->id => ['hostname' => 'x', 'outcome' => 'sent', 'reason' => 'w', 'command_id' => (string) Str::uuid()]],
        ]);
        $this->runner()->refreshRecent(CarbonImmutable::now());
        $this->assertSame('sent', $old->refresh()->entries()[$a->id]['outcome'], 'older than 24 hours: left alone');
    }
}
