<?php

namespace App\Services\Policies;

use App\Exceptions\PrivilegedExecutionException;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\PolicyRule;
use App\Support\Admin\ReadsControlPlaneSettings;
use Illuminate\Support\Str;

class PolicyRemovalRuleBuilder
{
    use ReadsControlPlaneSettings;

    /**
     * Rule types whose removal rule describes the whole setting of the device. It was dropped here before, so removing
     * "Fast Reboot Restore Mode" left the PC restoring (lab PC, 2026-12-08). device_control is merged key by key instead.
     */
    private const WHOLE_SETTING_TYPES = ['reboot_restore_mode', 'remote_desktop'];

    public function queuePolicyRemovalProfileForDevice(string $deviceId, string $removedPolicyVersionId, ?int $createdBy): int
    {
        $this->cancelUndeliveredApplies($deviceId, $removedPolicyVersionId);
        $queued = $this->queueAppControlRemoval($deviceId, $removedPolicyVersionId, $createdBy);
        $cleanupRules = $this->buildPolicyRemovalRulesForDevice($deviceId, $removedPolicyVersionId);
        if ($cleanupRules === []) {
            return $queued;
        }

        // Removal rules can hold commands too: they are sent only when the version they belong to is approved (privileged execution).
        $privileged = app(PrivilegedExecutionService::class);
        try {
            $privileged->assertPayloadAllowed(['policy_version_id' => $removedPolicyVersionId, 'rules' => $cleanupRules], $createdBy);
        } catch (PrivilegedExecutionException) {
            return $queued;
        }

        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => 'apply_policy',
            'status' => 'queued',
            'priority' => 100,
            'payload' => [
                'policy_version_id' => $removedPolicyVersionId,
                'cleanup' => true,
                'rules' => $cleanupRules,
            ],
            'target_type' => 'device',
            'target_id' => $deviceId,
            'created_by' => $createdBy,
        ]);

        JobRun::query()->create([
            'id' => (string) Str::uuid(),
            'job_id' => $job->id,
            'device_id' => $deviceId,
            'status' => 'pending',
            'next_retry_at' => null,
        ]);

        $version = \App\Models\PolicyVersion::query()->find($removedPolicyVersionId);
        if ($version !== null) {
            $privileged->recordDispatch($version, 'device', $deviceId, $createdBy, (string) $job->id, true);
        }

        return $queued + 1;
    }

    /**
     * App Control is taken off a PC with its own job (app_control_remove, the safe direction: no approval), not with a removal rule.
     * Removing the assignment of an App Control policy left the PC auditing or enforcing (lab PC, 2026-12-08). Not sent while another
     * policy of the device still has an App Control rule.
     */
    private function queueAppControlRemoval(string $deviceId, string $versionId, ?int $createdBy): int
    {
        $hasAppControl = fn ($versionIds) => PolicyRule::query()->whereIn('policy_version_id', $versionIds)->where('rule_type', 'app_control')->exists();
        $active = $this->activeVersionIdsForDevice($deviceId);
        if ($active->contains($versionId) || ! $hasAppControl([$versionId]) || $hasAppControl($active->all())) {
            return 0;
        }
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => 'app_control_remove',
            'status' => 'queued',
            'priority' => 190,
            'payload' => ['reason' => 'The App Control policy was removed from this device.'],
            'target_type' => 'device',
            'target_id' => $deviceId,
            'created_by' => $createdBy,
        ]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $deviceId, 'status' => 'pending']);

        return 1;
    }

    /**
     * An apply job of the removed version that the device has not received yet (an earlier reconcile, a retry) would put the policy
     * back after its removal. Its run on this device is cancelled, unless the device still gets the version another way (a group).
     */
    private function cancelUndeliveredApplies(string $deviceId, string $versionId): void
    {
        if ($this->activeVersionIdsForDevice($deviceId)->contains($versionId)) {
            return;
        }
        $runs = JobRun::query()->where('device_id', $deviceId)->where('status', 'pending')->get();
        if ($runs->isEmpty()) {
            return;
        }
        $jobs = DmsJob::query()->whereIn('id', $runs->pluck('job_id'))->where('job_type', 'apply_policy')->get()
            ->filter(fn (DmsJob $job) => is_array($job->payload) && ($job->payload['policy_version_id'] ?? null) === $versionId
                && empty($job->payload['cleanup']) && ! isset($job->payload['user_scope']));
        foreach ($jobs as $job) {
            JobRun::query()->where('job_id', $job->id)->where('device_id', $deviceId)->where('status', 'pending')
                ->update(['status' => 'cancelled', 'finished_at' => now(), 'last_error' => 'The policy assignment was removed before the device received this job.']);
            if (! JobRun::query()->where('job_id', $job->id)->whereIn('status', ['pending', 'acked', 'running'])->exists()) {
                $job->update(['status' => 'cancelled']);
            }
        }
    }

    /** @return \Illuminate\Support\Collection<int,string> the policy versions assigned to the device directly or through its groups */
    private function activeVersionIdsForDevice(string $deviceId): \Illuminate\Support\Collection
    {
        $groupIds = \DB::table('device_group_memberships')
            ->where('device_id', $deviceId)
            ->pluck('device_group_id')
            ->values();

        return \DB::table('policy_assignments')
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
            ->filter()
            ->unique()
            ->values();
    }

    private function buildPolicyRemovalRulesForDevice(string $deviceId, string $removedPolicyVersionId): array
    {
        $configuredRemoveRules = $this->policyRemovalRulesForVersion($removedPolicyVersionId);
        $derivedRemoveRules = $this->deriveRemovalRulesFromPolicyVersion($removedPolicyVersionId);
        if ($configuredRemoveRules === []) {
            $configuredRemoveRules = $derivedRemoveRules;
        } elseif ($derivedRemoveRules !== []) {
            $configuredRemoveRules = collect($configuredRemoveRules)
                ->merge($derivedRemoveRules)
                ->filter(fn ($rule) => is_array($rule))
                ->values()
                ->all();
        }
        if ($configuredRemoveRules === []) {
            return [];
        }

        $activeVersionIds = $this->activeVersionIdsForDevice($deviceId);

        $activeRegistrySignatures = [];
        $activeScheduledTaskSignatures = [];
        $activeCommandSignatures = [];
        $activeLocalGroupSignatures = [];
        $activeDnsSignatures = [];
        $activeNetworkAdapterSignatures = [];
        $activeUwfSignatures = [];
        $activeTimeSignatures = [];
        $activeWindowsUpdateSignatures = [];
        $activeWholeSettingTypes = [];
        $activeFirewallState = null;
        $activeFirewallRuleNames = [];
        $activeDeviceControlKeys = [];
        if ($activeVersionIds->isNotEmpty()) {
            $activeRules = PolicyRule::query()
                ->whereIn('policy_version_id', $activeVersionIds)
                ->whereIn('rule_type', ['registry', 'scheduled_task', 'command', 'local_group', 'dns', 'network_adapter', 'time', 'uwf', 'windows_update', 'firewall', 'device_control', ...self::WHOLE_SETTING_TYPES])
                ->get(['rule_type', 'rule_config']);

            foreach ($activeRules as $rule) {
                $config = is_array($rule->rule_config) ? $rule->rule_config : [];
                $ruleType = (string) $rule->rule_type;
                if ($ruleType === 'registry') {
                    $signature = $this->registryRuleSignature($config);
                    if ($signature !== null) {
                        $activeRegistrySignatures[$signature] = true;
                    }
                    continue;
                }

                if ($ruleType === 'scheduled_task') {
                    $signature = $this->scheduledTaskRuleSignature($config);
                    if ($signature !== null && ! $this->isScheduledTaskMarkedAbsent($config)) {
                        $activeScheduledTaskSignatures[$signature] = true;
                    }
                    continue;
                }

                if ($ruleType === 'command') {
                    $signature = $this->commandRuleSignature($config);
                    if ($signature !== null) {
                        $activeCommandSignatures[$signature] = true;
                    }
                    continue;
                }

                if ($ruleType === 'local_group') {
                    $signature = $this->localGroupRuleSignature($config);
                    if ($signature !== null && ! $this->isLocalGroupMarkedAbsent($config)) {
                        $activeLocalGroupSignatures[$signature] = true;
                    }
                    continue;
                }

                if ($ruleType === 'dns') {
                    $signature = $this->networkSelectorSignature($config);
                    if ($signature !== null) {
                        $activeDnsSignatures[$signature] = true;
                    }
                    continue;
                }

                if ($ruleType === 'network_adapter') {
                    $signature = $this->networkSelectorSignature($config);
                    if ($signature !== null) {
                        $activeNetworkAdapterSignatures[$signature] = true;
                    }
                    continue;
                }

                if ($ruleType === 'uwf') {
                    $signature = $this->uwfRuleSignature($config);
                    if ($signature !== null && ! $this->isUwfMarkedAbsent($config)) {
                        $activeUwfSignatures[$signature] = true;
                    }
                    continue;
                }

                if ($ruleType === 'time') {
                    $signature = $this->timeRuleSignature($config);
                    if ($signature !== null) {
                        $activeTimeSignatures[$signature] = true;
                    }
                    continue;
                }

                if ($ruleType === 'windows_update') {
                    $signature = $this->windowsUpdateRuleSignature($config);
                    if ($signature !== null) {
                        $activeWindowsUpdateSignatures[$signature] = true;
                    }
                    // Its policy values are kept: the removal of another windows_update policy does not delete them.
                    foreach ($this->windowsUpdatePolicyValues($config) as $value) {
                        $activeRegistrySignatures[(string) $this->registryRuleSignature($value)] = true;
                    }
                    continue;
                }

                if ($ruleType === 'firewall') {
                    $activeFirewallState ??= $this->firewallState($config);
                    foreach ($this->firewallRuleNames($config) as $name) {
                        $activeFirewallRuleNames[strtolower($name)] = true;
                    }
                    continue;
                }

                if ($ruleType === 'device_control') {
                    // Another policy keeps the settings it sets; the removal still undoes the rest (it was skipped as a whole).
                    foreach ($this->deviceControlKeys($config) as [$section, $key]) {
                        $activeDeviceControlKeys[$section][$key] = true;
                    }
                    continue;
                }

                if (in_array($ruleType, self::WHOLE_SETTING_TYPES, true)) {
                    $activeWholeSettingTypes[$ruleType] = true;
                }
            }
        }

        $cleanupRules = [];
        $queuedRegistrySignatures = [];
        $queuedScheduledTaskSignatures = [];
        $queuedCommandSignatures = [];
        $queuedLocalGroupSignatures = [];
        $queuedDnsSignatures = [];
        $queuedNetworkAdapterSignatures = [];
        $queuedUwfSignatures = [];
        $queuedTimeSignatures = [];
        $queuedWindowsUpdateSignatures = [];
        $queuedWholeSettingTypes = [];
        $deviceControlIndex = null;
        $firewallIndex = null;
        foreach ($configuredRemoveRules as $rule) {
            if (! is_array($rule)) {
                continue;
            }
            $type = strtolower((string) ($rule['type'] ?? ''));
            $config = is_array($rule['config'] ?? null) ? $rule['config'] : [];

            if ($type === 'device_control') {
                // Every removal rule of the version is merged into one (a stored profile and the derived reverse can name different
                // classes); what another policy of the device still sets is left out.
                foreach ($this->deviceControlKeys($config) as [$section, $key]) {
                    if (isset($activeDeviceControlKeys[$section][$key])) {
                        unset($config[$section][$key]);
                        if ($config[$section] === []) {
                            unset($config[$section]);
                        }
                    }
                }
                if ($config === []) {
                    continue;
                }
                if ($deviceControlIndex === null) {
                    $deviceControlIndex = count($cleanupRules);
                    $cleanupRules[] = ['type' => 'device_control', 'config' => $config, 'enforce' => true];
                } else {
                    $cleanupRules[$deviceControlIndex]['config'] = array_replace_recursive($cleanupRules[$deviceControlIndex]['config'], $config);
                }
                continue;
            }

            if ($type === 'firewall') {
                // Deletes the named rules the policy added, unless another policy of the device adds the same name. The state is
                // the one another firewall policy enforces, otherwise on (the Windows default): removal never turns the firewall off.
                $names = [];
                foreach (is_array($config['rules'] ?? null) ? $config['rules'] : [] as $entry) {
                    $name = is_array($entry) ? trim((string) ($entry['name'] ?? '')) : '';
                    if ($name !== '' && ! isset($activeFirewallRuleNames[strtolower($name)])) {
                        $names[strtolower($name)] = ['name' => $name, 'ensure' => 'absent'];
                    }
                }
                if ($names === []) {
                    continue;
                }
                if ($firewallIndex === null) {
                    $firewallIndex = count($cleanupRules);
                    $cleanupRules[] = ['type' => 'firewall', 'config' => ['state' => $activeFirewallState ?? 'on', 'rules' => []], 'enforce' => true];
                }
                $existing = [];
                foreach ($cleanupRules[$firewallIndex]['config']['rules'] as $entry) {
                    $existing[strtolower($entry['name'])] = $entry;
                }
                $cleanupRules[$firewallIndex]['config']['rules'] = array_values($existing + $names);
                continue;
            }

            if (in_array($type, self::WHOLE_SETTING_TYPES, true)) {
                // The removal rule states the whole setting (restore mode off, USB storage allowed): sent as it is, unless another
                // policy of the device still sets this kind of setting (its own job keeps it).
                if (! isset($activeWholeSettingTypes[$type]) && ! isset($queuedWholeSettingTypes[$type]) && $config !== []) {
                    $cleanupRules[] = ['type' => $type, 'config' => $config, 'enforce' => true];
                    $queuedWholeSettingTypes[$type] = true;
                }
                continue;
            }

            if ($type === 'uwf') {
                $signature = $this->uwfRuleSignature($config);
                if ($signature !== null && (isset($activeUwfSignatures[$signature]) || isset($queuedUwfSignatures[$signature]))) {
                    continue;
                }
                $cleanupCommandRule = $this->buildUwfRemovalCommandRule();
                $cleanupCommandSignature = $this->commandRuleSignature((array) ($cleanupCommandRule['config'] ?? []));
                if ($cleanupCommandSignature !== null
                    && (isset($activeCommandSignatures[$cleanupCommandSignature]) || isset($queuedCommandSignatures[$cleanupCommandSignature]))) {
                    continue;
                }
                $cleanupRules[] = $cleanupCommandRule;
                if ($signature !== null) {
                    $queuedUwfSignatures[$signature] = true;
                }
                if ($cleanupCommandSignature !== null) {
                    $queuedCommandSignatures[$cleanupCommandSignature] = true;
                }
                continue;
            }

            if ($type === 'local_group') {
                $signature = $this->localGroupRuleSignature($config);
                if ($signature === null) {
                    continue;
                }
                if (isset($activeLocalGroupSignatures[$signature]) || isset($queuedLocalGroupSignatures[$signature])) {
                    continue;
                }
                $cleanupRules[] = [
                    'type' => 'local_group',
                    'config' => $config + ['ensure' => 'absent', 'restore_previous' => true, 'strict_restore' => true],
                    'enforce' => true,
                ];
                $queuedLocalGroupSignatures[$signature] = true;
                continue;
            }

            if ($type === 'dns') {
                $signature = $this->networkSelectorSignature($config);
                if ($signature === null) {
                    continue;
                }
                if (isset($activeDnsSignatures[$signature]) || isset($queuedDnsSignatures[$signature])) {
                    continue;
                }
                $cleanupRules[] = [
                    'type' => 'dns',
                    'config' => $config + ['mode' => 'automatic'],
                    'enforce' => true,
                ];
                $queuedDnsSignatures[$signature] = true;
                continue;
            }

            if ($type === 'network_adapter') {
                $signature = $this->networkSelectorSignature($config);
                if ($signature === null) {
                    continue;
                }
                if (isset($activeNetworkAdapterSignatures[$signature]) || isset($queuedNetworkAdapterSignatures[$signature])) {
                    continue;
                }
                $cleanupRules[] = [
                    'type' => 'network_adapter',
                    'config' => $config + ['ipv4_mode' => 'dhcp'],
                    'enforce' => true,
                ];
                $queuedNetworkAdapterSignatures[$signature] = true;
                continue;
            }

            if ($type === 'time') {
                $signature = $this->timeRuleSignature($config);
                if ($signature !== null) {
                    if (isset($activeTimeSignatures[$signature]) || isset($queuedTimeSignatures[$signature])) {
                        continue;
                    }
                    $queuedTimeSignatures[$signature] = true;
                }
                $cleanupRules[] = [
                    'type' => 'time',
                    'config' => $config,
                    'enforce' => true,
                ];
                continue;
            }

            if ($type === 'windows_update') {
                if ($this->isLegacyWindowsUpdateRemoval($config)) {
                    continue;
                }
                $signature = $this->windowsUpdateRuleSignature($config);
                if ($signature !== null) {
                    if (isset($activeWindowsUpdateSignatures[$signature]) || isset($queuedWindowsUpdateSignatures[$signature])) {
                        continue;
                    }
                    $queuedWindowsUpdateSignatures[$signature] = true;
                }
                $cleanupRules[] = [
                    'type' => 'windows_update',
                    'config' => $config,
                    'enforce' => true,
                ];
                continue;
            }

            if ($type === 'registry') {
                $signature = $this->registryRuleSignature($config);
                if ($signature === null) {
                    continue;
                }
                if (isset($activeRegistrySignatures[$signature]) || isset($queuedRegistrySignatures[$signature])) {
                    continue;
                }
                $cleanupRules[] = [
                    'type' => 'registry',
                    'config' => $this->registryRemovalConfig($config),
                    'enforce' => true,
                ];
                $queuedRegistrySignatures[$signature] = true;
                continue;
            }

            if ($type !== 'scheduled_task') {
                if ($type !== 'command') {
                    continue;
                }
                $signature = $this->commandRuleSignature($config);
                if ($signature === null) {
                    continue;
                }
                if (isset($activeCommandSignatures[$signature]) || isset($queuedCommandSignatures[$signature])) {
                    continue;
                }
                $cleanupRules[] = [
                    'type' => 'command',
                    'config' => $config,
                    'enforce' => true,
                ];
                $queuedCommandSignatures[$signature] = true;
                continue;
            }

            $signature = $this->scheduledTaskRuleSignature($config);
            if ($signature === null) {
                continue;
            }
            if (isset($activeScheduledTaskSignatures[$signature]) || isset($queuedScheduledTaskSignatures[$signature])) {
                continue;
            }
            $cleanupRules[] = [
                'type' => 'scheduled_task',
                'config' => $config + ['ensure' => 'absent'],
                'enforce' => true,
            ];
            $queuedScheduledTaskSignatures[$signature] = true;
        }

        return $cleanupRules;
    }

    private function deriveRemovalRulesFromPolicyVersion(string $policyVersionId): array
    {
        $rules = PolicyRule::query()
            ->where('policy_version_id', $policyVersionId)
            ->whereIn('rule_type', ['registry', 'scheduled_task', 'command', 'local_group', 'dns', 'network_adapter', 'time', 'uwf', 'windows_update', 'device_control', 'firewall'])
            ->get(['rule_type', 'rule_config']);

        $removeRules = [];
        foreach ($rules as $rule) {
            $ruleType = (string) $rule->rule_type;
            $config = is_array($rule->rule_config) ? $rule->rule_config : [];
            $removeRules = array_merge($removeRules, $this->buildRemovalRulesForPolicyRule($ruleType, $config));
        }

        return array_values(array_filter($removeRules, fn ($rule) => is_array($rule)));
    }

    /**
     * Windows values that must not be deleted when a policy is removed: deleting them breaks Windows
     * (USB storage driver without a start type, no sign-in shell) or leaves a security setting undefined.
     * Removing a policy that set one of them writes the Windows default back instead.
     */
    private const REGISTRY_WINDOWS_DEFAULTS = [
        'HKLM\\SYSTEM\\CURRENTCONTROLSET\\SERVICES\\USBSTOR|START' => ['type' => 'DWORD', 'value' => 3],
        'HKLM\\SYSTEM\\CURRENTCONTROLSET\\SERVICES\\APPIDSVC|START' => ['type' => 'DWORD', 'value' => 3],
        'HKLM\\SOFTWARE\\MICROSOFT\\WINDOWS NT\\CURRENTVERSION\\WINLOGON|SHELL' => ['type' => 'STRING', 'value' => 'explorer.exe'],
        'HKLM\\SOFTWARE\\MICROSOFT\\WINDOWS NT\\CURRENTVERSION\\WINLOGON|CACHEDLOGONSCOUNT' => ['type' => 'STRING', 'value' => '10'],
        'HKLM\\SOFTWARE\\MICROSOFT\\WINDOWS\\CURRENTVERSION\\POLICIES\\SYSTEM|ENABLELUA' => ['type' => 'DWORD', 'value' => 1],
        'HKLM\\SYSTEM\\CURRENTCONTROLSET\\CONTROL\\TERMINAL SERVER|FDENYTSCONNECTIONS' => ['type' => 'DWORD', 'value' => 1],
        'HKLM\\SYSTEM\\CURRENTCONTROLSET\\CONTROL\\SESSION MANAGER\\MEMORY MANAGEMENT|CLEARPAGEFILEATSHUTDOWN' => ['type' => 'DWORD', 'value' => 0],
    ];

    /** The registry rule that undoes $config: the Windows default for the values above, otherwise delete the value. */
    private function registryRemovalConfig(array $config): array
    {
        $default = self::REGISTRY_WINDOWS_DEFAULTS[$this->registryRuleSignature($config) ?? ''] ?? null;
        $config = array_diff_key($config, array_flip(['value', 'ensure']));
        if ($default !== null) {
            return array_merge($config, $default, ['ensure' => 'present']);
        }

        return $config + ['ensure' => 'absent'];
    }

    private function registryRuleSignature(array $config): ?string
    {
        $path = strtoupper(trim((string) ($config['path'] ?? '')));
        $name = strtoupper(trim((string) ($config['name'] ?? '')));
        if ($path === '' || $name === '') {
            return null;
        }

        return $path.'|'.$name;
    }

    private function scheduledTaskRuleSignature(array $config): ?string
    {
        $taskName = strtoupper(trim((string) ($config['task_name'] ?? '')));
        if ($taskName === '') {
            return null;
        }

        return $taskName;
    }

    private function timeRuleSignature(array $config): ?string
    {
        $timezone = strtoupper(trim((string) ($config['timezone'] ?? '')));
        $syncMode = strtoupper(trim((string) ($config['sync_mode'] ?? '')));
        $servers = $config['ntp_servers'] ?? [];
        $serverList = '';
        if (is_array($servers)) {
            $serverList = implode(',', array_map(
                fn ($value) => strtoupper(trim((string) $value)),
                $servers
            ));
        }

        $signature = trim($timezone.'|'.$syncMode.'|'.$serverList, '|');
        return $signature === '' ? null : $signature;
    }

    private function windowsUpdateRuleSignature(array $config): ?string
    {
        return array_key_exists('active_hours_start', $config)
            || array_key_exists('active_hours_end', $config)
            || array_key_exists('update_source', $config)
            || array_key_exists('wsus_server', $config)
            || array_key_exists('wsus_status_server', $config)
            || array_key_exists('target_group', $config)
            || array_key_exists('block_internet_updates', $config)
            ? 'WINDOWS_UPDATE'
            : null;
    }

    private function isScheduledTaskMarkedAbsent(array $config): bool
    {
        return strtolower(trim((string) ($config['ensure'] ?? 'present'))) === 'absent';
    }

    private function commandRuleSignature(array $config): ?string
    {
        $command = trim((string) ($config['command'] ?? ''));
        if ($command === '') {
            return null;
        }

        return hash('sha256', $command);
    }

    private function networkSelectorSignature(array $config): ?string
    {
        $alias = strtoupper(trim((string) ($config['interface_alias'] ?? '')));
        if ($alias !== '') {
            return 'ALIAS:'.$alias;
        }

        if (array_key_exists('interface_index', $config) && is_numeric($config['interface_index'])) {
            return 'INDEX:'.(int) $config['interface_index'];
        }

        $description = strtoupper(trim((string) ($config['interface_description'] ?? '')));
        if ($description !== '') {
            return 'DESCRIPTION:'.$description;
        }

        return null;
    }

    private function copyNetworkSelectorConfig(array $config): array
    {
        $selector = [];
        $alias = trim((string) ($config['interface_alias'] ?? ''));
        if ($alias !== '') {
            $selector['interface_alias'] = $alias;
        }

        if (array_key_exists('interface_index', $config) && is_numeric($config['interface_index'])) {
            $selector['interface_index'] = (int) $config['interface_index'];
        }

        $description = trim((string) ($config['interface_description'] ?? ''));
        if ($description !== '') {
            $selector['interface_description'] = $description;
        }

        return $selector;
    }

    private function localGroupRuleSignature(array $config): ?string
    {
        $group = strtoupper(trim((string) ($config['group'] ?? '')));
        if ($group === '') {
            return null;
        }

        return $group;
    }

    private function uwfRuleSignature(array $config): ?string
    {
        $volume = strtoupper(trim((string) ($config['volume'] ?? 'C:')));
        if ($volume === '') {
            $volume = 'C:';
        }

        return $volume;
    }

    private function isUwfMarkedAbsent(array $config): bool
    {
        return strtolower(trim((string) ($config['ensure'] ?? 'present'))) === 'absent';
    }

    public function buildUwfRemovalCommandRule(): array
    {
        return [
            'type' => 'command',
            'config' => [
                'command' => 'powershell.exe -NoProfile -ExecutionPolicy Bypass -EncodedCommand JABFAHIAcgBvAHIAQQBjAHQAaQBvAG4AUAByAGUAZgBlAHIAZQBuAGMAZQAgAD0AIAAnAFMAaQBsAGUAbgB0AGwAeQBDAG8AbgB0AGkAbgB1AGUAJwAKACQAcgBlAHMAdABvAHIAZQBSAG8AbwB0ACAAPQAgACcAQwA6AFwAUAByAG8AZwByAGEAbQBEAGEAdABhAFwARABNAFMAXABSAGUAcwB0AG8AcgBlACcACgAkAGYAcgBlAGUAegBlAFIAbwBvAHQAIAA9ACAAJwBDADoAXABQAHIAbwBnAHIAYQBtAEQAYQB0AGEAXABEAE0AUwBcAEYAcgBlAGUAegBlACcACgAkAHQAYQBzAGsATgBhAG0AZQAgAD0AIAAnAEQATQBTAC0ARgByAGUAZQB6AGUALQBGAGkAbgBhAGwAaQB6AGUAJwAKACQAcgB1AG4ATwBuAGMAZQBOAGEAbQBlACAAPQAgACcARABNAFMARgByAGUAZQB6AGUARgBpAG4AYQBsAGkAegBlACcACgAkAGEAdAB0AGUAbQBwAHQAUABhAHQAaAAgAD0AIABKAG8AaQBuAC0AUABhAHQAaAAgACQAZgByAGUAZQB6AGUAUgBvAG8AdAAgACcAYQB0AHQAZQBtAHAAdAAuAHQAeAB0ACcACgAKAFIAZQBtAG8AdgBlAC0ASQB0AGUAbQAgACgASgBvAGkAbgAtAFAAYQB0AGgAIAAkAHIAZQBzAHQAbwByAGUAUgBvAG8AdAAgACcAcABlAHIAcwBpAHMAdABlAG4AdAAtAHIAZQBzAHQAbwByAGUALgBqAHMAbwBuACcAKQAgAC0ARgBvAHIAYwBlACAALQBFAHIAcgBvAHIAQQBjAHQAaQBvAG4AIABTAGkAbABlAG4AdABsAHkAQwBvAG4AdABpAG4AdQBlAAoAUgBlAG0AbwB2AGUALQBJAHQAZQBtACAAKABKAG8AaQBuAC0AUABhAHQAaAAgACQAcgBlAHMAdABvAHIAZQBSAG8AbwB0ACAAJwBwAGUAbgBkAGkAbgBnAC0AcgBlAHMAdABvAHIAZQAuAGoAcwBvAG4AJwApACAALQBGAG8AcgBjAGUAIAAtAEUAcgByAG8AcgBBAGMAdABpAG8AbgAgAFMAaQBsAGUAbgB0AGwAeQBDAG8AbgB0AGkAbgB1AGUACgAKAHMAYwBoAHQAYQBzAGsAcwAuAGUAeABlACAALwBEAGUAbABlAHQAZQAgAC8AVABOACAAJAB0AGEAcwBrAE4AYQBtAGUAIAAvAEYAIAB8ACAATwB1AHQALQBOAHUAbABsAAoAUgBlAG0AbwB2AGUALQBJAHQAZQBtAFAAcgBvAHAAZQByAHQAeQAgAC0AUABhAHQAaAAgACcASABLAEwATQA6AFwAUwBvAGYAdAB3AGEAcgBlAFwATQBpAGMAcgBvAHMAbwBmAHQAXABXAGkAbgBkAG8AdwBzAFwAQwB1AHIAcgBlAG4AdABWAGUAcgBzAGkAbwBuAFwAUgB1AG4ATwBuAGMAZQAnACAALQBOAGEAbQBlACAAJAByAHUAbgBPAG4AYwBlAE4AYQBtAGUAIAAtAEUAcgByAG8AcgBBAGMAdABpAG8AbgAgAFMAaQBsAGUAbgB0AGwAeQBDAG8AbgB0AGkAbgB1AGUACgBSAGUAbQBvAHYAZQAtAEkAdABlAG0AIAAkAGEAdAB0AGUAbQBwAHQAUABhAHQAaAAgAC0ARgBvAHIAYwBlACAALQBFAHIAcgBvAHIAQQBjAHQAaQBvAG4AIABTAGkAbABlAG4AdABsAHkAQwBvAG4AdABpAG4AdQBlAAoACgAkAHUAdwBmACAAPQAgAEoAbwBpAG4ALQBQAGEAdABoACAAJABlAG4AdgA6AFcASQBOAEQASQBSACAAJwBTAHkAcwB0AGUAbQAzADIAXAB1AHcAZgBtAGcAcgAuAGUAeABlACcACgBpAGYAIAAoAFQAZQBzAHQALQBQAGEAdABoACAAJAB1AHcAZgApACAAewAKACAAIAAmACAAJAB1AHcAZgAgAGYAaQBsAHQAZQByACAAZABpAHMAYQBiAGwAZQAgAHwAIABPAHUAdAAtAE4AdQBsAGwACgAgACAAJgAgACQAdQB3AGYAIAB2AG8AbAB1AG0AZQAgAHUAbgBwAHIAbwB0AGUAYwB0ACAAQwA6ACAAfAAgAE8AdQB0AC0ATgB1AGwAbAAKAH0ACgAKAGkAZgAgACgAVABlAHMAdAAtAFAAYQB0AGgAIAAkAGYAcgBlAGUAegBlAFIAbwBvAHQAKQAgAHsACgAgACAAJABzAHQAYQB0AGUAUABhAHQAaAAgAD0AIABKAG8AaQBuAC0AUABhAHQAaAAgACQAZgByAGUAZQB6AGUAUgBvAG8AdAAgACcAcwB0AGEAdABlAC4AagBzAG8AbgAnAAoAIAAgACQAbwBiAGoAIAA9ACAAQAB7AAoAIAAgACAAIABzAHQAYQB0AGUAIAA9ACAAJwB1AG4AZgByAG8AegBlAG4AJwAKACAAIAAgACAAbQBlAHMAcwBhAGcAZQAgAD0AIAAnAEYAcgBlAGUAegBlACAAbQBvAGQAZQAgAGQAaQBzAGEAYgBsAGUAZAAgAGIAeQAgAEQATQBTACAAdQBuAGYAcgBlAGUAegBlACAAYQBjAHQAaQBvAG4ALgAnAAoAIAAgACAAIAB1AHQAYwAgAD0AIAAoAEcAZQB0AC0ARABhAHQAZQApAC4AVABvAFUAbgBpAHYAZQByAHMAYQBsAFQAaQBtAGUAKAApAC4AVABvAFMAdAByAGkAbgBnACgAJwBvACcAKQAKACAAIAB9ACAAfAAgAEMAbwBuAHYAZQByAHQAVABvAC0ASgBzAG8AbgAgAC0ARABlAHAAdABoACAANAAKACAAIABTAGUAdAAtAEMAbwBuAHQAZQBuAHQAIAAtAFAAYQB0AGgAIAAkAHMAdABhAHQAZQBQAGEAdABoACAALQBWAGEAbAB1AGUAIAAkAG8AYgBqACAALQBFAG4AYwBvAGQAaQBuAGcAIABVAFQARgA4ACAALQBGAG8AcgBjAGUACgB9AAoACgBzAGgAdQB0AGQAbwB3AG4ALgBlAHgAZQAgAC8AcgAgAC8AdAAgADAACgBlAHgAaQB0ACAAMAA=',
                'run_as' => 'system',
                'timeout_seconds' => 900,
            ],
            'enforce' => true,
        ];
    }

    private function isLocalGroupMarkedAbsent(array $config): bool
    {
        return strtolower(trim((string) ($config['ensure'] ?? 'present'))) === 'absent';
    }

    /**
     * What removing a version can run on a device: the removal rules stored for it plus the ones DMS derives from its apply rules,
     * without duplicates. The privileged-execution approval hash includes this, and it does not change when a missing
     * removal profile is backfilled.
     *
     * @return array<int,array<string,mixed>>
     */
    public function effectiveRemovalRulesForVersion(string $policyVersionId): array
    {
        $all = array_merge($this->policyRemovalRulesForVersion($policyVersionId), $this->deriveRemovalRulesFromPolicyVersion($policyVersionId));
        $seen = [];
        $out = [];
        foreach ($all as $rule) {
            $key = json_encode($rule, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $rule;
            }
        }

        return $out;
    }

    private function policyRemovalRulesForVersion(string $policyVersionId): array
    {
        $profiles = collect($this->settingArray('policies.removal_profiles', []))
            ->filter(fn ($row) => is_array($row))
            ->values();

        $profile = $profiles->first(fn ($row) => (string) ($row['policy_version_id'] ?? '') === $policyVersionId);
        if (! is_array($profile)) {
            return [];
        }

        $rules = $profile['rules'] ?? [];
        return is_array($rules) ? array_values(array_filter($rules, fn ($rule) => is_array($rule))) : [];
    }

    public function backfillPolicyRemovalProfiles(?int $updatedBy): int
    {
        $profiles = collect($this->settingArray('policies.removal_profiles', []))
            ->filter(fn ($row) => is_array($row))
            ->values();
        $existing = $profiles
            ->mapWithKeys(fn ($row) => [(string) ($row['policy_version_id'] ?? '') => true])
            ->all();

        $rules = PolicyRule::query()
            ->orderBy('order_index')
            ->get(['policy_version_id', 'rule_type', 'rule_config'])
            ->groupBy('policy_version_id');

        $added = 0;
        foreach ($rules as $policyVersionId => $versionRules) {
            $policyVersionId = (string) $policyVersionId;
            if ($policyVersionId === '' || isset($existing[$policyVersionId])) {
                continue;
            }

            $removeRules = [];
            foreach ($versionRules as $rule) {
                $removeRules = array_merge(
                    $removeRules,
                    $this->buildRemovalRulesForPolicyRule(
                        (string) ($rule->rule_type ?? ''),
                        is_array($rule->rule_config) ? $rule->rule_config : []
                    )
                );
            }

            $profiles->push([
                'policy_version_id' => $policyVersionId,
                'rules' => array_values(array_filter($removeRules, fn ($rule) => is_array($rule))),
                'updated_at' => now()->toIso8601String(),
            ]);
            $existing[$policyVersionId] = true;
            $added++;
        }

        if ($added > 0) {
            $this->saveSettingArray('policies.removal_profiles', $profiles->values()->all(), $updatedBy);
        }

        return $added;
    }

    public function upsertPolicyRemovalProfile(string $policyVersionId, string $ruleType, array $ruleConfig, ?int $updatedBy, ?array $overrideRules = null): void
    {
        $removeRules = is_array($overrideRules)
            ? array_values(array_filter($overrideRules, fn ($rule) => is_array($rule)))
            : $this->buildRemovalRulesForPolicyRule($ruleType, $ruleConfig);
        $profiles = collect($this->settingArray('policies.removal_profiles', []))
            ->filter(fn ($row) => is_array($row))
            ->values();

        $row = [
            'policy_version_id' => $policyVersionId,
            'rules' => $removeRules,
            'updated_at' => now()->toIso8601String(),
        ];

        $index = $profiles->search(fn ($item) => (string) ($item['policy_version_id'] ?? '') === $policyVersionId);
        if ($index === false) {
            $profiles->push($row);
        } else {
            $profiles->put($index, $row);
        }

        $this->saveSettingArray('policies.removal_profiles', $profiles->values()->all(), $updatedBy);
    }

    public function deletePolicyRemovalProfile(string $policyVersionId, ?int $updatedBy): void
    {
        $profiles = collect($this->settingArray('policies.removal_profiles', []))
            ->filter(fn ($row) => is_array($row))
            ->reject(fn ($row) => (string) ($row['policy_version_id'] ?? '') === $policyVersionId)
            ->values();

        $this->saveSettingArray('policies.removal_profiles', $profiles->all(), $updatedBy);
    }

    public function buildRemovalRulesForPolicyRule(string $ruleType, array $ruleConfig): array
    {
        $type = strtolower(trim($ruleType));
        if ($type === 'baseline_profile') {
            $removeRules = $ruleConfig['remove_rules'] ?? [];
            if (! is_array($removeRules)) {
                return [];
            }

            return collect($removeRules)
                ->filter(fn ($rule) => is_array($rule))
                ->map(function (array $rule) {
                    $removeType = strtolower(trim((string) ($rule['type'] ?? '')));
                    $removeConfig = is_array($rule['config'] ?? null) ? $rule['config'] : [];
                    $enforce = array_key_exists('enforce', $rule) ? (bool) $rule['enforce'] : true;
                    if ($removeType === '' || $removeConfig === []) {
                        return null;
                    }

                    return [
                        'type' => $removeType,
                        'config' => $removeConfig,
                        'enforce' => $enforce,
                    ];
                })
                ->filter()
                ->values()
                ->all();
        }

        if ($type === 'registry') {
            $path = trim((string) ($ruleConfig['path'] ?? ''));
            $name = trim((string) ($ruleConfig['name'] ?? ''));
            if ($path === '' || $name === '') {
                return [];
            }

            return [[
                'type' => 'registry',
                'config' => $this->registryRemovalConfig([
                    'path' => $path,
                    'name' => $name,
                    'type' => (string) ($ruleConfig['type'] ?? 'STRING'),
                ]),
                'enforce' => true,
            ]];
        }

        if ($type === 'local_group') {
            $group = trim((string) ($ruleConfig['group'] ?? 'Administrators'));
            if ($group === '') {
                return [];
            }

            $removeConfig = [
                'group' => $group,
                'ensure' => 'absent',
                'restore_previous' => true,
                'strict_restore' => true,
            ];
            $stateKey = trim((string) ($ruleConfig['state_key'] ?? ''));
            if ($stateKey !== '') {
                $removeConfig['state_key'] = $stateKey;
            }

            return [[
                'type' => 'local_group',
                'config' => $removeConfig,
                'enforce' => true,
            ]];
        }

        if ($type === 'dns') {
            $selectorConfig = $this->copyNetworkSelectorConfig($ruleConfig);
            if ($selectorConfig === []) {
                return [];
            }

            return [[
                'type' => 'dns',
                'config' => $selectorConfig + ['mode' => 'automatic'],
                'enforce' => true,
            ]];
        }

        if ($type === 'network_adapter') {
            $selectorConfig = $this->copyNetworkSelectorConfig($ruleConfig);
            if ($selectorConfig === []) {
                return [];
            }

            return [[
                'type' => 'network_adapter',
                'config' => $selectorConfig + ['ipv4_mode' => 'dhcp'],
                'enforce' => true,
            ]];
        }

        if ($type === 'time') {
            return [[
                'type' => 'time',
                'config' => [
                    'sync_mode' => 'domhier',
                ],
                'enforce' => true,
            ]];
        }

        if ($type === 'windows_update') {
            // Active hours go back to the Windows default (8 to 17); every Windows Update policy value the rule wrote is deleted,
            // so Windows behaves as without the policy. It no longer forces "updates from Microsoft" (that deleted WSUS settings).
            // The agent writes active hours for every windows_update rule (8 to 17 when the rule names none).
            $rules = [['type' => 'windows_update', 'config' => ['active_hours_start' => 8, 'active_hours_end' => 17], 'enforce' => true]];
            foreach ($this->windowsUpdatePolicyValues($ruleConfig) as $value) {
                $rules[] = ['type' => 'registry', 'config' => $value + ['ensure' => 'absent'], 'enforce' => true];
            }

            return $rules;
        }

        if ($type === 'scheduled_task') {
            $taskName = trim((string) ($ruleConfig['task_name'] ?? ''));
            if ($taskName === '') {
                return [];
            }

            return [[
                'type' => 'scheduled_task',
                'config' => [
                    'task_name' => $taskName,
                    'ensure' => 'absent',
                ],
                'enforce' => true,
            ]];
        }

        if ($type === 'command') {
            // A command has no automatic opposite: running it again on removal re-applied the policy (found on a lab PC with
            // "Kiosk: Enforce AppLocker Service"). Only the removal the policy defines runs.
            return [];
        }

        if ($type === 'reboot_restore_mode') {
            return [[
                'type' => 'reboot_restore_mode',
                'config' => [
                    'ensure' => 'absent',
                    'enabled' => false,
                    'persistent' => false,
                    'remove_pending' => true,
                ],
                'enforce' => true,
            ]];
        }

        if ($type === 'uwf') {
            return [$this->buildUwfRemovalCommandRule()];
        }

        if ($type === 'remote_desktop') {
            // Removing a policy that turned Remote Desktop on turns it off again and deletes the DMS firewall rules (a policy that
            // turned it off has nothing to undo: off is the Windows default). Sent only when no other policy of the PC sets it.
            return ($ruleConfig['enabled'] ?? true) === false ? [] : [['type' => 'remote_desktop', 'config' => ['enabled' => false], 'enforce' => true]];
        }

        if ($type === 'device_control') {
            $reverse = $this->deviceControlReverseConfig($ruleConfig);

            return $reverse === [] ? [] : [['type' => 'device_control', 'config' => $reverse, 'enforce' => true]];
        }

        if ($type === 'firewall') {
            $names = $this->firewallRuleNames($ruleConfig);

            // The firewall stays on (the Windows default); only the named rules the policy added are deleted.
            return $names === [] ? [] : [[
                'type' => 'firewall',
                'config' => ['state' => 'on', 'rules' => array_map(fn (string $name) => ['name' => $name, 'ensure' => 'absent'], $names)],
                'enforce' => true,
            ]];
        }

        return [];
    }

    /**
     * The device_control config that undoes $config: every storage class it set is allowed again, deny_all is cleared, every
     * device installation list it set is emptied and layered evaluation is turned off. Only what the rule set is touched.
     * Removing "Block USB storage" left USB storage blocked before (TESTPC, 2026-12-11): this rule type had no removal.
     */
    public function deviceControlReverseConfig(array $config): array
    {
        $reverse = [];
        $storage = is_array($config['removable_storage'] ?? null) ? $config['removable_storage'] : [];
        foreach (\App\Services\Lockdown\DeviceControlRuleValidator::STORAGE_CLASSES as $class) {
            if (array_key_exists($class, $storage)) {
                $reverse['removable_storage'][$class] = 'allow';
            }
        }
        if (array_key_exists('deny_all', $storage)) {
            $reverse['removable_storage']['deny_all'] = false;
        }
        $install = is_array($config['device_install'] ?? null) ? $config['device_install'] : [];
        foreach (\App\Services\Lockdown\DeviceControlRuleValidator::LISTS as $list) {
            if (array_key_exists($list, $install)) {
                $reverse['device_install'][$list] = [];
            }
        }
        if (array_key_exists('layered', $install)) {
            $reverse['device_install']['layered'] = false;
        }

        return $reverse;
    }

    /** @return list<array{0:string,1:string}> [section, key] pairs a device_control config sets, e.g. ['removable_storage','wpd'] */
    private function deviceControlKeys(array $config): array
    {
        $keys = [];
        foreach (['removable_storage', 'device_install'] as $section) {
            if (is_array($config[$section] ?? null)) {
                foreach (array_keys($config[$section]) as $key) {
                    $keys[] = [$section, (string) $key];
                }
            }
        }

        return $keys;
    }

    /** @return list<string> the names of the firewall rules a firewall config adds (not the ones it deletes) */
    private function firewallRuleNames(array $config): array
    {
        $names = [];
        foreach (is_array($config['rules'] ?? null) ? $config['rules'] : [] as $rule) {
            if (! is_array($rule) || strtolower(trim((string) ($rule['ensure'] ?? 'present'))) === 'absent') {
                continue;
            }
            $name = trim((string) ($rule['name'] ?? ''));
            if ($name !== '') {
                $names[strtolower($name)] = $name;
            }
        }

        return array_values($names);
    }

    /** The firewall state ('on'/'off') a firewall config enforces, or null when it enforces none (enabled false, no state). */
    private function firewallState(array $config): ?string
    {
        $enabled = ! array_key_exists('enabled', $config) || $config['enabled'] !== false;
        if (array_key_exists('state', $config)) {
            $state = strtolower(trim((string) $config['state']));

            return in_array($state, ['on', 'off'], true) ? $state : ($enabled ? 'on' : 'off');
        }

        return $enabled ? 'on' : null;
    }

    private const WU_POLICY_ROOT = 'HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows\\WindowsUpdate';

    private const WU_POLICY_AU = 'HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows\\WindowsUpdate\\AU';

    /**
     * The Windows Update policy values a windows_update config writes (path, name, type), mirroring the agent's
     * WindowsUpdateValues. Active hours are not policy values (Windows keeps them in UX\Settings) and are not listed.
     *
     * @return list<array{path:string,name:string,type:string}>
     */
    private function windowsUpdatePolicyValues(array $config): array
    {
        $values = [];
        $add = function (string $path, string $name, string $type = 'DWORD') use (&$values): void {
            $values[] = ['path' => $path, 'name' => $name, 'type' => $type];
        };
        if (is_int($config['au_options'] ?? null)) {
            $add(self::WU_POLICY_AU, 'AUOptions');
        }
        if (is_bool($config['no_auto_reboot_with_logged_on_users'] ?? null)) {
            $add(self::WU_POLICY_AU, 'NoAutoRebootWithLoggedOnUsers');
        }
        if (is_int($config['pause_updates_days'] ?? null) && $config['pause_updates_days'] > 0) {
            $add(self::WU_POLICY_ROOT, 'DeferQualityUpdatesPeriodInDays');
            $add(self::WU_POLICY_ROOT, 'DeferFeatureUpdatesPeriodInDays');
        }
        $source = strtolower(trim((string) ($config['update_source'] ?? '')));
        if ($source === 'wsus') {
            if (trim((string) ($config['wsus_server'] ?? '')) !== '') {
                $add(self::WU_POLICY_ROOT, 'WUServer', 'STRING');
                $add(self::WU_POLICY_ROOT, 'WUStatusServer', 'STRING');
            }
            $add(self::WU_POLICY_AU, 'UseWUServer');
            $add(self::WU_POLICY_ROOT, 'TargetGroupEnabled');
            if (trim((string) ($config['target_group'] ?? '')) !== '') {
                $add(self::WU_POLICY_ROOT, 'TargetGroup', 'STRING');
            }
            if (($config['block_internet_updates'] ?? false) === true) {
                $add(self::WU_POLICY_ROOT, 'DoNotConnectToWindowsUpdateInternetLocations');
            }
        } elseif ($source === 'microsoft') {
            $add(self::WU_POLICY_AU, 'UseWUServer');
            $add(self::WU_POLICY_ROOT, 'TargetGroupEnabled');
            $add(self::WU_POLICY_ROOT, 'DoNotConnectToWindowsUpdateInternetLocations');
        }

        return $values;
    }

    /**
     * The removal rule every windows_update policy got before 0.11.1: it forced "updates from Microsoft" (deleting a WSUS server
     * set elsewhere) and left the policy's own values (AUOptions, deferrals) on the PC. Stored removal profiles still hold it;
     * it is replaced by the rules derived from the policy.
     */
    private function isLegacyWindowsUpdateRemoval(array $config): bool
    {
        return $config == [
            'active_hours_start' => 8,
            'active_hours_end' => 17,
            'update_source' => 'microsoft',
            'enable_target_group' => false,
            'block_internet_updates' => false,
        ];
    }
}
