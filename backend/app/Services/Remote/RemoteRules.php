<?php

namespace App\Services\Remote;

use App\Models\User;
use RuntimeException;

final class RemoteRules
{
    public const CONSENT_JOB = 'remote_consent_request';

    public const MODES = ['consent_required' => 'Ask the person at the PC first', 'notify_only' => 'Tell the person at the PC, do not wait', 'unattended_allowed' => 'Allowed without asking (for example lab PCs with nobody signed in)'];

    /** Strictest first. */
    private const STRICTNESS = ['consent_required' => 0, 'notify_only' => 1, 'unattended_allowed' => 2];

    public static function isRemoteJobType(?string $type): bool
    {
        return strtolower(trim((string) $type)) === self::CONSENT_JOB;
    }

    public static function stricter(string $a, string $b): string
    {
        return (self::STRICTNESS[$a] ?? 0) <= (self::STRICTNESS[$b] ?? 0) ? $a : $b;
    }
}
