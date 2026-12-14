<?php

namespace App\Services\Classroom;

use RuntimeException;

/** A refused classroom action, with a stable code the console shows. */
class ClassroomException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
