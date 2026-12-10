<?php

namespace Tests\Feature\Web;

use App\Models\Assets\SoftwareLicense;
use App\Models\Classroom\ClassroomProfile;
use App\Models\Classroom\ClassroomRoom;
use App\Models\Classroom\ClassroomRoomDevice;
use App\Models\Classroom\ClassroomRun;
use App\Models\Classroom\ClassroomSession;
use App\Models\Network\NetworkAddress;
use App\Services\Assets\AssetCsv;
use App\Services\Backup\EndpointBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** GUI test round 2, infrastructure group: confirmations, kept input, honest messages for offline PCs, address search, import checks. */
class InfrastructureFixesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function room(string $name = 'Lab 1', ?\DateTimeInterface $lastSeen = null): array
    {
        $room = ClassroomRoom::query()->create(['id' => (string) Str::uuid(), 'name' => $name, 'active' => true]);
        $devices = [];
        foreach ([1, 2] as $i) {
            $d = $this->makeDevice(['last_seen_at' => $lastSeen ?? now()]);
            ClassroomRoomDevice::query()->create(['id' => (string) Str::uuid(), 'room_id' => $room->id, 'device_id' => $d->id, 'seat' => 'S'.$i]);
            $devices[] = $d;
        }

        return [$room, $devices];
    }

    public function test_destructive_forms_ask_before_they_run(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        [$room] = $this->room();
        $profile = ClassroomProfile::query()->create(['id' => (string) Str::uuid(), 'name' => 'P', 'app_mode' => 'off', 'web_mode' => 'off', 'end_cleanup' => 'none', 'enforce_interval_seconds' => 5]);
        ClassroomSession::query()->create(['id' => (string) Str::uuid(), 'title' => 'CS101', 'room_id' => $room->id, 'first_starts_at' => now()->addDay(), 'duration_minutes' => 60, 'recurrence' => 'weekly', 'recurrence_until' => now()->addMonth()->toDateString(), 'status' => 'active']);
        SoftwareLicense::query()->create(['name' => 'Chrome Ent', 'match_pattern' => 'chrome', 'seats' => 5]);

        $this->get(route('admin.classroom.rooms'))->assertSee("confirm('Delete this room?", false);
        $this->get(route('admin.classroom.profiles'))->assertSee("confirm('Delete this lab profile?", false);
        $this->get(route('admin.classroom.timetable'))->assertSee("confirm('Cancel this whole class series?", false);
        $this->get(route('admin.assets.licences'))->assertSee("confirm('Delete this licence record?", false);
        $this->post(route('admin.remote.rules.save'), ['device_group_id' => '', 'mode' => 'consent_required', 'max_minutes' => 30]);
        $this->get(route('admin.remote.rules'))->assertSee("confirm('Remove this rule?", false);
        $this->assertNotNull($profile->id);
    }

    public function test_a_failed_room_save_keeps_what_was_typed_and_only_in_that_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        [$room] = $this->room('Saved room');

        $this->from(route('admin.classroom.rooms'))->post(route('admin.classroom.rooms.store'), ['_form' => 'new', 'name' => str_repeat('N', 200), 'capacity' => '-5'])->assertRedirect(route('admin.classroom.rooms'));
        $page = $this->get(route('admin.classroom.rooms'))->assertOk();
        $html = (string) $page->getContent();
        $this->assertStringContainsString(str_repeat('N', 200), $html, 'the typed name comes back');
        $this->assertStringContainsString('value="-5"', $html, 'the typed seats come back');
        $this->assertSame(1, substr_count($html, str_repeat('N', 200)), 'only the Add form is filled, not the edit form of another room');
        $this->assertStringContainsString('value="Saved room"', $html);
    }

    public function test_room_controls_say_when_the_pcs_are_offline_and_the_confirm_names_all_pcs(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        [$room, $devices] = $this->room('Lab 1', now()->subDay());

        $this->post(route('admin.classroom.room.lock', ['roomId' => $room->id]), [])->assertSessionHas('classroom_note', 2)->assertSessionHas('status', 'Screen lock sent to 2 PC(s).');
        $this->post(route('admin.classroom.room.lock', ['roomId' => $room->id]), ['device_ids' => [$devices[0]->id]])->assertSessionHas('classroom_note', 1);
        $page = $this->withSession(['classroom_note' => 2, 'status' => 'Screen lock sent to 2 PC(s).'])->get(route('admin.classroom.room', ['roomId' => $room->id]))->assertOk();
        $page->assertSee('data-classroom-offline', false)->assertSee('2 PC(s) are offline.', false);
        $page->assertSee('Restart all PCs of this room?', false)->assertSee('Restart the selected PCs?', false)->assertSee('Sign out all PCs of this room?', false);

        [$online] = $this->room('Lab 2');
        $this->post(route('admin.classroom.room.unlock', ['roomId' => $online->id]), [])->assertSessionMissing('classroom_note');
    }

    public function test_the_address_finder_finds_enrolled_computers_by_name(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $withAddress = $this->makeDevice(['hostname' => 'LAB1-PC01']);
        $this->makeDevice(['hostname' => 'LAB1-PC02']);
        NetworkAddress::query()->create(['ip' => '10.1.1.5', 'ip_int' => ip2long('10.1.1.5'), 'mac' => 'AA-BB-CC-00-00-05', 'device_id' => $withAddress->id, 'hostname' => 'pc-one', 'status' => 'enrolled', 'first_seen_at' => now(), 'last_seen_at' => now()]);

        $html = (string) $this->get(route('admin.network.search', ['q' => 'LAB1']))->assertOk()->getContent();
        $this->assertStringContainsString('10.1.1.5', $html, 'an address of an enrolled computer is found by the computer name');
        $this->assertStringContainsString('LAB1-PC02', $html, 'a computer without an address is still listed');
        $this->assertStringNotContainsString('data-search-empty', $html);

        $this->get(route('admin.network.search', ['q' => 'nothing-like-this']))->assertSee('data-search-empty', false)->assertSee('Nothing found.');
    }

    public function test_a_restic_repository_must_look_like_one(): void
    {
        foreach (['s3:https://s3.example.org/bucket/pcs', 'sftp:user@host:/path', 'rest:https://host:8000/', 'D:\\Backups\\pcs', '\\\\nas\\backups\\pcs', '/srv/backups', 'rclone:remote:path'] as $ok) {
            $this->assertTrue(EndpointBackupService::looksLikeRepository($ok), $ok);
        }
        foreach (['not a repo <b>', 'repo', '', "x\ny", 'http://example.org', 's3:', 'C:'] as $bad) {
            $this->assertFalse(EndpointBackupService::looksLikeRepository($bad), $bad);
        }
    }

    public function test_the_csv_import_flags_an_unknown_kind_and_a_warranty_before_the_purchase(): void
    {
        $parsed = app(AssetCsv::class)->parse("asset_tag,name,kind,status,purchase_date,warranty_end\nA-1,Ok,monitor,deployed,,\nA-2,Bad kind,bogus,deployed,,\nA-3,Bad dates,monitor,deployed,2030-01-01,2020-01-01\n");
        $this->assertCount(1, $parsed['rows']);
        $this->assertContains("Line 3: unknown kind 'bogus'.", $parsed['errors']);
        $this->assertContains('Line 4: the warranty cannot end before the purchase date.', $parsed['errors']);
    }

    public function test_the_asset_form_rejects_a_warranty_that_ends_before_the_purchase(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->post(route('admin.assets.register.store'), ['name' => 'X', 'purchase_date' => '2030-01-01', 'warranty_end' => '2020-01-01'])->assertSessionHasErrors('warranty_end');
        $form = (string) $this->get(route('admin.assets.register.create'))->getContent();
        $this->assertStringContainsString('Physical condition', $form, 'status and condition no longer share a label in Turkish');
    }

    public function test_a_relay_id_error_says_what_is_allowed(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->post(route('admin.relays.store'), ['relay_id' => 'bad id!', 'name' => 'x'])->assertSessionHasErrors(['relay_id' => 'A relay id may only hold letters, digits, dots, dashes and underscores, and must start with a letter or digit (for example branch-north).']);
    }

    public function test_an_old_upload_note_can_be_dismissed(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = (string) $this->get(route('admin.imaging.boot'))->assertOk()->getContent();
        $this->assertStringContainsString('data-up-forget', $html);
        $this->assertStringContainsString("localStorage.removeItem('dms-imaging-upload-' + root.dataset.kind)", $html);
    }
}
