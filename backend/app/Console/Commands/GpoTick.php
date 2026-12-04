<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\GroupPolicy\GpoDeviceReport;
use App\Services\GroupPolicy\GpoJobs;
use App\Services\GroupPolicy\GroupPolicyAvailability;
use App\Services\Jobs\JobHousekeeping;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Scheduled Group Policy work. While the module is off (no enabled Samba AD connection) it only cancels Group Policy jobs
 * still waiting. Otherwise it asks online, domain-joined PCs with a recent agent for a fresh report when theirs is older than
 * gpo.report_interval_hours. Bounded per run.
 */
class GpoTick extends Command
{
    protected $signature = 'dms:gpo:tick';
    protected $description = 'Ask PCs for daily Group Policy reports, or cancel Group Policy jobs while the module is off';

    private const PER_RUN = 50;

    public function handle(GroupPolicyAvailability $availability, GpoJobs $jobs, JobHousekeeping $housekeeping): int
    {
        if (! $availability->enabled()) {
            // Runs too: a waiting run of a cancelled job must not reach the PC.
            $cancelled = $housekeeping->cancelJobs(DmsJob::query()->whereIn('job_type', [GpoJobs::JOB_REFRESH, GpoJobs::JOB_REPORT])
                ->where('status', 'queued')->pluck('id')->all(), 'cancelled: Group Policy management is off');
            $this->info("Group Policy is off; cancelled {$cancelled} waiting job(s).");

            return self::SUCCESS;
        }
        $hours = (int) config('gpo.report_interval_hours', 24);
        if ($hours <= 0) {
            $this->info('Automatic Group Policy reports are turned off.');

            return self::SUCCESS;
        }
        $fresh = GpoDeviceReport::query()->where('collected_at', '>=', now()->subHours($hours))->pluck('device_id')->all();
        $busy = DmsJob::query()->whereIn('job_type', [GpoJobs::JOB_REFRESH, GpoJobs::JOB_REPORT])->whereIn('status', ['queued', 'running'])->pluck('target_id')->all();
        $queued = 0;
        foreach (Device::query()->where('last_seen_at', '>=', now()->subMinutes(20))->whereNotIn('id', array_merge($fresh, $busy))->orderBy('last_seen_at', 'desc')->limit(500)->get() as $device) {
            if ($queued >= self::PER_RUN || $jobs->refusal($device) !== null) {
                continue;
            }
            try {
                $jobs->queueReport($device, null);
                $queued++;
            } catch (RuntimeException) {
            }
        }
        $this->info("Asked {$queued} PC(s) for a Group Policy report.");

        return self::SUCCESS;
    }
}
