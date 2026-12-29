<?php

namespace App\Services\Protection;

use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\MaintenanceExecution;
use App\Models\MaintenanceSchedule;
use App\Models\ProtectionBlackoutPeriod;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEngineRelease;
use App\Models\ProtectionEvent;
use App\Models\ProtectionRecoveryOperation;
use App\Support\Protection\NativeEngineHealth;
use App\Support\Protection\PlainStatus;
use App\Support\Protection\ProtectionProviders;

/**
 * The single place that shapes protection data for API responses and UI pages. Every method builds
 * its output from an explicit allow-list of fields, so secrets (recovery key material, the console
 * password hash, raw challenges) can never leak through a model that gains a column later.
 */
final class ProtectionPresenter
{
    /**
     * Payload fields that protection jobs carry for the device only.
     *
     * @var list<string>
     */
    private const SECRET_JOB_PAYLOAD_KEYS = ['password_hash'];

    /**
     * A job payload as the generic job pages and the jobs API show it. The console password hash of a
     * protection_set_local_password job is replaced; every other payload is returned unchanged.
     */
    public static function jobPayload(?string $jobType, mixed $payload): mixed
    {
        if (is_array($payload) && \App\Services\Network\NetworkRules::isNetworkJobType($jobType)) {
            return \App\Services\Network\NetworkJobs::redact($payload); // SNMP credentials never show on the job pages
        }
        if (! is_array($payload) || ! ProtectionActionCatalog::isProtectionJobType($jobType)) {
            return $payload;
        }

        foreach (self::SECRET_JOB_PAYLOAD_KEYS as $key) {
            if (array_key_exists($key, $payload)) {
                $payload[$key] = '[redacted]';
            }
        }

        return $payload;
    }

    /**
     * Compact device row for lists. $row is a stdClass/array from ProtectionDeviceQuery.
     *
     * @param  object|array<string,mixed>  $row
     * @return array<string,mixed>
     */
    public static function deviceRow(object|array $row): array
    {
        $row = (object) $row;
        $maxMb = isset($row->overlay_max_mb) ? (float) $row->overlay_max_mb : null;
        $usedMb = isset($row->overlay_used_mb) ? (float) $row->overlay_used_mb : null;

        return [
            'device_id' => $row->id,
            'hostname' => $row->hostname,
            'os_name' => $row->os_name,
            'os_version' => $row->os_version,
            'agent_version' => $row->agent_version,
            'last_seen_at' => ProtectionTime::iso($row->last_seen_at),
            'display_status' => $row->effective_display_status,
            'display_label' => ProtectionStatus::DISPLAY_LABELS[$row->effective_display_status] ?? 'Unknown',
            'last_reported_display_status' => $row->display_status ?? null,
            'effective_state' => $row->effective_state ?? null,
            'requested_mode' => $row->requested_mode ?? null,
            'restart_required' => (bool) ($row->restart_required ?? false),
            'thaw_restarts_remaining' => isset($row->thaw_restarts_remaining) ? (int) $row->thaw_restarts_remaining : null,
            'engine' => [
                'installed' => isset($row->engine_installed) ? (bool) $row->engine_installed : null,
                'reachable' => isset($row->engine_reachable) ? (bool) $row->engine_reachable : null,
                'version' => $row->engine_version ?? null,
            ],
            'active_provider' => $row->active_provider ?? null,
            'protection_capable' => (bool) ($row->protection_capable ?? false),
            // The Windows edition has Microsoft UWF: the UWF actions are only offered for these PCs.
            'uwf_edition' => \App\Support\Protection\UwfBaseline::editionSupports($row->active_provider ?? null, self::decodeJson($row->providers ?? null)),
            'overlay' => [
                'status' => $row->overlay_status ?? null,
                'used_mb' => $usedMb,
                'max_mb' => $maxMb,
                'used_percent' => $maxMb !== null && $maxMb > 0 && $usedMb !== null ? round($usedMb / $maxMb * 100, 1) : null,
            ],
            // Overview wording: "Ready for DMS Native Protection" for an unsupported PC that can install it, and a note for a protected PC whose engine is down.
            'native_ready' => ($row->effective_display_status ?? null) === 'unsupported' && PlainStatus::nativeReady(
                isset($row->engine_installed) ? (bool) $row->engine_installed : null,
                self::decodeJson($row->providers ?? null),
                $row->active_provider ?? null,
                self::decodeJson($row->boot ?? null),
            ),
            'engine_health' => NativeEngineHealth::problem(
                isset($row->engine_installed) ? (bool) $row->engine_installed : null,
                isset($row->engine_reachable) ? (bool) $row->engine_reachable : null,
                $row->active_provider ?? null,
                self::decodeJson($row->boot ?? null),
                $row->engine_problem_since ?? null,
            ),
            'native_driver' => self::nativeRow($row),
            'provider_summary' => self::providerRow($row),
            'maintenance_phase' => $row->maintenance_phase ?? null,
            'recovery_key_available' => ! empty($row->recovery_key_id),
            'reported_at' => ProtectionTime::iso($row->reported_at ?? null),
            'collected_at' => ProtectionTime::iso($row->collected_at ?? null),
        ];
    }

