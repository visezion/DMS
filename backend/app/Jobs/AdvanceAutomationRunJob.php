<?php

namespace App\Jobs;

use App\Models\Automation\AutomationRun;
use App\Services\Automation\WorkflowService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Advances one automation run. The tenant context travels with the job (Queue::createPayloadUsing), so the run is read and
 * written inside its own organisation. The scheduler (dms:automation:tick) does the same work, so a stopped worker only delays runs.
 */
class AdvanceAutomationRunJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $runId)
    {
    }

    public function handle(WorkflowService $workflows): void
    {
        $run = AutomationRun::query()->find($this->runId);
        if ($run && ! $run->isFinished()) {
            $workflows->advanceNow($run);
        }
    }
}
