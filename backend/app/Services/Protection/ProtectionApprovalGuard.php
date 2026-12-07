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

    public static function refuseGenericDecision(ApprovalRequest $approval): void
    {
        // Identity approvals (local-admin password reveal, temporary admin rights) are decided on the Directory pages.
        if (in_array($approval->request_type, ['laps_reveal', 'local_admin_grant'], true)) {
            abort(409, 'Identity approvals must be decided from the Directory pages.');
        }
        // Workflow approvals are decided on the Automation pages (automation.run, a different person than the starter, audited).
        if ($approval->request_type === 'automation_run') {
            abort(409, 'Workflow approvals must be decided from the Automation pages.');
        }
        // Privileged policy approvals (rules that run commands as SYSTEM) bind to a content hash and need a second, permitted person.
        if ($approval->request_type === 'policy_privileged_exec') {
            abort(409, 'Privileged policy approvals must be decided from the policy page (permission policies.privileged_execute).');
        }
        if (in_array($approval->request_type, self::REQUEST_TYPES, true)) {
            abort(409, 'Protection approvals must be decided through /api/v1/protection/approvals/'.$approval->id.'/approve or /reject.');
        }
    }
}
