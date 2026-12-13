<?php

namespace App\Http\Controllers\Web\Printing;

use App\Http\Controllers\Controller;
use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\Printing\Printer;
use App\Models\Printing\PrinterAssignment;
use App\Models\User;
use App\Services\Printing\PrinterService;
use App\Services\Printing\PrintingFieldLabels;
use App\Services\Printing\PrintingRules;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The printer list, the create/edit form and who gets each printer. All writes go through PrinterService. */
class PrinterController extends Controller
{
    /** Groups offered in a group dropdown; a note says when an organization has more. */
    public const GROUP_PICKER_LIMIT = 2000;

    public function __construct(private readonly PrinterService $printers)
    {
    }

    public function index(Request $request): View
    {
        $rows = Printer::query()->orderBy('name')->get();
        $servers = ConnectorInstance::query()->whereIn('id', $rows->pluck('connector_instance_id')->filter()->all())->pluck('name', 'id');
        $assignments = PrinterAssignment::query()->whereIn('printer_id', $rows->pluck('id')->all())->get(['printer_id', 'target_type', 'target_id']);
        $counts = $assignments->groupBy('printer_id')->map->count();
        $groupNames = DeviceGroup::query()->whereIn('id', $assignments->where('target_type', 'group')->pluck('target_id')->unique()->all())->pluck('name', 'id');
        $deviceNames = Device::query()->whereIn('id', $assignments->where('target_type', 'device')->pluck('target_id')->unique()->all())->pluck('hostname', 'id');
        // The names of the groups and PCs each printer goes to (the table shows three and "and N more").
        $targets = $assignments->groupBy('printer_id')->map(fn ($g) => $g->map(fn ($a) => $a->target_type === 'group' ? ($groupNames[$a->target_id] ?? null) : ($deviceNames[$a->target_id] ?? null))->filter()->sort()->values()->all())->all();

        return view('admin.printing.printers.index', [
            'printers' => $rows, 'servers' => $servers, 'counts' => $counts, 'targets' => $targets, 'can' => $this->can($request),
            'profilesBy' => $this->printers->profilesUsing($rows->pluck('id')->map(fn ($id) => (string) $id)->all()),
            'allGroups' => DeviceGroup::query()->orderBy('name')->limit(self::GROUP_PICKER_LIMIT)->get(['id', 'name']),
            'groupsTotal' => DeviceGroup::query()->count(),
            'bigReach' => PrinterService::BIG_REACH,
            'highlight' => array_map('strval', (array) session('printers_new', [])),
        ]);
    }

    /** "Paste a printer address" on the Printers page: the same parser as the profile page's quick add. */
    public function addByAddress(Request $request): RedirectResponse
    {
        $data = $request->validate(['address' => ['required', 'string', 'max:450'], 'printer_name' => ['nullable', 'string', 'max:64']], [], PrintingFieldLabels::translate(['address' => 'printer address', 'printer_name' => 'printer name on the PCs']));
        $printer = $this->printers->createFromAddress((string) $data['address'], $data['printer_name'] ?? null, $request->user()?->id);

        return redirect()->to(route('admin.printing.printers.edit', ['printerId' => $printer->id]).'#who-gets-it')
            ->with('status', 'Printer "'.$printer->name.'" is ready. Choose who gets it below.');
    }

