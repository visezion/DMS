<?php

namespace App\Services\Policies;

use App\Exceptions\PrivilegedExecutionException;
use App\Models\ApprovalRequest;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Security\ActionConfirmation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Authorization for policy rules that run free-form commands as SYSTEM ("privileged" versions, see PolicyCommandClassifier).
 *
 *  - Who may write them: policies.privileged_execute (assertMayAuthor).
 *  - Password-confirmed approval: the existing approval_requests table and model, request_type policy_privileged_exec. The
 *    approval is bound to a hash of the exact version content (apply rules + removal rules), so any edit invalidates it; it
 *    expires (config policies.privileged.approval_ttl_days) unless the version was already dispatched. The admin who holds the
 *    permission confirms with their own password (confirmAndApprove): the request is recorded and approved in one step, and the
 *    version is dispatchable at once. The author may confirm; there is no second-person rule. A request opened automatically
 *    (API, catalog preset) waits for one admin with the permission to confirm it with their password.
 *  - Dispatch gate (assertDispatchable) is called by every path that queues an apply_policy job.
 *  - Emergency cancel (cancelQueued) stops queued and undelivered apply_policy jobs of a version.
 *  - Every step is written through the hash-chained AuditLogger; command text in audit rows and screens is redacted.
 */
class PrivilegedExecutionService
{
    public const REQUEST_TYPE = 'policy_privileged_exec';
    public const PERMISSION = 'policies.privileged_execute';

    public const NOT_REQUIRED = 'not_required';
    public const NEEDS_REQUEST = 'needs_request';
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const EXPIRED = 'expired';
    public const INVALIDATED = 'invalidated';
    public const REVOKED = 'revoked';

    public function __construct(
        private readonly PolicyCommandClassifier $classifier,
        private readonly PolicyRemovalRuleBuilder $removalRules,
        private readonly AuditLogger $audit,
    ) {
    }

    // ---------------------------------------------------------------- classification

    /**
     * What a version would run, from the rules in the database right now.
     *
     * @return array{class:string,commands:array<int,array<string,mixed>>,content_sha256:string,rules:array<int,array<string,mixed>>,removal:array<int,array<string,mixed>>}
     */
    public function analyze(PolicyVersion $version): array
    {
        $rules = PolicyRule::query()
            ->where('policy_version_id', $version->id)
            ->orderBy('order_index')
            ->get()
            ->map(fn (PolicyRule $rule) => [
                'type' => (string) $rule->rule_type,
                'config' => is_array($rule->rule_config) ? $rule->rule_config : [],
                'enforce' => (bool) $rule->enforce,
            ])
            ->all();
        $removal = $this->removalRules->effectiveRemovalRulesForVersion($version->id);

        return $this->analyzeRules($rules, $removal);
    }

    /**
     * @param  array<int,array<string,mixed>>  $rules
     * @param  array<int,array<string,mixed>>  $removal
     * @return array{class:string,commands:array<int,array<string,mixed>>,content_sha256:string,rules:array<int,array<string,mixed>>,removal:array<int,array<string,mixed>>}
     */
    public function analyzeRules(array $rules, array $removal): array
    {
        $classified = $this->classifier->classifyRules(array_merge($rules, $removal));

        return [
            'class' => $classified['class'],
            'commands' => $classified['commands'],
            'content_sha256' => $this->classifier->contentHash($rules, $removal),
            'rules' => $rules,
            'removal' => $removal,
        ];
    }

