<?php

namespace App\Support\Protection;

/**
 * Engine health of a PC protected by DMS Native Protection (`vhdx`). The agent's own probe can say "protected" while the
 * engine service that prepares the clean disk for the next restart is not running (lab finding: TESTPC after install).
 * Such a PC must not look plainly healthy: the next restart may not start clean.
 *
 * Pure: it reads only what a stored report carries and never decides a status by itself (ProtectionStatus::deriveDisplayStatus
 * turns a "protected" session with a problem here into `error`).
 */
final class NativeEngineHealth
{
    public const HEADLINE = 'The protection engine is not running: the next restart may not start clean.';

    public const FIX = 'Restart the PC; if it persists, collect diagnostics with Diagnose this PC.';

    public const REUSED_MESSAGE = 'Last restart did not reset this PC (the protection engine missed a session). The next restart will.';

    public const REUSED_FIX = 'Nothing to fix: restart the PC when it is convenient. If it happens again, collect diagnostics with Diagnose this PC.';

    /**
     * Right after every restart the engine is briefly not answering and the next clean disk is not ready yet (the engine prepares it a few
     * seconds after it starts). These two problems count only once they have lasted this long, so a normal restart never shows as Error.
     */
    public const GRACE_MINUTES = 10;

    /** Problems that are normal for a short time after a restart. */
    public const TRANSIENT = ['engine_not_running', 'next_child_not_ready'];

    /**
     * The problem the dashboard shows. A transient problem counts only when it was first reported at least GRACE_MINUTES ago.
     *
     * @param  array<string,mixed>|null  $boot  the report's boot object
     * @param  \DateTimeInterface|string|null  $since  when the problem was first reported (device_protection_states.engine_problem_since)
     * @return array{code:string,message:string,fix:string}|null
     */
    public static function problem(?bool $engineInstalled, ?bool $engineReachable, ?string $activeProvider, ?array $boot, \DateTimeInterface|string|null $since = null, ?\DateTimeInterface $now = null): ?array
    {
        $problem = self::rawProblem($engineInstalled, $engineReachable, $activeProvider, $boot);
        if ($problem === null || ! in_array($problem['code'], self::TRANSIENT, true)) {
            return $problem;
        }
        if ($since === null || $since === '') {
            return null;
        }
        $first = $since instanceof \DateTimeInterface ? \Carbon\CarbonImmutable::instance($since) : \Carbon\CarbonImmutable::parse($since);
        $now = $now !== null ? \Carbon\CarbonImmutable::instance($now) : \Carbon\CarbonImmutable::now();

        return $first->addMinutes(self::GRACE_MINUTES)->lessThanOrEqualTo($now) ? $problem : null;
    }

    /**
     * When a transient problem started, given the stored start and what the current report says: kept while it lasts, set when it starts,
     * cleared when it is gone (or when the only problem is one that counts at once).
     *
     * @param  array<string,mixed>|null  $boot
     */
    public static function problemSince(?bool $engineInstalled, ?bool $engineReachable, ?string $activeProvider, ?array $boot, ?\DateTimeInterface $stored, \DateTimeInterface $now): ?\DateTimeInterface
    {
        $problem = self::rawProblem($engineInstalled, $engineReachable, $activeProvider, $boot);
        if ($problem === null || ! in_array($problem['code'], self::TRANSIENT, true)) {
            return null;
        }

        return $stored ?? $now;
    }

    /**
     * What the report says, without the grace period.
     *
     * @param  array<string,mixed>|null  $boot
     * @return array{code:string,message:string,fix:string}|null
     */
    public static function rawProblem(?bool $engineInstalled, ?bool $engineReachable, ?string $activeProvider, ?array $boot): ?array
    {
        $native = $activeProvider === ProtectionProviders::VHDX || ($boot !== null && ($boot['provider'] ?? ProtectionProviders::VHDX) === ProtectionProviders::VHDX);
        if (! $native) {
            return null;
        }

        if ($engineInstalled === true && $engineReachable === false) {
            return ['code' => 'engine_not_running', 'message' => self::HEADLINE, 'fix' => self::FIX];
        }
        if ($boot !== null && ($boot['next_child_ready'] ?? null) === false && ($boot['session'] ?? null) === 'frozen') {
            return ['code' => 'next_child_not_ready', 'message' => self::HEADLINE, 'fix' => self::FIX];
        }
        if ($boot !== null && ($boot['child_reused'] ?? null) === true && ($boot['session'] ?? null) === 'frozen') {
            return ['code' => 'child_reused', 'message' => self::REUSED_MESSAGE, 'fix' => self::REUSED_FIX];
        }

        return null;
    }

    public static function unhealthy(?bool $engineInstalled, ?bool $engineReachable, ?string $activeProvider, ?array $boot, \DateTimeInterface|string|null $since = null, ?\DateTimeInterface $now = null): bool
    {
        return self::problem($engineInstalled, $engineReachable, $activeProvider, $boot, $since, $now) !== null;
    }

    /**
     * The agent started a stopped protection engine service (error code `engine_service_start` in the report), or failed to.
     * The report does not say which in a field, so a critical severity or a failure word in its message means "could not start".
     *
     * @param  array<int,mixed>|null  $errors  the report's errors
     * @return array{started:bool,message:string,detail:?string}|null
     */
    public static function serviceStart(?array $errors): ?array
    {
        foreach ((array) $errors as $error) {
            if (! is_array($error) || ($error['code'] ?? null) !== 'engine_service_start') {
                continue;
            }
            $detail = is_string($error['message'] ?? null) && $error['message'] !== '' ? $error['message'] : null;
            // The agent writes "<detail> (<time>, result <code>, attempt <n>)"; the code is the reliable part.
            $result = ($detail !== null && preg_match('/\bresult ([a-z_]+)\b/', $detail, $m) === 1) ? $m[1] : null;
            $message = match ($result) {
                'started' => 'The agent restarted the stopped protection engine.',
                'started_pipe_missing' => 'The agent restarted the stopped protection engine, but the engine is not answering yet.',
                'running_without_pipe' => 'The protection engine service is running but not answering.',
                null => ($error['severity'] ?? null) === 'info'
                    ? 'The agent restarted the stopped protection engine.'
                    : 'The agent found the protection engine stopped and could not start it.',
                default => 'The agent found the protection engine stopped and could not start it.',
            };

            return [
                'started' => in_array($result, ['started', 'started_pipe_missing'], true) || ($result === null && ($error['severity'] ?? null) === 'info'),
                'message' => $message,
                'detail' => $detail,
            ];
        }

        return null;
    }
}
