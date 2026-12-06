<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\Network\NetworkAddress;
use App\Models\Network\NetworkSubnet;
use App\Models\Network\NetworkSwitch;
use App\Services\Network\NetworkJobs;
use App\Services\Network\NetworkRules;
use App\Services\Network\SwitchIngestor;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Scheduled network work: due switch polls, due sweeps of subnets an administrator opted in, the passive "read your own network information" job on
 * online devices, and removal of SNMP credentials from jobs that expired unanswered. Bounded per run.
 */
class NetworkTick extends Command
{
    protected $signature = 'dms:network:tick';
    protected $description = 'Queue due switch polls, opted-in subnet sweeps and passive network discovery';

    public function handle(NetworkJobs $jobs, SwitchIngestor $switches): int
    {
        $polls = $this->polls($jobs, $switches);
        $sweeps = $this->sweeps($jobs);
        $found = (bool) config('network.auto_discover', true) ? $this->passive($jobs, 25) : 0;
        $scrubbed = $this->scrubExpired();
        $this->info("Switch polls: {$polls}; sweeps: {$sweeps}; passive discoveries: {$found}; credentials removed from expired jobs: {$scrubbed}");

        return self::SUCCESS;
    }

    private function polls(NetworkJobs $jobs, SwitchIngestor $switches): int
    {
        $count = 0;
        foreach (NetworkSwitch::query()->where('enabled', true)->whereNotNull('snmp_credential_id')->limit(50)->get() as $switch) {
            $interval = max((int) config('network.min_poll_interval_minutes', 5), (int) $switch->poll_interval_minutes);
            if ($switch->last_attempt_at !== null && $switch->last_attempt_at->gt(now()->subMinutes($interval))) {
                continue;
            }
            try {
                $jobs->queueSwitchPoll($switch, null, 'schedule');
                $count++;
            } catch (RuntimeException $e) {
                $switches->recordFailure($switch, $e->getMessage()); // also moves last_attempt_at, so it is retried after the interval, not every minute
            }
        }

        return $count;
    }

    private function sweeps(NetworkJobs $jobs): int
    {
        $count = 0;
        $cutoff = now()->subMinutes((int) config('network.online_after_minutes', 20));
        foreach (NetworkSubnet::query()->where('sweep_enabled', true)->whereNotNull('sweep_agent_device_id')->limit(20)->get() as $subnet) {
            if ($subnet->last_sweep_at !== null && $subnet->last_sweep_at->gt(now()->subHours(max(1, (int) $subnet->sweep_interval_hours)))) {
                continue;
            }
            $device = Device::query()->find($subnet->sweep_agent_device_id);
            if ($device === null || $device->last_seen_at === null || $device->last_seen_at->lt($cutoff) || $this->hasOpenDiscover($device->id)) {
                continue;
            }
            $jobs->queueDiscover($device, $subnet, null, 'schedule');
            $count++;
        }

        return $count;
    }

    private function passive(NetworkJobs $jobs, int $limit): int
    {
        $cutoff = now()->subMinutes((int) config('network.online_after_minutes', 20));
        $recent = NetworkAddress::query()->where('last_seen_source', 'self')->where('last_seen_at', '>=', now()->subHours((int) config('network.auto_discover_after_hours', 24)))
            ->whereNotNull('device_id')->pluck('device_id')->all();
        $open = DmsJob::query()->where('job_type', NetworkRules::JOB_DISCOVER)->whereIn('status', ['queued', 'running', 'pending'])->where('expires_at', '>', now())->pluck('target_id')->all();
        $count = 0;
        foreach (Device::query()->where('last_seen_at', '>=', $cutoff)->whereNotIn('id', array_merge($recent, $open))->limit($limit)->get() as $device) {
            $jobs->queueDiscover($device, null, null, 'schedule');
            $count++;
        }

        return $count;
    }

    private function hasOpenDiscover(string $deviceId): bool
    {
        return DmsJob::query()->where('job_type', NetworkRules::JOB_DISCOVER)->where('target_id', $deviceId)->whereIn('status', ['queued', 'running', 'pending'])->where('expires_at', '>', now())->exists();
    }

    private function scrubExpired(): int
    {
        $count = 0;
        foreach (DmsJob::query()->where('job_type', NetworkRules::JOB_SNMP_POLL)->where('expires_at', '<', now())->where('payload', 'not like', '%[removed]%')->limit(100)->get() as $job) {
            NetworkJobs::scrubSecrets($job);
            $count++;
        }

        return $count;
    }
}
