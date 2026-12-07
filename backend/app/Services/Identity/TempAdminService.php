<?php

namespace App\Services\Identity;

use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\Identity\DirectoryUser;
use App\Models\Identity\TempAdminGrant;
use App\Models\JobRun;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Carbon;

/**
 * Temporary administrator rights (just-in-time). Request and approval by the acting admin after a password confirmation (ApprovalRequest, kept for the audit trail), an agent job that adds
 * the account to the local Administrators group for N minutes, agent-enforced expiry, early revoke, full audit.
 *
 * The agent keeps the expiry on disk and removes the account on time even when the server is unreachable or the
 * computer restarts. On a DMS Freeze (restore-on-restart) computer a restart reverts the group change anyway.
 */
class TempAdminService
{
    public const APPROVAL_TYPE = 'local_admin_grant';
    public const MIN_MINUTES = 5;

    public function __construct(
        private readonly IdentityJobs $jobs,
        private readonly IdentitySettings $settings,
        private readonly AuditLogger $audit,
    ) {
    }

    public function request(Device $device, string $account, int $minutes, string $reason, ?string $ticket, User $requester, ?string $directoryUserId = null): TempAdminGrant
    {
        $max = max(self::MIN_MINUTES, $this->settings->int('identity.access.max_minutes'));
        if ($minutes < self::MIN_MINUTES || $minutes > $max) {
            throw new DirectoryException('Choose between '.self::MIN_MINUTES.' and '.$max.' minutes.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new DirectoryException('Say why the rights are needed; it is recorded in the audit log.');
        }
        if ($directoryUserId) {
            $du = DirectoryUser::query()->find($directoryUserId);
            if (! $du || $du->state !== 'active') {
                throw new DirectoryException('That person is not an active directory user.');
            }
            $account = $du->username;
        }
        $account = trim($account);
        if (! preg_match('/^(?:[A-Za-z0-9._-]{1,64}\\\\)?[A-Za-z0-9._@-]{1,64}$/', $account)) {
            throw new DirectoryException('Use an account name such as "alice", "LAB\\alice" or "alice@example.org".');
        }
        if (in_array(strtolower($account), ['administrator', 'system', 'guest', 'defaultaccount'], true)) {
            throw new DirectoryException('Built-in accounts cannot be given temporary rights this way.');
        }
        $grant = TempAdminGrant::query()->create([
            'device_id' => $device->id, 'directory_user_id' => $directoryUserId, 'account' => $account, 'reason' => mb_substr($reason, 0, 1000),
            'ticket' => $ticket !== null && trim($ticket) !== '' ? mb_substr(trim($ticket), 0, 120) : null,
            'minutes' => $minutes, 'status' => 'requested', 'requested_by' => $requester->id,
        ]);
        $approval = ApprovalRequest::query()->create([
            'request_type' => self::APPROVAL_TYPE, 'request_ref_id' => $grant->id, 'risk_level' => 'high',
            'reason' => mb_substr('Administrator rights for '.$account.' on '.($device->hostname ?? $device->id).' for '.$minutes.' min: '.$reason, 0, 1000),
            'requested_by' => $requester->id, 'status' => 'pending', 'expires_at' => now()->addHours(24),
        ]);
        $grant->forceFill(['approval_request_id' => $approval->id])->save();
        $this->audit->log('access.grant_requested', 'temp_admin_grant', $grant->id, null, ['device_id' => $device->id, 'account' => $account, 'minutes' => $minutes, 'ticket' => $grant->ticket, 'reason' => $reason], $requester->id);

        return $grant;
    }

    public function decide(TempAdminGrant $grant, User $approver, bool $approve, ?string $note = null): TempAdminGrant
    {
        if (! $approver->hasPermission('directory.access.approve')) {
            throw new DirectoryException('You are not allowed to decide on administrator rights.');
        }
        $approval = ApprovalRequest::query()->find($grant->approval_request_id);
        if ($grant->status !== 'requested' || ! $approval || $approval->status !== 'pending') {
            throw new DirectoryException('This request is no longer waiting for a decision.');
        }
        if ($approval->expires_at !== null && $approval->expires_at->isPast()) {
            $approval->update(['status' => 'expired']);
            $grant->forceFill(['status' => 'rejected'])->save();
            throw new DirectoryException('This request has expired.');
        }

        return $this->applyDecision($grant, $approval, $approver, $approve, $note);
    }

    /**
     * The one-step path: the acting admin has confirmed with their own password, so the request is recorded (audit trail),
     * approved in their name and the grant job is queued at once. The caller has already checked the password.
     */
    public function grantNow(Device $device, string $account, int $minutes, string $reason, ?string $ticket, User $admin, ?string $directoryUserId = null): TempAdminGrant
    {
        if (! $admin->hasPermission('directory.access.approve')) {
            throw new DirectoryException('You are not allowed to give administrator rights at once; ask someone with approval rights.');
        }
        $grant = $this->request($device, $account, $minutes, $reason, $ticket, $admin, $directoryUserId);
        $approval = ApprovalRequest::query()->findOrFail($grant->approval_request_id);

        return $this->applyDecision($grant, $approval, $admin, true, null);
    }

    private function applyDecision(TempAdminGrant $grant, ApprovalRequest $approval, User $approver, bool $approve, ?string $note): TempAdminGrant
    {
        $approval->update(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $approver->id, 'decided_at' => now(), 'decision_note' => $note !== null ? mb_substr($note, 0, 500) : null]);
        $grant->forceFill(['decided_by' => $approver->id, 'status' => $approve ? 'approved' : 'rejected'])->save();
        $this->audit->log($approve ? 'access.grant_approved' : 'access.grant_rejected', 'temp_admin_grant', $grant->id, null, ['account' => $grant->account, 'device_id' => $grant->device_id], $approver->id);
        if ($approve) {
            $job = $this->jobs->queue($grant->device_id, IdentityJobs::GRANT, [
                'grant_id' => $grant->id, 'account' => $grant->account, 'minutes' => $grant->minutes,
                'reason' => mb_substr($grant->reason, 0, 200), 'ticket' => $grant->ticket,
            ], $approver->id, 30, 95);
            $grant->forceFill(['grant_job_id' => $job->id])->save();
        }

        return $grant;
    }

