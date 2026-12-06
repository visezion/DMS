<?php

namespace App\Http\Controllers\Web\GroupPolicy;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\GroupPolicy\GpoChange;
use App\Models\GroupPolicy\GpoDeviceReport;
use App\Models\User;
use App\Services\GroupPolicy\GpoDirectoryReader;
use App\Services\GroupPolicy\GpoJobs;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/** What happened: the change history, and the Group Policy reports PCs send (with Refresh now / Collect report). */
class GpoActivityController extends Controller
{
    use HandlesGpoErrors;

    public function __construct(private readonly GpoJobs $jobs)
    {
    }

    public function history(Request $request): View
    {
        $changes = GpoChange::query()->latest()->paginate(50);
        $actors = User::query()->whereIn('id', $changes->pluck('actor_user_id')->filter()->unique()->all())->pluck('name', 'id');

        return view('admin.group-policy.history', ['changes' => $changes, 'actors' => $actors] + $this->common($request));
    }

    public function device(Request $request, string $deviceId): View
    {
        $device = Device::query()->findOrFail($deviceId);
        $container = null;
        try {
            $container = app(GpoDirectoryReader::class)->computerContainers()[strtoupper((string) $device->hostname)] ?? null;
        } catch (Throwable) {
        }

        return view('admin.group-policy.device', [
            'device' => $device,
            'report' => GpoDeviceReport::query()->where('device_id', $device->id)->first(),
            'container' => $container,
            'refusal' => $this->jobs->refusal($device),
            'pending' => DmsJob::query()->where('target_id', $device->id)->whereIn('job_type', [GpoJobs::JOB_REFRESH, GpoJobs::JOB_REPORT])->whereIn('status', ['queued', 'running'])->latest()->first(),
        ] + $this->common($request));
    }

    public function refresh(Request $request, string $deviceId): RedirectResponse
    {
        $device = Device::query()->findOrFail($deviceId);

        return $this->attempt(function () use ($device, $request) {
            $this->jobs->queueRefresh($device, $request->user()?->id);

            return back()->with('status', 'Refresh sent to '.$device->hostname.'. The computer part applies now; the user part at the next sign-in. A new report follows.');
        });
    }

    public function report(Request $request, string $deviceId): RedirectResponse
    {
        $device = Device::query()->findOrFail($deviceId);

        return $this->attempt(function () use ($device, $request) {
            $this->jobs->queueReport($device, $request->user()?->id);

            return back()->with('status', 'Report requested from '.$device->hostname.'. It appears here within a few minutes.');
        });
    }

    public function containerJobs(Request $request): RedirectResponse
    {
        $data = $request->validate(['dn' => ['required', 'string', 'max:1000'], 'type' => ['required', 'in:refresh,report']]);

        return $this->attempt(function () use ($data, $request) {
            $result = $this->jobs->queueForContainer($data['dn'], $data['type'] === 'refresh' ? GpoJobs::JOB_REFRESH : GpoJobs::JOB_REPORT, $request->user()?->id);
            $message = $result['queued'].' computer(s) asked to '.($data['type'] === 'refresh' ? 'refresh Group Policy' : 'report Group Policy').'.';
            if ($result['skipped'] !== []) {
                $message .= ' Skipped '.count($result['skipped']).': '.implode(' ', array_slice($result['skipped'], 0, 3));
            }

            return back()->with('status', $message);
        });
    }
}
