<?php

namespace App\Services\Protection;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\MaintenanceExecution;
use App\Models\MaintenanceSchedule;
use App\Models\ProtectionCommand;
use Illuminate\Support\Collection;

/**
 * Keeps `protection_commands`, `maintenance_executions` and the device protection state in sync with
 * the job lifecycle driven by the existing device endpoints (check-in dispatch, job-ack, job-result).
 *
 * Every method is cheap for unrelated jobs (no query when the job is not a protection job) and never
 * throws into the caller's request path unless the caller chooses to propagate.
 */
class ProtectionJobLifecycle
{
    private const SUMMARY_MAX_BYTES = 32768;

    public function __construct(
        private readonly ProtectionIngestionService $ingestion,
        private readonly ProtectionReportNormalizer $normalizer,
        private readonly ProtectionEventRecorder $events,
    ) {
    }

    /**
     * The check-in handed the job to the device.
     */
    public function dispatched(JobRun $run, ?DmsJob $job): void
    {
        if ($job === null || ! ProtectionActionCatalog::isProtectionJobType($job->job_type)) {
            return;
        }

        ProtectionCommand::query()
            ->where('job_run_id', $run->id)
            ->where('status', ProtectionCommand::STATUS_QUEUED)
            ->update([
                'status' => ProtectionCommand::STATUS_SENT,
                'dispatched_at' => ProtectionTime::now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * The server stopped re-delivering a command the device never acknowledged: it ends as failed, visibly.
     */
    public function deliveryExhausted(JobRun $run, ?DmsJob $job, string $message): void
    {
        $commands = ProtectionCommand::query()
            ->where('job_run_id', $run->id)
            ->whereIn('status', [ProtectionCommand::STATUS_QUEUED, ProtectionCommand::STATUS_SENT])
            ->get();
        foreach ($commands as $command) {
            $command->forceFill([
                'status' => ProtectionCommand::STATUS_FAILED,
                'finished_at' => ProtectionTime::now(),
                'error_code' => 'delivery_unacked',
                'result_summary' => ['message' => $message, 'dispatch_failed' => true],
            ])->save();
            $this->events->record(
                $command->device_id,
                ProtectionEventRecorder::TYPE_COMMAND_FINISHED,
                'warning',
                sprintf('Command "%s" failed (delivery_unacked).', $command->action),
                ['command_id' => $command->id, 'action' => $command->action, 'status' => ProtectionCommand::STATUS_FAILED, 'error_code' => 'delivery_unacked']
            );
        }

        MaintenanceExecution::query()
            ->where('job_run_id', $run->id)
            ->where('status', MaintenanceExecution::STATUS_DISPATCHED)
            ->update(['status' => MaintenanceExecution::STATUS_FAILED, 'outcome' => 'delivery_unacked', 'finished_at' => ProtectionTime::now(), 'updated_at' => now()]);
    }

    /**
     * The device acknowledged the job (it started working on it).
     */
    public function acked(JobRun $run): void
    {
        ProtectionCommand::query()
            ->where('job_run_id', $run->id)
            ->whereIn('status', [ProtectionCommand::STATUS_QUEUED, ProtectionCommand::STATUS_SENT])
            ->update([
                'status' => ProtectionCommand::STATUS_ACKED,
                'acked_at' => ProtectionTime::now(),
                'updated_at' => now(),
            ]);

        MaintenanceExecution::query()
            ->where('job_run_id', $run->id)
            ->where('status', MaintenanceExecution::STATUS_DISPATCHED)
            ->update([
                'status' => MaintenanceExecution::STATUS_RUNNING,
                'started_at' => ProtectionTime::now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * Step 1 of result handling, run before the result is stored or audited: ingests `result.protection`
     * exactly like a check-in report (state, events, recovery key) and returns the result payload with the
     * recovery secret removed, so key material is never persisted in `job_runs.result_payload` or audit logs.
     *
     * @param  array<string,mixed>  $result
     * @param  bool  $signedRequest  the request was verified with the device's Ed25519 request-signing key
     * @return array{0:array<string,mixed>,1:?array{recovery_key_id:?string,event_ids:list<string>}}
     */
    public function ingestResultReport(?Device $device, array $result, bool $signedRequest = false): array
    {
        $ack = null;
        if ($device !== null && array_key_exists('protection', $result) && $result['protection'] !== null) {
            try {
                $ack = $this->ingestion->ingest($device, $result['protection'], ProtectionIngestionService::CHANNEL_JOB_RESULT, $signedRequest);
            } catch (\Throwable $e) {
                report($e);
                $ack = ['recovery_key_id' => null, 'event_ids' => []];
            }
        }

        // Diagnostics return the engine events beside the report.
        if ($device !== null && isset($result['events']) && is_array($result['events']) && $result['events'] !== []) {
            try {
                [$events] = $this->normalizer->normalizeEvents($result['events']);
                $inserted = $this->events->insertEngineEvents($device, $events);
                $ack ??= ['recovery_key_id' => null, 'event_ids' => []];
                $ack['event_ids'] = array_values(array_unique(array_merge($ack['event_ids'], $inserted['acknowledged'])));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return [self::redactResult($result), $ack];
    }

    /**
     * Removes recovery key material from a result payload that is about to be stored.
     *
     * @param  array<string,mixed>  $result
     * @return array<string,mixed>
     */
    public static function redactResult(array $result): array
    {
        if (isset($result['protection']) && is_array($result['protection']) && isset($result['protection']['recovery_key'])) {
            $key = $result['protection']['recovery_key'];
            $result['protection']['recovery_key'] = is_array($key)
                ? ['key_id' => $key['key_id'] ?? null, 'secret_b64' => '[redacted]']
                : '[redacted]';
        }

        return $result;
    }

    /**
     * First terminal result wins: a protection command that already finished keeps its outcome when the device posts a
     * different result for the same job run (a buggy agent re-run). Nothing is changed and no second `command_finished` is
     * emitted; a `late_result_ignored` warning event records what was received and what was kept. Recorded once per
     * (run, incoming status, incoming error code).
     *
     * @param  array<string,mixed>|null  $result  result payload (already redacted)
     * @return array<string,mixed>|null  details of the ignored result, or null when the result must be processed normally
     */
    public function ignoreLateResult(JobRun $run, ?DmsJob $job, string $status, ?array $result): ?array
    {
        if ($job === null || ! ProtectionActionCatalog::isProtectionJobType($job->job_type) || (string) $run->status === $status) {
            return null;
        }

        $command = ProtectionCommand::query()
            ->where('job_run_id', $run->id)
            ->whereIn('status', [ProtectionCommand::STATUS_SUCCEEDED, ProtectionCommand::STATUS_FAILED])
            // The server gave up on delivery (never acked): a real result from the device is more truthful and is processed normally.
            ->where(fn ($q) => $q->whereNull('error_code')->orWhere('error_code', '!=', 'delivery_unacked'))
            ->first();
        if ($command === null) {
            return null;
        }

        $errorCode = $this->errorCode(is_array($result) ? $result : []);
        $details = [
            'command_id' => $command->id,
            'action' => $command->action,
            'job_run_id' => $run->id,
            'incoming_status' => $status,
            'incoming_error_code' => $errorCode,
            'kept_status' => $command->status,
            'kept_error_code' => $command->error_code,
        ];
        try {
            $this->events->recordOnce(
                $command->device_id,
                $run->id.':'.$status.':'.($errorCode ?? ''),
                ProtectionEventRecorder::TYPE_LATE_RESULT_IGNORED,
                'warning',
                sprintf('Late "%s"%s result for command "%s" ignored: it already %s.', $status, $errorCode ? " ($errorCode)" : '', $command->action, $command->status),
                $details
            );
        } catch (\Throwable $e) {
            report($e);
        }

        return $details;
    }

    /**
     * Step 2: update commands (and maintenance executions) from the stored outcome.
     *
     * @param  array<string,mixed>|null  $result  result payload (already redacted)
     */
    public function completed(JobRun $run, ?DmsJob $job, string $status, ?int $exitCode, ?array $result, bool $retryScheduled): void
    {
        $jobType = $job?->job_type;
        $this->recordResultNotices($run, $job, $status, $result, $retryScheduled);
        if ($jobType === 'apply_policy') {
            $this->recordPolicyApplication($run, $job, $status, $retryScheduled);

            return;
        }
        if (! ProtectionActionCatalog::isProtectionJobType($jobType)) {
            return;
        }

        $commands = ProtectionCommand::query()->where('job_run_id', $run->id)->get();
        if ($commands->isEmpty()) {
            return;
        }

        $result = is_array($result) ? $result : [];
        $errorCode = $this->errorCode($result);
        $targets = $this->targetResults($result);

        foreach ($commands as $command) {
            if ($command->status === ProtectionCommand::STATUS_REJECTED) {
                continue;
            }

            if ($retryScheduled) {
                $command->forceFill([
                    'status' => ProtectionCommand::STATUS_QUEUED,
                    'result_status' => $status,
                    'error_code' => $errorCode,
                    'result_summary' => $this->summary($command, $status, $exitCode, $result, $errorCode, retry: true),
                ])->save();
                continue;
            }

            [$final, $commandError, $targetSummary] = $this->resolveOutcome($command, $status, $errorCode, $targets, $result);

            $summary = $this->summary($command, $status, $exitCode, $result, $commandError, retry: false);
            if ($targetSummary !== null) {
                $summary['target'] = $targetSummary;
            }

            $alreadyFinal = $command->status === $final && in_array($final, ProtectionCommand::TERMINAL_STATUSES, true);

            $command->forceFill([
                'status' => $final,
                'result_status' => $status,
                'error_code' => $final === ProtectionCommand::STATUS_FAILED ? ($commandError ?? 'internal_error') : null,
                'result_summary' => $summary,
                'finished_at' => in_array($final, ProtectionCommand::TERMINAL_STATUSES, true) ? ProtectionTime::now() : null,
            ])->save();

            // A result the agent posts twice (a network retry) is stored again but must not repeat the event.
            if (! $alreadyFinal && in_array($final, [ProtectionCommand::STATUS_SUCCEEDED, ProtectionCommand::STATUS_FAILED], true)) {
                $this->events->record(
                    $command->device_id,
                    ProtectionEventRecorder::TYPE_COMMAND_FINISHED,
                    $final === ProtectionCommand::STATUS_SUCCEEDED ? 'info' : 'warning',
                    sprintf('Command "%s" %s%s.', $command->action, $final === ProtectionCommand::STATUS_SUCCEEDED ? 'succeeded' : 'failed', $final === ProtectionCommand::STATUS_FAILED && $commandError ? " ($commandError)" : ''),
                    ['command_id' => $command->id, 'action' => $command->action, 'status' => $final, 'error_code' => $commandError]
                );
            }
        }

        if ($job !== null && $job->job_type === 'protection_maintenance') {
            $this->finalizeMaintenance($run, $status, $retryScheduled, $errorCode, $result);
        }
    }

    // ------------------------------------------------------------------------------------------------

    /**
     * Makes two things visible that arrive on jobs which are not protection commands (contract section 4, "Changes on
     * a protected device"):
     *
     *  - the `protection_notice` the agent adds to software, run_command and update_agent results while the current
     *    session is protected ("changes_discarded_on_restart"): recorded as a `protection_notice` event;
     *  - a failed result with error code `state_conflict` (for example `uninstall_agent` refused while a volume is
     *    protected): recorded as a `job_state_conflict` event. Protection command types report this through their
     *    own `command_finished` event.
     *
     * The raw result - including the notice - always stays in `job_runs.result_payload`; the events put it next to
     * the other protection events of the device. Each is recorded once per job run.
     *
     * @param  array<string,mixed>|null  $result
     */
    private function recordResultNotices(JobRun $run, ?DmsJob $job, string $status, ?array $result, bool $retryScheduled): void
    {
        if ($retryScheduled || $status === 'running' || ! is_array($result)) {
            return;
        }

        $jobType = $job?->job_type;
        $notice = ProtectionPresenter::resultNotice($result);
        if ($notice !== null) {
            $this->events->recordOnce(
                $run->device_id,
                (string) $run->id,
                ProtectionEventRecorder::TYPE_PROTECTION_NOTICE,
                'warning',
                $notice['message'] ?? 'Changes made by this job are discarded when the device restarts because it is protected.',
                [
                    'code' => $notice['code'],
                    'effective_state' => $notice['effective_state'],
                    'job_type' => $jobType,
                    'job_id' => $run->job_id,
                    'job_run_id' => $run->id,
                    'job_status' => $status,
                ]
            );
        }

        if ($status === 'failed' && ! ProtectionActionCatalog::isProtectionJobType($jobType) && $this->errorCode($result) === 'state_conflict') {
            $this->events->recordOnce(
                $run->device_id,
                (string) $run->id,
                ProtectionEventRecorder::TYPE_JOB_STATE_CONFLICT,
                'warning',
                sprintf('Job "%s" was refused by the device (state_conflict): its protection state does not allow it, for example a protected volume.', $jobType ?? 'unknown'),
                [
                    'error_code' => 'state_conflict',
                    'job_type' => $jobType,
                    'job_id' => $run->job_id,
                    'job_run_id' => $run->id,
                ]
            );
        }
    }

    /**
     * Remembers which workstation_protection policy version the server last applied to the device (the
     * "desired configuration reference"). Configuration only: it never changes the requested mode.
     */
    private function recordPolicyApplication(JobRun $run, DmsJob $job, string $status, bool $retryScheduled): void
    {
        if ($retryScheduled || $status === 'running') {
            return;
        }

        $payload = is_array($job->payload) ? $job->payload : [];
        $rules = array_values(array_filter((array) ($payload['rules'] ?? []), fn ($rule) => is_array($rule) && ($rule['type'] ?? null) === WorkstationProtectionRuleValidator::RULE_TYPE));
        if ($rules === []) {
            return;
        }

        $device = Device::query()->find($run->device_id);
        if ($device === null) {
            return;
        }

        $state = DeviceProtectionState::query()->where('device_id', $device->id)->first() ?? new DeviceProtectionState([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'device_id' => $device->id,
            'tenant_id' => $device->tenant_id,
            'effective_state' => 'unknown',
            'display_status' => 'unknown',
        ]);
        $state->desired_config = [
            'policy_version_id' => (string) ($payload['policy_version_id'] ?? '') ?: null,
            'config_sha256' => hash('sha256', json_encode($rules[0]['config'] ?? [], JSON_UNESCAPED_SLASHES)),
            'status' => $status,
            'applied_at' => ProtectionTime::iso(ProtectionTime::now()),
            'job_id' => $job->id,
            'job_run_id' => $run->id,
        ];
        $state->save();
    }

    /**
     * @return array{0:string,1:?string,2:?array<string,mixed>} [command status, error code, per-target summary]
     */
    private function resolveOutcome(ProtectionCommand $command, string $status, ?string $errorCode, array $targets, array $result): array
    {
        if ($command->action === ProtectionActionCatalog::WAKE_ON_LAN) {
            $target = $targets[strtolower($command->device_id)] ?? null;
            if ($status === 'success' || ($status === 'failed' && $target !== null)) {
                if ($target === null) {
                    return [ProtectionCommand::STATUS_FAILED, 'internal_error', ['message' => 'The relay did not report a result for this target.']];
                }
                $ok = in_array(strtolower((string) ($target['status'] ?? '')), ['sent', 'ok', 'success'], true);

                return [
                    $ok ? ProtectionCommand::STATUS_SUCCEEDED : ProtectionCommand::STATUS_FAILED,
                    $ok ? null : (string) ($target['error_code'] ?? $target['error'] ?? 'internal_error'),
                    $this->truncateArray($target),
                ];
            }
        }

        return match ($status) {
            'success' => [ProtectionCommand::STATUS_SUCCEEDED, null, null],
            'running' => [ProtectionCommand::STATUS_RUNNING, $errorCode, null],
            default => [ProtectionCommand::STATUS_FAILED, $errorCode, null],
        };
    }

    /**
     * Per-target results of a Wake-on-LAN job keyed by lower-cased device id.
     *
     * @param  array<string,mixed>  $result
     * @return array<string,array<string,mixed>>
     */
    private function targetResults(array $result): array
    {
        $targets = [];
        foreach ((array) ($result['targets'] ?? []) as $target) {
            if (is_array($target) && isset($target['device_id']) && is_string($target['device_id'])) {
                $targets[strtolower($target['device_id'])] = $target;
            }
        }

        return $targets;
    }

    /**
     * @param  array<string,mixed>  $result
     */
    private function errorCode(array $result): ?string
    {
        $code = $result['error_code'] ?? null;
        if (! is_string($code) || trim($code) === '') {
            $legacy = $result['error'] ?? null;
            $code = is_string($legacy) && in_array(strtolower(trim($legacy)), ProtectionStatus::ERROR_CODES, true) ? $legacy : null;
        }

        return is_string($code) && trim($code) !== '' ? mb_substr(strtolower(trim($code)), 0, 64) : null;
    }

    /**
     * What the engine did with the requested restart (`result.restart`): kept so the pages can say that a requested restart was
     * not scheduled (for example restart_loop_guard) and the change waits for the next restart.
     *
     * @return array{requested:?string,scheduled:?bool,deferred_reason:?string}|null
     */
    private function restartSummary(mixed $restart): ?array
    {
        if (! is_array($restart) || array_is_list($restart)) {
            return null;
        }
        $requested = is_string($restart['requested'] ?? null) ? mb_substr($restart['requested'], 0, 32) : null;
        $scheduled = is_bool($restart['scheduled'] ?? null) ? $restart['scheduled'] : null;
        $reason = is_string($restart['deferred_reason'] ?? null) && preg_match('/^[a-z0-9_]{1,64}$/', $restart['deferred_reason']) === 1 ? $restart['deferred_reason'] : null;

        return $requested === null && $scheduled === null && $reason === null ? null : ['requested' => $requested, 'scheduled' => $scheduled, 'deferred_reason' => $reason];
    }

    /**
     * @return list<string>|null
     */
    private function warningList(mixed $warnings): ?array
    {
        if (! is_array($warnings) || ! array_is_list($warnings)) {
            return null;
        }
        $list = [];
        foreach (array_slice($warnings, 0, 10) as $warning) {
            if (is_string($warning) && trim($warning) !== '') {
                $list[] = mb_substr($warning, 0, 500);
            }
        }

        return $list === [] ? null : $list;
    }

    /**
     * A compact, bounded summary: never the whole result (it can contain large logs).
     *
     * @param  array<string,mixed>  $result
     * @return array<string,mixed>
     */
    private function summary(ProtectionCommand $command, string $status, ?int $exitCode, array $result, ?string $errorCode, bool $retry): array
    {
        $message = $result['message'] ?? $result['error'] ?? null;
        $reason = $result['details']['reason'] ?? $result['reason'] ?? null;
        $summary = array_filter([
            'status' => $status,
            // The engine's machine-readable refusal reason (invalid_request / provider_unavailable), for example system_volume_not_supported.
            'reason' => is_string($reason) && preg_match('/^[a-z0-9_]{1,64}$/', $reason) === 1 ? $reason : null,
            'exit_code' => $exitCode,
            'error_code' => $errorCode,
            'message' => is_string($message) ? mb_substr($message, 0, 500) : null,
            'retry_scheduled' => $retry ?: null,
            'restart' => $this->restartSummary($result['restart'] ?? null),
            'warnings' => $this->warningList($result['warnings'] ?? null),
            'sessions' => isset($result['sessions']) && is_numeric($result['sessions']) ? (int) $result['sessions'] : null,
            'preflight' => isset($result['preflight']) && is_array($result['preflight']) ? array_slice($result['preflight'], 0, 50) : null,
            'engine_log_tail' => isset($result['engine_log_tail']) && is_array($result['engine_log_tail'])
                ? array_map(fn ($line) => is_string($line) ? mb_substr($line, 0, 500) : $line, array_slice($result['engine_log_tail'], -200))
                : null,
            'events_received' => isset($result['events']) && is_array($result['events']) ? count($result['events']) : null,
        ], fn ($v) => $v !== null);

        // DMS Native Protection: the pre-flight checks, and install progress / restart outcome, kept typed and bounded.
        if ($command->action === ProtectionActionCatalog::NATIVE_PREFLIGHT) {
            $native = NativeInstallFacts::sanitizePreflight($result);
            if ($native !== null) {
                $summary['native'] = $native;
            }
        } elseif ($command->action === ProtectionActionCatalog::NATIVE_INSTALL) {
            $native = NativeInstallFacts::sanitizeInstallResult($result);
            if ($native !== null) {
                $summary['native'] = $native;
            }
        }

        if ($command->action === ProtectionActionCatalog::MAINTENANCE) {
            foreach (['phases', 'tasks', 'log'] as $key) {
                if (isset($result[$key]) && is_array($result[$key])) {
                    $summary['maintenance_'.$key] = array_slice($result[$key], 0, 100);
                }
            }
        }

        return $this->truncateArray($summary);
    }

    /**
     * @param  array<string,mixed>  $value
     * @return array<string,mixed>
     */
    private function truncateArray(array $value): array
    {
        $encoded = json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($encoded !== false && strlen($encoded) <= self::SUMMARY_MAX_BYTES) {
            return $value;
        }

        // Drop the heavy fields first, then fall back to a marker.
        unset($value['engine_log_tail'], $value['maintenance_log'], $value['maintenance_tasks'], $value['maintenance_phases'], $value['preflight']);
        $encoded = json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $encoded !== false && strlen($encoded) <= self::SUMMARY_MAX_BYTES ? $value + ['truncated' => true] : ['truncated' => true];
    }

    /**
     * Finalises maintenance executions from the job outcome.
     *
     * @param  array<string,mixed>  $result
     */
    private function finalizeMaintenance(JobRun $run, string $status, bool $retryScheduled, ?string $errorCode, array $result): void
    {
        if ($retryScheduled || $status === 'running') {
            return;
        }

        $phase = $result['phase'] ?? data_get($result, 'protection.maintenance.phase') ?? data_get($result, 'maintenance.phase');
        $phase = is_string($phase) ? strtolower($phase) : null;

        $final = match (true) {
            $phase === 'timed_out' => MaintenanceExecution::STATUS_TIMED_OUT,
            $phase === 'cancelled' => MaintenanceExecution::STATUS_CANCELLED,
            $status === 'success' => MaintenanceExecution::STATUS_COMPLETED,
            default => MaintenanceExecution::STATUS_FAILED,
        };

        $executions = MaintenanceExecution::query()->where('job_run_id', $run->id)->get();
        foreach ($executions as $execution) {
            $details = is_array($execution->details) ? $execution->details : [];
            foreach (['phases', 'tasks', 'log'] as $key) {
                if (isset($result[$key]) && is_array($result[$key])) {
                    $details[$key] = array_slice($result[$key], 0, 100);
                }
            }
            $details['result_status'] = $status;

            $execution->forceFill([
                'status' => $final,
                'phase' => $phase ?? $execution->phase,
                'outcome' => $errorCode ?? ($phase ?? ($status === 'success' ? 'completed' : 'failed')),
                'details' => $this->truncateArray($details),
                'started_at' => $execution->started_at ?? ProtectionTime::now(),
                'finished_at' => ProtectionTime::now(),
            ])->save();

            $this->events->record(
                $execution->device_id,
                ProtectionEventRecorder::TYPE_MAINTENANCE_FINISHED,
                $final === MaintenanceExecution::STATUS_COMPLETED ? 'info' : 'warning',
                sprintf('Maintenance %s.', str_replace('_', ' ', $final)),
                ['maintenance_id' => $execution->maintenance_id, 'schedule_id' => $execution->schedule_id, 'status' => $final, 'outcome' => $execution->outcome]
            );

            if ($execution->schedule_id !== null) {
                MaintenanceSchedule::query()->where('id', $execution->schedule_id)->update([
                    'last_run_status' => $final,
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * @return Collection<int,ProtectionCommand>
     */
    public function commandsForRun(JobRun $run): Collection
    {
        return ProtectionCommand::query()->where('job_run_id', $run->id)->get();
    }
}
