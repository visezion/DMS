<?php

namespace App\Domain\Common;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\MaintenanceExecution;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Models\ProtectionEvent;
use App\Services\Protection\NativeDriverFacts;
use App\Services\Protection\ProtectionEventRecorder;
use App\Services\Protection\ProtectionSettings;
use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\ProtectionTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Turns the stored Workstation Protection data of one device into the plain facts the AI modules use
 * (risk scoring, assistant context, remediation preconditions).
 *
 * Sources, all read-only: `device_protection_states` (the last report), `protection_events` (when the current
 * status began), `maintenance_executions` (maintenance history) and, to know whether protection is expected, the
 * active policy assignments of the device. Nothing is inferred from anything else.
 *
 * Absence of data is not a finding: a device without a protection report returns null, so it carries no protection
 * metric and scores exactly as it did before the module existed. A device that is offline has no *current-state*
 * facts either (its last report may no longer be true); only the maintenance history is reported for it.
 */
class DeviceProtectionFactsBuilder
{
    /** Maintenance runs that count as a failure. */
    private const FAILED_STATUSES = [MaintenanceExecution::STATUS_FAILED, MaintenanceExecution::STATUS_TIMED_OUT];

    /** Finished maintenance runs (skipped and cancelled runs say nothing about success or failure). */
    private const FINISHED_STATUSES = [MaintenanceExecution::STATUS_COMPLETED, MaintenanceExecution::STATUS_FAILED, MaintenanceExecution::STATUS_TIMED_OUT];

    /** Initial modes of a protection policy that do not expect the device to be protected. */
    private const UNPROTECTED_INITIAL_MODES = ['thawed', 'thawed_locked', 'audit_only'];

    public function __construct(private readonly ProtectionSettings $settings)
    {
    }

    /**
     * @return array<string,mixed>|null null when the device never reported protection data
     */
    public function build(Device $device): ?array
    {
        $state = DeviceProtectionState::query()->where('device_id', $device->id)->first();
        if ($state === null || $state->reported_at === null) {
            return null;
        }

        $now = ProtectionTime::now();
        $offline = ProtectionStatus::isOffline($device->last_seen_at, $this->settings->offlineAfterMinutes(), $now);
        $effective = (string) ($state->effective_state ?: 'unknown');
        [$expected, $expectedReason] = $this->expectedProtected($device, $state);

        $facts = [
            'reported_at' => ProtectionTime::iso($state->reported_at),
            'fresh' => ! $offline,
            'display_status' => ProtectionStatus::deriveDisplayStatus(
                $offline,
                true,
                $effective,
                (bool) $state->restart_required,
                (bool) $state->has_critical_error,
                \App\Support\Protection\NativeEngineHealth::unhealthy($state->engine_installed, $state->engine_reachable, $state->active_provider, is_array($state->boot) ? $state->boot : null, $state->engine_problem_since),
            ),
            'last_reported_display_status' => (string) $state->display_status,
            'effective_state' => $effective,
            'requested_mode' => $state->requested_mode,
            'expected_protected' => $expected,
            'expected_reason' => $expectedReason,
            // Current-state facts: only meaningful while the device is online (otherwise unknown, never "bad").
            'status_minutes' => null,
            'overlay_status' => null,
            'overlay_used_percent' => null,
            'active_provider' => null,
            'native_failed_volumes' => [],
            'native_warnings' => [],
            'system_volume_not_ready' => false,
            'system_volume_not_ready_reasons' => [],
            'error_codes' => [],
            'state_not_durable' => false,
            'engine_installed' => null,
            'engine_reachable' => null,
            'provider_unsupported' => false,
            'restart_required' => false,
            'restart_minutes' => null,
            'maintenance_failures' => 0,
            'maintenance_last_failure_at' => null,
        ];

        if (! $offline) {
            $errorCodes = $this->errorCodes($state);
            $facts['status_minutes'] = $this->minutesSince($this->statusSince($device, $state), $now);
            $native = NativeDriverFacts::summarize($state->active_provider, $state->providers, $state->volumes, $state->overlay, $state->desired_config, $state->persistent_spaces);
            $facts['active_provider'] = $state->active_provider;
            $facts['native_failed_volumes'] = $native['failed_volumes'];
            $facts['native_warnings'] = array_values(array_map(fn (array $w) => $w['code'], $native['warnings']));
            // The worst of the device overlay and every per-volume overlay: one exhausted volume is an exhausted overlay.
            $facts['overlay_status'] = in_array($native['worst_overlay_status'], ['critical', 'exhausted'], true)
                ? $native['worst_overlay_status']
                : $state->overlay_status;
            $facts['system_volume_not_ready'] = $native['system_volume_not_ready'];
            $facts['system_volume_not_ready_reasons'] = $native['readiness_problems'];
            $facts['overlay_used_percent'] = $this->overlayUsedPercent($state);
            $facts['error_codes'] = $errorCodes;
            $facts['state_not_durable'] = in_array('state_not_durable', $errorCodes, true);
            $facts['engine_installed'] = $state->engine_installed;
            $facts['engine_reachable'] = $state->engine_reachable;
            $facts['provider_unsupported'] = $effective === 'unsupported';
            $facts['restart_required'] = (bool) $state->restart_required;
            if ($state->restart_required) {
                $facts['restart_minutes'] = $this->minutesSince($this->restartRequiredSince($device, $state), $now);
            }
        }

        $failures = $this->maintenanceFailures($device, $now);
        $facts['maintenance_failures'] = $failures['count'];
        $facts['maintenance_last_failure_at'] = $failures['last_at'];

        return $facts;
    }

