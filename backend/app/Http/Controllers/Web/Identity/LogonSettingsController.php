<?php

namespace App\Http\Controllers\Web\Identity;

use App\Http\Controllers\Web\Directory\DirectoryController;
use App\Models\ConnectorInstance;
use App\Services\AuditLogger;
use App\Services\Identity\Logon\LogonServiceManager;
use App\Services\Identity\Logon\LogonSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Windows sign-in settings: which Integrations connections to use, plus policies. No secrets exist on this page. */
class LogonSettingsController extends DirectoryController
{
    public function __construct(
        private readonly LogonSettings $settings,
        private readonly LogonServiceManager $service,
        private readonly AuditLogger $audit,
    ) {
    }

    public function index(Request $request): View
    {
        $connectors = ConnectorInstance::query()->whereIn('connector', ['ldap', 'samba_ad'])->orderBy('name')->get(['id', 'name', 'connector', 'state']);

        return view('admin.identity.logon.settings', [
            's' => $this->settings->all(),
            'ldapInstances' => $connectors->where('connector', 'ldap')->values(),
            'sambaInstances' => $connectors->where('connector', 'samba_ad')->values(),
            'serviceEnabled' => $this->service->enabled(),
            'canManage' => $request->user()->hasPermission('identity.logon.manage'),
            'canIntegrations' => $request->user()->hasPermission('settings.manage'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $values = $this->settings->validate($request->except(['_token']));
        $diff = $this->settings->set($values);
        $wantEnabled = $request->boolean('service_enabled');
        $changedService = $wantEnabled !== $this->service->enabled();
        if ($wantEnabled) {
            $this->service->enable($request->user()->id);
        } else {
            $this->service->disable($request->user()->id);
        }
        if ($diff['after'] !== []) {
            $this->audit->log('identity.logon.settings.updated', 'identity_logon_settings', 'identity.logon', $diff['before'], $diff['after'], $request->user()->id);
        }

        return back()->with('status', $diff['after'] === [] && ! $changedService ? 'Nothing changed.' : 'Windows sign-in settings saved.');
    }
}
