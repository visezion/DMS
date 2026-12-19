<?php

namespace App\Http\Controllers\Web\Patch;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Patch\PatchApproval;
use App\Models\Patch\PatchDeviceUpdate;
use App\Models\Patch\PatchRing;
use App\Models\Patch\PatchRun;
use App\Models\Patch\PatchRunDevice;
use App\Models\Patch\PatchUpdate;
use App\Models\User;
use App\Services\Lockdown\LockdownActor;
use App\Services\Patch\PatchCompliance;
use App\Services\Patch\PatchException;
use App\Services\Patch\PatchJobs;
use App\Services\Patch\PatchRecommendations;
use App\Services\Patch\PatchRingService;
use App\Services\Patch\PatchApprovalService;
use App\Services\Patch\PatchRules;
use App\Services\Patch\PatchRunEngine;
use App\Services\Patch\PatchRunService;
use App\Services\Security\ActionConfirmation;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The Updates pages: compliance overview, update list with approve/decline, rings, patch runs and the device card. */
class PatchController extends Controller
{
    public function index(PatchCompliance $compliance, PatchRecommendations $recommendations, Request $request): View
    {
        return view('admin.patch.index', [
            'overview' => $compliance->overview(),
            'critical' => $compliance->devicesMissingCritical(),
            'suggestions' => $recommendations->suggestions(),
            'activeRuns' => PatchRun::query()->whereIn('status', ['awaiting_approval', 'scheduled', 'running', 'needs_attention'])->latest()->limit(5)->get(),
            'can' => $this->can($request),
        ]);
    }

    public function updates(Request $request, PatchRingService $rings, PatchApprovalService $approvals): View
    {
        $filter = (string) $request->query('filter', 'pending');
        $query = PatchUpdate::query()
            ->whereIn('id', PatchDeviceUpdate::query()->where('state', 'missing')->select('patch_update_id'))
            ->orderByRaw("case severity when 'critical' then 0 when 'important' then 1 when 'moderate' then 2 when 'low' then 3 else 4 end")
            ->orderByDesc('release_date');
        if (in_array($filter, ['pending', 'approved', 'declined'], true)) {
            $query->where('status', $filter);
        }
        $updates = $query->limit(300)->get();
        $missing = PatchDeviceUpdate::query()->where('state', 'missing')->selectRaw('patch_update_id, count(*) as devices')->groupBy('patch_update_id')->pluck('devices', 'patch_update_id');
        $ringApprovals = PatchApproval::query()->whereIn('patch_update_id', $updates->pluck('id'))->whereNotNull('ring_id')->get()->groupBy('patch_update_id');

        return view('admin.patch.updates', [
            'updates' => $updates, 'missing' => $missing, 'filter' => $filter,
            'rings' => $rings->rings(), 'ringApprovals' => $ringApprovals, 'can' => $this->can($request),
        ]);
    }

