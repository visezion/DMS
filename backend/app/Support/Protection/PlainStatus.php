<?php

namespace App\Support\Protection;

use App\Services\Protection\ProtectionStatus;

/**
 * Plain-language view of the display statuses, for the pages people read at a glance (Overview, Device Detail).
 *
 * This only groups and words what ProtectionStatus already derived: a PC is "Protected" here only when its display status is
 * `protected` (the engine confirmed the current session), exactly as everywhere else. Nothing here decides a status.
 */
final class PlainStatus
{
    /** Offline shortly after a successful Recovery boot (once): the original Windows does not run the DMS agent (ProtectionDeviceQuery::detail). */
    public const RECOVERY_BOOT_HEADLINE = 'Offline: probably running the recovery system';

    public const RECOVERY_BOOT_NEXT_STEP = 'A recovery boot (once) was sent to this PC shortly before it went silent. The original Windows does not run the DMS agent, so DMS cannot reach it there: restart the PC locally (at the PC or through Remote Desktop) to return to the protected disk.';

    public const GROUP_PROTECTED = 'protected';
    public const GROUP_MAINTENANCE = 'maintenance';
    public const GROUP_ATTENTION = 'attention';
    public const GROUP_OFFLINE = 'offline';

    /** @var array<string,list<string>> display statuses of each group */
    public const GROUPS = [
        self::GROUP_PROTECTED => ['protected'],
        self::GROUP_MAINTENANCE => ['maintenance'],
        self::GROUP_ATTENTION => ['unprotected', 'pending_restart', 'error', 'unsupported', 'unknown'],
        self::GROUP_OFFLINE => ['offline'],
    ];

    public const GROUP_LABELS = [
        self::GROUP_PROTECTED => 'Protected',
        self::GROUP_MAINTENANCE => 'In maintenance',
        self::GROUP_ATTENTION => 'Needs attention',
        self::GROUP_OFFLINE => 'Offline',
    ];

    public const GROUP_HINTS = [
        self::GROUP_PROTECTED => 'Changes are erased at restart',
        self::GROUP_MAINTENANCE => 'Changes are kept until refreeze',
        self::GROUP_ATTENTION => 'Not protected, or a problem',
        self::GROUP_OFFLINE => 'Not checking in',
    ];

    public const GROUP_TONES = [
        self::GROUP_PROTECTED => 'emerald',
        self::GROUP_MAINTENANCE => 'sky',
        self::GROUP_ATTENTION => 'amber',
        self::GROUP_OFFLINE => 'slate',
    ];

    public static function group(?string $status): string
    {
        foreach (self::GROUPS as $group => $statuses) {
            if (in_array($status, $statuses, true)) {
                return $group;
            }
        }

        return self::GROUP_ATTENTION;
    }

    /**
     * @param  array<string,int>  $byStatus display status => count
     * @return array<string,int> group => count (every enrolled device lands in exactly one group)
     */
    public static function groupCounts(array $byStatus): array
    {
        $counts = array_fill_keys(array_keys(self::GROUPS), 0);
        foreach (ProtectionStatus::DISPLAY_STATUSES as $status) {
            $counts[self::group($status)] += (int) ($byStatus[$status] ?? 0);
        }

        return $counts;
    }

    /**
     * Whether the signed-in user may use this operation and the engine build supports it (UiOperations::picker() output).
     *
     * @param  array<string,array{label:string,ops:list<UiOperation>}>  $picker
     */
    public static function available(array $picker, string $operation): bool
    {
        foreach ($picker as $group) {
            foreach ($group['ops'] as $candidate) {
                if ($candidate->key === $operation) {
                    return $candidate->supported();
                }
            }
        }

        return false;
    }

    /**
     * Engine 0.5.3: the report says a restart is still needed. Either the active provider carries
     * `details.pending_restart = {reason, blocked_by, since}` or `errors[]` has code `restart_pending`.
     * Read only; it adds a "waiting for restart" note and never changes a status.
     *
     * @param  array<string,mixed>  $protection  providers, active_provider and errors of a stored report
     * @return array{reason:string,title:string,text:string,what:?string,since:?string}|null
     */
    public static function pendingRestart(array $protection): ?array
    {
        $active = $protection['active_provider'] ?? null;
        $blockedBy = null;
        $what = null;
        $since = null;
        $found = false;
        foreach ((array) ($protection['providers'] ?? []) as $provider) {
            if (! is_array($provider) || ($active !== null && ($provider['id'] ?? null) !== $active)) {
                continue;
            }
            $pending = $provider['details']['pending_restart'] ?? null;
            if (is_array($pending) && $pending !== []) {
                $found = true;
                $blockedBy = is_string($pending['blocked_by'] ?? null) ? $pending['blocked_by'] : null;
                $what = is_string($pending['reason'] ?? null) ? $pending['reason'] : null;
                $since = is_string($pending['since'] ?? null) ? $pending['since'] : null;
                break;
            }
        }
        foreach ((array) ($protection['errors'] ?? []) as $error) {
            if (is_array($error) && ($error['code'] ?? null) === 'restart_pending') {
                $found = true;
                break;
            }
        }
        if (! $found) {
            return null;
        }

        return ProtectionFormat::restartDeferralFor((string) $blockedBy) + ['what' => $what, 'since' => $since];
    }

    /** Statuses of the "Needs attention" group as a filter value for the computers list. */
    public static function attentionFilter(): string
    {
        return implode(',', self::GROUPS[self::GROUP_ATTENTION]);
    }

