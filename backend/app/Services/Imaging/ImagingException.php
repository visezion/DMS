<?php

namespace App\Services\Imaging;

use RuntimeException;

/** A refusal or failure in the Imaging module, with a message meant for the admin and an HTTP status for API callers. */
class ImagingException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422, public readonly ?int $offset = null)
    {
        parent::__construct($message);
    }
}