    /**
     * Stores the classification and content hash on the version. A change of class is audited; a change of content
     * invalidates a pending or granted approval. Call it after every change to the rules of a version.
     *
     * @return array{class:string,commands:array<int,array<string,mixed>>,content_sha256:string,rules:array<int,array<string,mixed>>,removal:array<int,array<string,mixed>>}
     */
    public function syncClassification(PolicyVersion $version, ?int $actorId = null): array
    {
        $analysis = $this->analyze($version);
        $oldClass = $version->execution_class;
        $oldHash = $version->content_sha256;

        if ($oldClass !== $analysis['class'] || $oldHash !== $analysis['content_sha256']) {
            $version->forceFill([
                'execution_class' => $analysis['class'],
                'content_sha256' => $analysis['content_sha256'],
                'classified_at' => now(),
            ])->saveQuietly();
        }

        if ($oldClass !== $analysis['class'] && ($oldClass !== null || $analysis['class'] !== PolicyCommandClassifier::STANDARD)) {
            $this->audit->log('policy.privileged.classification_changed', 'policy_version', $version->id, ['execution_class' => $oldClass], [
                'execution_class' => $analysis['class'],
                'content_sha256' => $analysis['content_sha256'],
                'commands' => $this->summaries($analysis['commands']),
            ], $actorId);
        }

        if ($oldHash !== null && $oldHash !== $analysis['content_sha256']) {
            $this->invalidateApprovals($version, $analysis['content_sha256'], $actorId);
        }

        return $analysis;
    }

    /** Records who changed the version last (an approver can never be that person) and re-classifies it. */
    public function noteEdited(PolicyVersion $version, ?int $actorId): array
    {
        $version->forceFill(['last_edited_by' => $actorId])->saveQuietly();

        return $this->syncClassification($version, $actorId);
    }

    // ---------------------------------------------------------------- who may write

    public function userMayExecutePrivileged(?User $user): bool
    {
        return $user !== null && $user->hasPermission(self::PERMISSION);
    }

    /**
     * Checks a proposed change before anything is stored: safe command parameters, and the permission when the new content
     * (or the version being edited) is privileged.
     *
     * @param  array<int,array<string,mixed>>  $rules  proposed apply rules
     * @param  array<int,array<string,mixed>>  $removal  proposed removal rules
     */
    public function assertMayAuthor(?User $user, array $rules, array $removal, ?PolicyVersion $existing = null): void
    {
        $problem = $this->classifier->parameterError(array_merge($rules, $removal));
        if ($problem !== null) {
            throw new PrivilegedExecutionException($problem, 'invalid_command', 422);
        }

        $proposed = $this->classifier->classifyRules(array_merge($rules, $removal))['class'];
        $existingPrivileged = $existing !== null && $this->analyze($existing)['class'] === PolicyCommandClassifier::PRIVILEGED;
        if (($proposed === PolicyCommandClassifier::PRIVILEGED || $existingPrivileged) && ! $this->userMayExecutePrivileged($user)) {
            $this->audit->log('policy.privileged.write_denied', 'policy_version', $existing?->id ?? '-', null, [
                'reason' => 'missing permission '.self::PERMISSION,
                'commands' => $this->summaries($this->classifier->classifyRules(array_merge($rules, $removal))['commands']),
            ], $user?->id);

            throw new PrivilegedExecutionException(
                'These rules run commands as SYSTEM on devices (or the version you are editing does). Only people with the "'.self::PERMISSION.'" permission may create or edit them. You can still use the built-in presets and every rule type that does not run a command.',
                'privileged_permission_required',
                403
            );
        }
    }

    // ---------------------------------------------------------------- approval

