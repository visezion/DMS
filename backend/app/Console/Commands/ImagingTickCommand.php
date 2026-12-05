<?php

namespace App\Console\Commands;

use App\Services\Imaging\ImageAssignmentService;
use App\Services\Imaging\ImageDeploymentService;
use Illuminate\Console\Command;

/**
 * Imaging scheduler work: starts re-images whose scheduled time came (their image is already downloaded), marks re-images whose PC
 * never came back as stalled, and starts the scheduled replacements of group image assignments.
 */
class ImagingTickCommand extends Command
{
    protected $signature = 'dms:imaging:tick';
    protected $description = 'Start scheduled re-images and mark the ones that did not come back';

    public function handle(ImageDeploymentService $deployments, ImageAssignmentService $assignments): int
    {
        // The setup checklist shows whether the scheduler runs.
        \Illuminate\Support\Facades\Cache::put(\App\Services\Imaging\ImagingSetupGuide::TICK_CACHE_KEY, now()->toIso8601String(), now()->addDay());
        // Once per organisation (one pass in a single-organisation installation).
        $counts = ['started' => 0, 'stalled' => 0, 'failed' => 0];
        $replaced = 0;
        $run = function () use ($deployments, $assignments, &$counts, &$replaced): void {
            foreach ($deployments->tick() as $key => $n) {
                $counts[$key] = ($counts[$key] ?? 0) + $n;
            }
            $replaced += $assignments->runDue();
        };
        if ((bool) config('dms.standalone_mode', true)) {
            $run();
        } else {
            \App\Support\Tenancy::eachTenant(fn () => $run());
        }
        $this->info("Started {$counts['started']} scheduled re-image(s), marked {$counts['stalled']} stalled, failed {$counts['failed']} that never moved, queued {$replaced} replacement(s) for group images.");

        return self::SUCCESS;
    }
}
