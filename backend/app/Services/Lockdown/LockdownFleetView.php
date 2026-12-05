<?php

namespace App\Services\Lockdown;

use App\Models\Device;
use App\Models\Lockdown\AppControlObservation;
use App\Models\Lockdown\AppControlReport;
use App\Models\Lockdown\LockdownApproval;
use App\Models\Lockdown\LockdownKillSwitchEvent;
use App\Models\Lockdown\LockdownRevision;
use App\Models\Policy;
use Illuminate\Support\Collection;

/**
 * Read models for the Lockdown pages: per-device mode and audit progress, the apps the fleet would have blocked, the
 * "ready to enforce" list. Plain arrays, no HTML.
 */
class LockdownFleetView
{
    public function __construct(private readonly LockdownPolicyService $policies, private readonly EnforceReadiness $readiness)
    {
    }

    /**
     * One row per device that has a lockdown policy or sent a report.
     *
     * @return list<array<string,mixed>>
     */
    public function devices(): array
    {
        $reports = AppControlReport::query()->get()->keyBy('device_id');
        $rows = [];
        $seen = [];

        foreach ($this->policies->appControlPolicies() as $policy) {
            $cur = $this->policies->current($policy);
            $config = $cur['config'];
            $minRevision = $this->readiness->baseRevision($policy->id, $config);
            foreach (EnforceReadiness::devicesOfPolicy($policy->id) as $device) {
                $seen[$device->id] = true;
                $rows[] = $this->row($device, $reports->get($device->id), $policy, $config, $minRevision);
            }
        }
        foreach ($reports as $deviceId => $report) {
            if (isset($seen[$deviceId])) {
                continue;
            }
            $device = Device::query()->find($deviceId);
            if ($device !== null) {
                $rows[] = $this->row($device, $report, null, [], 1);
            }
        }

        usort($rows, fn (array $a, array $b) => strcasecmp((string) $a['hostname'], (string) $b['hostname']));

        return $rows;
    }

    /**
     * @param  array<string,mixed>  $config
     * @return array<string,mixed>
     */
    public function row(Device $device, ?AppControlReport $report, ?Policy $policy, array $config, int $minRevision): array
    {
        $wanted = $policy === null ? null : LockdownConfig::mode($config);
        $required = $policy === null ? LockdownConfig::DEFAULT_MIN_AUDIT_HOURS : LockdownConfig::minAuditHours($config);
        $gate = $policy === null ? null : $this->readiness->forDevice($device, array_merge($config, ['mode' => 'audit']), $minRevision);
        $mode = $report?->mode ?? 'none';
        $killSwitch = LockdownKillSwitchEvent::query()->where('device_id', $device->id)->latest('created_at')->first();

        return [
            'device_id' => $device->id,
            'hostname' => $device->hostname,
            'policy_id' => $policy?->id,
            'policy_name' => $policy?->name,
            'wanted_mode' => $wanted,
            'mode' => $mode,
            'audit_hours' => $report?->audit_hours,
            'required_hours' => $required,
            'progress' => $report?->audit_hours === null ? 0 : (int) min(100, round($report->audit_hours / max(1, $required) * 100)),
            'would_block' => (int) ($report?->would_block_total ?? 0),
            'blocked' => (int) ($report?->blocked_total ?? 0),
            'dms_would_block' => (int) ($report?->dms_would_block ?? 0),
            'dms_blocked' => (int) ($report?->dms_blocked ?? 0),
            'reboot_required' => (bool) ($report?->reboot_required ?? false),
            'reported_at' => $report?->collected_at,
            'gate' => $gate,
            'ready' => $gate !== null && $gate['ready'] && $mode === 'audit',
            'drift' => $report !== null && $wanted !== null && ! $report->dms_policy_present && $report->mode === 'none',
            'last_refusal' => $report?->last_refusal,
            'last_message' => $report?->last_message,
            'kill_switch_at' => $killSwitch?->created_at,
        ];
    }

