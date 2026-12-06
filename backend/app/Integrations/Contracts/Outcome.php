<?php

namespace App\Integrations\Contracts;

/**
 * Result of one delivery attempt. $retryable=false sends the item straight to the dead-letter state.
 */
final class Outcome
{
    public function __construct(
        public readonly bool $ok,
        public readonly ?string $message = null,
        public readonly bool $retryable = true,
    ) {
    }

    public static function delivered(?string $message = null): self
    {
        return new self(true, $message);
    }

    public static function failed(string $message, bool $retryable = true): self
    {
        return new self(false, mb_substr($message, 0, 500), $retryable);
    }
}