    /**
     * A freeze was requested but the PC still runs unfrozen (or in maintenance): it only takes effect at the next restart.
     * This never says anything is protected; it only explains why the PC is not yet.
     */
    public static function refreezePending(?string $status, ?string $requestedMode): bool
    {
        return $requestedMode === 'frozen' && in_array($status, ['pending_restart', 'maintenance', 'unprotected'], true);
    }

    /**
     * An "unsupported" PC that is not really a dead end: the engine is installed and DMS Native Protection (`vhdx`) is implemented
     * by it, but not installed on this PC yet. It stays in the "Needs attention" group (it is not protected and someone has to act),
     * only its wording changes: it is waiting to be set up, not unable to be protected.
     *
     * @param  array<int,mixed>|null  $providers  the stored `providers` list
     * @param  array<string,mixed>|null  $boot  the stored boot object (a layout already present means nothing is left to install)
     */
    public static function nativeReady(?bool $engineInstalled, ?array $providers, ?string $activeProvider, ?array $boot): bool
    {
        if ($engineInstalled !== true || $activeProvider === ProtectionProviders::VHDX || $boot !== null) {
            return false;
        }
        foreach ((array) $providers as $provider) {
            if (is_array($provider) && ($provider['id'] ?? null) === ProtectionProviders::VHDX) {
                return ($provider['details']['implemented'] ?? null) === true;
            }
        }

        return false;
    }

    /**
     * True when nothing protects the PC yet and Microsoft UWF can: the edition has it and it is either on already or only its Windows feature
     * is not turned on yet (the UWF policy turns the feature on first).
     *
     * @param  array<int,mixed>|null  $providers
     */
    public static function uwfReady(?array $providers, ?string $activeProvider): bool
    {
        if ($activeProvider !== null && $activeProvider !== '' && $activeProvider !== ProtectionProviders::NONE) {
            return false;
        }
        foreach ((array) $providers as $provider) {
            if (is_array($provider) && ($provider['id'] ?? null) === ProtectionProviders::UWF) {
                return ($provider['available'] ?? null) === true || ($provider['reason'] ?? null) === 'feature_not_installed';
            }
        }

        return false;
    }

    /** What to do on a PC that Microsoft UWF can protect but nothing protects yet. */
    public const UWF_NEXT_STEP = 'Nothing protects this PC yet. Its Windows edition includes Microsoft UWF: assign the policy "Microsoft UWF: Freeze C:" to this PC or its group. If the UWF feature is not turned on yet, the policy turns it on first and the PC restarts.';

    /** One plain sentence: what is this PC's state, in words a lab assistant uses. */
    public static function headline(?string $status, ?string $requestedMode = null, bool $nativeReady = false, ?string $engineProblem = null): string
    {
        if (self::refreezePending($status, $requestedMode)) {
            return 'Refreeze pending: applies at the next restart';
        }
        if ($status === 'unsupported' && $nativeReady) {
            return 'Ready for DMS Native Protection';
        }
        if ($status === 'error' && $engineProblem === 'child_reused') {
            return 'Needs attention: the last restart did not reset this PC';
        }
        if ($status === 'error' && $engineProblem !== null) {
            return 'Needs attention: the protection engine is not running';
        }

        return match ($status) {
            'protected' => 'Protected: changes are erased at restart',
            'maintenance' => 'In maintenance: changes are kept until refreeze',
            'unprotected' => 'Not protected: changes are kept',
            'pending_restart' => 'Restart needed: a protection change waits for the next restart',
            'offline' => 'Offline: protection cannot be confirmed right now',
            'unsupported' => 'This PC cannot be protected yet',
            'error' => 'Needs attention: protection reported a problem',
            default => 'No protection report yet',
        };
    }

    /** What to do next, in plain words. */
    public static function nextStep(?string $status, ?string $requestedMode = null, bool $nativeReady = false, ?string $engineProblem = null, bool $uwfReady = false): string
    {
        if (self::refreezePending($status, $requestedMode)) {
            return 'The PC has been asked to freeze, but it has not restarted yet, so it is NOT protected now and keeps every change. Restart it to finish the refreeze.';
        }
        if ($uwfReady && in_array($status, ['unprotected', 'unsupported'], true)) {
            return self::UWF_NEXT_STEP;
        }
        if ($status === 'unsupported' && $nativeReady) {
            return 'Check this PC, then install DMS Native Protection (experimental). Windows Unified Write Filter is not available on this edition, so DMS Native Protection is the way to protect it.';
        }
        if ($status === 'error' && $engineProblem === 'child_reused') {
            return NativeEngineHealth::REUSED_FIX;
        }
        if ($status === 'error' && $engineProblem !== null) {
            return NativeEngineHealth::FIX;
        }

        return match ($status) {
            'protected' => 'Nothing to do. To install software or updates, start maintenance, then refreeze.',
            'maintenance' => 'Install what you need, then refreeze so the PC goes back to a clean state.',
            'unprotected' => 'Protect the PC again with Refreeze, or start maintenance if you are still working on it.',
            'pending_restart' => 'Restart the PC to finish the change.',
            'offline' => 'Switch the PC on and connect it to the network. It shows its real status as soon as it checks in.',
            'unsupported' => 'See the technical details below for why. Install DMS Native Protection if it is available for this PC.',
            'error' => 'Refresh the status first. If the problem stays, open the technical details below.',
            default => 'Wait for the PC to check in, or install protection on it.',
        };
    }
}
