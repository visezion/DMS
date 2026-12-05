<?php

namespace App\Services\Remote;

use App\Models\User;
use RuntimeException;

/**
 * Who is asking. Only a signed-in person using the console can start or approve a session; an AI, an automation or an API
 * token is a different source and is refused by RemoteSessionService (reserved guardrail: AI never starts sessions).
 */
final class RemoteActor
{
    private function __construct(public readonly string $source, public readonly ?User $user)
    {
    }

    public static function console(User $user): self
    {
        return new self('console', $user);
    }

    public static function automation(string $source = 'ai'): self
    {
        return new self($source, null);
    }

    public function isHuman(): bool
    {
        return $this->source === 'console' && $this->user !== null;
    }
}
