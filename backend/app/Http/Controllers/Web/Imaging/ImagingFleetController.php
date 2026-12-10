<?php

namespace App\Http\Controllers\Web\Imaging;

use App\Http\Controllers\Controller;
use App\Models\DeviceGroup;
use App\Models\Imaging\GoldenImage;
use App\Models\Imaging\GoldenImageVersion;
use App\Models\Imaging\ImageAssignment;
use App\Models\Imaging\ImagingKit;
use App\Services\Imaging\ImageAssignmentService;
use App\Services\Imaging\ImagingException;
use App\Services\Imaging\ImagingKitService;
use App\Services\Imaging\ImagingReadiness;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** Fleet use of Imaging: group images with compliance and scheduled replacement, USB kits, and the readiness evidence. */
class ImagingFleetController extends Controller
{
    public function assignments(Request $request, ImageAssignmentService $service): View
    {
        $assignments = ImageAssignment::query()->with(['group', 'image', 'pinnedVersion'])->get();

        return view('admin.imaging.assignments', [
            'assignments' => $assignments->map(fn (ImageAssignment $a) => ['assignment' => $a, 'target' => $service->targetVersion($a), 'rows' => $service->compliance($a)]),
            'groups' => DeviceGroup::query()->orderBy('name')->get(['id', 'name']),
            'images' => GoldenImage::query()->orderBy('name')->with('versions')->get(),
            'canDeploy' => (bool) $request->user()?->hasPermission('imaging.deploy'),
        ]);
    }

    public function assign(Request $request, ImageAssignmentService $service): RedirectResponse
    {
        $data = $request->validate([
            'group_id' => ['required', 'uuid'],
            'golden_image_id' => ['required', 'uuid'],
            'pinned_version_id' => ['nullable', 'uuid'],
            'auto_replace' => ['nullable', 'boolean'],
            'replace_weekday' => ['nullable', 'integer', 'min:0', 'max:6'],
            'replace_time' => ['nullable', 'string', 'max:5'],
            'wave_size' => ['required', 'integer', 'min:1', 'max:100'],
        ], [
            'group_id.required' => 'Choose a group first.',
            'golden_image_id.required' => 'Choose an image first. If there is none, create one in the image library.',
        ]);
        try {
            $service->assign($data['group_id'], GoldenImage::query()->findOrFail($data['golden_image_id']),
                ! empty($data['pinned_version_id']) ? GoldenImageVersion::query()->findOrFail($data['pinned_version_id']) : null,
                (bool) ($data['auto_replace'] ?? false), isset($data['replace_weekday']) && $data['replace_weekday'] !== '' ? (int) $data['replace_weekday'] : null,
                $data['replace_time'] ?? null, (int) $data['wave_size'], $request->user()?->id);
        } catch (ImagingException $e) {
            return back()->withInput()->withErrors(['imaging' => $e->getMessage()]);
        }

        return back()->with('status', 'Group image saved.');
    }

    public function unassign(Request $request, ImageAssignment $assignment, ImageAssignmentService $service): RedirectResponse
    {
        $service->remove($assignment, $request->user()?->id);

        return back()->with('status', 'Group image removed. No computer was changed.');
    }

    public function kits(Request $request): View
    {
        return view('admin.imaging.kits', [
            'kits' => ImagingKit::query()->with(['version.image', 'token'])->latest()->get(),
            'groups' => DeviceGroup::query()->orderBy('name')->get(['id', 'name'])->keyBy('id'),
            'versions' => GoldenImageVersion::query()->where('status', GoldenImageVersion::STATUS_APPROVED)->with('image')->get()->filter(fn ($v) => $v->pilotPassed())->values(),
            'canDeploy' => (bool) $request->user()?->hasPermission('imaging.deploy'),
        ]);
    }

    public function storeKit(Request $request, ImagingKitService $kits): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'golden_image_version_id' => ['required', 'uuid'],
            'group_id' => ['required', 'uuid'],
            'name_pattern' => ['required', 'string', 'max:40'],
            'max_uses' => ['required', 'integer', 'min:1', 'max:1000'],
            'days' => ['required', 'integer', 'min:1', 'max:30'],
            'unattended_wipe' => ['nullable', 'boolean'],
            'domain_join' => ['nullable', 'boolean'],
        ]);
        try {
            $kit = $kits->create(GoldenImageVersion::query()->findOrFail($data['golden_image_version_id']), $data['group_id'], $data['name'], $data['name_pattern'],
                (int) $data['max_uses'], (int) $data['days'], (bool) ($data['unattended_wipe'] ?? false), (bool) ($data['domain_join'] ?? true), $request->user()?->id);
        } catch (ImagingException $e) {
            return back()->withInput()->withErrors(['imaging' => $e->getMessage()]);
        }

        return back()->with('status', 'Kit "'.$kit->name.'" created. Download its configuration and build the USB stick with the DMS kit tool.');
    }

    /** Downloads kit.json (a new enrolment token each time: the previous configuration stops enrolling new PCs). */
    public function configuration(Request $request, ImagingKit $kit, ImagingKitService $kits): Response|RedirectResponse
    {
        try {
            $config = $kits->configuration($kit, $request->user()?->id);
        } catch (ImagingException $e) {
            return back()->withErrors(['imaging' => $e->getMessage()]);
        }

        return response(json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="dms-kit.json"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function revokeKit(Request $request, ImagingKit $kit, ImagingKitService $kits): RedirectResponse
    {
        $kits->revoke($kit, $request->user()?->id);

        return back()->with('status', 'Kit revoked. Sticks built from it no longer enrol PCs.');
    }

    public function kitTool(): Response
    {
        return response((string) file_get_contents(resource_path('imaging/New-DmsImagingKit.ps1')), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="New-DmsImagingKit.ps1"',
        ]);
    }

    public function readiness(ImagingReadiness $readiness): View
    {
        $criteria = $readiness->criteria();

        return view('admin.imaging.readiness', ['criteria' => $criteria, 'met' => count(array_filter($criteria, fn ($c) => $c['ok']))]);
    }
}
