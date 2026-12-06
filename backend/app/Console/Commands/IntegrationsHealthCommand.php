<?php

namespace App\Console\Commands;

use App\Services\Integrations\ConnectorManager;
use App\Services\Integrations\HealthMonitor;
use Illuminate\Console\Command;
use Throwable;

class IntegrationsHealthCommand extends Command
{
    protected $signature = 'dms:integrations:health';

    protected $description = 'Probe enabled connectors whose scheduled health check is due (back-off and circuit breaker apply).';

    public function handle(HealthMonitor $monitor, ConnectorManager $manager): int
    {
        $checked = 0;
        foreach ($monitor->due() as $instance) {
            try {
                $manager->checkHealth($instance);
                $checked++;
            } catch (Throwable $e) {
                report($e);
            }
        }
        $this->info("checked={$checked}");

        return self::SUCCESS;
    }
}
