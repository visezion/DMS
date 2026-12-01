<?php

namespace App\Services\Lockdown;

use Illuminate\Http\Request;

/**
 * Who is acting: an interactive person (a signed-in browser session) or something else (an API token issued to an
 * integration, an AI assistant, an automation). Only a person can create or approve an enforce approval; the server never
 * lets the answer come from the request body.
 */
final class LockdownActor
{
    public const HUMAN = 'human';
    public const SERVICE = 'service';
    public const AI = 'ai';

    public static function fromRequest(Request $request): string
    {
        $user = $request->user();
        if ($user === null) {
            return self::SERVICE;
        }
        $token = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;

        return $token === null ? self::HUMAN : self::SERVICE;
    }

    public static function isHuman(string $actorType): bool
    {
        return $actorType === self::HUMAN;
    }
}
