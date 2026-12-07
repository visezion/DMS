<?php

namespace App\Http\Controllers\Web\Policies;

use App\Http\Controllers\Controller;
use App\Models\PolicyVersion;
use App\Services\Policies\PrivilegedExecutionService;
use App\Services\Security\ActionConfirmation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Request, approve, reject and cancel for policy versions that run commands as SYSTEM. The routes carry the permission middleware;
 * the service checks the permission again and asks the admin's own password (no second person), so a crafted request cannot skip either.
 * Refusals are PrivilegedExecutionException: they go back to the page with the message.
 */
class PrivilegedExecutionController extends Controller
{
    public function request(Request $request, string $policyId, string $versionId, PrivilegedExecutionService $privileged): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']] + ActionConfirmation::rule());
        $privileged->confirmAndApprove($this->version($policyId, $versionId), $request->user(), $data['reason'], $data['confirm_password']);

        return back()->with('status', 'Confirmed. This exact content can now be assigned and sent to devices for '.$privileged->ttlDays().' days (until its first dispatch); any edit needs a new confirmation.');
    }

    public function approve(Request $request, string $policyId, string $versionId, PrivilegedExecutionService $privileged): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']] + ActionConfirmation::rule());
        $privileged->approve($this->version($policyId, $versionId), $request->user(), $data['reason'], $data['confirm_password']);

        return back()->with('status', 'Approved. This exact content can now be assigned and sent to devices for '.$privileged->ttlDays().' days (until its first dispatch); any edit needs a new approval.');
    }

    public function reject(Request $request, string $policyId, string $versionId, PrivilegedExecutionService $privileged): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $privileged->reject($this->version($policyId, $versionId), $request->user(), $data['reason']);

        return back()->with('status', 'Rejected. The version will not be sent to devices.');
    }

    public function cancel(Request $request, string $policyId, string $versionId, PrivilegedExecutionService $privileged): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $result = $privileged->cancelQueued($this->version($policyId, $versionId), $request->user(), $data['reason']);

        return back()->with('status', "Cancelled {$result['jobs']} queued apply job(s) ({$result['runs']} undelivered device run(s)).".($result['revoked'] ? ' The approval was revoked.' : ''));
    }

    private function version(string $policyId, string $versionId): PolicyVersion
    {
        return PolicyVersion::query()->where('id', $versionId)->where('policy_id', $policyId)->firstOrFail();
    }
}