    /** Current state of a version: classification, approval status and the reason a dispatch would be blocked. */
    public function state(PolicyVersion $version, ?array $analysis = null): array
    {
        $analysis ??= $this->analyze($version);
        $base = ['class' => $analysis['class'], 'privileged' => $analysis['class'] === PolicyCommandClassifier::PRIVILEGED, 'content_sha256' => $analysis['content_sha256'], 'approval' => null];
        if (! $base['privileged']) {
            return $base + ['status' => self::NOT_REQUIRED, 'message' => null];
        }

        $rows = ApprovalRequest::query()
            ->where('request_type', self::REQUEST_TYPE)
            ->where('request_ref_id', $version->id)
            ->orderByDesc('created_at')
            ->get();
        $approval = $rows->firstWhere('status', 'approved') ?? $rows->firstWhere('status', 'pending') ?? $rows->first();
        if ($approval === null) {
            return $base + ['status' => self::NEEDS_REQUEST, 'message' => $this->blockedMessage($version, self::NEEDS_REQUEST)];
        }

        $status = (string) $approval->status;
        if (in_array($status, ['approved', 'pending'], true)) {
            if ((string) $approval->content_sha256 !== $analysis['content_sha256']) {
                $this->closeApproval($approval, self::INVALIDATED, 'The version changed after the request.', null, 'policy.privileged.approval_invalidated');
                $status = self::INVALIDATED;
            } elseif ($this->isExpired($approval)) {
                $this->closeApproval($approval, self::EXPIRED, 'The approval was not used in time.', null, 'policy.privileged.approval_expired');
                $status = self::EXPIRED;
            }
        }
        $status = match ($status) {
            'approved' => self::APPROVED,
            'pending' => self::PENDING,
            'rejected' => self::REJECTED,
            'expired' => self::EXPIRED,
            'invalidated' => self::INVALIDATED,
            'revoked' => self::REVOKED,
            'superseded' => self::NEEDS_REQUEST,
            default => self::NEEDS_REQUEST,
        };

        return array_merge($base, ['approval' => $approval->refresh(), 'status' => $status, 'message' => $status === self::APPROVED ? null : $this->blockedMessage($version, $status)]);
    }

    private function isExpired(ApprovalRequest $approval): bool
    {
        if ($approval->first_dispatched_at !== null || (bool) $approval->grandfathered) {
            return false; // once the version has been sent, the approval stays valid for as long as the content is unchanged
        }

        return $approval->expires_at !== null && $approval->expires_at->lt(now());
    }

