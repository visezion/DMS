<?php

namespace App\Services\Automation;

/** A refused automation operation. The message is safe to show to an administrator. */
class AutomationException extends \RuntimeException
{
    /** @param list<string> $problems */
    public function __construct(public readonly string $errorCode, string $message, public readonly array $problems = [])
    {
        parent::__construct($message);
    }
}
