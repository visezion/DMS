<?php

namespace App\Http\Controllers\Web\Identity;

use App\Http\Controllers\Web\Directory\DirectoryController;
use App\Models\Device;
use App\Models\Identity\IdentityLogonPackage;
use App\Services\Identity\DirectoryException;
use App\Services\Identity\IdentityJobs;
use App\Services\Identity\Logon\LogonJobService;
use App\Services\Identity\Logon\LogonServiceManager;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** "Windows sign-in service" page: state of the built-in service, its directory health, the package, and sending the agent jobs. */
class LogonServiceController extends DirectoryController
{
    public function __construct(private readonly LogonServiceManager $service, private readonly LogonJobService $jobs)
    {
    }

    public function index(Request $request): View
    {
        $svc = $this->service->current();
        $stale = $svc?->last_seen_at === null || $svc->last_seen_at->lt(now()->subMinutes(5));

        return view('admin.identity.logon.service', [
            'svc' => $svc,
            'enabled' => $this->service->enabled(),
            'stale' => $stale,
            'health' => is_array($svc?->health) ? $svc->health : null,
            'tokenFile' => $this->service->tokenPath(),
            'package' => $this->jobs->activePackage(),
            'packages' => IdentityLogonPackage::query()->orderByDesc('created_at')->limit(10)->get(),
            'devices' => Device::query()->orderBy('hostname')->limit(500)->get(['id', 'hostname']),
            'publicBase' => rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/'),
            'domainJoin' => $this->service->domainJoin(),
            'canManage' => $request->user()->hasPermission('identity.logon.manage'),
        ]);
    }

    public function rotate(Request $request): RedirectResponse
    {
        $svc = $this->service->current();
        if (! $svc || ! $this->service->enabled()) {
            return back()->withErrors(['directory' => 'Turn the service on in Windows sign-in settings first.']);
        }
        $this->service->rotate($svc, $request->user()->id);

        return back()->with('status', 'A new service token was written to the token file on the server. Restart the sign-in service so it picks it up.');
    }

    public function uploadPackage(Request $request): RedirectResponse
    {
        $data = $request->validate(['package' => ['required', 'file'], 'version' => ['required', 'string', 'max:64'], 'signature' => ['nullable', 'string', 'max:4000']]);

        return $this->attempt(fn () => $this->jobs->storePackage($request->file('package'), $data['version'], $data['signature'] ?? null, $request->user()->id), 'The package was stored. Its fingerprint was computed by the server.');
    }

    public function deploy(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:install,configure,uninstall,status'],
            'device_ids' => ['required', 'array', 'min:1', 'max:200'],
            'device_ids.*' => ['uuid'],
            'public_base_url' => ['nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);
        $type = ['install' => IdentityJobs::LOGON_INSTALL, 'configure' => IdentityJobs::LOGON_CONFIGURE, 'uninstall' => IdentityJobs::LOGON_UNINSTALL, 'status' => IdentityJobs::LOGON_STATUS][$data['action']];
        $base = rtrim(trim((string) ($data['public_base_url'] ?? '')) ?: $request->getSchemeAndHttpHost().$request->getBaseUrl(), '/');
        $devices = Device::query()->whereIn('id', $data['device_ids'])->get();
        if ($devices->isEmpty()) {
            return back()->withErrors(['directory' => 'Choose at least one computer.']);
        }
        // Checked for the whole selection first, so a refusal never leaves it half queued.
        $workgroup = $type === IdentityJobs::LOGON_INSTALL ? $devices->filter(fn (Device $d) => LogonJobService::domainJoinedOf($d) === false) : collect();
        if ($workgroup->isNotEmpty()) {
            return back()->withErrors(['directory' => 'Not joined to the domain: '.$workgroup->pluck('hostname')->implode(', ').'. The University sign-in tile signs users in to the domain, so join these computers to the domain first, then install it.']);
        }

        return $this->attempt(function () use ($devices, $type, $data, $base, $request): void {
            foreach ($devices as $device) {
                $this->jobs->queue($device, $type, ['reason' => $data['reason'] ?? null], $base, $request->user()->id);
            }
        }, 'Queued for '.$devices->count().' computer(s). They receive it the next time they check in.');
    }
}
