<?php

namespace App\Http\Controllers\Web\Identity;

use App\Http\Controllers\Web\Directory\DirectoryController;
use App\Models\Device;
use App\Models\Identity\IdentityLogonPackage;
use App\Services\Identity\DirectoryException;
use App\Services\Identity\IdentityJobs;
use App\Services\Identity\Logon\LogonJobService;
use App\Services\Identity\Logon\LogonServiceManager;
use App\Services\Identity\Logon\RemoteDomainJoin;
use App\Services\GroupPolicy\GpoDirectoryReader;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** "Windows sign-in service" page: state of the built-in service, its directory health, the package, and sending the agent jobs. */
class LogonServiceController extends DirectoryController
{
    public function __construct(private readonly LogonServiceManager $service, private readonly LogonJobService $jobs)
    {
    }

    public function index(Request $request, RemoteDomainJoin $join, GpoDirectoryReader $reader): View
    {
        // "Join from DMS": the PCs not joined yet (with why one cannot be joined now) and the OUs a new computer account may go to.
        $joinUnavailable = $join->unavailableReason();
        $joinDevices = [];
        $joinOus = [];
        if ($joinUnavailable === null) {
            foreach (Device::query()->orderBy('hostname')->limit(500)->get() as $d) {
                if (LogonJobService::domainJoinedOf($d) !== true) {
                    $joinDevices[] = ['id' => $d->id, 'hostname' => (string) $d->hostname, 'refusal' => $join->deviceRefusal($d)];
                }
            }
            try {
                $joinOus = collect($reader->containers())->filter(fn ($c) => $c->type === 'ou')
                    ->map(fn ($c) => ['dn' => $c->dn, 'name' => $c->name, 'depth' => $c->depth])->values()->all();
            } catch (\Throwable) {
                $joinOus = [];
            }
        }
        $svc = $this->service->current();
        $stale = $svc?->last_seen_at === null || $svc->last_seen_at->lt(now()->subMinutes(5));

        return view('admin.identity.logon.service', [
            'svc' => $svc,
            'enabled' => $this->service->enabled(),
            'stale' => $stale,
            'health' => is_array($svc?->health) ? $svc->health : null,
            'tokenFile' => $this->service->tokenPath(),
            'keyFingerprint' => $svc?->key_id ? trim(chunk_split(strtoupper(substr($svc->key_id, 0, 32)), 4, ' ')) : null,
            'grace' => (int) ceil(LogonServiceManager::graceSeconds() / 60),
            'package' => $this->jobs->activePackage(),
            'packages' => IdentityLogonPackage::query()->orderByDesc('created_at')->limit(10)->get(),
            'devices' => Device::query()->orderBy('hostname')->limit(500)->get(['id', 'hostname']),
            'publicBase' => rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/'),
            'domainJoin' => $this->service->domainJoin(),
            'joinUnavailable' => $joinUnavailable,
            'joinDevices' => $joinDevices,
            'joinOus' => $joinOus,
            'canManage' => $request->user()->hasPermission('identity.logon.manage'),
        ]);
    }

    public function rotate(Request $request): RedirectResponse
    {
        $svc = $this->service->current();
        if (! $svc || ! $this->service->enabled()) {
            return back()->withErrors(['directory' => 'Turn the service on in Windows sign-in settings first.']);
        }
        $what = $request->validate(['what' => ['nullable', 'in:token,key,both']])['what'] ?? 'token';
        $grace = LogonServiceManager::graceSeconds();
        if ($what === 'token' || $what === 'both') {
            $this->service->rotate($svc, $request->user()->id, true, $grace);
        }
        if ($what === 'key' || $what === 'both') {
            $this->service->openKeyRotation($svc, $request->user()->id);
        }
        $minutes = (int) ceil($grace / 60);

        return back()->with('status', match ($what) {
            'token' => 'A new service token was written to the token file on the server. The running service picks it up by itself; the old token keeps working for '.$minutes.' minutes.',
            'key' => 'Key rotation started. The running service creates a new key and registers it the next time it asks for its settings; the old key keeps working for '.$minutes.' minutes after that.',
            default => 'A new service token was written and key rotation started. The running service picks both up by itself; the old token keeps working for '.$minutes.' minutes.',
        });
    }

