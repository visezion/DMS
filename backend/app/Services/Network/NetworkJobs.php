<?php

namespace App\Services\Network;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Network\NetworkSnmpCredential;
use App\Models\Network\NetworkSubnet;
use App\Models\Network\NetworkSwitch;
use App\Services\Protection\WakeOnLanPlanner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Creates the agent jobs of the Network pages. A sweep is only ever requested for a subnet whose administrator turned it on; the agent enforces its own
 * limits as well (own private subnet, at most a /24, rate limited). SNMP credentials are decrypted only here, placed in the signed job, and removed from the
 * stored job as soon as the result (or the failure) is in (see scrubSecrets).
 */
class NetworkJobs
{
    public function __construct(private readonly WakeOnLanPlanner $planner)
    {
    }

    public function queueDiscover(Device $sensor, ?NetworkSubnet $sweep = null, ?int $userId = null, string $source = 'operator'): DmsJob
    {
        $payload = ['source' => $source, 'resolve_names' => true];
        if ($sweep !== null) {
            if (! $sweep->sweep_enabled) {
                throw new RuntimeException('Turn on the sweep for this subnet first. A sweep is never started for a subnet that was not opted in.');
            }
            $payload['sweep'] = ['enabled' => true, 'cidr' => $sweep->cidr, 'timeout_ms' => 500, 'delay_ms' => 25, 'concurrency' => 4];
        }

        return $this->queue($sensor, NetworkRules::JOB_DISCOVER, $payload, $userId, 20);
    }

    public function queueSwitchPoll(NetworkSwitch $switch, ?int $userId = null, string $source = 'operator'): DmsJob
    {
        $probe = $this->probeFor($switch);
        if ($probe === null) {
            throw new RuntimeException('No online computer is available to poll this switch. Pick a probe computer that can reach it, or wait until one is online.');
        }
        $credential = $switch->snmp_credential_id !== null ? NetworkSnmpCredential::query()->find($switch->snmp_credential_id) : null;
        if ($credential === null) {
            throw new RuntimeException('Choose SNMP credentials for this switch first.');
        }

        $payload = ['source' => $source, 'target' => ['host' => $switch->address, 'port' => (int) $switch->port], 'version' => $credential->version, 'max_rows' => 4000, 'delay_ms' => 200]
            + $this->credentialPayload($credential);
        $job = $this->queue($probe, NetworkRules::JOB_SNMP_POLL, $payload, $userId, (int) config('network.job_ttl_minutes', 15));
        $switch->forceFill(['last_job_id' => $job->id, 'last_attempt_at' => now(), 'probe_device_id' => $switch->probe_device_id ?? $probe->id])->save();

        return $job;
    }

    /** The chosen probe when it is online, otherwise an online computer in the switch's /24 (or its subnet). */
    public function probeFor(NetworkSwitch $switch): ?Device
    {
        $cutoff = now()->subMinutes((int) config('network.online_after_minutes', 20));
        if ($switch->probe_device_id !== null) {
            $chosen = Device::query()->find($switch->probe_device_id);
            if ($chosen !== null && $chosen->last_seen_at !== null && $chosen->last_seen_at->gte($cutoff)) {
                return $chosen;
            }
        }

        $prefix = WakeOnLanPlanner::subnetKey($switch->address);
        $subnet = NetworkSubnet::query()->where('network_int', '<=', NetworkRules::ipToInt($switch->address) ?? 0)->orderByDesc('prefix')->get()
            ->first(fn (NetworkSubnet $s) => Ipv4Cidr::tryParse($s->cidr)?->contains($switch->address) === true);
        $textExpression = \DB::getDriverName() === 'pgsql' ? 'CAST(tags AS TEXT)' : 'tags';
        $query = Device::query()->whereNotNull('last_seen_at')->where('last_seen_at', '>=', $cutoff)->orderByDesc('last_seen_at');
        $query->where(function ($q) use ($prefix, $subnet, $textExpression): void {
            foreach (array_unique(array_merge([$prefix], $subnet ? (Ipv4Cidr::tryParse($subnet->cidr)?->slash24Prefixes() ?? []) : [])) as $p) {
                $q->orWhereRaw($textExpression.' LIKE ?', ['%"'.$p.'.%']);
            }
        });
        foreach ($query->limit(50)->get(['id', 'tenant_id', 'hostname', 'tags', 'last_seen_at']) as $candidate) {
            foreach ($this->planner->ipv4Addresses(is_array($candidate->tags) ? $candidate->tags : []) as $ip) {
                if (WakeOnLanPlanner::subnetKey($ip) === $prefix || ($subnet !== null && Ipv4Cidr::tryParse($subnet->cidr)?->contains($ip) === true)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string,mixed>
     */
    private function credentialPayload(NetworkSnmpCredential $credential): array
    {
        $s = (array) $credential->secrets;
        if ($credential->version === 'v3') {
            return ['v3' => [
                'user' => (string) ($s['user'] ?? ''), 'auth_protocol' => (string) ($s['auth_protocol'] ?? 'sha256'), 'auth_secret' => (string) ($s['auth_secret'] ?? ''),
                'priv_protocol' => (string) ($s['priv_protocol'] ?? 'aes128'), 'priv_secret' => (string) ($s['priv_secret'] ?? ''), 'context' => (string) ($s['context'] ?? ''),
            ]];
        }

        return ['community' => (string) ($s['community'] ?? '')];
    }

    /** @param array<string,mixed> $payload */
    private function queue(Device $device, string $jobType, array $payload, ?int $userId, int $ttlMinutes): DmsJob
    {
        $job = DmsJob::query()->create([
            'id' => (string) Str::orderedUuid(), 'tenant_id' => $device->tenant_id, 'job_type' => $jobType, 'status' => 'queued', 'priority' => 30,
            'payload' => $payload, 'target_type' => 'device', 'target_id' => $device->id, 'expires_at' => now()->addMinutes(max(1, $ttlMinutes)), 'created_by' => $userId,
        ]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

        return $job;
    }

    /** Removes the credentials from a stored SNMP job. Called when its result arrives and by the tick for jobs that expired unanswered. */
    public static function scrubSecrets(DmsJob $job): void
    {
        if ($job->job_type !== NetworkRules::JOB_SNMP_POLL) {
            return;
        }
        $payload = is_array($job->payload) ? $job->payload : [];
        $clean = self::redact($payload, '[removed]');
        if ($clean !== $payload) {
            $job->forceFill(['payload' => $clean])->save();
        }
    }

    /**
     * The payload as the job pages may show it: SNMP credentials replaced by a marker.
     *
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    public static function redact(array $payload, string $marker = '[redacted]'): array
    {
        if (isset($payload['community'])) {
            $payload['community'] = $marker;
        }
        foreach (['auth_secret', 'priv_secret'] as $key) {
            if (isset($payload['v3'][$key])) {
                $payload['v3'][$key] = $marker;
            }
        }

        return $payload;
    }
}
