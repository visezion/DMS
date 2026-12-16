<?php

namespace App\Console\Commands;

use App\Services\Health\HealthCheckRunner;
use App\Support\Tenancy;
use Illuminate\Console\Command;

/** Runs the health check (self-test) for every organization: dms:health-check --trigger=manual|upgrade|daily. */
class HealthCheckCommand extends Command
{
    protected $signature = 'dms:health-check {--trigger=manual : manual, upgrade or daily}';
    protected $description = 'Run the health check: server self-test and, when a test PC is set, a diagnosis of that PC';

    public function handle(HealthCheckRunner $runner): int
    {
        $trigger = (string) $this->option('trigger');
        if (! in_array($trigger, ['manual', 'upgrade', 'daily'], true)) {
            $this->error('The trigger must be manual, upgrade or daily.');

            return self::INVALID;
        }
        $failed = false;
        Tenancy::eachTenant(function () use ($runner, $trigger, &$failed): void {
            try {
                $run = $runner->run($trigger);
                $this->info('Health check '.$run->status.' ('.$run->trigger.')');
                foreach ((array) $run->results as $r) {
                    $this->line(sprintf('  [%s] %s: %s', strtoupper((string) $r['status']), $r['label'], $r['detail']));
                }
                $failed = $failed || $run->status === 'failed';
            } catch (\Throwable $e) {
                report($e);
                $this->error('Health check could not run for one organization: '.$e->getMessage());
                $failed = true;
            }
        });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
