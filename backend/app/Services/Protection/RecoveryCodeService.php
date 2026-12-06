<?php

namespace App\Services\Protection;

use App\Exceptions\ProtectionException;
use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\ProtectionEvent;
use App\Models\ProtectionRecoveryOperation;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Offline recovery codes (contract section 7).
 *
 * The engine shows a 9-digit challenge bound to a purpose; the administrator enters it here and receives the
 * 10-digit response:
 *
 *   HMAC-SHA256(secret, "dmsfz-recovery-v1|" + challenge_digits + "|" + purpose)
 *     -> first 8 bytes as an unsigned big-endian 64-bit integer -> mod 10^10 -> zero-padded to 10 digits
 *
 * The per-installation secret is stored encrypted (Laravel Crypt) when the engine first reports it. Neither the
 * secret, the code nor the full challenge is ever stored or logged: only an HMAC of the challenge and its last
 * three digits are kept in the recovery operation record and the audit entry.
 *
 * `emergency_recovery` codes need a second human decision: the first request creates a pending operation and an
 * approval request, and the code is released only after approval, once, to the person who asked.
 */
class RecoveryCodeService
{
    public const MESSAGE_PREFIX = 'dmsfz-recovery-v1';
    public const CHALLENGE_DIGITS = 9;
    public const APPROVAL_PURPOSES = ['emergency_recovery'];
    public const OPERATION_TTL_HOURS = 24;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ProtectionSettings $settings,
        private readonly ProtectionEventRecorder $events,
    ) {
    }

    /**
     * The 10-digit response for a challenge. Unsigned 64-bit arithmetic uses bcmath (never floats or signed ints).
     *
     * @param  string  $secret  the raw 32-byte per-installation secret
     */
    public static function compute(string $secret, string $challenge, string $purpose): string
    {
        $digits = self::normalizeChallenge($challenge);
        $mac = hash_hmac('sha256', self::MESSAGE_PREFIX.'|'.$digits.'|'.$purpose, $secret, true);

        $value = '0';
        foreach (str_split(substr($mac, 0, 8)) as $byte) {
            $value = bcadd(bcmul($value, '256', 0), (string) ord($byte), 0);
        }

        return str_pad(bcmod($value, '10000000000'), 10, '0', STR_PAD_LEFT);
    }

    /**
     * Challenge digits without separators ("123-456-789" -> "123456789").
     */
    public static function normalizeChallenge(string $challenge): string
    {
        $digits = preg_replace('/[\s\-]/', '', $challenge) ?? '';
        if (preg_match('/^\d{'.self::CHALLENGE_DIGITS.'}$/', $digits) !== 1) {
            throw ProtectionException::validation(['challenge' => ['The challenge must be 9 digits, for example 123-456-789.']]);
        }

        return $digits;
    }

    /**
     * Returns the recovery response, or an approval requirement for gated purposes.
     *
     * @return array{status:string,code?:string,operation:ProtectionRecoveryOperation,approval?:ApprovalRequest}
     */
    public function respond(Device $device, string $challenge, string $purpose, string $reason, User $actor): array
    {
        $digits = self::normalizeChallenge($challenge);
        if (! in_array($purpose, ProtectionStatus::RECOVERY_PURPOSES, true)) {
            throw ProtectionException::validation(['purpose' => ['purpose must be one of: '.implode(', ', ProtectionStatus::RECOVERY_PURPOSES).'.']]);
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ProtectionException::validation(['reason' => ['A reason of 5-500 characters is required.']]);
        }

        $state = DeviceProtectionState::query()->where('device_id', $device->id)->first();
        if ($state === null || ! $state->hasRecoveryKey()) {
            throw ProtectionException::rule('recovery_key_unavailable', 'No recovery key is stored for this device. The engine delivers it with its first protection report.', 409);
        }

        $hash = $this->challengeHash($digits, $device->id, $purpose);

        if (in_array($purpose, self::APPROVAL_PURPOSES, true)) {
            return $this->gatedResponse($device, $state, $digits, $purpose, $reason, $hash, $actor);
        }

        $this->assertWithinRateLimit($device);

        return $this->issue($device, $state, $digits, $purpose, $reason, $hash, $actor, null);
    }

    /**
     * Forgets the stored recovery key, so the next key the engine delivers is stored as a first key. A device that cannot
     * sign its requests has a new key refused (event recovery_key_refused); after a reinstall that removed the engine's
     * data (RECOVERY_GUIDE R9) this is how its new key is accepted. No code can be produced until that key arrives.
     *
     * @return array{forgotten_key_id:string,refused_key_id:string}
     */
    public function forgetKey(Device $device, string $reason, User $actor): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ProtectionException::validation(['reason' => ['A reason of 5-500 characters is required.']]);
        }

        $state = DeviceProtectionState::query()->where('device_id', $device->id)->first();
        if ($state === null || ! $state->hasRecoveryKey()) {
            throw ProtectionException::rule('recovery_key_unavailable', 'No recovery key is stored for this device.', 409);
        }

        $refusedKeyId = $this->refusedKeyId($device, $state);
        if ($refusedKeyId === null) {
            throw ProtectionException::rule(
                'no_refused_recovery_key',
                'This device has not offered a different recovery key since the stored one arrived. Forgetting the stored key would leave the device without one, because the engine sends its key only until the server acknowledges it.',
                409
            );
        }

        $keyId = (string) $state->recovery_key_id;
        $state->forceFill(['recovery_key_id' => null, 'recovery_secret_encrypted' => null, 'recovery_key_received_at' => null])->save();

        $this->events->record(
            $device,
            ProtectionEventRecorder::TYPE_RECOVERY_KEY_FORGOTTEN,
            'warning',
            'Stored recovery key forgotten by an administrator. The next key the engine delivers will be stored.',
            ['key_id' => $keyId, 'refused_key_id' => $refusedKeyId, 'user_id' => $actor->id]
        );
        $this->audit->log('protection.recovery_key.forgotten', 'device', $device->id, ['recovery_key_id' => $keyId], [
            'recovery_key_id' => null, 'refused_key_id' => $refusedKeyId, 'reason' => $reason,
        ], $actor->id);

        return ['forgotten_key_id' => $keyId, 'refused_key_id' => $refusedKeyId];
    }

    /**
     * The id of a different key the device offered and the server refused (event recovery_key_refused) since the stored key
     * arrived, or null. Only then may the stored key be forgotten: the engine sends its key only until the server
     * acknowledges it, so forgetting the key the device already had acknowledged would leave it without one.
     */
    public function refusedKeyId(Device $device, ?DeviceProtectionState $state = null): ?string
    {
        $state ??= DeviceProtectionState::query()->where('device_id', $device->id)->first();
        if ($state === null || ! $state->hasRecoveryKey()) {
            return null;
        }

        $events = ProtectionEvent::query()
            ->where('device_id', $device->id)
            ->where('type', ProtectionEventRecorder::TYPE_RECOVERY_KEY_REFUSED)
            ->when($state->recovery_key_received_at !== null, fn ($query) => $query->where('occurred_at', '>=', $state->recovery_key_received_at))
            ->orderByDesc('occurred_at')
            ->get(['details']);

        foreach ($events as $event) {
            $keyId = is_array($event->details) ? ($event->details['key_id'] ?? null) : null;
            if (is_string($keyId) && $keyId !== $state->recovery_key_id) {
                return $keyId;
            }
        }

        return null;
    }

    /**
     * Approve a pending (gated) recovery operation; the requester then collects the code with the same request.
     */
    public function approve(ProtectionRecoveryOperation $operation, User $approver, ?string $note = null): ProtectionRecoveryOperation
    {
        $approval = $this->assertDecidable($operation, $approver);

        $approval->forceFill(['status' => 'approved', 'decided_by' => $approver->id, 'decided_at' => now(), 'decision_note' => $note !== null ? mb_substr($note, 0, 500) : 'Approved by operator.'])->save();
        $operation->forceFill(['status' => ProtectionRecoveryOperation::STATUS_APPROVED, 'approved_by' => $approver->id])->save();

        $this->audit->log('protection.recovery.approved', 'protection_recovery_operation', $operation->id, ['status' => 'pending_approval'], [
            'status' => 'approved', 'device_id' => $operation->device_id, 'purpose' => $operation->purpose, 'approver_id' => $approver->id,
        ], $approver->id);

        return $operation->refresh();
    }

    public function reject(ProtectionRecoveryOperation $operation, User $approver, ?string $note = null): ProtectionRecoveryOperation
    {
        $approval = $this->assertDecidable($operation, $approver);

        $approval->forceFill(['status' => 'rejected', 'decided_by' => $approver->id, 'decided_at' => now(), 'decision_note' => $note !== null ? mb_substr($note, 0, 500) : 'Rejected by operator.'])->save();
        $operation->forceFill(['status' => ProtectionRecoveryOperation::STATUS_REJECTED, 'approved_by' => $approver->id])->save();

        $this->audit->log('protection.recovery.rejected', 'protection_recovery_operation', $operation->id, ['status' => 'pending_approval'], [
            'status' => 'rejected', 'device_id' => $operation->device_id, 'purpose' => $operation->purpose, 'approver_id' => $approver->id,
        ], $approver->id);

        return $operation->refresh();
    }

    /**
     * Marks pending/approved operations that outlived their window as expired.
     */
    public function expireStale(): int
    {
        return ProtectionRecoveryOperation::query()
            ->whereIn('status', [ProtectionRecoveryOperation::STATUS_PENDING_APPROVAL, ProtectionRecoveryOperation::STATUS_APPROVED])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => ProtectionRecoveryOperation::STATUS_EXPIRED, 'updated_at' => now()]);
    }

    // ------------------------------------------------------------------------------------------------

    /**
     * @return array{status:string,code?:string,operation:ProtectionRecoveryOperation,approval?:ApprovalRequest}
     */
    private function gatedResponse(Device $device, DeviceProtectionState $state, string $digits, string $purpose, string $reason, string $hash, User $actor): array
    {
        $existing = ProtectionRecoveryOperation::query()
            ->where('device_id', $device->id)
            ->where('purpose', $purpose)
            ->where('challenge_hash', $hash)
            ->where('requested_by', $actor->id)
            ->whereIn('status', [ProtectionRecoveryOperation::STATUS_PENDING_APPROVAL, ProtectionRecoveryOperation::STATUS_APPROVED])
            ->where('expires_at', '>', now())
            ->latest('created_at')
            ->first();

        if ($existing !== null && $existing->status === ProtectionRecoveryOperation::STATUS_APPROVED) {
            $this->assertWithinRateLimit($device);

            return $this->issue($device, $state, $digits, $purpose, $reason, $hash, $actor, $existing);
        }

        if ($existing !== null) {
            return ['status' => 'approval_required', 'operation' => $existing, 'approval' => ApprovalRequest::query()->findOrFail($existing->approval_request_id)];
        }

        $operation = new ProtectionRecoveryOperation([
            'device_hostname' => $device->hostname,
            'purpose' => $purpose,
            'challenge_hash' => $hash,
            'challenge_last3' => substr($digits, -3),
            'reason' => $reason,
            'status' => ProtectionRecoveryOperation::STATUS_PENDING_APPROVAL,
            'expires_at' => now()->addHours(self::OPERATION_TTL_HOURS),
        ]);
        $operation->id = (string) Str::orderedUuid();
        $operation->tenant_id = $device->tenant_id;
        $operation->device_id = $device->id;
        $operation->requested_by = $actor->id;

        $approval = ApprovalRequest::query()->create([
            'id' => (string) Str::orderedUuid(),
            'tenant_id' => $device->tenant_id,
            'request_type' => 'protection_recovery',
            'request_ref_id' => $operation->id,
            'risk_level' => 'critical',
            'reason' => mb_substr(sprintf('Emergency recovery code for %s (challenge ending %s): %s', $device->hostname, $operation->challenge_last3, $reason), 0, 1000),
            'requested_by' => $actor->id,
            'required_role' => ProtectionActionCatalog::PERM_RECOVERY,
            'status' => 'pending',
            'expires_at' => now()->addHours(self::OPERATION_TTL_HOURS),
        ]);
        $operation->approval_request_id = $approval->id;
        $operation->save();

        $this->audit->log('protection.recovery.requested', 'protection_recovery_operation', $operation->id, null, [
            'device_id' => $device->id, 'purpose' => $purpose, 'challenge_last3' => $operation->challenge_last3, 'reason' => $reason,
            'approval_request_id' => $approval->id, 'status' => 'pending_approval',
        ], $actor->id);

        return ['status' => 'approval_required', 'operation' => $operation, 'approval' => $approval];
    }

    /**
     * @return array{status:string,code:string,operation:ProtectionRecoveryOperation}
     */
    private function issue(Device $device, DeviceProtectionState $state, string $digits, string $purpose, string $reason, string $hash, User $actor, ?ProtectionRecoveryOperation $approved): array
    {
        try {
            $secret = base64_decode(Crypt::decryptString((string) $state->recovery_secret_encrypted), true);
        } catch (\Throwable) {
            throw ProtectionException::rule('recovery_key_unreadable', 'The stored recovery key cannot be decrypted (the application key may have changed). Reinstall or re-enrol the engine to obtain a new key.', 409);
        }
        if (! is_string($secret) || strlen($secret) !== 32) {
            throw ProtectionException::rule('recovery_key_unreadable', 'The stored recovery key is not valid.', 409);
        }

        $code = self::compute($secret, $digits, $purpose);

        $operation = $approved ?? new ProtectionRecoveryOperation([
            'device_hostname' => $device->hostname,
            'purpose' => $purpose,
            'challenge_hash' => $hash,
            'challenge_last3' => substr($digits, -3),
            'reason' => $reason,
        ]);
        if ($approved === null) {
            $operation->id = (string) Str::orderedUuid();
            $operation->tenant_id = app(TenantContext::class)->tenantId() ?? $device->tenant_id;
            $operation->device_id = $device->id;
            $operation->requested_by = $actor->id;
        }
        $operation->status = ProtectionRecoveryOperation::STATUS_ISSUED;
        $operation->issued_at = ProtectionTime::now();
        $operation->save();

        // Never the code, the secret or the full challenge.
        $this->audit->log('protection.recovery.issued', 'protection_recovery_operation', $operation->id, null, [
            'device_id' => $device->id,
            'hostname' => $device->hostname,
            'purpose' => $purpose,
            'challenge_last3' => $operation->challenge_last3,
            'reason' => $operation->reason,
            'key_id' => $state->recovery_key_id,
            'gated' => $approved !== null,
            'approver_id' => $approved?->approved_by,
        ], $actor->id);

        return ['status' => 'issued', 'code' => $code, 'operation' => $operation];
    }

    private function assertWithinRateLimit(Device $device): void
    {
        $max = $this->settings->recoveryMaxCodesPerDevicePerHour();
        $issued = ProtectionRecoveryOperation::query()
            ->where('device_id', $device->id)
            ->where('status', ProtectionRecoveryOperation::STATUS_ISSUED)
            ->where('issued_at', '>=', now()->subHour())
            ->count();

        if ($issued >= $max) {
            throw new ProtectionException(
                sprintf('At most %d recovery codes may be issued per device per hour. Try again later.', $max),
                'rate_limited',
                429,
                [],
                ['retry_after_seconds' => 3600]
            );
        }
    }

    private function assertDecidable(ProtectionRecoveryOperation $operation, User $approver): ApprovalRequest
    {
        $approval = $operation->approval_request_id !== null ? ApprovalRequest::query()->find($operation->approval_request_id) : null;
        if ($approval === null || $approval->request_type !== 'protection_recovery') {
            throw ProtectionException::notFound('Recovery approval request not found.');
        }
        if ($operation->status !== ProtectionRecoveryOperation::STATUS_PENDING_APPROVAL || $approval->status !== 'pending') {
            throw ProtectionException::conflict('approval_already_decided', 'This recovery request was already '.$operation->status.'.', ['status' => $operation->status]);
        }
        if ($operation->expires_at !== null && $operation->expires_at->lte(now())) {
            $operation->forceFill(['status' => ProtectionRecoveryOperation::STATUS_EXPIRED])->save();
            $approval->forceFill(['status' => 'expired', 'decided_at' => now()])->save();
            throw ProtectionException::conflict('approval_expired', 'This recovery request has expired.');
        }
        if (! $approver->hasPermission((string) ($approval->required_role ?: ProtectionActionCatalog::PERM_RECOVERY))) {
            throw ProtectionException::forbidden('You need the protection.recovery permission to decide this request.');
        }
        if ($this->settings->requireDistinctApprover() && (int) $operation->requested_by === (int) $approver->id) {
            throw new ProtectionException('The requester cannot approve their own request.', 'self_approval_not_allowed', 403);
        }

        return $approval;
    }

    /**
     * Keyed hash that links repeated requests for the same challenge without storing it.
     */
    private function challengeHash(string $digits, string $deviceId, string $purpose): string
    {
        return hash_hmac('sha256', $digits.'|'.$deviceId.'|'.$purpose, (string) config('app.key'));
    }
}
