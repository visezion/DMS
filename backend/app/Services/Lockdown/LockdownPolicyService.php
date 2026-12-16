<?php

namespace App\Services\Lockdown;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Lockdown\LockdownApproval;
use App\Models\Lockdown\LockdownKillSwitchEvent;
use App\Models\Lockdown\LockdownRevision;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Everything the Lockdown pages change: create a lockdown policy from a preset, allow an app, ask for and decide enforce,
 * kill switch, remove, report. Every method takes the actor type; only a human acts (see LockdownActor), and the audit-to-
 * enforce gate lives here, not in the controllers.
 */
class LockdownPolicyService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly AppControlRuleValidator $validator,
        private readonly DeviceControlRuleValidator $deviceValidator,
        private readonly EnforceReadiness $readiness,
    ) {
    }

    // ------------------------------------------------------------------------------------------------
    // Reading
    // ------------------------------------------------------------------------------------------------

    /**
     * The active version and the app_control rule of a policy (null when the policy has no app_control rule).
     *
     * @return array{version:PolicyVersion,rule:PolicyRule,config:array<string,mixed>}|null
     */
    public function current(Policy|string $policy): ?array
    {
        $policyId = $policy instanceof Policy ? $policy->id : $policy;
        $version = PolicyVersion::query()->where('policy_id', $policyId)->where('status', 'active')->orderByDesc('version_number')->first();
        if ($version === null) {
            return null;
        }
        $rule = PolicyRule::query()->where('policy_version_id', $version->id)->where('rule_type', 'app_control')->orderBy('order_index')->first();
        if ($rule === null) {
            return null;
        }

        return ['version' => $version, 'rule' => $rule, 'config' => is_array($rule->rule_config) ? $rule->rule_config : []];
    }

    /**
     * @return Collection<int,Policy>
     */
    public function appControlPolicies(): Collection
    {
        return Policy::query()->orderBy('name')->get()->filter(fn (Policy $p) => $this->current($p) !== null)->values();
    }

    /**
     * @return Collection<int,Policy>
     */
    public function deviceControlPolicies(): Collection
    {
        $ids = PolicyRule::query()->where('rule_type', 'device_control')->pluck('policy_version_id');
        $policyIds = PolicyVersion::query()->whereIn('id', $ids)->where('status', 'active')->pluck('policy_id')->unique();

        return Policy::query()->whereIn('id', $policyIds)->orderBy('name')->get();
    }

    /**
     * The app_control policy that governs a device (direct or through a group), if any.
     */
    public function policyForDevice(string $deviceId): ?Policy
    {
        $groupIds = DB::table('device_group_memberships')->where('device_id', $deviceId)->pluck('device_group_id')->all();
        $versionIds = DB::table('policy_assignments')->where(function ($q) use ($deviceId, $groupIds) {
            $q->where(fn ($d) => $d->where('target_type', 'device')->where('target_id', $deviceId));
            if ($groupIds !== []) {
                $q->orWhere(fn ($g) => $g->where('target_type', 'group')->whereIn('target_id', $groupIds));
            }
        })->pluck('policy_version_id');
        $policyIds = PolicyVersion::query()->whereIn('id', $versionIds)->where('status', 'active')->pluck('policy_id')->unique();

        foreach (Policy::query()->whereIn('id', $policyIds)->get() as $policy) {
            if ($this->current($policy) !== null) {
                return $policy;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------------------------------------
    // Create from a preset
    // ------------------------------------------------------------------------------------------------

    /**
     * Creates a policy from a catalog preset and assigns it. The enforce preset is refused: enforce is only ever reached
     * through an audited policy and a confirmed enforce step.
     */
    public function createFromPreset(string $presetKey, string $targetType, string $targetId, User $actor, string $actorType): Policy
    {
        $this->assertHuman($actorType, 'create_policy');
        $preset = LockdownCatalog::find($presetKey);
        if ($preset === null) {
            throw new LockdownException('unknown_preset', 'That preset does not exist.');
        }
        if (! empty($preset['requires_approval'])) {
            throw new LockdownException('enforce_needs_approval', 'Enforce is never created directly. Start with the audit policy, review the apps, then enforce it with your password.');
        }
        if (! in_array($targetType, ['device', 'group'], true) || ! Str::isUuid($targetId)) {
            throw new LockdownException('invalid_target', 'Choose a PC or a group.');
        }
        $exists = $targetType === 'device' ? Device::query()->whereKey($targetId)->exists() : DB::table('device_groups')->where('id', $targetId)->exists();
        if (! $exists) {
            throw new LockdownException('invalid_target', 'That PC or group was not found.');
        }

        $type = (string) $preset['rule_type'];
        $config = $preset['rule_json'];
        $error = $type === 'app_control' ? $this->validator->firstError($config) : $this->deviceValidator->firstError($config);
        if ($error !== null) {
            throw new LockdownException('invalid_config', $error);
        }

        if ($type === 'app_control') {
            $targetDevices = $targetType === 'device' ? [$targetId] : DB::table('device_group_memberships')->where('device_group_id', $targetId)->pluck('device_id')->all();
            foreach ($this->appControlPolicies() as $existing) {
                $overlap = EnforceReadiness::devicesOfPolicy($existing->id)->pluck('id')->intersect($targetDevices);
                if ($overlap->isNotEmpty()) {
                    throw new LockdownException('already_assigned', 'Some of these PCs already have the application control policy "'.$existing->name.'". A PC can have only one. Change that policy instead.');
                }
            }
        }

        $targetName = $targetType === 'device'
            ? (string) Device::query()->whereKey($targetId)->value('hostname')
            : (string) DB::table('device_groups')->where('id', $targetId)->value('name');

        $policy = DB::transaction(function () use ($preset, $type, $config, $targetType, $targetId, $actor, $actorType, $targetName): Policy {
            $policy = Policy::query()->create([
                'id' => (string) Str::uuid(),
                // The preset part of the name is written in the language of the admin who creates it (the page, the flash and the
                // config history then read the same); the target is the admin's own name and stays as it is.
                'name' => mb_substr(app(\App\Support\UiTextLocalizer::class)->translatePlain((string) $preset['name'], app()->getLocale())['text'].' - '.$targetName, 0, 190),
                'slug' => $preset['slug'].'-'.Str::lower(Str::random(6)),
                'category' => $preset['category'],
                'status' => 'active',
            ]);
            $version = PolicyVersion::query()->create([
                'id' => (string) Str::uuid(),
                'policy_id' => $policy->id,
                'version_number' => 1,
                'status' => 'active',
                'created_by' => $actor->id,
                'published_at' => now(),
            ]);
            PolicyRule::query()->create([
                'id' => (string) Str::uuid(),
                'policy_version_id' => $version->id,
                'order_index' => 0,
                'rule_type' => $type,
                'rule_config' => $config,
                'enforce' => true,
            ]);
            DB::table('policy_assignments')->insert([
                'id' => (string) Str::uuid(),
                'policy_version_id' => $version->id,
                'target_type' => $targetType,
                'target_id' => $targetId,
                'rollout_strategy' => 'immediate',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($type === 'app_control') {
                $this->recordRevision($policy, $version, $config, 'create', 'Created from preset "'.$preset['label'].'"', $actor, $actorType, null);
            }
            $this->audit->log('lockdown.policy.create', 'policy', $policy->id, null, ['preset' => $preset['key'], 'target_type' => $targetType, 'target_id' => $targetId], $actor->id);

            return $policy;
        });

        $this->queueApply($policy->id, $actor);

        return $policy;
    }

    // ------------------------------------------------------------------------------------------------
    // Allow an app (supplemental allow rule)
    // ------------------------------------------------------------------------------------------------

    /**
     * Adds a supplemental allow rule. In audit mode it is published at once (nothing is blocked); while the policy
     * enforces, it needs an approval record: with $decideNow (the acting admin confirmed their password) it is decided in their name and published at once.
     *
     * @param  array{kind:string,sha256?:?string,path?:?string,name?:?string}  $app  kind is "hash" or "path"
     * @return array{status:string,approval:?LockdownApproval,version:?PolicyVersion,already:bool}
     */
    public function allowApp(Policy $policy, array $app, User $actor, string $actorType, bool $decideNow = false): array
    {
        $this->assertHuman($actorType, 'allow_app');
        $current = $this->current($policy) ?? throw new LockdownException('no_policy', 'This policy has no application control rule.');
        $config = $current['config'];
        unset($config['approval']);

        $kind = (string) ($app['kind'] ?? '');
        $name = mb_substr(trim((string) ($app['name'] ?? '')) ?: 'approved file', 0, 120);
        if ($kind === 'hash') {
            $sha = strtoupper(trim((string) ($app['sha256'] ?? '')));
            if (preg_match('/^[0-9A-F]{64}$/', $sha) !== 1) {
                throw new LockdownException('no_hash', 'This file has no usable fingerprint (Authenticode SHA-256) in the report, so it cannot be allowed by hash. Allow its folder instead.');
            }
            foreach ((array) ($config['allow_hashes'] ?? []) as $row) {
                if (is_array($row) && strtoupper((string) ($row['sha256'] ?? '')) === $sha) {
                    return ['status' => 'already_allowed', 'approval' => null, 'version' => null, 'already' => true];
                }
            }
            $config['allow_hashes'] = array_values(array_merge((array) ($config['allow_hashes'] ?? []), [['name' => $name, 'sha256' => $sha]]));
            $note = 'Allow by fingerprint: '.$name;
        } elseif ($kind === 'path') {
            $path = trim((string) ($app['path'] ?? ''));
            $problem = AppControlRuleValidator::pathProblem($path);
            if ($problem !== null) {
                throw new LockdownException('invalid_path', 'That folder cannot be allowed: '.$problem);
            }
            if (in_array(strtolower($path), array_map('strtolower', (array) ($config['allow_paths'] ?? [])), true)) {
                return ['status' => 'already_allowed', 'approval' => null, 'version' => null, 'already' => true];
            }
            $config['allow_paths'] = array_values(array_merge((array) ($config['allow_paths'] ?? []), [$path]));
            $note = 'Allow folder: '.$path;
        } else {
            throw new LockdownException('invalid_app', 'Choose to allow the file by fingerprint or its folder.');
        }

        $config['revision'] = LockdownConfig::revision($config) + 1;
        $error = $this->validator->validate($config, false);
        if (! $error['valid']) {
            throw new LockdownException('invalid_config', $error['errors'][0]['message']);
        }

        if (LockdownConfig::mode($config) === 'enforce') {
            $approval = $this->createApproval($policy, $current['version'], $config, 'supplemental_change', $note, null, $actor, $actorType);
            if ($decideNow) {
                return ['status' => 'applied', 'approval' => $this->decide($approval, $actor, $actorType, true), 'version' => null, 'already' => false];
            }

            return ['status' => 'approval_requested', 'approval' => $approval, 'version' => null, 'already' => false];
        }

        $version = $this->publish($policy, $config, 'allow_app', $note, $actor, $actorType, null);

        return ['status' => 'applied', 'approval' => null, 'version' => $version, 'already' => false];
    }

    /**
     * Config rollback (docs/strategy/BACKUP_AND_DR.md): puts an earlier configuration back as a NEW revision. A configuration that enforces
     * needs the enforce permission and an approval record (decided at once in the acting admin's name when $decideNow is true); an audit-mode configuration applies at once.
     *
     * @param  array<string,mixed>  $config
     * @return array{status:string,approval:?LockdownApproval,version:?PolicyVersion}
     */
    public function restoreConfig(Policy $policy, array $config, User $actor, string $actorType, string $note, bool $decideNow = false): array
    {
        $this->assertHuman($actorType, 'restore_config');
        $current = $this->current($policy) ?? throw new LockdownException('no_policy', 'This policy has no application control rule.');
        unset($config['approval']);
        $config['revision'] = max(LockdownConfig::revision($current['config']), LockdownConfig::revision($config)) + 1;
        $error = $this->validator->validate($config, false);
        if (! $error['valid']) {
            throw new LockdownException('invalid_config', $error['errors'][0]['message']);
        }
        if (LockdownConfig::mode($config) === 'enforce') {
            $approval = $this->createApproval($policy, $current['version'], $config, 'supplemental_change', $note, null, $actor, $actorType);
            if ($decideNow) {
                return ['status' => 'applied', 'approval' => $this->decide($approval, $actor, $actorType, true), 'version' => null];
            }

            return ['status' => 'approval_requested', 'approval' => $approval, 'version' => null];
        }

        return ['status' => 'applied', 'approval' => null, 'version' => $this->publish($policy, $config, 'config_rollback', $note, $actor, $actorType, null)];
    }

    // ------------------------------------------------------------------------------------------------
    // Enforce: request, decide
    // ------------------------------------------------------------------------------------------------

    /**
     * Switches a policy to enforce (the caller has confirmed the admin's password; with $decideNow the approval is decided at once). Refused unless every device the policy reaches passed the audit gate.
     */
    public function requestEnforce(Policy $policy, User $actor, string $actorType, ?string $reason = null, bool $decideNow = false): LockdownApproval
    {
        $this->assertHuman($actorType, 'enforce');
        $current = $this->current($policy) ?? throw new LockdownException('no_policy', 'This policy has no application control rule.');
        $config = $current['config'];
        unset($config['approval']);

        if (LockdownConfig::mode($config) === 'enforce') {
            throw new LockdownException('already_enforcing', 'This policy already enforces.');
        }
        $pending = LockdownApproval::query()->where('policy_id', $policy->id)->where('status', 'pending')->where('expires_at', '>', now())->first();
        if ($pending !== null) {
            throw new LockdownException('already_pending', 'There is already an enforce request waiting for approval ('.$pending->display_id.').');
        }

        $gate = $this->readiness->forPolicy($policy->id, $config);
        $this->assertGate($gate);

        $config['mode'] = 'enforce';
        $valid = $this->validator->validate($config, false);
        if (! $valid['valid']) {
            throw new LockdownException('invalid_config', $valid['errors'][0]['message']);
        }

        $approval = $this->createApproval($policy, $current['version'], $config, 'enforce', 'Switch to enforce', $gate, $actor, $actorType, $reason);

        return $decideNow ? $this->decide($approval, $actor, $actorType, true) : $approval;
    }

    /**
     * The administrator approves or rejects (the requester may decide too; the controller asks for the password). Approving publishes the new version (the approval object is built here, by the server).
     */
    public function decide(LockdownApproval $approval, User $decider, string $actorType, bool $approve): LockdownApproval
    {
        $this->assertHuman($actorType, 'decide');
        if (! $decider->hasPermission('app_control.enforce')) {
            throw new LockdownException('forbidden', 'You need the permission to approve application control enforcement.');
        }
        if ($approval->status !== 'pending') {
            throw new LockdownException('already_decided', 'This request was already '.$approval->status.'.');
        }
        if ($approval->expires_at !== null && $approval->expires_at->lt(now())) {
            $approval->update(['status' => 'expired']);
            throw new LockdownException('expired', 'This request expired. Ask again.');
        }

        $policy = Policy::query()->findOrFail($approval->policy_id);

        if (! $approve) {
            $approval->update(['status' => 'rejected', 'approved_by' => $decider->id, 'approved_by_label' => $decider->email, 'approver_type' => 'human', 'decided_at' => now()]);
            $this->audit->log('lockdown.approval.reject', 'lockdown_approval', $approval->id, null, ['display_id' => $approval->display_id, 'policy_id' => $policy->id], $decider->id);

            return $approval->refresh();
        }

        $current = $this->current($policy) ?? throw new LockdownException('no_policy', 'This policy has no application control rule.');
        if ($current['version']->id !== $approval->base_version_id) {
            $approval->update(['status' => 'rejected', 'decided_at' => now(), 'reason' => 'The policy changed after the request. Ask again.']);
            throw new LockdownException('stale_request', 'The policy changed after this request was made. Ask again so the approval matches what will be enforced.');
        }

        $config = is_array($approval->proposed_config) ? $approval->proposed_config : [];
        if ($approval->kind === 'enforce') {
            $this->assertGate($this->readiness->forPolicy($policy->id, array_merge($config, ['mode' => 'audit'])));
        }

        $approval->update([
            'status' => 'approved',
            'approved_by' => $decider->id,
            'approved_by_label' => $decider->email,
            'approver_type' => 'human',
            'decided_at' => now(),
        ]);

        $config['approval'] = [
            'approval_id' => $approval->display_id,
            'approved_by' => (string) $decider->email,
            'approver_type' => 'human',
            'approved_at_utc' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
        $valid = $this->validator->validate($config);
        if (! $valid['valid']) {
            $approval->update(['status' => 'rejected']);
            throw new LockdownException('invalid_config', $valid['errors'][0]['message']);
        }

        $this->publish($policy, $config, $approval->kind === 'enforce' ? 'enforce' : 'allow_app', $approval->reason ?: null, $decider, 'human', $approval);
        $this->audit->log('lockdown.approval.approve', 'lockdown_approval', $approval->id, null, ['display_id' => $approval->display_id, 'kind' => $approval->kind, 'policy_id' => $policy->id], $decider->id);

        return $approval->refresh();
    }

    // ------------------------------------------------------------------------------------------------
    // Safe direction: kill switch, back to audit, remove, report
    // ------------------------------------------------------------------------------------------------

    /**
     * Kill switch for one PC: one job, no approval. AI and automation may not use it unless the install allows it.
     */
    public function killSwitch(Device $device, User $actor, string $actorType, ?string $reason = null): LockdownKillSwitchEvent
    {
        if (! LockdownActor::isHuman($actorType) && ! (bool) config('lockdown.ai_may_use_kill_switch', false)) {
            throw new LockdownException('ai_not_allowed', 'Only a person may use the kill switch on this install.');
        }
        $reason = mb_substr(trim((string) $reason) ?: 'Reverted to audit from the dashboard', 0, 300);
        $job = $this->queueDeviceJob($device, 'app_control_revert_to_audit', ['reason' => $reason], $actor, (int) config('lockdown.kill_switch_ttl_minutes', 15), 200);
        $event = LockdownKillSwitchEvent::query()->create([
            'tenant_id' => $device->tenant_id ?? null,
            'device_id' => $device->id,
            'policy_id' => $this->policyForDevice($device->id)?->id,
            'job_id' => $job->id,
            'action' => 'revert_to_audit',
            'reason' => $reason,
            'triggered_by' => $actor->id,
            'actor_type' => $actorType,
        ]);
        $this->audit->log('lockdown.kill_switch', 'device', $device->id, null, ['reason' => $reason, 'job_id' => $job->id, 'actor_type' => $actorType], $actor->id, $device->id);

        return $event;
    }

    /**
     * Removes the DMS App Control policies from one PC (rollback). Human only, never AI.
     */
    public function removeFromDevice(Device $device, User $actor, string $actorType, ?string $reason = null): LockdownKillSwitchEvent
    {
        $this->assertHuman($actorType, 'remove');
        $reason = mb_substr(trim((string) $reason) ?: 'Removed from the dashboard', 0, 300);
        $job = $this->queueDeviceJob($device, 'app_control_remove', ['reason' => $reason], $actor, (int) config('lockdown.kill_switch_ttl_minutes', 15), 190);
        $event = LockdownKillSwitchEvent::query()->create([
            'tenant_id' => $device->tenant_id ?? null,
            'device_id' => $device->id,
            'policy_id' => $this->policyForDevice($device->id)?->id,
            'job_id' => $job->id,
            'action' => 'remove',
            'reason' => $reason,
            'triggered_by' => $actor->id,
            'actor_type' => $actorType,
        ]);
        $this->audit->log('lockdown.remove', 'device', $device->id, null, ['reason' => $reason, 'job_id' => $job->id], $actor->id, $device->id);

        return $event;
    }

    /**
     * "Remove application control from this PC" should leave it removed: the application control policies assigned to this PC
     * directly lose that assignment (otherwise DMS deployed the policy again at once). A policy that reaches the PC through a
     * group stays (other PCs of the group still need it); the names of those groups are returned so the page can say so.
     *
     * @return array{unassigned: list<string>, groups: list<string>}
     */
    public function unassignFromDevice(Device $device, User $actor): array
    {
        $groupIds = DB::table('device_group_memberships')->where('device_id', $device->id)->pluck('device_group_id')->all();
        $unassigned = [];
        $groups = [];
        foreach (Policy::query()->whereIn('id', PolicyVersion::query()->whereIn('id', DB::table('policy_assignments')->where(function ($q) use ($device, $groupIds) {
            $q->where(fn ($d) => $d->where('target_type', 'device')->where('target_id', $device->id));
            if ($groupIds !== []) {
                $q->orWhere(fn ($g) => $g->where('target_type', 'group')->whereIn('target_id', $groupIds));
            }
        })->pluck('policy_version_id'))->pluck('policy_id')->unique())->orderBy('name')->get() as $policy) {
            if ($this->current($policy) === null) {
                continue; // not an application control policy
            }

            $versionIds = PolicyVersion::query()->where('policy_id', $policy->id)->pluck('id');
            $direct = DB::table('policy_assignments')->whereIn('policy_version_id', $versionIds)->where('target_type', 'device')->where('target_id', $device->id);
            $rows = $direct->get();
            if ($rows->isNotEmpty()) {
                $direct->delete();
                $unassigned[] = (string) $policy->name;
                $this->audit->log('lockdown.unassign', 'policy', $policy->id, ['assignments' => $rows->pluck('id')->all()], ['device_id' => $device->id], $actor->id, $device->id);
            }

            if ($groupIds !== []) {
                $viaGroups = DB::table('policy_assignments')->whereIn('policy_version_id', $versionIds)->where('target_type', 'group')->whereIn('target_id', $groupIds)->pluck('target_id')->all();
                foreach (DB::table('device_groups')->whereIn('id', $viaGroups)->orderBy('name')->pluck('name') as $name) {
                    $groups[] = (string) $name;
                }
            }
        }

        if ($unassigned !== []) {
            // The PC's remaining policies are sent again without the removed one.
            app(\App\Services\Policies\PolicyDispatchService::class)->queuePolicyReconcileForTarget('device', $device->id, $actor->id);
        }

        return ['unassigned' => $unassigned, 'groups' => array_values(array_unique($groups))];
    }

    /**
     * Whole-policy "back to audit": publishes the audit version (no approval, safe direction) and sends the kill switch
     * to every PC the policy reaches so the PCs stop enforcing now.
     */
    public function revertPolicyToAudit(Policy $policy, User $actor, string $actorType, ?string $reason = null): int
    {
        if (! LockdownActor::isHuman($actorType) && ! (bool) config('lockdown.ai_may_use_kill_switch', false)) {
            throw new LockdownException('ai_not_allowed', 'Only a person may use the kill switch on this install.');
        }
        $current = $this->current($policy) ?? throw new LockdownException('no_policy', 'This policy has no application control rule.');
        $config = $current['config'];
        unset($config['approval']);
        $config['mode'] = 'audit';
        $this->publish($policy, $config, 'back_to_audit', mb_substr(trim((string) $reason) ?: 'Back to audit', 0, 300), $actor, $actorType, null);

        $count = 0;
        foreach (EnforceReadiness::devicesOfPolicy($policy->id) as $device) {
            $this->killSwitch($device, $actor, $actorType, $reason);
            $count++;
        }
        LockdownApproval::query()->where('policy_id', $policy->id)->where('status', 'pending')->update(['status' => 'rejected', 'reason' => 'Policy went back to audit']);

        return $count;
    }

    public function requestReport(Device $device, User $actor): DmsJob
    {
        return $this->queueDeviceJob($device, 'app_control_report', ['top' => 25, 'window_hours' => 24], $actor, 30, 100);
    }

    // ------------------------------------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------------------------------------

    private function assertHuman(string $actorType, string $action): void
    {
        if (! LockdownActor::isHuman($actorType)) {
            throw new LockdownException('human_required', 'Only a person can do this ('.$action.'). AI assistants and automation may read reports and propose, but never enforce or change an enforcing policy.');
        }
    }

    /**
     * @param  array{ready:bool,devices:list<array<string,mixed>>,ready_count:int,total:int}  $gate
     */
    private function assertGate(array $gate): void
    {
        if ($gate['total'] === 0) {
            throw new LockdownException('no_devices', 'This policy is not assigned to any PC yet, so there is no audit to judge.', $gate);
        }
        if (! $gate['ready']) {
            $failing = array_values(array_filter($gate['devices'], fn (array $d) => ! $d['ready']));
            $first = $failing[0];
            throw new LockdownException(
                'gate_refused',
                count($failing).' of '.$gate['total'].' PCs are not ready to enforce. Example: '.$first['hostname'].': '.$first['reason'],
                $gate,
            );
        }
    }

    /**
     * @param  array<string,mixed>  $config
     * @param  array<string,mixed>|null  $gate
     */
    private function createApproval(Policy $policy, PolicyVersion $base, array $config, string $kind, string $note, ?array $gate, User $actor, string $actorType, ?string $reason = null): LockdownApproval
    {
        $pending = LockdownApproval::query()->where('policy_id', $policy->id)->where('status', 'pending')->where('expires_at', '>', now())->first();
        if ($pending !== null) {
            throw new LockdownException('already_pending', 'There is already a request waiting for approval ('.$pending->display_id.'). Decide it first.');
        }
        unset($config['approval']);

        $approval = LockdownApproval::query()->create([
            'display_id' => $this->displayId(),
            'policy_id' => $policy->id,
            'base_version_id' => $base->id,
            'kind' => $kind,
            'revision' => LockdownConfig::revision($config),
            'config_sha256' => LockdownConfig::hash($config),
            'proposed_config' => $config,
            'gate_snapshot' => $gate,
            'status' => 'pending',
            'reason' => mb_substr(trim((string) ($reason ?: $note)), 0, 500),
            'requested_by' => $actor->id,
            'requested_by_label' => $actor->email,
            'requested_actor_type' => $actorType,
            'expires_at' => now()->addHours((int) config('lockdown.approval_ttl_hours', 24)),
        ]);
        $this->audit->log('lockdown.approval.request', 'lockdown_approval', $approval->id, null, ['display_id' => $approval->display_id, 'kind' => $kind, 'policy_id' => $policy->id], $actor->id);

        return $approval;
    }

    private function displayId(): string
    {
        do {
            $id = 'A-'.now()->format('Y-md').'-'.str_pad((string) random_int(1, 999), 3, '0', STR_PAD_LEFT);
        } while (LockdownApproval::query()->where('display_id', $id)->exists());

        return $id;
    }

    /**
     * Publishes a new version of the policy: copies the rules, replaces the app_control config, moves the assignments,
     * records the revision and queues the apply job.
     *
     * @param  array<string,mixed>  $config
     */
    private function publish(Policy $policy, array $config, string $kind, ?string $note, User $actor, string $actorType, ?LockdownApproval $approval): PolicyVersion
    {
        $new = DB::transaction(function () use ($policy, $config, $kind, $note, $actor, $actorType, $approval): PolicyVersion {
            $current = $this->current($policy) ?? throw new LockdownException('no_policy', 'This policy has no application control rule.');
            $old = $current['version'];
            $next = (int) PolicyVersion::query()->where('policy_id', $policy->id)->max('version_number') + 1;

            $new = PolicyVersion::query()->create([
                'id' => (string) Str::uuid(),
                'policy_id' => $policy->id,
                'version_number' => $next,
                'status' => 'active',
                'created_by' => $actor->id,
                'published_at' => now(),
            ]);
            foreach (PolicyRule::query()->where('policy_version_id', $old->id)->orderBy('order_index')->get() as $rule) {
                PolicyRule::query()->create([
                    'id' => (string) Str::uuid(),
                    'policy_version_id' => $new->id,
                    'order_index' => $rule->order_index,
                    'rule_type' => $rule->rule_type,
                    'rule_config' => $rule->rule_type === 'app_control' ? $config : $rule->rule_config,
                    'enforce' => $rule->enforce,
                ]);
            }
            DB::table('policy_assignments')->where('policy_version_id', $old->id)->update(['policy_version_id' => $new->id, 'updated_at' => now()]);
            $old->update(['status' => 'superseded']);
            $this->recordRevision($policy, $new, $config, $kind, $note, $actor, $actorType, $approval);
            $this->audit->log('lockdown.policy.publish', 'policy_version', $new->id, ['version_id' => $old->id], ['kind' => $kind, 'mode' => LockdownConfig::mode($config), 'revision' => LockdownConfig::revision($config), 'approval' => $approval?->display_id], $actor->id);

            return $new;
        });

        $this->queueApply($policy->id, $actor);

        return $new;
    }

    /**
     * @param  array<string,mixed>  $config
     */
    private function recordRevision(Policy $policy, PolicyVersion $version, array $config, string $kind, ?string $note, User $actor, string $actorType, ?LockdownApproval $approval): void
    {
        LockdownRevision::query()->create([
            'policy_id' => $policy->id,
            'policy_version_id' => $version->id,
            'revision' => LockdownConfig::revision($config),
            'mode' => LockdownConfig::mode($config),
            'config_sha256' => LockdownConfig::hash($config),
            'config' => array_diff_key($config, ['approval' => true]),
            'change_kind' => $kind,
            'change_note' => $note !== null ? mb_substr($note, 0, 500) : null,
            'created_by' => $actor->id,
            'actor_type' => $actorType,
            'approval_id' => $approval?->id,
        ]);
    }

    /**
     * Sends the active version of the policy to every target it is assigned to (the same payload the policy screens send).
     */
    private function queueApply(string $policyId, User $actor): void
    {
        $version = PolicyVersion::query()->where('policy_id', $policyId)->where('status', 'active')->orderByDesc('version_number')->first();
        if ($version === null) {
            return;
        }
        $rules = PolicyRule::query()->where('policy_version_id', $version->id)->orderBy('order_index')->get()
            ->map(fn (PolicyRule $r) => ['type' => $r->rule_type, 'config' => $r->rule_config, 'enforce' => (bool) $r->enforce])
            ->values()->all();

        foreach (DB::table('policy_assignments')->where('policy_version_id', $version->id)->get(['target_type', 'target_id']) as $assignment) {
            $job = DmsJob::query()->create([
                'id' => (string) Str::uuid(),
                'job_type' => 'apply_policy',
                'status' => 'queued',
                'priority' => 100,
                'payload' => ['policy_version_id' => $version->id, 'rules' => $rules],
                'target_type' => $assignment->target_type,
                'target_id' => $assignment->target_id,
                'created_by' => $actor->id,
            ]);
            $deviceIds = $assignment->target_type === 'device'
                ? [$assignment->target_id]
                : DB::table('device_group_memberships')->where('device_group_id', $assignment->target_id)->pluck('device_id')->all();
            foreach ($deviceIds as $deviceId) {
                JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $deviceId, 'status' => 'pending']);
            }
        }
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    private function queueDeviceJob(Device $device, string $jobType, array $payload, User $actor, int $ttlMinutes, int $priority): DmsJob
    {
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => $jobType,
            'status' => 'queued',
            'priority' => $priority,
            'payload' => $payload,
            'target_type' => 'device',
            'target_id' => $device->id,
            'expires_at' => now()->addMinutes(max(1, $ttlMinutes)),
            'created_by' => $actor->id,
        ]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

        return $job;
    }
}
