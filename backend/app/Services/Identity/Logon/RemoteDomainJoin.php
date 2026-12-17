<?php

namespace App\Services\Identity\Logon;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Services\AuditLogger;
use App\Services\Imaging\DomainRejoinService;
use App\Services\Imaging\ImageDeploymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Join to the domain" from DMS, for a PC that is already enrolled: no one has to sit at the PC and no domain password reaches it.
 *
 * It queues the offline domain join job the re-imaging kit already uses (domain_join_odj). When the agent runs it, it asks the server
 * for the join data with a one-time public key; the server has the domain controller (Group Policy connection, samba "net offlinejoin
 * provision") create the computer account and returns the provisioning blob sealed to that key (scheme dms-odj-v1), once per job.
 * The agent applies it with djoin /requestODJ and restarts. The blob is a secret (it holds the new machine password): it is never
 * stored, logged or put into the job.
 *
 * Refused here (and again on the PC): no usable Samba AD connection, an agent older than 1.15.11, a PC that is already joined, a PC
 * that DMS Freeze protects (the join would be undone at the next restart), a name the domain cannot use, or a join already waiting.
 */
class RemoteDomainJoin
{
    /** The first agent that sends a one-time key for the join data and refuses on a joined or frozen PC. */
    public const MIN_AGENT_VERSION = '1.15.11';

    public const SOURCE = 'admin';

    public function __construct(private readonly DomainRejoinService $rejoin, private readonly AuditLogger $audit)
    {
    }

    /** Why the whole feature cannot be used now (no Samba AD connection, no management channel), or null. */
    public function unavailableReason(): ?string
    {
        return $this->rejoin->unavailableReason();
    }

    /** Why this PC cannot be joined from DMS now (a sentence without the PC's name; the caller shows the name), or null when it can. */
    public function refusal(Device $device): ?string
    {
        return $this->unavailableReason() ?? $this->deviceRefusal($device);
    }

    /** The checks of one PC only (the page asks the connection once, then this for every PC). */
    public function deviceRefusal(Device $device): ?string
    {
        $name = (string) $device->hostname;
        if (preg_match('/^[A-Za-z0-9-]{1,15}$/', $name) !== 1 || preg_match('/^[0-9]+$/', $name) === 1) {
            return 'A domain computer name is 1 to 15 letters, digits or dashes (not only digits). Rename the computer first.';
        }
        if (LogonJobService::domainJoinedOf($device) === true) {
            return 'Already joined to a domain.';
        }
        $version = (string) $device->agent_version;
        $plain = preg_replace('/[^0-9.].*$/', '', $version) ?: '0';
        if ($version === '' || version_compare($plain, self::MIN_AGENT_VERSION, '<')) {
            return 'Its agent is too old. Joining from DMS needs agent '.self::MIN_AGENT_VERSION.' or newer: update the agent first.';
        }
        $protection = DeviceProtectionState::query()->where('device_id', $device->id)->first();
        if ($protection !== null && $protection->effective_state === 'protected') {
            return 'Protected by DMS Freeze: the join would be undone at the next restart. Thaw it first.';
        }
        if ($this->waiting($device) !== null) {
            return 'A domain join is already waiting for it.';
        }

        return null;
    }

    /** The waiting (queued or running) domain join job of this PC, if any. */
    public function waiting(Device $device): ?DmsJob
    {
        return DmsJob::query()->where('job_type', ImageDeploymentService::JOB_DOMAIN_JOIN)->where('target_id', $device->id)
            ->whereIn('status', ['queued', 'running'])->latest()->first();
    }

    /**
     * Queues the join. $ouDn is where a new computer account goes (an existing account stays in its OU); null = the default
     * Computers container. The caller checks refusal() first; this checks again under a lock so two clicks queue one job.
     */
    public function queue(Device $device, ?string $ouDn, ?int $actor): DmsJob
    {
        return DB::transaction(function () use ($device, $ouDn, $actor): DmsJob {
            Device::query()->whereKey($device->id)->lockForUpdate()->first();
            if (($reason = $this->refusal($device)) !== null) {
                throw new \RuntimeException($reason);
            }
            $payload = ['restart_delay_seconds' => 60, 'source' => self::SOURCE];
            if ($ouDn !== null && trim($ouDn) !== '') {
                $payload['ou'] = trim($ouDn);
            }
            $job = DmsJob::query()->create([
                'id' => (string) Str::uuid(), 'tenant_id' => $device->tenant_id, 'job_type' => ImageDeploymentService::JOB_DOMAIN_JOIN, 'status' => 'queued', 'priority' => 70,
                'payload' => $payload, 'target_type' => 'device', 'target_id' => $device->id, 'created_by' => $actor, 'expires_at' => now()->addDays(2),
            ]);
            JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);
            $this->audit->log('identity.domain_join.queued', 'device', $device->id, null, ['hostname' => $device->hostname, 'ou' => $payload['ou'] ?? null, 'job_id' => $job->id], $actor);

            return $job;
        });
    }
}
