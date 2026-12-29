<?php

namespace App\Services\Protection;

use App\Exceptions\ProtectionException;
use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\MaintenanceExecution;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEngineRelease;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Protection\UwfBaseline;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns admin intents into `protection_commands` and, through the existing dispatch path
 * (`jobs` + `job_runs`, picked up by the device check-in and signed by CommandEnvelopeSigner), into
 * jobs with the contract section 4 payloads. One command, job and job run per device (so every payload
 * carries its own `command_id`); Wake-on-LAN commands that share a relay share one job.
 *
 * Responsibilities: target resolution (devices, groups, all), idempotency, duplicate prevention,
 * supersession of stale mode changes, approval gating, cancellation, expiry and auditing.
 */
class ProtectionCommandService
{
    public const MAX_TARGETS = 5000;

    public function __construct(
        private readonly ProtectionSettings $settings,
        private readonly ProtectionCommandValidator $validator,
        private readonly AuditLogger $audit,
        private readonly WakeOnLanPlanner $wakeOnLan,
        private readonly EngineReleaseService $releases,
        private readonly MaintenanceTaskBuilder $tasks,
        private readonly ProtectionEventRecorder $events,
    ) {
    }

    public function submit(CommandSubmission $submission): CommandBatchResult
    {
        $action = $submission->action;
        if (! ProtectionActionCatalog::exists($action)) {
            throw ProtectionException::validation(['action' => ['Unknown protection action. Allowed: '.implode(', ', ProtectionActionCatalog::actions()).'.']]);
        }
        if (! in_array($submission->origin, ['human', 'ai', 'system'], true)) {
            throw ProtectionException::validation(['origin' => ['origin must be human, ai or system.']]);
        }

        $definition = ProtectionActionCatalog::definition($action);
        $reason = $this->normalizeReason($submission->reason, (bool) $definition['reason_required']);
        $idempotencyKey = $this->normalizeIdempotencyKey($submission->idempotencyKey);
        $expiresIn = $this->normalizeExpiry($submission->expiresInMinutes);
        $stagger = $submission->staggerSeconds;
        if ($stagger !== null && ($stagger < 0 || $stagger > 3600)) {
            throw ProtectionException::validation(['stagger_seconds' => ['stagger_seconds must be between 0 and 3600.']]);
        }

        if (($submission->waveSize === null) !== ($submission->waveGapMinutes === null)
            || ($submission->waveSize !== null && ($submission->waveSize < 1 || $submission->waveSize > 500))
            || ($submission->waveGapMinutes !== null && ($submission->waveGapMinutes < 1 || $submission->waveGapMinutes > 1440))) {
            throw ProtectionException::validation(['wave_size' => ['wave_size (1-500) and wave_gap_minutes (1-1440) must be given together.']]);
        }

        if ($submission->requireProvider !== null && $submission->requireProvider !== 'uwf') {
            throw ProtectionException::validation(['require_provider' => ['require_provider must be uwf or empty.']]);
        }

        $params = $this->validator->normalize($action, $submission->params);
        $this->assertActionPreconditions($action, $params);

        $devices = $this->resolveDevices($submission);
        $states = DeviceProtectionState::query()
            ->whereIn('device_id', $devices->keys()->all())
            ->get(['device_id', 'engine_installed', 'engine_version', 'active_provider', 'providers', 'boot', 'errors', 'desired_config'])
            ->keyBy('device_id');

        $release = $action === ProtectionActionCatalog::ENGINE_INSTALL ? $this->loadRelease((string) $params['release_id']) : null;

        // Per-device eligibility.
        $skipped = [];
        $eligible = new Collection();
        foreach ($devices as $device) {
            $skip = $this->skipReason($action, $params, $device, $states->get($device->id), $release, $submission->requireProvider);
            if ($skip !== null) {
                $skipped[] = ['device_id' => $device->id, 'hostname' => $device->hostname, 'code' => $skip[0], 'reason' => $skip[1]];
                continue;
            }
            $eligible->put($device->id, $device);
        }

        $requestHash = $this->requestHash($action, $params, $reason, $expiresIn);
        $existingByKey = new Collection();
        if ($idempotencyKey !== null && $eligible->isNotEmpty()) {
            $existingByKey = ProtectionCommand::query()
                ->where('idempotency_key', $idempotencyKey)
                ->whereIn('device_id', $eligible->keys()->all())
                ->get()
                ->keyBy('device_id');
            foreach ($existingByKey as $existing) {
                if ($existing->request_hash !== $requestHash) {
                    throw ProtectionException::conflict(
                        'idempotency_key_reused',
                        'This idempotency key was already used for a different request.',
                        ['device_id' => $existing->device_id, 'command_id' => $existing->id]
                    );
                }
            }
        }

        $openByDevice = $eligible->isEmpty() ? new Collection() : ProtectionCommand::query()
            ->where('action', $action)
            ->whereIn('device_id', $eligible->keys()->all())
            ->whereIn('status', ProtectionCommand::OPEN_STATUSES)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->get()
            ->groupBy('device_id');

        $needsApproval = ProtectionActionCatalog::requiresApproval($action, $submission->origin);
        $batchId = (string) Str::orderedUuid();
        $scope = [
            'targets' => [
                'device_ids' => count($submission->deviceIds),
                'group_ids' => array_values($submission->groupIds),
                'all' => $submission->allDevices,
            ],
            'delivery' => [
                'expires_in_minutes' => $expiresIn,
                'stagger_seconds' => $stagger ?? 0,
                'wave_size' => $submission->waveSize,
                'wave_gap_minutes' => $submission->waveGapMinutes,
                'public_base_url' => $submission->publicBaseUrl,
            ],
        ];
        if ($action === ProtectionActionCatalog::MAINTENANCE && $submission->maintenanceContext !== null) {
            $scope['maintenance'] = $submission->maintenanceContext;
        }

        $commands = [];
        $createdIds = [];
        $duplicateIds = [];
        $approval = null;

        DB::transaction(function () use (
            $submission, $eligible, $existingByKey, $openByDevice, $action, $definition, $params, $reason, $idempotencyKey,
            $requestHash, $needsApproval, $batchId, $scope, $expiresIn, &$commands, &$createdIds, &$duplicateIds, &$approval
        ): void {
            $toDispatch = new Collection();
            foreach ($eligible as $deviceId => $device) {
                $existing = $existingByKey->get($deviceId)
                    ?? ($openByDevice->get($deviceId) ?? new Collection())->first(fn (ProtectionCommand $c) => $c->request_hash === $requestHash);
                if ($existing instanceof ProtectionCommand) {
                    $commands[] = $existing;
                    $duplicateIds[] = $existing->id;
                    continue;
                }

                $command = ProtectionCommand::query()->create([
                    'id' => (string) Str::orderedUuid(),
                    'tenant_id' => $device->tenant_id,
                    'batch_id' => $batchId,
                    'device_id' => $device->id,
                    'action' => $action,
                    'job_type' => $definition['job_type'],
                    'params' => $this->commandParams($action, $params, $submission->maintenanceContext),
                    'reason' => $reason,
                    'origin' => $submission->origin,
                    'requested_by' => $submission->requestedBy,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'status' => $needsApproval ? ProtectionCommand::STATUS_PENDING_APPROVAL : ProtectionCommand::STATUS_QUEUED,
                    'target_scope' => $scope,
                ]);

                // A command that still waits for approval has not been decided yet: it must not cancel anyone's queued
                // command. It supersedes older ones when it is approved (see approve()).
                if ((bool) $definition['supersedes'] && ! $needsApproval) {
                    $this->supersedeOlder($command, $submission->requestedBy);
                }

                $this->audit->log(
                    'protection.command.create',
                    'protection_command',
                    $command->id,
                    null,
                    [
                        'action' => $action,
                        'job_type' => $definition['job_type'],
                        'device_id' => $device->id,
                        'status' => $command->status,
                        'batch_id' => $batchId,
                        'origin' => $submission->origin,
                        'reason' => $reason,
                        'idempotency_key' => $idempotencyKey,
                    ],
                    $submission->requestedBy
                );

                $commands[] = $command;
                $createdIds[] = $command->id;
                $toDispatch->push($command);
            }

            if ($toDispatch->isEmpty()) {
                return;
            }

            if ($needsApproval) {
                $approval = $this->createApproval($batchId, $action, $submission, $reason, $toDispatch->count(), $eligible->first()?->tenant_id);
                $toDispatch->each(fn (ProtectionCommand $c) => $c->forceFill(['approval_request_id' => $approval->id])->save());

                return;
            }

            $this->dispatchCommands($toDispatch, $eligible, $scope['delivery']);
        });

        // A human request confirmed with the admin's own password is approved in their name at once (the approval record stays
        // for the audit trail). AI-originated and unconfirmed requests stay in the queue for one admin to decide.
        if ($approval !== null && $submission->origin === 'human' && $submission->confirmedBy !== null) {
            $this->approve($approval, $submission->confirmedBy, "Confirmed with the admin's own password.");
            $approval = $approval->refresh();
        }

        // Dispatching may have failed some commands (Wake-on-LAN planning); return fresh rows.
        $fresh = ProtectionCommand::query()->whereIn('id', array_map(fn (ProtectionCommand $c) => $c->id, $commands))->get()->keyBy('id');
        $commands = array_values(array_filter(array_map(fn (ProtectionCommand $c) => $fresh->get($c->id), $commands)));

        // The reported batch must be one a client can fetch: the new batch when it holds commands, otherwise the
        // batch the replayed (existing) commands belong to - or none when that is ambiguous or there is nothing.
        $resultBatchId = $batchId;
        if ($createdIds === []) {
            $existingBatches = array_values(array_unique(array_map(fn (ProtectionCommand $c) => (string) $c->batch_id, $commands)));
            $resultBatchId = count($existingBatches) === 1 && $existingBatches[0] !== '' ? $existingBatches[0] : null;
        }

        return new CommandBatchResult($resultBatchId, $commands, $createdIds, $duplicateIds, $skipped, $approval, $devices->count());
    }

