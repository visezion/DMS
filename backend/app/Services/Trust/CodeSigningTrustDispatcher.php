<?php

namespace App\Services\Trust;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use Illuminate\Support\Str;

/**
 * Keeps the PCs in step with the server's code-signing certificate, driven by what each agent reports at check-in
 * (`agent_security.code_signing`: the DMS certificates it trusts and who signed the running agent):
 *
 *  - a PC that does not trust the active certificate gets one `codesign_trust` install job (the public certificate in the signed command);
 *  - a PC that runs an agent signed with the active certificate and still trusts a RETIRED certificate gets a remove job for it
 *    (the old trust goes only after the PC has proven that a build signed with the new certificate runs).
 *
 * Agents older than 1.14.0 send no `code_signing` report and are left alone (nothing breaks, they simply do not install the trust).
 * A job for the same certificate and action is not queued again for six hours, whatever its result, so a refusing PC does not loop.
 */
class CodeSigningTrustDispatcher
{
    public const JOB_TYPE = 'codesign_trust';

    /** Minimum agent version that understands the job. */
    public const MIN_AGENT_VERSION = '1.14.0';

    public function __construct(private readonly CodeSigningService $certificate)
    {
    }

    /**
     * @return array{trusted:array<int,string>,signed_by:?string,reported_at:string}|null the snapshot for devices.tags['code_signing'], null for an agent without the report
     */
    public function ingest(Device $device, mixed $report): ?array
    {
        if (! is_array($report)) {
            return null;
        }
        $trusted = [];
        foreach (array_slice((array) ($report['trusted'] ?? []), 0, 10) as $thumb) {
            if (! is_string($thumb)) {
                continue;
            }
            $thumb = strtoupper(trim($thumb));
            if (preg_match('/^[0-9A-F]{40}$/', $thumb) === 1) {
                $trusted[] = $thumb;
            }
        }
        $signedBy = strtoupper(trim(is_string($report['signed_by'] ?? null) ? $report['signed_by'] : ''));
        $signedBy = preg_match('/^[0-9A-F]{40}$/', $signedBy) === 1 ? $signedBy : null;

        try {
            $this->queueIfNeeded($device, $trusted, $signedBy);
        } catch (\Throwable $e) {
            // A check-in must never fail because of the trust sync; it is tried again at the next check-in.
            \Illuminate\Support\Facades\Log::warning('Code-signing trust sync failed: '.$e->getMessage());
        }

        return ['trusted' => $trusted, 'signed_by' => $signedBy, 'reported_at' => now()->toIso8601String()];
    }

    /**
     * @param  array<int,string>  $trusted
     */
    private function queueIfNeeded(Device $device, array $trusted, ?string $signedBy): void
    {
        $active = $this->certificate->thumbprint();
        $payload = $active !== null ? $this->certificate->installPayload() : null;
        if ($active === null || $payload === null) {
            return;
        }

        if (! in_array($active, $trusted, true)) {
            $this->queue($device, $payload);

            return;
        }
        if ($signedBy !== null && $signedBy === $active) {
            foreach ($this->certificate->retiredThumbprints() as $retired) {
                if (in_array($retired, $trusted, true)) {
                    $this->queue($device, ['action' => 'remove', 'thumbprint' => $retired]);
                }
            }
        }
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    private function queue(Device $device, array $payload): void
    {
        $recent = DmsJob::query()->where('job_type', self::JOB_TYPE)->where('target_type', 'device')->where('target_id', $device->id)
            ->where('created_at', '>=', now()->subHours(6))->limit(50)->get();
        foreach ($recent as $job) {
            $existing = (array) $job->payload;
            if (($existing['action'] ?? null) === $payload['action'] && ($existing['thumbprint'] ?? null) === $payload['thumbprint']) {
                return;
            }
        }

        // The only place in DMS that may create this job type (CodeSigningJobGuard checks the payload again at creation).
        $job = CodeSigningJobGuard::asServer(fn () => DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => self::JOB_TYPE,
            'status' => 'queued',
            'priority' => 100,
            'payload' => $payload,
            'target_type' => 'device',
            'target_id' => $device->id,
            'created_by' => null,
        ]));
        JobRun::query()->create([
            'id' => (string) Str::uuid(),
            'job_id' => $job->id,
            'device_id' => $device->id,
            'status' => 'pending',
        ]);
    }
}