    public function revoke(TempAdminGrant $grant, User $actor, string $why = 'revoked early'): TempAdminGrant
    {
        if (in_array($grant->status, ['requested', 'approved']) && ! $grant->granted_at) {
            ApprovalRequest::query()->whereKey($grant->approval_request_id)->where('status', 'pending')->update(['status' => 'cancelled']);
            if ($grant->grant_job_id) {
                DmsJob::query()->where('id', $grant->grant_job_id)->where('status', 'queued')->update(['status' => 'cancelled']);
                JobRun::query()->where('job_id', $grant->grant_job_id)->where('status', 'pending')->update(['status' => 'cancelled']);
            }
            $grant->forceFill(['status' => 'revoked', 'revoked_at' => now(), 'revoked_by' => $actor->id])->save();
            $this->audit->log('access.grant_cancelled', 'temp_admin_grant', $grant->id, null, ['why' => $why], $actor->id);

            return $grant;
        }
        if (! in_array($grant->status, ['active', 'revoking', 'expired', 'approved'])) {
            throw new DirectoryException('Nothing to revoke: these rights are '.$grant->status.'.');
        }
        $this->queueRevoke($grant, $actor->id);
        $grant->forceFill(['status' => 'revoking', 'revoked_by' => $actor->id])->save();
        $this->audit->log('access.grant_revoke_requested', 'temp_admin_grant', $grant->id, null, ['why' => $why], $actor->id);

        return $grant;
    }

    /** Called when a local_admin_grant / local_admin_revoke job run finished. */
    public function ingestResult(JobRun $run, DmsJob $job): void
    {
        $payload = is_array($job->payload) ? $job->payload : [];
        $grant = TempAdminGrant::query()->find((string) ($payload['grant_id'] ?? ''));
        if (! $grant || $grant->device_id !== $run->device_id) {
            return;
        }
        $result = is_array($run->result_payload) ? $run->result_payload : [];
        if ($job->job_type === IdentityJobs::GRANT) {
            if ($grant->status !== 'approved') {
                return;
            }
            if ($run->status === 'success') {
                $grantedAt = $this->time($result['granted_at'] ?? null) ?? now();
                $expires = $this->time($result['expires_at'] ?? null) ?? $grantedAt->copy()->addMinutes($grant->minutes);
                $grant->forceFill(['status' => 'active', 'granted_at' => $grantedAt, 'expires_at' => $expires, 'last_error' => null])->save();
                $this->audit->log('access.grant_started', 'temp_admin_grant', $grant->id, null, ['account' => $grant->account, 'expires_at' => $expires->toIso8601String()], null, $run->device_id);
            } elseif ($run->status === 'failed') {
                $grant->forceFill(['status' => 'failed', 'last_error' => mb_substr((string) ($result['error'] ?? $run->last_error ?? 'The computer refused.'), 0, 500)])->save();
                $this->audit->log('access.grant_failed', 'temp_admin_grant', $grant->id, null, ['error' => $grant->last_error], null, $run->device_id);
            }

            return;
        }
        if ($job->job_type === IdentityJobs::REVOKE && $run->status === 'success' && in_array($grant->status, ['revoking', 'expired', 'active'], true)) {
            $grant->forceFill(['status' => $grant->status === 'expired' ? 'expired' : 'revoked', 'revoked_at' => $grant->revoked_at ?? now()])->save();
            $this->audit->log('access.grant_ended', 'temp_admin_grant', $grant->id, null, ['account' => $grant->account], null, $run->device_id);
        }
    }

    /**
     * Server-side belt and braces: past its end time a grant is marked expired and a revoke job is queued (idempotent on the
     * agent, which normally already removed the account itself).
     *
     * @return int grants swept
     */
    public function sweepExpired(): int
    {
        $n = 0;
        foreach (TempAdminGrant::query()->where('status', 'active')->whereNotNull('expires_at')->where('expires_at', '<=', now())->limit(200)->get() as $grant) {
            $this->queueRevoke($grant, null);
            $grant->forceFill(['status' => 'expired'])->save();
            $this->audit->log('access.grant_expired', 'temp_admin_grant', $grant->id, null, ['account' => $grant->account], null, $grant->device_id);
            $n++;
        }

        return $n;
    }

    private function queueRevoke(TempAdminGrant $grant, ?int $actor): void
    {
        $job = $this->jobs->queue($grant->device_id, IdentityJobs::REVOKE, ['grant_id' => $grant->id, 'account' => $grant->account], $actor, 24 * 60, 97);
        $grant->forceFill(['revoke_job_id' => $job->id])->save();
    }

    private function time(mixed $value): ?Carbon
    {
        try {
            return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