    /**
     * Opens a request for the current content of a privileged version without deciding it (used when a version is created by the
     * API or from a catalog preset: nobody has confirmed yet). One admin with the permission confirms it with their password.
     */
    public function requestApproval(PolicyVersion $version, ?User $requester, string $reason): ApprovalRequest
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new PrivilegedExecutionException('Write a reason (at least 5 characters): why this version must run commands on devices.', 'reason_required', 422);
        }
        $analysis = $this->syncClassification($version, $requester?->id);
        $state = $this->state($version, $analysis);
        if (! $state['privileged']) {
            throw new PrivilegedExecutionException('This version does not run free-form commands, so it needs no approval.', 'not_privileged', 422);
        }
        if ($state['status'] === self::APPROVED) {
            throw new PrivilegedExecutionException('This version is already approved.', 'already_approved', 409);
        }
        if ($state['status'] === self::PENDING) {
            throw new PrivilegedExecutionException('There is already a request waiting for confirmation.', 'already_pending', 409);
        }

        $approval = ApprovalRequest::query()->create([
            'request_type' => self::REQUEST_TYPE,
            'request_ref_id' => $version->id,
            'risk_level' => 'high',
            'reason' => mb_substr(PolicyCommandRedactor::redact($reason), 0, 1000),
            'requested_by' => $requester?->id,
            'required_role' => self::PERMISSION,
            'status' => 'pending',
            'expires_at' => now()->addDays($this->ttlDays()),
            'content_sha256' => $analysis['content_sha256'],
        ]);

        $this->audit->log('policy.privileged.approval_requested', 'policy_version', $version->id, null, $this->auditContext($version, $analysis, $approval), $requester?->id);

        return $approval;
    }

    /**
     * One step for the user: the admin confirms with their own password, the request is recorded (or an open one is used) and
     * approved in their name, and the version is dispatchable at once. A wrong password changes nothing.
     */
    public function confirmAndApprove(PolicyVersion $version, User $user, string $reason, mixed $password): ApprovalRequest
    {
        $this->assertDecider($user);
        $reason = $this->requireReason($reason);
        $analysis = $this->syncClassification($version, $user->id);
        $state = $this->state($version, $analysis);
        if (! $state['privileged']) {
            throw new PrivilegedExecutionException('This version does not run free-form commands, so it needs no approval.', 'not_privileged', 422);
        }
        if ($state['status'] === self::APPROVED) {
            throw new PrivilegedExecutionException('This version is already approved.', 'already_approved', 409);
        }
        app(ActionConfirmation::class)->require($user, $password, 'policy.privileged', 'policy_version', (string) $version->id);

        return DB::transaction(function () use ($version, $user, $reason, $state): ApprovalRequest {
            if ($state['status'] !== self::PENDING || $state['approval'] === null) {
                $this->requestApproval($version, $user, $reason);
            }

            return $this->approveConfirmed($version, $user, $reason);
        });
    }

    /** Approves the open request; the password is asked (the requester or author may approve). */
    public function approve(PolicyVersion $version, User $approver, string $reason, mixed $password = null): ApprovalRequest
    {
        $this->assertDecider($approver);
        $reason = $this->requireReason($reason);
        $this->pendingFor($version, $approver);
        app(ActionConfirmation::class)->require($approver, $password, 'policy.privileged', 'policy_version', (string) $version->id);

        return $this->approveConfirmed($version, $approver, $reason);
    }

    /** Marks the open request approved; the password was already confirmed by the caller. */
    private function approveConfirmed(PolicyVersion $version, User $approver, string $reason): ApprovalRequest
    {
        [$approval, $analysis] = $this->pendingFor($version, $approver);
        $approval->update([
            'status' => 'approved',
            'decided_by' => $approver->id,
            'decided_at' => now(),
            'decision_note' => $reason,
            'expires_at' => now()->addDays($this->ttlDays()),
        ]);
        $this->audit->log('policy.privileged.approved', 'policy_version', $version->id, ['status' => 'pending'], ['status' => 'approved', 'reason' => $reason, 'confirmation' => 'password'] + $this->auditContext($version, $analysis, $approval), $approver->id);

        return $approval->refresh();
    }

    public function reject(PolicyVersion $version, User $decider, string $reason): ApprovalRequest
    {
        $this->assertDecider($decider);
        $reason = $this->requireReason($reason);
        [$approval, $analysis] = $this->pendingFor($version, $decider);

        $approval->update(['status' => 'rejected', 'decided_by' => $decider->id, 'decided_at' => now(), 'decision_note' => $reason]);
        $this->audit->log('policy.privileged.rejected', 'policy_version', $version->id, ['status' => 'pending'], ['status' => 'rejected', 'reason' => $reason] + $this->auditContext($version, $analysis, $approval), $decider->id);

        return $approval->refresh();
    }

    private function assertDecider(User $user): void
    {
        if (! $this->userMayExecutePrivileged($user)) {
            throw new PrivilegedExecutionException('You need the "'.self::PERMISSION.'" permission to approve, reject or cancel privileged policies.', 'privileged_permission_required', 403);
        }
    }

    private function requireReason(string $reason): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new PrivilegedExecutionException('Write a reason (at least 5 characters). It is stored with the decision.', 'reason_required', 422);
        }

        return mb_substr(PolicyCommandRedactor::redact($reason), 0, 1000);
    }

    /** @return array{0:ApprovalRequest,1:array<string,mixed>} */
    private function pendingFor(PolicyVersion $version, User $actor): array
    {
        $analysis = $this->syncClassification($version, $actor->id);
        $state = $this->state($version, $analysis);
        if (! $state['privileged']) {
            throw new PrivilegedExecutionException('This version does not run free-form commands, so there is nothing to decide.', 'not_privileged', 422);
        }
        if ($state['status'] !== self::PENDING || $state['approval'] === null) {
            throw new PrivilegedExecutionException($state['status'] === self::APPROVED
                ? 'This version is already approved.'
                : (string) ($state['message'] ?? 'There is no request waiting for a decision.'), 'no_pending_request', 409);
        }

        return [$state['approval'], $analysis];
    }

    private function closeApproval(ApprovalRequest $approval, string $status, string $note, ?int $actorId, string $auditAction): void
    {
        $before = (string) $approval->status;
        $approval->update(['status' => $status, 'decision_note' => trim(((string) $approval->decision_note).' '.$note)]);
        $this->audit->log($auditAction, 'policy_version', (string) $approval->request_ref_id, ['status' => $before], ['status' => $status, 'approval_id' => $approval->id, 'note' => $note], $actorId);
    }

    private function invalidateApprovals(PolicyVersion $version, string $currentHash, ?int $actorId): void
    {
        ApprovalRequest::query()
            ->where('request_type', self::REQUEST_TYPE)
            ->where('request_ref_id', $version->id)
            ->whereIn('status', ['pending', 'approved'])
            ->where(fn ($q) => $q->whereNull('content_sha256')->orWhere('content_sha256', '!=', $currentHash))
            ->get()
            ->each(fn (ApprovalRequest $approval) => $this->closeApproval($approval, self::INVALIDATED, 'The version changed after the request.', $actorId, 'policy.privileged.approval_invalidated'));
    }

    /** Marks pending requests and unused approvals that ran out of time as expired (audited). Safe to call often. */
    public function expireStale(): int
    {
        $count = 0;
        ApprovalRequest::query()
            ->where('request_type', self::REQUEST_TYPE)
            ->whereIn('status', ['pending', 'approved'])
            ->whereNull('first_dispatched_at')
            ->where('grandfathered', false)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->get()
            ->each(function (ApprovalRequest $approval) use (&$count): void {
                $this->closeApproval($approval, self::EXPIRED, 'The approval was not used in time.', null, 'policy.privileged.approval_expired');
                $count++;
            });

        return $count;
    }

    // ---------------------------------------------------------------- dispatch gate

    /**
     * Throws when sending this version to a device or group would break the rules. Every path that queues an apply_policy job
     * for a policy version calls this first. A refusal is audited.
     *
     * @param  bool  $scopeConfirmed  the person confirmed that a wide target is intended (the limit is policies.privileged.max_devices)
     */
    public function assertDispatchable(PolicyVersion $version, string $targetType, string $targetId, ?int $actorId = null, bool $scopeConfirmed = false): void
    {
        $analysis = $this->syncClassification($version, $actorId);
        $state = $this->state($version, $analysis);
        if (! $state['privileged']) {
            return;
        }

        if ($state['status'] !== self::APPROVED) {
            $this->refuse($version, $analysis, $state['status'], $targetType, $targetId, $actorId, (string) $state['message'], 'approval_required');
        }

        $approval = $state['approval'];
        $max = $this->maxDevices();
        if (! $scopeConfirmed && ! (bool) $approval?->grandfathered && $max > 0) {
            $count = $this->deviceCount($targetType, $targetId);
            if ($count > $max) {
                $this->refuse($version, $analysis, 'scope_too_wide', $targetType, $targetId, $actorId,
                    "This policy version runs commands as SYSTEM and this target has {$count} devices (limit {$max}). Tick \"I confirm this wide scope\" to send it anyway, or assign it to a smaller group first.",
                    'scope_confirmation_required');
            }
        }
    }

    private function refuse(PolicyVersion $version, array $analysis, string $why, string $targetType, string $targetId, ?int $actorId, string $message, string $code): never
    {
        $this->audit->log('policy.privileged.dispatch_blocked', 'policy_version', $version->id, null, [
            'why' => $why,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'content_sha256' => $analysis['content_sha256'],
        ], $actorId);

        throw new PrivilegedExecutionException($message, $code, 409);
    }

    /** Call after the apply_policy job exists: starts the "used" state of the approval (no more expiry) and audits the dispatch. */
    public function recordDispatch(PolicyVersion $version, string $targetType, string $targetId, ?int $actorId, ?string $jobId, bool $cleanup = false): void
    {
        $analysis = $this->analyze($version);
        if ($analysis['class'] !== PolicyCommandClassifier::PRIVILEGED) {
            return;
        }
        ApprovalRequest::query()
            ->where('request_type', self::REQUEST_TYPE)
            ->where('request_ref_id', $version->id)
            ->where('status', 'approved')
            ->whereNull('first_dispatched_at')
            ->update(['first_dispatched_at' => now()]);

        $this->audit->log('policy.privileged.dispatch', 'policy_version', $version->id, null, [
            'job_id' => $jobId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'cleanup' => $cleanup,
            'content_sha256' => $analysis['content_sha256'],
            'commands' => $this->summaries($analysis['commands']),
        ], $actorId);
    }

    /**
     * A raw apply_policy payload (Jobs page, API, re-run of a job). Rules that run commands are only allowed when they come from an
     * approved policy version: the payload names it and carries no command text the version does not have.
     *
     * @param  array<string,mixed>  $payload
     */
    public function assertPayloadAllowed(array $payload, ?int $actorId = null): void
    {
        $problem = $this->payloadProblem($payload, $actorId);
        if ($problem === null) {
            return;
        }
        $this->audit->log('policy.privileged.dispatch_blocked', 'policy_version', $problem['version_id'] ?? '-', null, [
            'why' => $problem['code'],
            'target' => 'payload',
            'commands' => $problem['commands'],
        ], $actorId);

        throw new PrivilegedExecutionException($problem['message'], $problem['code'], $problem['status']);
    }

    /**
     * Delivery-time check: a queued apply_policy run that would carry commands of a version that is no longer approved (cancelled,
     * edited, expired, revoked) is not handed to the device. The run is cancelled and the refusal audited once.
     */
    public function blockDelivery(DmsJob $job, JobRun $run): bool
    {
        $payload = is_array($job->payload) ? $job->payload : [];
        $problem = $this->payloadProblem($payload, null);
        if ($problem === null) {
            return false;
        }
        $run->update(['status' => 'cancelled', 'finished_at' => now()]);
        if (! JobRun::query()->where('job_id', $job->id)->whereIn('status', ['pending', 'acked', 'running'])->exists()) {
            $job->update(['status' => 'cancelled']);
        }
        $this->audit->log('policy.privileged.dispatch_blocked', 'policy_version', $problem['version_id'] ?? '-', null, [
            'why' => $problem['code'],
            'target' => 'delivery',
            'job_id' => $job->id,
            'device_id' => $run->device_id,
            'commands' => $problem['commands'],
        ]);

        return true;
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array{code:string,message:string,status:int,version_id:?string,commands:array<int,array<string,mixed>>}|null
     */
    private function payloadProblem(array $payload, ?int $actorId): ?array
    {
        $rules = is_array($payload['rules'] ?? null) ? array_values(array_filter($payload['rules'], 'is_array')) : [];
        $classified = $this->classifier->classifyRules($rules);
        if ($classified['class'] !== PolicyCommandClassifier::PRIVILEGED) {
            return null;
        }
        $commands = $this->summaries($classified['commands']);
        $fail = fn (string $code, string $message, int $status, ?string $versionId = null) => [
            'code' => $code, 'message' => $message, 'status' => $status, 'version_id' => $versionId, 'commands' => $commands,
        ];

        $problem = $this->classifier->parameterError($rules);
        if ($problem !== null) {
            return $fail('invalid_command', $problem, 422);
        }

        $versionId = trim((string) ($payload['policy_version_id'] ?? ''));
        $version = $versionId !== '' ? PolicyVersion::query()->find($versionId) : null;
        if ($version === null) {
            return $fail('raw_privileged_payload', 'This job would run commands as SYSTEM. Rules that run commands can only be sent from an approved policy version: put them in a policy, confirm it with your password, then assign it.', 403);
        }

        $analysis = $this->syncClassification($version, $actorId);
        $own = array_flip(array_map(fn ($c) => PolicyCommandClassifier::hashText($c['text']), $analysis['commands']));
        // What DMS itself makes of the version when it sends it (escaped quotes in scheduled-task commands, the script built from
        // reboot-restore options) is the version's own text too; without this every such job was cancelled at delivery.
        foreach ($this->classifier->classifyRules(app(PolicyDispatchService::class)->dispatchRules($version))['commands'] as $command) {
            $own[PolicyCommandClassifier::hashText($command['text'])] = true;
        }
        foreach ($classified['commands'] as $command) {
            if (! $command['vetted'] && ! isset($own[PolicyCommandClassifier::hashText($command['text'])])) {
                return $fail('payload_not_in_version', 'The job carries command text that is not part of policy version '.$version->version_number.'. Change it in the policy and get the new content approved.', 403, $version->id);
            }
        }
        $state = $this->state($version, $analysis);
        if ($state['status'] === self::NOT_REQUIRED) {
            // Every command is shipped text or DMS's own form of the version, whose stored rules run nothing a person wrote.
            return null;
        }
        if ($state['status'] !== self::APPROVED) {
            return $fail('approval_required', (string) $state['message'], 409, $version->id);
        }

        return null;
    }

    // ---------------------------------------------------------------- emergency cancel

    /**
     * Cancels every queued or undelivered apply_policy job of a version (pending runs are cancelled; a run a device already
     * started is left to finish) and, by default, revokes the approval so nothing is queued again until a new approval.
     *
     * @return array{jobs:int,runs:int,revoked:bool}
     */
    public function cancelQueued(PolicyVersion $version, User $actor, string $reason, bool $revoke = true): array
    {
        $this->assertDecider($actor);
        $reason = $this->requireReason($reason);

        $jobs = 0;
        $runs = 0;
        DmsJob::query()
            ->where('job_type', 'apply_policy')
            ->whereIn('status', ['queued', 'running'])
            ->get()
            ->filter(fn (DmsJob $job) => (string) (is_array($job->payload) ? ($job->payload['policy_version_id'] ?? '') : '') === (string) $version->id)
            ->each(function (DmsJob $job) use (&$jobs, &$runs): void {
                $cancelled = JobRun::query()->where('job_id', $job->id)->where('status', 'pending')->update(['status' => 'cancelled', 'finished_at' => now()]);
                $runs += $cancelled;
                $active = JobRun::query()->where('job_id', $job->id)->whereIn('status', ['pending', 'acked', 'running'])->exists();
                if (! $active) {
                    $job->update(['status' => 'cancelled']);
                    $jobs++;
                } elseif ($cancelled > 0) {
                    $jobs++;
                }
            });

        $revoked = false;
        if ($revoke) {
            $revoked = ApprovalRequest::query()
                ->where('request_type', self::REQUEST_TYPE)
                ->where('request_ref_id', $version->id)
                ->whereIn('status', ['pending', 'approved'])
                ->update(['status' => 'revoked', 'decision_note' => 'Cancelled by '.$actor->email.': '.$reason]) > 0;
        }

        $this->audit->log('policy.privileged.cancelled', 'policy_version', $version->id, null, [
            'reason' => $reason,
            'jobs_cancelled' => $jobs,
            'runs_cancelled' => $runs,
            'approval_revoked' => $revoked,
        ], $actor->id);

        return ['jobs' => $jobs, 'runs' => $runs, 'revoked' => $revoked];
    }

    // ---------------------------------------------------------------- display

    /**
     * Everything a policy page shows about a version: state plus redacted command text. Never contains a secret.
     *
     * @return array<string,mixed>
     */
    public function describe(PolicyVersion $version): array
    {
        $analysis = $this->analyze($version);
        $state = $this->state($version, $analysis);
        $approval = $state['approval'];
        $max = $this->maxDevices();
        $author = $version->created_by ? User::query()->find($version->created_by) : null;

        return [
            'class' => $state['class'],
            'privileged' => $state['privileged'],
            'status' => $state['status'],
            'message' => $state['message'],
            'commands' => $this->summaries($analysis['commands']),
            'approval' => $approval === null ? null : [
                'requested_by' => $approval->requested_by ? User::query()->find($approval->requested_by)?->email : null,
                'reason' => $approval->reason,
                'decided_by' => $approval->decided_by ? User::query()->find($approval->decided_by)?->email : null,
                'decision_note' => $approval->decision_note,
                'decided_at' => $approval->decided_at,
                'expires_at' => $approval->expires_at,
                'grandfathered' => (bool) $approval->grandfathered,
                'dispatched' => $approval->first_dispatched_at !== null,
            ],
            'author' => $author?->email,
            'max_devices' => $max,
            'content_sha256' => $state['content_sha256'],
        ];
    }

    /**
     * @param  array<int,array<string,mixed>>  $commands
     * @return array<int,array{rule:int,type:string,field:string,command:string,vetted:bool}>
     */
    public function summaries(array $commands): array
    {
        return array_map(fn (array $c) => [
            'rule' => (int) $c['rule'],
            'type' => (string) $c['type'],
            'field' => (string) $c['field'],
            'command' => $this->clip(PolicyCommandRedactor::redact((string) $c['text']), 300),
            'vetted' => (bool) $c['vetted'],
        ], array_slice($commands, 0, 20));
    }

    private function clip(string $text, int $max): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max).'...' : $text;
    }

    /** @return array<string,mixed> */
    private function auditContext(PolicyVersion $version, array $analysis, ApprovalRequest $approval): array
    {
        return [
            'approval_id' => $approval->id,
            'policy_id' => $version->policy_id,
            'version_number' => $version->version_number,
            'content_sha256' => $analysis['content_sha256'],
            'commands' => $this->summaries($analysis['commands']),
        ];
    }

    /** English label of an approval status (the pages translate it). */
    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::NEEDS_REQUEST => 'No approval yet',
            self::PENDING => 'Waiting for confirmation',
            self::APPROVED => 'Approved',
            self::REJECTED => 'Rejected',
            self::EXPIRED => 'Approval expired',
            self::INVALIDATED => 'Edited after approval',
            self::REVOKED => 'Cancelled and revoked',
            default => 'Not required',
        };
    }

    /** Messages carry no names so every one is a fixed sentence the Turkish dictionary can translate (numbers are templated). */
    private function blockedMessage(PolicyVersion $version, string $status): string
    {
        $days = $this->ttlDays();

        return match ($status) {
            self::NEEDS_REQUEST => 'This policy version runs commands as SYSTEM and has no approval. It was not sent to any device. Confirm it with your password on the policy page (needs the "'.self::PERMISSION.'" permission).',
            self::PENDING => 'This policy version runs commands as SYSTEM and is waiting for confirmation with a password. It was not sent to any device.',
            self::REJECTED => 'This policy version was rejected by an approver and was not sent to any device. Change it and ask again.',
            self::EXPIRED => 'This policy version had an approval that expired because it was not sent within '.$days.' days. It was not sent to any device. Ask for a new approval.',
            self::INVALIDATED => 'This policy version was edited after it was approved, so the approval no longer applies. It was not sent to any device. Ask for a new approval.',
            self::REVOKED => 'This policy version was cancelled and its approval revoked. It was not sent to any device. Ask for a new approval.',
            default => 'This policy version needs approval before it can be sent to devices.',
        };
    }

    public function ttlDays(): int
    {
        return max(1, (int) config('policies.privileged.approval_ttl_days', 7));
    }

    public function maxDevices(): int
    {
        return max(0, (int) config('policies.privileged.max_devices', 25));
    }

    private function deviceCount(string $targetType, string $targetId): int
    {
        if ($targetType === 'device') {
            return 1;
        }

        return count(app(PolicyDispatchService::class)->groupDeviceIdsInTenant($targetId));
    }

    /** @return Collection<int,ApprovalRequest> */
    public function approvalsFor(PolicyVersion $version): Collection
    {
        return ApprovalRequest::query()->where('request_type', self::REQUEST_TYPE)->where('request_ref_id', $version->id)->orderByDesc('created_at')->get();
    }
}
