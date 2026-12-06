<?php

namespace App\Services\Patch;

/** Vocabulary shared by the Updates code: job types, severities, who may act. */
final class PatchRules
{
    public const JOB_SCAN = 'patch_scan';
    public const JOB_INSTALL = 'patch_install';
    public const JOB_POLICY = 'patch_policy';
    public const JOB_TYPES = [self::JOB_SCAN, self::JOB_INSTALL, self::JOB_POLICY];

    /** Job types that change the device: only the Updates pages create them, never AI or the generic job endpoint. */
    public const CHANGING_JOB_TYPES = [self::JOB_INSTALL, self::JOB_POLICY];

    public const SEVERITIES = ['critical', 'important', 'moderate', 'low'];
    public const HUMAN = 'human';

    public static function isPatchJobType(?string $type): bool
    {
        return in_array(strtolower(trim((string) $type)), self::JOB_TYPES, true);
    }

    public static function isChangingJobType(?string $type): bool
    {
        return in_array(strtolower(trim((string) $type)), self::CHANGING_JOB_TYPES, true);
    }

    /** Installing is re-driven by the patch run, never retried blindly by the generic job retry. */
    public static function disablesAutoRetry(?string $type): bool
    {
        return self::isPatchJobType($type);
    }

    /** MSRC severity, or "critical" for the Windows "Critical Updates" classification that has no MSRC rating. */
    public static function effectiveSeverity(?string $severity, ?string $classification): ?string
    {
        if (is_string($severity) && in_array($severity, self::SEVERITIES, true)) {
            return $severity;
        }

        return $classification === 'critical' ? 'critical' : null;
    }

    public static function assertHuman(string $actorType, string $what): void
    {
        if ($actorType !== self::HUMAN) {
            throw new PatchException('human_required', 'Only a person can do this ('.$what.'). AI assistants and automation may recommend updates, but never approve or run them.');
        }
    }
}
