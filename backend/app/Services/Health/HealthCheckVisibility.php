<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Models\Health\HealthCheckRun;
use App\Models\User;

/** Which health check results a user may see. Server checks belong to the server operator: in a multi-tenant install an organization's users see only the PC checks. */
final class HealthCheckVisibility
{
    public static function seesServerChecks(?User $user): bool
    {
        return (bool) config('dms.standalone_mode', true) || empty($user?->tenant_id);
    }

    /**
     * The results a user may see.
     *
     * @param  array<int,array<string,mixed>>  $results
     * @return array<int,array<string,mixed>>
     */
    public static function visibleResults(array $results, ?User $user): array
    {
        return self::seesServerChecks($user) ? $results : array_values(array_filter($results, fn ($r) => ($r['scope'] ?? '') !== 'server'));
    }

    /** The status of a run as the user sees it: only the results that user may see add up. */
    public static function visibleStatus(HealthCheckRun $run, ?User $user): string
    {
        if ($run->status === HealthCheckRun::RUNNING) {
            return HealthCheckRun::RUNNING;
        }

        return self::seesServerChecks($user) ? (string) $run->status : HealthCheckRunner::overall(self::visibleResults((array) $run->results, $user));
    }
}
