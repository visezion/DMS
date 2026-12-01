<?php

namespace App\Services\Identity\Sso;

use RuntimeException;

/** A sign-in problem whose message is safe to show to the person signing in. $reason is the short audit code. */
class SsoException extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $reason = null)
    {
        parent::__construct($message);
    }
}
