<?php

namespace App\Services\Identity;

use App\Models\DmsJob;
use App\Models\JobRun;
use Illuminate\Support\Str;

/**
 * The agent job types of the identity module. They are created only by the services here (never through the generic job
 * endpoint, see JobAdminController), so every one of them passed its permission, approval and audit rules first.
 */
class IdentityJobs
{
    public const ROTATE = 'local_admin_rotate';
    public const GRANT = 'local_admin_grant';
    public const REVOKE = 'local_admin_revoke';

    // Windows sign-in (identity agent, docs/strategy/IDENTITY_LOGON_CONTRACT.md section 5).
    public const LOGON_INSTALL = 'identity_logon_install';
    public const LOGON_CONFIGURE = 'identity_logon_configure';
    public const LOGON_UNINSTALL = 'identity_logon_uninstall';
    public const LOGON_STATUS = 'identity_logon_status';

    /** @return list<string> */
    public static function logonJobTypes(): array
    {
        return [self::LOGON_INSTALL, self::LOGON_CONFIGURE, self::LOGON_UNINSTALL, self::LOGON_STATUS];
    }

    public static function isLogonJobType(?string $type): bool
    {
        return in_array(strtolower(trim((string) $type)), self::logonJobTypes(), true);
    }

    public static function isIdentityJobType(?string $type): bool
    {
        return in_array(strtolower(trim((string) $type)), [self::ROTATE, self::GRANT, self::REVOKE, ...self::logonJobTypes()], true);
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    public function queue(string $deviceId, string $type, array $payload, ?int $actorId, int $ttlMinutes = 60, int $priority = 90): DmsJob
    {
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => $type,
            'status' => 'queued',
            'priority' => $priority,
            'payload' => $payload,
            'target_type' => 'device',
            'target_id' => $deviceId,
            'created_by' => $actorId,
            'expires_at' => now()->addMinutes(max(1, $ttlMinutes)),
        ]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $deviceId, 'status' => 'pending']);

        return $job;
    }

    public function inFlight(?string $jobId): bool
    {
        if ($jobId === null || $jobId === '') {
            return false;
        }
        $job = DmsJob::query()->find($jobId);

        return $job !== null && in_array($job->status, ['queued', 'running'], true)
            && ($job->expires_at === null || $job->expires_at->isFuture());
    }
}
