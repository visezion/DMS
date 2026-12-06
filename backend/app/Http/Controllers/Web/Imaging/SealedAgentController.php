<?php

namespace App\Http\Controllers\Web\Imaging;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Imaging\AgentSealProfile;
use App\Services\Imaging\AgentSealService;
use App\Services\Imaging\ImagingException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Sealed agent for golden images: profiles with the image enrolment token, the install commands for a fresh reference PC, and sealing an
 * enrolled reference PC from here. The token is shown in the response page itself (never flashed into the session).
 */
class SealedAgentController extends Controller
{
    public function index(Request $request): View
    {
        return $this->render($request, null);
    }

    /** @param  array{profile:AgentSealProfile,token:string,commands:string}|null  $revealed */
    private function render(Request $request, ?array $revealed): View
    {
        return view('admin.imaging.sealed', [
            'profiles' => AgentSealProfile::query()->with(['token', 'group'])->latest()->get(),
            'groups' => DeviceGroup::query()->orderBy('name')->get(['id', 'name']),
            'devices' => Device::query()->orderBy('hostname')->get(['id', 'hostname', 'agent_version']),
            'canDeploy' => (bool) $request->user()?->hasPermission('imaging.deploy'),
            'revealed' => $revealed,
            'minAgent' => AgentSealService::MIN_AGENT_VERSION,
        ]);
    }

    public function store(Request $request, AgentSealService $seals): View|RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'group_id' => ['required', 'uuid'],
            'max_uses' => ['required', 'integer', 'min:1', 'max:5000'],
            'days' => ['required', 'integer', 'min:1', 'max:730'],
            'domain_join' => ['nullable', 'boolean'],
            'reuse_records' => ['nullable', 'boolean'],
        ]);
        try {
            [$profile, $plain] = $seals->create($data['name'], $data['group_id'], (int) $data['max_uses'], (int) $data['days'],
                (bool) ($data['domain_join'] ?? false), (bool) ($data['reuse_records'] ?? false), $request->user()?->id);
        } catch (ImagingException $e) {
            return back()->withInput()->withErrors(['imaging' => $e->getMessage()]);
        }

        return $this->render($request, ['profile' => $profile, 'token' => $plain, 'commands' => $seals->installCommands($plain)]);
    }

    public function token(Request $request, AgentSealProfile $profile, AgentSealService $seals): View|RedirectResponse
    {
        try {
            $plain = $seals->revealToken($profile, $request->user()?->id);
        } catch (ImagingException $e) {
            return back()->withErrors(['imaging' => $e->getMessage()]);
        }

        return $this->render($request, ['profile' => $profile, 'token' => $plain, 'commands' => $seals->installCommands($plain)]);
    }

    public function revoke(Request $request, AgentSealProfile $profile, AgentSealService $seals): RedirectResponse
    {
        $seals->revoke($profile, $request->user()?->id);

        return redirect()->route('admin.imaging.sealed')->with('status', 'Profile "'.$profile->name.'" revoked: images that carry its token no longer enrol PCs.');
    }

    public function seal(Request $request, AgentSealProfile $profile, AgentSealService $seals): RedirectResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'confirm' => ['required', 'string'],
        ]);
        if (trim($data['confirm']) !== 'SEAL') {
            return back()->withInput()->withErrors(['imaging' => 'Type SEAL to confirm that this PC loses its DMS identity (its record stops reporting).']);
        }
        $device = Device::query()->findOrFail($data['device_id']);
        try {
            $seals->dispatchSeal($device, $profile, $data['reason'], $request->user()?->id);
        } catch (ImagingException $e) {
            return back()->withInput()->withErrors(['imaging' => $device->hostname.': '.$e->getMessage()]);
        }

        return redirect()->route('admin.imaging.sealed')->with('status', $device->hostname.' will seal its agent at its next check-in. Then run sysprep /generalize and capture the image.');
    }
}
