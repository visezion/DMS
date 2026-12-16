<?php

namespace App\Http\Controllers\Web\Relay;

use App\Http\Controllers\Controller;
use App\Models\Relay;
use App\Models\RelayEnrolmentToken;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Relay\RelayService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Admin console for branch relays: status from heartbeats, registration, one-time enrolment tokens, disable and revoke. */
class RelayAdminController extends Controller
{
    /** Hexadecimal, optionally with colons between the bytes. */
    private const SERIAL_PATTERN = '/^[0-9A-Fa-f]+(?::[0-9A-Fa-f]+)*$/';

    /** SHA-256: 64 hex characters, or 32 pairs separated by colons. */
    private const FINGERPRINT_PATTERN = '/^(?:[0-9A-Fa-f]{64}|(?:[0-9A-Fa-f]{2}:){31}[0-9A-Fa-f]{2})$/';

    public function __construct(private readonly RelayService $relays, private readonly AuditLogger $audit)
    {
    }

    public function index(Request $request): View
    {
        $user = $this->viewer($request);
        $relays = Relay::query()->orderBy('name')->get();
        $tokens = RelayEnrolmentToken::query()->whereIn('relay_uuid', $relays->pluck('id'))->whereNull('used_at')->whereNull('revoked_at')
            ->where('expires_at', '>', now())->get()->keyBy('relay_uuid');

        return view('admin.relays.index', [
            'relays' => $relays,
            'openTokens' => $tokens,
            'can' => ['manage' => $user->hasPermission('relays.manage')],
            'staleQueueSeconds' => (int) config('relay.stale_queue_seconds', 900),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->manager($request);
        $data = $request->validate([
            'relay_id' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', Rule::unique('relays', 'relay_id')],
            'name' => ['required', 'string', 'max:190'],
            'site' => ['nullable', 'string', 'max:190'],
            'url' => ['nullable', 'url:https', 'max:500', 'regex:#^https://[^/\s:@]+#i'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'client_cert_serial' => ['nullable', 'string', 'max:128', 'regex:'.self::SERIAL_PATTERN],
            'client_cert_fingerprint' => ['nullable', 'string', 'max:128', 'regex:'.self::FINGERPRINT_PATTERN],
        ], [
            // Said in full: "format is invalid" did not tell what a relay id may look like (GUI test).
            'relay_id.regex' => 'A relay id may only hold letters, digits, dots, dashes and underscores, and must start with a letter or digit (for example branch-north).',
            'url.url' => 'The address devices use must start with https:// and name a server, for example https://relay.branch.example.org.',
            'url.regex' => 'The address devices use must start with https:// and name a server, for example https://relay.branch.example.org.',
            'client_cert_serial.regex' => 'The certificate serial number must be hexadecimal (digits 0-9 and letters A-F, optionally separated by colons).',
            'client_cert_fingerprint.regex' => 'The SHA-256 fingerprint must be 64 hexadecimal characters (digits 0-9 and letters A-F), optionally written as 32 pairs separated by colons.',
        ]);
        $relay = $this->relays->create($data, $user->id);
        $issued = $this->relays->createToken($relay, $user->id);

        return redirect()->route('admin.relays.index')
            ->with('status', 'Relay registered. Copy the token now: it is shown once.')
            ->with('relay_token', ['relay_id' => $relay->relay_id, 'token' => $issued['token'], 'expires_at' => \App\Support\Protection\ProtectionFormat::dateTime($issued['expires_at'])]);
    }

    public function update(Request $request, string $relayId): RedirectResponse
    {
        $user = $this->manager($request);
        $relay = Relay::query()->findOrFail($relayId);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'site' => ['nullable', 'string', 'max:190'],
            'url' => ['nullable', 'url:https', 'max:500', 'regex:#^https://[^/\s:@]+#i'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'client_cert_serial' => ['nullable', 'string', 'max:128', 'regex:'.self::SERIAL_PATTERN],
            'client_cert_fingerprint' => ['nullable', 'string', 'max:128', 'regex:'.self::FINGERPRINT_PATTERN],
        ], [
            'url.url' => 'The address devices use must start with https:// and name a server, for example https://relay.branch.example.org.',
            'url.regex' => 'The address devices use must start with https:// and name a server, for example https://relay.branch.example.org.',
            'client_cert_serial.regex' => 'The certificate serial number must be hexadecimal (digits 0-9 and letters A-F, optionally separated by colons).',
            'client_cert_fingerprint.regex' => 'The SHA-256 fingerprint must be 64 hexadecimal characters (digits 0-9 and letters A-F), optionally written as 32 pairs separated by colons.',
        ]);
        $before = $relay->only(['name', 'site', 'url', 'client_cert_serial', 'client_cert_fingerprint']);
        $relay->forceFill([
            'name' => trim($data['name']),
            'site' => trim((string) ($data['site'] ?? '')) ?: null,
            'url' => trim((string) ($data['url'] ?? '')) ?: null,
            'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
            'client_cert_serial' => $this->relays->normaliseSerial($data['client_cert_serial'] ?? null),
            'client_cert_fingerprint' => $this->relays->normaliseFingerprint($data['client_cert_fingerprint'] ?? null),
        ])->save();
        $this->audit->log('relay.update', 'relay', $relay->id, $before, $relay->only(['name', 'site', 'url', 'client_cert_serial', 'client_cert_fingerprint']) + ['relay_id' => $relay->relay_id], $user->id);
        $this->relays->forgetActiveFlag((string) $relay->tenant_id);

        return back()->with('status', 'Relay updated.');
    }

    public function token(Request $request, string $relayId): RedirectResponse
    {
        $user = $this->manager($request);
        $relay = Relay::query()->findOrFail($relayId);
        try {
            $issued = $this->relays->createToken($relay, $user->id);
        } catch (\DomainException $e) {
            return back()->withErrors(['relay' => $e->getMessage()]);
        }

        return back()->with('status', 'New enrollment token created. Copy it now: it is shown once. Any earlier open token stopped working.')
            ->with('relay_token', ['relay_id' => $relay->relay_id, 'token' => $issued['token'], 'expires_at' => \App\Support\Protection\ProtectionFormat::dateTime($issued['expires_at'])]);
    }

    public function revokeToken(Request $request, string $relayId): RedirectResponse
    {
        $user = $this->manager($request);
        $this->relays->revokeToken(Relay::query()->findOrFail($relayId), $user->id);

        return back()->with('status', 'Open enrollment tokens revoked.');
    }

    public function disable(Request $request, string $relayId): RedirectResponse
    {
        $user = $this->manager($request);
        $this->relays->disable(Relay::query()->findOrFail($relayId), $user->id);

        return back()->with('status', 'Relay disabled: its heartbeats and delayed deliveries are refused until you enable it.');
    }

    public function enable(Request $request, string $relayId): RedirectResponse
    {
        $user = $this->manager($request);
        $this->relays->enable(Relay::query()->findOrFail($relayId), $user->id);

        return back()->with('status', 'Relay enabled.');
    }

    public function revoke(Request $request, string $relayId): RedirectResponse
    {
        $user = $this->manager($request);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:250']]);
        $this->relays->revoke(Relay::query()->findOrFail($relayId), $user->id, $data['reason'] ?? null);

        return back()->with('status', 'Relay revoked. It cannot be enrolled again; register a new relay to replace it.');
    }

    /** Removes a revoked relay for good (its id can then be registered again). Audited. */
    public function destroy(Request $request, string $relayId): RedirectResponse
    {
        $user = $this->manager($request);
        $relay = Relay::query()->findOrFail($relayId);
        if ($relay->status !== Relay::STATUS_REVOKED) {
            return back()->withErrors(['relay' => 'Only a revoked relay can be removed. Revoke it first.']);
        }
        $this->relays->remove($relay, $user->id);

        return back()->with('status', 'Relay removed. Its id can be registered again.');
    }

    private function viewer(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && (bool) $user->is_active && ($user->hasPermission('relays.view') || $user->hasPermission('relays.manage')), 403, 'Forbidden');

        return $user;
    }

    private function manager(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && (bool) $user->is_active && $user->hasPermission('relays.manage'), 403, 'Forbidden');

        return $user;
    }
}