    private static function decodeJson(mixed $value): ?array
    {
        return is_array($value) ? $value : (is_string($value) && $value !== '' ? (json_decode($value, true) ?: null) : null);
    }

    /**
     * Generic per-provider summary for list rows: the provider's catalog name and stability plus the provider's own compact facts
     * (kernel driver facts for `native`, boot facts for `vhdx`). Null when the device reports no active provider.
     *
     * @return array<string,mixed>|null
     */
    private static function providerRow(object $row): ?array
    {
        $id = $row->active_provider ?? null;
        if (! is_string($id) || $id === '') {
            return null;
        }
        $decode = static fn (mixed $value): ?array => is_array($value) ? $value : (is_string($value) && $value !== '' ? (json_decode($value, true) ?: null) : null);
        $summary = null;
        if ($id === ProtectionProviders::VHDX) {
            $summary = VhdxProviderFacts::rowSummary(VhdxProviderFacts::summarize($id, $decode($row->providers ?? null), $decode($row->boot ?? null), null, $decode($row->desired_config ?? null)));
        }

        return [
            'id' => $id,
            'label' => ProtectionProviders::label($id),
            'stability' => ProtectionProviders::stability($id),
            'stability_tone' => ProtectionProviders::stabilityTone($id),
            'summary' => $summary,
        ];
    }

    /**
     * Compact native-driver summary for list rows; null when the device neither uses nor reports the native provider.
     *
     * @return array<string,mixed>|null
     */
    private static function nativeRow(object $row): ?array
    {
        $decode = static fn (mixed $value): ?array => is_array($value) ? $value : (is_string($value) && $value !== '' ? (json_decode($value, true) ?: null) : null);
        $summary = NativeDriverFacts::summarize(
            $row->active_provider ?? null,
            $decode($row->providers ?? null),
            $decode($row->volumes ?? null),
            null,
            $decode($row->desired_config ?? null),
        );
        if (! $summary['present'] && ! $summary['active']) {
            return null;
        }

        return [
            'active' => $summary['active'],
            'driver_version' => $summary['driver_version'],
            'protocol_version' => $summary['protocol_version'],
            'test_signing' => $summary['test_signing'],
            'control_device' => $summary['control_device'],
            'attach_failures' => $summary['attach_failures'],
            'attached_volumes' => $summary['attached_volumes'],
            'failed_volumes' => $summary['failed_volumes'],
            'worst_overlay_status' => $summary['worst_overlay_status'],
            'system_volume_protected' => $summary['system_volume_protected'],
            'system_volume_not_ready' => $summary['system_volume_not_ready'],
            'warnings' => $summary['warnings'],
        ];
    }

