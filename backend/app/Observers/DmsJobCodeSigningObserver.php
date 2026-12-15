<?php

namespace App\Observers;

use App\Models\DmsJob;
use App\Services\Trust\CodeSigningJobGuard;

/**
 * Only the code-signing trust sync may create `codesign_trust` jobs. This check runs for every DmsJob created through the
 * model, whatever creates it (see CodeSigningJobGuard). It lives here, not in the model, because models must not depend on
 * services (deptrac.yaml).
 */
class DmsJobCodeSigningObserver
{
    public function creating(DmsJob $job): void
    {
        CodeSigningJobGuard::assertCreatable(
            (string) $job->job_type,
            is_array($job->payload) ? $job->payload : [],
            $job->created_by,
        );
    }
}
