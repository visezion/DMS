<?php

namespace App\Services\Policies;

use App\Exceptions\PrivilegedExecutionException;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Models\User;
use Illuminate\Support\Str;

class PolicyDispatchService
{
    public function queuePolicyReconcileForTarget(string $targetType, string $targetId, ?int $createdBy): int
    {
        if ($targetType === 'group') {
            $policyVersionIds = \DB::table('policy_assignments')
                ->where('target_type', 'group')
                ->where('target_id', $targetId)
                ->pluck('policy_version_id')
                ->unique()
                ->values();
            $versions = PolicyVersion::query()->whereIn('id', $policyVersionIds)->get();
            $queued = 0;
            foreach ($versions as $version) {
                if ($this->queueReconcileJob($version, 'group', $targetId, $createdBy)) {
                    $queued++;
                }
            }
            return $queued;
        }

        if ($targetType === 'device') {
            return $this->queuePolicyReconcileForDevice($targetId, $createdBy);
        }

        return 0;
    }

    public function queuePolicyReconcileForDevice(string $deviceId, ?int $createdBy): int
    {
        $groupIds = \DB::table('device_group_memberships')
            ->where('device_id', $deviceId)
            ->pluck('device_group_id')
            ->values();

        $policyVersionIds = \DB::table('policy_assignments')
            ->where(function ($query) use ($deviceId, $groupIds) {
                $query->where(function ($q) use ($deviceId) {
                    $q->where('target_type', 'device')->where('target_id', $deviceId);
                });
                if ($groupIds->isNotEmpty()) {
                    $query->orWhere(function ($q) use ($groupIds) {
                        $q->where('target_type', 'group')->whereIn('target_id', $groupIds);
                    });
                }
            })
            ->pluck('policy_version_id')
            ->unique()
            ->values();

        $versions = PolicyVersion::query()->whereIn('id', $policyVersionIds)->get();
        $queued = 0;
        foreach ($versions as $version) {
            if ($this->queueReconcileJob($version, 'device', $deviceId, $createdBy)) {
                $queued++;
            }
        }

        return $queued;
    }

    /**
     * Reconcile (existing assignments): a privileged version that is not approved is skipped and the refusal is audited, so one blocked
     * version never stops the other policies of a device or group. The target was confirmed when the version was assigned.
     */
    private function queueReconcileJob(PolicyVersion $version, string $targetType, string $targetId, ?int $createdBy): bool
    {
        // Removing several policies one after another reconciles the remaining ones each time: a job no device has received yet
        // already carries the same content, so another copy would only repeat it.
        try {
            if ($this->hasUndeliveredApplyJob($version, $targetType, $targetId)) {
                return false;
            }
            $this->queueApplyPolicyJob($version, $targetType, $targetId, $createdBy, true);
        } catch (PrivilegedExecutionException) {
            return false;
        } catch (\DomainException $refused) {
            // A stored rule weakens Point and Print (PointAndPrintGuard): skip only this version, the device's other policies still reconcile.
            report($refused);

            return false;
        }

        return true;
    }

