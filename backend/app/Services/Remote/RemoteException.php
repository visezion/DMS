<?php

namespace App\Services\Remote;

use App\Models\User;
use RuntimeException;

class RemoteException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
