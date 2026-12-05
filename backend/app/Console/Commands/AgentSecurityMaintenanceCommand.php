<?php

namespace App\Console\Commands;

use App\Services\AgentSecurity\AgentSecurityService;
use Illuminate\Console\Command;

class AgentSecurityMaintenanceCommand extends Command
{
    protected $signature = 'dms:agent-security:maintain
        {--skip-missed : Do not raise missed check-in events}
        {--skip-prune : Do not apply the event retention}';

    protected $description = 'Raise missed check-in security events (device not seen for N x interval) and prune old agent security events.';

    public function handle(AgentSecurityService $service): int
    {
        if (! $this->option('skip-missed')) {
            $result = $service->raiseMissedCheckins();
            $this->info("Missed check-ins: checked {$result['checked']} overdue device(s), raised {$result['raised']} event(s).");
        }
        if (! $this->option('skip-prune')) {
            $this->info('Pruned security events: '.$service->prune());
        }

        return self::SUCCESS;
    }
}
