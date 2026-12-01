<?php

namespace App\Integrations\Contracts;

final class Health
{
    public function __construct(
        public readonly bool $ok,
        public readonly ?string $message = null,
        public readonly ?int $latencyMs = null,
    ) {
    }

    public static function ok(?string $message = null, ?int $latencyMs = null): self
    {
        return new self(true, $message, $latencyMs);
    }

    public static function failed(string $message): self
    {
        return new self(false, mb_substr($message, 0, 500));
    }
}