    /**
     * Approves a pending protection batch: the approver must hold the permission the action requires (the requester may approve).
     *
     * @return list<ProtectionCommand> commands that were released for dispatch
     */
    public function approve(ApprovalRequest $approval, User $approver, ?string $note = null): array
    {
        $this->assertProtectionApproval($approval);
        $this->assertDecidable($approval, $approver);

        if ($approval->expires_at !== null && $approval->expires_at->lte(now())) {
            $this->expirePendingApproval($approval);
            throw ProtectionException::conflict('approval_expired', 'This approval request has expired.');
        }

        $commands = ProtectionCommand::query()
            ->where('batch_id', $approval->request_ref_id)
            ->where('status', ProtectionCommand::STATUS_PENDING_APPROVAL)
            ->get();

        DB::transaction(function () use ($approval, $approver, $note, $commands): void {
            $approval->forceFill([
                'status' => 'approved',
                'decided_by' => $approver->id,
                'decided_at' => now(),
                'decision_note' => $note !== null ? mb_substr($note, 0, 500) : 'Approved by operator.',
            ])->save();

            $devices = Device::query()->whereIn('id', $commands->pluck('device_id')->all())->get()->keyBy('id');
            $delivery = (array) data_get($commands->first()?->target_scope, 'delivery', []);
            $commands->each(fn (ProtectionCommand $c) => $c->forceFill(['status' => ProtectionCommand::STATUS_QUEUED])->save());
            $this->dispatchCommands($commands, $devices, $delivery);

            // Supersession was deferred while the commands waited for this decision (see submit()).
            foreach ($commands as $released) {
                if ((bool) ProtectionActionCatalog::definition($released->action)['supersedes']) {
                    $this->supersedeOlder($released, $approver->id);
                }
            }

            $this->audit->log(
                'protection.command.approved',
                'protection_batch',
                (string) $approval->request_ref_id,
                ['status' => 'pending'],
                ['status' => 'approved', 'approval_request_id' => $approval->id, 'commands' => $commands->count(), 'approver_id' => $approver->id],
                $approver->id
            );
        });

        return ProtectionCommand::query()->whereIn('id', $commands->pluck('id')->all())->get()->all();
    }

