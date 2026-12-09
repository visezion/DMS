<?php

namespace App\Services\Printing\Server;

/** Output of one command, already scrubbed of secrets and URI credentials. */
final class PrintServerResult
{
    public function __construct(
        public readonly int $exitCode,
        public readonly string $stdout,
        public readonly string $stderr = '',
        public readonly int $durationMs = 0,
    ) {
    }
}
