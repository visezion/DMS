<?php

namespace App\Http\Controllers\Web\GroupPolicy;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\GroupPolicy\GpoLdapWriter;
use App\Services\GroupPolicy\GpoSessionUnlock;
use App\Services\GroupPolicy\GroupPolicyAvailability;
use App\Services\GroupPolicy\SambaTool\SambaToolException;
use App\Services\GroupPolicy\Setup\SambaSetupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

/**
 * The domain connection, set up from the console: where samba-tool runs, trusting the SSH host key, and the automatic setup
 * that creates DMS's own accounts in the domain with a domain administrator's login used once. Changing it needs both
 * gpo.manage and settings.manage (it changes the integration and the domain).
 */
class GpoSetupController extends Controller
{
    use HandlesGpoErrors;

    public function __construct(private readonly GroupPolicyAvailability $availability, private readonly SambaSetupService $setup)
    {
    }

    public function show(Request $request): View
    {
        $this->availability->refresh(); // the connection may have changed since this controller last looked (setup, unlock mode)
        $context = $this->availability->context();

        return view('admin.group-policy.setup', [
            'channel' => $this->availability->channel(),
            'sshHost' => $context ? ($this->availability->target()->sshHost) : '',
            'pinned' => trim((string) $context?->config('ssh_host_key_sha256')),
            'presented' => session('gpo_presented_key'),
            'signinAccount' => trim((string) $context?->config('bind_dn')),
            'syncAccount' => trim((string) $context?->config('sync_bind_dn')),
            'policyGroup' => trim((string) $context?->config('password_policy_group_dn')),
            'gpoAccount' => trim((string) $context?->config('gpo_admin_user')),
            'perSession' => $this->availability->perSessionUnlock(),
            'unlockMinutes' => app(GpoSessionUnlock::class)->minutes(),
            'managedOu' => trim((string) $context?->config('managed_ou')),
            'version' => $this->availability->toolVersion(),
            'canSetup' => $this->canSetup($request),
            'log' => session('gpo_setup_log'),
        ] + $this->common($request));
    }

    public function hostKey(Request $request): RedirectResponse
    {
        abort_unless($this->canSetup($request), 403);

        return $this->attempt(fn () => back()->with('gpo_presented_key', $this->setup->presentedHostKey()));
    }

    public function trustHostKey(Request $request): RedirectResponse
    {
        abort_unless($this->canSetup($request), 403);
        $data = $request->validate(['fingerprint' => ['required', 'string', 'max:100']]);

        return $this->attempt(function () use ($data, $request) {
            $this->setup->trustHostKey($data['fingerprint'], $request->user()?->id);

            return back()->with('status', 'Host key trusted. DMS will refuse any other host at that address.');
        });
    }

    public function run(Request $request): RedirectResponse
    {
        abort_unless($this->canSetup($request), 403);
        $data = $request->validate([
            'admin_user' => ['required', 'string', 'max:104'],
            'admin_password' => ['required', 'string', 'max:512'],
            'signin' => ['nullable', 'in:1'],
            'gpo' => ['nullable', 'in:1'],
            'gpo_per_session' => ['nullable', 'in:1'],
            'password_policy' => ['nullable', 'in:1'],
            'lifecycle' => ['nullable', 'in:1'],
            'restore_password_rules' => ['nullable', 'in:1'],
        ]);
        $parts = [];
        foreach (['signin', 'lifecycle', 'gpo', 'password_policy', 'restore_password_rules'] as $part) {
            $parts[$part] = ! empty($data[$part]);
        }
        if (array_filter($parts) === []) {
            return back()->withErrors(['gpo' => 'Choose at least one thing to set up.']);
        }
        $parts['gpo_per_session'] = $parts['gpo'] && ! empty($data['gpo_per_session']);

        return $this->attempt(function () use ($data, $parts, $request) {
            $log = $this->setup->run($data['admin_user'], $data['admin_password'], $parts, $request->user()?->id);
            $ok = collect($log)->every(fn ($s) => $s['ok']);

            return back()->with('gpo_setup_log', $log)->with($ok ? 'status' : 'warning', $ok ? ($parts['gpo'] && ! $parts['gpo_per_session'] ? 'Setup finished. The Administrator login is stored encrypted for Group Policy changes.' : 'Setup finished. The administrator password was not stored.') : 'Setup stopped at a failed step (see below). Fix it and run it again; finished steps are repeated safely.');
        });
    }

    /** Unlock per session: checks the Administrator password against the domain and keeps it in this session for a few minutes. */
    public function unlock(Request $request, GpoLdapWriter $writer, GpoSessionUnlock $unlock, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['admin_password' => ['required', 'string', 'max:512']]);
        $instance = $this->availability->instance();
        if ($instance === null || ! $this->availability->perSessionUnlock()) {
            return back()->withErrors(['gpo' => 'This connection stores its Group Policy login, so there is nothing to unlock.']);
        }
        try {
            $writer->verifyLogin($data['admin_password']);
        } catch (RuntimeException $e) {
            $audit->log('gpo.unlock.failed', 'connector_instance', (string) $instance->id, null, ['reason' => 'refused'], $request->user()?->id);

            return back()->withErrors(['gpo' => 'The domain controller refused that password. Group Policy stays locked.']);
        }
        $unlock->put($data['admin_password'], (string) $instance->id);
        $this->availability->forgetChecks();
        $audit->log('gpo.unlock', 'connector_instance', (string) $instance->id, null, ['minutes' => $unlock->minutes()], $request->user()?->id);

        return back()->with('status', 'Group Policy changes are unlocked for '.$unlock->minutes().' minutes in this session. The password is not stored.');
    }

    public function lock(Request $request, GpoSessionUnlock $unlock, AuditLogger $audit): RedirectResponse
    {
        $unlock->forget();
        $audit->log('gpo.lock', 'connector_instance', (string) $this->availability->instance()?->id, null, null, $request->user()?->id);

        return back()->with('status', 'Group Policy changes are locked again.');
    }

    /** Switches to unlock per session: removes the stored Administrator password. */
    public function forgetStored(Request $request): RedirectResponse
    {
        abort_unless($this->canSetup($request), 403);
        if (trim((string) $request->input('confirm')) !== 'FORGET') {
            return back()->withErrors(['confirm' => 'Type FORGET to remove the stored password.']);
        }

        return $this->attempt(function () use ($request) {
            $this->setup->forgetStoredAdminPassword($request->user()?->id);

            return back()->with('status', 'The stored Administrator password was removed. Unlock Group Policy changes with it per session from now on.');
        });
    }

    private function canSetup(Request $request): bool
    {
        $user = $request->user();

        return (bool) ($user?->hasPermission('gpo.manage') && $user->hasPermission('settings.manage'));
    }
}
