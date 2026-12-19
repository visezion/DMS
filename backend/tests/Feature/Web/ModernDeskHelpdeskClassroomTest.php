<?php

namespace Tests\Feature\Web;

use App\Models\Classroom\ClassroomProfile;
use App\Models\Classroom\ClassroomRoom;
use App\Models\Classroom\ClassroomRoomDevice;
use App\Models\Classroom\ClassroomRun;
use App\Models\Classroom\ClassroomSession;
use App\Models\Helpdesk\KbArticle;
use App\Services\Helpdesk\TicketService;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Helpdesk and Rooms apps: the ticket thread, scorecard, library, seating plan, agenda, heat floor and the restyled forms. */
class ModernDeskHelpdeskClassroomTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function ticket(): \App\Models\Helpdesk\Ticket
    {
        return app(TicketService::class)->create(['subject' => 'Projector shows no signal', 'type' => 'incident', 'priority' => 'high', 'description' => 'Please look before class.', 'requester' => 'ayse@example.edu'], null);
    }

    private function room(): ClassroomRoom
    {
        $room = ClassroomRoom::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 9', 'active' => true, 'capacity' => 12]);
        $d1 = $this->makeDevice();
        $d1->forceFill(['last_seen_at' => now()])->save();
        $d2 = $this->makeDevice();
        $d2->forceFill(['last_seen_at' => now()->subDay()])->save();
        foreach ([$d1, $d2] as $i => $d) {
            ClassroomRoomDevice::query()->create(['id' => (string) Str::uuid(), 'room_id' => $room->id, 'device_id' => $d->id, 'seat' => 'A'.($i + 1)]);
        }

        return $room;
    }

    private function startRun(ClassroomRoom $room, string $state = 'active', bool $exam = true): ClassroomRun
    {
        $profile = ClassroomProfile::query()->create(['id' => (string) Str::uuid(), 'name' => 'Strict', 'app_mode' => 'off', 'web_mode' => 'off', 'exam_mode' => $exam, 'end_cleanup' => 'none', 'enforce_interval_seconds' => 5]);
        $session = ClassroomSession::query()->create([
            'id' => (string) Str::uuid(), 'title' => 'Algorithms midterm', 'room_id' => $room->id, 'profile_id' => $profile->id, 'first_starts_at' => now()->subMinutes(10),
            'duration_minutes' => 90, 'recurrence' => 'none', 'status' => 'active',
        ]);

        return ClassroomRun::query()->create([
            'id' => (string) Str::uuid(), 'session_id' => $session->id, 'room_id' => $room->id, 'profile_id' => $profile->id, 'title' => 'Algorithms midterm', 'state' => $state, 'exam_mode' => $exam,
            'starts_at' => now()->subMinutes(10), 'ends_at' => now()->addHour(),
        ]);
    }

    public function test_ticket_is_a_thread_and_keeps_every_classic_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $t = $this->ticket();

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.helpdesk.show', ['ticketId' => $t->id]))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only hd-th', $html);
        $this->assertStringContainsString('data-mu-desk="helpdesk-ticket"', $html);
        $this->assertStringContainsString('data-ticket-layout', $html);
        $this->assertStringContainsString('data-ticket-side', $html);
        $this->assertStringContainsString('action="'.route('admin.helpdesk.comment', ['ticketId' => $t->id]).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.helpdesk.status', ['ticketId' => $t->id]).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.helpdesk.update', ['ticketId' => $t->id]).'"', $html);
        $this->assertStringContainsString('name="visibility"', $html);
        $this->assertStringContainsString('[data-ticket-summary] { display: none !important; }', $html);
        $this->assertStringContainsString('data-ticket-summary', $html);
    }

    public function test_helpdesk_sheets_and_library_render_with_the_classic_fields(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        KbArticle::query()->create(['id' => (string) Str::uuid(), 'title' => 'Reset a password', 'slug' => 'reset-a-password', 'category' => 'Accounts', 'body_markdown' => '# Steps', 'status' => 'draft']);

        $create = (string) $this->withSession(['locale' => 'en'])->get(route('admin.helpdesk.create'))->assertOk()->getContent();
        $this->assertStringContainsString('lg-app hd-app', $create);
        $this->assertStringContainsString('action="'.route('admin.helpdesk.store').'"', $create);
        foreach (['subject', 'type', 'priority', 'requester', 'category', 'description', 'device_id', 'asset_id', 'team', 'assignee_user_id'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $create, $field);
        }

        $settings = (string) $this->withSession(['locale' => 'en'])->get(route('admin.helpdesk.settings'))->assertOk()->getContent();
        $this->assertStringContainsString('data-hd-settings', $settings);
        $this->assertStringContainsString('action="'.route('admin.helpdesk.settings.sla').'"', $settings);
        $this->assertStringContainsString('action="'.route('admin.helpdesk.settings.auto').'"', $settings);
        $this->assertStringContainsString('action="'.route('admin.helpdesk.settings.self').'"', $settings);
        $this->assertStringContainsString('role="switch" name="rotate"', $settings);

        $kb = (string) $this->withSession(['locale' => 'en'])->get(route('admin.helpdesk.kb'))->assertOk()->getContent();
        $this->assertStringContainsString('data-mu-desk="helpdesk-kb"', $kb);
        $this->assertStringContainsString('class="hd-book"', $kb);
        $this->assertStringContainsString(route('admin.helpdesk.kb.show', ['slug' => 'reset-a-password']), $kb);
        $this->assertStringContainsString('Reset a password', $kb);
        $this->assertStringContainsString('data-kb-list', $kb);

        $this->get(route('admin.helpdesk.kb.create'))->assertOk()->assertSee('data-kb-form', false);
        $this->get(route('admin.helpdesk.kb.show', ['slug' => 'reset-a-password']))->assertOk()->assertSee('data-kb-reader', false);
    }

    public function test_reports_scorecard_shows_the_numbers(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->ticket();

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.helpdesk.reports'))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-desk="helpdesk-reports"', $html);
        $this->assertStringContainsString('hd-rp__big', $html);
        $this->assertStringContainsString('hd-ring', $html);
        $this->assertSame(3, preg_match_all('/ data-reports-classic>|data-reports-classic[ >=]/', preg_replace('/<style.*?<\/style>/s', '', $html)));
        $this->assertStringContainsString('name="days"', $html);
    }

    public function test_room_live_view_is_a_seating_plan_with_the_same_teacher_controls(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $room = $this->room();
        $this->startRun($room);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.classroom.room', ['roomId' => $room->id]))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-desk="classroom-room"', $html);
        $this->assertStringContainsString('data-state="strict"', $html);
        $this->assertSame(2, preg_match_all('/<label[^>]*data-device-card/', $html), 'one tile per PC');
        $this->assertStringContainsString('data-online="1"', $html);
        $this->assertStringContainsString('data-online="0"', $html);
        foreach (['lock', 'unlock', 'message', 'logoff', 'power', 'end'] as $action) {
            $this->assertStringContainsString(route('admin.classroom.room.'.$action, ['roomId' => $room->id]), $html, $action);
        }
        // The confirmations of the dangerous buttons are still there.
        $this->assertStringContainsString('data-confirm-all=', $html);
        $this->assertStringContainsString('name="device_ids[]"', $html);
        $this->assertStringContainsString('data-mu-room-count="online"', $html);
    }

    public function test_agenda_heat_floor_and_management_pages_render(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $room = $this->room();
        $run = $this->startRun($room);

        $agenda = (string) $this->withSession(['locale' => 'en'])->get(route('admin.classroom.timetable'))->assertOk()->getContent();
        $this->assertStringContainsString('data-mu-desk="classroom-agenda"', $agenda);
        $this->assertStringContainsString('class="cr-ev"', $agenda);
        $this->assertStringContainsString('action="'.route('admin.classroom.runs.cancel', ['runId' => $run->id]).'"', $agenda);
        $this->assertStringContainsString('action="'.route('admin.classroom.timetable.store').'"', $agenda);

        $usage = (string) $this->withSession(['locale' => 'en'])->get(route('admin.classroom.usage', ['days' => 30]))->assertOk()->getContent();
        $this->assertStringContainsString('data-mu-desk="classroom-usage"', $usage);
        $this->assertSame(17, substr_count($usage, 'class="cr-lamp"'), 'one lamp per hour of 06 to 22');
        $this->assertStringContainsString(route('admin.classroom.usage', ['days' => 7]), $usage);

        $rooms = (string) $this->withSession(['locale' => 'en'])->get(route('admin.classroom.rooms'))->assertOk()->getContent();
        $this->assertStringContainsString('class="mu-only cr-rs"', $rooms);
        $this->assertStringContainsString('action="'.route('admin.classroom.rooms.update', ['roomId' => $room->id]).'"', $rooms);
        $this->assertStringContainsString('action="'.route('admin.classroom.rooms.delete', ['roomId' => $room->id]).'"', $rooms);

        $profiles = (string) $this->withSession(['locale' => 'en'])->get(route('admin.classroom.profiles'))->assertOk()->getContent();
        $this->assertStringContainsString('data-switches', $profiles);
        $this->assertStringContainsString('role="switch" name="exam_mode"', $profiles);
        $this->assertStringContainsString('action="'.route('admin.classroom.profiles.store').'"', $profiles);

        $cal = (string) $this->withSession(['locale' => 'en'])->get(route('admin.classroom.calendar'))->assertOk()->getContent();
        $this->assertStringContainsString('#book fieldset', $cal);
        $this->assertStringContainsString('action="'.route('admin.classroom.calendar.book').'"', $cal);
    }

    public function test_every_page_is_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $t = $this->ticket();
        $room = $this->room();
        $this->startRun($room);
        KbArticle::query()->create(['id' => (string) Str::uuid(), 'title' => 'Reset a password', 'slug' => 'reset-a-password', 'category' => '', 'body_markdown' => 'Steps', 'status' => 'draft']);

        $pages = [
            route('admin.helpdesk.show', ['ticketId' => $t->id]), route('admin.helpdesk.create'), route('admin.helpdesk.settings'), route('admin.helpdesk.reports'),
            route('admin.helpdesk.kb'), route('admin.helpdesk.kb.create'), route('admin.helpdesk.kb.show', ['slug' => 'reset-a-password']),
            route('admin.classroom.room', ['roomId' => $room->id]), route('admin.classroom.timetable'), route('admin.classroom.usage'),
            route('admin.classroom.rooms'), route('admin.classroom.profiles'), route('admin.classroom.calendar'),
        ];
        foreach ($pages as $url) {
            $en = (string) $this->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
            // The ticket page's classic summary list carries a Tailwind variant with a greater-than sign in a class; the checker reads its tail as text. It is
            // markup, never shown, and the classic page test (ThemeUiRound2Test) pins that class, so it is skipped here.
            $missing = array_values(array_filter(app(UiTextLocalizer::class)->untranslated($en, 'tr'), fn ($p) => ! str_starts_with((string) $p, 'div]:min-w-0')));
            $this->assertSame([], $missing, $url);
        }
        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.classroom.usage'))->assertOk()->getContent();
        $this->assertStringContainsString('Kullanım', $tr);
    }
}
