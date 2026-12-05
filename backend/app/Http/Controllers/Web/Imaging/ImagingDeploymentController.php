<?php

namespace App\Http\Controllers\Web\Imaging;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Imaging\GoldenImage;
use App\Models\Imaging\GoldenImageVersion;
use App\Models\Imaging\ImageDeployment;
use App\Services\Imaging\ImageCaptureService;
use App\Services\Imaging\ImageDeploymentService;
use App\Services\Imaging\ImagingException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Re-imaging PCs and capturing reference PCs: choose the PCs, review every PC's checks, confirm with the word REIMAGE and a reason;
 * follow and cancel deployments.
 */
class ImagingDeploymentController extends Controller
{
    public function index(Request $request): View
    {
        $status = (string) $request->query('status', '');
        $deployments = ImageDeployment::query()->with(['device', 'version.image'])
            ->when($status !== '', fn ($q) => $status === 'active' ? $q->whereIn('status', ImageDeployment::ACTIVE) : $q->where('status', $status))
            ->latest()->paginate(50)->withQueryString();

        return view('admin.imaging.deployments', [
            'deployments' => $deployments,
            'status' => $status,
            'counts' => ImageDeployment::query()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status'),
            'canDeploy' => (bool) $request->user()?->hasPermission('imaging.deploy'),
        ]);
    }

    public function show(Request $request, ImageDeployment $deployment): View
    {
        return view('admin.imaging.deployment', [
            'deployment' => $deployment->load(['device', 'version.image']),
            'canDeploy' => (bool) $request->user()?->hasPermission('imaging.deploy'),
        ]);
    }

    public function create(Request $request, GoldenImageVersion $version, ImageDeploymentService $service): View
    {
        return view('admin.imaging.deploy', [
            'version' => $version->load('image'),
            'blocker' => $service->versionBlocker($version),
            'groups' => DeviceGroup::query()->orderBy('name')->get(['id', 'name']),
            'devices' => Device::query()->orderBy('hostname')->limit(1000)->get(['id', 'hostname', 'agent_version']),
            'review' => null,
        ]);
    }

    /** Shows every chosen PC with its checks; nothing is created yet. */
    public function review(Request $request, GoldenImageVersion $version, ImageDeploymentService $service): View|RedirectResponse
    {
        $devices = $this->chosenDevices($request);
        if ($devices->isEmpty()) {
            return back()->withErrors(['imaging' => 'Choose a group or at least one computer.']);
        }
        $rows = $devices->map(fn (Device $d) => ['device' => $d, 'blocker' => $service->deviceBlocker($d, $version), 'pack' => $service->driverPackFor($d, $version->image->architecture)])->values();

        return view('admin.imaging.deploy', [
            'version' => $version->load('image'),
            'blocker' => $service->versionBlocker($version),
            'groups' => DeviceGroup::query()->orderBy('name')->get(['id', 'name']),
            'devices' => Device::query()->orderBy('hostname')->limit(1000)->get(['id', 'hostname', 'agent_version']),
            'review' => $rows,
        ]);
    }

    public function store(Request $request, GoldenImageVersion $version, ImageDeploymentService $service): RedirectResponse
    {
        $data = $request->validate([
            'device_ids' => ['required', 'array', 'min:1', 'max:'.ImageDeploymentService::BULK_LIMIT],
            'device_ids.*' => ['uuid'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'confirm' => ['required', 'string'],
            'pilot' => ['nullable', 'boolean'],
            'scheduled_at' => ['nullable', 'date', 'after:now'],
            'reinstall_engine' => ['nullable', 'boolean'],
        ]);
        if (trim($data['confirm']) !== 'REIMAGE') {
            return back()->withInput()->withErrors(['imaging' => 'Type REIMAGE to confirm that everything on drive C: of these computers is replaced.']);
        }
        try {
            $result = $service->create(
                $version,
                Device::query()->whereIn('id', $data['device_ids'])->get(),
                $request->user()?->id,
                $data['reason'],
                ! empty($data['scheduled_at']) ? Carbon::parse($data['scheduled_at']) : null,
                (bool) ($data['pilot'] ?? false),
                ['reinstall_engine' => (bool) ($data['reinstall_engine'] ?? true)],
            );
        } catch (ImagingException $e) {
            return back()->withInput()->withErrors(['imaging' => $e->getMessage()]);
        }
        $message = count($result['created']).' computer(s) will be re-imaged with v'.$version->version.'.';
        if ($result['skipped'] !== []) {
            $message .= ' Skipped: '.collect($result['skipped'])->map(fn ($why, $host) => $host.' ('.$why.')')->implode('; ');
        }

        return redirect()->route('admin.imaging.deployments')->with('status', $message);
    }

    public function cancel(Request $request, ImageDeployment $deployment, ImageDeploymentService $service): RedirectResponse
    {
        try {
            $service->cancel($deployment, $request->user()?->id);
        } catch (ImagingException $e) {
            return back()->withErrors(['imaging' => $e->getMessage()]);
        }

        return back()->with('status', 'Cancel requested.');
    }

    public function capture(Request $request, GoldenImage $image, ImageCaptureService $captures): RedirectResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'confirm' => ['required', 'string'],
            'seal_profile_id' => ['nullable', 'uuid'],
        ]);
        if (trim($data['confirm']) !== 'CAPTURE') {
            return back()->withInput()->withErrors(['imaging' => 'Type CAPTURE to confirm that DMS runs sysprep on this reference PC and restarts it.']);
        }
        try {
            $sealProfile = ! empty($data['seal_profile_id']) ? \App\Models\Imaging\AgentSealProfile::query()->findOrFail($data['seal_profile_id']) : null;
            $deployment = $captures->create($image, Device::query()->findOrFail($data['device_id']), $request->user()?->id, $data['reason'], $sealProfile);
        } catch (ImagingException $e) {
            return back()->withInput()->withErrors(['imaging' => $e->getMessage()]);
        }

        return redirect()->route('admin.imaging.deployments.show', $deployment)->with('status', 'Capture requested. The PC prepares, restarts into WinPE, comes back and uploads the image; follow it here.');
    }

    /** @return Collection<int,Device> */
    private function chosenDevices(Request $request): Collection
    {
        $ids = array_values(array_filter((array) $request->input('device_ids', []), 'is_string'));
        if (($group = (string) $request->input('group_id', '')) !== '') {
            $ids = array_merge($ids, DB::table('device_group_memberships')->where('device_group_id', $group)->pluck('device_id')->all());
        }

        return Device::query()->whereIn('id', array_unique($ids))->orderBy('hostname')->limit(ImageDeploymentService::BULK_LIMIT)->get();
    }
}
