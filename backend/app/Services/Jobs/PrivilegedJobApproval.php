<?php

namespace App\Services\Jobs;

use App\Models\ApprovalRequest;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Policies\PolicyCommandRedactor;
use App\Services\Policies\PrivilegedExecutionService;
use App\Services\Security\ActionConfirmation;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Password-confirmed approval for raw command jobs (run_command): the script runs with the agent's rights (SYSTEM) on every target.
 *
 *  - Every new run_command job, whoever or whatever creates it (Jobs page, API, rollback of a remediation, autonomous response),
 *    starts as "awaiting_approval" (DmsJob model hook, the safety net) and is never handed to a device in that state.
 *  - An admin with policies.privileged_execute who creates one on the Jobs page (or through the API with confirm_password)
 *    confirms with their own password: the job is created held and released in the same request (confirmAndRelease/release),
 *    with an approval record in their name, so it is queued at once and the audit trail stays.
 *  - Jobs created by automation, AI or the API without confirm_password stay held until one admin with that permission confirms
 *    with their password (job page or API). No second person is needed; the requester may confirm.
 *  - The approval is bound to a hash of the exact job (type, target, payload), and check-in re-checks it, so a job whose
 *    content changed after approval is not delivered.
 *  - A held job not confirmed within the time limit expires (housekeeping). A refused job is cancelled.
 *  - Every step is audited; the script text in audit rows and on screen is redacted (passwords, tokens).
 */
class PrivilegedJobApproval
{
    public const REQUEST_TYPE = 'job_privileged_exec';
    public const STATUS = DmsJob::HELD_STATUS;
    public const JOB_TYPES = DmsJob::HELD_JOB_TYPES;

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public static function requires(string $jobType): bool
    {
        return in_array($jobType, self::JOB_TYPES, true);
    }

