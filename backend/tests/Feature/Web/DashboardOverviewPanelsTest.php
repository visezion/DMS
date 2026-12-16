<?php

namespace Tests\Feature\Web;

use App\Models\ComplianceResult;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\Health\HealthCheckRun;
use App\Models\JobRun;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\Power\PowerSchedule;
use App\Services\AuditLogger;
use App\Services\Dashboard\OverviewPanels;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** The redesigned Overview: every panel shows real data, says plainly when it has none, and links to the list it summarizes. */
class DashboardOverviewPanelsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function device(string $host, string $os, string $status = 'online', ?\DateTimeInterface $seen = null, ?\DateTimeInterface $created = null): Device
    {
        $d = Device::query()->create(['hostname' => $host, 'os_name' => $os, 'os_version' => '1', 'agent_version' => '1.0.0', 'status' => $status, 'last_seen_at' => $seen ?? now()->subMinute()]);
        if ($created !== null) {
            DB::table('devices')->where('id', $d->id)->update(['created_at' => $created]);
        }

        return $d;
    }

    public function test_an_empty_fleet_says_so_plainly(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $this->get('/admin')->assertOk()
            ->assertSee('No devices yet')
            ->assertSee('Nothing needs attention')
            ->assertSee('No power schedules yet')
            ->assertSee('No check yet')
            ->assertSee('No job runs yet')
            ->assertDontSee('data-os-card', false)
            ->assertDontSee('data-health-legend', false);
    }

    public function test_tiles_show_real_counts_and_link_to_the_filtered_lists(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->device('pc-online-1', 'Windows 11');
        $this->device('pc-online-2', 'Windows 10');
        $this->device('pc-offline', 'Ubuntu 24.04', 'online', now()->subHour(), now()->subDays(90));
        $this->device('pc-new', 'macOS 14', 'pending');
        $job = DmsJob::query()->create(['job_type' => 'install_package', 'status' => 'failed', 'priority' => 100, 'payload' => ['winget_id' => 'Vendor.App'], 'target_type' => 'device', 'target_id' => (string) Str::uuid()]);
        JobRun::query()->create(['job_id' => $job->id, 'device_id' => Device::query()->first()->id, 'status' => 'failed']);

        $html = $this->get('/admin')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-kpi="devices".*?>4</s', $html);
        $this->assertStringContainsString(route('admin.devices', ['status' => 'online']), html_entity_decode($html));
        $this->assertStringContainsString(route('admin.devices', ['status' => 'offline']), html_entity_decode($html));
        $this->assertStringContainsString(route('admin.devices', ['status' => 'pending']), html_entity_decode($html));
        $this->assertStringContainsString(route('admin.jobs', ['status' => 'failed']), html_entity_decode($html));
        // 2 of 4 devices are online: 50.0%.
        $this->assertStringContainsString('50.0% of 4 devices', $html);
        // The 3 new devices of the last 30 days (the fourth is 90 days old): a plain count, no invented trend.
        $this->assertStringContainsString('+3 in the last 30 days', $html);
        $this->assertStringContainsString('data-needs-attention', $html);
        $this->assertStringContainsString('1 job run(s) failed in the last 7 days.', $html);
    }

    public function test_health_donut_counts_every_device_once_and_scopes_to_a_group(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $ok = $this->device('pc-ok', 'Windows 11');
        $bad = $this->device('pc-bad', 'Windows 11');
        $this->device('pc-off', 'Windows 11', 'online', now()->subDay());
        ComplianceResult::query()->create(['compliance_check_id' => (string) Str::uuid(), 'device_id' => $bad->id, 'status' => 'non_compliant', 'checked_at' => now()]);
        $group = DeviceGroup::query()->create(['name' => 'Lab one']);
        DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $ok->id, 'created_at' => now()]);

        $all = app(OverviewPanels::class)->deviceHealth();
        $this->assertSame(['total' => 3, 'online' => 2, 'online_noncompliant' => 1, 'online_compliant' => 1, 'offline' => 1, 'pending' => 0, 'quarantined' => 0], $all);
        $this->assertSame(1, app(OverviewPanels::class)->deviceHealth($group->id)['total']);

        $this->get('/admin')->assertOk()->assertSee('data-health-legend', false)->assertSee('data-legend="noncompliant"', false);
        $scoped = $this->get('/admin?scope='.$group->id)->assertOk()->assertSee('Showing the members of the group');
        $this->assertStringNotContainsString('data-legend="offline"'."\n".'href', $scoped->getContent());
    }

    public function test_job_activity_chart_and_accessible_table_use_the_real_runs(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $d = $this->device('pc', 'Windows 11');
        $job = DmsJob::query()->create(['job_type' => 'install_package', 'status' => 'completed', 'priority' => 100, 'payload' => [], 'target_type' => 'device', 'target_id' => $d->id]);
        foreach (['success', 'success', 'failed'] as $status) {
            $other = DmsJob::query()->create(['job_type' => 'install_package', 'status' => 'completed', 'priority' => 100, 'payload' => [], 'target_type' => 'device', 'target_id' => $d->id]);
            JobRun::query()->create(['job_id' => $other->id, 'device_id' => $d->id, 'status' => $status]);
        }

        $html = $this->get('/admin')->assertOk()->assertSee('data-job-chart', false)->assertSee('data-job-activity', false)->getContent();
        $this->assertMatchesRegularExpression('/<strong translate="no">2<\/strong>/', $html);
        $this->assertStringContainsString('Job run activity', $html);
    }

    public function test_latest_job_runs_are_readable_not_raw_ids(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $d = $this->device('LAB-PC-9', 'Windows 11');
        $package = PackageModel::query()->create(['name' => 'Firefox Browser', 'slug' => 'firefox', 'publisher' => 'Mozilla', 'package_type' => 'winget', 'is_active' => true]);
        $version = PackageVersion::query()->create(['package_id' => $package->id, 'version' => '130', 'channel' => 'stable', 'is_deprecated' => false, 'detection_rules' => ['type' => 'file', 'path' => 'C:\Apps\x.exe']]);
        $job = DmsJob::query()->create(['job_type' => 'install_package', 'status' => 'completed', 'priority' => 100, 'payload' => ['package_version_id' => $version->id], 'target_type' => 'device', 'target_id' => $d->id]);
        $run = JobRun::query()->create(['job_id' => $job->id, 'device_id' => $d->id, 'status' => 'success']);

        $this->get('/admin')->assertOk()
            ->assertSee('Install package')
            ->assertSee('Firefox Browser')
            ->assertSee('LAB-PC-9')
            ->assertDontSee($run->id);
    }

    public function test_recent_activity_system_health_and_power_use_their_own_sources(): void
    {
        $user = $this->makeSuperAdmin();
        $this->actingAs($user);
        app(AuditLogger::class)->log('power.schedule.create', 'power_schedule', 'x', null, null, $user->id);
        app(AuditLogger::class)->log('some.unmapped.action', 'thing', 'y', null, null, $user->id);
        app(AuditLogger::class)->log('gpo.create', 'gpo', 'z', null, null, $user->id);
        // The agent's own job acknowledgements are left out (Latest job runs shows them), so they never push admin actions off the list.
        foreach (range(1, 8) as $i) {
            app(AuditLogger::class)->log('job.ack', 'job_run', 'run-'.$i, null, null, $user->id);
        }
        HealthCheckRun::query()->create(['trigger' => 'manual', 'status' => 'warning', 'started_at' => now()->subMinutes(5), 'finished_at' => now()->subMinutes(5), 'results' => [
            ['key' => 'database', 'label' => 'The database answers', 'status' => 'pass', 'detail' => 'The database answers.', 'value' => null, 'scope' => 'server'],
            ['key' => 'backups', 'label' => 'A recent good backup exists', 'status' => 'warn', 'detail' => 'Scheduled backups are off.', 'value' => null, 'scope' => 'server'],
        ]]);
        $a = $this->device('pc-a', 'Windows 11');
        PowerSchedule::query()->create(['name' => 'Weekday lab', 'enabled' => true, 'days' => [1, 2, 3, 4, 5], 'wake_at' => '07:30', 'shutdown_at' => '21:00', 'timezone' => 'UTC', 'armed_at' => now()->subDay()]);
        $schedule = PowerSchedule::query()->first();
        \App\Models\Power\PowerScheduleTarget::query()->create(['schedule_id' => $schedule->id, 'target_type' => 'device', 'target_id' => $a->id]);

        $this->get('/admin')->assertOk()
            ->assertSee('Power schedule created')
            ->assertSee('some.unmapped.action')
            ->assertSee('Group Policy object created')
            ->assertDontSee('job.ack')
            ->assertSee('The database answers')
            ->assertSee('A recent good backup exists')
            ->assertSee('Scheduled backups are off.')
            ->assertSee('Weekday lab')
            ->assertSee('07:30')
            ->assertSee('data-power-list', false);

        $power = app(OverviewPanels::class)->power();
        $this->assertSame(1, $power['active']);
        $this->assertSame(1, $power['pcs']);
        $this->assertNotNull($power['next']);
    }

    public function test_repeated_events_are_one_row_and_health_problems_come_first(): void
    {
        $user = $this->makeSuperAdmin();
        $this->actingAs($user);
        app(AuditLogger::class)->log('power.schedule.create', 'power_schedule', 'x', null, null, $user->id);
        // A scheduled job that ran 9 times in a row must not push everything else off the list.
        foreach (range(1, 9) as $i) {
            app(AuditLogger::class)->log('identity.lifecycle.run', 'identity', 'run-'.$i, null, null, null);
        }

        $rows = app(OverviewPanels::class)->recentActivity(6);
        $this->assertCount(2, $rows);
        $this->assertSame('identity.lifecycle.run', $rows[0]['action']);
        $this->assertSame(9, $rows[0]['count']);
        $this->assertSame('power.schedule.create', $rows[1]['action']);
        $this->assertSame(1, $rows[1]['count']);
        $this->get('/admin')->assertOk()->assertSee('Account lifecycle run')->assertSee('×9');

        $health = app(OverviewPanels::class)->systemHealth(['at' => now(), 'results' => [
            ['label' => 'A', 'status' => 'pass'], ['label' => 'B', 'status' => 'skip'], ['label' => 'C', 'status' => 'warn'],
            ['label' => 'D', 'status' => 'fail'], ['label' => 'E', 'status' => 'pass'],
        ]], $user);
        $this->assertSame(['D', 'C', 'A', 'E', 'B'], array_column($health['rows'], 'label'));

        // On the page the problems stay in view and the healthy and skipped checks fold under "Show N more".
        $result = fn (string $label, string $status) => ['key' => strtolower($label), 'label' => $label, 'status' => $status, 'detail' => 'detail of '.$label, 'value' => null, 'scope' => 'server'];
        \App\Models\Health\HealthCheckRun::query()->create(['trigger' => 'manual', 'status' => 'failed', 'started_at' => now(), 'finished_at' => now(), 'results' => [
            $result('Disk check', 'warn'), $result('Database check', 'pass'), $result('Queue check', 'pass'), $result('PC check', 'skip'), $result('Backup check', 'fail'),
        ]]);
        $html = $this->get('/admin')->assertOk()->getContent();
        $card = substr($html, (int) strpos($html, 'data-system-card'));
        $folded = strpos($card, 'data-system-more');
        $this->assertNotFalse($folded);
        $this->assertStringContainsString('Show 3 more', $card);
        $this->assertLessThan($folded, strpos($card, 'Backup check'));
        $this->assertLessThan($folded, strpos($card, 'Disk check'));
        $this->assertGreaterThan($folded, strpos($card, 'Database check'));
        $this->assertGreaterThan($folded, strpos($card, 'PC check'));
        $this->assertStringNotContainsString('data-system-ok', $card);
    }

    public function test_the_attention_strip_names_each_problem_and_the_report_exports_the_same_numbers(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->device('pc-on', 'Windows 11');
        $this->device('pc-off', 'Windows 11', 'online', now()->subHour());
        $job = DmsJob::query()->create(['job_type' => 'install_package', 'status' => 'failed', 'priority' => 100, 'payload' => ['winget_id' => 'Vendor.App'], 'target_type' => 'device', 'target_id' => (string) Str::uuid()]);
        JobRun::query()->create(['job_id' => $job->id, 'device_id' => Device::query()->first()->id, 'status' => 'failed']);

        $html = $this->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('data-attention-strip', $html);
        $this->assertStringContainsString('1 offline device(s)', $html);
        $this->assertStringContainsString('1 failed job run(s)', $html);
        $this->assertStringContainsString('data-security-gauge', $html);
        $this->assertStringContainsString(route('admin.dashboard.export'), $html);

        $response = $this->get(route('admin.dashboard.export'))->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename=dms-overview-', (string) $response->headers->get('Content-Disposition'));
        $csv = $response->streamedContent();
        $this->assertStringContainsString("Section,Item,Value", $csv);
        $this->assertStringContainsString('Devices,"Managed devices",2', $csv);
        $this->assertStringContainsString('Devices,Offline,1', $csv);
        $this->assertStringContainsString('Jobs,"Failed job runs, last 7 days",1', $csv);
        // Only counts and fixed labels: no host names typed by people.
        $this->assertStringNotContainsString('pc-on', $csv);
    }

    public function test_nothing_to_do_gives_a_quiet_green_strip_and_guests_cannot_export(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->get('/admin')->assertOk()->assertSee('Nothing needs attention right now.');
        $this->device('pc-on', 'Windows 11');
        $this->get('/admin')->assertOk()->assertSee('All devices online and compliant');

        auth()->logout();
        $this->get(route('admin.dashboard.export'))->assertRedirect();
    }

    public function test_panels_are_hidden_from_people_without_the_permission(): void
    {
        $user = \App\Models\User::factory()->create();
        // No role: nothing about audit, health or power may show.
        $this->actingAs($user)->get('/admin')
            ->assertOk()
            ->assertDontSee('data-activity-card', false)
            ->assertDontSee('data-system-card', false)
            ->assertDontSee('data-power-card', false);
    }

    public function test_the_overview_is_fully_turkish_with_every_panel_filled(): void
    {
        $user = $this->makeSuperAdmin();
        $this->actingAs($user);
        $a = $this->device('pc-a', 'Windows 11');
        $this->device('pc-b', 'Ubuntu 24.04', 'online', now()->subDay());
        $this->device('pc-c', 'macOS 14', 'pending');
        app(AuditLogger::class)->log('power.schedule.create', 'power_schedule', 'x', null, null, $user->id);
        foreach (range(1, 3) as $i) {
            app(AuditLogger::class)->log('identity.lifecycle.run', 'identity', 'run-'.$i, null, null, null);
        }
        HealthCheckRun::query()->create(['trigger' => 'manual', 'status' => 'warning', 'started_at' => now(), 'finished_at' => now(), 'results' => [
            ['key' => 'database', 'label' => 'The database answers', 'status' => 'pass', 'detail' => 'The database answers.', 'value' => null, 'scope' => 'server'],
        ]]);
        PowerSchedule::query()->create(['name' => 'Weekday lab', 'enabled' => true, 'days' => [1, 2, 3, 4, 5], 'wake_at' => '07:30', 'shutdown_at' => '21:00', 'timezone' => 'UTC', 'armed_at' => now()->subDay()]);
        $job = DmsJob::query()->create(['job_type' => 'install_package', 'status' => 'failed', 'priority' => 100, 'payload' => ['winget_id' => 'Vendor.App'], 'target_type' => 'device', 'target_id' => $a->id]);
        JobRun::query()->create(['job_id' => $job->id, 'device_id' => $a->id, 'status' => 'failed']);
        DeviceGroup::query()->create(['name' => 'Lab one']);

        $html = $this->get('/admin')->assertOk()->getContent();
        $this->assertSame([], app(UiTextLocalizer::class)->untranslated($html, 'tr', ['Lab', 'Weekday', 'Vendor', 'pc-a', 'pc-b', 'pc-c', 'pc', 'a', 'b', 'c', 'one']));
    }
}