    /** Stops delivery at once: the token and the registered key are wiped. Turning the service on again starts a new enrolment. */
    public function revoke(Request $request): RedirectResponse
    {
        $svc = $this->service->current();
        if (! $svc) {
            return back()->withErrors(['directory' => 'There is no sign-in service to revoke.']);
        }
        $this->service->revoke($svc, $request->user()->id);

        return back()->with('status', 'Delivery to the sign-in service was revoked. Turn the service on again in Windows sign-in settings to enrol it with a new token and key.');
    }

    public function confirmKey(Request $request): RedirectResponse
    {
        $svc = $this->service->current();
        if (! $svc || $svc->key_id === null) {
            return back()->withErrors(['directory' => 'The service has not registered a key yet.']);
        }
        $this->service->confirmKey($svc, $request->user()->id);

        return back()->with('status', 'The key fingerprint was confirmed.');
    }

    public function legacy(Request $request): RedirectResponse
    {
        $data = $request->validate(['allow' => ['required', 'boolean']]);
        $svc = $this->service->current();
        if (! $svc) {
            return back()->withErrors(['directory' => 'Turn the service on in Windows sign-in settings first.']);
        }
        $this->service->setAllowLegacy($svc, (bool) $data['allow'], $request->user()->id);

        return back()->with('status', $data['allow'] ? 'Legacy unsealed delivery is allowed again. Switch it off as soon as the service is updated.' : 'Legacy unsealed delivery is switched off. Only a service with a registered key receives settings.');
    }

    public function uploadPackage(Request $request): RedirectResponse
    {
        $data = $request->validate(['package' => ['required', 'file'], 'version' => ['required', 'string', 'max:64'], 'signature' => ['nullable', 'string', 'max:4000']]);

        return $this->attempt(fn () => $this->jobs->storePackage($request->file('package'), $data['version'], $data['signature'] ?? null, $request->user()->id), 'The package was stored. Its fingerprint was computed by the server.');
    }

    /**
     * "Join to the domain" from DMS (offline domain join, see RemoteDomainJoin): one enrolled PC, optionally the OU a new computer
     * account goes to (only an OU the domain controller listed). The PC joins and restarts the next time it checks in.
     */
    public function join(Request $request, RemoteDomainJoin $join, GpoDirectoryReader $reader): RedirectResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'uuid'],
            'ou' => ['nullable', 'string', 'max:1000'],
        ]);
        $device = Device::query()->find($data['device_id']);
        if ($device === null) {
            return back()->withErrors(['directory' => 'Choose a computer.']);
        }
        $ou = trim((string) ($data['ou'] ?? ''));
        if ($ou !== '') {
            try {
                $known = collect($reader->containers())->filter(fn ($c) => $c->type === 'ou')->pluck('dn')->all();
            } catch (\Throwable) {
                $known = [];
            }
            if (! in_array($ou, $known, true)) {
                return back()->withErrors(['directory' => 'That OU is not in the domain. Reload the page and choose it again.'])->withInput();
            }
        }
        if (($reason = $join->refusal($device)) !== null) {
            return back()->withErrors(['directory' => $reason])->withInput();
        }
        try {
            $join->queue($device, $ou !== '' ? $ou : null, $request->user()->id);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['directory' => $e->getMessage()])->withInput();
        }

        return back()->with('status', 'The computer joins the domain the next time it checks in, then restarts about a minute later.');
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
            return back()->withErrors(['directory' => 'Not joined to the domain: '.$workgroup->pluck('hostname')->implode(', ').'. The Organization sign-in tile signs users in to the domain, so join these computers to the domain first, then install it.']);
        }

        return $this->attempt(function () use ($devices, $type, $data, $base, $request): void {
            foreach ($devices as $device) {
                $this->jobs->queue($device, $type, ['reason' => $data['reason'] ?? null], $base, $request->user()->id);
            }
        }, 'Queued for '.$devices->count().' computer(s). They receive it the next time they check in.');
    }
}
