<?php

namespace App\Console\Commands;

use App\Models\MaintenanceExecution;
use App\Models\ProtectionEvent;
use App\Services\Protection\ProtectionSettings;
use App\Services\Protection\ProtectionTime;
use Illuminate\Console\Command;

/**
 * Deletes protection events and finished maintenance executions older than the configured retention
 * (protection.events.retention_days, default 365). Command history and audit logs are not touched.
 */
class PruneProtectionEvents extends Command
{
    protected $signature = 'dms:protection:prune-events {--days= : Retention in days (default: the protection.events.retention_days setting)}';

    protected $description = 'Delete protection events and finished maintenance executions beyond the retention period';

    public function handle(ProtectionSettings $settings): int
    {
        $days = $this->option('days') !== null ? max(1, (int) $this->option('days')) : $settings->eventRetentionDays();
        $cutoff = ProtectionTime::now()->subDays($days);

        $events = ProtectionEvent::query()->withoutGlobalScopes()->where('occurred_at', '<', $cutoff)->delete();
        $executions = MaintenanceExecution::query()->withoutGlobalScopes()
            ->whereIn('status', MaintenanceExecution::FINAL_STATUSES)
            ->where('window_end', '<', $cutoff)
            ->delete();

        $this->info(sprintf('Pruned %d protection event(s) and %d maintenance execution(s) older than %d days.', $events, $executions, $days));

        return self::SUCCESS;
    }
}
