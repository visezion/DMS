<?php

namespace Tests\Feature\Classroom;

use App\Models\AuditLog;
use App\Models\Classroom\ClassroomProfile;
use App\Models\Classroom\ClassroomRoom;
use App\Models\Classroom\ClassroomRoomDevice;
use App\Models\Classroom\ClassroomRun;
use App\Models\Classroom\ClassroomSession;
use App\Models\DmsJob;
use App\Models\MaintenanceSchedule;
use App\Services\Classroom\ClassroomBooking;
use App\Services\Classroom\ClassroomCalendar;
use App\Services\Classroom\ClassroomException;
use App\Services\Classroom\ClassroomRules;
use App\Services\Classroom\ClassroomScheduler;
use App\Support\UiTextLocalizer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class ClassroomCalendarTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Monday 2026-12-07, 05:00 UTC.
        $this->freeze('2026-12-07 05:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function freeze(string $at): void
    {
        $t = CarbonImmutable::parse($at, 'UTC');
        Carbon::setTestNow($t);
        CarbonImmutable::setTestNow($t);
    }

    private function room(string $name = 'Lab 1', int $pcs = 0): ClassroomRoom
    {
        $room = ClassroomRoom::query()->create(['id' => (string) Str::uuid(), 'name' => $name, 'active' => true]);
        for ($i = 0; $i < $pcs; $i++) {
            ClassroomRoomDevice::query()->create(['id' => (string) Str::uuid(), 'room_id' => $room->id, 'device_id' => $this->makeDevice()->id, 'seat' => 'S'.$i]);
        }

        return $room;
    }

    private function profile(bool $exam = true, string $name = 'Exam profile'): ClassroomProfile
    {
        return ClassroomProfile::query()->create([
            'id' => (string) Str::uuid(), 'name' => $name, 'app_mode' => 'off', 'web_mode' => 'off', 'usb_block' => $exam, 'exam_mode' => $exam,
            'block_messaging' => $exam, 'end_cleanup' => 'logoff', 'enforce_interval_seconds' => 5,
        ]);
    }

    private function makeSession(ClassroomRoom $room, string $startUtc, int $minutes = 60, string $recurrence = 'none', ?string $until = null, ?ClassroomProfile $profile = null, string $title = 'CS101'): ClassroomSession
    {
        return ClassroomSession::query()->create([
            'id' => (string) Str::uuid(), 'title' => $title, 'room_id' => $room->id, 'profile_id' => $profile?->id,
            'first_starts_at' => CarbonImmutable::parse($startUtc, 'UTC'), 'duration_minutes' => $minutes, 'recurrence' => $recurrence, 'recurrence_until' => $until, 'status' => 'active',
        ]);
    }

    private function calendar(): ClassroomCalendar
    {
        return app(ClassroomCalendar::class);
    }

    /** @return list<string> start times (UTC, Y-m-d H:i) of the occurrences in the week of $monday */
    private function weekStarts(string $monday, ?string $roomId = null): array
    {
        $ws = $this->calendar()->weekStart($monday);

        return array_map(fn ($i) => $i['start']->format('Y-m-d H:i'), $this->calendar()->occurrences($ws, $ws->addDays(7)->startOfDay(), $roomId));
    }

    // ---- recurrence expansion --------------------------------------------------------------------------------------

    public function test_the_week_starts_on_monday_and_defaults_to_this_week(): void
    {
        $this->assertSame('2026-12-07', $this->calendar()->weekStart('2026-12-13')->format('Y-m-d'));
        $this->assertSame('2026-12-14', $this->calendar()->weekStart('2026-12-14')->format('Y-m-d'));
        $this->assertSame('2026-12-07', $this->calendar()->weekStart(null)->format('Y-m-d'));
        $this->assertSame('2026-12-07', $this->calendar()->weekStart('nonsense')->format('Y-m-d'));
    }

    public function test_once_daily_and_weekly_sessions_expand_with_their_date_ranges(): void
    {
        $room = $this->room();
        $this->makeSession($room, '2026-12-09 10:00', 60, 'none', null, null, 'Once');
        $this->makeSession($room, '2026-12-07 08:00', 30, 'daily', '2026-12-10', null, 'Daily');
        $this->makeSession($room, '2026-12-07 14:00', 60, 'weekly', '2026-12-21', null, 'Weekly');

        $week1 = $this->calendar()->occurrences($this->calendar()->weekStart('2026-12-07'), $this->calendar()->weekStart('2026-12-07')->addDays(7));
        $titles = array_count_values(array_column($week1, 'title'));
        ksort($titles);
        $this->assertSame(['Daily' => 4, 'Once' => 1, 'Weekly' => 1], $titles, 'daily runs Mon-Thu (until the 10th, inclusive)');

        $week3 = $this->weekStarts('2026-12-21');
        $this->assertSame(['2026-12-21 14:00'], $week3, 'the weekly class is on its last day, the others are over');
        $this->assertSame([], $this->weekStarts('2026-12-28'), 'nothing after the end date');
        $this->assertSame([], $this->weekStarts('2026-11-30'), 'nothing before the first start');
    }

    public function test_week_boundaries_belong_to_the_right_week(): void
    {
        $room = $this->room();
        $this->makeSession($room, '2026-12-14 00:00', 60, 'none', null, null, 'Monday midnight');   // first minute of the next week
        $this->makeSession($room, '2026-12-13 23:00', 60, 'none', null, null, 'Sunday last hour');   // ends exactly at the boundary
        $this->makeSession($room, '2026-12-13 23:30', 60, 'none', null, null, 'Across midnight');

        $w1 = array_column($this->calendar()->occurrences($this->calendar()->weekStart('2026-12-07'), $this->calendar()->weekStart('2026-12-14')), 'title');
        $w2 = array_column($this->calendar()->occurrences($this->calendar()->weekStart('2026-12-14'), $this->calendar()->weekStart('2026-12-21')), 'title');
        sort($w1);
        sort($w2);
        $this->assertSame(['Across midnight', 'Sunday last hour'], $w1);
        $this->assertSame(['Across midnight', 'Monday midnight'], $w2, 'a class that runs past midnight appears in both weeks, a class ending at midnight only in the first');

        // The grid clips the crossing class per day.
        $ws = $this->calendar()->weekStart('2026-12-07');
        $layout = $this->calendar()->week($ws, $this->calendar()->occurrences($ws, $ws->addDays(7)));
        $sunday = collect($layout['days'][6]['segments'])->firstWhere('title', 'Across midnight');
        $this->assertSame(1410, $sunday['from']);
        $this->assertSame(1440, $sunday['to']);
        $this->assertTrue($sunday['continues_after']);
        $ws2 = $this->calendar()->weekStart('2026-12-14');
        $layout2 = $this->calendar()->week($ws2, $this->calendar()->occurrences($ws2, $ws2->addDays(7)));
        $monday = collect($layout2['days'][0]['segments'])->firstWhere('title', 'Across midnight');
        $this->assertSame(0, $monday['from']);
        $this->assertSame(30, $monday['to']);
        $this->assertTrue($monday['continues_from_before']);
    }

    public function test_weeks_follow_the_organization_time_zone(): void
    {
        config(['app.timezone' => 'Europe/Istanbul']); // UTC+3
        $room = $this->room();
        // Sunday 21:30 UTC is Monday 00:30 in Istanbul, so it belongs to the week that starts on the 7th, not the 30th of November.
        $this->makeSession($room, '2026-12-06 21:30', 60);
        $this->assertSame(['2026-12-06 21:30'], $this->weekStarts('2026-12-07'));
        $this->assertSame([], $this->weekStarts('2026-11-30'));
        $ws = $this->calendar()->weekStart('2026-12-07');
        $this->assertSame('Europe/Istanbul', $ws->timezone->getName());
        $this->assertSame('2026-12-06 21:00', $ws->utc()->format('Y-m-d H:i'));
        $layout = $this->calendar()->week($ws, $this->calendar()->occurrences($ws, $ws->addDays(7)));
        $this->assertSame(30, $layout['days'][0]['segments'][0]['from']);
        $this->assertSame(0, $layout['first_hour'], 'the grid grows to the earliest class');
    }

    public function test_the_grid_has_default_hours_and_grows(): void
    {
        $room = $this->room();
        $ws = $this->calendar()->weekStart('2026-12-07');
        $layout = $this->calendar()->week($ws, []);
        $this->assertSame([8, 20], [$layout['first_hour'], $layout['last_hour']]);
        $this->makeSession($room, '2026-12-08 06:15', 60);
        $this->makeSession($room, '2026-12-09 21:30', 90);
        $layout = $this->calendar()->week($ws, $this->calendar()->occurrences($ws, $ws->addDays(7)));
        $this->assertSame([6, 23], [$layout['first_hour'], $layout['last_hour']]);
    }

    public function test_overlapping_blocks_get_lanes_and_a_cancelled_occurrence_is_left_out(): void
    {
        $a = $this->room('A');
        $b = $this->room('B');
        $this->makeSession($a, '2026-12-08 09:00', 60, 'none', null, null, 'One');
        $this->makeSession($b, '2026-12-08 09:30', 60, 'none', null, null, 'Two');
        $weekly = $this->makeSession($a, '2026-12-07 12:00', 60, 'weekly', '2026-12-28', null, 'Weekly');
        ClassroomRun::query()->create(['id' => (string) Str::uuid(), 'session_id' => $weekly->id, 'room_id' => $a->id, 'title' => 'Weekly', 'starts_at' => CarbonImmutable::parse('2026-12-14 12:00', 'UTC'), 'ends_at' => CarbonImmutable::parse('2026-12-14 13:00', 'UTC'), 'state' => 'cancelled']);

        $ws = $this->calendar()->weekStart('2026-12-07');
        $layout = $this->calendar()->week($ws, $this->calendar()->occurrences($ws, $ws->addDays(7)));
        $tuesday = $layout['days'][1]['segments'];
        $this->assertSame([0, 1], array_column($tuesday, 'lane'));
        $this->assertSame([2, 2], array_column($tuesday, 'lanes'));
        $this->assertSame(['2026-12-07 12:00'], array_filter($this->weekStarts('2026-12-07'), fn ($s) => str_ends_with($s, '12:00')));
        $this->assertSame([], array_filter($this->weekStarts('2026-12-14'), fn ($s) => str_ends_with($s, '12:00')), 'the cancelled single class is gone, the series goes on');
        $this->assertSame(['2026-12-21 12:00'], array_values(array_filter($this->weekStarts('2026-12-21'), fn ($s) => str_ends_with($s, '12:00'))));
    }

    // ---- status ----------------------------------------------------------------------------------------------------

    public function test_room_status_says_now_or_free_until(): void
    {
        $busy = $this->room('Busy');
        $free = $this->room('Free');
        $empty = $this->room('Empty');
        $this->makeSession($busy, '2026-12-07 04:30', 90, 'none', null, null, 'Running class');   // 04:30-06:00
        $this->makeSession($busy, '2026-12-07 06:00', 60, 'none', null, null, 'Back to back');     // 06:00-07:00
        $this->makeSession($busy, '2026-12-07 09:00', 60, 'none', null, null, 'Later');
        $this->makeSession($free, '2026-12-07 08:00', 60, 'none', null, null, 'Soon');

        $status = $this->calendar()->status(collect([$busy, $free, $empty]));
        $this->assertSame('Running class', $status[$busy->id]['now']['title']);
        $this->assertSame('2026-12-07 07:00', $status[$busy->id]['now']['end']->format('Y-m-d H:i'), 'back-to-back classes keep the room busy');
        $this->assertSame('Later', $status[$busy->id]['next']['title']);
        $this->assertNull($status[$free->id]['now']);
        $this->assertSame('Soon', $status[$free->id]['next']['title']);
        $this->assertNull($status[$empty->id]['next']);
    }

    // ---- conflicts and booking -------------------------------------------------------------------------------------

    public function test_conflicts_detect_overlap_but_not_touching_times_or_other_rooms(): void
    {
        $room = $this->room();
        $other = $this->room('Other');
        $this->makeSession($room, '2026-12-08 09:00', 60);
        $this->makeSession($other, '2026-12-08 09:00', 60);
        $c = fn (string $s, string $e) => $this->calendar()->conflicts($room->id, CarbonImmutable::parse($s, 'UTC'), CarbonImmutable::parse($e, 'UTC'));
        $this->assertCount(1, $c('2026-12-08 09:30', '2026-12-08 10:30'));
        $this->assertCount(1, $c('2026-12-08 08:00', '2026-12-08 09:01'));
        $this->assertCount(1, $c('2026-12-08 09:10', '2026-12-08 09:20'), 'inside');
        $this->assertCount(0, $c('2026-12-08 10:00', '2026-12-08 11:00'), 'starts when the other ends');
        $this->assertCount(0, $c('2026-12-08 08:00', '2026-12-08 09:00'), 'ends when the other starts');
        $this->assertCount(1, $this->calendar()->conflicts($other->id, CarbonImmutable::parse('2026-12-08 09:00', 'UTC'), CarbonImmutable::parse('2026-12-08 10:00', 'UTC')));
    }

    public function test_conflicts_see_recurring_classes_and_ignore_a_cancelled_one(): void
    {
        $room = $this->room();
        $weekly = $this->makeSession($room, '2026-12-07 14:00', 60, 'weekly', '2027-01-31');
        $start = CarbonImmutable::parse('2026-12-21 14:30', 'UTC');
        $this->assertCount(1, $this->calendar()->conflicts($room->id, $start, $start->addHour()));
        ClassroomRun::query()->create(['id' => (string) Str::uuid(), 'session_id' => $weekly->id, 'room_id' => $room->id, 'title' => 'x', 'starts_at' => CarbonImmutable::parse('2026-12-21 14:00', 'UTC'), 'ends_at' => CarbonImmutable::parse('2026-12-21 15:00', 'UTC'), 'state' => 'cancelled']);
        $this->assertCount(0, $this->calendar()->conflicts($room->id, $start, $start->addHour()));
    }

    public function test_booking_an_exam_creates_a_once_session_that_the_scheduler_runs_in_exam_mode(): void
    {
        $room = $this->room('Exam lab', 2);
        $profile = $this->profile(true);
        $result = app(ClassroomBooking::class)->book(['room_id' => $room->id, 'date' => '2026-12-07', 'start' => '09:00', 'end' => '10:30', 'kind' => 'exam', 'profile_id' => $profile->id, 'title' => 'Final'], null);

        $s = $result['session'];
        $this->assertSame('none', $s->recurrence);
        $this->assertSame(90, $s->duration_minutes);
        $this->assertSame('2026-12-07 09:00', $s->first_starts_at->utc()->format('Y-m-d H:i'));
        $this->assertSame($room->id, $s->room_id);
        $this->assertSame($profile->id, $s->profile_id);
        $this->assertSame('Final', $s->title);
        $this->assertSame([], $result['warnings']);

        $scheduler = app(ClassroomScheduler::class);
        $run = ClassroomRun::query()->where('session_id', $s->id)->first();
        $this->assertNotNull($run, 'booking materializes the run');
        $this->assertTrue((bool) $run->exam_mode);
        $this->assertSame(0, DmsJob::query()->where('job_type', ClassroomRules::JOB_APPLY)->count());

        $this->freeze('2026-12-07 09:00:30');
        $this->assertSame(1, $scheduler->tick()['started']);
        $this->assertSame(2, DmsJob::query()->where('job_type', ClassroomRules::JOB_APPLY)->count());
        $this->assertTrue($this->calendar()->occurrences(CarbonImmutable::parse('2026-12-07 00:00', 'UTC'), CarbonImmutable::parse('2026-12-08 00:00', 'UTC'))[0]['running']);

        $this->freeze('2026-12-07 10:31:00');
        $this->assertSame(1, $scheduler->tick()['ended']);
        $this->assertSame(2, DmsJob::query()->where('job_type', ClassroomRules::JOB_REVERT)->count());
    }

    public function test_the_booking_time_is_read_in_the_organization_time_zone(): void
    {
        config(['app.timezone' => 'Europe/Istanbul']);
        $room = $this->room();
        $s = app(ClassroomBooking::class)->book(['room_id' => $room->id, 'date' => '2026-12-08', 'start' => '09:00', 'end' => '10:00', 'kind' => 'class'], null)['session'];
        $this->assertSame('2026-12-08 06:00', $s->first_starts_at->utc()->format('Y-m-d H:i'));
        $this->assertSame('Session', $s->title);
    }

    public function test_booking_refuses_clashes_unless_book_anyway_and_names_the_other_class(): void
    {
        $room = $this->room();
        $this->makeSession($room, '2026-12-08 09:00', 60, 'none', null, null, 'Algebra');
        $booking = app(ClassroomBooking::class);
        $data = ['room_id' => $room->id, 'date' => '2026-12-08', 'start' => '09:30', 'end' => '10:30', 'kind' => 'class'];
        try {
            $booking->book($data, null);
            $this->fail('clash expected');
        } catch (ClassroomException $e) {
            $this->assertSame('room_clash', $e->errorCode);
            $this->assertStringContainsString('Algebra', $e->details[0]);
        }
        $this->assertSame(1, ClassroomSession::query()->count());
        $forced = $booking->book($data + ['force' => true], null);
        $this->assertSame(['Algebra (2026-12-08 09:00 - 10:00)'], $forced['forced_over']);
        $this->assertSame(2, ClassroomSession::query()->count());
        // Back to back is fine.
        $booking->book(['start' => '10:30', 'end' => '11:00'] + $data, null);
        $this->assertSame(3, ClassroomSession::query()->count());
    }

    public function test_booking_validates_times_profile_and_exam_mode(): void
    {
        $room = $this->room();
        $plain = $this->profile(false, 'Plain');
        $booking = app(ClassroomBooking::class);
        $base = ['room_id' => $room->id, 'date' => '2026-12-08', 'start' => '09:00', 'end' => '10:00', 'kind' => 'class'];
        $expect = function (array $override, string $code) use ($booking, $base): void {
            try {
                $booking->book($override + $base, null);
                $this->fail('expected '.$code);
            } catch (ClassroomException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        };
        $expect(['end' => '09:00'], 'end_before_start');
        $expect(['end' => '08:00'], 'end_before_start');
        $expect(['end' => '09:02'], 'bad_length');
        $expect(['date' => '2026-12-06'], 'in_the_past');
        $expect(['date' => '2026-02-31'], 'bad_time');
        $expect(['room_id' => (string) Str::uuid()], 'room_missing');
        $expect(['profile_id' => (string) Str::uuid()], 'profile_missing');
        $expect(['kind' => 'exam', 'profile_id' => $plain->id], 'exam_needs_exam_profile');
        $expect(['kind' => 'exam'], 'exam_needs_exam_profile');
        $this->assertSame(0, ClassroomSession::query()->count());
    }

    public function test_the_standard_exam_profile_has_exam_defaults_and_is_not_duplicated(): void
    {
        $booking = app(ClassroomBooking::class);
        $p = $booking->createStandardExamProfile(null);
        $this->assertTrue($p->exam_mode);
        $this->assertTrue($p->usb_block);
        $this->assertTrue($p->block_messaging);
        $this->assertSame('block', $p->app_mode);
        $this->assertContains('TeamViewer', $p->blocked_apps);
        $this->assertSame($p->id, $booking->createStandardExamProfile(null)->id);
        $this->assertSame(1, ClassroomProfile::query()->count());
    }

    public function test_a_maintenance_window_over_the_room_gives_a_warning_but_books(): void
    {
        $room = $this->room('Lab', 1);
        MaintenanceSchedule::query()->create([
            'id' => (string) Str::uuid(), 'name' => 'Night patching', 'target_type' => 'all', 'recurrence_type' => 'once', 'recurrence_interval' => 1,
            'start_date' => '2026-12-08', 'local_start_time' => '09:30', 'timezone' => 'UTC', 'duration_minutes' => 60, 'tasks' => [], 'enabled' => true,
        ]);
        $result = app(ClassroomBooking::class)->book(['room_id' => $room->id, 'date' => '2026-12-08', 'start' => '09:00', 'end' => '10:00', 'kind' => 'class'], null);
        $this->assertCount(1, $result['warnings']);
        $this->assertStringContainsString('Night patching', $result['warnings'][0]);
        $this->assertSame(1, ClassroomSession::query()->count());
        $clear = app(ClassroomBooking::class)->book(['room_id' => $room->id, 'date' => '2026-12-08', 'start' => '12:00', 'end' => '13:00', 'kind' => 'class'], null);
        $this->assertSame([], $clear['warnings']);
    }

    // ---- iCalendar -------------------------------------------------------------------------------------------------

    public function test_ics_is_valid_crlf_utc_and_escaped(): void
    {
        $room = $this->room('Lab; "A", wing');
        $profile = $this->profile(true, 'Exam, strict');
        $this->makeSession($room, '2026-12-08 09:00', 90, 'none', null, $profile, "Final; Part 1, \\ratio\nsecond line");
        $ws = $this->calendar()->weekStart('2026-12-07');
        $items = $this->calendar()->occurrences($ws, $ws->addDays(7), $room->id);
        $ics = $this->calendar()->ics($items, collect([$room->id => $room]), CarbonImmutable::parse('2026-12-07 05:00:00', 'UTC'));

        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n", $ics);
        $this->assertStringEndsWith("END:VEVENT\r\nEND:VCALENDAR\r\n", $ics);
        $this->assertSame(0, preg_match('/(?<!\r)\n/', $ics), 'every line ends in CRLF');
        $this->assertStringContainsString("\r\nDTSTART:20261208T090000Z\r\n", $ics);
        $this->assertStringContainsString("\r\nDTEND:20261208T103000Z\r\n", $ics);
        $this->assertStringContainsString("\r\nDTSTAMP:20261207T050000Z\r\n", $ics);
        $unfolded = str_replace("\r\n ", '', $ics);
        $this->assertStringContainsString('SUMMARY:STRICT: Final\\; Part 1\\, \\\\ratio\\nsecond line', $unfolded);
        $this->assertStringContainsString('LOCATION:Lab\\; "A"\\, wing', $unfolded);
        $this->assertStringContainsString('CATEGORIES:STRICT', $unfolded);
        foreach (explode("\r\n", rtrim($ics, "\r\n")) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line), 'lines are folded at 75 octets');
        }
        $this->assertSame(1, substr_count($ics, 'BEGIN:VEVENT'));
        $this->assertSame(1, substr_count($ics, 'UID:'));
    }

    public function test_ics_folding_never_splits_a_multibyte_character(): void
    {
        $line = 'SUMMARY:'.str_repeat('Sınav ğüşiöç ', 12);
        $folded = ClassroomCalendar::fold($line);
        foreach (explode("\r\n", $folded) as $part) {
            $this->assertLessThanOrEqual(75, strlen($part));
            $this->assertTrue(mb_check_encoding($part, 'UTF-8'));
        }
        $this->assertSame($line, str_replace("\r\n ", '', $folded));
    }

    public function test_ics_download_route_and_permissions(): void
    {
        $room = $this->room('Lab 7');
        $this->makeSession($room, '2026-12-08 09:00', 60, 'none', null, null, 'Algebra');
        $this->makeSession($room, '2026-12-16 09:00', 60, 'none', null, null, 'Next week');

        $this->get('/admin/classrooms/calendar/rooms/'.$room->id.'.ics')->assertRedirect();
        $this->actingAs($this->makeUser([]))->get('/admin/classrooms/calendar/rooms/'.$room->id.'.ics')->assertForbidden();
        $this->actingAs($this->makeUser(['classroom.teach']))->get('/admin/classrooms/calendar/rooms/'.$room->id.'.ics')->assertForbidden();

        $res = $this->actingAs($this->makeUser(['classroom.view']))->get('/admin/classrooms/calendar/rooms/'.$room->id.'.ics?week=2026-12-07')->assertOk();
        $this->assertStringStartsWith('text/calendar', (string) $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="room-Lab-7-2026-12-07.ics"', (string) $res->headers->get('Content-Disposition'));
        $body = $res->getContent();
        $this->assertStringContainsString('SUMMARY:Algebra', $body);
        $this->assertStringNotContainsString('Next week', $body);
        $this->actingAs($this->makeUser(['classroom.view']))->get('/admin/classrooms/calendar/rooms/'.Str::uuid().'.ics')->assertNotFound();
    }

    // ---- pages -----------------------------------------------------------------------------------------------------

    public function test_calendar_permissions(): void
    {
        $this->get('/admin/classrooms/calendar')->assertRedirect();
        $this->actingAs($this->makeUser([]))->get('/admin/classrooms/calendar')->assertForbidden();
        $this->actingAs($this->makeUser(['classroom.teach']))->get('/admin/classrooms/calendar')->assertForbidden();

        $room = $this->room();
        $viewer = $this->makeUser(['classroom.view']);
        $this->actingAs($viewer)->get('/admin/classrooms/calendar')->assertOk()->assertDontSee('data-book', false)->assertSee('data-calendar', false);
        $payload = ['room_id' => $room->id, 'date' => '2026-12-08', 'start' => '09:00', 'end' => '10:00', 'kind' => 'class'];
        $this->actingAs($viewer)->post('/admin/classrooms/calendar/book', $payload)->assertForbidden();
        $this->actingAs($viewer)->post('/admin/classrooms/calendar/exam-profile')->assertForbidden();
        $this->assertSame(0, ClassroomSession::query()->count());
        $this->assertSame(0, ClassroomProfile::query()->count());

        $manager = $this->makeUser(['classroom.manage']);
        $this->actingAs($manager)->get('/admin/classrooms/calendar')->assertOk()->assertSee('data-book', false);
    }

    public function test_the_page_shows_blocks_status_and_marks_exams_and_running_classes(): void
    {
        $room = $this->room('Lab 3');
        $profile = $this->profile(true, 'Strict exam');
        $this->makeSession($room, '2026-12-07 04:30', 120, 'none', null, $profile, 'Midterm');   // running now (05:00)
        $this->makeSession($room, '2026-12-09 09:00', 60, 'none', null, null, 'Algebra');
        $other = $this->room('Lab 4');
        $this->makeSession($other, '2026-12-09 09:00', 60, 'none', null, null, 'Physics');

        $this->actingAs($this->makeUser(['classroom.manage']));
        $html = $this->get('/admin/classrooms/calendar')->assertOk()->getContent();
        $this->assertStringContainsString('Midterm', $html);
        $this->assertStringContainsString('Algebra', $html);
        $this->assertStringContainsString('data-exam', $html);
        $this->assertStringContainsString('data-running', $html);
        $this->assertStringContainsString('Running now', $html);
        $this->assertStringContainsString('Strict exam', $html);
        $this->assertStringContainsString('Now:', $html);
        $this->assertStringContainsString('Free until', $html);
        $this->assertStringContainsString('data-empty-slot', $html);
        $this->assertStringContainsString('data-week-list', $html);

        $one = $this->get('/admin/classrooms/calendar?room='.$other->id)->assertOk()->getContent();
        $this->assertStringContainsString('Physics', $one);
        $this->assertStringNotContainsString('Algebra', substr($one, strpos($one, 'data-week-grid')));
        $this->assertStringContainsString('calendar/rooms/'.$other->id.'.ics', $one);

        $next = $this->get('/admin/classrooms/calendar?week=2026-12-14')->assertOk()->getContent();
        $this->assertStringContainsString('data-week-start>2026-12-14<', $next);
        $this->assertStringNotContainsString('Midterm', substr($next, strpos($next, 'data-week-grid')));
        $this->assertStringContainsString('week=2026-12-07', $next, 'previous week link');
    }

    public function test_clicking_an_empty_slot_prefills_the_form(): void
    {
        $room = $this->room('Lab 3');
        $this->actingAs($this->makeUser(['classroom.manage']));
        $html = $this->get('/admin/classrooms/calendar?room='.$room->id.'&book_room='.$room->id.'&date=2026-12-10&start=14:00')->assertOk()->getContent();
        $this->assertStringContainsString('name="date" required value="2026-12-10"', $html);
        $this->assertStringContainsString('name="start" required value="14:00"', $html);
        $this->assertStringContainsString('name="end" required value="15:00"', $html);
        $this->assertMatchesRegularExpression('/<option value="'.preg_quote($room->id, '/').'" translate="no" selected>/', $html);
        $this->assertStringContainsString('date=2026-12-10&amp;start=14%3A00', $html, 'the empty slots link back with the time');
    }

    public function test_booking_through_the_form(): void
    {
        $room = $this->room('Lab 3', 1);
        $exam = $this->profile(true, 'Strict exam');
        $this->actingAs($this->makeUser(['classroom.manage']));
        $payload = ['room_id' => $room->id, 'date' => '2026-12-08', 'start' => '09:00', 'end' => '11:00', 'kind' => 'exam', 'profile_id' => $exam->id, 'title' => 'Physics final'];

        $this->post('/admin/classrooms/calendar/book', $payload)->assertRedirect(route('admin.classroom.calendar', ['week' => '2026-12-08', 'room' => $room->id]))->assertSessionHas('status', 'The strict session is booked.');
        $this->assertSame(1, ClassroomSession::query()->where('title', 'Physics final')->count());
        $this->assertSame(1, ClassroomRun::query()->where('exam_mode', true)->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'classroom.session.create')->count());

        // A clash is refused, the other class is named on the page, and nothing is saved.
        $res = $this->from('/admin/classrooms/calendar')->post('/admin/classrooms/calendar/book', ['start' => '10:00', 'end' => '12:00'] + $payload);
        $res->assertRedirect('/admin/classrooms/calendar')->assertSessionHas('classroom_error.code', 'room_clash');
        $this->assertSame(1, ClassroomSession::query()->count());
        $page = $this->followingRedirects()->from('/admin/classrooms/calendar')->post('/admin/classrooms/calendar/book', ['start' => '10:00', 'end' => '12:00'] + $payload)->getContent();
        $this->assertStringContainsString('This room is already booked then.', $page);
        $this->assertStringContainsString('Physics final (2026-12-08 09:00 - 11:00)', $page);
        $this->assertStringContainsString('value="10:00"', $page, 'the form keeps what was typed');

        // Book anyway.
        $this->post('/admin/classrooms/calendar/book', ['start' => '10:00', 'end' => '12:00', 'force' => '1'] + $payload)->assertSessionHas('status', 'The strict session is booked. It overlaps another booking in this room.');
        $this->assertSame(2, ClassroomSession::query()->count());
    }

    public function test_booking_form_validation(): void
    {
        $room = $this->room();
        $this->actingAs($this->makeUser(['classroom.manage']));
        $ok = ['room_id' => $room->id, 'date' => '2026-12-08', 'start' => '09:00', 'end' => '10:00', 'kind' => 'class'];
        $this->post('/admin/classrooms/calendar/book', ['date' => 'tomorrow'] + $ok)->assertSessionHasErrors('date');
        $this->post('/admin/classrooms/calendar/book', ['start' => '9am'] + $ok)->assertSessionHasErrors('start');
        $this->post('/admin/classrooms/calendar/book', ['kind' => 'party'] + $ok)->assertSessionHasErrors('kind');
        $this->post('/admin/classrooms/calendar/book', ['room_id' => ''] + $ok)->assertSessionHasErrors('room_id');
        $this->post('/admin/classrooms/calendar/book', ['title' => str_repeat('x', 191)] + $ok)->assertSessionHasErrors('title');
        $this->post('/admin/classrooms/calendar/book', ['kind' => 'exam'] + $ok)->assertSessionHas('classroom_error.code', 'exam_needs_exam_profile');
        $this->post('/admin/classrooms/calendar/book', ['end' => '08:00'] + $ok)->assertSessionHas('classroom_error.code', 'end_before_start');
        $this->assertSame(0, ClassroomSession::query()->count());
    }

    public function test_the_one_click_standard_exam_profile(): void
    {
        $this->actingAs($this->makeUser(['classroom.manage']));
        $html = $this->get('/admin/classrooms/calendar')->assertOk()->getContent();
        $this->assertStringContainsString('data-create-exam-profile', $html);
        $this->post('/admin/classrooms/calendar/exam-profile')->assertRedirect();
        $this->assertSame(1, ClassroomProfile::query()->where('exam_mode', true)->count());
        $this->post('/admin/classrooms/calendar/exam-profile')->assertRedirect();
        $this->assertSame(1, ClassroomProfile::query()->count());
        $after = $this->get('/admin/classrooms/calendar')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-create-exam-profile', $after);
        $this->assertStringContainsString('<optgroup label="Strict profiles">', $after);
    }

    public function test_the_calendar_and_the_form_are_fully_turkish(): void
    {
        $room = $this->room('Lab 3', 1);
        $exam = $this->profile(true, 'Strict exam');
        $this->makeSession($room, '2026-12-07 04:30', 120, 'none', null, $exam, 'Midterm');
        $this->makeSession($room, '2026-12-13 23:30', 90, 'none', null, null, 'Late');
        $this->actingAs($this->makeUser(['classroom.manage']));
        $localizer = app(UiTextLocalizer::class);

        $pages = [
            'week' => $this->get('/admin/classrooms/calendar')->assertOk()->getContent(),
            'one room' => $this->get('/admin/classrooms/calendar?room='.$room->id.'&date=2026-12-10&start=14:00')->assertOk()->getContent(),
        ];
        MaintenanceSchedule::query()->create([
            'id' => (string) Str::uuid(), 'name' => 'Patching', 'target_type' => 'all', 'recurrence_type' => 'once', 'recurrence_interval' => 1,
            'start_date' => '2026-12-08', 'local_start_time' => '09:30', 'timezone' => 'UTC', 'duration_minutes' => 60, 'tasks' => [], 'enabled' => true,
        ]);
        $payload = ['room_id' => $room->id, 'date' => '2026-12-08', 'start' => '09:00', 'end' => '10:00', 'kind' => 'class'];
        $pages['warning'] = $this->followingRedirects()->post('/admin/classrooms/calendar/book', $payload)->getContent();
        $pages['clash'] = $this->followingRedirects()->from('/admin/classrooms/calendar')->post('/admin/classrooms/calendar/book', ['start' => '09:30'] + $payload)->getContent();
        $pages['no exam'] = $this->followingRedirects()->from('/admin/classrooms/calendar')->post('/admin/classrooms/calendar/book', ['kind' => 'exam', 'date' => '2026-12-09'] + $payload)->getContent();
        $this->assertStringContainsString('Heads up: maintenance', $pages['warning']);
        $this->assertStringContainsString('already booked then', $pages['clash']);
        ClassroomProfile::query()->delete();
        $pages['no profile'] = $this->get('/admin/classrooms/calendar')->getContent();
        $this->assertStringContainsString('data-create-exam-profile', $pages['no profile']);

        foreach ($pages as $name => $html) {
            $this->assertSame([], array_values($localizer->untranslated($html, 'tr', [])), 'untranslated text on the '.$name.' page');
        }
        $tr = $localizer->translateHtml($pages['week'], 'tr');
        $this->assertStringContainsString('Pazartesi', $tr);
        $this->assertStringContainsString('Sıkı', $tr);
        $this->assertStringContainsString('Şu an', $tr);
    }

    public function test_an_inactive_room_cannot_be_booked(): void
    {
        $room = $this->room();
        $room->forceFill(['active' => false])->save();
        try {
            app(ClassroomBooking::class)->book(['room_id' => $room->id, 'date' => '2026-12-08', 'start' => '09:00', 'end' => '10:00', 'kind' => 'class'], null);
            $this->fail('inactive room expected');
        } catch (ClassroomException $e) {
            $this->assertSame('room_inactive', $e->errorCode);
        }
        $this->assertSame(0, ClassroomSession::query()->count());
    }

    public function test_a_room_or_profile_id_that_is_not_a_uuid_is_a_validation_error_and_the_ics_route_does_not_match(): void
    {
        $room = $this->room();
        $this->actingAs($this->makeUser(['classroom.manage']));
        $ok = ['room_id' => $room->id, 'date' => '2026-12-08', 'start' => '09:00', 'end' => '10:00', 'kind' => 'class'];
        $this->post('/admin/classrooms/calendar/book', ['room_id' => 'not-a-uuid'] + $ok)->assertSessionHasErrors('room_id');
        $this->post('/admin/classrooms/calendar/book', ['profile_id' => 'nope'] + $ok)->assertSessionHasErrors('profile_id');
        $this->get('/admin/classrooms/calendar/rooms/not-a-uuid.ics')->assertNotFound();
    }
}
