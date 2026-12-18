<?php

namespace App\Http\Controllers\Web\Policies;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Services\AuditLogger;
use App\Services\Policies\PolicyCatalogService;
use App\Services\Policies\PolicyDispatchService;
use App\Services\Policies\PolicyRemovalRuleBuilder;
use App\Services\Policies\PolicyCommandRedactor;
use App\Services\Policies\PolicyRuleTypes;
use App\Services\Policies\PolicyRuleValidator;
use App\Services\Policies\PrivilegedExecutionService;
use App\Support\Admin\AuthorizesAdminAccess;
use App\Support\Admin\ReadsControlPlaneSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PolicyController extends Controller
{
    use AuthorizesAdminAccess, ReadsControlPlaneSettings;

    public function policies(): View
    {
        app(PolicyRemovalRuleBuilder::class)->backfillPolicyRemovalProfiles(auth()->id());

        $policies = Policy::query()->latest('updated_at')->paginate(20);
        $policyIds = $policies->pluck('id');
        $policyCatalog = PolicyCommandRedactor::redactDeep(app(PolicyCatalogService::class)->policyCatalog());
        $versions = PolicyVersion::query()
            ->whereIn('policy_id', $policyIds)
            ->orderByDesc('version_number')
            ->orderByDesc('created_at')
            ->get();
        $isSuperAdmin = $this->isSuperAdminUser(auth()->user());
        // Lazy classification: versions created before privileged execution existed (or by another path) are classified when first listed.
        $privileged = app(PrivilegedExecutionService::class);
        $versions->whereNull('execution_class')->each(fn (PolicyVersion $version) => $privileged->syncClassification($version, auth()->id()));
        $privilegedPolicyIds = PolicyVersion::query()->whereIn('policy_id', $policyIds)->where('execution_class', 'privileged')->pluck('policy_id')->unique()->flip()->all();

        // What each listed policy reaches: assignments hang off versions, and the versions above are already tenant-scoped.
        $policyOfVersion = $versions->pluck('policy_id', 'id');
        $assignedByPolicy = [];
        $lastPushByPolicy = [];
        if ($policyOfVersion->isNotEmpty()) {
            DB::table('policy_assignments')
                ->whereIn('policy_version_id', $policyOfVersion->keys())
                ->select('policy_version_id', 'target_type', 'target_id', 'updated_at')
                ->get()
                ->each(function ($row) use ($policyOfVersion, &$assignedByPolicy, &$lastPushByPolicy): void {
                    $type = $row->target_type === 'group' ? 'groups' : 'devices';
                    $pid = $policyOfVersion[$row->policy_version_id];
                    $assignedByPolicy[$pid][$type][$row->target_id] = true;
                    // The newest assignment change is when the policy last went out to PCs (modern view: "Last pushed").
                    if ($row->updated_at !== null && (! isset($lastPushByPolicy[$pid]) || $row->updated_at > $lastPushByPolicy[$pid])) {
                        $lastPushByPolicy[$pid] = $row->updated_at;
                    }
                });
        }
        // The rule type of the newest version of each listed policy (one bounded query for this page; modern view).
        $ruleTypeByPolicy = [];
        $latestVersionOfPolicy = $versions->groupBy('policy_id')->map(fn ($rows) => $rows->first()->id);
        if ($latestVersionOfPolicy->isNotEmpty()) {
            $typeOfVersion = PolicyRule::query()->whereIn('policy_version_id', $latestVersionOfPolicy->values())->orderBy('order_index')->get(['policy_version_id', 'rule_type'])->groupBy('policy_version_id')->map(fn ($rows) => (string) $rows->first()->rule_type);
            foreach ($latestVersionOfPolicy as $pid => $vid) {
                if (isset($typeOfVersion[$vid])) {
                    $ruleTypeByPolicy[$pid] = $typeOfVersion[$vid];
                }
            }
        }
        $assignedByPolicy = array_map(fn (array $t): array => ['groups' => count($t['groups'] ?? []), 'devices' => count($t['devices'] ?? [])], $assignedByPolicy);

        // Totals over every policy of the tenant, not only this page.
        $totals = [
            'all' => $policies->total(),
            'active' => Policy::query()->where('status', 'active')->count(),
            'assigned' => PolicyVersion::query()->whereIn('id', DB::table('policy_assignments')->select('policy_version_id'))->distinct()->count('policy_id'),
            'privileged' => PolicyVersion::query()->where('execution_class', 'privileged')->distinct()->count('policy_id'),
        ];

        return view('admin.policies', [
            'assignedByPolicy' => $assignedByPolicy,
            'lastPushByPolicy' => $lastPushByPolicy,
            'ruleTypeByPolicy' => $ruleTypeByPolicy,
            'totals' => $totals,
            'privilegedPolicyIds' => $privilegedPolicyIds,
            'policies' => $policies,
            'versionsByPolicy' => $versions->groupBy('policy_id'),
            'policyCatalog' => $policyCatalog,
            'rulePresetJson' => collect($policyCatalog)->mapWithKeys(fn ($item) => [$item['rule_type'] => $item['rule_json']])->all(),
            'isSuperAdmin' => $isSuperAdmin,
            'customCatalog' => $this->settingArray('policies.catalog_custom', []),
            'policyCategories' => app(PolicyCatalogService::class)->policyCategories(),
        ]);
    }

    public function policyDetail(string $policyId): View
    {
        app(PolicyRemovalRuleBuilder::class)->backfillPolicyRemovalProfiles(auth()->id());

        $policy = Policy::query()->findOrFail($policyId);
        $policyCatalog = PolicyCommandRedactor::redactDeep(app(PolicyCatalogService::class)->policyCatalog());
        $versions = PolicyVersion::query()
            ->where('policy_id', $policy->id)
            ->orderByDesc('version_number')
            ->orderByDesc('created_at')
            ->get();
        $versionIds = $versions->pluck('id');

        $rules = PolicyRule::query()
            ->whereIn('policy_version_id', $versionIds)
            ->orderBy('order_index')
            ->get();
        $assignments = \DB::table('policy_assignments')
            ->whereIn('policy_version_id', $versionIds)
            ->orderByDesc('updated_at')
            ->get();

        $assignmentDeviceIds = $assignments->where('target_type', 'device')->pluck('target_id')->unique()->values();
        $assignmentGroupIds = $assignments->where('target_type', 'group')->pluck('target_id')->unique()->values();
        $assignmentDeviceNames = Device::query()->whereIn('id', $assignmentDeviceIds)->pluck('hostname', 'id');
        $assignmentGroupNames = DeviceGroup::query()->whereIn('id', $assignmentGroupIds)->pluck('name', 'id');
        $userAssignments = \DB::table('user_policy_assignments')->whereIn('policy_version_id', $versionIds)->orderByDesc('updated_at')->get();
        $userTargetNames = \DB::table('directory_groups')->whereIn('id', $userAssignments->where('target_type', 'directory_group')->pluck('target_id'))->pluck('name', 'id')
            ->union(\DB::table('directory_users')->whereIn('id', $userAssignments->where('target_type', 'directory_user')->pluck('target_id'))->pluck('username', 'id'));
        $removalProfilesByVersion = collect($this->settingArray('policies.removal_profiles', []))
            ->filter(fn ($row) => is_array($row) && isset($row['policy_version_id']))
            ->keyBy(fn ($row) => (string) $row['policy_version_id']);
        $nextVersion = ((int) $versions->max('version_number')) + 1;
        $publishDefault = $this->publishDefault($policy, $versions, $rules, $policyCatalog);
        $privileged = app(PrivilegedExecutionService::class);
        $privileged->expireStale();
        $versions->whereNull('execution_class')->each(fn (PolicyVersion $version) => $privileged->syncClassification($version, auth()->id()));
        $privilegedByVersion = $versions->mapWithKeys(fn (PolicyVersion $version) => [$version->id => $privileged->describe($version)])->all();

        return view('admin.policy-detail', [
            'privilegedByVersion' => $privilegedByVersion,
            'canPrivileged' => $privileged->userMayExecutePrivileged(auth()->user()),
            'privilegedMaxDevices' => $privileged->maxDevices(),
            'privilegedApprovalDays' => $privileged->ttlDays(),
            'policy' => $policy,
            'versions' => $versions,
            'rulesByVersion' => $rules->groupBy('policy_version_id'),
            'assignmentsByVersion' => $assignments->groupBy('policy_version_id'),
            'assignmentDeviceNames' => $assignmentDeviceNames,
            'assignmentGroupNames' => $assignmentGroupNames,
            'userAssignmentsByVersion' => $userAssignments->groupBy('policy_version_id'),
            'userTargetNames' => $userTargetNames,
            'directoryOus' => \App\Models\Identity\DirectoryOu::query()->orderBy('path')->limit(2000)->get(['id', 'path']),
            'directoryGroups' => \DB::table('directory_groups')->orderBy('name')->limit(2000)->get(['id', 'name']),
            'removalProfilesByVersion' => $removalProfilesByVersion,
            'nextVersion' => $nextVersion > 0 ? $nextVersion : 1,
            'publishDefault' => $publishDefault,
            'groups' => DeviceGroup::query()->orderBy('name')->get(['id', 'name']),
            'devices' => Device::query()->orderBy('hostname')->get(['id', 'hostname']),
            'policyCatalog' => $policyCatalog,
            'rulePresetJson' => collect($policyCatalog)->mapWithKeys(fn ($item) => [$item['rule_type'] => $item['rule_json']])->all(),
            'policyCategories' => app(PolicyCatalogService::class)->policyCategories(),
        ]);
    }

    /**
     * What the Publish New Version form starts with. It started with a firewall rule for every policy, so a policy named "Block USB
     * Storage" was published as a firewall rule (TESTPC, 2026-12-11). Now: the policy's latest rule, else the catalog preset of the
     * same slug, else nothing chosen (the admin picks the rule type). A config the page shows redacted is not prefilled.
     *
     * @return array{type:?string,json:?array}
     */
    private function publishDefault(Policy $policy, $versions, $rules, array $policyCatalog): array
    {
        $latest = $versions->sortByDesc('version_number')->first();
        $rule = $latest === null ? null : $rules->where('policy_version_id', $latest->id)->sortBy('order_index')->first();
        if ($rule !== null && in_array((string) $rule->rule_type, PolicyRuleTypes::FORM_TYPES, true)) {
            $config = is_array($rule->rule_config) ? $rule->rule_config : [];

            return [
                'type' => (string) $rule->rule_type,
                'json' => \App\Services\Policies\PolicyCommandRedactor::redactDeep($config) === $config ? $config : null,
            ];
        }
        $preset = collect($policyCatalog)->first(fn ($item) => ($item['slug'] ?? null) === $policy->slug);
        if (is_array($preset) && in_array((string) ($preset['rule_type'] ?? ''), PolicyRuleTypes::FORM_TYPES, true)) {
            return ['type' => (string) $preset['rule_type'], 'json' => is_array($preset['rule_json'] ?? null) ? $preset['rule_json'] : null];
        }

        return ['type' => null, 'json' => null];
    }

    public function createPolicy(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', new \App\Rules\FreeSlug(Policy::class)],
            'category' => ['required', 'string', 'max:100'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'preset' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9_\-]+$/'],
        ]);
        $preset = $data['preset'] ?? null;
        unset($data['preset']);
        $data['priority'] = (int) ($data['priority'] ?? 50);

        $policy = Policy::query()->create([
            'id' => (string) Str::uuid(),
            ...$data,
        ]);

        $auditLogger->log('policy.create.web', 'policy', $policy->id, null, $policy->toArray(), $request->user()?->id);

        // Made from a preset: open the policy with the preset's rule filled in, ready to publish (it used to come back with no rule at all).
        if ($preset !== null && $preset !== '') {
            return redirect()->to(route('admin.policies.show', $policy->id).'?preset='.urlencode($preset).'#publish-version')
                ->with('status', 'Policy created. The rule of the preset is filled in below: choose where it goes, then publish the version.');
        }

        return back()->with('status', 'Policy created.');
    }

    public function updatePolicy(Request $request, string $policyId, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', new \App\Rules\FreeSlug(Policy::class, $policyId)],
            'category' => ['required', 'string', 'max:100'],
            'status' => ['nullable', 'in:draft,active,retired'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $policy = Policy::query()->findOrFail($policyId);
        $before = $policy->toArray();
        $priority = array_key_exists('priority', $data) && $data['priority'] !== null ? (int) $data['priority'] : (int) ($policy->priority ?? 50);
        $priorityChanged = $priority !== (int) ($policy->priority ?? 50);
        $policy->update([
            'name' => $data['name'],
            'slug' => $data['slug'],
            'category' => $data['category'],
            'status' => $data['status'] ?? $policy->status,
            'priority' => $priority,
        ]);

        $auditLogger->log('policy.update.web', 'policy', $policy->id, $before, $policy->toArray(), $request->user()?->id);

        // The PCs only learn the new priority from a new signed copy of the policy: send its active versions again.
        $requeued = $priorityChanged ? $this->requeueActiveAssignments($policy, $request->user()?->id) : 0;

        // "sent to 0 assignment(s)" read as a failure when the policy simply has no assignment yet.
        return back()->with('status', $priorityChanged && $requeued > 0 ? 'Policy updated. The new priority was sent to '.$requeued.' assignment(s).' : 'Policy updated.');
    }

    /** Queues the active versions of the policy again for every assignment (a refused privileged version is skipped). */
    private function requeueActiveAssignments(Policy $policy, ?int $userId): int
    {
        $versionIds = PolicyVersion::query()->where('policy_id', $policy->id)->where('status', 'active')->pluck('id');
        $queued = 0;
        foreach (\DB::table('policy_assignments')->whereIn('policy_version_id', $versionIds)->get() as $assignment) {
            $version = PolicyVersion::query()->find($assignment->policy_version_id);
            try {
                app(PolicyDispatchService::class)->queueApplyPolicyJob($version, (string) $assignment->target_type, (string) $assignment->target_id, $userId, true);
                $queued++;
            } catch (\App\Exceptions\PrivilegedExecutionException) {
                // Not approved: it keeps its earlier copy until it is approved and sent again.
            }
        }

        return $queued;
    }

    public function deletePolicy(Request $request, string $policyId, AuditLogger $auditLogger): RedirectResponse
    {
        $policy = Policy::query()->findOrFail($policyId);
        $versionCount = PolicyVersion::query()->where('policy_id', $policy->id)->count();
        if ($versionCount > 0) {
            return back()->withErrors([
                'policy_delete' => 'Cannot delete a policy that has versions. Delete versions first.',
            ]);
        }

        $before = $policy->toArray();
        $policy->delete();
        $auditLogger->log('policy.delete.web', 'policy', $policy->id, $before, null, $request->user()?->id);

        // Never "back": deleting from the policy's own page went back to that page, which no longer exists (404).
        return redirect()->route('admin.policies')->with('status', 'Policy deleted.');
    }

    public function createPolicyVersion(Request $request, string $policyId, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'version_number' => ['required', 'integer', 'min:1'],
            'apply_mode' => ['nullable', 'in:json,command'],
            'rule_type' => ['nullable', PolicyRuleTypes::validationRule()],
            'rule_json' => ['nullable', 'json'],
            'apply_command' => ['nullable', 'string', 'max:15000'],
            'apply_run_as' => ['nullable', 'in:default,elevated,system'],
            'apply_timeout_seconds' => ['nullable', 'integer', 'min:30', 'max:3600'],
            'apply_uwf_ensure' => ['nullable', 'in:present,absent'],
            'apply_uwf_enable_feature' => ['nullable', 'boolean'],
            'apply_uwf_enable_filter' => ['nullable', 'boolean'],
            'apply_uwf_protect_volume' => ['nullable', 'boolean'],
            'apply_uwf_volume' => ['nullable', 'string', 'max:16'],
            'apply_uwf_reboot_now' => ['nullable', 'boolean'],
            'apply_uwf_reboot_if_pending' => ['nullable', 'boolean'],
            'apply_uwf_max_reboot_attempts' => ['nullable', 'integer', 'min:1', 'max:10'],
            'apply_uwf_reboot_cooldown_minutes' => ['nullable', 'integer', 'min:1', 'max:240'],
            'apply_uwf_reboot_command' => ['nullable', 'string', 'max:500'],
            'apply_uwf_file_exclusions' => ['nullable', 'string', 'max:4000'],
            'apply_uwf_registry_exclusions' => ['nullable', 'string', 'max:4000'],
            'apply_uwf_fail_on_unsupported_edition' => ['nullable', 'boolean'],
            'apply_uwf_overlay_type' => ['nullable', 'in:ram,disk'],
            'apply_uwf_overlay_max_size_mb' => ['nullable', 'integer', 'min:128', 'max:1048576'],
            'apply_uwf_overlay_warning_threshold_mb' => ['nullable', 'integer', 'min:64', 'max:1048576'],
            'apply_uwf_overlay_critical_threshold_mb' => ['nullable', 'integer', 'min:64', 'max:1048576'],
            'remove_mode' => ['nullable', 'in:auto,json,command'],
            'remove_rule_type' => ['nullable', 'in:firewall,remote_desktop,dns,network_adapter,time,registry,bitlocker,local_group,windows_update,scheduled_task,command,baseline_profile,reboot_restore_mode,uwf,workstation_protection,app_control,device_control'],
            'remove_rule_json' => ['nullable', 'json'],
            'remove_command' => ['nullable', 'string', 'max:15000'],
            'target_type' => ['nullable', 'in:device,group'],
            'target_id' => ['nullable', 'uuid'],
            'assign_now' => ['nullable', 'boolean'],
        ], [], [
            'rule_json' => trans('validation.labels.apply_json'),
            'remove_rule_json' => trans('validation.labels.remove_json'),
        ]);

        $policy = Policy::query()->findOrFail($policyId);
        if (PolicyVersion::query()->where('policy_id', $policyId)->where('version_number', (int) $data['version_number'])->exists()) {
            return back()->withErrors([
                'policy_version' => 'Version number already exists for this policy. Use a new version number.',
            ])->withInput();
        }

        $assignNow = (bool) ($data['assign_now'] ?? false);
        if ($assignNow && (empty($data['target_type']) || empty($data['target_id']))) {
            return back()->withErrors([
                'policy_assign' => 'Choose target type and target when "assign now" is enabled.',
            ])->withInput();
        }

        [$ruleType, $ruleConfig, $resolveError] = $this->resolveApplyRuleFromRequestData($data);
        if ($resolveError !== null) {
            return back()->withErrors(['policy_version' => $resolveError])->withInput();
        }

        $ruleValidationError = app(PolicyRuleValidator::class)->validateRuleConfig($ruleType, $ruleConfig);
        if ($ruleValidationError !== null) {
            return back()->withErrors(['policy_version' => $ruleValidationError])->withInput();
        }

        [$removeRules, $removeError] = $this->resolveRemoveRulesFromRequestData($data, $ruleType, $ruleConfig);
        if ($removeError !== null) {
            return back()->withErrors(['policy_version' => $removeError])->withInput();
        }

        // Rules that run commands as SYSTEM need the policies.privileged_execute permission (built-in presets and other rule types do not).
        $privileged = app(PrivilegedExecutionService::class);
        $applyRules = [['type' => $ruleType, 'config' => $ruleConfig, 'enforce' => true]];
        $privileged->assertMayAuthor($request->user(), $applyRules, $removeRules);
        $isPrivileged = $privileged->analyzeRules($applyRules, $removeRules)['class'] === 'privileged';
        // A new privileged version has no approval yet, so it cannot be assigned or sent now: it is saved and approval is requested.
        $assignNow = $assignNow && ! $isPrivileged;

        $policyVersion = PolicyVersion::query()->create([
            'id' => (string) Str::uuid(),
            'policy_id' => $policyId,
            'version_number' => $data['version_number'],
            'status' => 'active',
            'created_by' => $request->user()?->id,
            'published_at' => now(),
        ]);

        PolicyRule::query()->create([
            'id' => (string) Str::uuid(),
            'policy_version_id' => $policyVersion->id,
            'order_index' => 0,
            'rule_type' => $ruleType,
            'rule_config' => $ruleConfig,
            'enforce' => true,
        ]);
        app(PolicyRemovalRuleBuilder::class)->upsertPolicyRemovalProfile($policyVersion->id, $ruleType, $ruleConfig, $request->user()?->id, $removeRules);
        $privileged->noteEdited($policyVersion, $request->user()?->id);
        $approvalOpened = $this->openApprovalIfNeeded($privileged, $policyVersion, $request, 'Opened automatically when the version was saved.');

        if ($assignNow) {
            app(PolicyDispatchService::class)->createPolicyAssignment($policyVersion->id, (string) $data['target_type'], (string) $data['target_id']);
            app(PolicyDispatchService::class)->queueApplyPolicyJob($policyVersion, (string) $data['target_type'], (string) $data['target_id'], $request->user()?->id);
        }

        $auditLogger->log('policy.version.create.web', 'policy_version', $policyVersion->id, null, [
            ...$policyVersion->toArray(),
            'policy_name' => $policy->name,
            'assigned_on_create' => $assignNow,
        ], $request->user()?->id);

        if ($approvalOpened) {
            return back()->with('status', 'Policy version published. It runs commands as SYSTEM: an admin with the privileged execution permission confirms it with their password before it can be assigned or sent to devices.');
        }

        return back()->with('status', $assignNow ? 'Policy version published, assigned, and queued.' : 'Policy version published.');
    }

    public function updatePolicyVersion(Request $request, string $policyId, string $versionId, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'version_number' => ['required', 'integer', 'min:1'],
            'status' => ['required', 'in:draft,active,retired'],
            'apply_mode' => ['nullable', 'in:json,command'],
            'rule_type' => ['nullable', PolicyRuleTypes::validationRule()],
            'rule_json' => ['nullable', 'json'],
            'apply_command' => ['nullable', 'string', 'max:15000'],
            'apply_run_as' => ['nullable', 'in:default,elevated,system'],
            'apply_timeout_seconds' => ['nullable', 'integer', 'min:30', 'max:3600'],
            'apply_uwf_ensure' => ['nullable', 'in:present,absent'],
            'apply_uwf_enable_feature' => ['nullable', 'boolean'],
            'apply_uwf_enable_filter' => ['nullable', 'boolean'],
            'apply_uwf_protect_volume' => ['nullable', 'boolean'],
            'apply_uwf_volume' => ['nullable', 'string', 'max:16'],
            'apply_uwf_reboot_now' => ['nullable', 'boolean'],
            'apply_uwf_reboot_if_pending' => ['nullable', 'boolean'],
            'apply_uwf_max_reboot_attempts' => ['nullable', 'integer', 'min:1', 'max:10'],
            'apply_uwf_reboot_cooldown_minutes' => ['nullable', 'integer', 'min:1', 'max:240'],
            'apply_uwf_reboot_command' => ['nullable', 'string', 'max:500'],
            'apply_uwf_file_exclusions' => ['nullable', 'string', 'max:4000'],
            'apply_uwf_registry_exclusions' => ['nullable', 'string', 'max:4000'],
            'apply_uwf_fail_on_unsupported_edition' => ['nullable', 'boolean'],
            'apply_uwf_overlay_type' => ['nullable', 'in:ram,disk'],
            'apply_uwf_overlay_max_size_mb' => ['nullable', 'integer', 'min:128', 'max:1048576'],
            'apply_uwf_overlay_warning_threshold_mb' => ['nullable', 'integer', 'min:64', 'max:1048576'],
            'apply_uwf_overlay_critical_threshold_mb' => ['nullable', 'integer', 'min:64', 'max:1048576'],
            'remove_mode' => ['nullable', 'in:auto,json,command'],
            'remove_rule_type' => ['nullable', 'in:firewall,remote_desktop,dns,network_adapter,time,registry,bitlocker,local_group,windows_update,scheduled_task,command,baseline_profile,reboot_restore_mode,uwf,workstation_protection,app_control,device_control'],
            'remove_rule_json' => ['nullable', 'json'],
            'remove_command' => ['nullable', 'string', 'max:15000'],
            'enforce' => ['nullable', 'boolean'],
        ], [], [
            'rule_json' => trans('validation.labels.apply_json'),
            'remove_rule_json' => trans('validation.labels.remove_json'),
        ]);

        $policyVersion = PolicyVersion::query()->where('id', $versionId)->where('policy_id', $policyId)->firstOrFail();
        $exists = PolicyVersion::query()
            ->where('policy_id', $policyId)
            ->where('version_number', (int) $data['version_number'])
            ->where('id', '!=', $policyVersion->id)
            ->exists();
        if ($exists) {
            return back()->withErrors([
                'policy_version_update' => 'Another version already uses this version number.',
            ])->withInput();
        }

        $before = $policyVersion->toArray();

        [$ruleType, $ruleConfig, $resolveError] = $this->resolveApplyRuleFromRequestData($data);
        if ($resolveError !== null) {
            return back()->withErrors(['policy_version_update' => $resolveError])->withInput();
        }
        // The page shows commands with secrets masked: an unchanged masked value keeps the stored text.
        $storedRule = PolicyRule::query()->where('policy_version_id', $policyVersion->id)->orderBy('order_index')->first();
        $ruleConfig = PolicyCommandRedactor::restoreMasked($ruleConfig, is_array($storedRule?->rule_config) ? $storedRule->rule_config : []);

        $ruleValidationError = app(PolicyRuleValidator::class)->validateRuleConfig($ruleType, $ruleConfig);
        if ($ruleValidationError !== null) {
            return back()->withErrors(['policy_version_update' => $ruleValidationError])->withInput();
        }
        [$removeRules, $removeError] = $this->resolveRemoveRulesFromRequestData($data, $ruleType, $ruleConfig);
        if ($removeError !== null) {
            return back()->withErrors(['policy_version_update' => $removeError])->withInput();
        }
        $storedRemoval = collect($this->settingArray('policies.removal_profiles', []))->first(fn ($row) => is_array($row) && (string) ($row['policy_version_id'] ?? '') === (string) $policyVersion->id);
        $removeRules = PolicyCommandRedactor::restoreMasked($removeRules, is_array($storedRemoval['rules'] ?? null) ? $storedRemoval['rules'] : []);

        // Editing a privileged version, or making one privileged, needs the policies.privileged_execute permission.
        $privileged = app(PrivilegedExecutionService::class);
        $privileged->assertMayAuthor($request->user(), [['type' => $ruleType, 'config' => $ruleConfig, 'enforce' => (bool) ($data['enforce'] ?? true)]], $removeRules, $policyVersion);

        $policyVersion->update([
            'version_number' => (int) $data['version_number'],
            'status' => $data['status'],
            'published_at' => $data['status'] === 'active' ? ($policyVersion->published_at ?? now()) : $policyVersion->published_at,
        ]);

        $rule = PolicyRule::query()->where('policy_version_id', $policyVersion->id)->orderBy('order_index')->first();
        if (! $rule) {
            $rule = PolicyRule::query()->create([
                'id' => (string) Str::uuid(),
                'policy_version_id' => $policyVersion->id,
                'order_index' => 0,
                'rule_type' => $ruleType,
                'rule_config' => $ruleConfig,
                'enforce' => (bool) ($data['enforce'] ?? true),
            ]);
        } else {
            $rule->update([
                'rule_type' => $ruleType,
                'rule_config' => $ruleConfig,
                'enforce' => (bool) ($data['enforce'] ?? true),
            ]);
        }
        app(PolicyRemovalRuleBuilder::class)->upsertPolicyRemovalProfile($policyVersion->id, $ruleType, $ruleConfig, $request->user()?->id, $removeRules);
        // The edit changes the content hash: an earlier approval no longer applies. Record the editor (an approver can never be that person).
        $privileged->noteEdited($policyVersion, $request->user()?->id);
        $approvalOpened = $this->openApprovalIfNeeded($privileged, $policyVersion, $request, 'Opened automatically when the version was edited.');

        $auditLogger->log('policy.version.update.web', 'policy_version', $policyVersion->id, $before, [
            ...$policyVersion->toArray(),
            'rule_type' => $rule->rule_type,
            'enforce' => (bool) $rule->enforce,
            // Command text never goes to the audit log in clear: it is shown with secrets masked.
            'commands' => $privileged->summaries($privileged->analyze($policyVersion)['commands']),
        ], $request->user()?->id);

        return back()->with('status', $approvalOpened
            ? 'Policy version updated. It runs commands as SYSTEM: confirm the new content with your password before it is sent to devices.'
            : 'Policy version updated.');
    }

    public function deletePolicyVersion(Request $request, string $policyId, string $versionId, AuditLogger $auditLogger): RedirectResponse
    {
        $policyVersion = PolicyVersion::query()->where('id', $versionId)->where('policy_id', $policyId)->firstOrFail();
        $before = $policyVersion->toArray();
        $assignments = \DB::table('policy_assignments')->where('policy_version_id', $policyVersion->id)->get();

        \DB::table('policy_assignments')->where('policy_version_id', $policyVersion->id)->delete();
        PolicyRule::query()->where('policy_version_id', $policyVersion->id)->delete();
        $policyVersion->delete();
        app(PolicyRemovalRuleBuilder::class)->deletePolicyRemovalProfile($policyVersion->id, $request->user()?->id);

        $queued = 0;
        foreach ($assignments as $assignment) {
            $queued += app(PolicyDispatchService::class)->queuePolicyReconcileForTarget((string) $assignment->target_type, (string) $assignment->target_id, $request->user()?->id);
        }

        $auditLogger->log('policy.version.delete.web', 'policy_version', $versionId, $before, [
            'queued_policy_reconcile_jobs' => $queued,
        ], $request->user()?->id);

        return back()->with('status', "Policy version deleted. Queued {$queued} reconcile job(s).");
    }

    public function assignPolicyVersion(Request $request, string $policyId, string $versionId, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'target_type' => ['required', 'in:device,group,ou,directory_group,directory_user'],
            'target_id' => ['required_unless:target_type,directory_user', 'nullable', 'uuid'],
            'target_username' => ['required_if:target_type,directory_user', 'nullable', 'string', 'max:190'],
            'queue_job' => ['nullable', 'boolean'],
            'confirm_wide_scope' => ['nullable', 'boolean'],
        ]);

        $policyVersion = PolicyVersion::query()->where('id', $versionId)->where('policy_id', $policyId)->firstOrFail();
        if (in_array($data['target_type'], \App\Services\Policies\UserPolicyDelivery::TARGET_TYPES, true)) {
            return $this->assignToPeople($request, $policyVersion, $data, $auditLogger);
        }
        if ($data['target_type'] === 'ou') {
            // An OU is a dynamic group DMS keeps for it (OuTargetGroups): same delivery and removal as any group.
            $ou = \App\Models\Identity\DirectoryOu::query()->findOrFail($data['target_id']);
            $data['target_type'] = 'group';
            $data['target_id'] = app(\App\Services\Groups\OuTargetGroups::class)->groupFor($ou, $request->user()?->id)->id;
        }
        $queueJob = $request->boolean('queue_job');
        $confirmed = (bool) ($data['confirm_wide_scope'] ?? false);
        if ($queueJob) {
            // Refused before the assignment exists: a privileged version needs a password-confirmed approval and a confirmed scope.
            app(PrivilegedExecutionService::class)->assertDispatchable($policyVersion, $data['target_type'], $data['target_id'], $request->user()?->id, $confirmed);
        }
        $created = app(PolicyDispatchService::class)->createPolicyAssignment($policyVersion->id, $data['target_type'], $data['target_id']);
        if ($queueJob) {
            app(PolicyDispatchService::class)->queueApplyPolicyJob($policyVersion, $data['target_type'], $data['target_id'], $request->user()?->id, $confirmed);
        }

        $auditLogger->log('policy.assignment.create.web', 'policy_assignment', $policyVersion->id, null, [
            'policy_version_id' => $policyVersion->id,
            'target_type' => $data['target_type'],
            'target_id' => $data['target_id'],
            'created_assignment' => $created,
            'queued_job' => $queueJob,
        ], $request->user()?->id);

        return back()->with('status', $created ? 'Policy version assigned.' : 'Assignment already exists.');
    }

    /** A version for people (a directory group or one person): only per-user registry rules; sent when they sign in. */
    private function assignToPeople(Request $request, PolicyVersion $version, array $data, AuditLogger $auditLogger): RedirectResponse
    {
        $delivery = app(\App\Services\Policies\UserPolicyDelivery::class);
        try {
            $delivery->assertAssignable($version);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['target_type' => $e->getMessage()]);
        }
        if ($data['target_type'] === 'directory_user') {
            $targetId = \DB::table('directory_users')->whereRaw('LOWER(username) = ?', [mb_strtolower(trim((string) $data['target_username']))])->value('id');
            if ($targetId === null) {
                return back()->withErrors(['target_username' => 'No person with that user name in the directory.']);
            }
        } else {
            $targetId = \DB::table('directory_groups')->where('id', $data['target_id'])->value('id');
            if ($targetId === null) {
                return back()->withErrors(['target_id' => 'Directory group not found.']);
            }
        }
        $exists = \DB::table('user_policy_assignments')->where('policy_version_id', $version->id)->where('target_type', $data['target_type'])->where('target_id', $targetId)->exists();
        if (! $exists) {
            \DB::table('user_policy_assignments')->insert([
                'id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'target_type' => $data['target_type'], 'target_id' => $targetId,
                'created_by' => $request->user()?->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $queued = $exists ? 0 : $delivery->syncVersion($version->id);
        $auditLogger->log('policy.user_assignment.create.web', 'policy_version', $version->id, null, [
            'target_type' => $data['target_type'], 'target_id' => $targetId, 'created_assignment' => ! $exists, 'queued_jobs' => $queued,
        ], $request->user()?->id);

        return back()->with('status', $exists ? 'Assignment already exists.' : 'Assigned to people. It reaches them on every managed PC they sign in to; sent now to '.$queued.' PC(s) where they are signed in.');
    }

    public function deleteUserPolicyAssignment(Request $request, string $policyId, string $versionId, string $assignmentId, AuditLogger $auditLogger): RedirectResponse
    {
        $version = PolicyVersion::query()->where('id', $versionId)->where('policy_id', $policyId)->firstOrFail();
        $assignment = \DB::table('user_policy_assignments')->where('id', $assignmentId)->where('policy_version_id', $version->id)->first();
        if (! $assignment) {
            return back()->withErrors(['policy_assignment_delete' => 'Assignment not found.']);
        }
        \DB::table('user_policy_assignments')->where('id', $assignmentId)->delete();
        app(\App\Services\Policies\UserPolicyDelivery::class)->syncVersion($version->id);
        $auditLogger->log('policy.user_assignment.delete.web', 'policy_version', $version->id, (array) $assignment, null, $request->user()?->id);

        return back()->with('status', 'Assignment removed. PCs stop checking the setting for these people; values already written stay in their profiles until a removal rule changes them.');
    }

    public function deletePolicyAssignment(Request $request, string $policyId, string $versionId, string $assignmentId, AuditLogger $auditLogger): RedirectResponse
    {
        $policyVersion = PolicyVersion::query()->where('id', $versionId)->where('policy_id', $policyId)->firstOrFail();
        $assignment = \DB::table('policy_assignments')
            ->where('id', $assignmentId)
            ->where('policy_version_id', $policyVersion->id)
            ->first();
        if (! $assignment) {
            return back()->withErrors(['policy_assignment_delete' => 'Assignment not found.']);
        }

        \DB::table('policy_assignments')->where('id', $assignmentId)->delete();
        $cleanupQueued = 0;
        if ((string) $assignment->target_type === 'device') {
            $cleanupQueued = app(PolicyRemovalRuleBuilder::class)->queuePolicyRemovalProfileForDevice((string) $assignment->target_id, $policyVersion->id, $request->user()?->id);
        } elseif ((string) $assignment->target_type === 'group') {
            $deviceIds = \DB::table('device_group_memberships')
                ->where('device_group_id', (string) $assignment->target_id)
                ->pluck('device_id')
                ->filter()
                ->unique()
                ->values();

            foreach ($deviceIds as $deviceId) {
                $cleanupQueued += app(PolicyRemovalRuleBuilder::class)->queuePolicyRemovalProfileForDevice((string) $deviceId, $policyVersion->id, $request->user()?->id);
            }
        }
        $queued = app(PolicyDispatchService::class)->queuePolicyReconcileForTarget((string) $assignment->target_type, (string) $assignment->target_id, $request->user()?->id);

        $auditLogger->log('policy.assignment.delete.web', 'policy_assignment', $assignmentId, (array) $assignment, [
            'queued_policy_remove_jobs' => $cleanupQueued,
            'queued_policy_reconcile_jobs' => $queued,
        ], $request->user()?->id);

        $status = "Policy assignment removed. Queued {$queued} reconcile job(s).";
        if ($cleanupQueued > 0) {
            $status .= " Queued {$cleanupQueued} remove policy job(s).";
        }

        return back()->with('status', $status);
    }

    /** Opens the second-person approval request for a privileged version that has none waiting or granted. */
    private function openApprovalIfNeeded(PrivilegedExecutionService $privileged, PolicyVersion $version, Request $request, string $reason): bool
    {
        $state = $privileged->state($version);
        if (! $state['privileged'] || in_array($state['status'], [PrivilegedExecutionService::PENDING, PrivilegedExecutionService::APPROVED], true)) {
            return false;
        }
        $privileged->requestApproval($version, $request->user(), $reason);

        return true;
    }

    private function resolveApplyRuleFromRequestData(array $data): array
    {
        $applyMode = strtolower(trim((string) ($data['apply_mode'] ?? 'json')));
        if ($applyMode === 'command') {
            $command = trim((string) ($data['apply_command'] ?? ''));
            if ($command === '') {
                return ['', [], 'Apply command is required when apply mode is command.'];
            }

            $runAs = strtolower(trim((string) ($data['apply_run_as'] ?? 'default')));
            if (! in_array($runAs, ['default', 'elevated', 'system'], true)) {
                $runAs = 'default';
            }

            $timeoutSeconds = isset($data['apply_timeout_seconds']) ? (int) $data['apply_timeout_seconds'] : 300;
            $timeoutSeconds = max(30, min(3600, $timeoutSeconds));

            return ['command', [
                'command' => $command,
                'run_as' => $runAs,
                'timeout_seconds' => $timeoutSeconds,
            ], null];
        }

        $ruleType = strtolower(trim((string) ($data['rule_type'] ?? '')));
        if ($ruleType === '') {
            return ['', [], 'Rule type is required in JSON mode.'];
        }

        if ($ruleType === 'uwf') {
            $uwfRuleConfig = $this->buildUwfRuleConfigFromRequestData($data);
            if ($uwfRuleConfig !== null) {
                return ['uwf', $uwfRuleConfig, null];
            }
        }

        $ruleJson = (string) ($data['rule_json'] ?? '');
        if (trim($ruleJson) === '') {
            return ['', [], 'Rule JSON is required in JSON mode.'];
        }

        try {
            $ruleConfig = json_decode($ruleJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['', [], 'Rule JSON is invalid.'];
        }

        if (! is_array($ruleConfig)) {
            return ['', [], 'Rule JSON must be a JSON object.'];
        }

        return [$ruleType, $ruleConfig, null];
    }

    private function buildUwfRuleConfigFromRequestData(array $data): ?array
    {
        $uwfKeys = [
            'apply_uwf_ensure',
            'apply_uwf_enable_feature',
            'apply_uwf_enable_filter',
            'apply_uwf_protect_volume',
            'apply_uwf_volume',
            'apply_uwf_reboot_now',
            'apply_uwf_reboot_if_pending',
            'apply_uwf_max_reboot_attempts',
            'apply_uwf_reboot_cooldown_minutes',
            'apply_uwf_reboot_command',
            'apply_uwf_file_exclusions',
            'apply_uwf_registry_exclusions',
            'apply_uwf_fail_on_unsupported_edition',
            'apply_uwf_overlay_type',
            'apply_uwf_overlay_max_size_mb',
            'apply_uwf_overlay_warning_threshold_mb',
            'apply_uwf_overlay_critical_threshold_mb',
        ];

        $hasUwfInputs = false;
        foreach ($uwfKeys as $key) {
            if (array_key_exists($key, $data)) {
                $hasUwfInputs = true;
                break;
            }
        }
        if (! $hasUwfInputs) {
            return null;
        }

        $config = [
            'ensure' => strtolower(trim((string) ($data['apply_uwf_ensure'] ?? 'present'))) === 'absent' ? 'absent' : 'present',
            'enable_feature' => (bool) ($data['apply_uwf_enable_feature'] ?? true),
            'enable_filter' => (bool) ($data['apply_uwf_enable_filter'] ?? true),
            'protect_volume' => (bool) ($data['apply_uwf_protect_volume'] ?? true),
            'volume' => trim((string) ($data['apply_uwf_volume'] ?? 'C:')),
            'reboot_now' => (bool) ($data['apply_uwf_reboot_now'] ?? false),
            'reboot_if_pending' => (bool) ($data['apply_uwf_reboot_if_pending'] ?? true),
            'max_reboot_attempts' => isset($data['apply_uwf_max_reboot_attempts']) ? (int) $data['apply_uwf_max_reboot_attempts'] : 2,
            'reboot_cooldown_minutes' => isset($data['apply_uwf_reboot_cooldown_minutes']) ? (int) $data['apply_uwf_reboot_cooldown_minutes'] : 30,
        ];

        if ($config['volume'] === '') {
            $config['volume'] = 'C:';
        }

        $rebootCommand = trim((string) ($data['apply_uwf_reboot_command'] ?? ''));
        if ($rebootCommand !== '') {
            $config['reboot_command'] = $rebootCommand;
        }

        $fileExclusions = $this->parseMultilineListInput((string) ($data['apply_uwf_file_exclusions'] ?? ''));
        if ($fileExclusions !== []) {
            $config['file_exclusions'] = $fileExclusions;
        }

        $registryExclusions = $this->parseMultilineListInput((string) ($data['apply_uwf_registry_exclusions'] ?? ''));
        if ($registryExclusions !== []) {
            $config['registry_exclusions'] = $registryExclusions;
        }

        if ((bool) ($data['apply_uwf_fail_on_unsupported_edition'] ?? false)) {
            $config['fail_on_unsupported_edition'] = true;
        }

        $overlayType = strtolower(trim((string) ($data['apply_uwf_overlay_type'] ?? '')));
        if (in_array($overlayType, ['ram', 'disk'], true)) {
            $config['overlay_type'] = $overlayType;
        }

        if (isset($data['apply_uwf_overlay_max_size_mb']) && (string) $data['apply_uwf_overlay_max_size_mb'] !== '') {
            $config['overlay_max_size_mb'] = max(128, min(1048576, (int) $data['apply_uwf_overlay_max_size_mb']));
        }

        if (isset($data['apply_uwf_overlay_warning_threshold_mb']) && (string) $data['apply_uwf_overlay_warning_threshold_mb'] !== '') {
            $config['overlay_warning_threshold_mb'] = max(64, min(1048576, (int) $data['apply_uwf_overlay_warning_threshold_mb']));
        }

        if (isset($data['apply_uwf_overlay_critical_threshold_mb']) && (string) $data['apply_uwf_overlay_critical_threshold_mb'] !== '') {
            $config['overlay_critical_threshold_mb'] = max(64, min(1048576, (int) $data['apply_uwf_overlay_critical_threshold_mb']));
        }

        return $config;
    }

    private function parseMultilineListInput(string $raw): array
    {
        $parts = preg_split('/[\r\n,;]+/', $raw) ?: [];
        $values = collect($parts)
            ->map(fn ($item) => trim((string) $item))
            ->filter(fn ($item) => $item !== '')
            ->values()
            ->all();

        return array_values(array_unique($values));
    }

    private function resolveRemoveRulesFromRequestData(array $data, string $applyRuleType, array $applyRuleConfig): array
    {
        $removeMode = strtolower(trim((string) ($data['remove_mode'] ?? 'auto')));
        if ($removeMode === 'auto') {
            return [app(PolicyRemovalRuleBuilder::class)->buildRemovalRulesForPolicyRule($applyRuleType, $applyRuleConfig), null];
        }

        if ($removeMode === 'command') {
            $command = trim((string) ($data['remove_command'] ?? ''));
            if ($command === '') {
                return [[], 'Remove command is required when remove mode is command.'];
            }

            return [[
                [
                    'type' => 'command',
                    'config' => ['command' => $command],
                    'enforce' => true,
                ],
            ], null];
        }

        $removeRuleType = strtolower(trim((string) ($data['remove_rule_type'] ?? $applyRuleType)));
        if ($removeRuleType === '') {
            return [[], 'Remove rule type is required in JSON mode.'];
        }

        $removeRuleJson = (string) ($data['remove_rule_json'] ?? '');
        if (trim($removeRuleJson) === '') {
            return [[], 'Remove rule JSON is required in JSON mode.'];
        }

        try {
            $removeRuleConfig = json_decode($removeRuleJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [[], 'Remove rule JSON is invalid.'];
        }

        if (! is_array($removeRuleConfig)) {
            return [[], 'Remove rule JSON must be a JSON object.'];
        }

        $removeValidationError = app(PolicyRuleValidator::class)->validateRuleConfig($removeRuleType, $removeRuleConfig);
        if ($removeValidationError !== null) {
            return [[], 'Remove rule invalid: '.$removeValidationError];
        }

        return [[
            [
                'type' => $removeRuleType,
                'config' => $removeRuleConfig,
                'enforce' => true,
            ],
        ], null];
    }
}
