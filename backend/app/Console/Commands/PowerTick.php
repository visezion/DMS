<?php

namespace App\Console\Commands;

use App\Services\Power\PowerScheduleRunner;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Throwable;

/** Starts the wake-ups and shutdowns of power schedules that are due (once each, up to 10 minutes late) and updates the outcome per PC. Every minute. */
class PowerTick extends Command
{
    protected $signature = 'dms:power:tick';
    protected $description = 'Run the due wake-ups and shutdowns of power schedules';

    public function handle(PowerScheduleRunner $runner): int
    {
        $started = 0;
        Tenancy::eachTenant(function () use ($runner, &$started): void {
            try {
                $started += count($runner->tick());
            } catch (Throwable $e) {
                report($e);
            }
        });
        $this->info("Power schedules: started {$started} run(s).");

        return self::SUCCESS;
    }
}
