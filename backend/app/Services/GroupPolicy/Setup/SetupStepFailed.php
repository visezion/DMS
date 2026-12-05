<?php

namespace App\Services\GroupPolicy\Setup;

use RuntimeException;

/** Internal: stops the automatic setup after a failed step (the step log already holds the reason). */
final class SetupStepFailed extends RuntimeException
{
}