    /** Several printers to one group at once, through PrinterService::assign (audit, sync and duplicate checks as for one printer). */
    public function assignBulk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'printer_ids' => ['required', 'array', 'min:1', 'max:200'], 'printer_ids.*' => ['uuid'],
            'group_id' => ['required', 'uuid'], 'admin_password' => ['nullable', 'string', 'max:255'],
        ], ['printer_ids.required' => 'Tick at least one printer first.', 'group_id.required' => 'Choose a group.']);
        $this->printers->confirmReach((string) $data['group_id'], (string) ($data['admin_password'] ?? ''), $request->user(), 'admin_password');
        $found = Printer::query()->whereIn('id', array_values(array_unique($data['printer_ids'])))->orderBy('name')->get();
        $result = $this->printers->assignMany($found, (string) $data['group_id'], $request->user()?->id);

        return back()->with('status', self::givenText($result));
    }

    /** @param array{given:int,skipped:int,group:string} $r */
    public static function givenText(array $r): string
    {
        $text = $r['given'].' printer(s) given to "'.$r['group'].'".';
        if ($r['skipped'] > 0) {
            $text .= ' '.$r['skipped'].' skipped: the group already gets them.';
        }

        return $text.' PCs that are on get them at their next check-in.';
    }

    public function create(): View
    {
        return view('admin.printing.printers.form', $this->formData(new Printer(['kind' => 'ipp', 'enabled' => true, 'port' => 9100, 'protocol' => 'raw'])));
    }

    public function store(Request $request): RedirectResponse
    {
        $printer = $this->printers->create($this->input($request), $request->user()?->id);

        return redirect()->route('admin.printing.printers.edit', ['printerId' => $printer->id])->with('status', 'Printer saved. Choose who gets it below.');
    }

    public function edit(string $printerId, Request $request): View
    {
        $printer = Printer::query()->findOrFail($printerId);
        $assignments = PrinterAssignment::query()->where('printer_id', $printer->id)->get();
        $devices = Device::query()->whereIn('id', $assignments->where('target_type', 'device')->pluck('target_id')->all())->pluck('hostname', 'id');
        $groups = DeviceGroup::query()->whereIn('id', $assignments->where('target_type', 'group')->pluck('target_id')->all())->pluck('name', 'id');

        return view('admin.printing.printers.form', array_merge($this->formData($printer), [
            'assignments' => $assignments,
            'targetNames' => ['device' => $devices, 'group' => $groups],
            'allDevices' => Device::query()->whereNotIn('id', $assignments->where('target_type', 'device')->pluck('target_id')->all())->orderBy('hostname')->limit(500)->get(['id', 'hostname']),
            'allGroups' => DeviceGroup::query()->whereNotIn('id', $assignments->where('target_type', 'group')->pluck('target_id')->all())->orderBy('name')->limit(self::GROUP_PICKER_LIMIT)->get(['id', 'name']),
            'affected' => $this->printers->affectedCount($printer),
            'profilesUsing' => $this->printers->profilesUsing([(string) $printer->id])[(string) $printer->id] ?? [],
            'blocked' => $this->printers->blockedCount($printer),
            'can' => $this->can($request),
        ]));
    }

    public function update(string $printerId, Request $request): RedirectResponse
    {
        $printer = Printer::query()->findOrFail($printerId);
        $this->printers->update($printer, $this->input($request), $request->user()?->id);

        return back()->with('status', 'Printer saved.');
    }

    public function destroy(string $printerId, Request $request): RedirectResponse
    {
        $printer = Printer::query()->findOrFail($printerId);
        // Read before the delete: afterwards the printer no longer belongs to any profile.
        $emptied = collect($this->printers->profilesUsing([(string) $printer->id])[(string) $printer->id] ?? [])->filter(fn (array $p) => $p['printers'] <= 1)->pluck('name')->all();
        $count = $this->printers->delete($printer, $request->user()?->id);
        $text = $count > 0 ? 'Printer deleted. It is removed from '.$count.' PC(s) at their next check-in.' : 'Printer deleted.';
        if ($emptied !== []) {
            $text .= ' These print profiles now have no printers: "'.str_replace('"', "'", implode(', ', array_slice($emptied, 0, 5))).'".';
        }

        return redirect()->route('admin.printing.printers.index')->with('status', $text);
    }

    public function assign(string $printerId, Request $request): RedirectResponse
    {
        $printer = Printer::query()->findOrFail($printerId);
        $data = $request->validate(['target_type' => ['required', 'in:device,group'], 'target_id' => ['required', 'string', 'max:64']]);
        $assignment = $this->printers->assign($printer, $data['target_type'], $data['target_id'], $request->user()?->id);
        if (! $assignment->wasRecentlyCreated) {
            return back()->with('status', 'This printer was already assigned there. Nothing changed.');
        }

        return back()->with('status', 'Printer assigned. PCs that are on get it at their next check-in (about a minute).');
    }

    public function unassign(string $printerId, string $assignmentId, Request $request): RedirectResponse
    {
        $printer = Printer::query()->findOrFail($printerId);
        $this->printers->unassign($printer, $assignmentId, $request->user()?->id);

        return back()->with('status', 'Assignment removed. DMS removes the printer from those PCs at their next check-in.');
    }

    /** @return array<string,mixed> */
    private function input(Request $request): array
    {
        $in = $request->only(['name', 'kind', 'connector_instance_id', 'queue_name', 'ipp_url', 'host', 'port', 'protocol', 'lpr_queue', 'driver_name', 'driver_package_version_id', 'location', 'comment']);
        $in['enabled'] = $request->boolean('enabled');
        foreach ($in as $k => $v) {
            if (! is_scalar($v) && $v !== null) {
                unset($in[$k]); // arrays and objects are never a valid field value
            }
        }

        return $in;
    }

    /** @return array<string,mixed> */
    private function formData(Printer $printer): array
    {
        $versions = PackageVersion::query()->orderByDesc('created_at')->limit(300)->get(['id', 'package_id', 'version']);
        $names = PackageModel::query()->whereIn('id', $versions->pluck('package_id')->unique()->all())->pluck('name', 'id');

        return [
            'printer' => $printer,
            'cupsServers' => ConnectorInstance::query()->where('connector', 'cups')->orderBy('name')->get(['id', 'name']),
            'smbServers' => ConnectorInstance::query()->where('connector', 'smb_print_server')->orderBy('name')->get(['id', 'name']),
            'serverBases' => $this->serverBases(),
            'queueServers' => $this->queueServers(),
            'packageVersions' => $versions->map(fn ($v) => ['id' => (string) $v->id, 'label' => ($names[$v->package_id] ?? 'Package').' '.$v->version])->all(),
            'assignments' => collect(),
            'targetNames' => ['device' => collect(), 'group' => collect()],
            'allDevices' => collect(),
            'allGroups' => collect(),
            'affected' => 0,
            'blocked' => 0,
            'can' => ['manage' => true, 'deploy' => false, 'integrations' => false],
        ];
    }

    /** The print servers DMS can list queues for, with the queue names read lately (cache only: no SSH call while the page renders). @return array<string,list<string>> */
    private function queueServers(): array
    {
        $out = [];
        foreach (ConnectorInstance::query()->whereIn('connector', ['cups', 'smb_print_server'])->get() as $i) {
            if (PrinterService::queueReason($i) === 'ok') {
                $out[(string) $i->id] = PrinterService::cachedQueueNames((string) $i->id);
            }
        }

        return $out;
    }

    /** What the PC would receive per print server (address prefix of an IPP queue, SMB prefix), for the live preview in the form. @return array<string,array{ipp:string,smb:string}> */
    private function serverBases(): array
    {
        $out = [];
        foreach (ConnectorInstance::query()->whereIn('connector', ['cups', 'smb_print_server'])->get() as $i) {
            $host = trim((string) ($i->config['host'] ?? ''));
            if (! PrintingRules::host($host)) {
                continue;
            }
            $tls = array_key_exists('use_tls', (array) $i->config) ? (bool) $i->config['use_tls'] : true;
            $out[(string) $i->id] = ['ipp' => ($tls ? 'ipps' : 'ipp').'://'.$host.':'.(int) ($i->config['ipp_port'] ?? 631).'/printers/', 'smb' => '\\\\'.$host.'\\'];
        }

        return $out;
    }

    /** @return array<string,bool> */
    private function can(Request $request): array
    {
        $u = $request->user();

        return [
            'manage' => $u instanceof User && $u->hasPermission('printing.manage'),
            'deploy' => $u instanceof User && $u->hasPermission('printing.deploy'),
            'integrations' => $u instanceof User && $u->hasPermission('settings.manage'),
        ];
    }
}
