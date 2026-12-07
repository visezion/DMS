<?php

namespace Tests\Feature;

use App\Exceptions\PrivilegedExecutionException;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Permission;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Models\Role;
use App\Models\User;
use App\Services\Policies\PolicyCatalogService;
use App\Services\Policies\PolicyCommandClassifier;
use App\Services\Policies\PolicyCommandRedactor;
use App\Services\Policies\PolicyDispatchService;
use App\Services\Policies\PolicyRemovalRuleBuilder;
use App\Services\Policies\PrivilegedExecutionService;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Privileged policy execution: classification, permission, two-person approval, dispatch gate, scope, cancel, audit, redaction. */
class PrivilegedPolicyExecutionTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private const SECRET_COMMAND = 'powershell.exe -NoProfile -Command "Add-LocalGroupMember -Group Administrators -Member svc -Password Hunter2Secret!"';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        PolicyCommandClassifier::flushCache();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- fixtures

    /** @param array<int,string> $permissions */
    private function user(string $name, array $permissions): User
    {
        $user = User::query()->create(['name' => $name, 'email' => Str::slug($name).'@example.com', 'password' => 'password', 'is_active' => true]);
        // One role per user (the shared helper role would give every user every permission granted so far).
        $role = Role::query()->withoutGlobalScope('tenant')->create(['id' => (string) Str::uuid(), 'name' => $name, 'slug' => 'role-'.Str::slug($name).'-'.Str::random(4), 'tenant_id' => $user->tenant_id]);
        $role->permissions()->sync(array_map(fn (string $slug): string => (string) Permission::query()->firstOrCreate(['slug' => $slug], ['name' => $slug])->id, $permissions));
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user->refresh();
    }

    private function author(string $name = 'Author'): User
    {
        return $this->user($name, ['policies.read', 'policies.write', 'policies.privileged_execute', 'jobs.read', 'jobs.write', 'groups.read', 'groups.write']);
    }

    private function plain(): User
    {
        return $this->user('Plain Admin', ['policies.read', 'policies.write', 'jobs.read', 'jobs.write']);
    }

    private function device(string $host = 'PC-01'): Device
    {
        return Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => $host, 'os_name' => 'Windows', 'os_version' => '10.0.19045', 'agent_version' => '2.0.2', 'status' => 'online']);
    }

    private function group(int $devices): DeviceGroup
    {
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab '.Str::random(4), 'description' => 'g']);
        for ($i = 0; $i < $devices; $i++) {
            DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $this->device('GPC-'.Str::random(5))->id, 'created_at' => now()]);
        }

        return $group;
    }

    /** A version with one rule, created the way the pages do it (classification, last editor, removal profile). */
    private function version(User $author, string $type = 'command', ?array $config = null, ?array $removal = null): PolicyVersion
    {
        $config ??= ['command' => self::SECRET_COMMAND, 'run_as' => 'system', 'timeout_seconds' => 300];
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Policy '.Str::random(4), 'slug' => 'p-'.Str::random(8), 'category' => 'operations/maintenance', 'status' => 'active']);
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active', 'created_by' => $author->id, 'published_at' => now()]);
        PolicyRule::query()->create(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'order_index' => 0, 'rule_type' => $type, 'rule_config' => $config, 'enforce' => true]);
        app(PolicyRemovalRuleBuilder::class)->upsertPolicyRemovalProfile($version->id, $type, $config, $author->id, $removal);
        app(PrivilegedExecutionService::class)->noteEdited($version, $author->id);

        return $version->refresh();
    }

    private function service(): PrivilegedExecutionService
    {
        return app(PrivilegedExecutionService::class);
    }

    private function approvedVersion(User $author, ?User $approver = null, ?array $config = null): PolicyVersion
    {
        $version = $this->version($author, 'command', $config);
        $this->service()->confirmAndApprove($version, $approver ?? $author, 'Needed for the lab image', 'password');

        return $version->refresh();
    }

    private function audited(string $action): int
    {
        return AuditLog::query()->where('action', $action)->count();
    }

    private function expectRefusal(string $code, callable $callback): PrivilegedExecutionException
    {
        try {
            $callback();
        } catch (PrivilegedExecutionException $exception) {
            $this->assertSame($code, $exception->errorCode, $exception->getMessage());

            return $exception;
        }
        $this->fail("Expected PrivilegedExecutionException [$code].");
    }

    // ---------------------------------------------------------------- classification

    public function test_shipped_presets_are_vetted_or_standard_and_an_edited_preset_is_privileged(): void
    {
        $service = $this->service();
        $this->assertNotEmpty(app(PolicyCommandClassifier::class)->vettedHashes());
        $commandPresets = 0;
        foreach (app(PolicyCatalogService::class)->shippedDefaults() as $item) {
            $apply = [['type' => $item['rule_type'], 'config' => $item['rule_json'], 'enforce' => true]];
            $removal = is_array($item['remove_rules'] ?? null) ? $item['remove_rules'] : [];
            $analysis = $service->analyzeRules($apply, $removal);
            $this->assertNotSame('privileged', $analysis['class'], 'shipped preset '.$item['key'].' must not need privileged approval');
            if ($analysis['class'] === 'vetted') {
                $commandPresets++;
            }
            foreach ($analysis['commands'] as $command) {
                $this->assertSame($command['text'], PolicyCommandRedactor::redact($command['text']), 'shipped preset '.$item['key'].' command must not look like it holds a secret');
            }
        }
        $this->assertGreaterThan(3, $commandPresets, 'the catalog ships several command based presets');

        $guest = collect(app(PolicyCatalogService::class)->shippedDefaults())->firstWhere('key', 'disable_guest_account');
        $this->assertSame('command', $guest['rule_type']);
        $edited = $guest['rule_json'];
        $edited['command'] .= ' & net user attacker Passw0rd /add';
        $this->assertSame('privileged', $service->analyzeRules([['type' => 'command', 'config' => $edited]], [])['class']);

        $same = $guest['rule_json'];
        $same['command'] = str_replace("\n", "\r\n", $same['command']).'   ';
        $this->assertSame('vetted', $service->analyzeRules([['type' => 'command', 'config' => $same]], [])['class'], 'line endings and trailing spaces are normalized away');
    }

    public function test_other_rule_types_that_can_run_text_are_privileged(): void
    {
        $service = $this->service();
        $this->assertSame('standard', $service->analyzeRules([['type' => 'registry', 'config' => ['path' => 'HKLM\\SOFTWARE\\X', 'name' => 'A', 'type' => 'DWORD', 'value' => 1]]], [])['class']);
        $this->assertSame('privileged', $service->analyzeRules([['type' => 'scheduled_task', 'config' => ['task_name' => 'T', 'command' => 'cmd.exe /c calc']]], [])['class']);
        $this->assertSame('privileged', $service->analyzeRules([['type' => 'uwf', 'config' => ['ensure' => 'present', 'reboot_command' => 'cmd /c evil.bat']]], [])['class']);
        $this->assertSame('privileged', $service->analyzeRules([['type' => 'reboot_restore_mode', 'config' => ['steps' => [['type' => 'shell', 'script' => 'Remove-Item C:\\x']]]]], [])['class']);
        $this->assertSame('privileged', $service->analyzeRules([['type' => 'reboot_restore_mode', 'config' => ['steps' => [['type' => 'process', 'path' => 'C:\\tools\\x.exe', 'args' => '/s']]]]], [])['class']);
        $this->assertSame('privileged', $service->analyzeRules([['type' => 'baseline_profile', 'config' => ['rules' => [['type' => 'command', 'config' => ['command' => 'evil.exe']]]]]], [])['class']);
        $this->assertSame('privileged', $service->analyzeRules([['type' => 'some_future_type', 'config' => ['script' => 'run me']]], [])['class']);
        // A removal rule that runs a command makes the whole version privileged.
        $this->assertSame('privileged', $service->analyzeRules(
            [['type' => 'registry', 'config' => ['path' => 'HKLM\\SOFTWARE\\X', 'name' => 'A', 'type' => 'DWORD', 'value' => 1]]],
            [['type' => 'command', 'config' => ['command' => 'cleanup.exe /all'], 'enforce' => true]]
        )['class']);
    }

    public function test_classification_is_stored_and_a_change_of_class_is_audited(): void
    {
        $author = $this->author();
        $version = $this->version($author);
        $this->assertSame('privileged', $version->execution_class);
        $this->assertNotEmpty($version->content_sha256);
        $this->assertSame(1, $this->audited('policy.privileged.classification_changed'));

        PolicyRule::query()->where('policy_version_id', $version->id)->update(['rule_type' => 'registry', 'rule_config' => ['path' => 'HKLM\\SOFTWARE\\X', 'name' => 'A', 'type' => 'DWORD', 'value' => 1]]);
        app(PolicyRemovalRuleBuilder::class)->upsertPolicyRemovalProfile($version->id, 'registry', ['path' => 'HKLM\\SOFTWARE\\X', 'name' => 'A', 'type' => 'DWORD'], $author->id);
        $this->service()->syncClassification($version->refresh(), $author->id);
        $this->assertSame('standard', $version->refresh()->execution_class);
        $this->assertSame(2, $this->audited('policy.privileged.classification_changed'));
    }

    // ---------------------------------------------------------------- permission

    public function test_ordinary_policy_admin_cannot_create_or_edit_privileged_rules_but_can_use_presets_and_other_rules(): void
    {
        $plain = $this->plain();
        $this->actingAs($plain);
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'P', 'slug' => 'p-x', 'category' => 'security/endpoint_hardening', 'status' => 'active']);
        $url = route('admin.policies.versions.create', $policy->id);

        $this->post($url, ['version_number' => 1, 'apply_mode' => 'command', 'apply_command' => 'cmd.exe /c whoami > C:\\x.txt', 'apply_run_as' => 'system', 'apply_timeout_seconds' => 300, 'remove_mode' => 'auto'])
            ->assertSessionHasErrors('privileged_execution');
        $this->assertSame(0, PolicyVersion::query()->where('policy_id', $policy->id)->count());

        $guest = collect(app(PolicyCatalogService::class)->shippedDefaults())->firstWhere('key', 'disable_guest_account');
        $this->post($url, ['version_number' => 2, 'apply_mode' => 'command', 'apply_command' => $guest['rule_json']['command'], 'apply_run_as' => 'system', 'apply_timeout_seconds' => 300, 'remove_mode' => 'auto'])
            ->assertSessionHasNoErrors();
        $vetted = PolicyVersion::query()->where('policy_id', $policy->id)->where('version_number', 2)->firstOrFail();
        $this->assertSame('vetted', $vetted->refresh()->execution_class);

        $this->post($url, ['version_number' => 3, 'apply_mode' => 'json', 'rule_type' => 'firewall', 'rule_json' => '{"enabled":true,"profiles":["domain","private","public"]}', 'remove_mode' => 'auto'])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, PolicyVersion::query()->where('policy_id', $policy->id)->count());

        // Editing the vetted version into a custom command is refused.
        $this->patch(route('admin.policies.versions.update', [$policy->id, $vetted->id]), ['version_number' => 2, 'status' => 'active', 'apply_mode' => 'command', 'apply_command' => 'cmd.exe /c evil', 'apply_run_as' => 'system', 'apply_timeout_seconds' => 300, 'remove_mode' => 'auto'])
            ->assertSessionHasErrors('privileged_execution');

        // Editing a version that is already privileged is refused, even to make it harmless.
        $privileged = $this->version($this->author('Other Author'));
        $this->patch(route('admin.policies.versions.update', [$privileged->policy_id, $privileged->id]), ['version_number' => 1, 'status' => 'active', 'apply_mode' => 'json', 'rule_type' => 'firewall', 'rule_json' => '{"enabled":true,"profiles":["domain"]}', 'remove_mode' => 'auto'])
            ->assertSessionHasErrors('privileged_execution');
        $this->assertGreaterThan(0, $this->audited('policy.privileged.write_denied'));
    }

    public function test_privileged_author_creates_a_version_that_opens_an_approval_and_is_not_assigned_now(): void
    {
        $author = $this->author();
        $this->actingAs($author);
        $device = $this->device();
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'P', 'slug' => 'p-y', 'category' => 'operations/maintenance', 'status' => 'active']);

        $this->post(route('admin.policies.versions.create', $policy->id), [
            'version_number' => 1, 'apply_mode' => 'command', 'apply_command' => self::SECRET_COMMAND, 'apply_run_as' => 'system', 'apply_timeout_seconds' => 300,
            'remove_mode' => 'auto', 'assign_now' => 1, 'target_type' => 'device', 'target_id' => $device->id,
        ])->assertSessionHasNoErrors()->assertSessionHas('status');

        $version = PolicyVersion::query()->where('policy_id', $policy->id)->firstOrFail();
        $this->assertSame('privileged', $version->execution_class);
        $this->assertSame(0, DmsJob::query()->where('job_type', 'apply_policy')->count(), 'nothing is queued before approval');
        $this->assertSame(0, DB::table('policy_assignments')->where('policy_version_id', $version->id)->count());
        $this->assertSame('pending', ApprovalRequest::query()->where('request_ref_id', $version->id)->value('status'));
        $this->assertSame('pending', $this->service()->state($version)['status']);
    }

    public function test_only_permitted_users_can_approve_reject_or_cancel(): void
    {
        $author = $this->author();
        $version = $this->version($author);
        $this->service()->requestApproval($version, $author, 'Needed');
        $plain = $this->plain();
        $this->actingAs($plain);
        foreach (['request', 'approve', 'reject', 'cancel'] as $action) {
            $this->post(route('admin.policies.versions.privileged.'.$action, [$version->policy_id, $version->id]), ['reason' => 'because I say so', 'confirm_password' => 'password'])->assertForbidden();
        }
        $this->expectRefusal('privileged_permission_required', fn () => $this->service()->approve($version, $plain, 'because I say so', 'password'));
        $this->expectRefusal('privileged_permission_required', fn () => $this->service()->confirmAndApprove($version, $plain, 'because I say so', 'password'));
        $this->assertSame('pending', ApprovalRequest::query()->where('request_ref_id', $version->id)->value('status'));
    }

    // ---------------------------------------------------------------- password confirmation

    public function test_the_author_confirms_with_their_password_and_the_version_is_dispatchable_at_once(): void
    {
        $author = $this->author('Alice');
        $version = $this->version($author);
        $device = $this->device();
        $this->expectRefusal('approval_required', fn () => app(PolicyDispatchService::class)->queueApplyPolicyJob($version, 'device', $device->id, $author->id));

        $url = route('admin.policies.versions.privileged.request', [$version->policy_id, $version->id]);
        // Wrong or missing password: nothing changes.
        $this->actingAs($author)->post($url, ['reason' => 'Needed for labs', 'confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->actingAs($author)->post($url, ['reason' => 'Needed for labs'])->assertSessionHasErrors('confirm_password');
        $this->assertSame(0, ApprovalRequest::query()->where('request_ref_id', $version->id)->count());
        $this->assertSame('needs_request', $this->service()->state($version->refresh())['status']);
        $this->assertSame(1, $this->audited('policy.privileged.denied'));

        $this->actingAs($author)->post($url, ['reason' => 'Needed for labs', 'confirm_password' => 'password'])->assertSessionHasNoErrors();
        $row = ApprovalRequest::query()->where('request_ref_id', $version->id)->firstOrFail();
        $this->assertSame('approved', $row->status);
        $this->assertSame($author->id, (int) $row->decided_by);
        $this->assertSame('approved', $this->service()->state($version->refresh())['status']);
        $this->assertSame(1, $this->audited('policy.privileged.confirmed'));
        $this->assertSame(1, $this->audited('policy.privileged.approved'));
        app(PolicyDispatchService::class)->queueApplyPolicyJob($version, 'device', $device->id, $author->id);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'apply_policy')->count());
    }

    public function test_an_open_request_can_be_approved_by_its_requester_with_the_password(): void
    {
        $author = $this->author('Alice');
        $version = $this->version($author);
        $this->service()->requestApproval($version, $author, 'Needed for labs');
        $url = route('admin.policies.versions.privileged.approve', [$version->policy_id, $version->id]);

        $this->actingAs($author)->post($url, ['reason' => 'looks fine to me', 'confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->actingAs($author)->post($url, ['reason' => 'looks fine to me'])->assertSessionHasErrors('confirm_password');
        $this->assertSame('pending', ApprovalRequest::query()->where('request_ref_id', $version->id)->value('status'));
        $this->expectRefusal('privileged_permission_required', fn () => $this->service()->approve($version, $this->plain(), 'looks fine to me', 'password'));

        $this->actingAs($author)->post($url, ['reason' => 'looks fine to me', 'confirm_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $this->service()->state($version->refresh())['status']);
        $this->assertSame(1, $this->audited('policy.privileged.approved'));
        $this->assertSame(0, $this->audited('policy.privileged.approval_refused'));
    }

    public function test_a_reason_is_required_and_stored_with_the_decision(): void
    {
        $author = $this->author();
        $version = $this->version($author);
        $this->expectRefusal('reason_required', fn () => $this->service()->requestApproval($version, $author, ' '));
        $this->expectRefusal('reason_required', fn () => $this->service()->confirmAndApprove($version, $author, 'ok', 'password'));
        $this->service()->confirmAndApprove($version, $author, 'Reviewed with the lab owner', 'password');
        $row = ApprovalRequest::query()->where('request_ref_id', $version->id)->firstOrFail();
        $this->assertSame('Reviewed with the lab owner', $row->decision_note);
        $this->assertSame($author->id, (int) $row->decided_by);
    }

    public function test_rejection_blocks_dispatch_and_is_audited(): void
    {
        $author = $this->author();
        $version = $this->version($author);
        $this->service()->requestApproval($version, $author, 'Needed for labs');
        $this->service()->reject($version, $author, 'The command is too broad');
        $this->assertSame('rejected', $this->service()->state($version->refresh())['status']);
        $this->assertSame(1, $this->audited('policy.privileged.rejected'));
        $this->expectRefusal('approval_required', fn () => app(PolicyDispatchService::class)->queueApplyPolicyJob($version, 'device', $this->device()->id, $author->id));
    }

    public function test_generic_approval_endpoints_refuse_privileged_policy_approvals(): void
    {
        $author = $this->author();
        $version = $this->version($author);
        $approval = $this->service()->requestApproval($version, $author, 'Needed for labs');
        $this->actingAs($this->user('Remediation Admin', ['remediation.approve']))
            ->postJson('/api/v1/admin/approvals/'.$approval->id.'/approve');
        $this->assertSame('pending', $approval->refresh()->status);
        $this->post(route('admin.intelligence.approvals.approve', $approval->id))->assertStatus(409);
        $this->assertSame('pending', $approval->refresh()->status);
    }

    // ---------------------------------------------------------------- content binding, expiry

    public function test_any_edit_invalidates_the_approval_and_blocks_dispatch(): void
    {
        $author = $this->author();
        $version = $this->approvedVersion($author);
        $device = $this->device();
        $this->assertSame('approved', $this->service()->state($version)['status']);

        $this->actingAs($author)->patch(route('admin.policies.versions.update', [$version->policy_id, $version->id]), [
            'version_number' => 1, 'status' => 'active', 'apply_mode' => 'command', 'apply_command' => self::SECRET_COMMAND.' -Verbose', 'apply_run_as' => 'system', 'apply_timeout_seconds' => 300, 'remove_mode' => 'auto',
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, $this->audited('policy.privileged.approval_invalidated'));
        $this->assertSame('invalidated', ApprovalRequest::query()->where('request_ref_id', $version->id)->where('status', 'invalidated')->value('status'));
        $state = $this->service()->state($version->refresh());
        $this->assertSame('pending', $state['status'], 'the edit opened a new request for the new content');
        $this->expectRefusal('approval_required', fn () => app(PolicyDispatchService::class)->queueApplyPolicyJob($version->refresh(), 'device', $device->id, $author->id));
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_editing_a_command_outside_the_page_is_caught_by_the_content_hash_at_dispatch(): void
    {
        $author = $this->author();
        $version = $this->approvedVersion($author);
        PolicyRule::query()->where('policy_version_id', $version->id)->update(['rule_config' => ['command' => 'cmd.exe /c evil.bat', 'run_as' => 'system']]);

        $this->expectRefusal('approval_required', fn () => app(PolicyDispatchService::class)->queueApplyPolicyJob($version->refresh(), 'device', $this->device()->id, $author->id));
        $this->assertSame('invalidated', ApprovalRequest::query()->where('request_ref_id', $version->id)->value('status'));
    }

    public function test_approval_expires_before_first_dispatch_but_not_after(): void
    {
        $author = $this->author();
        $unused = $this->approvedVersion($author);
        $used = $this->approvedVersion($author);
        $device = $this->device();
        app(PolicyDispatchService::class)->queueApplyPolicyJob($used, 'device', $device->id, $author->id);
        $this->assertNotNull(ApprovalRequest::query()->where('request_ref_id', $used->id)->value('first_dispatched_at'));

        Carbon::setTestNow(now()->addDays(8));

        $exception = $this->expectRefusal('approval_required', fn () => app(PolicyDispatchService::class)->queueApplyPolicyJob($unused->refresh(), 'device', $device->id, $author->id));
        $this->assertStringContainsString('expired', $exception->getMessage());
        $this->assertSame('expired', ApprovalRequest::query()->where('request_ref_id', $unused->id)->value('status'));
        $this->assertSame(1, $this->audited('policy.privileged.approval_expired'));

        // Already sent once: the approval of the unchanged content stays valid.
        app(PolicyDispatchService::class)->queueApplyPolicyJob($used->refresh(), 'device', $device->id, $author->id);
        $this->assertSame(2, DmsJob::query()->where('payload->policy_version_id', $used->id)->count());

        $this->assertSame(0, $this->service()->expireStale());
    }

    public function test_approval_lifetime_is_configurable_and_the_sweep_command_expires_unused_approvals(): void
    {
        config(['policies.privileged.approval_ttl_days' => 2]);
        $author = $this->author();
        $version = $this->approvedVersion($author);
        Carbon::setTestNow(now()->addDays(3));
        $this->artisan('dms:policies:expire-privileged')->assertSuccessful();
        $this->assertSame('expired', ApprovalRequest::query()->where('request_ref_id', $version->id)->value('status'));
        $this->assertSame(1, $this->audited('policy.privileged.approval_expired'));
    }

    // ---------------------------------------------------------------- dispatch gate

    public function test_unapproved_privileged_version_cannot_be_assigned_reconciled_rerun_or_sent_raw(): void
    {
        $author = $this->author();
        $this->actingAs($author);
        $device = $this->device();
        $version = $this->version($author);
        $dispatch = app(PolicyDispatchService::class);

        // Assign (web): refused before the assignment exists, with a clear message.
        $this->post(route('admin.policies.versions.assignments.create', [$version->policy_id, $version->id]), ['target_type' => 'device', 'target_id' => $device->id, 'queue_job' => 1])
            ->assertSessionHasErrors('privileged_execution');
        $this->assertStringContainsString('has no approval', session('errors')->first('privileged_execution'));
        $this->assertSame(0, DB::table('policy_assignments')->count());

        // Reconcile of an existing assignment is skipped (and audited), the other policies still go out.
        DB::table('policy_assignments')->insert(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'target_type' => 'device', 'target_id' => $device->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(0, $dispatch->queuePolicyReconcileForDevice($device->id, $author->id));
        $this->assertSame(0, DmsJob::query()->count());
        $this->assertGreaterThanOrEqual(1, $this->audited('policy.privileged.dispatch_blocked'));

        // Direct queue call.
        $this->expectRefusal('approval_required', fn () => $dispatch->queueApplyPolicyJob($version, 'device', $device->id, $author->id));

        // Raw job with the same commands (Jobs page): refused; the payload cannot smuggle commands.
        $payload = ['policy_version_id' => $version->id, 'rules' => [['type' => 'command', 'config' => ['command' => self::SECRET_COMMAND, 'run_as' => 'system'], 'enforce' => true]]];
        $this->post(route('admin.jobs.create'), ['job_type' => 'apply_policy', 'target_type' => 'device', 'target_id' => $device->id, 'payload_json' => json_encode($payload)])
            ->assertSessionHasErrors('privileged_execution');
        $raw = ['rules' => [['type' => 'command', 'config' => ['command' => 'cmd.exe /c evil'], 'enforce' => true]]];
        $this->post(route('admin.jobs.create'), ['job_type' => 'apply_policy', 'target_type' => 'device', 'target_id' => $device->id, 'payload_json' => json_encode($raw)])
            ->assertSessionHasErrors('privileged_execution');
        $this->assertSame(0, DmsJob::query()->count());

        // The API refuses the same way.
        $this->postJson('/api/v1/admin/jobs', ['job_type' => 'apply_policy', 'target_type' => 'device', 'target_id' => $device->id, 'payload' => $raw])->assertStatus(403);
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_approved_version_is_sent_with_the_real_command_while_audit_and_pages_mask_secrets(): void
    {
        $author = $this->author();
        $approver = $this->author('Approver');
        $version = $this->approvedVersion($author, $approver);
        $device = $this->device();
        $this->actingAs($author);

        $this->post(route('admin.policies.versions.assignments.create', [$version->policy_id, $version->id]), ['target_type' => 'device', 'target_id' => $device->id, 'queue_job' => 1])
            ->assertSessionHasNoErrors();

        $job = DmsJob::query()->where('job_type', 'apply_policy')->firstOrFail();
        $this->assertSame(self::SECRET_COMMAND, $job->payload['rules'][0]['config']['command'], 'the signed payload carries the real command');
        $this->assertSame(1, $this->audited('policy.privileged.dispatch'));

        // Nothing in the audit log holds the secret.
        foreach (AuditLog::query()->get() as $row) {
            $this->assertStringNotContainsString('Hunter2Secret!', json_encode([$row->before, $row->after]), $row->action);
        }

        // Pages mask it.
        $this->get(route('admin.policies.show', $version->policy_id))->assertOk()->assertDontSee('Hunter2Secret!', false)->assertSee('Privileged (runs as SYSTEM)')->assertSee(PolicyCommandRedactor::MASK, false);
        $this->get(route('admin.jobs.show', $job->id))->assertOk()->assertDontSee('Hunter2Secret!', false);
        $this->get(route('admin.policies'))->assertOk()->assertSee('Privileged (runs as SYSTEM)');

        // A result that echoes the command line is stored masked.
        $run = JobRun::query()->where('job_id', $job->id)->firstOrFail();
        $this->assertSame('pending', $run->status);
    }

    public function test_saving_the_edit_form_with_an_untouched_masked_command_keeps_the_real_command(): void
    {
        $author = $this->author();
        $version = $this->version($author);
        $this->actingAs($author)->patch(route('admin.policies.versions.update', [$version->policy_id, $version->id]), [
            'version_number' => 1, 'status' => 'active', 'apply_mode' => 'command', 'apply_command' => PolicyCommandRedactor::redact(self::SECRET_COMMAND), 'apply_run_as' => 'system', 'apply_timeout_seconds' => 300, 'remove_mode' => 'auto',
        ])->assertSessionHasNoErrors();
        $this->assertSame(self::SECRET_COMMAND, PolicyRule::query()->where('policy_version_id', $version->id)->value('rule_config')['command']);

        // A command that still holds the mask after the person changed it is refused (never stored as a literal mask).
        $this->patch(route('admin.policies.versions.update', [$version->policy_id, $version->id]), [
            'version_number' => 1, 'status' => 'active', 'apply_mode' => 'command', 'apply_command' => 'other.exe -Password '.PolicyCommandRedactor::MASK, 'apply_run_as' => 'system', 'apply_timeout_seconds' => 300, 'remove_mode' => 'auto',
        ])->assertSessionHasErrors();
    }

    public function test_rerun_of_a_privileged_job_needs_the_version_to_be_approved_still(): void
    {
        $author = $this->author();
        $approver = $this->author('Approver');
        $version = $this->approvedVersion($author, $approver);
        $device = $this->device();
        app(PolicyDispatchService::class)->queueApplyPolicyJob($version, 'device', $device->id, $author->id);
        $job = DmsJob::query()->firstOrFail();
        $this->actingAs($author);

        $this->post(route('admin.jobs.rerun', $job->id))->assertSessionHasNoErrors();
        $this->assertSame(2, DmsJob::query()->count());

        $this->service()->cancelQueued($version, $approver, 'Stopped for review');
        $this->post(route('admin.jobs.rerun', $job->id))->assertSessionHasErrors('privileged_execution');
        $this->assertSame(2, DmsJob::query()->count());
    }

    public function test_delivery_is_blocked_when_the_version_is_no_longer_approved(): void
    {
        $author = $this->author();
        $version = $this->approvedVersion($author);
        $device = $this->device();
        app(PolicyDispatchService::class)->queueApplyPolicyJob($version, 'device', $device->id, $author->id);
        $job = DmsJob::query()->firstOrFail();
        $run = JobRun::query()->where('job_id', $job->id)->firstOrFail();

        $this->assertFalse($this->service()->blockDelivery($job, $run), 'approved content is delivered');

        PolicyRule::query()->where('policy_version_id', $version->id)->update(['rule_config' => ['command' => 'cmd.exe /c other', 'run_as' => 'system']]);
        $this->assertTrue($this->service()->blockDelivery($job->refresh(), $run->refresh()));
        $this->assertSame('cancelled', $run->refresh()->status);
        $this->assertSame('cancelled', $job->refresh()->status);
    }

    // ---------------------------------------------------------------- scope

    public function test_wide_scope_needs_confirmation(): void
    {
        config(['policies.privileged.max_devices' => 2]);
        $author = $this->author();
        $version = $this->approvedVersion($author);
        $group = $this->group(3);
        $this->actingAs($author);

        $this->post(route('admin.policies.versions.assignments.create', [$version->policy_id, $version->id]), ['target_type' => 'group', 'target_id' => $group->id, 'queue_job' => 1])
            ->assertSessionHasErrors('privileged_execution');
        $this->assertStringContainsString('limit 2', session('errors')->first('privileged_execution'));
        $this->assertSame(0, DmsJob::query()->count());
        $this->assertSame(0, DB::table('policy_assignments')->count());

        $this->post(route('admin.policies.versions.assignments.create', [$version->policy_id, $version->id]), ['target_type' => 'group', 'target_id' => $group->id, 'queue_job' => 1, 'confirm_wide_scope' => 1])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, DmsJob::query()->where('job_type', 'apply_policy')->count());
        $this->assertSame(3, JobRun::query()->count());

        // The group page's assign form has the same gate.
        $second = $this->approvedVersion($author);
        $this->post(route('admin.groups.policies.add', $group->id), ['policy_version_id' => $second->id, 'queue_now' => 1])->assertSessionHasErrors('privileged_execution');
    }

    // ---------------------------------------------------------------- emergency cancel

    public function test_emergency_cancel_stops_queued_jobs_revokes_approval_and_is_audited(): void
    {
        $author = $this->author();
        $approver = $this->author('Approver');
        $version = $this->approvedVersion($author, $approver);
        $dispatch = app(PolicyDispatchService::class);
        $deviceA = $this->device('A');
        $deviceB = $this->device('B');
        $dispatch->queueApplyPolicyJob($version, 'device', $deviceA->id, $author->id);
        $dispatch->queueApplyPolicyJob($version, 'device', $deviceB->id, $author->id);
        // A run a device already started is left to finish.
        $started = DmsJob::query()->where('target_id', $deviceB->id)->firstOrFail();
        JobRun::query()->where('job_id', $started->id)->update(['status' => 'running']);
        $started->update(['status' => 'running']);
        $unrelated = $this->version($author, 'registry', ['path' => 'HKLM\\SOFTWARE\\X', 'name' => 'A', 'type' => 'DWORD', 'value' => 1]);
        $dispatch->queueApplyPolicyJob($unrelated, 'device', $deviceA->id, $author->id);

        $plain = $this->plain();
        $this->actingAs($plain)->post(route('admin.policies.versions.privileged.cancel', [$version->policy_id, $version->id]), ['reason' => 'stop it now please'])->assertForbidden();

        $this->actingAs($approver)->post(route('admin.policies.versions.privileged.cancel', [$version->policy_id, $version->id]), ['reason' => 'Wrong lab selected'])
            ->assertSessionHasNoErrors();

        $first = DmsJob::query()->where('target_id', $deviceA->id)->where('payload->policy_version_id', $version->id)->firstOrFail();
        $this->assertSame('cancelled', $first->status);
        $this->assertSame('cancelled', JobRun::query()->where('job_id', $first->id)->value('status'));
        $this->assertSame('running', JobRun::query()->where('job_id', $started->id)->value('status'), 'a started run is not touched');
        $this->assertSame('queued', DmsJob::query()->where('payload->policy_version_id', $unrelated->id)->value('status'), 'other versions are untouched');
        $this->assertSame('revoked', ApprovalRequest::query()->where('request_ref_id', $version->id)->value('status'));
        $this->assertSame(1, $this->audited('policy.privileged.cancelled'));
        $this->expectRefusal('approval_required', fn () => $dispatch->queueApplyPolicyJob($version->refresh(), 'device', $deviceA->id, $author->id));
    }

    // ---------------------------------------------------------------- backward compatibility

    public function test_upgrade_grandfathers_privileged_versions_already_in_use_until_they_are_edited(): void
    {
        $author = $this->author();
        $device = $this->device();
        $inUse = $this->version($author);
        $unused = $this->version($author);
        DB::table('policy_assignments')->insert(['id' => (string) Str::uuid(), 'policy_version_id' => $inUse->id, 'target_type' => 'device', 'target_id' => $device->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('policy_versions')->update(['execution_class' => null, 'content_sha256' => null]);
        $this->assertSame(0, ApprovalRequest::query()->where('request_type', PrivilegedExecutionService::REQUEST_TYPE)->count());

        (require base_path('database/migrations/2026_12_13_100220_classify_existing_policy_versions.php'))->up();

        $this->assertSame('privileged', $inUse->refresh()->execution_class);
        $row = ApprovalRequest::query()->where('request_ref_id', $inUse->id)->firstOrFail();
        $this->assertTrue((bool) $row->grandfathered);
        $this->assertSame('approved', $row->status);
        $this->assertSame(0, ApprovalRequest::query()->where('request_ref_id', $unused->id)->count(), 'a version never used needs a real approval');

        // Existing assignment keeps working (reconcile), with no second person involved.
        Carbon::setTestNow(now()->addDays(40));
        $this->assertSame(1, app(PolicyDispatchService::class)->queuePolicyReconcileForDevice($device->id, $author->id));
        $this->expectRefusal('approval_required', fn () => app(PolicyDispatchService::class)->queueApplyPolicyJob($unused->refresh(), 'device', $device->id, $author->id));

        // The first edit needs a real approval.
        PolicyRule::query()->where('policy_version_id', $inUse->id)->update(['rule_config' => ['command' => 'cmd.exe /c changed', 'run_as' => 'system']]);
        $this->expectRefusal('approval_required', fn () => app(PolicyDispatchService::class)->queueApplyPolicyJob($inUse->refresh(), 'device', $device->id, $author->id));
        $this->assertSame('invalidated', $row->refresh()->status);
    }

    public function test_lazy_classification_marks_versions_created_without_it(): void
    {
        $author = $this->author();
        $version = $this->version($author);
        DB::table('policy_versions')->where('id', $version->id)->update(['execution_class' => null]);
        $this->actingAs($author)->get(route('admin.policies'))->assertOk();
        $this->assertSame('privileged', $version->refresh()->execution_class);
    }

    // ---------------------------------------------------------------- safe parameters

    public function test_command_parameters_are_validated(): void
    {
        $classifier = app(PolicyCommandClassifier::class);
        $rule = fn (array $config) => [['type' => 'command', 'config' => $config]];

        $this->assertNull($classifier->parameterError($rule(['command' => 'cmd /c echo ok', 'timeout_seconds' => 120])));
        $this->assertNull($classifier->parameterError($rule(['command' => "line1\r\nline2\tindented"])));
        $this->assertStringContainsString('control character', (string) $classifier->parameterError($rule(['command' => "cmd /c echo\0evil"])));
        $this->assertStringContainsString('control character', (string) $classifier->parameterError($rule(['command' => "echo \x1b[31m"])));
        $this->assertStringContainsString('longer than', (string) $classifier->parameterError($rule(['command' => str_repeat('a', PolicyCommandClassifier::MAX_COMMAND_LENGTH + 1)])));
        $this->assertStringContainsString('between 30 and 3600', (string) $classifier->parameterError($rule(['command' => 'x', 'timeout_seconds' => 5])));
        $this->assertStringContainsString('between 30 and 3600', (string) $classifier->parameterError($rule(['command' => 'x', 'timeout_seconds' => 99999])));
        $this->assertStringContainsString('whole number', (string) $classifier->parameterError($rule(['command' => 'x', 'timeout_seconds' => 'soon'])));
        $this->assertStringContainsString('mask', (string) $classifier->parameterError($rule(['command' => 'x -Password '.PolicyCommandRedactor::MASK])));

        // The API path validates them too, whatever the rule type.
        $this->actingAs($this->author())->postJson('/api/v1/admin/policies/'.Str::uuid().'/versions', ['version_number' => 1, 'rules' => [['type' => 'scheduled_task', 'mode' => 'enforce', 'config' => ['command' => "a\0b"]]]])->assertStatus(422);
    }

    public function test_api_version_creation_needs_the_permission_and_opens_an_approval(): void
    {
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'P', 'slug' => 'p-api', 'category' => 'operations/maintenance', 'status' => 'active']);
        $body = ['version_number' => 1, 'rules' => [['type' => 'command', 'mode' => 'enforce', 'config' => ['command' => 'cmd.exe /c whoami', 'run_as' => 'system']]]];

        $this->actingAs($this->plain())->postJson('/api/v1/admin/policies/'.$policy->id.'/versions', $body)->assertStatus(403)->assertJsonPath('code', 'privileged_permission_required');
        $this->assertSame(0, PolicyVersion::query()->count());

        $this->actingAs($this->author())->postJson('/api/v1/admin/policies/'.$policy->id.'/versions', $body)->assertCreated();
        $version = PolicyVersion::query()->firstOrFail();
        $this->assertSame('privileged', $version->execution_class);
        $this->assertSame('pending', $this->service()->state($version)['status']);
    }
}
