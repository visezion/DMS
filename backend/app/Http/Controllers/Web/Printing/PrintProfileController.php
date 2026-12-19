<?php

namespace App\Http\Controllers\Web\Printing;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Printing\PrintCapture;
use App\Models\Printing\PrintDeviceState;
use App\Models\Printing\Printer;
use App\Models\Printing\PrintProfile;
use App\Models\Printing\PrintProfileAssignment;
use App\Models\Printing\PrintProfilePrinter;
use App\Models\Printing\PrintTicket;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Printing\PrintCaptureService;
use App\Services\Printing\PrintingFieldLabels;
use App\Services\Printing\PrinterService;
use App\Services\Printing\PrintProfileService;
use App\Services\Printing\PrintProfileTransfer;
use App\Services\Printing\PrintSettings;
use App\Services\Printing\PrintSyncService;
use App\Services\Printing\PrintTicketXml;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Print profiles: printers with their settings, a default printer and the PaperCut client choice, given to groups and PCs.
 * All writes go through PrintProfileService (and PrinterService for "add printer by address"). Giving a profile to a group or
 * deleting a profile that reaches more than BIG_REACH PCs asks for the admin password again.
 */
class PrintProfileController extends Controller
{
    public const BIG_REACH = 25;

    /** Conflicts are worked out on a sample of the profile's PCs, so the page stays fast with thousands of PCs. */
    private const CONFLICT_SAMPLE = 30;

    public function __construct(
        private readonly PrintProfileService $profiles,
        private readonly PrinterService $printers,
        private readonly PrintSyncService $sync,
    ) {
    }

    public function index(Request $request): View
    {
        $profiles = PrintProfile::query()->orderByDesc('priority')->orderBy('name')->get();
        $printerCounts = PrintProfilePrinter::query()->selectRaw('profile_id, count(*) as c')->groupBy('profile_id')->pluck('c', 'profile_id');
        $assignments = PrintProfileAssignment::query()->get()->groupBy('profile_id');
        $reach = [];
        foreach ($profiles as $p) {
            $reach[(string) $p->id] = count($this->sync->devicesForProfile($p));
        }

        return view('admin.printing.profiles.index', [
            'profiles' => $profiles, 'printerCounts' => $printerCounts, 'assignments' => $assignments, 'reach' => $reach,
            'can' => $this->can($request), 'importPlan' => $request->session()->get('print_profile_import_plan'),
            'ticketList' => $this->profiles->ticketList(),
        ]);
    }

    public function create(Request $request): View
    {
        return view('admin.printing.profiles.form', $this->formData(new PrintProfile(['priority' => 50, 'enabled' => true, 'default_printer_mode' => 'none', 'papercut_mode' => 'inherit']), $request));
    }

    public function store(Request $request): RedirectResponse
    {
        $profile = $this->profiles->create($this->input($request), $request->user()?->id);

        return redirect()->route('admin.printing.profiles.show', ['profileId' => $profile->id])->with('status', 'Print profile saved. Choose below which groups and PCs get it.');
    }

    public function show(string $profileId, Request $request): View
    {
        $profile = PrintProfile::query()->findOrFail($profileId);
        $assignments = PrintProfileAssignment::query()->where('profile_id', $profile->id)->get();
        $deviceIds = $this->sync->devicesForProfile($profile);
        $profilePrinterIds = PrintProfilePrinter::query()->where('profile_id', $profile->id)->pluck('printer_id')->all();
        $states = PrintDeviceState::query()->whereIn('device_id', array_slice($deviceIds, 0, 500))->whereIn('printer_id', $profilePrinterIds)->get();
        $hostnames = Device::query()->whereIn('id', array_slice($deviceIds, 0, 500))->pluck('hostname', 'id');

        return view('admin.printing.profiles.form', array_merge($this->formData($profile, $request), [
            'assignments' => $assignments,
            'targetNames' => [
                'device' => Device::query()->whereIn('id', $assignments->where('target_type', 'device')->pluck('target_id')->all())->pluck('hostname', 'id'),
                'group' => DeviceGroup::query()->whereIn('id', $assignments->where('target_type', 'group')->pluck('target_id')->all())->pluck('name', 'id'),
            ],
            'allGroups' => DeviceGroup::query()->whereNotIn('id', $assignments->where('target_type', 'group')->pluck('target_id')->all())->orderBy('name')->limit(300)->get(['id', 'name']),
            'allDevices' => Device::query()->whereNotIn('id', $assignments->where('target_type', 'device')->pluck('target_id')->all())->orderBy('hostname')->limit(500)->get(['id', 'hostname']),
            'reach' => count($deviceIds),
            'states' => $states,
            'hostnames' => $hostnames,
            'conflicts' => $this->conflictsFor($profile, array_slice($deviceIds, 0, self::CONFLICT_SAMPLE)),
            'bigReach' => self::BIG_REACH,
        ]));
    }

