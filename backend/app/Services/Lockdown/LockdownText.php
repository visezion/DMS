<?php

namespace App\Services\Lockdown;

/**
 * Plain words for the Lockdown pages (modes, agent refusals, the honest boundary).
 */
final class LockdownText
{
    public const UNSIGNED_NOTE = 'Unsigned policies: a local administrator can remove them; DMS detects this and re-applies the policy.';
    public const ADMIN_NOTE = 'Students should not be local administrators. Application control stops standard users and malware without administrator rights; it does not stop an administrator.';
    public const TOOLS_NOTE = 'DMS itself needs PowerShell, cmd, reg and similar tools, so they cannot be blocked. Standard-user accounts keep students away from them.';

    public const MODE_LABELS = ['none' => 'Not set up', 'audit' => 'Learning (audit)', 'enforce' => 'Enforcing'];
    public const MODE_TONES = ['none' => 'slate', 'audit' => 'sky', 'enforce' => 'emerald'];
    public const MODE_HINTS = [
        'none' => 'No DMS application control on this PC',
        'audit' => 'Nothing is blocked; DMS is learning what runs',
        'enforce' => 'Unapproved programs are blocked',
    ];

    private const REFUSALS = [
        'approval_missing' => 'Enforce was asked for without an approval.',
        'approval_not_human' => 'The approval was not made by a person.',
        'approval_in_future' => 'The approval has a date in the future.',
        'approval_stale' => 'The approval is older than 30 days.',
        'kill_switch_active' => 'The kill switch was used. A newer approval is needed before enforcing again.',
        'base_not_audited' => 'This policy version has not been audited on this PC yet.',
        'audit_period_not_met' => 'Audit has not run long enough on this PC yet.',
        'audit_events_unavailable' => 'The PC could not read its Code Integrity log, so there is no evidence.',
        'dms_component_would_block' => 'DMS itself would have been blocked. Fix this before enforcing.',
    ];

    public static function refusal(?string $code): ?string
    {
        return $code === null || $code === '' ? null : (self::REFUSALS[$code] ?? 'The PC refused to enforce ('.$code.').');
    }

    public static function mode(?string $mode): string
    {
        return self::MODE_LABELS[$mode ?? 'none'] ?? 'Unknown';
    }
}
