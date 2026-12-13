<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Policy;
use App\Models\PolicyVersion;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** GUI test round 2: devices, groups, jobs, policies and catalog pages. */
class DevicesSoftwareRound2Test extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->admin = $this->grantSuperAdmin(User::query()->create([
            'name' => 'Tester', 'email' => 'round2@example.com', 'password' => 'password', 'is_active' => true,
        ]));
        $this->actingAs($this->admin);
    }

    private function device(string $hostname, string $status, ?\DateTimeInterface $lastSeen): Device
    {
        return Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => $hostname, 'os_name' => 'Windows', 'os_version' => '10.0.19045',
            'agent_version' => '2.0.2', 'status' => $status, 'last_seen_at' => $lastSeen,
        ]);
    }

    private function policyVersion(): PolicyVersion
    {
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Round2 Policy', 'slug' => 'round2-policy', 'category' => 'security/network', 'status' => 'active']);

        return PolicyVersion::query()->create([
            'id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active',
            'created_by' => $this->admin->id, 'published_at' => now(),
        ]);
    }

    public function test_unticked_queue_box_assigns_a_group_policy_without_a_job(): void
    {
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Round2 Group', 'description' => 'x']);
        $version = $this->policyVersion();

        $this->post(route('admin.groups.policies.add', $group->id), ['policy_version_id' => $version->id])->assertRedirect();

        $this->assertSame(1, DB::table('policy_assignments')->where('target_type', 'group')->where('target_id', $group->id)->count());
        $this->assertSame(0, DmsJob::query()->where('job_type', 'apply_policy')->count());
    }

    public function test_unticked_queue_box_assigns_a_policy_version_without_a_job(): void
    {
        $device = $this->device('R2-PC', 'online', now());
        $version = $this->policyVersion();

        $this->post(route('admin.policies.versions.assignments.create', [$version->policy_id, $version->id]), [
            'target_type' => 'device', 'target_id' => $device->id,
        ])->assertRedirect();

        $this->assertSame(1, DB::table('policy_assignments')->where('target_type', 'device')->where('target_id', $device->id)->count());
        $this->assertSame(0, DmsJob::query()->where('job_type', 'apply_policy')->count());
    }

    public function test_group_members_show_the_same_online_state_as_the_device_list(): void
    {
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Round2 Group', 'description' => 'x']);
        $stale = $this->device('STALE-PC', 'online', now()->subHour());
        $fresh = $this->device('FRESH-PC', 'online', now());
        foreach ([$stale, $fresh] as $d) {
            DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $d->id, 'created_at' => now()]);
        }

        $members = $this->get(route('admin.groups.show', $group->id))->assertOk()->viewData('members')->keyBy('hostname');

        $this->assertSame('offline', $members['STALE-PC']->status);
        $this->assertSame('online', $members['FRESH-PC']->status);
    }

    public function test_a_successful_rerun_on_a_pc_replaces_its_failed_run_in_the_group_package_row(): void
    {
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Rerun Group', 'description' => 'x']);
        $pc = $this->device('RERUN-PC', 'online', now());
        $other = $this->device('OTHER-PC', 'online', now());
        $versionId = (string) Str::uuid();
        $groupJob = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'install_archive', 'status' => 'failed', 'priority' => 100, 'payload' => ['package_version_id' => $versionId], 'target_type' => 'group', 'target_id' => $group->id]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $groupJob->id, 'device_id' => $pc->id, 'status' => 'failed', 'updated_at' => now()->subMinutes(10)]);
        $read = fn () => $this->get(route('admin.groups.show', $group->id))->assertOk()->viewData('packages')->first();

        $before = $read();
        // "Re-run" on the PC page: a new job aimed at the PC with the same version. A re-run of another version, or on a PC that
        // has no run of the group job, does not count.
        foreach ([[$pc, $versionId, 'success'], [$pc, (string) Str::uuid(), 'failed'], [$other, $versionId, 'failed']] as [$device, $version, $status]) {
            $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'install_archive', 'status' => 'queued', 'priority' => 100, 'payload' => ['package_version_id' => $version], 'target_type' => 'device', 'target_id' => $device->id]);
            JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => $status]);
        }
        $after = $read();

        $this->assertSame('failed', $before->job_status);
        $this->assertSame(1, $before->run_summary['failed']);
        $this->assertSame('success', $after->job_status);
        $this->assertSame(['pending' => 0, 'running' => 0, 'acked' => 0, 'success' => 1, 'failed' => 0], $after->run_summary);
    }

    public function test_home_active_jobs_counts_jobs_not_runs(): void
    {
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(), 'job_type' => 'run_command', 'status' => 'queued', 'priority' => 100,
            'payload' => ['script' => 'whoami'], 'target_type' => 'group', 'target_id' => (string) Str::uuid(), 'created_by' => null,
        ]);
        foreach (range(1, 3) as $i) {
            JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => (string) Str::uuid(), 'status' => 'pending']);
        }

        $metrics = $this->get(route('admin.dashboard'))->assertOk()->viewData('metrics');

        $this->assertSame(1, $metrics['jobs_active']);
    }

    public function test_device_list_filters_by_status_and_sorts_by_hostname(): void
    {
        $this->device('B-ONLINE', 'online', now());
        $this->device('A-OFFLINE', 'online', now()->subDay());

        $online = $this->get(route('admin.devices', ['status' => 'online']))->assertOk()->viewData('devices');
        $this->assertSame(['B-ONLINE'], $online->pluck('hostname')->all());

        $offline = $this->get(route('admin.devices', ['status' => 'offline']))->assertOk()->viewData('devices');
        $this->assertSame(['A-OFFLINE'], $offline->pluck('hostname')->all());

        $sorted = $this->get(route('admin.devices', ['sort' => 'hostname']))->assertOk()->viewData('devices');
        $this->assertSame(['A-OFFLINE', 'B-ONLINE'], $sorted->pluck('hostname')->all());
    }

    public function test_create_forms_keep_typed_values_after_a_validation_error(): void
    {
        $this->from(route('admin.groups.create-page'))
            ->post(route('admin.groups.create'), ['name' => str_repeat('N', 300), 'description' => 'Keep this note'])
            ->assertSessionHasErrors('name');
        $this->get(route('admin.groups.create-page'))->assertOk()->assertSee('Keep this note');

        $this->from(route('admin.policies'))
            ->post(route('admin.policies.create'), ['name' => 'Typed Policy Name', 'slug' => 'Bad Slug!', 'category' => 'security/network'])
            ->assertSessionHasErrors();
        $this->get(route('admin.policies'))->assertOk()->assertSee('Typed Policy Name');
    }

    public function test_catalog_create_form_prefills_valid_rule_json_and_keeps_old_input(): void
    {
        $html = $this->get(route('admin.catalog'))->assertOk()->getContent();
        $this->assertTrue(preg_match('/id="catalog-create-rule-json"[^>]*>(.*?)<\/textarea>/s', $html, $m) === 1);
        $decoded = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        $this->assertIsArray($decoded);
        $this->assertSame('HKLM\SYSTEM\CurrentControlSet\Services\USBSTOR', $decoded['path']);

        $this->withSession(['_old_input' => ['rule_json' => '{"typed":"kept-value"}']])
            ->get(route('admin.catalog'))->assertOk()->assertSee('kept-value', false);
    }

    public function test_device_detail_initial_status_is_presence_not_stored_column(): void
    {
        $device = $this->device('STALE-PC', 'online', now()->subDay());
        $html = $this->get(route('admin.devices.show', $device->id))->assertOk()->getContent();
        $this->assertStringContainsString('applyDeviceStatus("offline")', $html);
    }

    public function test_device_list_order_select_has_automatic_option_so_hostname_sorts_ascending(): void
    {
        $this->device('B-PC', 'online', now());
        $this->device('A-PC', 'online', now());
        $this->get(route('admin.devices', ['sort' => 'hostname']))->assertOk()->assertSee('<option value="" selected', false);
        $sorted = $this->get(route('admin.devices', ['sort' => 'hostname', 'dir' => '']))->assertOk()->viewData('devices');
        $this->assertSame(['A-PC', 'B-PC'], $sorted->pluck('hostname')->all());
        $desc = $this->get(route('admin.devices', ['sort' => 'hostname', 'dir' => 'desc']))->assertOk()->viewData('devices');
        $this->assertSame(['B-PC', 'A-PC'], $desc->pluck('hostname')->all());
    }

    public function test_policy_detail_assign_now_is_not_ticked_by_default(): void
    {
        $version = $this->policyVersion();
        $html = $this->get(route('admin.policies.show', $version->policy_id))->assertOk()->getContent();
        $this->assertTrue(preg_match('/<input[^>]*name="assign_now"[^>]*>/', $html, $m) === 1);
        $this->assertStringNotContainsString('checked', $m[0]);
    }

    public function test_config_history_shows_highest_version_on_tied_timestamps_and_dash_for_null(): void
    {
        $at = now()->startOfSecond();
        $id = (string) Str::uuid();
        foreach ([1, 2] as $n) {
            \App\Models\Backup\ConfigVersion::query()->create([
                'entity_type' => 'policy', 'entity_id' => $id, 'label' => 'TiePolicy', 'version' => $n, 'source' => 'test',
                'snapshot' => ['a' => $n === 1 ? null : 'x'], 'snapshot_sha256' => hash('sha256', (string) $n), 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        $html = $this->get(route('admin.config-history.index', ['entity' => 'policy|'.$id, 'from' => 1, 'to' => 2]))->assertOk()->getContent();
        $this->assertStringContainsString('v2', $html);
        $this->assertStringNotContainsString('NULL', $html);
    }
}
