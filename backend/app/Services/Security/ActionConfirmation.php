<?php

namespace App\Services\Security;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * The one confirmation for dangerous actions: the acting admin re-enters their own password, and the action runs at once.
 * (DMS no longer waits for a second person.) Both outcomes are audited; a wrong password changes nothing.
 */
final class ActionConfirmation
{
    public const FIELD = 'confirm_password';

    public function __construct(private readonly AuditLogger $audit) {}

    /** Validation rule for the password field of a confirmed action. */
    public static function rule(): array
    {
        return [self::FIELD => ['required', 'string', 'max:255']];
    }

    /**
     * Checks the password of $user for $action and records the result. Throws a ValidationException on the confirm_password
     * field when it is missing or wrong.
     */
    public function require(?User $user, mixed $password, string $action, string $entityType, string $entityId): void
    {
        $ok = $user !== null && is_string($password) && $password !== '' && Hash::check($password, (string) $user->password);

        $this->audit->log($action.($ok ? '.confirmed' : '.denied'), $entityType, $entityId, null,
            $ok ? ['confirmation' => 'password'] : ['reason' => 'password_confirmation_failed'], $user?->id);

        if (! $ok) {
            throw ValidationException::withMessages([self::FIELD => 'Your password is not correct. Nothing was changed.']);
        }
    }
}
