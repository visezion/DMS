<?php

namespace App\Http\Controllers\Web\Lockdown;

use App\Models\Device;
use App\Services\Lockdown\LockdownFleetView;
use App\Services\Lockdown\LockdownPolicyService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The Lockdown section of one PC: mode, audit progress, what would be blocked, kill switch, remove, refresh.
 */
class LockdownDeviceController extends LockdownController
{
    public function show(Request $request, string $deviceId, LockdownFleetView $view): View
    {
        $user = $this->actor($request);
        $device = Device::query()->findOrFail($deviceId);

        return view('admin.lockdown.device', [
            'device' => $device,
            'summary' => $view->deviceSummary($device),
            'can' => ['killswitch' => $user->hasPermission('app_control.killswitch'), 'enforce' => $user->hasPermission('app_control.enforce')],
        ]);
    }

    public function killSwitch(Request $request, string $deviceId, LockdownPolicyService $service): RedirectResponse
    {
        $user = $this->actor($request);
        $device = Device::query()->findOrFail($deviceId);
        $reason = (string) ($request->validate(['reason' => ['nullable', 'string', 'max:300']])['reason'] ?? '');

        return $this->attempt($request, function () use ($service, $device, $user, $request, $reason): string {
            $service->killSwitch($device, $user, $this->actorType($request), $reason);

            return $device->hostname.' will go back to audit at its next check-in (within about a minute). Nothing is blocked in audit mode.';
        }, 'Kill switch sent.');
    }

    public function remove(Request $request, string $deviceId, LockdownPolicyService $service): RedirectResponse
    {
        $user = $this->actor($request);
        $device = Device::query()->findOrFail($deviceId);
        $request->validate(['confirm' => ['required', 'in:REMOVE'], 'reason' => ['nullable', 'string', 'max:300']], ['confirm.in' => 'Type REMOVE to confirm.', 'confirm.required' => 'Type REMOVE to confirm.']);

        return $this->attempt($request, function () use ($service, $device, $user, $request): string {
            $result = $service->unassignFromDevice($device, $user);
            $service->removeFromDevice($device, $user, $this->actorType($request), (string) $request->input('reason', ''));

            // Names in quotes: the Turkish dictionary holds these sentences with "#" for each name.
            $message = 'Removal sent to "'.$device->hostname.'".';
            if ($result['unassigned'] !== []) {
                $message .= ' The policy "'.implode(', ', $result['unassigned']).'" is no longer assigned to this PC.';
            }
            if ($result['groups'] !== []) {
                $message .= ' It still reaches this PC through the group "'.implode(', ', $result['groups']).'", so DMS will deploy it again: take the PC out of that group, or remove the assignment of that group on the Policies page.';
            }

            return $message;
        }, 'Removal sent.');
    }

    public function report(Request $request, string $deviceId, LockdownPolicyService $service): RedirectResponse
    {
        $user = $this->actor($request);
        $device = Device::query()->findOrFail($deviceId);
        $service->requestReport($device, $user);

        return back()->with('status', 'Asked '.$device->hostname.' for a fresh report. It appears here after the next check-in.');
    }
}