    /** sha256 over the job type, target and payload (keys sorted), so any change of what would run or where invalidates an approval. */
    public static function contentHash(DmsJob $job): string
    {
        $payload = is_array($job->payload) ? $job->payload : [];

        return hash('sha256', json_encode([
            'job_type' => (string) $job->job_type, 'target_type' => (string) $job->target_type, 'target_id' => (string) $job->target_id,
            'payload' => self::sorted($payload),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function mayAuthor(?User $user): bool
    {
        return $user !== null && $user->hasPermission(PrivilegedExecutionService::PERMISSION);
    }

    /**
     * Checks the password of the acting admin for a command job that is about to be created (the job id is not known yet).
     * A wrong password throws a ValidationException on confirm_password; nothing may be created then.
     */
    public function assertConfirmed(User $user, mixed $password, string $jobId = 'new'): void
    {
        if (! $this->mayAuthor($user)) {
            throw new RuntimeException('You need the "'.PrivilegedExecutionService::PERMISSION.'" permission to approve command jobs.');
        }
        app(ActionConfirmation::class)->require($user, $password, 'job.privileged', 'job', $jobId);
    }

    /**
     * One step: the admin confirms with their own password and the held command job is queued at once. The approval record is
     * created (or, for an older pending one, decided) in the admin's name, so dispatchable() is true and the audit trail stays.
     */
    public function confirmAndRelease(DmsJob $job, User $user, string $reason, mixed $password): ApprovalRequest
    {
        if ($job->status !== self::STATUS) {
            throw new RuntimeException('This job is not waiting for confirmation.');
        }
        $this->reason($reason);
        $this->assertConfirmed($user, $password, (string) $job->id);

        return $this->release($job, $user, $reason);
    }

    /**
     * Releases a held job whose password confirmation was already checked (assertConfirmed). The approval is recorded as
     * approved by $user; a pending request from before is decided instead of duplicated.
     */
    public function release(DmsJob $job, User $user, string $reason): ApprovalRequest
    {
        $reason = $this->reason($reason);
        if (! $this->mayAuthor($user)) {
            throw new RuntimeException('You need the "'.PrivilegedExecutionService::PERMISSION.'" permission to approve command jobs.');
        }

        return DB::transaction(function () use ($job, $user, $reason): ApprovalRequest {
            $pending = ApprovalRequest::query()->where('request_type', self::REQUEST_TYPE)->where('request_ref_id', $job->id)->where('status', 'pending')->latest('created_at')->first();
            $decision = ['status' => 'approved', 'decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => $reason, 'content_sha256' => self::contentHash($job)];
            if ($pending !== null) {
                $pending->update($decision);
                $approval = $pending;
            } else {
                $approval = ApprovalRequest::query()->create($decision + [
                    'request_type' => self::REQUEST_TYPE, 'request_ref_id' => $job->id, 'risk_level' => 'high', 'reason' => $reason,
                    'requested_by' => $user->id, 'required_role' => PrivilegedExecutionService::PERMISSION,
                    'expires_at' => now()->addHours($this->ttlHours()),
                ]);
            }
            $job->forceFill(['status' => 'queued'])->save();
            $this->audit->log('job.privileged.approved', 'job', $job->id, ['status' => self::STATUS], ['status' => 'queued', 'reason' => $reason, 'confirmation' => 'password'] + $this->auditView($job), $user->id);

            return $approval->refresh();
        });
    }

    /**
     * Decides a held job. Approving asks for the admin's own password (the requester may approve); refusing cancels the job.
     */
    public function decide(DmsJob $job, User $decider, bool $approve, string $reason, mixed $password = null): ApprovalRequest
    {
        if (! $this->mayAuthor($decider)) {
            throw new RuntimeException('You need the "'.PrivilegedExecutionService::PERMISSION.'" permission to approve or refuse command jobs.');
        }
        if ($approve) {
            return $this->confirmAndRelease($job, $decider, $reason, $password);
        }
        $reason = $this->reason($reason);
        if ($job->status !== self::STATUS) {
            throw new RuntimeException('This job is not waiting for confirmation.');
        }

        return DB::transaction(function () use ($job, $decider, $reason): ApprovalRequest {
            $approval = ApprovalRequest::query()->where('request_type', self::REQUEST_TYPE)->where('request_ref_id', $job->id)->where('status', 'pending')->latest('created_at')->first();
            $decision = ['status' => 'rejected', 'decided_by' => $decider->id, 'decided_at' => now(), 'decision_note' => $reason];
            if ($approval !== null) {
                $approval->update($decision);
            } else {
                $approval = ApprovalRequest::query()->create($decision + [
                    'request_type' => self::REQUEST_TYPE, 'request_ref_id' => $job->id, 'risk_level' => 'high', 'reason' => $reason,
                    'requested_by' => $decider->id, 'required_role' => PrivilegedExecutionService::PERMISSION,
                    'expires_at' => now()->addHours($this->ttlHours()), 'content_sha256' => self::contentHash($job),
                ]);
            }
            $job->forceFill(['status' => 'cancelled'])->save();
            JobRun::query()->where('job_id', $job->id)->where('status', 'pending')->update(['status' => 'cancelled', 'finished_at' => now()]);
            $this->audit->log('job.privileged.rejected', 'job', $job->id, ['status' => self::STATUS], ['status' => 'cancelled', 'reason' => $reason] + $this->auditView($job), $decider->id);

            return $approval->refresh();
        });
    }

    /**
     * @return array{status:string,approval:?ApprovalRequest}  status: not_required, needs_request, pending, approved, rejected
     */
    public function state(DmsJob $job): array
    {
        if (! self::requires((string) $job->job_type)) {
            return ['status' => 'not_required', 'approval' => null];
        }
        $latest = ApprovalRequest::query()->where('request_type', self::REQUEST_TYPE)->where('request_ref_id', $job->id)->orderByDesc('created_at')->first();
        if ($latest === null || in_array($latest->status, ['invalidated', 'expired'], true)) {
            return ['status' => 'needs_request', 'approval' => $latest];
        }
        if ($latest->status === 'pending' && $latest->expires_at !== null && $latest->expires_at->isPast()) {
            return ['status' => 'needs_request', 'approval' => $latest];
        }

        return ['status' => (string) $latest->status, 'approval' => $latest];
    }

    /** True when the job may be handed to a device: not a command job, or approved for exactly this content. */
    public function dispatchable(DmsJob $job): bool
    {
        if (! self::requires((string) $job->job_type)) {
            return true;
        }
        $approval = ApprovalRequest::query()->where('request_type', self::REQUEST_TYPE)->where('request_ref_id', $job->id)->where('status', 'approved')->orderByDesc('decided_at')->first();

        return $approval !== null && hash_equals((string) $approval->content_sha256, self::contentHash($job));
    }

    /** Housekeeping: held jobs whose request expired (or that nobody asked about within the limit) expire with their runs. */
    public function expireStale(): int
    {
        $count = 0;
        $cutoff = now()->subHours($this->ttlHours());
        foreach (DmsJob::query()->where('status', self::STATUS)->where('updated_at', '<', $cutoff)->get() as $job) {
            $state = $this->state($job);
            if ($state['status'] === 'pending' && $state['approval']?->expires_at?->isFuture()) {
                continue;
            }
            if ($state['approval'] !== null && $state['approval']->status === 'pending') {
                $state['approval']->update(['status' => 'expired']);
            }
            $job->forceFill(['status' => 'expired'])->save();
            JobRun::query()->where('job_id', $job->id)->where('status', 'pending')->update(['status' => 'expired', 'finished_at' => now()]);
            $this->audit->log('job.privileged.expired', 'job', $job->id, ['status' => self::STATUS], ['status' => 'expired'], null);
            $count++;
        }

        return $count;
    }

    /** The script of a command job with secrets masked, for the page and the audit log. */
    public static function redactedScript(DmsJob $job): string
    {
        return PolicyCommandRedactor::redact((string) (($job->payload ?? [])['script'] ?? ''));
    }

    private function ttlHours(): int
    {
        return max(1, (int) config('policies.privileged.job_approval_ttl_hours', 24));
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new RuntimeException('Write a reason (at least 5 characters): why this command must run on these devices.');
        }

        return mb_substr(PolicyCommandRedactor::redact($reason), 0, 1000);
    }

    /** @return array<string,mixed> */
    private function auditView(DmsJob $job): array
    {
        $payload = is_array($job->payload) ? $job->payload : [];

        return [
            'job_type' => $job->job_type, 'target_type' => $job->target_type, 'target_id' => $job->target_id,
            'script_sha256' => $payload['script_sha256'] ?? null, 'run_as' => $payload['run_as'] ?? null,
            'script' => mb_substr(self::redactedScript($job), 0, 2000), 'content_sha256' => self::contentHash($job),
        ];
    }

    /** @param array<mixed> $value */
    private static function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $k => $v) {
            if (is_array($v)) {
                $value[$k] = self::sorted($v);
            }
        }

        return $value;
    }
}
