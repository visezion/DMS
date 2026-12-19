<?php

namespace Tests\Feature\Classroom;

use App\Models\Classroom\ClassroomRoom;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** GUI test round 9: two rooms could get the same name. Names are unique, case-insensitive, also for Turkish letters. */
class RoomNameUniqueTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs($this->makeUser(['classroom.manage']));
    }

    public function test_a_second_room_with_the_same_name_is_refused(): void
    {
        $this->post(route('admin.classroom.rooms.store'), ['name' => 'Lab Ö'])->assertSessionHasNoErrors();
        $this->post(route('admin.classroom.rooms.store'), ['name' => ' lab ö '])->assertSessionHasErrors('name');
        $this->assertSame(1, ClassroomRoom::query()->count());
    }

    public function test_saving_a_room_under_its_own_name_still_works(): void
    {
        $this->post(route('admin.classroom.rooms.store'), ['name' => 'Lab 7'])->assertSessionHasNoErrors();
        $room = ClassroomRoom::query()->firstOrFail();

        $this->post(route('admin.classroom.rooms.update', $room->id), ['name' => 'Lab 7', 'capacity' => 20])->assertSessionHasNoErrors();
        $this->assertSame(20, (int) $room->fresh()->capacity);
    }
}
