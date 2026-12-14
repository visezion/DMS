<?php

namespace Tests\Feature\Database;

use App\Models\Classroom\ClassroomProfile;
use App\Models\Classroom\ClassroomRoom;
use App\Models\Classroom\ClassroomRun;
use App\Models\Classroom\ClassroomSession;
use App\Services\Classroom\ClassroomBooking;
use App\Services\Classroom\ClassroomCalendar;
use App\Services\Classroom\ClassroomScheduler;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * On a server whose organization time zone is set, PHP's default zone is that zone (AppServiceProvider) and stored dates are
 * read in it. Code that keeps instants in UTC must still store and find them correctly: on dmsserver (Europe/Athens) a class
 * booked for 23:34 came back as 21:34, the calendar drew it two hours early and the scheduler never started it (2026-12-15).
 */
class OrganizationTimeZoneStorageTest extends TestCase
{
    use RefreshDatabase;

    private string $previousZone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousZone = date_default_timezone_get();
        config(['app.timezone' => 'Europe/Athens']);
        date_default_timezone_set('Europe/Athens');
        $now = CarbonImmutable::parse('2026-12-14 21:31:00', 'UTC');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        date_default_timezone_set($this->previousZone);
        parent::tearDown();
    }

    private function makeClassSession(CarbonImmutable $start): ClassroomSession
    {
        $room = ClassroomRoom::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 1', 'active' => true]);

        return ClassroomSession::query()->create([
            'id' => (string) Str::uuid(), 'title' => 'Exam', 'room_id' => $room->id, 'first_starts_at' => $start,
            'duration_minutes' => 6, 'recurrence' => 'none', 'status' => 'active',
        ]);
    }

    public function test_a_utc_instant_is_stored_as_local_wall_time_and_read_back_as_the_same_instant(): void
    {
        $start = CarbonImmutable::parse('2026-12-14 21:34:00', 'UTC');
        $session = $this->makeClassSession($start);

        $this->assertSame('2026-12-14 23:34:00', DB::table('classroom_sessions')->where('id', $session->id)->value('first_starts_at'));
        $this->assertSame($start->getTimestamp(), ClassroomSession::query()->findOrFail($session->id)->first_starts_at->getTimestamp());
    }

    public function test_a_query_with_a_utc_instant_compares_the_same_instant(): void
    {
        $session = $this->makeClassSession(CarbonImmutable::parse('2026-12-14 21:34:00', 'UTC'));

        $this->assertTrue(ClassroomSession::query()->where('first_starts_at', '>=', CarbonImmutable::parse('2026-12-14 21:33:00', 'UTC'))->whereKey($session->id)->exists());
        $this->assertFalse(ClassroomSession::query()->where('first_starts_at', '>=', CarbonImmutable::parse('2026-12-14 21:35:00', 'UTC'))->whereKey($session->id)->exists());
    }

    public function test_a_booked_exam_shows_at_its_local_time_and_the_scheduler_starts_it_on_time(): void
    {
        $room = ClassroomRoom::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 1', 'active' => true]);
        $profile = ClassroomProfile::query()->create(['id' => (string) Str::uuid(), 'name' => 'Exam', 'app_mode' => 'off', 'web_mode' => 'off', 'exam_mode' => true, 'end_cleanup' => 'none']);

        app(ClassroomBooking::class)->book(['room_id' => $room->id, 'date' => '2026-12-14', 'start' => '23:34', 'end' => '23:40', 'kind' => 'exam', 'profile_id' => $profile->id, 'title' => 'Exam'], null);

        $calendar = app(ClassroomCalendar::class);
        $status = $calendar->status(collect([$room]))[$room->id];
        $this->assertNotNull($status['next'], 'the room is free until the exam, not "nothing booked"');
        $this->assertSame('23:34', $status['next']['start']->setTimezone('Europe/Athens')->format('H:i'));

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 21:34:30', 'UTC'));
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-14 21:34:30', 'UTC'));
        app(ClassroomScheduler::class)->tick();
        $run = ClassroomRun::query()->where('room_id', $room->id)->first();
        $this->assertNotNull($run, 'the scheduler starts the exam at 23:34 local');
        $this->assertSame(CarbonImmutable::parse('2026-12-14 21:34:00', 'UTC')->getTimestamp(), $run->starts_at->getTimestamp());
    }
}