    /**
     * Whether protection is expected on the device, and why: the engine's requested mode is `frozen`, or an active
     * `workstation_protection` policy that does not start the device thawed is assigned to it (directly or through
     * a group). An operator in emergency recovery is never "expected" to be protected.
     *
     * @return array{0:bool,1:?string}
     */
    public function expectedProtected(Device $device, ?DeviceProtectionState $state = null): array
    {
        $state ??= DeviceProtectionState::query()->where('device_id', $device->id)->first();
        $mode = $state?->requested_mode;

        if ($mode === 'emergency_recovery') {
            return [false, null];
        }
        if ($mode === 'frozen') {
            return [true, 'requested_mode_frozen'];
        }
        if ($this->activeProtectionPolicyAssigned($device)) {
            return [true, 'protection_policy'];
        }

        return [false, null];
    }

    private function activeProtectionPolicyAssigned(Device $device): bool
    {
        $groupIds = DB::table('device_group_memberships')->where('device_id', $device->id)->pluck('device_group_id')->all();

        $versionIds = DB::table('policy_assignments')
            ->where(function ($query) use ($device, $groupIds): void {
                $query->where(fn ($q) => $q->where('target_type', 'device')->where('target_id', $device->id));
                if ($groupIds !== []) {
                    $query->orWhere(fn ($q) => $q->where('target_type', 'group')->whereIn('target_id', $groupIds));
                }
            })
            ->pluck('policy_version_id')
            ->unique()
            ->all();
        if ($versionIds === []) {
            return false;
        }

        $activeVersionIds = PolicyVersion::query()->where('status', 'active')->whereIn('id', $versionIds)->pluck('id')->all();
        if ($activeVersionIds === []) {
            return false;
        }

        return PolicyRule::query()
            ->whereIn('policy_version_id', $activeVersionIds)
            ->where('rule_type', 'workstation_protection')
            ->get()
            ->contains(function (PolicyRule $rule): bool {
                $mode = is_array($rule->rule_config) ? ($rule->rule_config['initial_mode'] ?? null) : null;

                return ! is_string($mode) || ! in_array($mode, self::UNPROTECTED_INITIAL_MODES, true);
            });
    }

