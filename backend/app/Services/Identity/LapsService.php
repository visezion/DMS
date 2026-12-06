<?php

namespace App\Services\Identity;

use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\Identity\LapsAccount;
use App\Models\JobRun;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * Local-admin password rotation with escrow (LAPS-like, because Windows LAPS cannot back up without AD or Entra).
 * The agent generates the password, seals it to the server key (LapsCrypto) and returns it in the job result; this
 * service stores the sealed blob. The password never exists on the server except while an authorised person reveals it.
 */
class LapsService
{
    public const APPROVAL_TYPE = 'laps_reveal';
    public const PASSWORD_LENGTH = 24;

    public function __construct(
        private readonly LapsCrypto $crypto,
        private readonly IdentityJobs $jobs,
        private readonly IdentitySettings $settings,
        private readonly AuditLogger $audit,
    ) {
    }

    public function enroll(Device $device, string $accountName, ?int $actor = null, ?int $intervalHours = null): LapsAccount
    {
        $accountName = trim($accountName);
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._ -]{0,62}$/', $accountName)) {
            throw new DirectoryException('Use a plain local account name (letters, digits, space . _ -), at most 64 characters.');
        }
        $account = LapsAccount::query()->firstOrCreate(
            ['device_id' => $device->id, 'account_name' => $accountName],
            ['rotation_interval_hours' => max(1, $intervalHours ?? $this->settings->int('identity.laps.interval_hours')), 'status' => 'pending']
        );
        $this->audit->log('laps.enrolled', 'laps_account', $account->id, null, ['device_id' => $device->id, 'account' => $accountName], $actor);
        $this->queueRotate($account, $actor, 'enrolled');

        return $account;
    }

    public function queueRotate(LapsAccount $account, ?int $actor, string $reason): DmsJob
    {
        $key = $this->crypto->activeKey();
        $generation = $account->generation + 1;
        $job = $this->jobs->queue($account->device_id, IdentityJobs::ROTATE, [
            'laps_account_id' => $account->id,
            'account' => $account->account_name,
            'generation' => $generation,
            'password_length' => self::PASSWORD_LENGTH,
            'key_id' => $key->id,
            'server_public_key' => $this->crypto->publicKeyB64($key),
            'reason' => mb_substr($reason, 0, 120),
        ], $actor, 120);
        $account->forceFill(['status' => $account->sealed ? 'rotating' : 'pending', 'last_job_id' => $job->id, 'reveal_rotation_due_at' => null])->save();
        $this->audit->log('laps.rotation_queued', 'laps_account', $account->id, null, ['job_id' => $job->id, 'reason' => $reason, 'generation' => $generation], $actor);

        return $job;
    }

    /**
     * Called when a local_admin_rotate job run finished. Stores the sealed secret and removes it from the job result.
     */
    public function ingestRotationResult(JobRun $run, DmsJob $job): void
    {
        $payload = is_array($job->payload) ? $job->payload : [];
        $account = LapsAccount::query()->find((string) ($payload['laps_account_id'] ?? ''));
        if (! $account || $account->device_id !== $run->device_id) {
            return;
        }
        $result = is_array($run->result_payload) ? $run->result_payload : [];
        if ($run->status !== 'success') {
            $account->forceFill(['status' => $account->sealed ? 'ok' : 'failed', 'last_error' => mb_substr((string) ($result['error'] ?? $run->last_error ?? 'The computer could not change the password.'), 0, 500)])->save();
            $this->audit->log('laps.rotation_failed', 'laps_account', $account->id, null, ['job_id' => $job->id], null, $run->device_id);

            return;
        }
        $sealed = (string) ($result['sealed'] ?? '');
        $generation = (int) ($result['generation'] ?? ($payload['generation'] ?? $account->generation + 1));
        if ($sealed === '' || $generation <= $account->generation) {
            return; // nothing new (or a replayed older result)
        }
        $verifyError = null;
        try {
            $this->crypto->open($sealed, $account->device_id, $account->account_name);
        } catch (Throwable $e) {
            $verifyError = 'The new password was stored but could not be verified: '.$e->getMessage();
        }
        $parts = explode('.', $sealed);
        $account->forceFill([
            'sealed' => $sealed, 'key_id' => $parts[1] ?? null, 'generation' => $generation, 'status' => 'ok',
            'rotated_at' => now(), 'next_rotation_at' => now()->addHours(max(1, $account->rotation_interval_hours)),
            'last_error' => $verifyError,
        ])->save();
        $result['sealed'] = '[escrowed]';
        $run->forceFill(['result_payload' => $result])->saveQuietly();
        $this->audit->log('laps.rotated', 'laps_account', $account->id, null, ['generation' => $generation, 'verified' => $verifyError === null], null, $run->device_id);
    }

    /**
     * Whether $user may reveal now; returns the approval to consume when approval is required.
     */
    public function approvalFor(LapsAccount $account, User $user): ?ApprovalRequest
    {
        return ApprovalRequest::query()
            ->where('request_type', self::APPROVAL_TYPE)->where('request_ref_id', $account->id)
            ->where('requested_by', $user->id)->where('status', 'approved')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('created_at')->first();
    }

    public function requestReveal(LapsAccount $account, User $user, string $reason): ApprovalRequest
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new DirectoryException('Say why you need the password; it is recorded in the audit log.');
        }
        $existing = ApprovalRequest::query()->where('request_type', self::APPROVAL_TYPE)->where('request_ref_id', $account->id)
            ->where('requested_by', $user->id)->where('status', 'pending')->first();
        if ($existing) {
            return $existing;
        }
        $approval = ApprovalRequest::query()->create([
            'request_type' => self::APPROVAL_TYPE, 'request_ref_id' => $account->id, 'risk_level' => 'high', 'reason' => mb_substr($reason, 0, 1000),
            'requested_by' => $user->id, 'status' => 'pending', 'expires_at' => now()->addHours(4),
        ]);
        $this->audit->log('laps.reveal_requested', 'laps_account', $account->id, null, ['approval_id' => $approval->id, 'reason' => $reason], $user->id);

        return $approval;
    }

    public function decide(ApprovalRequest $approval, User $approver, bool $approve, ?string $note = null): ApprovalRequest
    {
        if (! in_array($approval->request_type, [self::APPROVAL_TYPE], true) || $approval->status !== 'pending') {
            throw new DirectoryException('This request is no longer waiting for a decision.');
        }
        if ($approval->expires_at !== null && $approval->expires_at->isPast()) {
            $approval->update(['status' => 'expired']);
            throw new DirectoryException('This request has expired.');
        }
        if ((int) $approval->requested_by === (int) $approver->id) {
            throw new DirectoryException('A second person has to decide: you cannot approve your own request.');
        }
        $approval->update([
            'status' => $approve ? 'approved' : 'rejected', 'decided_by' => $approver->id, 'decided_at' => now(),
            'decision_note' => $note !== null ? mb_substr($note, 0, 500) : null,
            'expires_at' => $approve ? now()->addMinutes(30) : $approval->expires_at,
        ]);
        $this->audit->log($approve ? 'laps.reveal_approved' : 'laps.reveal_rejected', 'laps_account', $approval->request_ref_id, null, ['approval_id' => $approval->id], $approver->id);

        return $approval;
    }

    /**
     * Reveals the password. Requires directory.laps.reveal, the person's current console password, a reason, and (when the
     * policy says so) a second person's approval. Schedules an automatic rotation afterwards.
     */
    public function reveal(LapsAccount $account, User $user, string $currentPassword, string $reason): string
    {
        if (! $user->hasPermission('directory.laps.reveal')) {
            throw new DirectoryException('You are not allowed to reveal local administrator passwords.');
        }
        if (! Hash::check($currentPassword, (string) $user->password)) {
            $this->audit->log('laps.reveal_denied', 'laps_account', $account->id, null, ['why' => 're-authentication failed'], $user->id);
            throw new DirectoryException('Your password was not accepted.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new DirectoryException('Say why you need the password; it is recorded in the audit log.');
        }
        if (! $account->sealed) {
            throw new DirectoryException('No password has been stored for this account yet.');
        }
        $approval = null;
        if ($this->settings->bool('identity.laps.reveal_requires_approval')) {
            $approval = $this->approvalFor($account, $user);
            if (! $approval) {
                $this->audit->log('laps.reveal_denied', 'laps_account', $account->id, null, ['why' => 'approval required'], $user->id);
                throw new DirectoryException('A second person has to approve this first. Send an approval request.');
            }
        }
        try {
            $plain = $this->crypto->open((string) $account->sealed, $account->device_id, $account->account_name);
        } catch (Throwable $e) {
            throw new DirectoryException('The stored password could not be opened: '.$e->getMessage());
        }
        if ($approval) {
            $approval->update(['status' => 'executed']);
        }
        $minutes = max(1, $this->settings->int('identity.laps.rotate_after_reveal_minutes'));
        $account->forceFill([
            'last_revealed_at' => now(), 'last_revealed_by' => $user->id,
            'reveal_rotation_due_at' => $account->rotate_after_reveal ? now()->addMinutes($minutes) : null,
        ])->save();
        $this->audit->log('laps.revealed', 'laps_account', $account->id, null, [
            'device_id' => $account->device_id, 'account' => $account->account_name, 'reason' => mb_substr($reason, 0, 500),
            'approval_id' => $approval?->id, 'rotation_due_in_minutes' => $account->rotate_after_reveal ? $minutes : null,
        ], $user->id);

        return $plain;
    }

    /** Queues every rotation that is due (schedule, or the delay after a reveal). @return int number queued */
    public function queueDue(): int
    {
        $n = 0;
        $due = LapsAccount::query()->where(function ($q) {
            $q->where(fn ($w) => $w->whereNotNull('next_rotation_at')->where('next_rotation_at', '<=', now()))
                ->orWhere(fn ($w) => $w->whereNotNull('reveal_rotation_due_at')->where('reveal_rotation_due_at', '<=', now()));
        })->limit(200)->get();
        foreach ($due as $account) {
            if ($this->jobs->inFlight($account->last_job_id)) {
                continue;
            }
            $this->queueRotate($account, null, $account->reveal_rotation_due_at !== null && $account->reveal_rotation_due_at->isPast() ? 'rotate after reveal' : 'scheduled');
            $n++;
        }

        return $n;
    }
}
