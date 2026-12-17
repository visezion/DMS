<?php

namespace Tests\Feature\Web;

use App\Models\Classroom\ClassroomRoom;
use App\Models\Classroom\ClassroomRoomDevice;
use App\Models\Classroom\ClassroomRun;
use App\Models\Classroom\ClassroomSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Rooms desk: the Floor plan, with rooms and as an empty floor. */
class ModernDeskRoomsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_empty_floor_draws_the_outline_and_keeps_the_call_to_action(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.classroom.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-desk="rooms"', $html);
        $this->assertStringContainsString('class="mu-only mu-desk-rooms"', $html);
        $this->assertStringContainsString('Floor plan', $html);
        $this->assertStringContainsString('class="mu-rooms-plan"', $html);
        $this->assertStringContainsString('mu-rooms-cta', $html);
        $this->assertStringContainsString(route('admin.classroom.rooms'), $html);
    }

    public function test_rooms_become_blocks_with_seat_dots_and_a_host(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $room = ClassroomRoom::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 12', 'active' => true, 'capacity' => 20]);
        $online = $this->makeDevice();
        $online->forceFill(['last_seen_at' => now()])->save();
        $idle = $this->makeDevice();
        $idle->forceFill(['last_seen_at' => now()->subDay()])->save();
        foreach ([$online, $idle] as $i => $d) {
            ClassroomRoomDevice::query()->create(['id' => (string) Str::uuid(), 'room_id' => $room->id, 'device_id' => $d->id, 'seat' => 'S'.($i + 1)]);
        }
        $session = ClassroomSession::query()->create([
            'id' => (string) Str::uuid(), 'title' => 'CS101 lab', 'room_id' => $room->id, 'first_starts_at' => now()->subMinutes(10),
            'duration_minutes' => 70, 'recurrence' => 'none', 'status' => 'active',
        ]);
        ClassroomRun::query()->create([
            'id' => (string) Str::uuid(), 'session_id' => $session->id, 'room_id' => $room->id, 'title' => 'CS101 lab', 'state' => 'active', 'exam_mode' => false,
            'starts_at' => now()->subMinutes(10), 'ends_at' => now()->addHour(),
        ]);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.classroom.index'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-rooms-room', $html);
        $this->assertStringContainsString('data-state="live"', $html);
        $this->assertStringContainsString('Lab 12', $html);
        $this->assertStringContainsString('CS101 lab', $html);
        $this->assertSame(2, substr_count($html, 'class="mu-rooms-seat"'));
        $this->assertStringContainsString('data-on="1"', $html);
        $this->assertStringContainsString(route('admin.classroom.room', ['roomId' => $room->id]), $html);
        $this->assertStringNotContainsString('class="mu-rooms-plan"', $html);

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.classroom.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Kat planı', $tr);
        $this->assertStringContainsString('oturum sürüyor', $tr);
    }

    public function test_empty_floor_is_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.classroom.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Kat planı', $tr);
        $this->assertStringContainsString('Her oda yukarıdan görünür', $tr);
    }
}
