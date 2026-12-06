<?php

namespace App\Services\GroupPolicy\SambaTool;

final class SambaToolResult
{
    /** @param ?string $location where a backup was written (a local folder, or "ssh://user@host/path"), when the call made one */
    public function __construct(
        public readonly int $exitCode,
        public readonly string $stdout,
        public readonly string $stderr,
        public readonly int $durationMs,
        public readonly ?string $location = null,
    ) {
    }
}
