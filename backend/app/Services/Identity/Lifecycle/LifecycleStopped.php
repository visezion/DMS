<?php

namespace App\Services\Identity\Lifecycle;

use RuntimeException;

/** A safety check stopped the run before anything changed in AD; the message is shown to the admin as is. */
final class LifecycleStopped extends RuntimeException
{
}
