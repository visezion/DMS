<?php

namespace App\Console\Commands;

use App\Services\Jobs\JobHousekeeping;
use Illuminate\Console\Command;

/**
 * Closes jobs that would otherwise stay open forever: runs for deleted devices, runs not picked up before their job expired,
 * runs a device picked up but never answered (jobs.stale_running_hours, default 24) and jobs left without any run.
 */
class JobsHousekeepingCommand extends Command
{
    protected $signature = 'dms:jobs:housekeeping';
    protected $description = 'Close job runs for deleted devices, expired jobs and devices that never answered';

    public function handle(JobHousekeeping $housekeeping): int
    {
        $counts = $housekeeping->sweep();
        $this->info(sprintf(
            'Closed %d run(s) of deleted devices, %d of cancelled jobs, %d not delivered before expiry, %d without an answer; cancelled %d job(s) without runs.',
            $counts['device_gone'], $counts['job_closed'], $counts['expired_undelivered'], $counts['stale_running'], $counts['orphan_jobs'],
        ));

        return self::SUCCESS;
    }
}
