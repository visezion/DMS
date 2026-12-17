<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Services\Dashboard\ServerResources;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Command Center (preview): the Overview's live numbers in a dark full-screen layout. Real data only, the same permissions. */
class CommandCenterTest extends TestCase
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

    public function test_the_page_shows_live_numbers_and_links_every_area(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->filledFleet();

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.command-center'))->assertOk()->getContent();

        $this->assertStringContainsString('2 online', $html);
        $this->assertStringContainsString('5 managed devices', $html);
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
        // Areas link to their pages, and the classic Overview stays one click away.
        foreach (['admin.devices', 'admin.jobs', 'admin.policies', 'admin.packages', 'admin.dashboard', 'admin.search'] as $name) {
            $this->assertStringContainsString(route($name), $html, $name);
        }
        $this->assertStringContainsString('Server resources', $html);
    }

    public function test_an_empty_server_says_so_instead_of_inventing_numbers(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.command-center'))->assertOk()->getContent();

        $this->assertStringContainsString('No devices enrolled yet', $html);
        $this->assertStringContainsString('DMS is operational and ready.', $html);
        $this->assertStringContainsString('no job runs yet', $html);
        $this->assertStringNotContainsString('Needs attention', $html);
    }

    public function test_a_person_sees_only_what_their_role_allows(): void
    {
        $this->actingAs($this->makeUser(['jobs.read']));
        $this->filledFleet();

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.command-center'))->assertOk()->getContent();

        $this->assertStringContainsString('Shown to people who may read devices.', $html);
        $this->assertStringContainsString('Shown to people who manage settings.', $html);
        $this->assertStringContainsString('Shown to people who may read the audit log.', $html);
        $this->assertStringNotContainsString('LAB-PC-BAD', $html);
        $this->assertStringNotContainsString(route('admin.devices'), $html);
        $this->assertStringNotContainsString(route('admin.settings'), $html);
        $this->assertStringNotContainsString('data-cc-view="orbit"', $html, 'No Orbit view without devices.read.');
        $this->assertStringNotContainsString('data-cc-go="orbit"', $html);
    }

    public function test_the_orbit_view_is_in_the_same_page_with_each_pc_and_its_details(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $pc = $this->device('ORBIT-VIEW-01');
        $this->device('ORBIT-VIEW-02', 'quarantined');
        $group = \App\Models\DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Physics lab']);
        \Illuminate\Support\Facades\DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $pc->id, 'created_at' => now()]);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.command-center'))->assertOk()->getContent();

        $this->assertStringContainsString('href="#orbit" title="Fleet orbit" data-cc-go="orbit"', $html);
        $this->assertMatchesRegularExpression('/data-cc-view="orbit" data-cc-orbit-view hidden/', $html, 'The Orbit view waits hidden in the same page.');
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

    public function test_guests_are_sent_to_the_sign_in_page(): void
    {
        $this->get(route('admin.command-center'))->assertRedirect();
    }

    public function test_the_page_is_fully_translated_into_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->filledFleet();
        $url = route('admin.command-center');

        $en = (string) $this->withSession(['locale' => 'en'])->get($url)->getContent();
        $this->assertSame([], app(UiTextLocalizer::class)->untranslated($en, 'tr', ['LAB-PC-01', 'LAB-PC-02', 'LAB-PC-OLD', 'LAB-PC-NEW', 'LAB-PC-BAD', 'Firefox']));

        $tr = (string) $this->withSession(['locale' => 'tr'])->get($url)->getContent();
        $this->assertStringContainsString('Komuta Merkezi', $tr);
        $this->assertStringContainsString('başarısız', $tr);
        $this->assertStringContainsString('Paket kur: Firefox', $tr);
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

    public function test_the_orbit_shows_each_device_with_its_group_and_link(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $grouped = $this->device('ORBIT-PC-01');
        $this->device('ORBIT-PC-02', 'pending');
        foreach (['Lab B', 'Lab A'] as $name) {
            $group = \App\Models\DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => $name]);
            \Illuminate\Support\Facades\DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $grouped->id, 'created_at' => now()]);
        }

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.command-center'))->assertOk()->getContent();

        $this->assertStringContainsString('class="cc-orbit"', $html);
        $this->assertStringContainsString('ORBIT-PC-01 · Lab A', $html, 'A PC in two groups is listed under the first group by name.');
        $this->assertStringNotContainsString('ORBIT-PC-01 · Lab B', $html);
        $this->assertStringContainsString('>ORBIT-PC-02</title>', $html);
        $this->assertStringContainsString('cc-od--pending', $html);
        $this->assertStringContainsString(route('admin.devices.show', ['deviceId' => $grouped->id]), $html);
    }
}
