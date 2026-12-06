<?php

namespace App\Services\Classroom;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/** Creates the device jobs of the classroom module (delivered and signed by the normal check-in path). */
class ClassroomJobs
{
    /** @param array<string,mixed> $payload */
    public function queue(Device $device, string $jobType, array $payload, ?int $userId, ?CarbonInterface $expiresAt = null, int $priority = 90): DmsJob
    {
        $job = DmsJob::query()->create([
            'id' => (string) Str::orderedUuid(),
            'tenant_id' => $device->tenant_id,
            'job_type' => $jobType,
            'status' => 'queued',
            'priority' => $priority,
            'payload' => $payload === [] ? ['source' => 'classroom'] : $payload,
            'target_type' => 'device',
            'target_id' => $device->id,
            'expires_at' => $expiresAt ?? now()->addMinutes(30),
            'created_by' => $userId,
        ]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

        return $job;
    }
}
