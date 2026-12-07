<?php

namespace App\Services\Protection;

use App\Models\ApprovalRequest;

/**
 * Protection approvals (engine uninstall batches, emergency recovery codes) are decided through
 * POST /api/v1/protection/approvals/{id}/approve|reject, which checks the permission the action needs,
 * and releases the commands (the requester may approve; the API and pages ask the approver for their own password).
 * The generic approval endpoints would only flip the status, so they refuse these requests.
 */
final class ProtectionApprovalGuard
{
    public const REQUEST_TYPES = ['protection_batch', 'protection_recovery'];

    /**
     * Approval types that have their own decision flow (their own permission, password confirmation, content binding and
     * release of the work). The generic endpoints would only flip the status row, so they refuse these types: the value is
     * where the request is decided instead. Types not listed here are genuinely generic and keep working.
     */
    public const OWN_FLOWS = [
        'laps_reveal' => 'the Directory pages',
        'local_admin_grant' => 'the Directory pages',
        'automation_run' => 'the Automation pages',
        'policy_privileged_exec' => 'the policy page (permission policies.privileged_execute, confirmed with your password)',
        'job_privileged_exec' => 'the job page (permission policies.privileged_execute, confirmed with your password)',
        'identity_role_rule' => 'the Windows sign-in roles page (confirmed with your password)',
        'change_request' => 'the change ticket in the Helpdesk',
        'remediation_plan' => 'the remediation plan (POST /api/v1/admin/remediation/plans/{id}/approve)',
        'autonomous_decision' => 'the autonomous response decision (its own approve endpoint)',
    ];

    public static function refuseGenericDecision(ApprovalRequest $approval): void
    {
        if (isset(self::OWN_FLOWS[$approval->request_type])) {
            abort(409, 'This approval must be decided from '.self::OWN_FLOWS[$approval->request_type].', not through the generic approvals endpoint.');
        }
        if (in_array($approval->request_type, self::REQUEST_TYPES, true)) {
            abort(409, 'Protection approvals must be decided through /api/v1/protection/approvals/'.$approval->id.'/approve or /reject.');
        }
    }
}
