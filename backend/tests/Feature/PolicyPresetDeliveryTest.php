<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Models\User;
use App\Services\Policies\PolicyCatalogService;
use App\Services\Policies\PolicyCommandClassifier;
use App\Services\Policies\PolicyDispatchService;
use App\Services\Policies\PolicyRemovalRuleBuilder;
use App\Services\Policies\PrivilegedExecutionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/**
 * Found on a lab PC (2026-12-08): every built-in preset assigned to a device must reach it. Scheduled-task commands with quotes and the
 * fast reboot restore preset were cancelled at delivery (the dispatched text differed from the stored text), and removing several
 * policies queued one re-apply job per remaining policy each time.
 */
class PolicyPresetDeliveryTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PolicyCommandClassifier::flushCache();
    }

    private function admin(): User
    {
        return User::query()->create(['name' => 'Admin', 'email' => 'admin-'.Str::random(5).'@example.com', 'password' => 'password', 'is_active' => true]);
    }

    private function device(string $host = 'PC-01'): Device
    {
        return Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => $host, 'os_name' => 'Windows', 'os_version' => '10.0.26100', 'agent_version' => '1.9.5', 'status' => 'online']);
    }

    /** A version made from one rule the way the Policies page does it. */
    private function version(User $admin, string $type, array $config, array $removal = []): PolicyVersion
    {
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Policy '.Str::random(4), 'slug' => 'p-'.Str::random(8), 'category' => 'operations/maintenance', 'priority' => 50]);
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active', 'created_by' => $admin->id, 'published_at' => now()]);
        PolicyRule::query()->create(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'order_index' => 0, 'rule_type' => $type, 'rule_config' => $config, 'enforce' => true]);
        app(PolicyRemovalRuleBuilder::class)->upsertPolicyRemovalProfile($version->id, $type, $config, $admin->id, $removal);
        app(PrivilegedExecutionService::class)->noteEdited($version, $admin->id);

        return $version->refresh();
    }

    private function assign(PolicyVersion $version, string $targetType, string $targetId, User $admin): string
    {
        app(PolicyDispatchService::class)->createPolicyAssignment($version->id, $targetType, $targetId);

        return app(PolicyDispatchService::class)->queueApplyPolicyJob($version, $targetType, $targetId, $admin->id);
    }

    public function test_every_shipped_preset_that_needs_no_approval_is_delivered_to_the_device(): void
    {
        $admin = $this->admin();
        $device = $this->device();
        $privileged = app(PrivilegedExecutionService::class);
        $checked = [];
        foreach (app(PolicyCatalogService::class)->policyCatalog() as $preset) {
            if (! empty($preset['requires_approval'])) {
                continue;
            }
            $version = $this->version($admin, (string) $preset['rule_type'], (array) $preset['rule_json'], (array) ($preset['remove_rules'] ?? []));
            $this->assertNotSame('privileged', $privileged->state($version)['class'], $preset['key'].' is shipped text');
            $jobId = $this->assign($version, 'device', $device->id, $admin);
            $job = DmsJob::query()->findOrFail($jobId);
            $run = JobRun::query()->where('job_id', $jobId)->firstOrFail();

            $this->assertFalse($privileged->blockDelivery($job, $run), $preset['key'].' must reach the device');
            $this->assertSame('pending', $run->refresh()->status, $preset['key']);
            $checked[] = $preset['key'];
        }
        $this->assertContains('recurring_power_schedule', $checked);
        $this->assertContains('fast_reboot_restore_mode', $checked);
    }

    public function test_the_dispatched_scheduled_task_keeps_escaped_quotes_and_other_text_is_still_refused(): void
    {
        $admin = $this->admin();
        $device = $this->device();
        $preset = collect(app(PolicyCatalogService::class)->shippedDefaults())->firstWhere('key', 'weekly_reboot_task');
        $version = $this->version($admin, 'scheduled_task', $preset['rule_json']);
        $job = DmsJob::query()->findOrFail($this->assign($version, 'device', $device->id, $admin));
        $this->assertSame('shutdown.exe /r /t 60 /c \"Scheduled maintenance reboot\"', $job->payload['rules'][0]['config']['command']);

        // A command that is neither shipped nor the version's own form is still not delivered.
        $payload = $job->payload;
        $payload['rules'][0]['config']['command'] = 'shutdown.exe /r /t 0 /c \"Now\"';
        $job->forceFill(['payload' => $payload])->save();
        $run = JobRun::query()->where('job_id', $job->id)->firstOrFail();
        $this->assertTrue(app(PrivilegedExecutionService::class)->blockDelivery($job->refresh(), $run));
        $this->assertSame('cancelled', $run->refresh()->status);
    }

    public function test_an_approved_scheduled_task_with_quotes_is_delivered(): void
    {
        $author = $this->grantTenantPermissions($this->admin(), ['policies.read', 'policies.write', 'policies.privileged_execute']);
        $version = $this->version($author, 'scheduled_task', ['task_name' => 'LabNotice', 'ensure' => 'present', 'schedule' => 'daily', 'time' => '06:00', 'command' => 'msg.exe * "Lab opens at 08:00"']);
        $service = app(PrivilegedExecutionService::class);
        $this->assertSame('privileged', $service->state($version)['class']);
        $service->confirmAndApprove($version, $author, 'Morning notice', 'password');
        $device = $this->device();
        $job = DmsJob::query()->findOrFail($this->assign($version->refresh(), 'device', $device->id, $author));

        $this->assertFalse($service->blockDelivery($job, JobRun::query()->where('job_id', $job->id)->firstOrFail()));
    }

    public function test_reconcile_does_not_repeat_a_job_the_device_has_not_received(): void
    {
        $admin = $this->admin();
        $device = $this->device();
        $dispatch = app(PolicyDispatchService::class);
        $kept = $this->version($admin, 'registry', ['path' => 'HKLM\\SOFTWARE\\Policies\\Lab', 'name' => 'A', 'type' => 'DWORD', 'value' => 1]);
        $this->assign($kept, 'device', $device->id, $admin);

        $this->assertSame(0, $dispatch->queuePolicyReconcileForDevice($device->id, $admin->id));
        $this->assertSame(0, $dispatch->queuePolicyReconcileForDevice($device->id, $admin->id));
        $this->assertSame(1, DmsJob::query()->count());

        // Once the device has the job, a reconcile queues a new one.
        JobRun::query()->update(['status' => 'success']);
        DmsJob::query()->update(['status' => 'completed']);
        $this->assertSame(1, $dispatch->queuePolicyReconcileForDevice($device->id, $admin->id));
        $this->assertSame(2, DmsJob::query()->count());
    }

    public function test_group_reconcile_queues_again_when_a_device_joined_after_the_waiting_job(): void
    {
        $admin = $this->admin();
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab', 'description' => 'g']);
        DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $this->device('PC-A')->id, 'created_at' => now()]);
        $version = $this->version($admin, 'registry', ['path' => 'HKLM\\SOFTWARE\\Policies\\Lab', 'name' => 'B', 'type' => 'DWORD', 'value' => 1]);
        $this->assign($version, 'group', $group->id, $admin);
        $dispatch = app(PolicyDispatchService::class);

        $this->assertSame(0, $dispatch->queuePolicyReconcileForTarget('group', $group->id, $admin->id));
        DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $this->device('PC-B')->id, 'created_at' => now()]);
        $this->assertSame(1, $dispatch->queuePolicyReconcileForTarget('group', $group->id, $admin->id));
    }

    public function test_removing_a_command_policy_never_runs_its_apply_command_again(): void
    {
        $admin = $this->admin();
        $device = $this->device();
        $preset = collect(app(PolicyCatalogService::class)->policyCatalog())->firstWhere('key', 'kiosk_applocker_service_enforced');
        $withRemoval = $this->version($admin, 'command', $preset['rule_json'], $preset['remove_rules']);
        $this->assign($withRemoval, 'device', $device->id, $admin);
        DB::table('policy_assignments')->where('policy_version_id', $withRemoval->id)->delete();
        app(PolicyRemovalRuleBuilder::class)->queuePolicyRemovalProfileForDevice($device->id, $withRemoval->id, $admin->id);
        $cleanup = DmsJob::query()->get()->first(fn (DmsJob $job) => ($job->payload['cleanup'] ?? false) === true);
        // The service's start type is set back to manual, never deleted (a service without Start does not work).
        $this->assertSame([['type' => 'registry', 'config' => $preset['remove_rules'][0]['config'] + ['ensure' => 'present'], 'enforce' => true]], $cleanup->payload['rules']);

        // A command policy without a removal of its own: removing it changes nothing on the PC.
        $guest = collect(app(PolicyCatalogService::class)->policyCatalog())->firstWhere('key', 'disable_guest_account');
        $this->assertSame([], $guest['remove_rules']);
        $noRemoval = $this->version($admin, 'command', $guest['rule_json']);
        $this->assign($noRemoval, 'device', $device->id, $admin);
        DB::table('policy_assignments')->where('policy_version_id', $noRemoval->id)->delete();
        $this->assertSame(0, app(PolicyRemovalRuleBuilder::class)->queuePolicyRemovalProfileForDevice($device->id, $noRemoval->id, $admin->id));
    }

    public function test_removing_restore_mode_or_device_control_sends_their_removal_unless_another_policy_still_sets_it(): void
    {
        $admin = $this->admin();
        $device = $this->device();
        $catalog = collect(app(PolicyCatalogService::class)->policyCatalog())->keyBy('key');
        $removal = function (string $key) use ($admin, $device, $catalog): ?array {
            $preset = $catalog[$key];
            $version = $this->version($admin, (string) $preset['rule_type'], $preset['rule_json'], $preset['remove_rules']);
            $this->assign($version, 'device', $device->id, $admin);
            DB::table('policy_assignments')->where('policy_version_id', $version->id)->delete();
            $before = DmsJob::query()->pluck('id')->all();
            app(PolicyRemovalRuleBuilder::class)->queuePolicyRemovalProfileForDevice($device->id, $version->id, $admin->id);
            $job = DmsJob::query()->whereNotIn('id', $before)->get()->first(fn (DmsJob $j) => ($j->payload['cleanup'] ?? false) === true);

            return $job?->payload['rules'];
        };

        $this->assertSame([['type' => 'reboot_restore_mode', 'config' => ['ensure' => 'absent', 'enabled' => false, 'persistent' => false, 'remove_pending' => true], 'enforce' => true]], $removal('fast_reboot_restore_mode'));
        $this->assertSame([['type' => 'device_control', 'config' => ['removable_storage' => ['removable_disks' => 'allow', 'wpd' => 'allow']], 'enforce' => true]], $removal('usb_storage_block'));

        // Read-only USB stays assigned: removing "block" must not allow USB storage.
        $readOnly = $this->version($admin, 'device_control', $catalog['usb_storage_read_only']['rule_json'], $catalog['usb_storage_read_only']['remove_rules']);
        $this->assign($readOnly, 'device', $device->id, $admin);
        $this->assertNull($removal('usb_storage_block'));
    }

    /** Assigns a version made the way the Publish form does it (no preset removal), removes it and returns the cleanup rules. */
    private function removeFormPolicy(User $admin, Device $device, string $type, array $config, array $storedRemoval = []): ?array
    {
        $version = $this->version($admin, $type, $config, $storedRemoval);
        if ($storedRemoval === []) {
            app(PolicyRemovalRuleBuilder::class)->upsertPolicyRemovalProfile($version->id, $type, $config, $admin->id);
        }
        $this->assign($version, 'device', $device->id, $admin);
        DB::table('policy_assignments')->where('policy_version_id', $version->id)->delete();
        $before = DmsJob::query()->pluck('id')->all();
        app(PolicyRemovalRuleBuilder::class)->queuePolicyRemovalProfileForDevice($device->id, $version->id, $admin->id);

        return DmsJob::query()->whereNotIn('id', $before)->get()->first(fn (DmsJob $j) => ($j->payload['cleanup'] ?? false) === true)?->payload['rules'];
    }

    /** TESTPC, 2026-12-11: a device_control policy made on the Policies page had no removal, so USB storage stayed blocked. */
    public function test_removing_a_device_control_policy_undoes_exactly_what_it_set(): void
    {
        $admin = $this->admin();
        $device = $this->device();
        $config = [
            'removable_storage' => ['removable_disks' => 'deny', 'cd_dvd' => 'read_only', 'deny_all' => true],
            'device_install' => ['deny_device_ids' => ['USB\\VID_0781&PID_5567'], 'retroactive' => true, 'layered' => true],
        ];

        $this->assertSame([[
            'type' => 'device_control',
            'config' => [
                'removable_storage' => ['removable_disks' => 'allow', 'cd_dvd' => 'allow', 'deny_all' => false],
                'device_install' => ['deny_device_ids' => [], 'layered' => false],
            ],
            'enforce' => true,
        ]], $this->removeFormPolicy($admin, $device, 'device_control', $config));

        // Another policy still makes CD/DVD read-only: only that class is left as it is.
        $keep = $this->version($admin, 'device_control', ['removable_storage' => ['cd_dvd' => 'read_only']]);
        $this->assign($keep, 'device', $device->id, $admin);
        $rules = $this->removeFormPolicy($admin, $device, 'device_control', ['removable_storage' => ['removable_disks' => 'deny', 'cd_dvd' => 'deny']]);
        $this->assertSame(['removable_storage' => ['removable_disks' => 'allow']], $rules[0]['config']);
    }

    public function test_removing_a_firewall_policy_deletes_its_named_rules_and_never_turns_the_firewall_off(): void
    {
        $admin = $this->admin();
        $device = $this->device();
        $config = ['state' => 'off', 'rules' => [
            ['name' => 'DMS Allow RDP', 'direction' => 'in', 'action' => 'allow', 'protocol' => 'tcp', 'local_port' => '3389'],
            ['name' => 'Old rule', 'ensure' => 'absent'],
        ]];
        $this->assertSame([[
            'type' => 'firewall',
            'config' => ['state' => 'on', 'rules' => [['name' => 'DMS Allow RDP', 'ensure' => 'absent']]],
            'enforce' => true,
        ]], $this->removeFormPolicy($admin, $device, 'firewall', $config));

        // A policy that only turns the firewall on has nothing to undo.
        $this->assertNull($this->removeFormPolicy($admin, $device, 'firewall', ['state' => 'on']));

        // Another firewall policy keeps its state and its own rule of the same name.
        $other = $this->version($admin, 'firewall', ['state' => 'off', 'rules' => [['name' => 'DMS Allow RDP', 'direction' => 'in', 'action' => 'allow']]]);
        $this->assign($other, 'device', $device->id, $admin);
        $rules = $this->removeFormPolicy($admin, $device, 'firewall', ['state' => 'on', 'rules' => [
            ['name' => 'DMS Allow RDP', 'direction' => 'in', 'action' => 'allow'],
            ['name' => 'DMS Block SMB', 'direction' => 'in', 'action' => 'block', 'protocol' => 'tcp', 'local_port' => '445'],
        ]]);
        $this->assertSame(['state' => 'off', 'rules' => [['name' => 'DMS Block SMB', 'ensure' => 'absent']]], $rules[0]['config']);
    }

    /**
     * TESTPC, 2026-12-11: removing a windows_update policy forced "updates from Microsoft" and left its own values (AUOptions, deferrals).
     * The removal now deletes exactly the policy values it wrote; stored profiles with the old removal use the new one.
     */
    public function test_removing_a_windows_update_policy_deletes_its_policy_values(): void
    {
        $admin = $this->admin();
        $device = $this->device();
        $config = ['active_hours_start' => 7, 'active_hours_end' => 19, 'au_options' => 4, 'pause_updates_days' => 7];
        $legacy = [['type' => 'windows_update', 'config' => ['active_hours_start' => 8, 'active_hours_end' => 17, 'update_source' => 'microsoft', 'enable_target_group' => false, 'block_internet_updates' => false], 'enforce' => true]];
        $rules = $this->removeFormPolicy($admin, $device, 'windows_update', $config, $legacy);

        $root = 'HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows\\WindowsUpdate';
        $this->assertSame([
            ['type' => 'windows_update', 'config' => ['active_hours_start' => 8, 'active_hours_end' => 17], 'enforce' => true],
            ['type' => 'registry', 'config' => ['path' => $root.'\\AU', 'name' => 'AUOptions', 'type' => 'DWORD', 'ensure' => 'absent'], 'enforce' => true],
            ['type' => 'registry', 'config' => ['path' => $root, 'name' => 'DeferQualityUpdatesPeriodInDays', 'type' => 'DWORD', 'ensure' => 'absent'], 'enforce' => true],
            ['type' => 'registry', 'config' => ['path' => $root, 'name' => 'DeferFeatureUpdatesPeriodInDays', 'type' => 'DWORD', 'ensure' => 'absent'], 'enforce' => true],
        ], $rules);

        // Another windows_update policy still sets AUOptions: its active hours and that value stay.
        $keep = $this->version($admin, 'windows_update', ['active_hours_start' => 9, 'active_hours_end' => 18, 'au_options' => 3]);
        $this->assign($keep, 'device', $device->id, $admin);
        $rules = $this->removeFormPolicy($admin, $device, 'windows_update', $config);
        $this->assertSame(['DeferQualityUpdatesPeriodInDays', 'DeferFeatureUpdatesPeriodInDays'], array_map(fn ($r) => $r['config']['name'], $rules));
    }

    public function test_removing_an_app_control_policy_takes_app_control_off_the_device(): void
    {
        $admin = $this->admin();
        $device = $this->device();
        $audit = collect(app(PolicyCatalogService::class)->policyCatalog())->firstWhere('key', 'app_control_audit');
        $make = fn () => $this->version($admin, 'app_control', $audit['rule_json'], $audit['remove_rules']);
        $removeJobs = fn () => DmsJob::query()->where('job_type', 'app_control_remove')->where('target_id', $device->id)->count();

        // Another App Control policy is still assigned: nothing is removed.
        $first = $make();
        $second = $make();
        $this->assign($first, 'device', $device->id, $admin);
        $this->assign($second, 'device', $device->id, $admin);
        DB::table('policy_assignments')->where('policy_version_id', $first->id)->delete();
        app(PolicyRemovalRuleBuilder::class)->queuePolicyRemovalProfileForDevice($device->id, $first->id, $admin->id);
        $this->assertSame(0, $removeJobs());

        DB::table('policy_assignments')->where('policy_version_id', $second->id)->delete();
        $this->assertSame(1, app(PolicyRemovalRuleBuilder::class)->queuePolicyRemovalProfileForDevice($device->id, $second->id, $admin->id));
        $this->assertSame(1, $removeJobs());
        $job = DmsJob::query()->where('job_type', 'app_control_remove')->firstOrFail();
        $this->assertSame('pending', JobRun::query()->where('job_id', $job->id)->value('status'));
    }

    public function test_removing_an_assignment_cancels_its_undelivered_apply_jobs_unless_a_group_still_assigns_it(): void
    {
        $admin = $this->admin();
        $device = $this->device();
        $removed = $this->version($admin, 'registry', ['path' => 'HKLM\\SOFTWARE\\Policies\\Lab', 'name' => 'C', 'type' => 'DWORD', 'value' => 1]);
        $applyJob = $this->assign($removed, 'device', $device->id, $admin);

        DB::table('policy_assignments')->where('policy_version_id', $removed->id)->delete();
        $this->assertSame(1, app(PolicyRemovalRuleBuilder::class)->queuePolicyRemovalProfileForDevice($device->id, $removed->id, $admin->id));

        $this->assertSame('cancelled', JobRun::query()->where('job_id', $applyJob)->value('status'));
        $this->assertSame('cancelled', DmsJob::query()->whereKey($applyJob)->value('status'));
        $cleanup = DmsJob::query()->get()->first(fn (DmsJob $job) => ($job->payload['cleanup'] ?? false) === true);
        $this->assertSame('pending', JobRun::query()->where('job_id', $cleanup->id)->value('status'));

        // Still assigned through a group: the waiting job stays.
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab', 'description' => 'g']);
        DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $device->id, 'created_at' => now()]);
        $shared = $this->version($admin, 'registry', ['path' => 'HKLM\\SOFTWARE\\Policies\\Lab', 'name' => 'D', 'type' => 'DWORD', 'value' => 1]);
        $sharedJob = $this->assign($shared, 'device', $device->id, $admin);
        app(PolicyDispatchService::class)->createPolicyAssignment($shared->id, 'group', $group->id);
        DB::table('policy_assignments')->where('policy_version_id', $shared->id)->where('target_type', 'device')->delete();
        app(PolicyRemovalRuleBuilder::class)->queuePolicyRemovalProfileForDevice($device->id, $shared->id, $admin->id);

        $this->assertSame('pending', JobRun::query()->where('job_id', $sharedJob)->value('status'));
    }
}
