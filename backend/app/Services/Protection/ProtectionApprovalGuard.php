<?php

namespace App\Services\Protection;

use App\Models\ApprovalRequest;

/**
 * Protection approvals (engine uninstall batches, emergency recovery codes) are decided through
 * POST /api/v1/protection/approvals/{id}/approve|reject, which checks the permission the action needs,
 * the optional "requester cannot approve their own request" rule, and releases the commands.
 * The generic approval endpoints would only flip the status, so they refuse these requests.
 */
final class ProtectionApprovalGuard
{
    public const REQUEST_TYPES = ['protection_batch', 'protection_recovery'];

    public static function refuseGenericDecision(ApprovalRequest $approval): void
    {
        if (in_array($approval->request_type, self::REQUEST_TYPES, true)) {
            abort(409, 'Protection approvals must be decided through /api/v1/protection/approvals/'.$approval->id.'/approve or /reject.');
        }
    }
}
