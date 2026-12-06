<?php

namespace App\Services\Lockdown;

/**
 * One entry point for the two lockdown rule types, used by the policy forms, the policy API, the job endpoints and the
 * AI guardrails.
 */
final class LockdownRules
{
    public const RULE_TYPES = [AppControlRuleValidator::RULE_TYPE, DeviceControlRuleValidator::RULE_TYPE];

    /** Job types only the Lockdown pages create (signed, audited, permission and approval aware). */
    public const JOB_TYPES = ['app_control_revert_to_audit', 'app_control_remove', 'app_control_report'];

    public static function isLockdownRule(?string $type): bool
    {
        return in_array(strtolower(trim((string) $type)), self::RULE_TYPES, true);
    }

    public static function isLockdownJobType(?string $jobType): bool
    {
        $type = strtolower(trim((string) $jobType));

        return in_array($type, self::JOB_TYPES, true) || str_starts_with($type, 'app_control_');
    }

    public static function firstError(string $type, mixed $config): ?string
    {
        return match (strtolower($type)) {
            AppControlRuleValidator::RULE_TYPE => app(AppControlRuleValidator::class)->firstError($config),
            DeviceControlRuleValidator::RULE_TYPE => app(DeviceControlRuleValidator::class)->firstError($config),
            default => null,
        };
    }

    /**
     * Checks every lockdown rule of an apply_policy payload (jobs, policy forms). Null when the payload is fine or has none.
     */
    public static function firstErrorInPayload(mixed $payload): ?string
    {
        if (! is_array($payload)) {
            return null;
        }
        foreach ((array) ($payload['rules'] ?? []) as $rule) {
            if (is_array($rule) && self::isLockdownRule($rule['type'] ?? null)) {
                $error = self::firstError((string) $rule['type'], $rule['config'] ?? []);
                if ($error !== null) {
                    return $rule['type'].': '.$error;
                }
            }
        }

        return null;
    }
}
