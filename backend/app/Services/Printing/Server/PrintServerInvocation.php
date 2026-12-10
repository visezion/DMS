<?php

namespace App\Services\Printing\Server;

/** One allowlisted command as an argv array (never a shell string). Built only by LpadminCommands. */
final class PrintServerInvocation
{
    /** @param list<string> $argv */
    public function __construct(public readonly string $action, public readonly array $argv)
    {
    }
}