    public function reject(ApprovalRequest $approval, User $approver, ?string $note = null): int
    {
        $this->assertProtectionApproval($approval);
        $this->assertDecidable($approval, $approver);

        $count = 0;
        DB::transaction(function () use ($approval, $approver, $note, &$count): void {
            $approval->forceFill([
                'status' => 'rejected',
                'decided_by' => $approver->id,
                'decided_at' => now(),
                'decision_note' => $note !== null ? mb_substr($note, 0, 500) : 'Rejected by operator.',
            ])->save();

            $count = ProtectionCommand::query()
                ->where('batch_id', $approval->request_ref_id)
                ->where('status', ProtectionCommand::STATUS_PENDING_APPROVAL)
                ->update([
                    'status' => ProtectionCommand::STATUS_REJECTED,
                    'finished_at' => ProtectionTime::now(),
                    'error_code' => 'approval_rejected',
                    'updated_at' => now(),
                ]);

            $this->audit->log(
                'protection.command.rejected',
                'protection_batch',
                (string) $approval->request_ref_id,
                ['status' => 'pending'],
                ['status' => 'rejected', 'approval_request_id' => $approval->id, 'commands' => $count, 'approver_id' => $approver->id],
                $approver->id
            );
        });

        return $count;
    }

    /**
     * Cancels a command that has not been picked up by the device yet. Once the device acknowledged
     * the job it cannot be recalled (use the maintenance_cancel action for a running maintenance).
     */
    public function cancel(ProtectionCommand $command, ?int $userId, string $reason = 'Canceled by operator.', string $errorCode = 'cancelled'): ProtectionCommand
    {
        $cancellable = [ProtectionCommand::STATUS_PENDING_APPROVAL, ProtectionCommand::STATUS_QUEUED, ProtectionCommand::STATUS_SENT];
        if (! in_array($command->status, $cancellable, true)) {
            throw ProtectionException::conflict(
                'command_not_cancellable',
                $command->isOpen()
                    ? 'The device has already started this command and it can no longer be canceled.'
                    : 'The command has already finished.',
                ['status' => $command->status]
            );
        }

        DB::transaction(function () use ($command, $userId, $reason, $errorCode): void {
            $this->withdrawJob($command, $reason);

            $before = ['status' => $command->status];
            $command->forceFill([
                'status' => ProtectionCommand::STATUS_CANCELLED,
                'finished_at' => ProtectionTime::now(),
                'error_code' => $errorCode,
                'result_summary' => ['message' => $reason],
            ])->save();
            // The maintenance run of a cancelled command stayed "dispatched" in the run history and reports (GUI test).
            $this->failMaintenanceExecution($command, MaintenanceExecution::STATUS_CANCELLED, 'cancelled');

            $this->audit->log('protection.command.cancel', 'protection_command', $command->id, $before, ['status' => 'cancelled', 'reason' => $reason, 'code' => $errorCode], $userId);
        });

        return $command->refresh();
    }

    /**
     * Housekeeping: expires commands whose delivery window passed, resolves approval leftovers and
     * cancels commands whose job disappeared. Returns the number of commands changed.
     */
    public function expireStale(): int
    {
        $changed = 0;
        $now = now();

        $due = ProtectionCommand::query()
            ->whereIn('status', [ProtectionCommand::STATUS_QUEUED, ProtectionCommand::STATUS_SENT])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->get();
        foreach ($due as $command) {
            $this->withdrawJob($command, 'Command expired before the device picked it up.');
            $command->forceFill([
                'status' => ProtectionCommand::STATUS_EXPIRED,
                'finished_at' => ProtectionTime::now(),
                'error_code' => 'expired',
                'result_summary' => ['message' => 'Command expired before the device picked it up.'],
            ])->save();
            $this->failMaintenanceExecution($command, MaintenanceExecution::STATUS_SKIPPED, 'expired');
            $changed++;
        }

        // Pending approvals that expired / were decided elsewhere.
        $pending = ProtectionCommand::query()
            ->where('status', ProtectionCommand::STATUS_PENDING_APPROVAL)
            ->whereNotNull('approval_request_id')
            ->get();
        foreach ($pending->groupBy('approval_request_id') as $approvalId => $group) {
            $approval = ApprovalRequest::query()->find((string) $approvalId);
            if ($approval === null || in_array($approval->status, ['rejected', 'expired'], true)
                || ($approval->status === 'pending' && $approval->expires_at !== null && $approval->expires_at->lte($now))) {
                $status = ($approval?->status === 'rejected') ? ProtectionCommand::STATUS_REJECTED : ProtectionCommand::STATUS_EXPIRED;
                if ($approval !== null && $approval->status === 'pending') {
                    $approval->forceFill(['status' => 'expired', 'decision_note' => 'Expired by protection housekeeping.', 'decided_at' => $now])->save();
                }
                foreach ($group as $command) {
                    $command->forceFill([
                        'status' => $status,
                        'finished_at' => ProtectionTime::now(),
                        'error_code' => $status === ProtectionCommand::STATUS_REJECTED ? 'approval_rejected' : 'approval_expired',
                    ])->save();
                    $changed++;
                }
            }
        }

        // Jobs removed behind our back (for example "store and clear jobs").
        $open = ProtectionCommand::query()
            ->whereIn('status', [ProtectionCommand::STATUS_QUEUED, ProtectionCommand::STATUS_SENT, ProtectionCommand::STATUS_ACKED, ProtectionCommand::STATUS_RUNNING])
            ->whereNotNull('job_run_id')
            ->get(['id', 'job_run_id', 'status', 'device_id', 'action', 'tenant_id']);
        if ($open->isNotEmpty()) {
            $existingRuns = JobRun::query()->whereIn('id', $open->pluck('job_run_id')->all())->pluck('id')->all();
            foreach ($open->reject(fn ($c) => in_array($c->job_run_id, $existingRuns, true)) as $orphan) {
                $command = ProtectionCommand::query()->find($orphan->id);
                $command?->forceFill([
                    'status' => ProtectionCommand::STATUS_CANCELLED,
                    'finished_at' => ProtectionTime::now(),
                    'error_code' => 'job_removed',
                    'result_summary' => ['message' => 'The underlying job was removed.'],
                ])->save();
                if ($command) {
                    $this->failMaintenanceExecution($command, MaintenanceExecution::STATUS_CANCELLED, 'job_removed');
                    $changed++;
                }
            }
        }

        return $changed;
    }

    // ------------------------------------------------------------------------------------------------
    // Dispatch (the existing jobs + job_runs path)
    // ------------------------------------------------------------------------------------------------

