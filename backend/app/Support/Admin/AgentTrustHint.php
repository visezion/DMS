<?php

namespace App\Support\Admin;

/**
 * Plain-language explanation for a job that failed because the PC cannot verify this server's command signature
 * (E_SIG_UNKNOWN_KID) and for an agent whose keyset trust status is not_provisioned or rejected.
 * It only explains; the failure semantics of the run are unchanged.
 */
final class AgentTrustHint
{
    public const TEXT = "This PC does not trust this server's command keys. Reinstall the agent with an installer downloaded from this server after the trust root exists.";

    /** Keyset trust statuses that mean the agent has no usable command keys. */
    public const BAD_TRUST_STATUSES = ['not_provisioned', 'rejected'];

    /** The hint for a run's last error, or null when it is unrelated. */
    public static function forError(?string $lastError): ?string
    {
        return trim((string) $lastError) === 'E_SIG_UNKNOWN_KID' ? self::TEXT : null;
    }

    public static function forTrustStatus(?string $status): ?string
    {
        return in_array((string) $status, self::BAD_TRUST_STATUSES, true) ? self::TEXT : null;
    }
}
