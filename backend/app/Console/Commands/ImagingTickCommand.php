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
        $counts = $deployments->tick();
        $replaced = $assignments->runDue();
        $this->info("Started {$counts['started']} scheduled re-image(s), marked {$counts['stalled']} stalled, queued {$replaced} replacement(s) for group images.");

        return self::SUCCESS;
    }
}