    /**
     * Queues an apply_policy job for a policy version. A version that can run a command as SYSTEM (see PolicyCommandClassifier) is
     * only queued when an admin confirmed its exact content with their password; otherwise PrivilegedExecutionException is thrown and nothing is queued.
     *
     * @param  bool  $scopeConfirmed  a wide target (more devices than policies.privileged.max_devices) was confirmed by the person
     * @param  array<string,mixed>  $extraPayload  only user_scope is taken
     * @return string the job id
     */
    public function queueApplyPolicyJob(PolicyVersion $policyVersion, string $targetType, string $targetId, ?int $createdBy, bool $scopeConfirmed = false, array $extraPayload = []): string
    {
        $privileged = app(PrivilegedExecutionService::class);
        $privileged->assertDispatchable($policyVersion, $targetType, $targetId, $createdBy, $scopeConfirmed);

        $rules = $this->dispatchRules($policyVersion);

        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => 'apply_policy',
            'status' => 'queued',
            'priority' => 100,
            'payload' => [
                'policy_version_id' => $policyVersion->id,
                // Which policy wins when two set the same value on a PC (agent PolicyPrecedence; higher wins).
                'policy_priority' => self::priorityOf($policyVersion),
                'rules' => $rules,
                // user_scope (per-person policies, UserPolicyDelivery): the agent applies the rules only to those people's hives.
                ...array_intersect_key($extraPayload, ['user_scope' => true]),
            ],
            'target_type' => $targetType,
            'target_id' => $targetId,
            'created_by' => $createdBy,
        ]);

        if ($job->target_type === 'device') {
            JobRun::query()->create([
                'id' => (string) Str::uuid(),
                'job_id' => $job->id,
                'device_id' => $job->target_id,
                'status' => 'pending',
            ]);
        } else {
            $deviceIds = $this->groupDeviceIdsInTenant((string) $job->target_id);
            foreach ($deviceIds as $deviceId) {
                JobRun::query()->create([
                    'id' => (string) Str::uuid(),
                    'job_id' => $job->id,
                    'device_id' => $deviceId,
                    'status' => 'pending',
                ]);
            }
        }

        $privileged->recordDispatch($policyVersion, $targetType, $targetId, $createdBy, (string) $job->id);

        return (string) $job->id;
    }

    /**
     * The version's rules exactly as an apply_policy job carries them: scheduled-task commands with their quotes escaped and the
     * reboot-restore options turned into the steps the agent runs. The delivery check (PrivilegedExecutionService) accepts this text
     * as the version's own.
     *
     * @return array<int,array{type:string,config:array<string,mixed>,enforce:bool}>
     */
    public function dispatchRules(PolicyVersion $policyVersion): array
    {
        return PolicyRule::query()
            ->where('policy_version_id', $policyVersion->id)
            ->orderBy('order_index')
            ->get()
            ->map(function (PolicyRule $rule) {
                $this->assertNoPrintingWeakening((string) $rule->rule_type, is_array($rule->rule_config) ? $rule->rule_config : []);

                return $this->normalizePolicyRuleForDispatch($rule);
            })
            ->values()
            ->all();
    }

    /** Defence in depth: rules stored before the Point and Print guard existed, or written around the validators, never reach a PC. */
    private function assertNoPrintingWeakening(string $type, array $config): void
    {
        $type = strtolower($type);
        if ($type === 'registry') {
            $message = \App\Services\Printing\PointAndPrintGuard::violation((string) ($config['path'] ?? ''), (string) ($config['name'] ?? ''), $config['value'] ?? null, (string) ($config['ensure'] ?? 'present'));
            if ($message !== null) {
                throw new \DomainException($message);
            }
        } elseif ($type === 'baseline_profile') {
            foreach (['remediation_rules', 'remove_rules'] as $key) {
                foreach ((array) ($config[$key] ?? []) as $nested) {
                    if (is_array($nested)) {
                        $this->assertNoPrintingWeakening((string) ($nested['type'] ?? ''), is_array($nested['config'] ?? null) ? $nested['config'] : []);
                    }
                }
            }
        }
    }

    /** A queued apply job of this version and content for this target whose runs are all still waiting, covering every device of the target. */
    private function hasUndeliveredApplyJob(PolicyVersion $version, string $targetType, string $targetId): bool
    {
        $rules = null;
        $jobs = DmsJob::query()
            ->where('job_type', 'apply_policy')
            ->where('status', 'queued')
            ->where('target_type', $targetType)
            ->where('target_id', $targetId)
            ->get();
        foreach ($jobs as $job) {
            $payload = is_array($job->payload) ? $job->payload : [];
            if (($payload['policy_version_id'] ?? null) !== $version->id || ! empty($payload['cleanup']) || isset($payload['user_scope'])
                || (int) ($payload['policy_priority'] ?? -1) !== self::priorityOf($version)) {
                continue;
            }
            $rules ??= $this->dispatchRules($version);
            if (($payload['rules'] ?? null) != $rules) {
                continue;
            }
            $runs = JobRun::query()->where('job_id', $job->id)->get(['device_id', 'status']);
            if ($runs->isEmpty() || $runs->contains(fn (JobRun $run) => $run->status !== 'pending')) {
                continue;
            }
            $devices = $targetType === 'group' ? $this->groupDeviceIdsInTenant($targetId) : [$targetId];
            if (array_diff($devices, $runs->pluck('device_id')->all()) === []) {
                return true;
            }
        }

        return false;
    }

    /** The priority of the version's policy (0-1000, default 50). */
    public static function priorityOf(PolicyVersion $version): int
    {
        $priority = \DB::table('policies')->where('id', $version->policy_id)->value('priority');

        return $priority === null ? 50 : max(0, min(1000, (int) $priority));
    }

    private function normalizePolicyRuleForDispatch(PolicyRule $rule): array
    {
        $type = (string) $rule->rule_type;
        $config = is_array($rule->rule_config) ? $rule->rule_config : [];

        if (strtolower($type) === 'reboot_restore_mode') {
            $config = $this->normalizeRebootRestoreModeConfigForDispatch($config);
        }
        if (strtolower($type) === 'scheduled_task') {
            $config = $this->normalizeScheduledTaskConfigForDispatch($config);
        }

        return [
            'type' => $type,
            'config' => $config,
            'enforce' => (bool) $rule->enforce,
        ];
    }

    /**
     * Agent (ProcessRunner.EscapeForSchtasksTaskRun) normalises to exactly one backslash before
     * each embedded quote and is idempotent, so the server emits the already-escaped form.
     */
    public function normalizeScheduledTaskConfigForDispatch(array $config): array
    {
        if (isset($config['command']) && is_string($config['command']) && $config['command'] !== '') {
            $normalized = preg_replace('/\\\\+"/', '\\\\"', $config['command']) ?? $config['command'];
            $config['command'] = preg_replace('/(?<!\\\\)"/', '\\\\"', $normalized) ?? $normalized;
        }

        return $config;
    }

    private function normalizeRebootRestoreModeConfigForDispatch(array $config): array
    {
        if ($this->hasActionableRebootRestoreConfig($config)) {
            return $config;
        }

        $profile = strtolower(trim((string) ($config['profile'] ?? '')));
        if (! app(PolicyRuleValidator::class)->isRebootRestoreProfile($profile)) {
            return $config;
        }

        $compatManifest = $this->buildRebootRestoreCompatManifestFromProfile($config);
        if ($compatManifest === []) {
            return $config;
        }

        if ((array_key_exists('cleanup_paths', $config) && ! is_array($config['cleanup_paths'])) || ! array_key_exists('cleanup_paths', $config) || $config['cleanup_paths'] === []) {
            if (array_key_exists('cleanup_paths', $compatManifest)) {
                $config['cleanup_paths'] = $compatManifest['cleanup_paths'];
            }
        }
        if ((array_key_exists('steps', $config) && ! is_array($config['steps'])) || ! array_key_exists('steps', $config) || $config['steps'] === []) {
            if (array_key_exists('steps', $compatManifest)) {
                $config['steps'] = $compatManifest['steps'];
            }
        }
        if ((array_key_exists('restore_steps', $config) && ! is_array($config['restore_steps'])) || ! array_key_exists('restore_steps', $config) || $config['restore_steps'] === []) {
            if (array_key_exists('restore_steps', $compatManifest)) {
                $config['restore_steps'] = $compatManifest['restore_steps'];
            }
        }

        return $config;
    }

    private function hasActionableRebootRestoreConfig(array $config): bool
    {
        $manifest = null;
        if (array_key_exists('manifest', $config) && is_array($config['manifest'])) {
            $manifest = $config['manifest'];
        }

        $cleanup = [];
        $steps = [];
        $restoreSteps = [];

        if (is_array($manifest)) {
            $cleanup = is_array($manifest['cleanup_paths'] ?? null) ? $manifest['cleanup_paths'] : [];
            $steps = is_array($manifest['steps'] ?? null) ? $manifest['steps'] : [];
            $restoreSteps = is_array($manifest['restore_steps'] ?? null) ? $manifest['restore_steps'] : [];
        } else {
            $cleanup = is_array($config['cleanup_paths'] ?? null) ? $config['cleanup_paths'] : [];
            $steps = is_array($config['steps'] ?? null) ? $config['steps'] : [];
            $restoreSteps = is_array($config['restore_steps'] ?? null) ? $config['restore_steps'] : [];
        }

        return $cleanup !== [] || $steps !== [] || $restoreSteps !== [];
    }

    private function buildRebootRestoreCompatManifestFromProfile(array $config): array
    {
        $cleanDownloads = (bool) ($config['clean_downloads'] ?? true);
        $cleanDesktop = (bool) ($config['clean_desktop'] ?? false);
        $cleanDocuments = (bool) ($config['clean_documents'] ?? false);
        $cleanUserTemp = (bool) ($config['clean_user_temp'] ?? true);
        $cleanWindowsTemp = (bool) ($config['clean_windows_temp'] ?? true);
        $cleanRecycleBin = (bool) ($config['clean_recycle_bin'] ?? false);
        $cleanDmsStaging = (bool) ($config['clean_dms_staging'] ?? true);

        $programData = getenv('ProgramData') ?: 'C:\\ProgramData';
        $cleanupPaths = [];
        if ($cleanDmsStaging) {
            $cleanupPaths[] = rtrim($programData, '\\/').'\\DMS\\Packages\\staging';
            $cleanupPaths[] = rtrim($programData, '\\/').'\\DMS\\ConfigPush';
        }

        $script = $this->buildRebootRestoreCompatScript(
            $cleanDownloads,
            $cleanDesktop,
            $cleanDocuments,
            $cleanUserTemp,
            $cleanWindowsTemp,
            $cleanRecycleBin
        );

        $manifest = [
            'steps' => [[
                'type' => 'shell',
                'shell' => 'powershell',
                'script' => $script,
            ]],
        ];
        if ($cleanupPaths !== []) {
            $manifest['cleanup_paths'] = $cleanupPaths;
        }

        return $manifest;
    }

    private function buildRebootRestoreCompatScript(
        bool $cleanDownloads,
        bool $cleanDesktop,
        bool $cleanDocuments,
        bool $cleanUserTemp,
        bool $cleanWindowsTemp,
        bool $cleanRecycleBin
    ): string {
        $lines = [
            "\$ErrorActionPreference='SilentlyContinue'",
            "\$excluded=@('Public','Default','Default User','All Users','Administrator')",
            "\$usersRoot='C:\\Users'",
            "if(Test-Path \$usersRoot){",
            "  Get-ChildItem \$usersRoot -Directory -ErrorAction SilentlyContinue | Where-Object { \$excluded -notcontains \$_.Name } | ForEach-Object {",
            "    \$userRoot=\$_.FullName",
        ];

        if ($cleanDownloads) {
            $lines[] = "    \$p=Join-Path \$userRoot 'Downloads'; if(Test-Path \$p){ Remove-Item (Join-Path \$p '*') -Recurse -Force -ErrorAction SilentlyContinue }";
        }
        if ($cleanDesktop) {
            $lines[] = "    \$p=Join-Path \$userRoot 'Desktop'; if(Test-Path \$p){ Remove-Item (Join-Path \$p '*') -Recurse -Force -ErrorAction SilentlyContinue }";
        }
        if ($cleanDocuments) {
            $lines[] = "    \$p=Join-Path \$userRoot 'Documents'; if(Test-Path \$p){ Remove-Item (Join-Path \$p '*') -Recurse -Force -ErrorAction SilentlyContinue }";
        }
        if ($cleanUserTemp) {
            $lines[] = "    \$p=Join-Path \$userRoot 'AppData\\Local\\Temp'; if(Test-Path \$p){ Remove-Item (Join-Path \$p '*') -Recurse -Force -ErrorAction SilentlyContinue }";
        }

        $lines[] = "  }";
        $lines[] = "}";

        if ($cleanWindowsTemp) {
            $lines[] = "\$w='C:\\Windows\\Temp'; if(Test-Path \$w){ Remove-Item (Join-Path \$w '*') -Recurse -Force -ErrorAction SilentlyContinue }";
        }
        if ($cleanRecycleBin) {
            $lines[] = "try { Clear-RecycleBin -Force -ErrorAction SilentlyContinue } catch {}";
        }

        return implode('; ', $lines);
    }

    public function createPolicyAssignment(string $policyVersionId, string $targetType, string $targetId): bool
    {
        $existing = \DB::table('policy_assignments')
            ->where('policy_version_id', $policyVersionId)
            ->where('target_type', $targetType)
            ->where('target_id', $targetId)
            ->exists();
        if ($existing) {
            return false;
        }

        \DB::table('policy_assignments')->insert([
            'id' => (string) Str::uuid(),
            'policy_version_id' => $policyVersionId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'rollout_strategy' => 'immediate',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return true;
    }

    /**
     * @return list<string>
     */
    public function groupDeviceIdsInTenant(string $groupId): array
    {
        return Device::query()
            ->whereIn('id', function ($query) use ($groupId): void {
                $query
                    ->from('device_group_memberships')
                    ->select('device_id')
                    ->where('device_group_id', $groupId);
            })
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->values()
            ->all();
    }
}
