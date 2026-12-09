<?php

namespace App\Http\Controllers\Web\Printing;

use App\Http\Controllers\Controller;
use App\Models\ConnectorInstance;
use App\Services\AuditLogger;
use App\Services\Printing\PaperCutStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The PaperCut card of the Printing overview: refresh the cached status and check that a username exists (read only). */
class PrintingPapercutController extends Controller
{
    public function refresh(Request $request, PaperCutStatus $status): RedirectResponse
    {
        $instance = ConnectorInstance::query()->where('connector', 'papercut')->first();
        if ($instance === null) {
            return back()->with('printing_error', 'PaperCut is not connected yet.');
        }
        if (! $instance->enabled) {
            return back()->with('printing_error', 'The PaperCut connection is turned off. Turn it on first.');
        }
        $result = $status->refresh($instance);

        return back()->with($result['ok'] ? 'status' : 'printing_error', $result['ok'] ? 'PaperCut status refreshed.' : 'PaperCut did not answer. See the status card.');
    }

    public function checkUser(Request $request, PaperCutStatus $status, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['username' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9._@-]{0,63}$/']]);
        $instance = ConnectorInstance::firstEnabled('papercut');
        if ($instance === null) {
            return back()->with('printing_error', 'PaperCut is not connected or is turned off.');
        }
        $exists = $status->usernameCheck($data['username'], $instance);
        $audit->log('printing.papercut.user_checked', 'connector_instance', (string) $instance->id, null, ['username' => $data['username'], 'result' => $exists === null ? 'unknown' : ($exists ? 'found' : 'not_found')], $request->user()?->id);
        if ($exists === null) {
            return back()->with('printing_error', 'PaperCut could not be asked. Check the connection.')->withInput();
        }

        return back()->with('papercut_check', ['username' => $data['username'], 'exists' => $exists]);
    }
}
