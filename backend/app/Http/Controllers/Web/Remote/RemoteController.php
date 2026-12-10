<?php

namespace App\Http\Controllers\Web\Remote;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Remote\RemoteDeviceLink;
use App\Models\Remote\RemotePolicy;
use App\Models\Remote\RemoteSession;
use App\Models\User;
use App\Services\Remote\RemoteActor;
use App\Services\Remote\RemoteException;
use App\Services\Remote\RemoteMappingService;
use App\Services\Remote\RemotePolicyService;
use App\Services\Remote\RemoteProviders;
use App\Services\Remote\RemoteSessionService;
use App\Services\Security\ActionConfirmation;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Remote support pages: session history, device links, group rules, and the session actions. Everything here is a person acting in the console. */
class RemoteController extends Controller
{
    public function __construct(
        private readonly RemoteSessionService $sessions,
        private readonly RemoteMappingService $mapping,
        private readonly RemotePolicyService $policies,
        private readonly RemoteProviders $providers,
    ) {
    }

    public function index(Request $request): View
    {
        $rows = RemoteSession::query()->latest('created_at')->limit(200)->get();
        foreach ($rows->whereIn('status', ['awaiting_consent']) as $s) {
            $this->sessions->syncConsent($s);
        }
        $rows = $rows->map(fn (RemoteSession $s) => $s->fresh() ?? $s);

        return view('admin.remote.sessions', [
            'sessions' => $rows,
            'devices' => Device::query()->whereIn('id', $rows->pluck('device_id'))->pluck('hostname', 'id'),
            'people' => User::query()->whereIn('id', $rows->pluck('requested_by')->filter())->pluck('name', 'id'),
            'can' => $this->can($request),
        ]);
    }

    public function show(Request $request, string $id): View
    {
        $session = RemoteSession::query()->findOrFail($id);
        $this->sessions->syncConsent($session);
        $session->refresh();

        return view('admin.remote.session', [
            'session' => $session,
            'device' => Device::query()->find($session->device_id),
            'requester' => $session->requested_by ? User::query()->find($session->requested_by) : null,
            'approver' => $session->approved_by ? User::query()->find($session->approved_by) : null,
            'can' => $this->can($request),
            'isOwner' => (int) $session->requested_by === (int) $request->user()->id,
        ]);
    }

    public function store(Request $request, string $deviceId): RedirectResponse
    {
        $device = Device::query()->findOrFail($deviceId);
        $data = $request->validate(['provider' => ['required', 'string', 'max:24'], 'method' => ['required', 'string', 'max:32'], 'reason' => ['required', 'string', 'max:500'], 'confirm_password' => ['nullable', 'string', 'max:255']]);
        $user = $request->user();
        // Asked for only when the device's rule requires approval: the technician then approves their own request with their password.
        $confirm = function () use ($request, $user, $device): void {
            app(ActionConfirmation::class)->require($user, $request->input('confirm_password'), 'remote.session.request', 'device', (string) $device->id);
        };

        return $this->run(fn () => redirect()->route('admin.remote.sessions.show', ['id' => $this->sessions->request(RemoteActor::console($user), $device, $data['provider'], $data['method'], $data['reason'], $confirm)->id])
            ->with('status', 'Request recorded. Follow the steps below.'));
    }

    public function approve(Request $request, string $id): RedirectResponse
    {
        $request->validate(ActionConfirmation::rule());
        app(ActionConfirmation::class)->require($request->user(), $request->input('confirm_password'), 'remote.session.approve', 'remote_session', $id);

        return $this->act($id, fn (RemoteSession $s) => $this->sessions->approve(RemoteActor::console($request->user()), $s), 'Approved.');
    }

    public function decline(Request $request, string $id): RedirectResponse
    {
        return $this->act($id, fn (RemoteSession $s) => $this->sessions->decline(RemoteActor::console($request->user()), $s, (string) $request->input('note', '')), 'Declined.');
    }

    public function cancel(Request $request, string $id): RedirectResponse
    {
        return $this->act($id, fn (RemoteSession $s) => $this->sessions->cancel(RemoteActor::console($request->user()), $s), 'Cancelled.');
    }

    public function end(Request $request, string $id): RedirectResponse
    {
        return $this->act($id, fn (RemoteSession $s) => $this->sessions->end($s, 'technician', RemoteActor::console($request->user())), 'Session ended and the temporary access was removed.');
    }

