<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\PackageFile;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

class PolicyAndSoftwareLifecycleTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    public function test_policy_add_and_remove_lifecycle_for_group_and_device_targets(): void
    {
        $user = User::query()->create([
            'name' => 'Tester',
            'email' => 'tester@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $this->actingAs($this->grantSuperAdmin($user));

        $device = Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'TEST-DEVICE-01',
            'os_name' => 'Windows',
            'os_version' => '10.0.19045',
            'agent_version' => '2.0.2',
            'status' => 'online',
        ]);

        $group = DeviceGroup::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'QA Group',
            'description' => 'Lifecycle test group',
        ]);

        DB::table('device_group_memberships')->insert([
            'device_group_id' => $group->id,
            'device_id' => $device->id,
            'created_at' => now(),
        ]);

        $policy = Policy::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Hide Drives',
            'slug' => 'hide-drives-test',
            'category' => 'education/lab_lockdown',
            'status' => 'active',
        ]);

        $version = PolicyVersion::query()->create([
            'id' => (string) Str::uuid(),
            'policy_id' => $policy->id,
            'version_number' => 1,
            'status' => 'active',
            'created_by' => $user->id,
            'published_at' => now(),
        ]);

        PolicyRule::query()->create([
            'id' => (string) Str::uuid(),
            'policy_version_id' => $version->id,
            'order_index' => 0,
            'rule_type' => 'registry',
            'rule_config' => [
                'path' => 'HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Policies\\Explorer',
                'name' => 'NoDrives',
                'type' => 'DWORD',
                'value' => 67108863,
            ],
            'enforce' => true,
        ]);

        $this->post(route('admin.groups.policies.add', $group->id), [
            'policy_version_id' => $version->id,
            'queue_now' => 1,
        ])->assertRedirect();

        $groupAssignmentId = (string) DB::table('policy_assignments')
            ->where('target_type', 'group')
            ->where('target_id', $group->id)
            ->where('policy_version_id', $version->id)
            ->value('id');
        $this->assertNotSame('', $groupAssignmentId);

        $this->delete(route('admin.groups.policies.remove', [$group->id, $groupAssignmentId]))
            ->assertRedirect();

        $cleanupJob = DmsJob::query()
            ->where('job_type', 'apply_policy')
            ->where('target_type', 'device')
            ->where('target_id', $device->id)
            ->where('payload->cleanup', true)
            ->latest('created_at')
            ->first();
        $this->assertNotNull($cleanupJob, 'Expected cleanup apply_policy job after group policy removal.');
        $cleanupPayload = is_array($cleanupJob->payload) ? $cleanupJob->payload : [];
        $cleanupRules = is_array($cleanupPayload['rules'] ?? null) ? $cleanupPayload['rules'] : [];
        $this->assertNotEmpty($cleanupRules);
        $this->assertSame('registry', strtolower((string) ($cleanupRules[0]['type'] ?? '')));
        $this->assertSame('absent', strtolower((string) (($cleanupRules[0]['config']['ensure'] ?? ''))));

        DB::table('policy_assignments')->insert([
            'id' => (string) Str::uuid(),
            'policy_version_id' => $version->id,
            'target_type' => 'device',
            'target_id' => $device->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $deviceAssignmentId = (string) DB::table('policy_assignments')
            ->where('target_type', 'device')
            ->where('target_id', $device->id)
            ->where('policy_version_id', $version->id)
            ->value('id');
        $this->assertNotSame('', $deviceAssignmentId);

        $this->delete(route('admin.devices.policies.remove', [$device->id, $deviceAssignmentId]))
            ->assertRedirect();

        $deviceCleanupJob = DmsJob::query()
            ->where('job_type', 'apply_policy')
            ->where('target_type', 'device')
            ->where('target_id', $device->id)
            ->where('payload->cleanup', true)
            ->latest('created_at')
            ->first();
        $this->assertNotNull($deviceCleanupJob, 'Expected cleanup apply_policy job after device policy removal.');
    }

    public function test_local_admin_restriction_queues_restore_cleanup_when_removed_from_group_or_device(): void
    {
        $user = User::query()->create([
            'name' => 'Tester',
            'email' => 'tester-local-admin-cleanup@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $this->actingAs($this->grantSuperAdmin($user));

        [$device, $group] = $this->createDeviceAndGroupFixture('LOCALADMIN', 'Local Admin Cleanup Group');
        $version = $this->createPolicyVersionWithSingleRule(
            $user,
            'Student Lab - Local Admin Restriction',
            'student-lab-local-admin-restriction-test',
            'local_group',
            [
                'group' => 'Administrators',
                'allowed_members' => ['Administrator', 'DOMAIN\\Lab-IT-Admins'],
            ]
        );

        $this->post(route('admin.groups.policies.add', $group->id), [
            'policy_version_id' => $version->id,
            'queue_now' => 0,
        ])->assertRedirect();

        $groupAssignmentId = (string) DB::table('policy_assignments')
            ->where('target_type', 'group')
            ->where('target_id', $group->id)
            ->where('policy_version_id', $version->id)
            ->value('id');
        $this->assertNotSame('', $groupAssignmentId);

        $this->delete(route('admin.groups.policies.remove', [$group->id, $groupAssignmentId]))
            ->assertRedirect();

        $this->assertLatestCleanupRulesForDevice($device->id, function (array $rules): void {
            $hasCleanup = collect($rules)->contains(function ($rule) {
                return strtolower((string) ($rule['type'] ?? '')) === 'local_group'
                    && strtolower((string) (($rule['config']['group'] ?? ''))) === 'administrators'
                    && strtolower((string) (($rule['config']['ensure'] ?? ''))) === 'absent'
                    && (bool) (($rule['config']['restore_previous'] ?? false)) === true
                    && (bool) (($rule['config']['strict_restore'] ?? false)) === true;
            });

            $this->assertTrue($hasCleanup, 'Expected local_group restore cleanup after group removal.');
        });

        DB::table('policy_assignments')->insert([
            'id' => (string) Str::uuid(),
            'policy_version_id' => $version->id,
            'target_type' => 'device',
            'target_id' => $device->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $deviceAssignmentId = (string) DB::table('policy_assignments')
            ->where('target_type', 'device')
            ->where('target_id', $device->id)
            ->where('policy_version_id', $version->id)
            ->value('id');
        $this->assertNotSame('', $deviceAssignmentId);

        $this->delete(route('admin.devices.policies.remove', [$device->id, $deviceAssignmentId]))
            ->assertRedirect();

        $this->assertLatestCleanupRulesForDevice($device->id, function (array $rules): void {
            $hasCleanup = collect($rules)->contains(function ($rule) {
                return strtolower((string) ($rule['type'] ?? '')) === 'local_group'
                    && strtolower((string) (($rule['config']['group'] ?? ''))) === 'administrators'
                    && strtolower((string) (($rule['config']['ensure'] ?? ''))) === 'absent'
                    && (bool) (($rule['config']['restore_previous'] ?? false)) === true
                    && (bool) (($rule['config']['strict_restore'] ?? false)) === true;
            });

            $this->assertTrue($hasCleanup, 'Expected local_group restore cleanup after device removal.');
        });
    }

    public function test_disable_control_panel_restores_default_when_removed_from_group_or_device(): void
    {
        $user = User::query()->create([
            'name' => 'Tester',
            'email' => 'tester-control-panel-cleanup@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $this->actingAs($this->grantSuperAdmin($user));

        [$device, $group] = $this->createDeviceAndGroupFixture('NOCP', 'Control Panel Cleanup Group');
        $version = $this->createPolicyVersionWithSingleRule(
            $user,
            'Disable Control Panel',
            'disable-control-panel-cleanup-test',
            'registry',
            [
                'path' => 'HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Policies\\Explorer',
                'name' => 'NoControlPanel',
                'type' => 'DWORD',
                'value' => 1,
            ]
        );

        $this->post(route('admin.groups.policies.add', $group->id), [
            'policy_version_id' => $version->id,
            'queue_now' => 0,
        ])->assertRedirect();

        $groupAssignmentId = (string) DB::table('policy_assignments')
            ->where('target_type', 'group')
            ->where('target_id', $group->id)
            ->where('policy_version_id', $version->id)
            ->value('id');
        $this->assertNotSame('', $groupAssignmentId);

        $this->delete(route('admin.groups.policies.remove', [$group->id, $groupAssignmentId]))
            ->assertRedirect();

        $this->assertLatestCleanupRulesForDevice($device->id, function (array $rules): void {
            $hasCleanup = collect($rules)->contains(function ($rule) {
                return strtolower((string) ($rule['type'] ?? '')) === 'registry'
                    && strtoupper((string) (($rule['config']['path'] ?? ''))) === 'HKLM\\SOFTWARE\\MICROSOFT\\WINDOWS\\CURRENTVERSION\\POLICIES\\EXPLORER'
                    && strtoupper((string) (($rule['config']['name'] ?? ''))) === 'NOCONTROLPANEL'
                    && strtolower((string) (($rule['config']['ensure'] ?? ''))) === 'absent';
            });

            $this->assertTrue($hasCleanup, 'Expected NoControlPanel cleanup after group removal.');
        });

        DB::table('policy_assignments')->insert([
            'id' => (string) Str::uuid(),
            'policy_version_id' => $version->id,
            'target_type' => 'device',
            'target_id' => $device->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $deviceAssignmentId = (string) DB::table('policy_assignments')
            ->where('target_type', 'device')
            ->where('target_id', $device->id)
            ->where('policy_version_id', $version->id)
            ->value('id');
        $this->assertNotSame('', $deviceAssignmentId);

        $this->delete(route('admin.devices.policies.remove', [$device->id, $deviceAssignmentId]))
            ->assertRedirect();

        $this->assertLatestCleanupRulesForDevice($device->id, function (array $rules): void {
            $hasCleanup = collect($rules)->contains(function ($rule) {
                return strtolower((string) ($rule['type'] ?? '')) === 'registry'
                    && strtoupper((string) (($rule['config']['path'] ?? ''))) === 'HKLM\\SOFTWARE\\MICROSOFT\\WINDOWS\\CURRENTVERSION\\POLICIES\\EXPLORER'
                    && strtoupper((string) (($rule['config']['name'] ?? ''))) === 'NOCONTROLPANEL'
                    && strtolower((string) (($rule['config']['ensure'] ?? ''))) === 'absent';
            });

            $this->assertTrue($hasCleanup, 'Expected NoControlPanel cleanup after device removal.');
        });
    }

    public function test_software_add_and_remove_lifecycle_for_group_target(): void
    {
        $user = User::query()->create([
            'name' => 'Tester',
            'email' => 'tester-software@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $this->actingAs($this->grantSuperAdmin($user));

        $device = Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'TEST-DEVICE-02',
            'os_name' => 'Windows',
            'os_version' => '10.0.19045',
            'agent_version' => '2.0.2',
            'status' => 'online',
        ]);

        $group = DeviceGroup::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'QA Software Group',
            'description' => 'Package lifecycle test',
        ]);

        DB::table('device_group_memberships')->insert([
            'device_group_id' => $group->id,
            'device_id' => $device->id,
            'created_at' => now(),
        ]);

        $package = PackageModel::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Notepad++',
            'slug' => 'notepadplusplus.notepadplusplus',
            'publisher' => 'Notepad++',
            'package_type' => 'winget',
            'is_active' => true,
        ]);

        $version = PackageVersion::query()->create([
            'id' => (string) Str::uuid(),
            'package_id' => $package->id,
            'version' => '8.6.0',
            'channel' => 'stable',
            'install_args' => ['winget_id' => 'Notepad++.Notepad++'],
            'uninstall_args' => ['winget_id' => 'Notepad++.Notepad++'],
            'detection_rules' => ['type' => 'version', 'value' => '8.6.0'],
            'is_deprecated' => false,
        ]);

        $this->post(route('admin.groups.packages.add', $group->id), [
            'package_version_id' => $version->id,
            'priority' => 100,
            'stagger_seconds' => 0,
            'expires_hours' => 24,
            'public_base_url' => 'http://10.10.10.10',
        ])->assertRedirect();

        $installJob = DmsJob::query()
            ->where('target_type', 'group')
            ->where('target_id', $group->id)
            ->where('job_type', 'install_package')
            ->where('payload->package_version_id', $version->id)
            ->latest('created_at')
            ->first();
        $this->assertNotNull($installJob, 'Expected install_package job when assigning package to group.');

        $this->assertDatabaseHas('job_runs', [
            'job_id' => $installJob->id,
            'device_id' => $device->id,
            'status' => 'pending',
        ]);

        $this->delete(route('admin.groups.packages.remove', [$group->id, $installJob->id]))
            ->assertRedirect();

        $this->assertDatabaseMissing('jobs', [
            'id' => $installJob->id,
        ]);

        $uninstallJob = DmsJob::query()
            ->where('target_type', 'device')
            ->where('target_id', $device->id)
            ->where('job_type', 'uninstall_package')
            ->where('payload->package_version_id', $version->id)
            ->latest('created_at')
            ->first();
        $this->assertNotNull($uninstallJob, 'Expected uninstall job after removing package assignment from group.');

        $this->assertDatabaseHas('job_runs', [
            'job_id' => $uninstallJob->id,
            'device_id' => $device->id,
            'status' => 'pending',
        ]);
    }

    public function test_custom_package_uninstall_uses_backward_compatible_command_fallbacks(): void
    {
        $user = User::query()->create([
            'name' => 'Tester',
            'email' => 'tester-custom-uninstall@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $this->actingAs($this->grantSuperAdmin($user));

        $device = Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'TEST-DEVICE-03',
            'os_name' => 'Windows',
            'os_version' => '10.0.19045',
            'agent_version' => '2.0.2',
            'status' => 'online',
        ]);

        $group = DeviceGroup::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'QA Custom Group',
            'description' => 'Custom uninstall fallback test',
        ]);

        DB::table('device_group_memberships')->insert([
            'device_group_id' => $group->id,
            'device_id' => $device->id,
            'created_at' => now(),
        ]);

        $package = PackageModel::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Legacy App',
            'slug' => 'legacy-app',
            'publisher' => 'Legacy Corp',
            'package_type' => 'exe',
            'is_active' => true,
        ]);

        $version = PackageVersion::query()->create([
            'id' => (string) Str::uuid(),
            'package_id' => $package->id,
            'version' => '1.0.0',
            'channel' => 'stable',
            'install_args' => [
                'silent_args' => '/S',
                'uninstall_command' => '"C:\\Program Files\\Legacy App\\uninstall.exe" /S',
            ],
            'uninstall_args' => [],
            'detection_rules' => ['type' => 'file', 'value' => 'C:\\Program Files\\Legacy App\\app.exe'],
            'is_deprecated' => false,
        ]);
        PackageFile::query()->create([
            'id' => (string) Str::uuid(),
            'package_version_id' => $version->id,
            'file_name' => 'legacy-app-1.0.0.exe',
            'source_uri' => 'https://example.invalid/legacy-app-1.0.0.exe',
            'size_bytes' => 1024,
            'sha256' => str_repeat('a', 64),
            'signature_metadata' => [],
        ]);

        $installJob = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => 'install_exe',
            'status' => 'success',
            'priority' => 100,
            'payload' => [
                'package_id' => $package->id,
                'package_version_id' => $version->id,
                'download_url' => 'https://example.invalid/legacy-app-1.0.0.exe',
                'file_name' => 'legacy-app-1.0.0.exe',
                'silent_args' => '/S',
            ],
            'target_type' => 'group',
            'target_id' => $group->id,
            'created_by' => $user->id,
        ]);
        DB::table('job_runs')->insert([
            'id' => (string) Str::uuid(),
            'job_id' => $installJob->id,
            'device_id' => $device->id,
            'status' => 'success',
            'attempt_count' => 1,
            'created_at' => now(),
            'updated_at' => now(),
            'finished_at' => now(),
        ]);

        $this->delete(route('admin.groups.packages.remove', [$group->id, $installJob->id]))
            ->assertRedirect();

        $uninstallJob = DmsJob::query()
            ->where('target_type', 'device')
            ->where('target_id', $device->id)
            ->where('job_type', 'uninstall_exe')
            ->where('payload->package_version_id', $version->id)
            ->latest('created_at')
            ->first();

        $this->assertNotNull($uninstallJob, 'Expected uninstall_exe job from install_args.uninstall_command fallback.');
        $payload = is_array($uninstallJob->payload) ? $uninstallJob->payload : [];
        $this->assertSame(
            '"C:\\Program Files\\Legacy App\\uninstall.exe" /S',
            (string) ($payload['command'] ?? '')
        );
    }

    public function test_device_deploy_accepts_extensionless_exe_artifact_name(): void
    {
        $user = User::query()->create([
            'name' => 'Tester',
            'email' => 'tester-device-deploy-extensionless@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $this->actingAs($this->grantSuperAdmin($user));

        $device = Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'TEST-DEVICE-DEPLOY-01',
            'os_name' => 'Windows',
            'os_version' => '10.0.19045',
            'agent_version' => '2.0.2',
            'status' => 'online',
        ]);

        $package = PackageModel::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Remote Notepad++',
            'slug' => 'remote-notepad',
            'publisher' => 'Remote Publisher',
            'package_type' => 'exe',
            'is_active' => true,
        ]);
        $version = PackageVersion::query()->create([
            'id' => (string) Str::uuid(),
            'package_id' => $package->id,
            'version' => '8.9.2',
            'channel' => 'stable',
            'install_args' => ['silent_args' => '/S'],
            'uninstall_args' => ['command' => '"C:\\Program Files\\Remote Notepad++\\uninstall.exe" /S'],
            'detection_rules' => ['type' => 'registry', 'value' => 'HKLM\\SOFTWARE\\RemoteNotepad'],
            'is_deprecated' => false,
        ]);
        PackageFile::query()->create([
            'id' => (string) Str::uuid(),
            'package_version_id' => $version->id,
            'file_name' => 'download',
            'source_uri' => 'https://example.invalid/download',
            'size_bytes' => 1024,
            'sha256' => str_repeat('b', 64),
            'signature_metadata' => [],
        ]);

        $response = $this->post(route('admin.packages.versions.deploy', $version->id), [
            'target_scope' => 'device',
            'target_id' => $device->id,
            'priority' => 100,
            'stagger_seconds' => 0,
            'expires_hours' => 24,
            'public_base_url' => 'http://10.10.10.10',
        ]);
        $response->assertRedirect();
        $response->assertSessionDoesntHaveErrors(['package_deploy']);

        $job = DmsJob::query()
            ->where('target_type', 'device')
            ->where('target_id', $device->id)
            ->where('payload->package_version_id', $version->id)
            ->latest('created_at')
            ->first();
        $this->assertNotNull($job, 'Expected device install job to be queued.');
        $this->assertSame('install_exe', (string) $job->job_type);
        $payload = is_array($job->payload) ? $job->payload : [];
        $this->assertSame('download.exe', (string) ($payload['file_name'] ?? ''));
    }

    public function test_group_assignment_accepts_extensionless_exe_artifact_name(): void
    {
        $user = User::query()->create([
            'name' => 'Tester',
            'email' => 'tester-group-deploy-extensionless@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $this->actingAs($this->grantSuperAdmin($user));

        $device = Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'TEST-DEVICE-GROUP-01',
            'os_name' => 'Windows',
            'os_version' => '10.0.19045',
            'agent_version' => '2.0.2',
            'status' => 'online',
        ]);

        $group = DeviceGroup::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'QA Group Extensionless Deploy',
            'description' => 'Group extensionless artifact deploy test',
        ]);
        DB::table('device_group_memberships')->insert([
            'device_group_id' => $group->id,
            'device_id' => $device->id,
            'created_at' => now(),
        ]);

        $package = PackageModel::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Remote Notepad++ Group',
            'slug' => 'remote-notepad-group',
            'publisher' => 'Remote Publisher',
            'package_type' => 'exe',
            'is_active' => true,
        ]);
        $version = PackageVersion::query()->create([
            'id' => (string) Str::uuid(),
            'package_id' => $package->id,
            'version' => '8.9.2',
            'channel' => 'stable',
            'install_args' => ['silent_args' => '/S'],
            'uninstall_args' => ['command' => '"C:\\Program Files\\Remote Notepad++\\uninstall.exe" /S'],
            'detection_rules' => ['type' => 'registry', 'value' => 'HKLM\\SOFTWARE\\RemoteNotepad'],
            'is_deprecated' => false,
        ]);
        PackageFile::query()->create([
            'id' => (string) Str::uuid(),
            'package_version_id' => $version->id,
            'file_name' => 'download',
            'source_uri' => 'https://example.invalid/download',
            'size_bytes' => 1024,
            'sha256' => str_repeat('c', 64),
            'signature_metadata' => [],
        ]);

        $response = $this->post(route('admin.groups.packages.add', $group->id), [
            'package_version_id' => $version->id,
            'priority' => 100,
            'stagger_seconds' => 0,
            'expires_hours' => 24,
            'public_base_url' => 'http://10.10.10.10',
        ]);
        $response->assertRedirect();
        $response->assertSessionDoesntHaveErrors(['group_package']);

        $job = DmsJob::query()
            ->where('target_type', 'group')
            ->where('target_id', $group->id)
            ->where('payload->package_version_id', $version->id)
            ->latest('created_at')
            ->first();
        $this->assertNotNull($job, 'Expected group install job to be queued.');
        $this->assertSame('install_exe', (string) $job->job_type);
        $payload = is_array($job->payload) ? $job->payload : [];
        $this->assertSame('download.exe', (string) ($payload['file_name'] ?? ''));
    }

    public function test_software_inventory_matches_notepad_architecture_variant_to_managed_package(): void
    {
        $user = User::query()->create([
            'name' => 'Tester',
            'email' => 'tester-software-managed-match@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $this->actingAs($this->grantSuperAdmin($user));

        PackageModel::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Remote Notepad++',
            'slug' => 'remote-notepad',
            'publisher' => null,
            'package_type' => 'exe',
            'is_active' => true,
        ]);

        Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'TEST-NPP-MANAGED-01',
            'os_name' => 'Windows',
            'os_version' => '10.0.19045',
            'agent_version' => '2.0.2',
            'status' => 'online',
            'tags' => [
                'inventory' => [
                    'installed_software' => [
                        [
                            'name' => 'Notepad++ (64-bit x64)',
                            'publisher' => 'Notepad++ Team',
                            'version' => '8.9.3',
                        ],
                    ],
                ],
            ],
        ]);

        $controller = app(\App\Services\Assets\SoftwareInventorySummaryService::class);
        $method = new \ReflectionMethod($controller, 'collectSoftwareInventorySummary');
        $method->setAccessible(true);

        $summary = $method->invoke($controller, '');
        $rows = $summary['rows'] ?? collect();
        if (is_array($rows)) {
            $rows = collect($rows);
        }

        $notepadRow = $rows->first(function ($row) {
            return is_array($row) && str_contains(strtolower((string) ($row['name'] ?? '')), 'notepad++');
        });

        $this->assertNotNull($notepadRow, 'Expected Notepad++ inventory row to be present.');
        $this->assertTrue((bool) ($notepadRow['managed'] ?? false), 'Expected Notepad++ architecture variant to be marked as managed.');
    }

    public function test_policy_catalog_includes_recurring_power_schedule_preset(): void
    {
        $controller = app(\App\Services\Policies\PolicyCatalogService::class);
        $method = new \ReflectionMethod($controller, 'policyCatalog');
        $method->setAccessible(true);

        $catalog = $method->invoke($controller);
        $rows = is_array($catalog) ? collect($catalog) : collect();
        $preset = $rows->first(function ($item) {
            return is_array($item) && (($item['key'] ?? null) === 'recurring_power_schedule');
        });

        $this->assertNotNull($preset, 'Expected recurring_power_schedule preset in policy catalog.');
        $this->assertSame('scheduled_task', (string) ($preset['rule_type'] ?? ''));
        $this->assertSame('daily', (string) (($preset['rule_json']['schedule'] ?? '')));
        $this->assertSame('23:00', (string) (($preset['rule_json']['time'] ?? '')));
        $this->assertSame('DmsRecurringPowerSchedule', (string) (($preset['rule_json']['task_name'] ?? '')));
    }

    public function test_policy_detail_shows_scheduled_task_builder_gui(): void
    {
        $user = User::query()->create([
            'name' => 'Tester',
            'email' => 'tester-policy-detail-scheduled-ui@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $this->actingAs($this->grantSuperAdmin($user));

        $policy = Policy::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Scheduled Power Policy',
            'slug' => 'scheduled-power-policy',
            'category' => 'operations/maintenance',
            'status' => 'draft',
        ]);

        $this->get(route('admin.policies.show', $policy->id))
            ->assertOk()
            ->assertSee('Scheduled Task Builder')
            ->assertSee('Task Template')
            ->assertSee('Power: Daily Shutdown')
            ->assertSee('custom command');
    }

    public function test_scheduled_task_dispatch_payload_escapes_embedded_quotes(): void
    {
        $user = User::query()->create([
            'name' => 'Tester',
            'email' => 'tester-scheduled-task-dispatch@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $this->actingAs($this->grantSuperAdmin($user));

        $device = Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'TEST-SCHEDULED-TASK-DISPATCH',
            'os_name' => 'Windows',
            'os_version' => '10.0.19045',
            'agent_version' => '2.0.2',
            'status' => 'online',
        ]);

        $version = $this->createPolicyVersionWithSingleRule(
            $user,
            'Lab Daily Reboot',
            'lab-daily-reboot-dispatch-test',
            'scheduled_task',
            [
                'task_name' => 'LabDailyReboot',
                'ensure' => 'present',
                'schedule' => 'daily',
                'time' => '01:34',
                'command' => 'shutdown.exe /r /t 60 /f /c "Daily non-persistent lab reset"',
            ]
        );

        $this->post(route('admin.policies.versions.assignments.create', [$version->policy_id, $version->id]), [
            'target_type' => 'device',
            'target_id' => $device->id,
            'queue_job' => 1,
        ])->assertRedirect();

        $job = DmsJob::query()
            ->where('job_type', 'apply_policy')
            ->where('target_type', 'device')
            ->where('target_id', $device->id)
            ->where('payload->policy_version_id', $version->id)
            ->whereNull('payload->cleanup')
            ->latest('created_at')
            ->first();

        $this->assertNotNull($job, 'Expected apply_policy job for scheduled_task assignment.');
        $payload = is_array($job->payload) ? $job->payload : [];
        $rules = is_array($payload['rules'] ?? null) ? $payload['rules'] : [];
        $this->assertNotEmpty($rules);

        $rule = is_array($rules[0] ?? null) ? $rules[0] : [];
        $this->assertSame('scheduled_task', strtolower((string) ($rule['type'] ?? '')));
        $command = (string) (($rule['config']['command'] ?? ''));
        $this->assertStringContainsString('\\"Daily non-persistent lab reset\\"', $command);
    }

    public function test_windows_update_policy_can_be_created_assigned_to_group_and_backfilled_for_new_members(): void
    {
        $user = User::query()->create([
            'name' => 'Tester',
            'email' => 'tester-windows-update-group@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $this->actingAs($this->grantSuperAdmin($user));

        $existingDevice = Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'TEST-WSUS-EXISTING',
            'os_name' => 'Windows',
            'os_version' => '10.0.19045',
            'agent_version' => '2.0.2',
            'status' => 'online',
        ]);

        $newDevice = Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'TEST-WSUS-NEW',
            'os_name' => 'Windows',
            'os_version' => '10.0.19045',
            'agent_version' => '2.0.2',
            'status' => 'online',
        ]);

        $group = DeviceGroup::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Accounting Laptops',
            'description' => 'Windows Update WSUS policy test group',
        ]);

        DB::table('device_group_memberships')->insert([
            'device_group_id' => $group->id,
            'device_id' => $existingDevice->id,
            'created_at' => now(),
        ]);

        $policy = Policy::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Windows Update Policy',
            'slug' => 'windows-update-policy-test',
            'category' => 'update/windows_update',
            'status' => 'active',
        ]);

        $ruleConfig = [
            'active_hours_start' => 7,
            'active_hours_end' => 18,
            'force_install_window' => '23:00-05:00',
            'update_source' => 'wsus',
            'wsus_server' => 'http://wsus:8530',
            'wsus_status_server' => 'http://wsus:8530',
            'target_group' => 'Accounting-Laptops',
            'enable_target_group' => true,
            'block_internet_updates' => true,
        ];

        $this->post(route('admin.policies.versions.create', $policy->id), [
            'version_number' => 1,
            'apply_mode' => 'json',
            'rule_type' => 'windows_update',
            'rule_json' => json_encode($ruleConfig, JSON_THROW_ON_ERROR),
            'remove_mode' => 'auto',
            'assign_now' => 1,
            'target_type' => 'group',
            'target_id' => $group->id,
        ])->assertRedirect();

        $version = PolicyVersion::query()
            ->where('policy_id', $policy->id)
            ->where('version_number', 1)
            ->first();
        $this->assertNotNull($version, 'Expected windows update policy version to be created.');

        $this->assertDatabaseHas('policy_assignments', [
            'policy_version_id' => $version->id,
            'target_type' => 'group',
            'target_id' => $group->id,
        ]);

        $groupJob = DmsJob::query()
            ->where('job_type', 'apply_policy')
            ->where('target_type', 'group')
            ->where('target_id', $group->id)
            ->where('payload->policy_version_id', $version->id)
            ->latest('created_at')
            ->first();
        $this->assertNotNull($groupJob, 'Expected apply_policy job for group-assigned Windows Update policy.');

        $payload = is_array($groupJob->payload) ? $groupJob->payload : [];
        $rules = is_array($payload['rules'] ?? null) ? $payload['rules'] : [];
        $this->assertCount(1, $rules);
        $this->assertSame('windows_update', strtolower((string) ($rules[0]['type'] ?? '')));
        $this->assertSame($ruleConfig, $rules[0]['config'] ?? []);

        $this->assertDatabaseHas('job_runs', [
            'job_id' => $groupJob->id,
            'device_id' => $existingDevice->id,
            'status' => 'pending',
        ]);

        $this->post(route('admin.groups.members.add', $group->id), [
            'device_id' => $newDevice->id,
        ])->assertRedirect();

        $deviceJob = DmsJob::query()
            ->where('job_type', 'apply_policy')
            ->where('target_type', 'device')
            ->where('target_id', $newDevice->id)
            ->where('payload->policy_version_id', $version->id)
            ->latest('created_at')
            ->first();
        $this->assertNotNull($deviceJob, 'Expected backfill apply_policy job for newly added group member.');

        $devicePayload = is_array($deviceJob->payload) ? $deviceJob->payload : [];
        $deviceRules = is_array($devicePayload['rules'] ?? null) ? $devicePayload['rules'] : [];
        $this->assertCount(1, $deviceRules);
        $this->assertSame('windows_update', strtolower((string) ($deviceRules[0]['type'] ?? '')));
        $this->assertSame($ruleConfig, $deviceRules[0]['config'] ?? []);
    }

    public function test_windows_update_policy_queues_cleanup_when_removed_from_group(): void
    {
        $user = User::query()->create([
            'name' => 'Tester',
            'email' => 'tester-windows-update-cleanup@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $this->actingAs($this->grantSuperAdmin($user));

        [$device, $group] = $this->createDeviceAndGroupFixture('WSUS-CLEANUP', 'Windows Update Cleanup Group');
        $version = $this->createPolicyVersionWithSingleRule(
            $user,
            'Windows Update WSUS Cleanup',
            'windows-update-wsus-cleanup-test',
            'windows_update',
            [
                'active_hours_start' => 7,
                'active_hours_end' => 18,
                'force_install_window' => '23:00-05:00',
                'update_source' => 'wsus',
                'wsus_server' => 'http://wsus:8530',
                'wsus_status_server' => 'http://wsus:8530',
                'target_group' => 'Accounting-Laptops',
                'enable_target_group' => true,
                'block_internet_updates' => true,
            ]
        );

        $this->post(route('admin.groups.policies.add', $group->id), [
            'policy_version_id' => $version->id,
            'queue_now' => 0,
        ])->assertRedirect();

        $groupAssignmentId = (string) DB::table('policy_assignments')
            ->where('target_type', 'group')
            ->where('target_id', $group->id)
            ->where('policy_version_id', $version->id)
            ->value('id');
        $this->assertNotSame('', $groupAssignmentId);

        $this->delete(route('admin.groups.policies.remove', [$group->id, $groupAssignmentId]))
            ->assertRedirect();

        $this->assertLatestCleanupRulesForDevice($device->id, function (array $rules): void {
            $cleanupRule = collect($rules)->first(function ($rule) {
                return strtolower((string) ($rule['type'] ?? '')) === 'windows_update';
            });

            $this->assertNotNull($cleanupRule, 'Expected windows_update cleanup rule after group removal.');
            $config = is_array($cleanupRule['config'] ?? null) ? $cleanupRule['config'] : [];
            $this->assertSame(8, $config['active_hours_start'] ?? null);
            $this->assertSame(17, $config['active_hours_end'] ?? null);
            // 0.11.1: no forced "updates from Microsoft"; the WSUS policy values the rule wrote are deleted instead.
            $this->assertArrayNotHasKey('update_source', $config);
            $this->assertArrayNotHasKey('wsus_server', $config);
            $deleted = collect($rules)
                ->filter(fn ($rule) => ($rule['type'] ?? '') === 'registry' && ($rule['config']['ensure'] ?? '') === 'absent')
                ->map(fn ($rule) => $rule['config']['name'])
                ->values()
                ->all();
            $this->assertSame(['WUServer', 'WUStatusServer', 'UseWUServer', 'TargetGroupEnabled', 'TargetGroup', 'DoNotConnectToWindowsUpdateInternetLocations'], $deleted);
        });
    }

    public function test_installed_device_ids_excludes_device_after_successful_uninstall(): void
    {
        $user = User::query()->create([
            'name' => 'Tester',
            'email' => 'tester-installed-state@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $this->actingAs($this->grantSuperAdmin($user));

        $device = Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'TEST-DEVICE-04',
            'os_name' => 'Windows',
            'os_version' => '10.0.19045',
            'agent_version' => '2.0.2',
            'status' => 'online',
        ]);

        $package = PackageModel::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Lifecycle App',
            'slug' => 'lifecycle-app',
            'publisher' => 'Lifecycle Corp',
            'package_type' => 'exe',
            'is_active' => true,
        ]);

        $version = PackageVersion::query()->create([
            'id' => (string) Str::uuid(),
            'package_id' => $package->id,
            'version' => '1.0.0',
            'channel' => 'stable',
            'install_args' => ['silent_args' => '/S'],
            'uninstall_args' => ['command' => '"C:\\Program Files\\Lifecycle App\\uninstall.exe" /S'],
            'detection_rules' => ['type' => 'file', 'value' => 'C:\\Program Files\\Lifecycle App\\app.exe'],
            'is_deprecated' => false,
        ]);

        $installJob = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => 'install_exe',
            'status' => 'success',
            'priority' => 100,
            'payload' => [
                'package_id' => $package->id,
                'package_version_id' => $version->id,
            ],
            'target_type' => 'device',
            'target_id' => $device->id,
            'created_by' => $user->id,
        ]);
        JobRun::query()->create([
            'id' => (string) Str::uuid(),
            'job_id' => $installJob->id,
            'device_id' => $device->id,
            'status' => 'success',
            'attempt_count' => 1,
            'finished_at' => now()->subMinute(),
        ]);

        $controller = app(\App\Services\Packages\PackageUninstallService::class);
        $method = new \ReflectionMethod($controller, 'installedDeviceIdsForPackageVersion');
        $method->setAccessible(true);

        $uninstallJob = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => 'uninstall_exe',
            'status' => 'success',
            'priority' => 100,
            'payload' => [
                'package_id' => $package->id,
                'package_version_id' => $version->id,
                'command' => '"C:\\Program Files\\Lifecycle App\\uninstall.exe" /S',
            ],
            'target_type' => 'device',
            'target_id' => $device->id,
            'created_by' => $user->id,
        ]);
        JobRun::query()->create([
            'id' => (string) Str::uuid(),
            'job_id' => $uninstallJob->id,
            'device_id' => $device->id,
            'status' => 'success',
            'attempt_count' => 1,
            'finished_at' => now(),
        ]);

        $installedAfter = $method->invoke($controller, $version->id);
        $this->assertNotContains($device->id, $installedAfter);
    }

    public function test_custom_uninstall_can_be_inferred_from_package_name_when_command_missing(): void
    {
        $user = User::query()->create([
            'name' => 'Tester',
            'email' => 'tester-infer-uninstall@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $this->actingAs($this->grantSuperAdmin($user));

        $device = Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'TEST-DEVICE-05',
            'os_name' => 'Windows',
            'os_version' => '10.0.19045',
            'agent_version' => '2.0.2',
            'status' => 'online',
        ]);

        $group = DeviceGroup::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'QA Infer Group',
            'description' => 'Infer uninstall command test',
        ]);
        DB::table('device_group_memberships')->insert([
            'device_group_id' => $group->id,
            'device_id' => $device->id,
            'created_at' => now(),
        ]);

        $package = PackageModel::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Infer App',
            'slug' => 'infer-app',
            'publisher' => 'Infer Corp',
            'package_type' => 'custom',
            'is_active' => true,
        ]);
        $version = PackageVersion::query()->create([
            'id' => (string) Str::uuid(),
            'package_id' => $package->id,
            'version' => '1.0.0',
            'channel' => 'stable',
            'install_args' => ['silent_args' => '/S'],
            'uninstall_args' => [],
            'detection_rules' => ['type' => 'file', 'value' => 'C:\\Program Files\\Infer App\\app.exe'],
            'is_deprecated' => false,
        ]);

        $installJob = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => 'install_exe',
            'status' => 'success',
            'priority' => 100,
            'payload' => [
                'package_id' => $package->id,
                'package_version_id' => $version->id,
            ],
            'target_type' => 'group',
            'target_id' => $group->id,
            'created_by' => $user->id,
        ]);
        JobRun::query()->create([
            'id' => (string) Str::uuid(),
            'job_id' => $installJob->id,
            'device_id' => $device->id,
            'status' => 'success',
            'attempt_count' => 1,
            'finished_at' => now(),
        ]);

        $this->delete(route('admin.groups.packages.remove', [$group->id, $installJob->id]))
            ->assertRedirect();

        $uninstallJob = DmsJob::query()
            ->where('target_type', 'device')
            ->where('target_id', $device->id)
            ->where('job_type', 'uninstall_exe')
            ->where('payload->package_version_id', $version->id)
            ->latest('created_at')
            ->first();
        $this->assertNotNull($uninstallJob, 'Expected uninstall_exe job to be queued with inferred command.');
        $payload = is_array($uninstallJob->payload) ? $uninstallJob->payload : [];
        $command = (string) ($payload['command'] ?? '');
        $this->assertNotSame('', $command);
        $this->assertStringContainsStringIgnoringCase('powershell.exe', $command);
        $this->assertStringContainsStringIgnoringCase('Infer App', $command);
    }

    private function createDeviceAndGroupFixture(string $deviceSuffix, string $groupName): array
    {
        $device = Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'TEST-'.$deviceSuffix,
            'os_name' => 'Windows',
            'os_version' => '10.0.19045',
            'agent_version' => '2.0.2',
            'status' => 'online',
        ]);

        $group = DeviceGroup::query()->create([
            'id' => (string) Str::uuid(),
            'name' => $groupName,
            'description' => 'Policy cleanup regression test group',
        ]);

        DB::table('device_group_memberships')->insert([
            'device_group_id' => $group->id,
            'device_id' => $device->id,
            'created_at' => now(),
        ]);

        return [$device, $group];
    }

    private function createPolicyVersionWithSingleRule(User $user, string $policyName, string $slug, string $ruleType, array $ruleConfig): PolicyVersion
    {
        $policy = Policy::query()->create([
            'id' => (string) Str::uuid(),
            'name' => $policyName,
            'slug' => $slug,
            'category' => 'education/lab_lockdown',
            'status' => 'active',
        ]);

        $version = PolicyVersion::query()->create([
            'id' => (string) Str::uuid(),
            'policy_id' => $policy->id,
            'version_number' => 1,
            'status' => 'active',
            'created_by' => $user->id,
            'published_at' => now(),
        ]);

        PolicyRule::query()->create([
            'id' => (string) Str::uuid(),
            'policy_version_id' => $version->id,
            'order_index' => 0,
            'rule_type' => $ruleType,
            'rule_config' => $ruleConfig,
            'enforce' => true,
        ]);

        return $version;
    }

    private function assertLatestCleanupRulesForDevice(string $deviceId, callable $assertion): void
    {
        $cleanupJob = DmsJob::query()
            ->where('job_type', 'apply_policy')
            ->where('target_type', 'device')
            ->where('target_id', $deviceId)
            ->where('payload->cleanup', true)
            ->latest('created_at')
            ->first();

        $this->assertNotNull($cleanupJob, 'Expected cleanup apply_policy job.');
        $payload = is_array($cleanupJob->payload) ? $cleanupJob->payload : [];
        $rules = is_array($payload['rules'] ?? null) ? $payload['rules'] : [];
        $this->assertNotEmpty($rules, 'Expected cleanup job to contain rules.');

        $assertion($rules);
    }
}
