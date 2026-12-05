<?php

namespace App\Console\Commands;

use App\Services\Automation\WorkflowService;
use App\Support\Tenancy;
use Illuminate\Console\Command;

/** One scheduler pass of the workflow engine for every active organisation: cron triggers, approval expiry, runs that are due. Scheduled every minute. */
class AutomationTick extends Command
{
    protected $signature = 'dms:automation:tick';
    protected $description = 'Start due scheduled workflows and advance workflow runs';

    public function handle(WorkflowService $workflows): int
    {
        $total = ['started' => 0, 'advanced' => 0, 'expired' => 0];
        Tenancy::eachTenant(function () use ($workflows, &$total): void {
            foreach ($workflows->tick() as $key => $n) {
                $total[$key] += $n;
            }
        });
        $this->info("Scheduled runs started: {$total['started']}; runs advanced: {$total['advanced']}; approvals expired: {$total['expired']}");

        return self::SUCCESS;
    }
}
