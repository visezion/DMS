<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Services\Dashboard\ServerResources;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * The board that was the Command Center page: in the modern Overview window (partials/command-center/board), with its Fleet
 * orbit on the modern Groups page (partials/modern-desk/fleet-orbit). Real data only, the same permissions.
 */
class OverviewBoardTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function device(string $host, string $status = 'online', ?\DateTimeInterface $seen = null): Device
    {
        return Device::query()->create(['hostname' => $host, 'os_name' => 'Windows 11', 'os_version' => '1', 'agent_version' => '1.15.12', 'status' => $status, 'last_seen_at' => $seen ?? now()->subMinute()]);
    }

    private function filledFleet(): void
    {
        $this->device('LAB-PC-01');
        $this->device('LAB-PC-02');
        $this->device('LAB-PC-OLD', 'online', now()->subDay());
        $this->device('LAB-PC-NEW', 'pending');
        $this->device('LAB-PC-BAD', 'quarantined');
        $pc = Device::query()->where('hostname', 'LAB-PC-01')->first();
        $job = DmsJob::query()->create(['job_type' => 'install_package', 'status' => 'failed', 'priority' => 100, 'payload' => ['package_name' => 'Firefox'], 'target_type' => 'device', 'target_id' => (string) $pc->id]);
        JobRun::query()->create(['job_id' => $job->id, 'device_id' => $pc->id, 'status' => 'failed']);
        JobRun::query()->create(['job_id' => $job->id, 'device_id' => Device::query()->where('hostname', 'LAB-PC-02')->value('id'), 'status' => 'success']);
    }

    private function group(string $name, Device ...$devices): DeviceGroup
    {
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => $name]);
        foreach ($devices as $device) {
            DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $device->id, 'created_at' => now()]);
        }

        return $group;
    }

    /** The board only (the classic Overview below it is not part of it). */
    private function board(string $locale = 'en'): string
    {
        $html = (string) $this->withSession(['locale' => $locale])->get(route('admin.dashboard'))->assertOk()->getContent();
        $start = strpos($html, '<section class="mu-only mu-ccboard"');
        $this->assertNotFalse($start);

        return substr($html, $start, strpos($html, '<style>', $start) - $start);
    }

    /** The Fleet orbit of the Groups page only. */
    private function orbit(): string
    {
        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.groups'))->assertOk()->getContent();
        $start = strpos($html, '<div class="mu-fleetorbit"');
        $this->assertNotFalse($start, 'The Fleet orbit is on the Groups page.');

        return substr($html, $start, strpos($html, '<style>', $start) - $start);
    }

    public function test_the_board_shows_live_numbers_and_links_every_area(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->filledFleet();

        $html = $this->board();

        // Each number once: the hero has no device or job counts; the control graph does.
        $this->assertStringNotContainsString('managed devices', $html);
        $this->assertStringContainsString('Refreshes every minute', $html);
        $this->assertStringContainsString('2 of 5 online', $html);
        $this->assertStringContainsString('1 job run(s) failed in the last 7 days.', $html);
        $this->assertStringContainsString('1 device(s) are quarantined.', $html);
        // Fleet map: one square per device with the right state, each linking to its device page.
        $this->assertSame(2, substr_count($html, 'class="on"'));
        $this->assertSame(1, substr_count($html, 'class="off"'));
        $this->assertSame(1, substr_count($html, 'class="pending"'));
        $this->assertSame(1, substr_count($html, 'class="quarantined"'));
        $this->assertStringContainsString(route('admin.devices.show', ['deviceId' => Device::query()->where('hostname', 'LAB-PC-BAD')->value('id')]), $html);
        // Console: what ran, its state and the PC.
        $this->assertMatchesRegularExpression('/failed\s*<\/span>Install package: Firefox\s+LAB-PC-01/', $html);
        // Console, Devices tab: the recently active PCs, each opening its page.
        $this->assertMatchesRegularExpression('/devices --recent.*?<a href="[^"]+">LAB-PC-/s', $html);
        foreach (['admin.devices', 'admin.jobs', 'admin.policies', 'admin.packages', 'admin.dashboard.export'] as $name) {
            $this->assertStringContainsString(route($name), $html, $name);
        }
        // Fleet orbit opens the Groups page; the removed Command Center is not linked.
        $this->assertStringContainsString('href="'.route('admin.groups').'#fleet-orbit"', $html);
        $this->assertStringNotContainsString('command-center', $html);
        $this->assertStringContainsString('Server resources', $html);
    }

    public function test_an_empty_server_says_so_instead_of_inventing_numbers(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = $this->board();

        $this->assertStringContainsString('No devices enrolled yet', $html);
        $this->assertStringContainsString('DMS is operational and ready.', $html);
        $this->assertStringContainsString('no job runs yet', $html);
        $this->assertStringNotContainsString('id="cc-attn"', $html);
    }

    public function test_a_person_sees_only_what_their_role_allows(): void
    {
        $this->actingAs($this->makeUser(['jobs.read']));
        $this->filledFleet();

        $html = $this->board();

        $this->assertStringContainsString('Shown to people who may read devices.', $html);
        $this->assertStringContainsString('Shown to people who manage settings.', $html);
        $this->assertStringContainsString('Shown to people who may read the audit log.', $html);
        $this->assertStringNotContainsString('LAB-PC-BAD', $html);
        $this->assertStringNotContainsString(route('admin.devices'), $html);
        $this->assertStringNotContainsString(route('admin.settings'), $html);
        $this->assertStringNotContainsString(route('admin.groups'), $html, 'No Fleet orbit button without groups.read.');
    }

    public function test_the_command_center_address_now_opens_the_overview(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->get('/admin/command-center')->assertRedirect('/admin');
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('admin.command-center'));
        $this->assertFileDoesNotExist(resource_path('views/admin/command-center.blade.php'));
    }

    public function test_the_modern_home_and_the_glass_slider_need_no_command_center(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.groups'))->assertOk()->getContent();

        $this->assertStringContainsString('<a href="'.route('admin.dashboard').'" class="mu-only mu-menubar-brand" title="Overview">', $html);
        $this->assertStringNotContainsString('mu-only mu-home', $html, 'No separate Command Center dock icon.');
        // The Glass slider is in the account menu (modern view only) and keeps the same browser setting.
        $this->assertStringContainsString('<div class="mu-only mu-glass-pref" data-mu-glass-pref>', $html);
        $this->assertStringContainsString('data-mu-frost', $html);
        $this->assertStringContainsString("window.localStorage.setItem('dms.cc.frost', input.value)", $html);
    }

    public function test_the_fleet_orbit_on_groups_shows_each_pc_and_its_details(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $pc = $this->device('ORBIT-VIEW-01');
        $this->device('ORBIT-VIEW-02', 'quarantined');
        $group = $this->group('Physics lab', $pc);

        $html = $this->orbit();

        $this->assertStringContainsString('id="fleet-orbit"', $html);
        $this->assertSame(2, substr_count($html, 'class="cc-ov-d '));
        $this->assertStringContainsString('data-name="ORBIT-VIEW-01"', $html);
        $this->assertStringContainsString('data-os="Windows 11"', $html);
        $this->assertStringContainsString('data-agent="1.15.12"', $html);
        $this->assertStringContainsString('cc-od--quarantined', $html);
        $this->assertStringContainsString('>Physics lab</span>', $html);
        $this->assertStringContainsString('>No group</span>', $html);
        $this->assertStringContainsString('data-url="'.route('admin.groups.show', ['groupId' => $group->id]).'"', $html);
        $this->assertStringContainsString('data-url="'.route('admin.devices.show', ['deviceId' => $pc->id]).'"', $html);
    }

    public function test_a_pc_in_two_groups_sits_under_the_first_group_by_name(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $pc = $this->device('ORBIT-PC-01');
        $this->group('Lab B', $pc);
        $a = $this->group('Lab A', $pc);

        $html = $this->orbit();

        $this->assertMatchesRegularExpression('/data-gk="([^"]+)" data-state="on" data-name="ORBIT-PC-01"/', $html);
        preg_match('/data-gk="([^"]+)" data-state="on" data-name="ORBIT-PC-01"/', $html, $m);
        $this->assertMatchesRegularExpression('/data-cc-ov-pick="'.preg_quote($m[1], '/').'"[^>]*>\s*<i class="cc-ov-sw"><\/i>\s*<span class="cc-ov-gname"\s+translate="no"\s+data-cc-ov-gname>Lab A<\/span>/', $html);
        $this->assertStringContainsString('data-url="'.route('admin.groups.show', ['groupId' => $a->id]).'"', $html);
    }

    public function test_no_fleet_orbit_without_permission_to_read_devices(): void
    {
        $this->actingAs($this->makeUser(['groups.read']));
        $this->device('HIDDEN-PC-01');

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.groups'))->assertOk()->getContent();

        $this->assertStringNotContainsString('data-mu-fleet-orbit', $html);
        $this->assertStringNotContainsString('HIDDEN-PC-01', $html);
    }

    public function test_the_guests_are_sent_to_the_sign_in_page(): void
    {
        $this->get(route('admin.dashboard'))->assertRedirect();
        $this->get(route('admin.groups'))->assertRedirect();
    }

    public function test_the_board_and_the_orbit_are_fully_translated_into_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->filledFleet();
        $this->group('Physics lab', Device::query()->where('hostname', 'LAB-PC-01')->first());
        $names = ['LAB-PC-01', 'LAB-PC-02', 'LAB-PC-OLD', 'LAB-PC-NEW', 'LAB-PC-BAD', 'Firefox', 'Physics', 'lab'];

        $this->assertSame([], app(UiTextLocalizer::class)->untranslated($this->board(), 'tr', $names));
        $this->assertSame([], app(UiTextLocalizer::class)->untranslated($this->orbit(), 'tr', $names));

        $tr = $this->board('tr');
        $this->assertStringContainsString('Denetim grafiği', $tr);
        $this->assertStringContainsString('başarısız', $tr);
        $this->assertStringContainsString('Paket kur: Firefox', $tr);
        $this->assertStringContainsString('Filo yörüngesi', $tr);
    }

    public function test_server_resources_are_real_or_absent(): void
    {
        $r = app(ServerResources::class)->read();

        $this->assertNotNull($r['disk']);
        $this->assertGreaterThan(0, $r['disk']['total']);
        $this->assertGreaterThanOrEqual(0, $r['disk']['percent']);
        $this->assertLessThanOrEqual(100, $r['disk']['percent']);
        if (PHP_OS_FAMILY === 'Windows') {
            $this->assertNull($r['cpu']);
            $this->assertNull($r['memory']);
        } else {
            $this->assertNotNull($r['memory']);
        }
    }

    public function test_the_overview_board_orbit_lists_each_device_with_its_group(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $grouped = $this->device('ORBIT-PC-01');
        $this->device('ORBIT-PC-02', 'pending');
        $this->group('Lab B', $grouped);
        $this->group('Lab A', $grouped);

        $html = $this->board();

        $this->assertStringContainsString('class="cc-orbit"', $html);
        $this->assertStringContainsString('ORBIT-PC-01 · Lab A', $html, 'A PC in two groups is listed under the first group by name.');
        $this->assertStringNotContainsString('ORBIT-PC-01 · Lab B', $html);
        $this->assertStringContainsString('>ORBIT-PC-02</title>', $html);
        $this->assertStringContainsString('cc-od--pending', $html);
        $this->assertStringContainsString(route('admin.devices.show', ['deviceId' => $grouped->id]), $html);
    }

    public function test_the_scope_list_filters_the_fleet_map_squares_too(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->filledFleet();
        $group = $this->group('Physics lab', Device::query()->where('hostname', 'LAB-PC-01')->firstOrFail(), Device::query()->where('hostname', 'LAB-PC-BAD')->firstOrFail());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.dashboard', ['scope' => $group->id]))->assertOk()->getContent();
        $start = strpos($html, '<div class="cc-dots"');
        $dots = substr($html, $start, strpos($html, '</div>', $start) - $start);
        $this->assertSame(2, substr_count($dots, 'role="listitem"'));
        $this->assertStringContainsString('LAB-PC-01', $dots);
        $this->assertStringNotContainsString('LAB-PC-02', $dots);
    }

    public function test_devices_chips_count_every_matching_device_not_only_the_page(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        for ($i = 1; $i <= 23; $i++) {
            $this->device(sprintf('ROOM-PC-%02d', $i), 'online', now()->subDay());
        }
        $this->device('ROOM-PC-NEW', 'pending');
        $this->device('ROOM-PC-BAD', 'quarantined');

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.devices'))->assertOk()->getContent();
        $start = strpos($html, '<nav class="mu-devices-caps"');
        $caps = substr($html, $start, strpos($html, '</nav>', $start) - $start);
        $this->assertMatchesRegularExpression('/All statuses<\/span>\s*<strong translate="no">25<\/strong>/', $caps);
        $this->assertMatchesRegularExpression('/Offline<\/span>\s*<strong translate="no">23<\/strong>/', $caps);
        $this->assertMatchesRegularExpression('/Quarantined<\/span>\s*<strong translate="no">1<\/strong>/', $caps);
    }

    public function test_a_notes_search_keeps_the_notebook_size_and_the_stream_names_common_actions(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        \App\Models\AdminNote::query()->create(['id' => (string) Str::uuid(), 'user_id' => auth()->id(), 'title' => 'Handover', 'body' => 'Check the lab', 'is_pinned' => false]);
        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.notes', ['q' => 'nomatchxyz']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<strong translate="no">1<\/strong>\s*<span>Notes in this book<\/span>/', $html);

        $this->assertSame('Note deleted', \App\Support\Admin\AuditEventText::describe('admin_note.delete.web')[0]);
        $this->assertSame('Sign-in policy changed', \App\Support\Admin\AuditEventText::describe('settings.auth_policy.update.web')[0]);
    }
}
