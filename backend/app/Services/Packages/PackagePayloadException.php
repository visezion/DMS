<?php

namespace App\Services\Packages;

/**
 * Raised when a package version cannot be turned into an install payload (missing artifact,
 * unsupported type, unreachable download host, ...). The message is user-facing.
 */
class PackagePayloadException extends \RuntimeException
{
}
