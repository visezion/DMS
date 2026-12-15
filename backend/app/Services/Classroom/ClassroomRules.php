<?php

namespace App\Services\Classroom;

/**
 * Vocabulary of the room module and its guardrails. Room jobs change what a user can do on a PC, so they are created
 * only by ClassroomControl / ClassroomScheduler for a person (or the bookings that a person set up). AI may suggest, never act.
 */
final class ClassroomRules
{
    public const JOB_APPLY = 'classroom_apply_profile';
    public const JOB_REVERT = 'classroom_revert_profile';
    public const JOB_LOCK = 'classroom_lock';
    public const JOB_UNLOCK = 'classroom_unlock';
    public const JOB_REPORT = 'classroom_report';
    public const JOB_TYPES = [self::JOB_APPLY, self::JOB_REVERT, self::JOB_LOCK, self::JOB_UNLOCK, self::JOB_REPORT];

    /** Everything except the read-only report changes the PC: never created by AI or the generic job endpoint. */
    public const CHANGING_JOB_TYPES = [self::JOB_APPLY, self::JOB_REVERT, self::JOB_LOCK, self::JOB_UNLOCK];

    public const HUMAN = 'human';
    public const SYSTEM = 'system';

    public const APP_MODES = ['off', 'block', 'allow'];
    public const WEB_MODES = ['off', 'deny', 'allow'];
    public const CLEANUPS = ['none', 'logoff', 'restart'];
    public const RECURRENCES = ['none', 'daily', 'weekly'];

    public static function isClassroomJobType(?string $type): bool
    {
        return in_array(strtolower(trim((string) $type)), self::JOB_TYPES, true);
    }

    public static function isChangingJobType(?string $type): bool
    {
        return in_array(strtolower(trim((string) $type)), self::CHANGING_JOB_TYPES, true);
    }

    /** A lock or profile is not repeated blindly by the generic retry: the session may be over by then. */
    public static function disablesAutoRetry(?string $type): bool
    {
        return self::isClassroomJobType($type);
    }

    /** Only a person (or the bookings they created) locks screens, logs users off, starts strict mode or ends a session. */
    public static function assertNotAi(string $origin, string $what): void
    {
        if (! in_array($origin, [self::HUMAN, self::SYSTEM], true)) {
            throw new ClassroomException('human_required', 'Only a person can do this ('.$what.'). AI assistants may suggest, never lock, log off or start strict mode.');
        }
    }
}