    public function update(string $profileId, Request $request): RedirectResponse
    {
        $profile = PrintProfile::query()->findOrFail($profileId);
        $this->profiles->update($profile, $this->input($request), $request->user()?->id);

        return back()->with('status', 'Print profile saved. The PCs that have it get the change at their next check-in.');
    }

    public function destroy(string $profileId, Request $request): RedirectResponse
    {
        $profile = PrintProfile::query()->findOrFail($profileId);
        if ($this->profiles->affectedCount($profile) > self::BIG_REACH) {
            $this->requirePassword($request, 'profile_delete');
        }
        $count = $this->profiles->delete($profile, $request->user()?->id);

        return redirect()->route('admin.printing.profiles.index')->with('status', $count > 0 ? 'Print profile deleted. '.$count.' PC(s) lose what only this profile gave them, at their next sync.' : 'Print profile deleted.');
    }

    public function duplicate(string $profileId, Request $request): RedirectResponse
    {
        $copy = $this->profiles->duplicate(PrintProfile::query()->findOrFail($profileId), $request->user()?->id);

        return redirect()->route('admin.printing.profiles.show', ['profileId' => $copy->id])->with('status', 'Copy made. It is turned off and given to nobody until you change that.');
    }

    public function assign(string $profileId, Request $request): RedirectResponse
    {
        $profile = PrintProfile::query()->findOrFail($profileId);
        $data = $request->validate(['target_type' => ['required', 'in:device,group'], 'target_id' => ['required', 'uuid']]);
        if ($data['target_type'] === 'group' && count($this->sync->devicesForGroup((string) $data['target_id'])) > self::BIG_REACH) {
            $this->requirePassword($request, 'profile_assign');
        }
        $this->profiles->assign($profile, (string) $data['target_type'], (string) $data['target_id'], $request->user()?->id);

        return back()->with('status', 'Print profile given. The PCs get it at their next check-in.');
    }

    /** Give a profile chosen in a form (the group page's quick assign) to a group or PC. */
    public function assignPicked(Request $request): RedirectResponse
    {
        $data = $request->validate(['profile_id' => ['required', 'uuid']]);

        return $this->assign((string) $data['profile_id'], $request);
    }

    public function unassign(string $profileId, string $assignmentId, Request $request): RedirectResponse
    {
        $count = $this->profiles->unassign(PrintProfile::query()->findOrFail($profileId), $assignmentId, $request->user()?->id);

        return back()->with('status', 'Removed. '.$count.' PC(s) lose what only this profile gave them, at their next sync.');
    }

    public function export(string $profileId, Request $request, PrintProfileTransfer $transfer): Response
    {
        $profile = PrintProfile::query()->findOrFail($profileId);
        $doc = $transfer->export($profile, $request->user()?->id);
        $file = 'print-profile-'.(Str::slug((string) $profile->name) ?: 'profile').'.json';

        return response()->streamDownload(function () use ($doc): void {
            echo json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }, $file, ['Content-Type' => 'application/json']);
    }

    public function importPreview(Request $request, PrintProfileTransfer $transfer): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:2048']], [], PrintingFieldLabels::translate(['file' => 'profile file']));
        // A new upload replaces whatever an earlier preview left in the session.
        $request->session()->forget(['print_profile_import', 'print_profile_import_plan']);
        $json = (string) file_get_contents((string) $request->file('file')?->getRealPath());
        try {
            $plan = $transfer->plan($json);
        } catch (ValidationException $e) {
            // The file is not a print profile file: shown as a failed preview with the real reason, once (it is not kept for later pages).
            $plan = ['profile_name' => '', 'printers' => [], 'errors' => array_values(array_unique(array_merge(...array_values($e->errors()))))];
        }
        $status = $plan['errors'] === [] ? 'Check what the import will do, then confirm.' : 'This file cannot be imported yet. See why below.';
        if ($plan['errors'] === []) {
            $request->session()->put('print_profile_import', $json);
            $request->session()->put('print_profile_import_plan', $plan);

            return redirect()->route('admin.printing.profiles.index')->with('status', $status);
        }

