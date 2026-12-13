<?php

namespace Tests\Feature\Classroom;

use App\Models\Classroom\ClassroomProfile;
use App\Models\Classroom\ClassroomRoom;
use App\Models\Classroom\ClassroomSession;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class ClassroomGuiFixesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function room(): ClassroomRoom
    {
        return ClassroomRoom::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 9', 'active' => true]);
    }

    private function freeze(): void
    {
        $t0 = CarbonImmutable::parse('2026-12-07 05:00:00', 'UTC');
        Carbon::setTestNow($t0);
        CarbonImmutable::setTestNow($t0);
    }

    private function payload(ClassroomRoom $room, array $extra = []): array
    {
        return $extra + ['title' => 'Maths', 'room_id' => $room->id, 'starts_at' => '2026-12-07T09:00', 'duration_minutes' => 60, 'recurrence' => 'none'];
    }

    public function test_validation_messages_use_the_visible_labels(): void
    {
        $this->actingAs($this->makeUser(['classroom.manage']));
        $this->post('/admin/classrooms/manage/rooms', ['name' => 'X', 'capacity' => 99999])->assertSessionHasErrors('capacity');
        $this->assertStringContainsString('Seats', session('errors')->first('capacity'));

        $this->post('/admin/classrooms/manage/profiles', ['name' => 'P', 'app_mode' => 'off', 'web_mode' => 'nope', 'end_cleanup' => 'none'])->assertSessionHasErrors('web_mode');
        $this->assertStringContainsString('Websites', session('errors')->first('web_mode'));
        $this->assertStringNotContainsString('web mode', session('errors')->first('web_mode'));

        $room = $this->room();
        $this->post('/admin/classrooms/manage/timetable', $this->payload($room, ['starts_at' => 'not-a-date']))->assertSessionHasErrors('starts_at');
        $this->assertStringContainsString('Starts', session('errors')->first('starts_at'));
    }

    public function test_profile_summary_shows_the_form_labels_not_raw_codes(): void
    {
        $this->actingAs($this->makeUser(['classroom.manage']));
        ClassroomProfile::query()->create(['id' => (string) Str::uuid(), 'name' => 'Exam', 'web_mode' => 'allow', 'app_mode' => 'off', 'web_domains' => ['a.example.com'], 'end_cleanup' => 'none', 'enforce_interval_seconds' => 5]);
        $this->get('/admin/classrooms/manage/profiles')->assertOk()
            ->assertSee('Only the listed sites open')->assertSee('No program limits')
            ->assertDontSee('web: allow', false)->assertDontSee('programs: off', false);
    }

    public function test_without_an_organisation_time_zone_the_browser_zone_is_used_and_storage_stays_utc(): void
    {
        $this->freeze();
        $this->actingAs($this->makeUser(['classroom.manage']));
        $room = $this->room();

        $this->get('/admin/classrooms/manage/timetable')->assertOk()->assertSee('name="browser_timezone"', false)->assertSee('time zone of your browser');

        $this->post('/admin/classrooms/manage/timetable', $this->payload($room, ['browser_timezone' => 'Europe/Istanbul']))->assertRedirect();
        $session = ClassroomSession::query()->firstOrFail();
        $this->assertSame('2026-12-07 06:00:00', $session->first_starts_at->utc()->format('Y-m-d H:i:s'), '09:00 in Istanbul (UTC+3) is 06:00 UTC');
        $this->get('/admin/classrooms/manage/timetable')->assertSee('data-utc="2026-12-07T06:00:00+00:00"', false);
    }

    public function test_an_organisation_time_zone_wins_over_the_browser_and_is_named_on_the_page(): void
    {
        $this->freeze();
        app(\App\Services\Settings\SettingsService::class)->set('org.timezone', 'Europe/Istanbul');
        config(['app.timezone' => 'Europe/Istanbul']);
        $this->actingAs($this->makeUser(['classroom.manage']));
        $room = $this->room();

        $this->get('/admin/classrooms/manage/timetable')->assertOk()->assertSee('(Europe/Istanbul)')->assertDontSee('name="browser_timezone"', false);
        $this->post('/admin/classrooms/manage/timetable', $this->payload($room, ['browser_timezone' => 'America/New_York']))->assertRedirect();
        $this->assertSame('2026-12-07 06:00:00', ClassroomSession::query()->firstOrFail()->first_starts_at->utc()->format('Y-m-d H:i:s'));
        $this->get('/admin/classrooms/usage')->assertOk()->assertSee('Europe/Istanbul');
    }

    public function test_the_room_page_uses_the_in_page_confirm_window_not_the_browser_one(): void
    {
        $this->actingAs($this->makeUser(['classroom.manage']));
        $room = $this->room();
        $html = $this->get('/admin/classrooms/rooms/'.$room->id)->assertOk()->getContent();
        $this->assertStringNotContainsString('window.confirm', $html);
        $this->assertStringContainsString('data-confirm-ticked=', $html);
        $this->assertStringContainsString('data-confirm-message', $html);
    }
}
