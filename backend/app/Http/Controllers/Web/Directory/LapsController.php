<?php

namespace App\Http\Controllers\Web\Directory;

use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\Identity\LapsAccount;
use App\Services\Identity\DirectoryException;
use App\Services\Identity\IdentitySettings;
use App\Services\Identity\LapsService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Local administrator passwords. The password is shown once, on a page that is never cached, after re-authentication; it is
 * never put in the session, a flash message, a redirect or the audit log.
 */
class LapsController extends DirectoryController
{
    public function __construct(private readonly LapsService $laps, private readonly IdentitySettings $settings)
    {
    }

    public function index(Request $request): View
    {
        $accounts = LapsAccount::query()->orderBy('device_id')->paginate(50);
        $devices = Device::query()->whereIn('id', $accounts->pluck('device_id'))->get(['id', 'hostname'])->keyBy('id');
        $pending = ApprovalRequest::query()->where('request_type', LapsService::APPROVAL_TYPE)->where('status', 'pending')->latest('created_at')->limit(50)->get();

        return view('admin.directory.laps', [
            'accounts' => $accounts, 'devices' => $devices, 'pending' => $pending,
            'allDevices' => Device::query()->orderBy('hostname')->limit(1000)->get(['id', 'hostname']),
            'canManage' => $request->user()->hasPermission('directory.manage'),
            'canApprove' => $request->user()->hasPermission('directory.access.approve'),
        ]);
    }

    public function show(Request $request, string $id): View
    {
        $account = LapsAccount::query()->findOrFail($id);
        $user = $request->user();

        return view('admin.directory.laps-show', [
            'account' => $account, 'device' => Device::query()->find($account->device_id),
            'canReveal' => $user->hasPermission('directory.laps.reveal'), 'canManage' => $user->hasPermission('directory.manage'),
            'approvalRequired' => $this->settings->bool('identity.laps.reveal_requires_approval'),
            'approval' => $this->laps->approvalFor($account, $user),
            'pendingRequest' => ApprovalRequest::query()->where('request_type', LapsService::APPROVAL_TYPE)->where('request_ref_id', $account->id)->where('requested_by', $user->id)->where('status', 'pending')->first(),
            'revealed' => null,
        ]);
    }

    public function enroll(Request $request): RedirectResponse
    {
        $data = $request->validate(['device_id' => ['required', 'uuid'], 'account_name' => ['required', 'string', 'max:64'], 'interval_hours' => ['nullable', 'integer', 'min:1', 'max:8760']]);
        $device = Device::query()->findOrFail($data['device_id']);

        return $this->attempt(fn () => $this->laps->enroll($device, $data['account_name'], $request->user()->id, isset($data['interval_hours']) ? (int) $data['interval_hours'] : null), 'The computer will set a new password for this account the next time it checks in.');
    }

    public function rotate(Request $request, string $id): RedirectResponse
    {
        $account = LapsAccount::query()->findOrFail($id);
        $this->laps->queueRotate($account, $request->user()->id, 'rotate now');

        return back()->with('status', 'A new password will be set the next time the computer checks in.');
    }

    public function requestReveal(Request $request, string $id): RedirectResponse
    {
        $account = LapsAccount::query()->findOrFail($id);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->attempt(fn () => $this->laps->requestReveal($account, $request->user(), $data['reason']), 'Request sent. A second person with approval rights has to approve it.');
    }

    public function decide(Request $request, string $approvalId): RedirectResponse
    {
        $approval = ApprovalRequest::query()->where('request_type', LapsService::APPROVAL_TYPE)->findOrFail($approvalId);
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:500']]);

        return $this->attempt(fn () => $this->laps->decide($approval, $request->user(), $data['decision'] === 'approve', $data['note'] ?? null), $data['decision'] === 'approve' ? 'Approved. The requester has 30 minutes to reveal it.' : 'Rejected.');
    }

    public function reveal(Request $request, string $id): Response|RedirectResponse
    {
        $account = LapsAccount::query()->findOrFail($id);
        $data = $request->validate(['current_password' => ['required', 'string'], 'reason' => ['required', 'string', 'max:1000']]);
        try {
            $plain = $this->laps->reveal($account, $request->user(), $data['current_password'], $data['reason']);
        } catch (DirectoryException $e) {
            return back()->withErrors(['directory' => $e->getMessage()])->withInput(['reason' => $data['reason']]);
        }
        $account->refresh();

        return response()->view('admin.directory.laps-show', [
            'account' => $account, 'device' => Device::query()->find($account->device_id),
            'canReveal' => true, 'canManage' => $request->user()->hasPermission('directory.manage'),
            'approvalRequired' => $this->settings->bool('identity.laps.reveal_requires_approval'), 'approval' => null, 'pendingRequest' => null,
            'revealed' => $plain,
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, private')->header('Pragma', 'no-cache');
    }
}
