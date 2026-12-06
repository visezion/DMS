<?php

namespace App\Services\GroupPolicy;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Services\Identity\Logon\LogonJobService;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Agent jobs of the Group Policy module: ask a PC to refresh Group Policy now (gpupdate) and to report what it applied
 * (gpresult). Created only here (never through the generic job endpoint, see JobAdminController). Payloads are booleans only:
 * the agent runs fixed Windows programs and takes no paths or commands from the server.
 */
class GpoJobs
{
    public const JOB_REFRESH = 'gpo_refresh';
    public const JOB_REPORT = 'gpo_report';
    public const MIN_AGENT_VERSION = '1.7.9';
    public const BULK_LIMIT = 200;

    public function __construct(private readonly GroupPolicyAvailability $availability, private readonly GpoDirectoryReader $reader)
    {
    }

    public static function isGpoJobType(?string $type): bool
    {
        return in_array(strtolower(trim((string) $type)), [self::JOB_REFRESH, self::JOB_REPORT], true);
    }

    /** gpupdate runs once; a repeat would only repeat the same refresh, so no automatic retry. */
    public static function disablesAutoRetry(?string $type): bool
    {
        return strtolower(trim((string) $type)) === self::JOB_REFRESH;
    }

    /** Why this PC cannot run Group Policy jobs, or null when it can. */
    public function refusal(Device $device): ?string
    {
        if (! $this->availability->enabled()) {
            return GpoCapability::unavailable(GpoCapability::MODULE_OFF)->message;
        }
        if (LogonJobService::domainJoinedOf($device) === false) {
            return $device->hostname.' is not joined to the domain, so Group Policy does not apply to it.';
        }
        $version = (string) $device->agent_version;
        if ($version === '' || version_compare(preg_replace('/[^0-9.].*$/', '', $version) ?: '0', self::MIN_AGENT_VERSION, '<')) {
            return $device->hostname.' runs agent '.($version !== '' ? $version : 'unknown').'. Group Policy reports need agent '.self::MIN_AGENT_VERSION.' or newer.';
        }

        return null;
    }

    public function queueRefresh(Device $device, ?int $actor, bool $reportAfter = true): DmsJob
    {
        return $this->queue($device, self::JOB_REFRESH, ['report_after' => $reportAfter, 'include_user' => true], $actor);
    }

    public function queueReport(Device $device, ?int $actor, bool $includeUser = true): DmsJob
    {
        return $this->queue($device, self::JOB_REPORT, ['include_user' => $includeUser], $actor);
    }

    /**
     * Queues a job for every enrolled PC whose computer account sits in the container (or below it).
     *
     * @return array{queued:int,skipped:list<string>}
     */
    public function queueForContainer(string $dn, string $type, ?int $actor): array
    {
        $dn = GpoRules::squash($dn);
        $names = [];
        foreach ($this->reader->computerContainers() as $host => $containerDn) {
            if (str_ends_with(strtolower(GpoRules::squash($containerDn)), strtolower($dn))) {
                $names[] = $host;
            }
        }
        $queued = 0;
        $skipped = [];
        $devices = $names === [] ? collect() : Device::query()->get()->filter(fn (Device $d) => in_array(strtoupper((string) $d->hostname), $names, true));
        foreach ($devices->take(self::BULK_LIMIT) as $device) {
            if (($reason = $this->refusal($device)) !== null) {
                $skipped[] = $reason;
                continue;
            }
            $type === self::JOB_REFRESH ? $this->queueRefresh($device, $actor) : $this->queueReport($device, $actor);
            $queued++;
        }

        return ['queued' => $queued, 'skipped' => $skipped];
    }

    private function queue(Device $device, string $type, array $payload, ?int $actor): DmsJob
    {
        if (($reason = $this->refusal($device)) !== null) {
            throw new RuntimeException($reason);
        }
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => $type,
            'status' => 'queued',
            'priority' => 60,
            'payload' => $payload,
            'target_type' => 'device',
            'target_id' => $device->id,
            'created_by' => $actor,
            'expires_at' => now()->addMinutes(max(1, (int) config('gpo.job_ttl_minutes', 30))),
        ]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

        return $job;
    }
}