    /**
     * When the last reported display status began: the most recent `display_status_changed` event that moved the
     * device to it, else the first report (when it already had that status), else the first time a row was stored.
     * When the newest transition on record leads somewhere else (history pruned), the history does not describe the
     * current status and the row's creation time is the honest lower bound.
     */
    private function statusSince(Device $device, DeviceProtectionState $state): ?CarbonInterface
    {
        $status = (string) $state->display_status;

        $events = ProtectionEvent::query()
            ->where('device_id', $device->id)
            ->whereIn('type', [ProtectionEventRecorder::TYPE_DISPLAY_STATUS_CHANGED, ProtectionEventRecorder::TYPE_FIRST_REPORT])
            ->orderByDesc('occurred_at')
            ->limit(100)
            ->get();

        foreach ($events as $event) {
            $details = is_array($event->details) ? $event->details : [];
            $isFirstReport = $event->type === ProtectionEventRecorder::TYPE_FIRST_REPORT;
            $to = $isFirstReport ? ($details['display_status'] ?? null) : ($details['to'] ?? null);

            if ($to === $status) {
                return $event->occurred_at;
            }
            if (! $isFirstReport) {
                return $state->created_at;
            }
        }

        return $state->created_at;
    }

    /**
     * When the current "restart required" condition began: the newest `restart_required_changed` event, when it set
     * the flag; otherwise the row's creation time.
     */
    private function restartRequiredSince(Device $device, DeviceProtectionState $state): ?CarbonInterface
    {
        $event = ProtectionEvent::query()
            ->where('device_id', $device->id)
            ->where('type', ProtectionEventRecorder::TYPE_RESTART_REQUIRED_CHANGED)
            ->orderByDesc('occurred_at')
            ->first();

        $details = is_array($event?->details) ? $event->details : [];

        return $event !== null && ($details['to'] ?? null) === true ? $event->occurred_at : $state->created_at;
    }

    /**
     * Consecutive failed/timed-out maintenance runs, newest first, within the look-back window. A successful run
     * ends the streak: the device has recovered.
     *
     * @return array{count:int,last_at:?string}
     */
    private function maintenanceFailures(Device $device, CarbonInterface $now): array
    {
        $days = max(1, (int) config('dms.protection_risk.maintenance_failure_window_days', 14));

        $runs = MaintenanceExecution::query()
            ->where('device_id', $device->id)
            ->whereIn('status', self::FINISHED_STATUSES)
            ->where('window_start', '>=', $now->copy()->subDays($days))
            ->orderByDesc('window_start')
            ->limit(25)
            ->get(['status', 'window_start', 'finished_at']);

        $count = 0;
        $lastAt = null;
        foreach ($runs as $run) {
            if (! in_array($run->status, self::FAILED_STATUSES, true)) {
                break;
            }
            $count++;
            $lastAt ??= ProtectionTime::iso($run->finished_at ?? $run->window_start);
        }

        return ['count' => $count, 'last_at' => $lastAt];
    }

    /**
     * @return list<string>
     */
    private function errorCodes(DeviceProtectionState $state): array
    {
        $codes = [];
        foreach ((array) $state->errors as $error) {
            $code = is_array($error) ? ($error['code'] ?? null) : null;
            if (is_string($code) && $code !== '') {
                $codes[] = $code;
            }
        }

        return array_slice(array_values(array_unique($codes)), 0, 20);
    }

    private function overlayUsedPercent(DeviceProtectionState $state): ?float
    {
        $max = $state->overlay_max_mb;
        $used = $state->overlay_used_mb;

        return $max !== null && $used !== null && (float) $max > 0 ? round((float) $used / (float) $max * 100, 1) : null;
    }

    private function minutesSince(?CarbonInterface $since, CarbonInterface $now): ?int
    {
        return $since === null ? null : max(0, intdiv($now->getTimestamp() - $since->getTimestamp(), 60));
    }
}
