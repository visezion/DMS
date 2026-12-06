<?php

namespace App\Services\Lockdown;

use App\Models\Device;
use App\Models\Lockdown\AppControlReport;
use App\Models\Lockdown\LockdownRevision;
use Illuminate\Support\Facades\DB;

/**
 * The server-side audit-to-enforce gate (contract section 7, mirrored from the agent so the dashboard can say no first).
 *
 * A device is ready for enforce only when its own latest report shows: a DMS policy in place, audit running on the policy
 * content that is about to be enforced for at least `min_audit_hours`, a readable Code Integrity log, and no would-block
 * event for a DMS component. A device that never reported is not ready. The agent still decides on the machine.
 */
class EnforceReadiness
{
    public const REASONS = [
        'no_report' => 'This PC has not sent an application control report yet.',
        'stale_report' => 'The last report is too old to rely on.',
        'not_deployed' => 'The audit policy is not on this PC yet.',
        'audit_outdated' => 'The audit on this PC ran an older version of the policy. Let it audit the current version first.',
        'audit_period_not_met' => 'Audit has not run long enough on this PC.',
        'audit_events_unavailable' => 'The PC could not read its Code Integrity log, so there is no evidence.',
        'dms_component_would_block' => 'DMS itself would have been blocked on this PC. Fix this first, otherwise the PC could lose its management.',
        'dms_policy_missing' => 'The DMS policy is not present on this PC (removed or never deployed).',
        'kill_switch_active' => 'The kill switch was used on this PC. It needs a newer approval before it enforces again.',
    ];

    /**
     * @param  array<string,mixed>  $config  the rule config that would be enforced (audit config with its revision)
     * @return array{ready:bool,code:?string,reason:?string,audit_hours:?int,required_hours:int}
     */
    public function forDevice(Device|string $device, array $config, ?int $minRevision = null): array
    {
        $deviceId = $device instanceof Device ? $device->id : $device;
        $required = LockdownConfig::minAuditHours($config);
        $report = AppControlReport::query()->where('device_id', $deviceId)->first();

        return $this->evaluate($report, $config, $required, $minRevision ?? LockdownConfig::revision($config));
    }

    /**
     * The first revision of the current run of identical BASE content (contract section 7, point 4: only a base change
     * restarts the audit; supplemental allow rules do not). A device must have deployed at least this revision.
     *
     * @param  array<string,mixed>  $config
     */
    public function baseRevision(string $policyId, array $config): int
    {
        $head = LockdownConfig::baseContent($config);
        $earliest = LockdownConfig::revision($config);
        $rows = LockdownRevision::query()->where('policy_id', $policyId)->orderByDesc('revision')->get(['revision', 'config']);
        foreach ($rows as $row) {
            if (LockdownConfig::baseContent(is_array($row->config) ? $row->config : []) !== $head) {
                break;
            }
            $earliest = min($earliest, (int) $row->revision);
        }

        return $earliest;
    }

    /**
     * @param  array<string,mixed>  $config
     * @return array{ready:bool,code:?string,reason:?string,audit_hours:?int,required_hours:int}
     */
    public function evaluate(?AppControlReport $report, array $config, int $required, ?int $minRevision = null): array
    {
        $result = fn (?string $code, ?int $hours = null): array => [
            'ready' => $code === null,
            'code' => $code,
            'reason' => $code === null ? null : self::REASONS[$code],
            'audit_hours' => $hours,
            'required_hours' => $required,
        ];

        if ($report === null) {
            return $result('no_report');
        }
        $hours = $report->audit_hours;
        $maxAge = (int) config('lockdown.report_max_age_hours', 48);
        if ($report->collected_at === null || $report->collected_at->lt(now()->subHours($maxAge))) {
            return $result('stale_report', $hours);
        }
        if (! in_array($report->mode, ['audit', 'enforce'], true)) {
            return $result('not_deployed', $hours);
        }
        if (! $report->dms_policy_present) {
            return $result('dms_policy_missing', $hours);
        }
        if ($report->revision !== null && $report->revision < ($minRevision ?? LockdownConfig::revision($config))) {
            return $result('audit_outdated', $hours);
        }
        if ($report->mode === 'enforce') {
            // Already enforcing this content: only the DMS-component check still matters.
            return $report->dms_blocked > 0 ? $result('dms_component_would_block', $hours) : $result(null, $hours);
        }
        if (! $report->events_available) {
            return $result('audit_events_unavailable', $hours);
        }
        if ($report->dms_would_block > 0) {
            return $result('dms_component_would_block', $hours);
        }
        if ($hours === null || $hours < $required) {
            return $result('audit_period_not_met', $hours);
        }

        return $result(null, $hours);
    }

    /**
     * Readiness of every device a policy is assigned to (direct or through a group).
     *
     * @param  array<string,mixed>  $config
     * @return array{ready:bool,devices:list<array<string,mixed>>,ready_count:int,total:int}
     */
    public function forPolicy(string $policyId, array $config): array
    {
        $rows = [];
        $ready = 0;
        $minRevision = $this->baseRevision($policyId, $config);
        foreach (self::devicesOfPolicy($policyId) as $device) {
            $r = $this->forDevice($device, $config, $minRevision);
            $rows[] = ['device_id' => $device->id, 'hostname' => $device->hostname] + $r;
            $ready += $r['ready'] ? 1 : 0;
        }

        return ['ready' => $rows !== [] && $ready === count($rows), 'devices' => $rows, 'ready_count' => $ready, 'total' => count($rows)];
    }

    /**
     * @return \Illuminate\Support\Collection<int,Device>
     */
    public static function devicesOfPolicy(string $policyId): \Illuminate\Support\Collection
    {
        $versionIds = DB::table('policy_versions')->where('policy_id', $policyId)->pluck('id');
        $assignments = DB::table('policy_assignments')->whereIn('policy_version_id', $versionIds)->get(['target_type', 'target_id']);

        $deviceIds = $assignments->where('target_type', 'device')->pluck('target_id')->all();
        $groupIds = $assignments->where('target_type', 'group')->pluck('target_id')->all();
        if ($groupIds !== []) {
            $deviceIds = array_merge($deviceIds, DB::table('device_group_memberships')->whereIn('device_group_id', $groupIds)->pluck('device_id')->all());
        }

        return Device::query()->whereIn('id', array_values(array_unique($deviceIds)))->orderBy('hostname')->get();
    }
}
