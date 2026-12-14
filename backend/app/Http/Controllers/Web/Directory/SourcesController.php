<?php

namespace App\Http\Controllers\Web\Directory;

use App\Models\ConnectorInstance;
use App\Services\AuditLogger;
use App\Services\Identity\IdentitySettings;
use App\Services\Identity\Sync\LdapSyncService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Directory sources: the LDAP / OIDC integrations as seen from the directory (status, preview, sync now) and the identity
 * policy switches. The connectors themselves are configured under Settings > Integrations.
 */
class SourcesController extends DirectoryController
{
    public function index(Request $request, LdapSyncService $sync, IdentitySettings $settings): View
    {
        $instances = ConnectorInstance::query()->withoutGlobalScopes()->whereIn('connector', ['ldap', 'oidc'])->orderBy('name')->get();

        return view('admin.directory.sources', [
            'instances' => $instances,
            'last' => $instances->where('connector', 'ldap')->mapWithKeys(fn ($i) => [$i->id => $sync->lastReport($i)]),
            'preview' => $instances->where('connector', 'ldap')->mapWithKeys(fn ($i) => [$i->id => $sync->lastReport($i, true)]),
            'callbackUrl' => route('admin.sso.callback'),
            'policy' => [
                'local_login' => $settings->bool('auth.local_login_enabled'),
                'max_minutes' => $settings->int('identity.access.max_minutes'),
                'rotate_after_reveal_minutes' => $settings->int('identity.laps.rotate_after_reveal_minutes'),
            ],
            'canManage' => true,
            'isPlatformAdmin' => $request->user()->hasPermission('platform.admin'),
        ]);
    }

    public function sync(Request $request, string $instance, LdapSyncService $sync): RedirectResponse
    {
        $row = ConnectorInstance::query()->withoutGlobalScopes()->where('connector', 'ldap')->findOrFail($instance);
        $mode = (string) $request->input('mode', 'preview');
        abort_unless(in_array($mode, ['preview', 'run', 'force'], true), 422);
        $report = $sync->run($row, $mode === 'preview', $mode === 'force', $request->user()->id);
        if ($report['aborted'] !== null) {
            return back()->withErrors(['directory' => 'Nothing was changed. '.$report['aborted']]);
        }

        return back()->with('status', $mode === 'preview' ? 'Preview ready (nothing was changed). See "What a sync would change" below.' : 'Synchronized.');
    }

    public function policy(Request $request, IdentitySettings $settings, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'local_login' => ['nullable', 'boolean'],
            'max_minutes' => ['required', 'integer', 'min:5', 'max:1440'], 'rotate_after_reveal_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
        ], [], ['max_minutes' => trans('validation.labels.field_max_minutes'), 'rotate_after_reveal_minutes' => trans('validation.labels.field_rotate_after_reveal')]);
        $isPlatformAdmin = $request->user()->hasPermission('platform.admin');
        $before = ['local_login' => $settings->bool('auth.local_login_enabled')];
        $settings->set('identity.access.max_minutes', (int) $data['max_minutes']);
        $settings->set('identity.laps.rotate_after_reveal_minutes', (int) $data['rotate_after_reveal_minutes']);
        // Turning off local sign-in is a platform-level decision.
        if ($isPlatformAdmin) {
            $settings->set('auth.local_login_enabled', (bool) ($data['local_login'] ?? false));
        }
        $audit->log('identity.policy.updated', 'platform_setting', 'identity', $before, $data + ['platform_changes_applied' => $isPlatformAdmin], $request->user()->id);

        return back()->with('status', $isPlatformAdmin ? 'Policy saved.' : 'Saved. Local sign-in can only be changed by a platform administrator.');
    }
}
