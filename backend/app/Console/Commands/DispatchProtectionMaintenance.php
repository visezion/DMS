<?php

namespace App\Console\Commands;

use App\Services\Protection\Maintenance\MaintenanceDispatcher;
use App\Services\Protection\ProtectionTime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Runs one scheduler tick of Workstation Protection maintenance (see MaintenanceDispatcher).
 * Scheduled every minute in routes/console.php; safe to run by hand.
 */
class DispatchProtectionMaintenance extends Command
{
    protected $signature = 'dms:protection:dispatch-maintenance
        {--now= : Evaluate as of this ISO-8601 instant instead of the current time (diagnostics)}
        {--skip-housekeeping : Do not expire undelivered protection commands in this run}';

    protected $description = 'Open due maintenance windows, dispatch scheduled maintenance in concurrency-limited waves and end finished windows';

    public function handle(MaintenanceDispatcher $dispatcher): int
    {
        $now = null;
        if ($this->option('now') !== null && $this->option('now') !== '') {
            $now = ProtectionTime::parse((string) $this->option('now'));
            if ($now === null) {
                $this->error('--now must be a valid ISO-8601 timestamp.');

                return self::INVALID;
            }
        }

        // Two ticks must never run side by side (a long tick plus the next minute).
        $lock = Cache::lock('protection:dispatch-maintenance', 55);
        if (! $lock->get()) {
            $this->warn('Another maintenance dispatch is still running; skipping this tick.');

            return self::SUCCESS;
        }

        try {
            $stats = $dispatcher->run($now, ! $this->option('skip-housekeeping'));
        } finally {
            $lock->release();
        }

        foreach ($stats as $name => $count) {
            $this->line(sprintf('%s: %d', str_replace('_', ' ', $name), $count));
        }

        return self::SUCCESS;
    }
}
