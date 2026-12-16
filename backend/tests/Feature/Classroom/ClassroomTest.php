<?php

namespace Tests\Feature\Classroom;

use App\Domain\Remediation\ProtectionJobGuard;
use App\Models\Classroom\ClassroomAttendance;
use App\Models\Classroom\ClassroomProfile;
use App\Models\Classroom\ClassroomRoom;
use App\Models\Classroom\ClassroomRoomDevice;
use App\Models\Classroom\ClassroomRun;
use App\Models\Classroom\ClassroomRunDevice;
use App\Models\Classroom\ClassroomSession;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\Identity\DirectoryUser;
use App\Models\ProtectionCommand;
use App\Models\User;
use App\Services\Classroom\ClassroomControl;
use App\Services\Classroom\ClassroomException;
use App\Services\Classroom\ClassroomReports;
use App\Services\Classroom\ClassroomResultIngestor;
use App\Services\Classroom\ClassroomRules;
use App\Services\Classroom\ClassroomScheduler;
use App\Services\Classroom\ClassroomValidation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class ClassroomTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ---- fixtures --------------------------------------------------------------------------------------------------

    /** @return array{room:ClassroomRoom,devices:list<Device>} */
    private function room(int $pcs = 3, string $name = 'Lab 1'): array
    {
        $room = ClassroomRoom::query()->create(['id' => (string) Str::uuid(), 'name' => $name, 'active' => true]);
        $devices = [];
        for ($i = 1; $i <= $pcs; $i++) {
            $d = $this->makeDevice();
            ClassroomRoomDevice::query()->create(['id' => (string) Str::uuid(), 'room_id' => $room->id, 'device_id' => $d->id, 'seat' => 'S'.$i]);
            $devices[] = $d;
        }

        return ['room' => $room, 'devices' => $devices];
    }

    private function profile(array $overrides = []): ClassroomProfile
    {
        return ClassroomProfile::query()->create($overrides + [
            'id' => (string) Str::uuid(), 'name' => 'Exam profile', 'app_mode' => 'block', 'blocked_apps' => ['games'], 'web_mode' => 'allow',
            'web_domains' => ['exam.example.com'], 'usb_block' => true, 'exam_mode' => true, 'block_messaging' => true, 'end_cleanup' => 'restart', 'enforce_interval_seconds' => 5,
        ]);
    }

    private function lecturer(User $user, string $name = 'Dr Ada'): DirectoryUser
    {
        return DirectoryUser::query()->create(['id' => (string) Str::uuid(), 'username' => Str::lower(Str::random(6)), 'display_name' => $name, 'state' => 'active', 'console_user_id' => $user->id]);
    }

    private function makeSession(ClassroomRoom $room, ?ClassroomProfile $profile, ?DirectoryUser $lecturer, CarbonImmutable $start, int $minutes = 60, string $recurrence = 'none', ?string $until = null): ClassroomSession
    {
        return ClassroomSession::query()->create([
            'id' => (string) Str::uuid(), 'title' => 'CS101', 'room_id' => $room->id, 'profile_id' => $profile?->id, 'lecturer_id' => $lecturer?->id,
            'first_starts_at' => $start, 'duration_minutes' => $minutes, 'recurrence' => $recurrence, 'recurrence_until' => $until, 'status' => 'active',
        ]);
    }

    private function activeRun(ClassroomRoom $room, ?DirectoryUser $lecturer, ?ClassroomProfile $profile = null): ClassroomRun
    {
        $now = CarbonImmutable::now();
        $session = $this->makeSession($room, $profile, $lecturer, $now->subMinutes(10), 60);
        $run = ClassroomRun::query()->create([
            'id' => (string) Str::uuid(), 'session_id' => $session->id, 'room_id' => $room->id, 'profile_id' => $profile?->id, 'lecturer_id' => $lecturer?->id,
            'title' => 'CS101', 'starts_at' => $now->subMinutes(10), 'ends_at' => $now->addMinutes(50), 'state' => 'active', 'started_at' => $now->subMinutes(10),
        ]);

        return $run;
    }

    // ---- timetable and context-aware policy ------------------------------------------------------------------------

    public function test_a_session_becomes_a_run_that_starts_applies_the_profile_and_reverts_with_cleanup_at_the_end(): void
    {
        $t0 = CarbonImmutable::parse('2026-12-07 08:55:00', 'UTC');
        CarbonImmutable::setTestNow($t0);
        Carbon::setTestNow($t0);
        ['room' => $room, 'devices' => $devices] = $this->room(3);
        $profile = $this->profile();
        $this->makeSession($room, $profile, null, $t0->addMinutes(5), 60);
        $scheduler = app(ClassroomScheduler::class);

        $this->assertSame(1, $scheduler->tick($t0)['materialized']);
        $this->assertSame(0, DmsJob::query()->where('job_type', ClassroomRules::JOB_APPLY)->count(), 'nothing applies before the class starts');
        $this->assertSame(1, ClassroomRun::query()->where('state', 'scheduled')->count());
        $this->assertTrue((bool) ClassroomRun::query()->first()->exam_mode);

        $t1 = $t0->addMinutes(6);
        Carbon::setTestNow($t1);
        $this->assertSame(1, $scheduler->tick($t1)['started']);
        $jobs = DmsJob::query()->where('job_type', ClassroomRules::JOB_APPLY)->get();
        $this->assertCount(3, $jobs);
        $payload = $jobs->first()->payload;
        $this->assertSame('allow', $payload['profile']['web_mode']);
        $this->assertSame(['exam.example.com'], $payload['profile']['web_domains']);
        $this->assertTrue($payload['profile']['exam_mode']);
        $this->assertSame(ClassroomRun::query()->first()->ends_at->toIso8601String(), $payload['ends_at']);
        $this->assertSame(3, ClassroomRunDevice::query()->where('apply_state', 'queued')->count());

        // Not twice.
        $this->assertSame(0, $scheduler->tick($t1->addMinute())['started']);
        $this->assertCount(3, DmsJob::query()->where('job_type', ClassroomRules::JOB_APPLY)->get());

        $t2 = $t0->addMinutes(66);
        Carbon::setTestNow($t2);
        $this->assertSame(1, $scheduler->tick($t2)['ended']);
        $this->assertSame('ended', ClassroomRun::query()->first()->state);
        $this->assertCount(3, DmsJob::query()->where('job_type', ClassroomRules::JOB_REVERT)->get());
        $this->assertCount(3, DmsJob::query()->where('job_type', ClassroomRules::JOB_UNLOCK)->get());
        $restart = ProtectionCommand::query()->where('action', 'power')->get();
        $this->assertCount(3, $restart);
        $this->assertSame('restart', $restart->first()->params['action']);
        $this->assertSame('system', $restart->first()->origin);
        $this->assertContains($devices[0]->id, $restart->pluck('device_id')->all());
        $this->assertGreaterThan(
            DmsJob::query()->where('job_type', 'power_action')->first()->priority,
            DmsJob::query()->where('job_type', ClassroomRules::JOB_REVERT)->first()->priority,
            'the revert is delivered before the cleanup restart'
        );
    }

    public function test_a_profile_that_cannot_be_sent_marks_each_pc_failed_instead_of_failing_silently(): void
    {
        $t0 = CarbonImmutable::parse('2026-12-07 08:55:00', 'UTC');
        CarbonImmutable::setTestNow($t0);
        Carbon::setTestNow($t0);
        ['room' => $room] = $this->room(2);
        $profile = $this->profile();
        // A list stored as a JSON string inside JSON (what a raw copy of a profile produced in the lab) can not be turned into a payload.
        \Illuminate\Support\Facades\DB::table('classroom_profiles')->where('id', $profile->id)->update(['blocked_apps' => json_encode(json_encode(['games']))]);
        $this->makeSession($room, $profile->fresh(), null, $t0->addMinutes(5), 60);
        $scheduler = app(ClassroomScheduler::class);
        $scheduler->tick($t0);

        $t1 = $t0->addMinutes(6);
        Carbon::setTestNow($t1);
        $this->assertSame(1, $scheduler->tick($t1)['started']);
        $this->assertSame(0, DmsJob::query()->where('job_type', ClassroomRules::JOB_APPLY)->count());
        $rows = ClassroomRunDevice::query()->get();
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame('failed', $row->apply_state);
            $this->assertStringStartsWith('The room profile could not be sent', (string) $row->error);
        }
    }

    public function test_weekly_recurrence_makes_one_run_per_week_until_the_end_date_and_never_starts_a_class_in_the_past(): void
    {
        $t0 = CarbonImmutable::parse('2026-12-07 07:00:00', 'UTC');
        CarbonImmutable::setTestNow($t0);
        Carbon::setTestNow($t0);
        ['room' => $room] = $this->room(1);
        $session = $this->makeSession($room, null, null, $t0->subWeeks(3)->setTime(9, 0), 60, 'weekly', '2026-12-31');
        $scheduler = app(ClassroomScheduler::class);

        $occ = $scheduler->occurrences($session, $t0->subDay(), $t0->addDays(15));
        $this->assertCount(3, $occ); // Dec 7, 14, 21 (all 09:00)
        $this->assertSame('2026-12-07 09:00', $occ[0]->format('Y-m-d H:i'));

        $scheduler->materialize($t0); // horizon is 36h: only Dec 7
        $this->assertGreaterThanOrEqual(1, ClassroomRun::query()->count());
        $this->assertSame(0, ClassroomRun::query()->where('ends_at', '<=', $t0)->count());
        $this->assertSame(0, $scheduler->materialize($t0), 'no duplicates');
    }

    public function test_a_second_class_waits_for_the_room_and_a_missed_class_is_cancelled(): void
    {
        $t0 = CarbonImmutable::parse('2026-12-07 09:00:00', 'UTC');
        Carbon::setTestNow($t0);
        ['room' => $room] = $this->room(1);
        $a = $this->makeSession($room, null, null, $t0->subMinutes(5), 60);
        $b = $this->makeSession($room, null, null, $t0->subMinutes(2), 10);
        foreach ([$a, $b] as $s) {
            ClassroomRun::query()->create(['id' => (string) Str::uuid(), 'session_id' => $s->id, 'room_id' => $room->id, 'title' => 'x', 'starts_at' => $s->first_starts_at, 'ends_at' => $s->first_starts_at->copy()->addMinutes($s->duration_minutes), 'state' => 'scheduled']);
        }
        $scheduler = app(ClassroomScheduler::class);
        $this->assertSame(1, $scheduler->startDue($t0));
        $this->assertSame(0, $scheduler->startDue($t0->addMinute()), 'the room is busy');
        $scheduler->endDue($t0->addMinutes(56));
        $scheduler->startDue($t0->addMinutes(56));
        $this->assertSame(1, ClassroomRun::query()->where('state', 'cancelled')->count(), 'the shorter class was over before the room was free');
    }

    // ---- scope: who may control a room -----------------------------------------------------------------------------

    public function test_a_lecturer_controls_a_room_only_during_their_own_class(): void
    {
        ['room' => $room, 'devices' => $devices] = $this->room(3);
        $ada = $this->makeUser(['classroom.teach']);
        $bob = $this->makeUser(['classroom.teach']);
        $adaPerson = $this->lecturer($ada, 'Ada');
        $this->lecturer($bob, 'Bob');
        $control = app(ClassroomControl::class);

        // No class yet.
        try {
            $control->lock($ada, $room, 'x');
            $this->fail('expected refusal');
        } catch (ClassroomException $e) {
            $this->assertSame('not_your_class', $e->errorCode);
        }

        $this->activeRun($room, $adaPerson);
        $this->assertSame(3, $control->lock($ada, $room, 'Eyes up'));
        $locks = DmsJob::query()->where('job_type', ClassroomRules::JOB_LOCK)->get();
        $this->assertCount(3, $locks);
        $this->assertSame('Eyes up', $locks->first()->payload['message']);
        $this->assertLessThanOrEqual(50, $locks->first()->payload['minutes'], 'a lock never outlives the class');

        // Another lecturer, and a person with only view, cannot.
        try {
            $control->lock($bob, $room, 'x');
            $this->fail('expected refusal');
        } catch (ClassroomException $e) {
            $this->assertSame('not_your_class', $e->errorCode);
        }
        $viewer = $this->makeUser(['classroom.view']);
        $this->expectException(ClassroomException::class);
        $control->logoff($viewer, $room, [$devices[0]->id]);
    }

    public function test_a_manager_controls_any_room_and_only_the_rooms_own_pcs_are_targeted(): void
    {
        ['room' => $room, 'devices' => $devices] = $this->room(2);
        $other = $this->room(1, 'Lab 2');
        $manager = $this->makeUser(['classroom.manage']);
        $control = app(ClassroomControl::class);

        $this->assertSame(1, $control->lock($manager, $room, 'hello', [$devices[0]->id, $other['devices'][0]->id]));
        $this->assertSame($devices[0]->id, DmsJob::query()->where('job_type', ClassroomRules::JOB_LOCK)->first()->target_id);

        $this->assertSame(2, $control->message($manager, $room, 'Five minutes left'));
        $notify = ProtectionCommand::query()->where('action', 'notify')->get();
        $this->assertCount(2, $notify);
        $this->assertSame('Five minutes left', $notify->first()->params['message']);

        $this->assertSame(2, $control->logoff($manager, $room));
        $this->assertSame('logoff', ProtectionCommand::query()->where('action', 'power')->first()->params['action']);
    }

    public function test_a_pc_unticked_on_a_room_made_from_a_group_stays_removed(): void
    {
        // GUI test: the group's PCs were added again on every save, so a PC could not be taken out of the room.
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class);
        $this->actingAs($this->makeUser(['classroom.manage']));
        $a = $this->makeDevice(['hostname' => 'G-PC1']);
        $b = $this->makeDevice(['hostname' => 'G-PC2']);
        $group = \App\Models\DeviceGroup::query()->create(['id' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Lab G', 'description' => 'g']);
        foreach ([$a, $b] as $d) {
            \Illuminate\Support\Facades\DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $d->id, 'created_at' => now()]);
        }

        $this->post(route('admin.classroom.rooms.store'), ['name' => 'Room G', 'device_group_id' => $group->id])->assertSessionHasNoErrors();
        $room = ClassroomRoom::query()->where('name', 'Room G')->firstOrFail();
        $this->assertSame(2, ClassroomRoomDevice::query()->where('room_id', $room->id)->count());

        $this->post(route('admin.classroom.rooms.update', $room->id), ['name' => 'Room G', 'device_group_id' => $group->id, 'device_ids' => [$b->id]])->assertSessionHasNoErrors();
        $this->assertSame([$b->id], ClassroomRoomDevice::query()->where('room_id', $room->id)->pluck('device_id')->all());
    }

    public function test_end_class_reverts_unlocks_and_cleans_up_and_is_audited(): void
    {
        ['room' => $room] = $this->room(2);
        $profile = $this->profile(['end_cleanup' => 'logoff']);
        $ada = $this->makeUser(['classroom.teach']);
        $run = $this->activeRun($room, $this->lecturer($ada), $profile);

        app(ClassroomControl::class)->endClass($ada, $room);

        $this->assertSame('ended', $run->fresh()->state);
        $this->assertCount(2, DmsJob::query()->where('job_type', ClassroomRules::JOB_REVERT)->get());
        $this->assertSame('logoff', ProtectionCommand::query()->where('action', 'power')->first()->params['action']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'classroom.action.end_class', 'actor_user_id' => $ada->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'classroom.run.end']);
    }

    // ---- AI guardrails ---------------------------------------------------------------------------------------------

    public function test_ai_may_never_lock_log_off_or_start_exam_mode(): void
    {
        ['room' => $room] = $this->room(1);
        $manager = $this->makeUser(['classroom.manage']);
        $control = app(ClassroomControl::class);
        foreach ([
            fn () => $control->lock($manager, $room, 'x', null, 'ai'),
            fn () => $control->logoff($manager, $room, null, 'ai'),
            fn () => $control->message($manager, $room, 'x', null, 'ai'),
            fn () => $control->endClass($manager, $room, 'ai'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('AI action was allowed');
            } catch (ClassroomException $e) {
                $this->assertSame('human_required', $e->errorCode);
            }
        }
        $this->assertSame(0, DmsJob::query()->count());

        foreach ([ClassroomRules::JOB_LOCK, ClassroomRules::JOB_APPLY, ClassroomRules::JOB_REVERT, ClassroomRules::JOB_UNLOCK] as $type) {
            $violation = ProtectionJobGuard::violation($type, []);
            $this->assertSame(ProtectionJobGuard::CODE_CLASSROOM_JOB, $violation['code'] ?? null, $type);
        }
        $this->assertNull(ProtectionJobGuard::violation(ClassroomRules::JOB_REPORT, []), 'the read-only report is not a changing job');
    }

    public function test_the_generic_job_endpoint_refuses_classroom_jobs(): void
    {
        $admin = $this->makeUser(['jobs.write', 'devices.write', 'jobs.create', 'jobs.manage']);
        $device = $this->makeDevice();
        $response = $this->withHeaders($this->bearer($admin))->postJson('/api/v1/admin/jobs', [
            'job_type' => ClassroomRules::JOB_LOCK, 'payload' => ['message' => 'x'], 'target_type' => 'device', 'target_id' => $device->id,
        ]);
        $this->assertContains($response->status(), [403, 422]);
        $this->assertSame(0, DmsJob::query()->where('job_type', ClassroomRules::JOB_LOCK)->count());
    }

    // ---- reports from the agent ------------------------------------------------------------------------------------

    public function test_agent_reports_fill_live_state_attendance_and_run_device_status(): void
    {
        ['room' => $room, 'devices' => $devices] = $this->room(2);
        $run = $this->activeRun($room, null, $this->profile());
        $row = ClassroomRunDevice::query()->create(['id' => (string) Str::uuid(), 'run_id' => $run->id, 'device_id' => $devices[0]->id, 'apply_state' => 'queued']);
        $ingestor = app(ClassroomResultIngestor::class);
        $job = fn (string $type, array $payload = []) => new DmsJob(['job_type' => $type, 'payload' => $payload]);

        $ingestor->ingestJobResult($devices[0], $job(ClassroomRules::JOB_APPLY, ['run_id' => $run->id]), ['message' => 'ok']);
        $this->assertSame('applied', $row->fresh()->apply_state);
        $ingestor->ingestJobResult($devices[0], $job(ClassroomRules::JOB_REVERT, ['run_id' => $run->id]), ['error_code' => 'x', 'error' => 'could not']);
        $this->assertSame('failed', $row->fresh()->revert_state);

        $report = ['users' => [['user' => 'student1', 'state' => 'active', 'locked' => false]], 'locked' => false, 'profile_active' => true, 'killed_count' => 4, 'helper_installed' => true];
        $ingestor->ingestJobResult($devices[0], $job(ClassroomRules::JOB_REPORT), $report);
        $ingestor->ingestJobResult($devices[0], $job(ClassroomRules::JOB_REPORT), $report);
        $this->assertSame(1, ClassroomAttendance::query()->where('username', 'student1')->count(), 'the same sign-in is one record');
        $this->assertSame($run->id, ClassroomAttendance::query()->first()->run_id);
        $this->assertDatabaseHas('classroom_device_state', ['device_id' => $devices[0]->id, 'profile_active' => true, 'killed_count' => 4]);

        // The end of the class: a successful revert and unlock clear the live state without waiting for another report.
        $ingestor->ingestJobResult($devices[0], $job(ClassroomRules::JOB_LOCK), ['message' => 'locked']);
        $this->assertDatabaseHas('classroom_device_state', ['device_id' => $devices[0]->id, 'locked' => true]);
        $ingestor->ingestJobResult($devices[0], $job(ClassroomRules::JOB_REVERT, ['run_id' => $run->id]), ['error_code' => 'x', 'error' => 'could not']);
        $this->assertDatabaseHas('classroom_device_state', ['device_id' => $devices[0]->id, 'profile_active' => true]); // a failed revert changes nothing
        $ingestor->ingestJobResult($devices[0], $job(ClassroomRules::JOB_REVERT, ['run_id' => $run->id]), ['message' => 'The room profile was taken off.']);
        $ingestor->ingestJobResult($devices[0], $job(ClassroomRules::JOB_UNLOCK), ['message' => 'The lock was removed.']);
        $this->assertDatabaseHas('classroom_device_state', ['device_id' => $devices[0]->id, 'profile_active' => false, 'locked' => false]);
        $this->assertSame('reverted', $row->fresh()->revert_state);
    }

    public function test_usage_report_counts_pcs_in_use_per_hour_and_old_records_are_pruned(): void
    {
        $t = CarbonImmutable::parse('2026-12-07 12:00:00', 'UTC');
        Carbon::setTestNow($t);
        CarbonImmutable::setTestNow($t);
        ['room' => $room, 'devices' => $devices] = $this->room(3);
        foreach ([0, 1] as $i) {
            ClassroomAttendance::query()->create(['id' => (string) Str::uuid(), 'room_id' => $room->id, 'device_id' => $devices[$i]->id, 'username' => 'u'.$i, 'first_seen_at' => $t->subHours(2)->setMinute(10), 'last_seen_at' => $t->subHour()->setMinute(20)]);
        }
        ClassroomAttendance::query()->create(['id' => (string) Str::uuid(), 'room_id' => $room->id, 'device_id' => $devices[2]->id, 'username' => 'old', 'first_seen_at' => $t->subDays(400), 'last_seen_at' => $t->subDays(400)]);

        $rows = app(ClassroomReports::class)->occupancy($t->subDays(7), $t);
        $this->assertSame(2, $rows[0]['peak']);
        $this->assertSame(2, $rows[0]['hours'][10]);
        $this->assertSame(0, $rows[0]['hours'][5]);

        $this->assertSame(1, app(ClassroomScheduler::class)->prune($t));
        $this->assertSame(0, ClassroomAttendance::query()->where('username', 'old')->count());
    }

    public function test_reports_are_asked_for_during_a_class_only_from_online_pcs_and_not_twice(): void
    {
        ['room' => $room, 'devices' => $devices] = $this->room(2);
        $devices[1]->forceFill(['last_seen_at' => now()->subHour()])->save();
        $this->assertSame(0, app(ClassroomScheduler::class)->queueReports(CarbonImmutable::now()), 'no class, no report');
        $this->activeRun($room, null);
        $this->assertSame(1, app(ClassroomScheduler::class)->queueReports(CarbonImmutable::now()));
        $this->assertSame(0, app(ClassroomScheduler::class)->queueReports(CarbonImmutable::now()));
    }

    // ---- validation ------------------------------------------------------------------------------------------------

    public function test_lists_typed_into_a_profile_are_strictly_checked(): void
    {
        $this->assertSame(['exam.example.com', 'school.org'], ClassroomValidation::domains("Exam.Example.com\n*.school.org, exam.example.com"));
        $this->assertSame(['chrome', 'Steam'], ClassroomValidation::processes("chrome.exe\nSteam"));
        foreach (['http://x.example', '10.1.2.3', 'no_tld', 'a b.example', 'x.example/path'] as $bad) {
            try {
                ClassroomValidation::domains($bad);
                $this->fail('accepted '.$bad);
            } catch (ClassroomException $e) {
                $this->assertSame('invalid_domain', $e->errorCode);
            }
        }
        $this->expectException(ClassroomException::class);
        ClassroomValidation::processes('..\\evil.exe');
    }

    // ---- pages -----------------------------------------------------------------------------------------------------

    public function test_pages_render_and_need_the_right_permissions(): void
    {
        ['room' => $room] = $this->room(2);
        $nobody = $this->makeUser([]);
        $this->actingAs($nobody);
        foreach (['/admin/classrooms', '/admin/classrooms/usage', '/admin/classrooms/manage/rooms', '/admin/classrooms/rooms/'.$room->id, '/admin/classrooms/rooms/'.$room->id.'/state'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->post('/admin/classrooms/rooms/'.$room->id.'/lock')->assertForbidden();

        $viewer = $this->makeUser(['classroom.view']);
        $this->actingAs($viewer);
        foreach (['/admin/classrooms', '/admin/classrooms/usage', '/admin/classrooms/manage/rooms', '/admin/classrooms/manage/profiles', '/admin/classrooms/manage/timetable', '/admin/classrooms/rooms/'.$room->id] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get('/admin/classrooms/rooms/'.$room->id)->assertSee('You can look at this room but not control it.');
        $this->post('/admin/classrooms/rooms/'.$room->id.'/lock')->assertRedirect(); // refused with a message, not executed
        $this->assertSame(0, DmsJob::query()->count());
        $this->post('/admin/classrooms/manage/rooms', ['name' => 'Nope'])->assertForbidden();

        $teacher = $this->makeUser(['classroom.teach']);
        $this->actingAs($teacher);
        $this->get('/admin/classrooms')->assertOk();
        $this->get('/admin/classrooms/rooms/'.$room->id)->assertForbidden();
        $this->get('/admin/classrooms/manage/rooms')->assertForbidden();
    }

    public function test_a_manager_builds_rooms_profiles_and_the_timetable_through_the_pages(): void
    {
        $t0 = CarbonImmutable::parse('2026-12-07 07:00:00', 'UTC');
        Carbon::setTestNow($t0);
        CarbonImmutable::setTestNow($t0);
        $manager = $this->makeUser(['classroom.manage']);
        $this->actingAs($manager);
        $d1 = $this->makeDevice();
        $d2 = $this->makeDevice();
        $group = $this->makeGroup([$d2->id], 'Lab 7 protection');

        $this->post('/admin/classrooms/manage/rooms', ['name' => 'Lab 7', 'building' => 'Main', 'device_ids' => [$d1->id], 'device_group_id' => $group->id, 'seats' => [$d1->id => 'A1']])->assertRedirect();
        $room = ClassroomRoom::query()->where('name', 'Lab 7')->firstOrFail();
        $this->assertSame(2, ClassroomRoomDevice::query()->where('room_id', $room->id)->count());
        $this->assertSame('A1', ClassroomRoomDevice::query()->where('device_id', $d1->id)->first()->seat);

        $this->post('/admin/classrooms/manage/profiles', ['name' => 'Exam', 'app_mode' => 'block', 'web_mode' => 'allow', 'end_cleanup' => 'restart', 'web_domains' => 'exam.example.com', 'blocked_apps' => "discord.exe\nsteam", 'exam_mode' => '1'])->assertRedirect();
        $profile = ClassroomProfile::query()->where('name', 'Exam')->firstOrFail();
        $this->assertSame(['exam.example.com'], $profile->web_domains);
        $this->assertTrue($profile->exam_mode);

        $this->post('/admin/classrooms/manage/profiles', ['name' => 'Bad', 'app_mode' => 'off', 'web_mode' => 'deny', 'end_cleanup' => 'none', 'web_domains' => "evil.example\n127.0.0.1"])->assertRedirect();
        $this->assertNull(ClassroomProfile::query()->where('name', 'Bad')->first());

        $lecturer = $this->lecturer($this->makeUser(['classroom.teach']));
        $payload = ['title' => 'Exam 1', 'room_id' => $room->id, 'profile_id' => $profile->id, 'lecturer_id' => $lecturer->id, 'starts_at' => '2026-12-07T09:00', 'duration_minutes' => 90, 'recurrence' => 'none'];
        $this->post('/admin/classrooms/manage/timetable', $payload)->assertRedirect();
        $this->assertSame(1, ClassroomSession::query()->count());
        $this->assertSame(1, ClassroomRun::query()->count(), 'the run is created right away');

        // Same room, overlapping time: refused.
        $this->post('/admin/classrooms/manage/timetable', ['title' => 'Clash', 'starts_at' => '2026-12-07T09:30'] + $payload)->assertRedirect();
        $this->assertSame(1, ClassroomSession::query()->count());

        foreach (['/admin/classrooms', '/admin/classrooms/manage/timetable', '/admin/classrooms/manage/rooms', '/admin/classrooms/manage/profiles', '/admin/classrooms/usage'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get('/admin/classrooms/manage/timetable')->assertSee('Exam 1');
    }

    public function test_the_live_room_console_shows_state_and_the_lock_action_queues_jobs_for_the_selected_pcs(): void
    {
        ['room' => $room, 'devices' => $devices] = $this->room(3);
        $ada = $this->makeUser(['classroom.teach']);
        $this->activeRun($room, $this->lecturer($ada));
        \App\Models\Classroom\ClassroomDeviceState::query()->create(['device_id' => $devices[0]->id, 'room_id' => $room->id, 'users' => [['user' => 'student1', 'state' => 'active']], 'locked' => false, 'reported_at' => now()]);
        $this->actingAs($ada);

        $this->get('/admin/classrooms/rooms/'.$room->id)->assertOk()->assertSee('Lock screens')->assertSee('student1');
        $state = $this->getJson('/admin/classrooms/rooms/'.$room->id.'/state')->assertOk()->json();
        $this->assertCount(3, $state['devices']);
        $this->assertSame('CS101', $state['session']['title']);

        $this->post('/admin/classrooms/rooms/'.$room->id.'/lock', ['message' => 'Quiet please', 'device_ids' => [$devices[1]->id, $devices[2]->id]])->assertRedirect();
        $this->assertSame(2, DmsJob::query()->where('job_type', ClassroomRules::JOB_LOCK)->count());

        $this->post('/admin/classrooms/rooms/'.$room->id.'/end')->assertRedirect();
        $this->assertSame(0, ClassroomRun::query()->where('state', 'active')->count());
        // After the class the lecturer can no longer control the room.
        $this->get('/admin/classrooms/rooms/'.$room->id)->assertForbidden();
    }

    public function test_the_tick_command_runs_and_students_have_no_route(): void
    {
        $this->artisan('dms:classroom:tick')->assertSuccessful();
        // Every classroom route sits behind auth + a permission check: an anonymous visitor is sent to sign in.
        $this->get('/admin/classrooms')->assertRedirect();
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            if (str_starts_with($route->getName() ?? '', 'admin.classroom.')) {
                $this->assertContains('auth', $route->gatherMiddleware(), $route->getName());
                $this->assertStringStartsWith('admin/classrooms', $route->uri());
            }
        }
    }

    public function test_a_malformed_site_list_is_refused_with_a_message_and_keeps_the_typed_text(): void
    {
        $this->actingAs($this->makeUser(['classroom.manage']));
        $page = $this->from('/admin/classrooms/manage/profiles')
            ->followingRedirects()
            ->post('/admin/classrooms/manage/profiles', ['_form' => 'new', 'name' => 'Typed lab', 'app_mode' => 'off', 'web_mode' => 'allow', 'end_cleanup' => 'none', 'web_domains' => 'not a domain!!, <b>']);
        $page->assertOk()->assertSee('is not a valid domain name', false)->assertSee('data-web-domains-error', false)->assertSee('value="Typed lab"', false)->assertSee('not a domain!!', false);
        $this->assertNull(ClassroomProfile::query()->where('name', 'Typed lab')->first());
    }
}
