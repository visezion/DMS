<?php

namespace App\Services\Identity\Lifecycle;

/**
 * The OpenLDAP logon name as a sAMAccountName, with the same rules as the Authentication Service
 * (identity/auth-service SamAccountNameMapper): the name is used as is, or not at all. Never renamed.
 */
final class SamAccountName
{
    public const MAX_LENGTH = 20;
    private const FORBIDDEN = '"/\\[]:;|=,+*?<>@';

    public static function map(string $username): ?string
    {
        if ($username === '' || mb_strlen($username) > self::MAX_LENGTH || preg_match('/[\x00-\x1f\x7f]/', $username) === 1
            || strpbrk($username, self::FORBIDDEN) !== false
            || str_starts_with($username, ' ') || str_ends_with($username, ' ') || str_ends_with($username, '.')) {
            return null;
        }

        return $username;
    }
}