    /**
     * The files the fleet would have blocked (or blocked), grouped by fingerprint (or file when there is none),
     * with the ones an organisation rule already allows removed. Most devices first.
     *
     * @return list<array<string,mixed>>
     */
    public function topApps(int $limit = 40): array
    {
        $allowedHashes = [];
        $allowedPaths = [];
        $policyByDevice = [];
        foreach ($this->policies->appControlPolicies() as $policy) {
            $config = $this->policies->current($policy)['config'];
            foreach ((array) ($config['allow_hashes'] ?? []) as $row) {
                if (is_array($row) && isset($row['sha256'])) {
                    $allowedHashes[strtoupper((string) $row['sha256'])] = true;
                }
            }
            foreach ((array) ($config['allow_paths'] ?? []) as $path) {
                $allowedPaths[] = strtolower((string) $path);
            }
            foreach (EnforceReadiness::devicesOfPolicy($policy->id) as $device) {
                $policyByDevice[$device->id] = $policy;
            }
        }

        $hostnames = Device::query()->pluck('hostname', 'id');
        $groups = [];
        foreach (AppControlObservation::query()->orderByDesc('last_seen_at')->limit(5000)->get() as $obs) {
            if ($obs->would_block + $obs->blocked === 0) {
                continue;
            }
            if ($obs->sha256 !== null && isset($allowedHashes[strtoupper($obs->sha256)])) {
                continue;
            }
            if ($this->pathAllowed($obs->file, $allowedPaths)) {
                continue;
            }
            $g = &$groups[$obs->file_key];
            $g ??= [
                'key' => $obs->file_key,
                'file' => $obs->file,
                'name' => $this->baseName($obs->file),
                'sha256' => $obs->sha256,
                'process' => $obs->process,
                'would_block' => 0,
                'blocked' => 0,
                'dms_component' => false,
                'devices' => [],
                'policy_ids' => [],
                'last_seen' => null,
            ];
            $g['would_block'] += $obs->would_block;
            $g['blocked'] += $obs->blocked;
            $g['dms_component'] = $g['dms_component'] || $obs->dms_component;
            $g['devices'][$obs->device_id] = (string) ($hostnames[$obs->device_id] ?? 'unknown PC');
            if (isset($policyByDevice[$obs->device_id])) {
                $g['policy_ids'][$policyByDevice[$obs->device_id]->id] = $policyByDevice[$obs->device_id]->name;
            }
            if ($obs->last_seen_at !== null && ($g['last_seen'] === null || $obs->last_seen_at->gt($g['last_seen']))) {
                $g['last_seen'] = $obs->last_seen_at;
            }
            unset($g);
        }

        $rows = array_values($groups);
        foreach ($rows as &$row) {
            $row['device_count'] = count($row['devices']);
            $row['device_names'] = array_slice(array_values($row['devices']), 0, 3);
            $folder = $this->folderRule($row['file']);
            $row['folder_rule'] = $folder['rule'];
            $row['folder_problem'] = $folder['problem'];
            $row['can_allow_hash'] = $row['sha256'] !== null && ! $row['dms_component'];
            $row['can_allow_folder'] = $folder['rule'] !== null && ! $row['dms_component'];
        }
        unset($row);

        usort($rows, fn (array $a, array $b) => [$b['device_count'], $b['would_block'] + $b['blocked']] <=> [$a['device_count'], $a['would_block'] + $a['blocked']]);

        return array_slice($rows, 0, $limit);
    }

    /**
     * Policies with the verdict of the audit-to-enforce gate.
     *
     * @return list<array<string,mixed>>
     */
    public function policyCards(): array
    {
        $cards = [];
        foreach ($this->policies->appControlPolicies() as $policy) {
            $cur = $this->policies->current($policy);
            $config = $cur['config'];
            $mode = LockdownConfig::mode($config);
            $gate = $this->readiness->forPolicy($policy->id, array_merge($config, ['mode' => 'audit']));
            $pending = LockdownApproval::query()->where('policy_id', $policy->id)->where('status', 'pending')->where('expires_at', '>', now())->latest('created_at')->first();
            $cards[] = [
                'policy' => $policy,
                'config' => $config,
                'mode' => $mode,
                'revision' => LockdownConfig::revision($config),
                'version_number' => (int) $cur['version']->version_number,
                'required_hours' => LockdownConfig::minAuditHours($config),
                'gate' => $gate,
                'pending' => $pending,
                'allow_hash_count' => count((array) ($config['allow_hashes'] ?? [])),
                'allow_path_count' => count((array) ($config['allow_paths'] ?? [])),
                'ready_to_enforce' => $mode === 'audit' && $gate['ready'] && $pending === null,
            ];
        }

        return $cards;
    }

    /**
     * @return Collection<int,LockdownApproval>
     */
    public function pendingApprovals(): Collection
    {
        return LockdownApproval::query()->where('status', 'pending')->where('expires_at', '>', now())->orderBy('created_at')->get();
    }

    /**
     * @return array<string,mixed>
     */
    public function deviceSummary(Device $device): array
    {
        $report = AppControlReport::query()->where('device_id', $device->id)->first();
        $policy = $this->policies->policyForDevice($device->id);
        $config = $policy === null ? [] : $this->policies->current($policy)['config'];
        $min = $policy === null ? 1 : $this->readiness->baseRevision($policy->id, $config);

        return [
            'row' => $this->row($device, $report, $policy, $config, $min),
            'report' => $report,
            'policy' => $policy,
            'config' => $config,
            'revisions' => $policy === null ? collect() : LockdownRevision::query()->where('policy_id', $policy->id)->orderByDesc('revision')->limit(10)->get(),
            'kill_switches' => LockdownKillSwitchEvent::query()->where('device_id', $device->id)->latest('created_at')->limit(10)->get(),
        ];
    }

    /**
     * @param  list<string>  $allowedPaths  lower-case path rules
     */
    private function pathAllowed(string $file, array $allowedPaths): bool
    {
        $lower = strtolower($file);
        foreach ($allowedPaths as $rule) {
            if (str_ends_with($rule, '*') ? str_starts_with($lower, rtrim($rule, '*')) : $lower === $rule) {
                return true;
            }
        }

        return false;
    }

    private function baseName(string $file): string
    {
        $pos = strrpos($file, '\\');

        return $pos === false ? $file : substr($file, $pos + 1);
    }

    /**
     * @return array{rule:?string,problem:?string}
     */
    private function folderRule(string $file): array
    {
        $pos = strrpos($file, '\\');
        if ($pos === false) {
            return ['rule' => null, 'problem' => 'The report does not give a full path.'];
        }
        $rule = substr($file, 0, $pos).'\\*';
        $problem = AppControlRuleValidator::pathProblem($rule);

        return $problem === null ? ['rule' => $rule, 'problem' => null] : ['rule' => null, 'problem' => $problem];
    }
}