        // An error, not a success: the banner is in error colors and lists the reasons (they are also in the import panel below).
        return redirect()->route('admin.printing.profiles.index')->with('printing_error', $status)->with('printing_error_detail', array_slice($plan['errors'], 0, 5))->with('print_profile_import_plan', $plan);
    }

    public function import(Request $request, PrintProfileTransfer $transfer): RedirectResponse
    {
        $json = (string) $request->session()->pull('print_profile_import', '');
        $request->session()->forget('print_profile_import_plan');
        if ($json === '' || $request->input('action') === 'cancel') {
            return redirect()->route('admin.printing.profiles.index')->with('status', 'Import canceled.');
        }
        $profile = $transfer->import($json, $request->user()?->id);

        return redirect()->route('admin.printing.profiles.show', ['profileId' => $profile->id])->with('status', 'Print profile imported. It is turned off and given to nobody: check it, then turn it on and choose who gets it.');
    }

    public function quickAddPrinter(Request $request): RedirectResponse
    {
        $data = $request->validate(['address' => ['required', 'string', 'max:450'], 'printer_name' => ['nullable', 'string', 'max:64']], [], PrintingFieldLabels::translate(['address' => 'printer address', 'printer_name' => 'printer name on the PCs']));
        $printer = $this->printers->createFromAddress((string) $data['address'], $data['printer_name'] ?? null, $request->user()?->id);

        return back()->with('status', 'Printer "'.$printer->name.'" is ready. Tick it to add it to the profile.')->with('print_profile_new_printer', (string) $printer->id);
    }

    public function uploadTicket(Request $request, AuditLogger $audit): RedirectResponse
    {
        $request->validate(['ticket' => ['required', 'file', 'max:256'], 'ticket_name' => ['nullable', 'string', 'max:80']], [], PrintingFieldLabels::translate(['ticket' => 'PrintTicket file', 'ticket_name' => 'PrintTicket name']));
        try {
            $xml = PrintTicketXml::clean((string) file_get_contents((string) $request->file('ticket')?->getRealPath()));
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['ticket' => $e->getMessage()]);
        }
        $name = trim((string) $request->input('ticket_name')) ?: mb_substr(pathinfo((string) $request->file('ticket')?->getClientOriginalName(), PATHINFO_FILENAME) ?: 'Uploaded settings', 0, 80);
        $ticket = PrintTicket::query()->create(['id' => (string) Str::uuid(), 'name' => $name, 'source' => 'upload', 'xml' => $xml, 'sha256' => hash('sha256', $xml), 'created_by' => $request->user()?->id]);
        $audit->log('printing.ticket.uploaded', 'print_ticket', (string) $ticket->id, null, ['name' => $name, 'sha256' => $ticket->sha256, 'bytes' => strlen($xml)], $request->user()?->id);

        return back()->with('status', 'PrintTicket "'.$name.'" uploaded. Choose it under Advanced for a printer.');
    }

    public function deleteTicket(string $ticketId, Request $request): RedirectResponse
    {
        $ticket = PrintTicket::query()->findOrFail($ticketId);
        $name = (string) $ticket->name;
        $this->profiles->deleteTicket($ticket, $request->user()?->id);

        return back()->with('status', 'PrintTicket "'.$name.'" deleted.');
    }

    public function capture(Request $request, PrintCaptureService $captures): RedirectResponse
    {
        $data = $request->validate(['device_id' => ['required', 'uuid'], 'printer_name' => ['required', 'string', 'max:200']], [], PrintingFieldLabels::translate(['device_id' => 'PC to read from', 'printer_name' => 'printer']));
        $device = Device::query()->find($data['device_id']);
        if ($device === null) {
            throw ValidationException::withMessages(['device_id' => 'That computer was not found.']);
        }
        $captures->request($device, (string) $data['printer_name'], $request->user()?->id);

        return back()->with('status', 'Asked "'.$device->hostname.'" to read the options of "'.$data['printer_name'].'". This takes about a minute when the PC is online: reload this page to see them.');
    }

    /** @return array<string,mixed> */
    private function formData(PrintProfile $profile, Request $request): array
    {
        $rows = $profile->exists ? PrintProfilePrinter::query()->where('profile_id', $profile->id)->get()->keyBy(fn ($r) => (string) $r->printer_id) : collect();
        $printers = Printer::query()->orderBy('name')->limit(300)->get();
        $captures = PrintCapture::query()->where('status', '!=', 'failed')->orderByDesc('created_at')->limit(200)->get();
        $byName = [];
        // The newest finished capture of each printer wins; a capture still waiting is shown only when none has finished yet.
        foreach ($captures as $c) {
            $current = $byName[$c->printer_name] ?? null;
            if ($current === null || ($current->status !== 'done' && $c->status === 'done')) {
                $byName[$c->printer_name] = $c;
            }
        }
        $captureFor = [];
        foreach ($printers as $p) {
            $captureFor[(string) $p->id] = $byName[$p->name] ?? null;
        }
        $deviceNames = Device::query()->whereIn('id', $captures->pluck('device_id')->unique()->all())->pluck('hostname', 'id');
        $captureDevices = Device::query()->orderBy('hostname')->limit(300)->get(['id', 'hostname', 'tags', 'agent_version']);

        return [
            'profile' => $profile,
            'rows' => $rows,
            'printers' => $printers,
            'captureFor' => $captureFor,
            'recentCaptures' => $captures->take(10),
            'captureDeviceNames' => $deviceNames,
            'captureDevices' => $captureDevices->map(fn (Device $d) => [
                'id' => (string) $d->id, 'hostname' => (string) $d->hostname,
                'printers' => collect((array) data_get($d->tags, 'inventory.printers.printers', []))->pluck('name')->filter(fn ($n) => is_string($n) && PrintCaptureService::validPrinterName($n))->values()->take(50)->all(),
            ])->all(),
            'tickets' => PrintTicket::query()->orderByDesc('created_at')->limit(200)->get(['id', 'name', 'source', 'created_at']),
            'newPrinterId' => (string) $request->session()->get('print_profile_new_printer', ''),
            'presets' => PrintSettings::PRESETS,
            'can' => $this->can($request),
            'assignments' => collect(),
            'states' => collect(),
            'conflicts' => [],
            'reach' => 0,
        ];
    }

    /** @return array<string,mixed> the form turned into the PrintProfileService input */
    private function input(Request $request): array
    {
        $printers = [];
        foreach ((array) $request->input('printers', []) as $printerId => $row) {
            if (! is_array($row) || ! in_array($row['include'] ?? null, ['1', 1, true, 'on'], true)) {
                continue;
            }
            $settings = is_array($row['settings'] ?? null) ? $row['settings'] : [];
            $vendor = [];
            // Vendor options come as a list of {feature, option} ("ns|name" each): a namespace has dots and brackets that would
            // break field names, so the feature is a hidden value instead of a key.
            foreach ((array) ($settings['vendor'] ?? []) as $pair) {
                $feature = is_array($pair) ? ($pair['feature'] ?? null) : null;
                $option = is_array($pair) ? ($pair['option'] ?? null) : null;
                if (is_string($option) && $option !== '' && is_string($feature) && $feature !== '') {
                    $vendor[] = ['feature' => PrintSettings::ref($feature) ?? $feature, 'option' => PrintSettings::ref($option) ?? $option];
                }
            }
            unset($settings['vendor']);
            $settings = array_filter($settings, fn ($v) => $v !== null && $v !== '');
            if ($vendor !== []) {
                $settings['vendor'] = $vendor;
            }
            $printers[] = ['printer_id' => (string) $printerId, 'settings' => $settings, 'print_ticket_id' => (string) ($row['print_ticket_id'] ?? '')];
        }

        return [
            'name' => $request->input('name'),
            'description' => $request->input('description'),
            'priority' => $request->input('priority', 50),
            'enabled' => $request->boolean('enabled'),
            'printers' => $printers,
            'default_printer_id' => $request->input('default_printer_id'),
            'default_printer_mode' => $request->input('default_printer_mode', 'none'),
            'papercut_mode' => $request->input('papercut_mode', 'inherit'),
            'papercut_server' => ['host' => $request->input('papercut_host'), 'port' => $request->input('papercut_port')],
        ];
    }

    /**
     * Where this profile loses against another profile on some of its PCs (bounded sample of PCs).
     *
     * @param  list<string>  $deviceIds
     * @return list<array{kind:string,subject:string,winner:string,reason:string,count:int}>
     */
    private function conflictsFor(PrintProfile $profile, array $deviceIds): array
    {
        $resolver = app(\App\Services\Printing\PrintProfileResolver::class);
        $out = [];
        foreach (Device::query()->whereIn('id', $deviceIds)->get() as $device) {
            foreach ($resolver->forDevice($device)['conflicts'] as $c) {
                if ($c['loser'] !== $profile->name) {
                    continue;
                }
                $key = $c['kind'].'|'.$c['subject'].'|'.$c['winner'].'|'.$c['reason'];
                $out[$key] ??= ['kind' => $c['kind'], 'subject' => $c['subject'], 'winner' => $c['winner'], 'reason' => $c['reason'], 'count' => 0];
                $out[$key]['count']++;
            }
        }

        return array_values($out);
    }

    private function requirePassword(Request $request, string $field): void
    {
        $password = (string) $request->input('admin_password', '');
        $user = $request->user();
        if ($password === '' || ! $user instanceof User || ! Hash::check($password, (string) $user->password)) {
            throw ValidationException::withMessages([$field => 'This reaches more than '.self::BIG_REACH.' PCs. Type your password to confirm.']);
        }
    }

    /** @return array<string,bool> */
    private function can(Request $request): array
    {
        $u = $request->user();

        return [
            'manage' => $u instanceof User && $u->hasPermission('printing.manage'),
            'deploy' => $u instanceof User && $u->hasPermission('printing.deploy'),
        ];
    }
}