    /**
     * @param  Collection<int,ProtectionCommand>  $commands
     * @param  Collection<string,Device>  $devices
     * @param  array<string,mixed>  $delivery  expires_in_minutes, stagger_seconds, public_base_url
     */
    private function dispatchCommands(Collection $commands, Collection $devices, array $delivery): void
    {
        $expiresIn = (int) ($delivery['expires_in_minutes'] ?? $this->settings->defaultCommandExpiryMinutes());
        $stagger = (int) ($delivery['stagger_seconds'] ?? 0);
        $waveSize = isset($delivery['wave_size']) ? (int) $delivery['wave_size'] : 0;
        $waveGap = isset($delivery['wave_gap_minutes']) ? (int) $delivery['wave_gap_minutes'] : 0;

        $wol = $commands->filter(fn (ProtectionCommand $c) => $c->action === ProtectionActionCatalog::WAKE_ON_LAN);
        if ($wol->isNotEmpty()) {
            $this->dispatchWakeOnLan($wol, $devices, $expiresIn, $stagger);
        }

        $index = 0;
        foreach ($commands->reject(fn (ProtectionCommand $c) => $c->action === ProtectionActionCatalog::WAKE_ON_LAN) as $command) {
            $device = $devices->get($command->device_id) ?? Device::query()->find($command->device_id);
            if ($device === null) {
                $this->failCommand($command, 'device_missing', 'The target device no longer exists.');
                continue;
            }

            try {
                $payload = $this->buildPayload($command, $device, $delivery, $expiresIn);
            } catch (ProtectionException $e) {
                // e.g. an artifact link cannot be produced: fail this command with the precise reason, keep the batch going.
                $this->failCommand($command, $e->errorCode, $e->getMessage());
                continue;
            }

            $payload['command_id'] = $command->id;
            // Waves ("N devices every M minutes") keep a bulk install from running everywhere at once; a later wave must not
            // expire before it is due, so its delivery window starts when it becomes deliverable.
            $delay = $waveSize > 0 && $waveGap > 0
                ? intdiv($index, $waveSize) * $waveGap * 60 + ($index % $waveSize) * max(0, $stagger)
                : ($stagger > 0 ? $index * $stagger : 0);
            $this->createJob($command, $device, $payload, $waveSize > 0 ? $expiresIn + intdiv($delay, 60) : $expiresIn, $delay);
            $index++;

            if ($command->action === ProtectionActionCatalog::MAINTENANCE) {
                $this->linkMaintenanceExecution($command, $device, $payload);
            }
        }
    }

    /**
     * @param  Collection<int,ProtectionCommand>  $commands
     * @param  Collection<string,Device>  $devices
     */
    private function dispatchWakeOnLan(Collection $commands, Collection $devices, int $expiresIn, int $stagger): void
    {
        $relayCache = [];
        /** @var array<string,array{relay:Device,entries:list<array<string,mixed>>,commands:list<ProtectionCommand>}> $byRelay */
        $byRelay = [];

        foreach ($commands as $command) {
            $target = $devices->get($command->device_id) ?? Device::query()->find($command->device_id);
            if ($target === null) {
                $this->failCommand($command, 'device_missing', 'The target device no longer exists.');
                continue;
            }

            $plan = $this->wakeOnLan->plan(
                $target,
                (int) ($command->params['port'] ?? WakeOnLanPlanner::DEFAULT_PORT),
                isset($command->params['broadcast']) ? (string) $command->params['broadcast'] : null,
                $relayCache,
                ! empty($command->params['known_off'])
            );
            if (! $plan['ok']) {
                $this->failCommand($command, $plan['code'], $plan['reason']);
                continue;
            }

            $relay = $plan['relay'];
            $byRelay[$relay->id]['relay'] = $relay;
            $byRelay[$relay->id]['entries'][] = $plan['target'] + ['command_id' => $command->id];
            $byRelay[$relay->id]['commands'][] = $command;
        }

        $index = 0;
        foreach ($byRelay as $group) {
            $jobId = (string) Str::orderedUuid();
            $relay = $group['relay'];
            $payload = ['command_id' => $jobId, 'targets' => $group['entries']];

            $job = DmsJob::query()->create([
                'id' => $jobId,
                'tenant_id' => $relay->tenant_id,
                'job_type' => 'wake_on_lan',
                'status' => 'queued',
                'priority' => (int) ProtectionActionCatalog::definition(ProtectionActionCatalog::WAKE_ON_LAN)['priority'],
                'payload' => $payload,
                'target_type' => 'device',
                'target_id' => $relay->id,
                'expires_at' => ProtectionTime::now()->addMinutes($expiresIn),
                'created_by' => $group['commands'][0]->requested_by,
            ]);
            $run = JobRun::query()->create([
                'id' => (string) Str::orderedUuid(),
                'job_id' => $job->id,
                'device_id' => $relay->id,
                'status' => 'pending',
                'next_retry_at' => $stagger > 0 ? now()->addSeconds($index * $stagger) : null,
            ]);
            $index++;

            foreach ($group['commands'] as $command) {
                $command->forceFill([
                    'relay_device_id' => $relay->id,
                    'job_id' => $job->id,
                    'job_run_id' => $run->id,
                    'status' => ProtectionCommand::STATUS_QUEUED,
                    'expires_at' => ProtectionTime::now()->addMinutes($expiresIn),
                ])->save();
            }
        }
    }

    /**
     * @param  array<string,mixed>  $payload  includes command_id
     */
    private function createJob(ProtectionCommand $command, Device $device, array $payload, int $expiresIn, int $delaySeconds): void
    {
        $definition = ProtectionActionCatalog::definition($command->action);
        $expiresAt = ProtectionTime::now()->addMinutes($expiresIn);

        $job = DmsJob::query()->create([
            'id' => (string) Str::orderedUuid(),
            'tenant_id' => $device->tenant_id,
            'job_type' => $definition['job_type'],
            'status' => 'queued',
            'priority' => (int) $definition['priority'],
            'payload' => $payload,
            'target_type' => 'device',
            'target_id' => $device->id,
            'expires_at' => $expiresAt,
            'created_by' => $command->requested_by,
        ]);
        $run = JobRun::query()->create([
            'id' => (string) Str::orderedUuid(),
            'job_id' => $job->id,
            'device_id' => $device->id,
            'status' => 'pending',
            'next_retry_at' => $delaySeconds > 0 ? now()->addSeconds($delaySeconds) : null,
        ]);

        $command->forceFill([
            'job_id' => $job->id,
            'job_run_id' => $run->id,
            'status' => ProtectionCommand::STATUS_QUEUED,
            'expires_at' => $expiresAt,
        ])->save();
    }

