<?php

namespace Tests\Feature\Web;

use App\Models\Assets\SoftwareLicense;
use App\Models\Backup\BackupRun;
use App\Models\Classroom\ClassroomProfile;
use App\Models\Classroom\ClassroomRoom;
use App\Models\Classroom\ClassroomRoomDevice;
use App\Models\Classroom\ClassroomRun;
use App\Models\Classroom\ClassroomSession;
use App\Models\Network\NetworkAddress;
use App\Models\Network\NetworkSubnet;
use App\Models\Network\NetworkSwitch;
use App\Services\Assets\AssetRegistry;
use App\Services\Network\SwitchIngestor;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * The infrastructure pages (classrooms, network, relays, backups, assets, imaging) with data on them, and the messages their
 * actions flash, must be fully Turkish (GUI test round 2: switch list, relay cards, asset history, licence table, ...).
 */
class InfrastructureTurkishTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    /** Fixture data and product words that are written the same in every language. */
    private const DATA_WORDS = ['PC', 'Gi', 'sw', 'HP', 'Chrome', 'Ent', 'CS', 'Dr', 'Ada', 'AST', 'restic', 'exe', 'SENSOR', 'MON', 'ACME', 'sw1', 'sw2', 'sw3'];

    /** @param array<string,list<string>> $missing */
    private function collect(array &$missing, string $page, string $html): void
    {
        foreach (app(UiTextLocalizer::class)->untranslated($html, 'tr', self::DATA_WORDS) as $phrase) {
            // Generated tokens, file names and the raw folder error carried over in the session are data, not UI text.
            // Page headings built from admin data (a room name, an asset tag and name) sit in shared layout components.
            if (preg_match('/^(Lab 1|AST-\d+ - (Projector A|Old PC))( - (Classrooms|Assets) · DMS)?$/u', $phrase)) {
                continue;
            }
            if (preg_match('/^(dmsr_\S+|\S+\.dmsb|Folder \'.*)$/', $phrase)) {
                continue;
            }
            $missing[$phrase][] = $page;
        }
    }

    private function page(string $url): string
    {
        $r = $this->withSession(['locale' => 'en'])->get($url);
        $this->assertSame(200, $r->getStatusCode(), $url);

        return (string) $r->getContent();
    }

    public function test_infrastructure_pages_with_data_and_their_messages_are_turkish(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin);
        $missing = [];

        // ---- classrooms ----
        $room = ClassroomRoom::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 1', 'building' => 'North', 'site' => 'Main', 'capacity' => 20, 'active' => true]);
        $pc1 = $this->makeDevice(['hostname' => 'LAB1-PC01']);
        $pc2 = $this->makeDevice(['hostname' => 'LAB1-PC02']);
        foreach ([$pc1, $pc2] as $i => $pc) {
            ClassroomRoomDevice::query()->create(['id' => (string) Str::uuid(), 'room_id' => $room->id, 'device_id' => $pc->id, 'seat' => 'S'.($i + 1)]);
        }
        $profile = ClassroomProfile::query()->create(['id' => (string) Str::uuid(), 'name' => 'Exam profile', 'app_mode' => 'block', 'blocked_apps' => ['games'], 'web_mode' => 'allow', 'web_domains' => ['exam.example.com'], 'usb_block' => true, 'exam_mode' => true, 'block_messaging' => true, 'end_cleanup' => 'restart', 'enforce_interval_seconds' => 5]);
        ClassroomSession::query()->create(['id' => (string) Str::uuid(), 'title' => 'CS101', 'room_id' => $room->id, 'profile_id' => $profile->id, 'first_starts_at' => now()->addDay(), 'duration_minutes' => 60, 'recurrence' => 'weekly', 'recurrence_until' => now()->addMonths(2)->toDateString(), 'status' => 'active']);
        foreach (['admin.classroom.index', 'admin.classroom.rooms', 'admin.classroom.profiles', 'admin.classroom.timetable', 'admin.classroom.usage'] as $name) {
            $this->collect($missing, $name, $this->page(route($name)));
        }
        $this->collect($missing, 'classroom.room', $this->page(route('admin.classroom.room', ['roomId' => $room->id])));

        // ---- network ----
        NetworkSubnet::query()->create(['cidr' => '198.51.100.0/24', 'network_int' => ip2long('198.51.100.0'), 'prefix' => 24, 'name' => 'Lab network', 'origin' => 'manual']);
        NetworkAddress::query()->create(['ip' => '198.51.100.7', 'ip_int' => ip2long('198.51.100.7'), 'mac' => 'AA-BB-CC-00-00-07', 'hostname' => 'printer-1', 'vendor' => 'HP', 'status' => 'unknown', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $sw = NetworkSwitch::query()->create(['name' => 'sw1', 'address' => '198.51.100.2']);
        NetworkSwitch::query()->create(['name' => 'sw2', 'address' => '198.51.100.3', 'last_poll_status' => 'ok', 'last_polled_at' => now()->subMinutes(5)]);
        app(SwitchIngestor::class)->ingest($sw, [
            'interfaces' => [['if_index' => 1, 'name' => 'Gi1'], ['if_index' => 24, 'name' => 'Gi24']],
            'neighbors' => [['local_port' => 24, 'system_name' => 'core-1', 'chassis_id' => 'AA-BB-CC-00-00-99']],
            'fdb' => [['mac' => 'AA-BB-CC-00-00-07', 'vlan' => 20, 'if_index' => 1], ['mac' => '02-00-00-00-00-77', 'if_index' => 24]],
        ]);
        NetworkSwitch::query()->create(['name' => 'sw3', 'address' => '198.51.100.4']);
        foreach (['admin.network.index', 'admin.network.subnets', 'admin.network.unknown', 'admin.network.switches', 'admin.network.settings'] as $name) {
            $this->collect($missing, $name, $this->page(route($name)));
        }
        $this->collect($missing, 'network.switch', $this->page(route('admin.network.switches.show', ['switchId' => $sw->id])));
        $this->collect($missing, 'network.switch.fresh', $this->page(route('admin.network.switches.show', ['switchId' => NetworkSwitch::query()->where('name', 'sw3')->value('id')])));
        $this->collect($missing, 'network.search.none', $this->page(route('admin.network.search', ['q' => 'zzzz'])));
        $this->collect($missing, 'network.search.hit', $this->page(route('admin.network.search', ['q' => 'printer'])));
        $this->collect($missing, 'network.search.device', $this->page(route('admin.network.search', ['q' => 'LAB1-PC'])));

        // ---- relays ----
        $relays = $this->followingRedirects()->withSession(['locale' => 'en'])->post(route('admin.relays.store'), ['relay_id' => 'branch-north', 'name' => 'North branch', 'site' => 'Main']);
        $this->collect($missing, 'relays.token', (string) $relays->getContent());
        $this->collect($missing, 'relays', $this->page(route('admin.relays.index')));

        // ---- remote ----
        $this->collect($missing, 'remote.rules', $this->page(route('admin.remote.rules')));

        // ---- backups ----
        BackupRun::query()->create([
            'status' => 'success', 'trigger' => 'manual', 'finished_at' => now()->subDays(3), 'file_name' => 'dms-backup-1.dmsb', 'size_bytes' => 4096, 'encryption' => 'dmsr1', 'key_id' => 'a1b2c3d4e5f60718',
            'sha256' => str_repeat('ab', 32), 'verify_status' => 'ok', 'verify_level' => 'structure',
            'verify_detail' => 'Checksum matches. Encrypted container intact (5 chunk(s), key a1b2c3d4e5f60718). Manifest matches.',
            'drill_status' => 'ok', 'drill_at' => now()->subDay(),
            'drill_report' => ['source' => 'stored archive', 'level' => 'structure', 'seconds' => 0.4, 'checks' => [['name' => 'database file present', 'ok' => true, 'detail' => '4,096 bytes'], ['name' => 'SQLite integrity_check', 'ok' => true, 'detail' => 'ok']]],
        ]);
        app(\App\Services\Backup\BackupSettings::class)->set(['enabled' => true, 'recipient' => 'dmsr1:abc', 'key_id' => 'a1b2c3d4e5f60718'], $admin->id);
        $this->collect($missing, 'backups', $this->page(route('admin.backups.index')));
        $this->collect($missing, 'backups.verified', (string) $this->withSession(['locale' => 'en', 'status' => 'Backup verified.', 'status_detail' => 'Checksum matches. Encrypted container intact (5 chunk(s), key a1b2c3d4e5f60718). Manifest matches.'])->get(route('admin.backups.index'))->getContent());
        app(\App\Services\Backup\EndpointBackupService::class)->createPolicy([
            'name' => 'User data', 'target_type' => 'device', 'target_id' => $pc1->id, 'paths' => 'D:\\Data', 'repository' => 's3:https://s3.example.org/bucket/pcs',
            'restic_path' => 'C:\\Program Files\\restic\\restic.exe', 'restic_sha256' => str_repeat('a', 64), 'interval_hours' => 24, 'keep_last' => 14,
        ], [], $admin);
        $this->collect($missing, 'backups.endpoints',$this->page(route('admin.backups.endpoints')));
        $this->collect($missing, 'backups.endpoints.error', (string) $this->withSession(['locale' => 'en', 'errors' => (new \Illuminate\Support\ViewErrorBag)->put('default', new \Illuminate\Support\MessageBag(['endpoint' => ["Folder 'C:\\Windows\\System32': is a system or DMS folder; back up user data only."]]))])->get(route('admin.backups.endpoints'))->getContent());

        // ---- assets ----
        $registry = app(AssetRegistry::class);
        $asset = $registry->create(['name' => 'Projector A', 'kind' => 'projector', 'serial_number' => 'PJ-1', 'assigned_label' => 'Ada', 'purchase_date' => '2024-01-01', 'warranty_end' => '2028-01-01', 'warranty_provider' => 'Vendor'], $admin);
        $registry->update($asset, ['site' => 'Main', 'room' => 'B12', 'notes' => 'moved', 'status' => 'deployed', 'condition' => 'good', 'supplier' => 'ACME'], $admin);
        $registry->logService($asset, 'repair', 'Lamp replaced', 'started', $admin);
        $registry->assign($asset, null, null, $admin);
        $registry->retire($asset, 'disposed', 'recycled', 'old', $admin);
        $pcAsset = $registry->create(['name' => 'Old PC', 'kind' => 'computer', 'status' => 'deployed', 'purchase_date' => now()->subYears(6)->toDateString(), 'warranty_end' => now()->subYear()->toDateString()], $admin);
        $pcAsset->forceFill(['specs' => ['ram_gb' => 16, 'disk_gb' => 100]])->save();
        $registry->create(['name' => 'No data', 'kind' => 'computer', 'status' => 'deployed'], $admin);
        app(\App\Services\Assets\ReplacementPlanner::class)->save(['max_age_years' => 5, 'min_ram_gb' => 32, 'min_disk_gb' => 200, 'warranty_within_days' => 30, 'flag_expired_warranty' => '1']);
        SoftwareLicense::query()->create(['name' => 'Chrome Ent', 'match_pattern' => 'chrome', 'seats' => 5, 'license_key' => 'AAAAA-BBBBB-CCCCC-12345', 'expires_at' => now()->addMonth()->toDateString()]);
        foreach (['admin.assets.register', 'admin.assets.register.create', 'admin.assets.register.import', 'admin.assets.licences', 'admin.assets.planning', 'admin.assets.reports'] as $name) {
            $this->collect($missing, $name, $this->page(route($name)));
        }
        $this->collect($missing, 'assets.show', $this->page(route('admin.assets.register.show', ['assetId' => $asset->id])));
        $this->collect($missing, 'assets.show.pc', $this->page(route('admin.assets.register.show', ['assetId' => $pcAsset->id])));
        $this->collect($missing, 'assets.edit', $this->page(route('admin.assets.register.edit', ['assetId' => $asset->id])));
        $csv = \Illuminate\Http\UploadedFile::fake()->createWithContent('a.csv', "asset_tag,name,kind,status\nTV-1,Hall TV,bogus,deployed\nTV-2,Hall TV 2,monitor,weird\nTV-3,Hall TV 3,monitor,deployed\n");
        $preview = $this->withSession(['locale' => 'en'])->post(route('admin.assets.register.import.preview'), ['file' => $csv]);
        $this->collect($missing, 'assets.import.preview', (string) $preview->getContent());

        // ---- imaging ----
        $this->collect($missing, 'imaging.index', $this->page(route('admin.imaging.index')));
        $this->collect($missing, 'imaging.boot', $this->page(route('admin.imaging.boot')));

        // ---- messages flashed by the actions (fixed text, numbers filled in) ----
        $flashes = [
            'Screen lock sent to 2 PC(s).', 'Unlock sent to 2 PC(s).', 'Message sent to 2 PC(s).', 'Sign-out sent to 2 PC(s).', 'Restart sent to 2 PC(s).', 'Shutdown sent to 2 PC(s).',
            'The class was ended. Profiles are being taken off and the PCs are being reset.', 'Room saved.', 'Room deleted.', 'Lab profile saved.', 'Lab profile deleted.', 'Class added to the timetable.',
            'The class series was cancelled.', 'That class was cancelled.', 'There are no PCs in this room to act on.',
            'Subnet 198.51.100.0/24 added.', 'Use the form 192.168.10.0/24.', 'Saved.', 'Switch added. Use "Poll now" to read it.', 'Switch removed.', 'Rule removed.', 'Rule saved.',
            'Asset added: AST-00009', 'Saved. 3 field(s) changed and recorded in the history.', 'Nothing changed.', 'Recorded in the history.', 'The asset is now retired.', 'The asset is now disposed.',
            'Import done: 1 created, 1 updated.', 'Licence added.', 'Licence saved.', 'Licence removed.', 'Planning thresholds saved.',
            'Relay updated.', 'Encryption key set. The server keeps only the public half. Older backups can only be opened with the key they were made with.', 'Inventory sync done: 3 asset(s) created, 2 updated.', 'Discovery queued (it reads its own network information, nothing is sent): PC-01', 'Relay registered. Copy the token now: it is shown once.', 'Open enrolment tokens revoked.', 'Relay enabled.',
            'Backup created.', 'Backup failed. The reason is in the list below.', 'Verification failed. The reason is in the list below.', 'Restore drill passed (5 checks, 0.4 s).', 'Backup settings saved.',
            'A relay id may only hold letters, digits, dots, dashes and underscores, and must start with a letter or digit (for example branch-north).',
            'The warranty cannot end before the purchase date.', 'the warranty cannot end before the purchase date.',
            'The restic path must be an absolute Windows path ending in restic.exe (for example C:\\Program Files\\restic\\restic.exe).',
            'Give the restic repository (for example s3:https://s3.example.org/bucket/pcs or \\\\nas\\backups\\pcs).',
            'Policy deleted. Existing snapshots stay in the repository.', 'Endpoint backup policy created. Each computer first creates its own key, then backups start.',
        ];
        foreach ($flashes as $flash) {
            $this->collect($missing, 'flash', '<p>'.e($flash).'</p>');
        }

        $rows = [];
        foreach ($missing as $phrase => $pages) {
            $rows[] = $phrase.'   ['.implode(', ', array_unique($pages)).']';
        }
        if (($report = getenv('DMS_I18N_REPORT')) !== false && $report !== '') {
            file_put_contents($report, json_encode(array_map(fn ($p) => array_values(array_unique($p)), $missing), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->markTestSkipped(count($missing).' untranslated phrases written to '.$report);
        }
        $this->assertSame([], array_slice($rows, 0, 40), count($rows).' phrases on infrastructure pages have no Turkish translation (first 40 shown).');
    }
}