    public function decide(Request $request, string $updateId, PatchApprovalService $approvals): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approved,declined'],
            'ring_id' => ['nullable', 'uuid'],
            'reason' => ['nullable', 'string', 'max:300'],
        ]);
        $update = PatchUpdate::query()->findOrFail($updateId);
        $ring = ! empty($data['ring_id']) ? PatchRing::query()->findOrFail($data['ring_id']) : null;

        return $this->attempt(function () use ($approvals, $update, $data, $ring, $request): string {
            $approvals->decide($update, $data['decision'], $ring, $this->user($request), $this->actorType($request), $data['reason'] ?? null);

            return ($data['decision'] === 'approved' ? 'Approved ' : 'Declined ').($update->kb ?? 'the update').($ring ? ' for ring '.$ring->name : ' for every ring').'.';
        });
    }

    public function rings(Request $request, PatchRingService $service): View
    {
        return view('admin.patch.rings', [
            'rings' => $service->rings(),
            'groups' => DeviceGroup::query()->orderBy('name')->get(['id', 'name']),
            'ringDevices' => $service->rings()->mapWithKeys(fn ($r) => [$r->id => count($service->deviceIds($r))]),
            'can' => $this->can($request),
        ]);
    }

    public function saveRing(Request $request, PatchRingService $service, ?string $ringId = null): RedirectResponse
    {
        $input = $request->all();
        $input['auto_approve'] = [
            'enabled' => $request->boolean('auto_enabled'),
            'classifications' => (array) $request->input('auto_classifications', []),
            'severities' => (array) $request->input('auto_severities', []),
            'soak_days' => (int) $request->input('auto_soak_days', 0),
        ];
        foreach (['pause_updates', 'no_auto_reboot_with_logged_on_users', 'exclude_drivers', 'requires_approval'] as $flag) {
            $input[$flag] = $request->boolean($flag);
        }

        return $this->attempt(function () use ($service, $input, $request, $ringId): string {
            $ring = $service->save($input, $this->user($request), $this->actorType($request), $ringId);

            return 'Saved ring "'.$ring->name.'".';
        });
    }

    public function deleteRing(Request $request, string $ringId, PatchRingService $service): RedirectResponse
    {
        $ring = PatchRing::query()->findOrFail($ringId);

        return $this->attempt(function () use ($service, $ring, $request): string {
            $service->delete($ring, $this->user($request), $this->actorType($request));

            return 'Deleted ring '.$ring->name.'.';
        });
    }

    public function runs(Request $request, PatchRingService $rings): View
    {
        return view('admin.patch.runs', [
            'runs' => PatchRun::query()->latest()->limit(50)->get(),
            'rings' => $rings->rings(),
            'groups' => DeviceGroup::query()->orderBy('name')->get(['id', 'name']),
            'can' => $this->can($request),
            'userId' => $request->user()?->id,
        ]);
    }

    public function createRun(Request $request, PatchRunService $service): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'target' => ['required', 'string', 'max:80'],
            'window_start' => ['nullable', 'date'],
            'window_minutes' => ['nullable', 'integer', 'min:30', 'max:1440'],
            'on_failure' => ['nullable', 'in:keep_maintenance,refreeze_anyway'],
            'max_reboot_cycles' => ['nullable', 'integer', 'min:0', 'max:3'],
            'confirm_password' => ['nullable', 'string', 'max:255'],
        ]);
        [$kind, $id] = array_pad(explode(':', $data['target'], 2), 2, null);
        $input = $data + ['allow_reboot' => $request->boolean('allow_reboot', true)];
        if ($kind === 'ring') {
            $input['ring_id'] = $id;
        } elseif ($kind === 'group') {
            $input['device_group_id'] = $id;
        } else {
            return back()->with('patch_error', ['message' => 'Pick a ring or a group.', 'code' => 'no_target']);
        }

        try {
            $user = $this->user($request);
            // A password that was typed is always checked (the form asks for it on every run); a wrong one creates nothing.
            $confirmed = false;
            if ((string) $request->input('confirm_password', '') !== '') {
                app(ActionConfirmation::class)->require($user, $request->input('confirm_password'), 'patch.run.create', 'patch_run', 'new');
                $confirmed = true;
            }
            $run = $service->create($input, $user, $this->actorType($request), function () use ($request, $user, $confirmed): void {
                // Required when the run thaws protected PCs (and not yet checked above).
                if (! $confirmed) {
                    app(ActionConfirmation::class)->require($user, $request->input('confirm_password'), 'patch.run.create', 'patch_run', 'new');
                }
            });
        } catch (PatchException $e) {
            // withInput(): the form keeps what was typed (a ring form with a wrong number used to come back empty).
            return back()->withInput(request()->except(['confirm_password', 'admin_password', 'password', '_token']))->with('patch_error', ['message' => $e->getMessage(), 'code' => $e->errorCode]);
        }

        return redirect()->route('admin.patch.runs.show', ['runId' => $run->id])->with('status', $run->status === 'awaiting_approval'
            ? 'Scheduled and approved. It starts when the window opens.'
            : 'Scheduled. It starts when the window opens.');
    }

    public function showRun(Request $request, string $runId): View
    {
        $run = PatchRun::query()->findOrFail($runId);
        $devices = PatchRunDevice::query()->where('run_id', $run->id)->get();
        $hostnames = Device::query()->whereIn('id', $devices->pluck('device_id'))->pluck('hostname', 'id');

        return view('admin.patch.run', [
            'run' => $run, 'devices' => $devices, 'hostnames' => $hostnames,
            'ring' => $run->ring_id ? PatchRing::query()->find($run->ring_id) : null,
            'can' => $this->can($request), 'userId' => $request->user()?->id,
        ]);
    }

    public function approveRun(Request $request, string $runId, PatchRunService $service): RedirectResponse
    {
        $run = PatchRun::query()->findOrFail($runId);

        return $this->attempt(fn () => $this->doApprove($service, $run, $request));
    }

    private function doApprove(PatchRunService $service, PatchRun $run, Request $request): string
    {
        $request->validate(ActionConfirmation::rule());
        app(ActionConfirmation::class)->require($this->user($request), $request->input('confirm_password'), 'patch.run.approve', 'patch_run', (string) $run->id);
        $service->approve($run, $this->user($request), $this->actorType($request));

        return 'Approved. The run starts when its window opens.';
    }

    public function rejectRun(Request $request, string $runId, PatchRunService $service): RedirectResponse
    {
        $run = PatchRun::query()->findOrFail($runId);

        return $this->attempt(function () use ($service, $run, $request): string {
            $service->reject($run, $this->user($request), $this->actorType($request));

            return 'Rejected. Nothing was changed.';
        });
    }

    public function cancelRun(Request $request, string $runId, PatchRunService $service): RedirectResponse
    {
        $run = PatchRun::query()->findOrFail($runId);

        return $this->attempt(function () use ($service, $run, $request): string {
            $service->cancel($run, $this->user($request), $this->actorType($request));

            return 'Canceled. PCs that already started are taken to a safe end first.';
        });
    }

    public function recheck(Request $request, string $runId, string $rdId, PatchRunEngine $engine): RedirectResponse
    {
        $rd = PatchRunDevice::query()->where('run_id', $runId)->findOrFail($rdId);
        PatchRules::assertHuman($this->actorType($request), 'check a device again');

        return $this->attempt(function () use ($engine, $rd, $request): string {
            $engine->recheck($rd, (int) $this->user($request)->id);

            return 'Checking the device again.';
        });
    }

    public function refreezeAnyway(Request $request, string $runId, string $rdId, PatchRunEngine $engine): RedirectResponse
    {
        $rd = PatchRunDevice::query()->where('run_id', $runId)->findOrFail($rdId);
        abort_unless($this->user($request)->hasPermission('protection.operate'), 403, 'Forbidden');

        return $this->attempt(function () use ($engine, $rd, $request): string {
            PatchRules::assertHuman($this->actorType($request), 'freeze a device with problems');
            $engine->refreezeAnyway($rd, (int) $this->user($request)->id);

            return 'Freezing the device in its current state. The problems stay on record.';
        });
    }

    public function device(Request $request, string $deviceId, PatchCompliance $compliance): View
    {
        $device = Device::query()->findOrFail($deviceId);

        return view('admin.patch.device', [
            'device' => $device, 'card' => $compliance->device($device),
            'runs' => PatchRunDevice::query()->where('device_id', $device->id)->latest()->limit(5)->get(),
            'can' => $this->can($request),
        ]);
    }

    public function scanDevice(Request $request, string $deviceId, PatchJobs $jobs): RedirectResponse
    {
        $device = Device::query()->findOrFail($deviceId);
        $jobs->queue($device, PatchRules::JOB_SCAN, ['history' => 20, 'source' => 'operator'], $this->user($request)->id, 60, 60);

        return back()->with('status', 'Scan requested. The result appears when the PC checks in.');
    }

    // ------------------------------------------------------------------------------------------------

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403, 'Forbidden');

        return $user;
    }

    private function actorType(Request $request): string
    {
        return LockdownActor::fromRequest($request);
    }

    /** @return array<string,bool> */
    private function can(Request $request): array
    {
        $user = $request->user();

        return [
            'approve' => $user instanceof User && $user->hasPermission('patch.approve'),
            'run' => $user instanceof User && $user->hasPermission('patch.run'),
            'protection' => $user instanceof User && $user->hasPermission('protection.operate'),
        ];
    }

    private function attempt(Closure $action): RedirectResponse
    {
        try {
            $message = $action();
        } catch (PatchException $e) {
            // withInput(): the form keeps what was typed (a ring form with a wrong number used to come back empty).
            return back()->withInput(request()->except(['confirm_password', 'admin_password', 'password', '_token']))->with('patch_error', ['message' => $e->getMessage(), 'code' => $e->errorCode]);
        }

        return back()->with('status', is_string($message) ? $message : 'Done.');
    }
}
