<?php

namespace App\Services\Lockdown;

use RuntimeException;

/**
 * A refusal the Lockdown pages show in plain words. `code` is stable (tests and the API use it), `details` carries the
 * devices that failed a gate.
 */
class LockdownException extends RuntimeException
{
    /**
     * @param  array<string,mixed>  $details
     */
    public function __construct(public readonly string $errorCode, string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