    /**
     * Job payload per action (contract section 4), without the command_id.
     *
     * @param  array<string,mixed>  $delivery
     * @return array<string,mixed>
     */
    private function buildPayload(ProtectionCommand $command, Device $device, array $delivery, int $expiresIn): array
    {
        $params = is_array($command->params) ? $command->params : [];

        return match ($command->action) {
            ProtectionActionCatalog::SET_MODE => array_filter([
                'mode' => $params['mode'],
                'restarts' => $params['restarts'] ?? null,
                'restart' => $params['restart'],
                'reason' => (string) ($command->reason ?? ''),
            ], fn ($v) => $v !== null),
            ProtectionActionCatalog::CONFIGURE => $params,
            ProtectionActionCatalog::STATUS => [],
            ProtectionActionCatalog::DIAGNOSTICS => $params,
            ProtectionActionCatalog::MAINTENANCE_CANCEL => ['maintenance_id' => $params['maintenance_id']],
            ProtectionActionCatalog::DISCARD_MAINTENANCE => array_filter(['maintenance_id' => $params['maintenance_id'] ?? null, 'restart' => $params['restart'] ?? null, 'reason' => (string) ($command->reason ?? '')], fn ($v) => $v !== null),
            ProtectionActionCatalog::ENGINE_UNINSTALL => ['reason' => (string) ($command->reason ?? '')],
            ProtectionActionCatalog::SET_LOCAL_PASSWORD => $this->localPasswordPayload(),
            ProtectionActionCatalog::POWER, ProtectionActionCatalog::NOTIFY => $params,
            ProtectionActionCatalog::ENGINE_INSTALL => $this->engineInstallPayload($params, $delivery, $expiresIn),
            ProtectionActionCatalog::MAINTENANCE => $this->maintenancePayload($params, $delivery),
            ProtectionActionCatalog::NATIVE_PREFLIGHT => [],
            ProtectionActionCatalog::NATIVE_INSTALL => $this->nativeInstallPayload($params, $device),
            ProtectionActionCatalog::NATIVE_UNINSTALL => ['reason' => (string) ($command->reason ?? '')],
            ProtectionActionCatalog::NATIVE_BOOT_ONCE => $this->nativeBootOncePayload($params),
            default => throw ProtectionException::rule('unsupported_action', 'This action cannot be dispatched.'),
        };
    }

    /**
     * @return array{password_hash:string}
     */
    private function localPasswordPayload(): array
    {
        $record = $this->settings->localPasswordRecord();
        if ($record === null) {
            throw ProtectionException::rule('local_password_not_configured', 'No local console password is configured in the protection settings.');
        }

        return ['password_hash' => $record['hash']];
    }

    /**
     * @param  array<string,mixed>  $params
     * @param  array<string,mixed>  $delivery
     * @return array<string,mixed>
     */
    private function engineInstallPayload(array $params, array $delivery, int $expiresIn): array
    {
        $release = $this->loadRelease((string) $params['release_id']);
        $base = $this->tasks->artifactBaseUrl($delivery['public_base_url'] ?? $this->settings->artifactBaseUrl());

        // The link must stay valid for the whole delivery window plus the download itself.
        return $this->releases->installPayload($release, $expiresIn + 120, $base)
            + ['allow_downgrade' => (bool) ($params['allow_downgrade'] ?? false)];
    }

    /**
     * Payload of `protection_native_install` (design section 3). The preflight/layout rules are checked again here, at the
     * moment of dispatch (for example after the approval): a PC that failed a newer check, or changed since, is not sent a job.
     *
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function nativeInstallPayload(array $params, Device $device): array
    {
        $block = NativeInstallFacts::installBlock($device, DeviceProtectionState::query()->where('device_id', $device->id)->first());
        if ($block !== null && $block[0] !== 'native_install_in_progress') {
            throw ProtectionException::conflict($block[0], $block[1]);
        }

        $payload = [
            'mode' => (string) $params['mode'],
            'fixed_vhdx' => (bool) ($params['fixed_vhdx'] ?? false),
            'restart' => $params['restart'] ?? ['when' => 'none', 'delay_seconds' => 0, 'message' => ''],
        ];
        if ($payload['mode'] === 'image') {
            $payload['image'] = $params['image'];
        }

        return $payload;
    }

    /**
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function nativeBootOncePayload(array $params): array
    {
        $payload = ['target' => 'service-os'];
        $restart = $params['restart'] ?? null;
        if (is_array($restart) && ($restart['when'] ?? 'none') !== 'none') {
            $payload['restart'] = $restart;
        }

        return $payload;
    }

    /**
     * @param  array<string,mixed>  $params
     * @param  array<string,mixed>  $delivery
     * @return array<string,mixed>
     */
    private function maintenancePayload(array $params, array $delivery): array
    {
        $base = $this->tasks->artifactBaseUrl($delivery['public_base_url'] ?? $this->settings->artifactBaseUrl());
        $tasks = $this->tasks->build((array) $params['tasks'], $base, max(24, (int) ceil(((int) $params['duration_minutes']) / 60) + 24));

        return [
            'maintenance_id' => (string) $params['maintenance_id'],
            'duration_minutes' => (int) $params['duration_minutes'],
            'lock_users' => (bool) $params['lock_users'],
            'require_no_users' => (bool) $params['require_no_users'],
            'restart_delay_seconds' => (int) $params['restart_delay_seconds'],
            'notify' => $params['notify'] ?? ['title' => 'Scheduled maintenance', 'message' => 'This computer will restart for maintenance.'],
            'on_failure' => (string) $params['on_failure'],
            'tasks' => $tasks,
        ];
    }

