<?php

namespace App\Providers;

use App\Models\JobRun;
use App\Services\Devices\DeviceDecommissionService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Wires "Remove from DMS and the domain": a finished job run of a PC that is being removed moves its run on (without touching the
 * check-in controller), and the schedule catches time-outs and PCs that come back after a restart.
 */
class DeviceDecommissionServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        JobRun::updated(function (JobRun $run): void {
            if (! in_array($run->status, ['success', 'failed', 'cancelled', 'expired'], true) || ! $run->wasChanged('status')) {
                return;
            }
            try {
                app(DeviceDecommissionService::class)->onJobRunFinished($run);
            } catch (Throwable $e) {
                report($e); // a bookkeeping failure must never break the agent's result upload
            }
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('dms:devices:decommission-run')->everyMinute()->withoutOverlapping(10);
        });
    }
}
