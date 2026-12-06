<?php

namespace App\Services\Network;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\Network\NetworkSwitch;

/**
 * Called from the job-result endpoint for network_* jobs. A result is only trusted from the device the job was addressed to, SNMP credentials are
 * removed from the stored job whatever the outcome, and a failed poll is recorded on the switch (never retried automatically).
 */
class NetworkResultIngestor
{
    public function __construct(private readonly DiscoveryIngestor $discovery, private readonly SwitchIngestor $switches)
    {
    }

    /** @param array<string,mixed> $result */
    public function ingestJobResult(Device $device, DmsJob $job, array $result): void
    {
        NetworkJobs::scrubSecrets($job);
        if ((string) $job->target_id !== (string) $device->id) {
            return;
        }

        $failed = isset($result['error_code']);
        match ($job->job_type) {
            NetworkRules::JOB_DISCOVER => $failed ? null : $this->discovery->ingest($device, $result),
            NetworkRules::JOB_SNMP_POLL => $this->snmp($job, $result, $failed),
            default => null,
        };
    }

    /** @param array<string,mixed> $result */
    private function snmp(DmsJob $job, array $result, bool $failed): void
    {
        $switch = NetworkSwitch::query()->where('last_job_id', $job->id)->first();
        if ($switch === null) {
            return;
        }
        if ($failed) {
            $this->switches->recordFailure($switch, (string) ($result['message'] ?? 'The poll failed.'));

            return;
        }
        $this->switches->ingest($switch, $result);
    }
}