    /**
     * Full protection state of one device (never includes recovery secrets).
     *
     * @return array<string,mixed>
     */
    public static function state(?DeviceProtectionState $state, string $effectiveDisplayStatus): array
    {
        if ($state === null) {
            return [
                'reported' => false,
                'display_status' => $effectiveDisplayStatus,
                'display_label' => ProtectionStatus::DISPLAY_LABELS[$effectiveDisplayStatus] ?? 'Unknown',
            ];
        }

        return [
            'reported' => $state->reported_at !== null,
            'display_status' => $effectiveDisplayStatus,
            'display_label' => ProtectionStatus::DISPLAY_LABELS[$effectiveDisplayStatus] ?? 'Unknown',
            'last_reported_display_status' => $state->display_status,
            'effective_state' => $state->effective_state,
            'requested_mode' => $state->requested_mode,
            'restart_required' => (bool) $state->restart_required,
            'pending' => $state->pending,
            'thaw_restarts_remaining' => $state->thaw_restarts_remaining,
            'source' => $state->source,
            'schema' => $state->schema_version,
            'engine' => [
                'installed' => $state->engine_installed,
                'reachable' => $state->engine_reachable,
                'version' => $state->engine_version,
                'api_version' => $state->engine_api_version,
                'install_id' => $state->engine_install_id,
                'operating_mode' => $state->engine_operating_mode,
            ],
            'active_provider' => $state->active_provider,
            'providers' => $state->providers ?? [],
            'protection_capable' => (bool) $state->protection_capable,
            'maintenance' => $state->maintenance,
            'volumes' => $state->volumes ?? [],
            'native_driver' => NativeDriverFacts::summarize($state->active_provider, $state->providers, $state->volumes, $state->overlay, $state->desired_config, $state->persistent_spaces),
            'provider_label' => ProtectionProviders::label($state->active_provider),
            'provider_stability' => ProtectionProviders::stability($state->active_provider),
            'vhdx' => VhdxProviderFacts::summarize($state->active_provider, $state->providers, $state->boot, $state->errors, $state->desired_config),
            'boot' => $state->boot,
            // Non-null when the PC says it is protected but its engine is not running (DMS Native Protection only).
            'engine_service_start' => NativeEngineHealth::serviceStart(is_array($state->errors) ? $state->errors : null),
            'engine_health' => NativeEngineHealth::problem($state->engine_installed, $state->engine_reachable, $state->active_provider, is_array($state->boot) ? $state->boot : null, $state->engine_problem_since),
            'overlay' => $state->overlay,
            'exclusions' => $state->exclusions ?? ['files' => [], 'registry' => []],
            'persistent_spaces' => $state->persistent_spaces ?? [],
            'compatibility' => $state->compatibility,
            'errors' => $state->errors ?? [],
            'state_revision' => $state->state_revision,
            'collected_at' => ProtectionTime::iso($state->collected_at),
            'reported_at' => ProtectionTime::iso($state->reported_at),
            'last_report_channel' => $state->last_report_channel,
            'desired_config' => $state->desired_config,
            'recovery_key' => [
                'available' => $state->hasRecoveryKey(),
                'key_id' => $state->recovery_key_id,
                'received_at' => ProtectionTime::iso($state->recovery_key_received_at),
            ],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public static function event(ProtectionEvent $event, ?string $hostname = null): array
    {
        return [
            'id' => $event->id,
            'device_id' => $event->device_id,
            'hostname' => $hostname,
            'type' => $event->type,
            'severity' => $event->severity,
            'source' => $event->source,
            'message' => $event->message,
            'details' => $event->details,
            'occurred_at' => ProtectionTime::iso($event->occurred_at),
            'received_at' => ProtectionTime::iso($event->received_at),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public static function command(ProtectionCommand $command, ?string $hostname = null, ?ApprovalRequest $approval = null): array
    {
        return [
            'id' => $command->id,
            'batch_id' => $command->batch_id,
            'device_id' => $command->device_id,
            'hostname' => $hostname,
            'relay_device_id' => $command->relay_device_id,
            'action' => $command->action,
            'job_type' => $command->job_type,
            'params' => $command->params,
            'reason' => $command->reason,
            'origin' => $command->origin,
            'requested_by' => $command->requested_by,
            'idempotency_key' => $command->idempotency_key,
            'status' => $command->status,
            'expires_at' => ProtectionTime::iso($command->expires_at),
            'approval' => $approval !== null ? self::approval($approval) : ($command->approval_request_id !== null ? ['id' => $command->approval_request_id] : null),
            'job_id' => $command->job_id,
            'job_run_id' => $command->job_run_id,
            'dispatched_at' => ProtectionTime::iso($command->dispatched_at),
            'acked_at' => ProtectionTime::iso($command->acked_at),
            'finished_at' => ProtectionTime::iso($command->finished_at),
            'result_status' => $command->result_status,
            'error_code' => $command->error_code,
            'result_summary' => $command->result_summary,
            'created_at' => ProtectionTime::iso($command->created_at),
            'updated_at' => ProtectionTime::iso($command->updated_at),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public static function approval(ApprovalRequest $approval): array
    {
        return [
            'id' => $approval->id,
            'status' => $approval->status,
            'risk_level' => $approval->risk_level,
            'required_permission' => $approval->required_role,
            'reason' => $approval->reason,
            'requested_by' => $approval->requested_by,
            'decided_by' => $approval->decided_by,
            'decided_at' => ProtectionTime::iso($approval->decided_at),
            'decision_note' => $approval->decision_note,
            'expires_at' => ProtectionTime::iso($approval->expires_at),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public static function schedule(MaintenanceSchedule $schedule, ?string $targetName = null): array
    {
        return [
            'id' => $schedule->id,
            'name' => $schedule->name,
            'description' => $schedule->description,
            'target' => ['type' => $schedule->target_type, 'id' => $schedule->target_id, 'name' => $targetName],
            'recurrence' => [
                'type' => $schedule->recurrence_type,
                'interval' => $schedule->recurrence_interval,
                'weekdays' => $schedule->weekdays,
                'day_of_month' => $schedule->day_of_month,
                'start_date' => $schedule->start_date instanceof \DateTimeInterface ? $schedule->start_date->format('Y-m-d') : (string) $schedule->start_date,
                'end_date' => $schedule->end_date instanceof \DateTimeInterface ? $schedule->end_date->format('Y-m-d') : $schedule->end_date,
            ],
            'local_start_time' => $schedule->local_start_time,
            'timezone' => $schedule->timezone,
            'duration_minutes' => $schedule->duration_minutes,
            'tasks' => $schedule->tasks,
            'require_no_users' => (bool) $schedule->require_no_users,
            'lock_users' => (bool) $schedule->lock_users,
            'on_failure' => $schedule->on_failure,
            'restart_delay_seconds' => $schedule->restart_delay_seconds,
            'notify' => $schedule->notify,
            'max_concurrency' => $schedule->max_concurrency,
            'enabled' => (bool) $schedule->enabled,
            'next_run_at' => ProtectionTime::iso($schedule->next_run_at),
            'last_run_at' => ProtectionTime::iso($schedule->last_run_at),
            'last_run_status' => $schedule->last_run_status,
            'created_by' => $schedule->created_by,
            'created_at' => ProtectionTime::iso($schedule->created_at),
            'updated_at' => ProtectionTime::iso($schedule->updated_at),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public static function execution(MaintenanceExecution $execution, ?string $hostname = null, ?string $scheduleName = null): array
    {
        return [
            'id' => $execution->id,
            'schedule_id' => $execution->schedule_id,
            'schedule_name' => $scheduleName,
            'device_id' => $execution->device_id,
            'hostname' => $hostname,
            'maintenance_id' => $execution->maintenance_id,
            'protection_command_id' => $execution->protection_command_id,
            'window_start' => ProtectionTime::iso($execution->window_start),
            'window_end' => ProtectionTime::iso($execution->window_end),
            'phase' => $execution->phase,
            'status' => $execution->status,
            'outcome' => $execution->outcome,
            'started_at' => ProtectionTime::iso($execution->started_at),
            'finished_at' => ProtectionTime::iso($execution->finished_at),
            'details' => $execution->details,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public static function blackout(ProtectionBlackoutPeriod $blackout, ?string $targetName = null): array
    {
        return [
            'id' => $blackout->id,
            'name' => $blackout->name,
            'starts_at' => ProtectionTime::iso($blackout->starts_at),
            'ends_at' => ProtectionTime::iso($blackout->ends_at),
            'target' => ['type' => $blackout->target_type, 'id' => $blackout->target_id, 'name' => $targetName],
            'reason' => $blackout->reason,
            'enabled' => (bool) $blackout->enabled,
            'created_by' => $blackout->created_by,
            'created_at' => ProtectionTime::iso($blackout->created_at),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public static function release(ProtectionEngineRelease $release): array
    {
        return [
            'id' => $release->id,
            'version' => $release->version,
            'channel' => $release->channel,
            'platform' => $release->platform,
            'file_name' => $release->file_name,
            'size_bytes' => (int) $release->size_bytes,
            'sha256' => $release->sha256,
            'driver' => self::releaseDriver($release),
            'notes' => $release->notes,
            'status' => $release->status,
            'uploaded_by' => $release->uploaded_by,
            'activated_at' => ProtectionTime::iso($release->activated_at),
            'created_at' => ProtectionTime::iso($release->created_at),
        ];
    }

    /**
     * Kernel driver bundled in an engine release (`driver/driver.json`), or null when the zip carries none.
     *
     * @return array{version:?string,protocol_version:?int,signing:?string,sys_sha256:?string,capabilities:list<string>,test_signed:bool}|null
     */
    public static function releaseDriver(ProtectionEngineRelease $release): ?array
    {
        if (empty($release->driver_version) && empty($release->driver_signing)) {
            return null;
        }

        return [
            'version' => $release->driver_version,
            'protocol_version' => $release->driver_protocol_version !== null ? (int) $release->driver_protocol_version : null,
            'signing' => $release->driver_signing,
            'sys_sha256' => $release->driver_sys_sha256,
            'capabilities' => array_values((array) ($release->driver_capabilities ?? [])),
            // Anything other than an explicit production signing is treated as lab-only.
            'test_signed' => $release->driver_signing !== 'production',
        ];
    }

    /**
     * Recovery operation: only the last three challenge digits, never the full challenge or any code.
     *
     * @return array<string,mixed>
     */
    public static function recoveryOperation(ProtectionRecoveryOperation $operation): array
    {
        return [
            'id' => $operation->id,
            'device_id' => $operation->device_id,
            'hostname' => $operation->device_hostname,
            'purpose' => $operation->purpose,
            'challenge_last3' => $operation->challenge_last3,
            'reason' => $operation->reason,
            'status' => $operation->status,
            'requested_by' => $operation->requested_by,
            'approved_by' => $operation->approved_by,
            'approval_request_id' => $operation->approval_request_id,
            'issued_at' => ProtectionTime::iso($operation->issued_at),
            'expires_at' => ProtectionTime::iso($operation->expires_at),
            'created_at' => ProtectionTime::iso($operation->created_at),
        ];
    }

    /**
     * The `protection_notice` an agent adds to the result of a software, run_command or update_agent job while the
     * current session is protected (contract section 4, "Changes on a protected device"), normalised for display.
     * The raw notice stays in `job_runs.result_payload`; null is returned when the result carries none (or a malformed one).
     *
     * @param  array<string,mixed>|null  $resultPayload  job_runs.result_payload
     * @return array{code:string,effective_state:?string,message:?string}|null
     */
    public static function resultNotice(?array $resultPayload): ?array
    {
        $notice = $resultPayload['protection_notice'] ?? null;
        if (! is_array($notice) || ($notice !== [] && array_is_list($notice))) {
            return null;
        }

        $code = $notice['code'] ?? null;
        if (! is_string($code) || preg_match('/^[A-Za-z0-9_]{1,64}$/', trim($code)) !== 1) {
            return null;
        }

        return [
            'code' => strtolower(trim($code)),
            'effective_state' => is_string($notice['effective_state'] ?? null) && trim($notice['effective_state']) !== '' ? mb_substr(trim($notice['effective_state']), 0, 32) : null,
            'message' => is_string($notice['message'] ?? null) && trim($notice['message']) !== '' ? mb_substr(trim($notice['message']), 0, 500) : null,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public static function deviceIdentity(Device $device): array
    {
        return [
            'id' => $device->id,
            'hostname' => $device->hostname,
            'os_name' => $device->os_name,
            'os_version' => $device->os_version,
            'agent_version' => $device->agent_version,
            'serial_number' => $device->serial_number,
            'status' => $device->status,
            'last_seen_at' => ProtectionTime::iso($device->last_seen_at),
        ];
    }
}