    /**
     * Ties the maintenance command to its execution record: the scheduler's pre-created one, or a new
     * record for an ad-hoc maintenance started by an operator.
     *
     * @param  array<string,mixed>  $payload
     */
    private function linkMaintenanceExecution(ProtectionCommand $command, Device $device, array $payload): void
    {
        $executionId = data_get($command->target_scope, 'maintenance.execution_id');
        if (is_string($executionId) && $executionId !== '') {
            MaintenanceExecution::query()->where('id', $executionId)->update([
                'protection_command_id' => $command->id,
                'job_id' => $command->job_id,
                'job_run_id' => $command->job_run_id,
                'status' => MaintenanceExecution::STATUS_DISPATCHED,
                'updated_at' => now(),
            ]);

            return;
        }

        $start = ProtectionTime::now();
        MaintenanceExecution::query()->create([
            'id' => (string) Str::orderedUuid(),
            'tenant_id' => $device->tenant_id,
            'schedule_id' => null,
            'device_id' => $device->id,
            'maintenance_id' => (string) $payload['maintenance_id'],
            'protection_command_id' => $command->id,
            'job_id' => $command->job_id,
            'job_run_id' => $command->job_run_id,
            'window_start' => $start,
            'window_end' => $start->addMinutes((int) $payload['duration_minutes']),
            'status' => MaintenanceExecution::STATUS_DISPATCHED,
            'details' => ['source' => 'ad_hoc', 'tasks_total' => count((array) $payload['tasks'])],
        ]);
    }

    // ------------------------------------------------------------------------------------------------
    // Validation / target resolution
    // ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $params
     */
    private function assertActionPreconditions(string $action, array $params): void
    {
        if ($action === ProtectionActionCatalog::SET_LOCAL_PASSWORD && $this->settings->localPasswordRecord() === null) {
            throw ProtectionException::rule('local_password_not_configured', 'Set the local console password in the protection settings first.');
        }
    }

    /**
     * The devices a request would skip, and why, before anything is submitted: the review page lists them, so nobody confirms an action that
     * does nothing. Engine install and Native Protection install depend on the chosen options and are only checked when submitted.
     *
     * @param  list<string>  $deviceIds
     * @return list<array{device_id:string,hostname:?string,code:string,reason:string}>
     */
    public function previewSkips(string $action, array $deviceIds, ?string $requireProvider = null): array
    {
        if ($deviceIds === [] || in_array($action, [ProtectionActionCatalog::ENGINE_INSTALL, ProtectionActionCatalog::NATIVE_INSTALL], true)) {
            return [];
        }

        $skipped = [];
        foreach (array_chunk(array_values(array_unique($deviceIds)), 500) as $chunk) {
            $devices = Device::query()->whereIn('id', $chunk)->get();
            $states = DeviceProtectionState::query()
                ->whereIn('device_id', $devices->modelKeys())
                ->get(['device_id', 'engine_installed', 'engine_version', 'active_provider', 'providers', 'boot', 'errors', 'desired_config'])
                ->keyBy('device_id');
            foreach ($devices as $device) {
                $skip = $this->skipReason($action, [], $device, $states->get($device->id), null, $requireProvider);
                if ($skip !== null) {
                    $skipped[] = ['device_id' => $device->id, 'hostname' => $device->hostname, 'code' => $skip[0], 'reason' => $skip[1]];
                }
            }
        }

        return $skipped;
    }

    /**
     * Commands the device cannot meaningfully run are skipped (and reported), never queued.
     *
     * @param  array<string,mixed>  $params
     * @return array{0:string,1:string}|null [code, reason]
     */
    private function skipReason(string $action, array $params, Device $device, ?DeviceProtectionState $state, ?ProtectionEngineRelease $release, ?string $requireProvider = null): ?array
    {
        $definition = ProtectionActionCatalog::definition($action);

        if ($definition['requires_engine'] && $state !== null && $state->engine_installed === false) {
            return ['engine_not_installed', 'The protection engine is not installed on this device.'];
        }

        // Microsoft UWF actions: only PCs UWF can serve (set up: an edition with UWF and no other protection; freeze/unfreeze: UWF active).
        if ($requireProvider === 'uwf' && $state !== null) {
            $providers = is_array($state->providers) ? $state->providers : null;
            $block = $action === ProtectionActionCatalog::CONFIGURE
                ? UwfBaseline::setupBlock($state->active_provider, $providers)
                : UwfBaseline::modeBlock($state->active_provider, $providers, $state->active_provider !== null || ! empty($providers));
            if ($block !== null) {
                return $block;
            }
        }

        // The engine is there but no protection method is set up (no UWF feature, no DMS Native Protection layout): the device can only answer
        // provider_unavailable, so say what to do first instead of queueing a job that cannot succeed.
        if ($action === ProtectionActionCatalog::SET_MODE && $state !== null && $state->engine_installed === true && self::noProviderReady($state)) {
            return ['no_provider_ready', 'Protection is not set up on this computer yet: no protection method is ready. Run "Install DMS Native Protection" first (or turn on the Windows UWF feature), then freeze.'];
        }

        if ($action === ProtectionActionCatalog::ENGINE_INSTALL && $release !== null && $state !== null
            && $state->engine_installed === true && $state->engine_version === $release->version && ! ($params['force'] ?? false)) {
            return ['already_current', sprintf('The device already runs engine %s.', $release->version)];
        }

        // The agent refuses a downgrade without allow_downgrade (state_conflict); skip it here instead of queueing a job that cannot succeed.
        if ($action === ProtectionActionCatalog::ENGINE_INSTALL && $release !== null && $state !== null
            && $state->engine_installed === true && ! ($params['allow_downgrade'] ?? false)
            && self::isOlderEngineVersion($release->version, $state->engine_version)) {
            return ['downgrade_not_allowed', sprintf('The device runs engine %s, which is newer than %s. Set allow_downgrade to roll it back.', $state->engine_version, $release->version)];
        }

        // DMS Native Protection (experimental): refuse what cannot work, with a code the page and the API can show.
        if ($action === ProtectionActionCatalog::NATIVE_INSTALL) {
            $block = NativeInstallFacts::installBlock($device, $state, $params);
            if ($block !== null) {
                return $block;
            }
        }
        if (in_array($action, [ProtectionActionCatalog::NATIVE_UNINSTALL, ProtectionActionCatalog::NATIVE_BOOT_ONCE], true)) {
            $block = NativeInstallFacts::layoutRequiredBlock($state);
            if ($block !== null) {
                return $block;
            }
        }

        if ($action === ProtectionActionCatalog::WAKE_ON_LAN
            && empty($params['known_off'])
            && ! ProtectionStatus::isOffline($device->last_seen_at, $this->settings->offlineAfterMinutes())) {
            return ['target_online', 'The device checked in recently and is already online.'];
        }

        return null;
    }

