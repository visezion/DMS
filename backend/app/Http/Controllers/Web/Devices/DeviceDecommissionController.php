<?php

namespace App\Http\Controllers\Web\Devices;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceDecommission;
use App\Models\Identity\LapsAccount;
use App\Services\Devices\DeviceDecommissionService;
use App\Services\Security\ActionConfirmation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

/**
 * "Remove from DMS and the domain" (devices.decommission): a review of what the run will do on this PC, the start (reason, the PC's
 * name typed out, the admin's own password), and the progress page with retry, skip and cancel.
 */
class DeviceDecommissionController extends Controller
{
    public function __construct(private readonly DeviceDecommissionService $service)
    {
    }

    public function review(Request $request, string $deviceId): View|RedirectResponse
    {
        $device = Device::query()->findOrFail($deviceId);
        if (($active = $this->service->activeFor($device->id)) !== null) {
            return redirect()->route('admin.devices.decommission.show', [$device->id, $active->id]);
        }

        return view('admin.devices.decommission-review', ['device' => $device, 'plan' => $this->service->plan($device, $request->user())]);
    }

    public function start(Request $request, string $deviceId, ActionConfirmation $confirmation): RedirectResponse
    {
        $device = Device::query()->findOrFail($deviceId);
        $data = $request->validate(ActionConfirmation::rule() + [
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'confirm_hostname' => ['required', 'string', 'max:255'],
        ]);
        if (strcasecmp(trim((string) $data['confirm_hostname']), (string) $device->hostname) !== 0) {
            return back()->withInput($request->except('confirm_password'))->withErrors(['confirm_hostname' => 'Type the name of this PC exactly as shown to confirm.']);
        }
        $confirmation->require($request->user(), $data[ActionConfirmation::FIELD], 'device.decommission', 'device', $device->id);

        try {
            $run = $this->service->start($device, $request->user(), trim((string) $data['reason']));
        } catch (RuntimeException $e) {
            return back()->withInput($request->except('confirm_password'))->withErrors(['decommission' => $e->getMessage()]);
        }

        return redirect()->route('admin.devices.decommission.show', [$device->id, $run->id])->with('status', 'Removal started. Each step waits until the PC confirms it.');
    }

    public function show(string $deviceId, string $runId): View
    {
        $device = Device::query()->findOrFail($deviceId);
        $run = DeviceDecommission::query()->where('device_id', $device->id)->findOrFail($runId);
        if ($run->status === 'running') {
            $this->service->advance($run);
            $run->refresh();
        }

        return view('admin.devices.decommission-show', [
            'device' => $device->fresh(),
            'run' => $run,
            'laps' => LapsAccount::query()->find((string) $run->laps_account_id),
        ]);
    }

    public function act(Request $request, string $deviceId, string $runId, string $action): RedirectResponse
    {
        $device = Device::query()->findOrFail($deviceId);
        $run = DeviceDecommission::query()->where('device_id', $device->id)->findOrFail($runId);
        try {
            match ($action) {
                'retry' => $this->service->retryStep($run, $request->user()),
                'skip' => $this->service->skipStep($run, $request->user()),
                'cancel' => $this->service->cancel($run, $request->user()),
            };
        } catch (RuntimeException $e) {
            return back()->withErrors(['decommission' => $e->getMessage()]);
        }

        return back()->with('status', match ($action) {
            'retry' => 'The step is sent again.',
            'skip' => 'The step was skipped; the run goes on with the next step.',
            'cancel' => 'The run was cancelled. What the PC already removed stays removed.',
        });
    }
}