    public function connect(Request $request, string $id)
    {
        $session = RemoteSession::query()->findOrFail($id);
        try {
            $result = $this->sessions->connect(RemoteActor::console($request->user()), $session);
        } catch (RemoteException $e) {
            return redirect()->route('admin.remote.sessions.show', ['id' => $id])->with('remote_error', $e->getMessage());
        }
        if ($result['url'] === null) {
            return redirect()->route('admin.remote.sessions.show', ['id' => $id])->with('remote_instructions', $result['instructions']);
        }

        // The link is a credential: never cached, never sent on as a referrer.
        return redirect()->away($result['url'])->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function links(Request $request): View
    {
        $links = RemoteDeviceLink::query()->latest('updated_at')->limit(500)->get();

        return view('admin.remote.links', [
            'links' => $links,
            'devices' => Device::query()->whereIn('id', $links->pluck('device_id'))->pluck('hostname', 'id'),
            'available' => $this->providers->available(),
            'can' => $this->can($request),
        ]);
    }

    public function match(Request $request, string $provider): RedirectResponse
    {
        $instance = $this->providers->instance($provider);
        if ($instance === null) {
            return back()->with('remote_error', 'That remote tool is not set up or is switched off.');
        }

        return $this->run(function () use ($instance, $request) {
            $s = $this->mapping->suggest($instance, $request->user()->id);

            return back()->with('status', "Listed {$s['listed']} devices: {$s['suggested']} suggested, {$s['already_linked']} already linked, {$s['unmatched']} without a match, {$s['ambiguous']} matched more than one computer (set those by hand).");
        });
    }

    public function confirmLink(Request $request, string $id): RedirectResponse
    {
        $link = RemoteDeviceLink::query()->findOrFail($id);

        return $this->run(function () use ($link, $request) {
            $this->mapping->confirm($link, $request->user()->id);

            return back()->with('status', 'Link confirmed.');
        });
    }

    public function removeLink(Request $request, string $id): RedirectResponse
    {
        $this->mapping->remove(RemoteDeviceLink::query()->findOrFail($id), $request->user()->id);

        return back()->with('status', 'Link removed.');
    }

    public function saveLink(Request $request, string $deviceId): RedirectResponse
    {
        $device = Device::query()->findOrFail($deviceId);
        $data = $request->validate(['provider' => ['required', 'string', 'max:24'], 'external_id' => ['nullable', 'string', 'max:255'], 'host' => ['nullable', 'string', 'max:253'], 'port' => ['nullable', 'integer', 'min:1', 'max:65535']]);

        return $this->run(function () use ($device, $data, $request) {
            $this->mapping->setManual($device, $data['provider'], (string) ($data['external_id'] ?? ''), null, ['host' => $data['host'] ?? null, 'port' => $data['port'] ?? null], $request->user()->id);

            return back()->with('status', 'Link saved.');
        });
    }

    public function rules(Request $request): View
    {
        return view('admin.remote.rules', [
            'default' => RemotePolicy::query()->whereNull('device_group_id')->first(),
            'groupPolicies' => RemotePolicy::query()->whereNotNull('device_group_id')->get()->keyBy('device_group_id'),
            'groups' => DeviceGroup::query()->orderBy('name')->get(),
            'can' => $this->can($request),
        ]);
    }

    public function saveRule(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'device_group_id' => ['nullable', 'string', 'max:64'], 'mode' => ['required', 'string', 'max:24'], 'require_approval' => ['nullable', 'boolean'],
            'max_minutes' => ['nullable', 'integer', 'min:5', 'max:1440'], 'consent_timeout_seconds' => ['nullable', 'integer', 'min:10', 'max:300'],
        ]);

        return $this->run(function () use ($data, $request) {
            $this->policies->save(($data['device_group_id'] ?? null) ?: null, $data, $request->user()->id);

            return back()->with('status', 'Rule saved.');
        });
    }

    public function deleteRule(Request $request, string $id): RedirectResponse
    {
        $this->policies->delete(RemotePolicy::query()->findOrFail($id), $request->user()->id);

        return back()->with('status', 'Rule removed.');
    }

    private function act(string $id, Closure $fn, string $message): RedirectResponse
    {
        $session = RemoteSession::query()->findOrFail($id);

        return $this->run(function () use ($fn, $session, $message) {
            $fn($session);

            return redirect()->route('admin.remote.sessions.show', ['id' => $session->id])->with('status', $message);
        });
    }

    private function run(Closure $fn): RedirectResponse
    {
        try {
            return $fn();
        } catch (RemoteException $e) {
            return back()->withInput()->with('remote_error', $e->getMessage());
        }
    }

    /** @return array<string,bool> */
    private function can(Request $request): array
    {
        $u = $request->user();

        return ['start' => $u->hasPermission('remote.start'), 'unattended' => $u->hasPermission('remote.unattended'), 'settings' => $u->hasPermission('settings.manage')];
    }
}