    /**
     * True when the last report lists providers, has no active one, and none of the mode providers is available. The recovery provider
     * only runs operations, never a mode, so it does not count. No report or no provider list means "unknown": the device decides.
     */
    private static function noProviderReady(DeviceProtectionState $state): bool
    {
        $providers = is_array($state->providers) ? $state->providers : [];
        if ($state->active_provider !== null || $providers === []) {
            return false;
        }
        foreach ($providers as $provider) {
            if (is_array($provider) && ($provider['id'] ?? null) !== 'recovery' && ($provider['available'] ?? false) === true) {
                return false;
            }
        }

        return true;
    }

    /**
     * True only when both are plain x.y.z versions and the candidate is lower. Any other format is left to the agent's own check.
     */
    private static function isOlderEngineVersion(string $candidate, ?string $installed): bool
    {
        $plain = '/^\d+\.\d+\.\d+$/';
        if ($installed === null || preg_match($plain, $candidate) !== 1 || preg_match($plain, $installed) !== 1) {
            return false;
        }

        return version_compare($candidate, $installed, '<');
    }

    /**
     * @return Collection<string,Device> keyed by device id
     */
    private function resolveDevices(CommandSubmission $submission): Collection
    {
        $deviceIds = collect($submission->deviceIds)->filter(fn ($id) => is_string($id) && $id !== '')->map(fn ($id) => strtolower($id))->unique()->values();
        $groupIds = collect($submission->groupIds)->filter(fn ($id) => is_string($id) && $id !== '')->map(fn ($id) => strtolower($id))->unique()->values();

        if (! $submission->allDevices && $deviceIds->isEmpty() && $groupIds->isEmpty()) {
            throw ProtectionException::validation(['targets' => ['Select at least one device, one group, or all devices.']]);
        }

        $devices = new Collection();
        if ($submission->allDevices) {
            $devices = Device::query()->get()->keyBy('id');
        } else {
            if ($deviceIds->isNotEmpty()) {
                $found = Device::query()->whereIn('id', $deviceIds->all())->get()->keyBy('id');
                $missing = $deviceIds->reject(fn ($id) => $found->has($id))->values()->all();
                if ($missing !== []) {
                    throw ProtectionException::rule('unknown_devices', 'Some devices were not found.', 422, ['device_ids' => $missing]);
                }
                $devices = $devices->union($found);
            }
            if ($groupIds->isNotEmpty()) {
                $groups = DeviceGroup::query()->whereIn('id', $groupIds->all())->get(['id'])->pluck('id');
                $missing = $groupIds->reject(fn ($id) => $groups->contains($id))->values()->all();
                if ($missing !== []) {
                    throw ProtectionException::rule('unknown_groups', 'Some groups were not found.', 422, ['group_ids' => $missing]);
                }
                $memberIds = DB::table('device_group_memberships')->whereIn('device_group_id', $groupIds->all())->pluck('device_id')->unique()->all();
                $devices = $devices->union(Device::query()->whereIn('id', $memberIds)->get()->keyBy('id'));
            }
        }

        if ($devices->isEmpty()) {
            throw ProtectionException::rule('no_targets', 'The selected targets contain no devices.');
        }
        if ($devices->count() > self::MAX_TARGETS) {
            throw ProtectionException::rule('too_many_targets', sprintf('At most %d devices can be targeted by one request.', self::MAX_TARGETS), 422, ['count' => $devices->count()]);
        }

        return $devices;
    }

    private function loadRelease(string $releaseId): ProtectionEngineRelease
    {
        $release = ProtectionEngineRelease::query()->find($releaseId);
        if ($release === null) {
            throw ProtectionException::rule('release_not_found', 'The engine release was not found.', 404);
        }
        if ($release->status === ProtectionEngineRelease::STATUS_RETIRED) {
            throw ProtectionException::rule('release_retired', 'A retired release cannot be deployed.', 409);
        }

        return $release;
    }

    // ------------------------------------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------------------------------------

    /**
     * Stored command params: the validated intent, plus per-command identifiers that must stay stable.
     *
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function commandParams(string $action, array $params, ?array $maintenanceContext = null): array
    {
        if ($action === ProtectionActionCatalog::MAINTENANCE) {
            $params['maintenance_id'] = (string) ($maintenanceContext['maintenance_id'] ?? Str::orderedUuid());
        }

        return $params;
    }

    /**
     * A newer queued mode/configuration change replaces older queued ones for the same device, so a
     * device that was offline never replays "freeze" and then "thaw" (each possibly with a restart).
     */
    private function supersedeOlder(ProtectionCommand $newer, ?int $userId): void
    {
        $older = ProtectionCommand::query()
            ->where('device_id', $newer->device_id)
            ->where('action', $newer->action)
            ->where('id', '!=', $newer->id)
            ->whereIn('status', [ProtectionCommand::STATUS_QUEUED, ProtectionCommand::STATUS_SENT])
            ->get();

        foreach ($older as $command) {
            $this->withdrawJob($command, 'Superseded by a newer command.');
            $command->forceFill([
                'status' => ProtectionCommand::STATUS_CANCELLED,
                'finished_at' => ProtectionTime::now(),
                'error_code' => 'superseded',
                'result_summary' => ['message' => 'Superseded by command '.$newer->id.'.', 'superseded_by' => $newer->id],
            ])->save();
            $this->audit->log('protection.command.cancel', 'protection_command', $command->id, ['status' => 'queued'], ['status' => 'cancelled', 'code' => 'superseded', 'superseded_by' => $newer->id], $userId);
        }
    }

