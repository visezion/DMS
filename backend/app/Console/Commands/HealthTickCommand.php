<?php

namespace App\Console\Commands;

use App\Services\Diagnostics\DiagnosticsJobs;
use App\Services\Health\DeployedVersion;
use App\Services\Health\HealthCheckRunner;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Throwable;

/**
 * Every minute, once per organization: marks diagnoses the PC never answered as timed out, ends health check runs that cannot finish, and
 * starts the health check once after an upgrade (a changed deployed version, 2 minutes after it was first seen, never twice for one change).
 */
class HealthTickCommand extends Command
{
    protected $signature = 'dms:health:tick';
    protected $description = 'Finish waiting diagnoses and health checks, and run the health check after an upgrade';

    public function handle(DiagnosticsJobs $diagnostics, HealthCheckRunner $runner, DeployedVersion $version): int
    {
        $upgraded = false;
        try {
            $upgraded = $version->upgradeDue();
        } catch (Throwable $e) {
            report($e);
        }
        $expired = 0;
        $ran = 0;
        Tenancy::eachTenant(function () use ($diagnostics, $runner, $upgraded, &$expired, &$ran): void {
            try {
                $expired += $diagnostics->expireStale();
                $expired += $runner->expireStale();
                if ($upgraded) {
                    $runner->run('upgrade');
                    $ran++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
        $this->info("Health: finished {$expired} waiting item(s), ran {$ran} upgrade check(s).");

        return self::SUCCESS;
    }
}
