<?php

namespace App\Console\Commands;

use App\Domain\EndpointIntelligence\IntelligenceHistoryPruner;
use Illuminate\Console\Command;

/** Deletes endpoint-intelligence history beyond the retention period (DMS_INTELLIGENCE_HISTORY_DAYS, default 30). */
class PruneIntelligenceHistory extends Command
{
    protected $signature = 'dms:intelligence:prune {--days= : Keep this many days instead of DMS_INTELLIGENCE_HISTORY_DAYS (default 30)}';

    protected $description = 'Delete health snapshots, health and risk scores and feature snapshots beyond the retention period (the newest of each PC is kept)';

    public function handle(IntelligenceHistoryPruner $pruner): int
    {
        $days = $this->option('days') !== null ? (int) $this->option('days') : null;
        $deleted = $pruner->prune($days);

        $this->info(sprintf(
            'Pruned intelligence history older than %d days: %s.',
            $days !== null ? max(1, min(3650, $days)) : $pruner->retentionDays(),
            implode(', ', array_map(fn ($table, $count) => $table.' '.$count, array_keys($deleted), $deleted))
        ));

        return self::SUCCESS;
    }
}
