<?php

namespace App\Services\Patch;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use Illuminate\Support\Str;

/** Creates and reads the device jobs of the Updates pages (patch_scan, patch_install, patch_policy). */
class PatchJobs
{
    /** @param array<string,mixed> $payload */
    public function queue(Device $device, string $jobType, array $payload, ?int $userId, int $ttlMinutes = 120, int $priority = 60): DmsJob
    {
        $job = DmsJob::query()->create([
            'id' => (string) Str::orderedUuid(),
            'tenant_id' => $device->tenant_id,
            'job_type' => $jobType,
            'status' => 'queued',
            'priority' => $priority,
            'payload' => $payload === [] ? ['source' => 'patch'] : $payload,
            'target_type' => 'device',
            'target_id' => $device->id,
            'expires_at' => now()->addMinutes(max(1, $ttlMinutes)),
            'created_by' => $userId,
        ]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

        return $job;
    }

    /**
     * @return array{state:string,result:array<string,mixed>}
     *   state: waiting (pending/sent/retrying) | success | failed | gone (job or run missing)
     */
    public function outcome(?string $jobId): array
    {
        if ($jobId === null) {
            return ['state' => 'gone', 'result' => []];
        }
        $run = JobRun::query()->where('job_id', $jobId)->latest('created_at')->first();
        if (! $run) {
            return ['state' => 'gone', 'result' => []];
        }
        $result = is_array($run->result_payload) ? $run->result_payload : [];
        if ($run->status === 'success') {
            return ['state' => 'success', 'result' => $result];
        }
        if ($run->status === 'failed' || $run->status === 'cancelled' || $run->status === 'expired') {
            return ['state' => 'failed', 'result' => $result + ['error' => (string) ($run->last_error ?? $run->status)]];
        }

        return ['state' => 'waiting', 'result' => []];
    }
}
