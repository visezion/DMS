<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Deletes software usage rows older than the retention period (400 days by default), for every organization. */
class SoftwareUsagePruneCommand extends Command
{
    public const RETENTION_DAYS = 400;

    protected $signature = 'dms:software-usage:prune {--days=400 : Keep this many days of usage}';

    protected $description = 'Delete software usage rows older than the retention period';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->startOfDay()->subDays($days)->toDateString();
        $deleted = DB::table('software_usage_daily')->where('day', '<', $cutoff)->delete();
        $this->info('Pruned '.$deleted.' software usage row(s) older than '.$days.' days.');

        return self::SUCCESS;
    }
}
