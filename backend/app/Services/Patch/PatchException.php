<?php

namespace App\Services\Patch;

use RuntimeException;

/** A refusal the Updates pages show in plain words. `errorCode` is stable (tests and the API use it). */
class PatchException extends RuntimeException
{
    /** @param array<string,mixed> $details */
    public function __construct(public readonly string $errorCode, string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
