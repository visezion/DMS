<?php

namespace App\Http\Controllers\Web\Helpdesk;

use App\Http\Controllers\Controller;
use App\Models\Helpdesk\Ticket;
use App\Services\Assets\Settings;
use App\Services\Helpdesk\EventTicketCreator;
use App\Services\Helpdesk\HelpdeskReports;
use App\Services\Helpdesk\SlaService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Helpdesk reports (helpdesk.view) and settings: SLA targets, automatic tickets and the self-service form (helpdesk.manage). */
class HelpdeskSettingsController extends Controller
{
    public function reports(Request $request, HelpdeskReports $reports): View
    {
        $days = in_array((int) $request->query('days', 90), [7, 30, 90, 180, 365], true) ? (int) $request->query('days', 90) : 90;

        return view('admin.helpdesk.reports', ['r' => $reports->summary($days), 'days' => $days]);
    }

    public function settings(Request $request, SlaService $sla, EventTicketCreator $auto): View
    {
        $ss = Settings::get('helpdesk.self_service', ['enabled' => false, 'token_hash' => null, 'token_hint' => null]);

        return view('admin.helpdesk.settings', [
            'sla' => $sla->policies(), 'auto' => $auto->settings(),
            'selfService' => ['enabled' => (bool) $ss['enabled'], 'configured' => $ss['token_hash'] !== null, 'hint' => $ss['token_hint']],
            'newLink' => session('self_service_link'),
        ]);
    }

    public function saveSla(Request $request, SlaService $sla): RedirectResponse
    {
        $request->validate(['sla' => ['array'], 'sla.*.response_minutes' => ['nullable', 'integer', 'min:1', 'max:525600'], 'sla.*.resolve_minutes' => ['nullable', 'integer', 'min:1', 'max:525600']]);
        $sla->save((array) $request->input('sla', []));

        return back()->with('status', 'SLA targets saved. They apply to new tickets and to tickets whose priority changes.');
    }

    public function saveAuto(Request $request): RedirectResponse
    {
        $request->validate(['priority' => ['required', 'in:'.implode(',', array_keys(Ticket::PRIORITIES))]]);
        Settings::put('helpdesk.auto_tickets', [
            'enabled' => $request->boolean('enabled'), 'protection' => $request->boolean('protection'),
            'security' => $request->boolean('security'), 'patch' => $request->boolean('patch'), 'priority' => (string) $request->input('priority'),
        ]);

        return back()->with('status', 'Automatic ticket settings saved.');
    }

    public function saveSelfService(Request $request): RedirectResponse
    {
        $ss = Settings::get('helpdesk.self_service', ['enabled' => false, 'token_hash' => null, 'token_hint' => null]);
        $enabled = $request->boolean('enabled');
        $link = null;
        if ($request->boolean('rotate') || ($enabled && $ss['token_hash'] === null)) {
            $token = Str::random(40);
            $ss['token_hash'] = hash('sha256', $token);
            $ss['token_hint'] = substr($token, 0, 4).'...';
            $link = route('helpdesk.request', ['token' => $token]);
        }
        $ss['enabled'] = $enabled;
        Settings::put('helpdesk.self_service', $ss);

        return back()->with('status', 'Self-service settings saved.')->with('self_service_link', $link);
    }
}