    /**
     * Removes a not-yet-started job from the delivery queue (best effort: a job already handed to a
     * check-in but not acknowledged may still be executed by the device).
     */
    private function withdrawJob(ProtectionCommand $command, string $reason): void
    {
        if ($command->job_run_id === null) {
            return;
        }

        $run = JobRun::query()->find($command->job_run_id);
        if ($run === null || $run->status !== 'pending') {
            return;
        }

        $job = $command->job_id !== null ? DmsJob::query()->find($command->job_id) : null;
        $siblings = ProtectionCommand::query()
            ->where('job_run_id', $command->job_run_id)
            ->where('id', '!=', $command->id)
            ->whereIn('status', ProtectionCommand::OPEN_STATUSES)
            ->count();

        if ($siblings > 0 && $job !== null && $job->job_type === 'wake_on_lan') {
            // A shared Wake-on-LAN job keeps waking the other targets: only drop this one.
            $payload = is_array($job->payload) ? $job->payload : [];
            $payload['targets'] = array_values(array_filter(
                (array) ($payload['targets'] ?? []),
                fn ($t) => ! is_array($t) || ($t['command_id'] ?? null) !== $command->id
            ));
            $job->forceFill(['payload' => $payload])->save();

            return;
        }

        $run->forceFill([
            'status' => 'failed',
            'finished_at' => now(),
            'next_retry_at' => null,
            'last_error' => 'cancelled: '.$reason,
        ])->save();
        if ($job !== null) {
            $job->forceFill(['status' => 'failed'])->save();
        }
    }

    private function failCommand(ProtectionCommand $command, string $code, string $reason): void
    {
        $command->forceFill([
            'status' => ProtectionCommand::STATUS_FAILED,
            'finished_at' => ProtectionTime::now(),
            'error_code' => $code,
            'result_summary' => ['message' => $reason, 'dispatch_failed' => true],
        ])->save();

        $this->audit->log('protection.command.failed', 'protection_command', $command->id, ['status' => 'queued'], ['status' => 'failed', 'code' => $code, 'reason' => $reason], $command->requested_by);
    }

    private function failMaintenanceExecution(ProtectionCommand $command, string $status, string $outcome): void
    {
        if ($command->action !== ProtectionActionCatalog::MAINTENANCE) {
            return;
        }

        MaintenanceExecution::query()
            ->where('protection_command_id', $command->id)
            ->whereIn('status', [MaintenanceExecution::STATUS_SCHEDULED, MaintenanceExecution::STATUS_DISPATCHED])
            ->update(['status' => $status, 'outcome' => $outcome, 'finished_at' => ProtectionTime::now(), 'updated_at' => now()]);
    }

    private function createApproval(string $batchId, string $action, CommandSubmission $submission, ?string $reason, int $count, ?string $tenantId): ApprovalRequest
    {
        return ApprovalRequest::query()->create([
            'id' => (string) Str::orderedUuid(),
            'tenant_id' => $tenantId,
            'request_type' => 'protection_batch',
            'request_ref_id' => $batchId,
            'risk_level' => in_array($action, [ProtectionActionCatalog::ENGINE_UNINSTALL, ...ProtectionActionCatalog::CRITICAL_ACTIONS], true) ? 'critical' : 'high',
            'reason' => mb_substr(sprintf(
                'Protection action "%s" on %d device(s) requested by %s%s',
                $action,
                $count,
                $submission->origin === 'ai' ? 'an automated assistant' : 'an operator',
                $reason !== null && $reason !== '' ? ': '.$reason : '.'
            ), 0, 1000),
            'requested_by' => $submission->requestedBy,
            'required_role' => ProtectionActionCatalog::permission($action),
            'status' => 'pending',
            'expires_at' => now()->addDay(),
        ]);
    }

    private function assertProtectionApproval(ApprovalRequest $approval): void
    {
        if ($approval->request_type !== 'protection_batch') {
            throw ProtectionException::notFound('Protection approval request not found.');
        }
    }

    private function assertDecidable(ApprovalRequest $approval, User $approver): void
    {
        if ($approval->status !== 'pending') {
            throw ProtectionException::conflict('approval_already_decided', 'This approval request was already '.$approval->status.'.', ['status' => $approval->status]);
        }

        $required = (string) ($approval->required_role ?: ProtectionActionCatalog::PERM_RECOVERY);
        if (! $approver->hasPermission($required)) {
            throw ProtectionException::forbidden('You need the '.$required.' permission to decide this approval.');
        }
    }

    private function expirePendingApproval(ApprovalRequest $approval): void
    {
        $approval->forceFill(['status' => 'expired', 'decision_note' => 'Expired before a decision was made.', 'decided_at' => now()])->save();
        ProtectionCommand::query()
            ->where('batch_id', $approval->request_ref_id)
            ->where('status', ProtectionCommand::STATUS_PENDING_APPROVAL)
            ->update(['status' => ProtectionCommand::STATUS_EXPIRED, 'error_code' => 'approval_expired', 'finished_at' => ProtectionTime::now(), 'updated_at' => now()]);
    }

    private function normalizeReason(?string $reason, bool $required): ?string
    {
        $reason = $reason !== null ? trim($reason) : null;
        if ($reason === '') {
            $reason = null;
        }
        if ($required && ($reason === null || mb_strlen($reason) < 3)) {
            throw ProtectionException::validation(['reason' => ['A reason (at least 3 characters) is required for this action.']]);
        }
        if ($reason !== null && mb_strlen($reason) > 500) {
            throw ProtectionException::validation(['reason' => ['reason may not be greater than 500 characters.']]);
        }

        return $reason;
    }

    private function normalizeIdempotencyKey(?string $key): ?string
    {
        if ($key === null || trim($key) === '') {
            return null;
        }

        $key = trim($key);
        if (strlen($key) > 128 || preg_match('/^[A-Za-z0-9._:\-]+$/', $key) !== 1) {
            throw ProtectionException::validation(['idempotency_key' => ['idempotency_key may only contain letters, digits, ".", "_", ":" and "-" (max 128).']]);
        }

        return $key;
    }

    private function normalizeExpiry(?int $minutes): int
    {
        if ($minutes === null) {
            return $this->settings->defaultCommandExpiryMinutes();
        }
        if ($minutes < 1 || $minutes > 10080) {
            throw ProtectionException::validation(['expires_in_minutes' => ['expires_in_minutes must be between 1 and 10080.']]);
        }

        return $minutes;
    }

    /**
     * @param  array<string,mixed>  $params
     */
    private function requestHash(string $action, array $params, ?string $reason, int $expiresIn): string
    {
        return hash('sha256', json_encode([
            'action' => $action,
            'params' => $this->canonicalize($params),
            'reason' => $reason,
            'expires_in' => $expiresIn,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $isList = array_is_list($value);
        $value = array_map(fn ($v) => $this->canonicalize($v), $value);
        if (! $isList) {
            ksort($value);
        }

        return $value;
    }
}
