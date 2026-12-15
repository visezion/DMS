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
        $this->get(route('admin.classroom.profiles'))->assertSee("confirm('Delete this room profile?", false);
        $this->get(route('admin.classroom.timetable'))->assertSee("confirm('Cancel this whole session series?", false);
        $this->get(route('admin.assets.licences'))->assertSee("confirm('Delete this license record?", false);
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

    // The expiry is shown like every other DMS date (2026-12-14 17:29 UTC): no month names, so it is the same in every language.
    public function test_round_3_a_relay_token_expiry_is_in_the_turkish_date_format(): void
    {
        $manager = $this->makeUser(['relays.view', 'relays.manage']);
        $html = (string) $this->withSession(['locale' => 'tr'])->actingAs($manager)->followingRedirects()->post(route('admin.relays.store'), [
            'relay_id' => 'branch-east', 'name' => 'East branch', 'site' => 'East', 'url' => 'https://relay-east.school.example',
        ])->getContent();

        $this->assertStringContainsString('data-relay-token', $html);
        $this->assertDoesNotMatchRegularExpression('/(Mon|Tue|Wed|Thu|Fri|Sat|Sun), (Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)/', $html);
        $this->assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2} \d{2}:\d{2} [A-Z+0-9]+/', $html);
    }

    public function test_round_3_a_folder_error_is_one_turkish_line_and_the_unc_example_has_two_backslashes(): void
    {
        $admin = $this->makeUser(['endpoint_backup.manage']);
        $html = (string) $this->withSession(['locale' => 'tr', 'folder_error' => ['C:\\Windows\\System32', 'is a system or DMS folder; back up user data only.']])
            ->actingAs($admin)->get(route('admin.backups.endpoints'))->getContent();

        $this->assertSame(1, substr_count($html, 'C:\\Windows\\System32'));
        $this->assertStringContainsString('Klasör', $html);
        $this->assertStringContainsString('bir sistem veya DMS klasörüdür', $html);
        $this->assertStringNotContainsString("Folder 'C:", $html);
        $this->assertStringContainsString('\\\\nas\\backups\\pcs', $html);
        $this->assertStringNotContainsString('İlke Sil', $html);

        $en = (string) $this->withSession(['locale' => 'en'])->actingAs($admin)->get(route('admin.backups.endpoints'))->getContent();
        $this->assertStringContainsString('\\\\nas\\backups\\pcs', $en);
    }

    public function test_round_3_licence_and_verification_words_and_help_quotes_are_clean_turkish(): void
    {
        $loc = app(\App\Support\UiTextLocalizer::class);
        $this->assertSame('(3 fazla)', $loc->translatePlain('(over by 3)', 'tr')['text']);
        $this->assertSame('hak sayısından fazla kurulum', $loc->translatePlain('more installs than seats', 'tr')['text']);
        $this->assertSame('Tamam', $loc->translatePlain('OK', 'tr')['text']);
        $this->assertSame('İlkeyi sil', $loc->translatePlain('Delete policy', 'tr')['text']);

        // no Turkish text carries a visible backslash before a quote
        foreach (glob(lang_path('tr/runtime/*.php')) ?: [] as $file) {
            foreach ((array) require $file as $key => $value) {
                $this->assertStringNotContainsString('\\"', (string) $value, basename($file).': '.$key);
            }
        }
    }

    public function test_round_3_the_unfinished_upload_note_is_translatable(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.imaging.boot'))->getContent();
        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.imaging.boot'))->getContent();

        $this->assertStringContainsString("'An upload of {name} ({size}) did not finish.", $en);
        $this->assertStringNotContainsString('did not finish', $tr);
        $this->assertStringContainsString('{name} ({size}) dosyasının yüklenmesi tamamlanmadı', $tr);
    }

    public function test_round_4_asset_edit_needs_a_name_like_create_and_retire_asks_first(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->post(route('admin.assets.register.store'), ['name' => 'Spare monitor']);
        $asset = \App\Models\Assets\Asset::query()->where('name', 'Spare monitor')->firstOrFail();

        $this->post(route('admin.assets.register.update', ['assetId' => $asset->id]), ['name' => '', 'model' => '', 'serial_number' => '', 'purchase_cost' => ''])->assertSessionHasErrors('name');
        $this->assertSame('Spare monitor', $asset->fresh()->name);

        $this->get(route('admin.assets.register.show', ['assetId' => $asset->id]))->assertSee("confirm('Retire or dispose of this asset?", false);
    }

    public function test_round_4_help_names_permissions_by_label_and_the_turkish_imaging_texts_exist(): void
    {
        $help = (string) file_get_contents(resource_path('page-help/assets-helpdesk-classroom.php'));
        $this->assertDoesNotMatchRegularExpression('/(assets\.(view|manage)|classroom\.(view|manage|teach)|devices\.read)/', $help);

        $dict = require base_path('lang/tr/runtime/gui-r4-infrastructure.php');
        $this->assertArrayHasKey('Seal this PC', $dict);
        $this->assertArrayHasKey('"#" image created. Now add its first version.', $dict);
    }

    public function test_round_4_the_new_image_flash_is_turkish_and_keeps_the_typed_name(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = (string) $this->withSession(['locale' => 'tr'])->followingRedirects()
            ->post(route('admin.imaging.store'), ['name' => 'Lab Win11', 'architecture' => 'amd64'])->getContent();

        $this->assertStringContainsString('imajı oluşturuldu', $html);
        $this->assertStringContainsString('Lab Win11', $html);
        $this->assertStringNotContainsString('image created', $html);
    }

    public function test_round_4_the_retire_confirm_is_turkish_in_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->post(route('admin.assets.register.store'), ['name' => 'Old projector']);
        $asset = \App\Models\Assets\Asset::query()->where('name', 'Old projector')->firstOrFail();

        $html = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.assets.register.show', ['assetId' => $asset->id]))->getContent();
        $this->assertStringContainsString('Bu varlık kullanımdan kaldırılsın veya elden çıkarılsın mı?', $html);
        $this->assertStringNotContainsString('Retire or dispose of this asset?', $html);
    }
}
