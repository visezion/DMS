<?php

declare(strict_types=1);

namespace App\Services\Printing;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Printing\PrintDeviceState;
use App\Models\Printing\PrintDeviceSync;
use App\Models\Printing\PrintProfile;
use App\Models\Printing\PrintProfileAssignment;
use App\Models\Printing\Printer;
use App\Models\Printing\PrinterAssignment;
use Illuminate\Support\Facades\DB;

/** Read-only numbers and rows for the Printing pages, the device panel and the group section. No secrets are read here. */
final class PrintingOverview
{
    public function __construct(private readonly PrintSyncService $sync, private readonly PrintingSettings $settings)
    {
    }

    public const STATUSES = ['idle', 'queued', 'applied', 'partial', 'failed', 'refused'];

    /** @return array<string,mixed> */
    public function summary(): array
    {
        $map = $this->statusMap();
        $byStatus = $map['by_status'];
        $refusedIds = $map['refused_ids'];
        $tooOld = $map['too_old'];
        $stored = $map['stored'];

        $show = array_slice($refusedIds, 0, 25, true);
        $hosts = Device::query()->whereIn('id', array_keys($show))->pluck('hostname', 'id');
        $list = [];
        foreach (array_keys($show) as $id) {
            $reason = isset($tooOld[$id]) ? self::AGENT_REASON : $this->reason($stored[$id] ?? null);
            $list[] = ['device_id' => (string) $id, 'hostname' => (string) ($hosts[$id] ?? ''), 'reason' => $reason, 'agent_old' => isset($tooOld[$id])];
        }

        return [
            'enabled' => $map['enabled'],
            'authority' => $this->settings->printerAuthority(),
            'printers' => Printer::query()->count(),
            'printers_enabled' => Printer::query()->where('enabled', true)->count(),
            'assignments' => PrinterAssignment::query()->count(),
            'profiles' => PrintProfile::query()->count(),
            'profile_assignments' => PrintProfileAssignment::query()->count(),
            'by_status' => $byStatus,
            'refused' => $list,
            'refused_total' => count($refusedIds),
            'agent_old_waiting' => $map['not_ready'],
            'min_agent' => PrintingRules::MIN_AGENT_VERSION,
        ];
    }

    /**
     * The PCs that have one sync status, worked out exactly like the counts of summary(), with what went wrong per PC.
     *
     * @return array{rows: list<array<string,mixed>>, total: int, by_status: array<string,int>}
     */
    public function devicesWithStatus(string $status, int $limit = 200): array
    {
        $map = $this->statusMap();
        $ids = array_keys(array_filter($map['device_status'], fn (string $s) => $s === $status));
        $total = count($ids);
        $ids = array_slice($ids, 0, $limit);
        $devices = Device::query()->whereIn('id', $ids)->get(['id', 'hostname'])->keyBy(fn ($d) => (string) $d->id);
        $syncs = PrintDeviceSync::query()->whereIn('device_id', $ids)->get(['device_id', 'last_result_at', 'updated_at'])->keyBy(fn ($s) => (string) $s->device_id);
        $problems = PrintDeviceState::query()->whereIn('device_id', $ids)->whereNotIn('status', ['installed', 'pending_logon', 'removed'])
            ->orderBy('local_name')->get(['device_id', 'local_name', 'status', 'message'])->groupBy(fn ($r) => (string) $r->device_id);

        $rows = [];
        foreach ($ids as $id) {
            $sync = $syncs[$id] ?? null;
            $rows[] = [
                'device_id' => $id,
                'hostname' => (string) ($devices[$id]->hostname ?? ''),
                'reason' => $status === 'refused' ? (isset($map['too_old'][$id]) ? self::AGENT_REASON : $this->reason($map['stored'][$id] ?? null)) : null,
                'agent_old' => isset($map['too_old'][$id]),
                'last_result_at' => $sync?->last_result_at ?? $sync?->updated_at,
                'problems' => collect($problems[$id] ?? [])->take(5)->map(fn ($p) => ['printer' => (string) $p->local_name, 'status' => (string) $p->status, 'message' => $p->message !== null ? (string) $p->message : null])->values()->all(),
            ];
        }
        usort($rows, fn ($a, $b) => strcasecmp($a['hostname'], $b['hostname']));

        return ['rows' => $rows, 'total' => $total, 'by_status' => $map['by_status']];
    }

    /**
     * One status per PC, as the overview counts it.
     *
     * @return array{enabled: bool, by_status: array<string,int>, device_status: array<string,string>, refused_ids: array<string,bool>, too_old: array<string,mixed>, stored: array<string,string>, not_ready: int}
     */
    private function statusMap(): array
    {
        $enabled = $this->settings->enabled();
        // Refusals are worked out here from the device rows too, so the numbers are right before the scheduler has run.
        $ready = app(PrintPcReadiness::class)->scan();
        // A PC with an old agent is "refused" only when something is meant for it; otherwise it is just not ready yet.
        $tooOld = $enabled ? $this->sync->onlyMeant($ready['too_old']) : [];
        $notReady = count($ready['too_old']) - count($tooOld);
        $assigned = $this->sync->assignedDeviceIds();

        $byStatus = [];
        $deviceStatus = [];
        $refusedIds = array_fill_keys(array_keys($tooOld), true);
        $stored = [];
        $seen = [];
        foreach (PrintDeviceSync::query()->get(['device_id', 'status', 'refusal', 'updated_at']) as $row) {
            $id = (string) $row->device_id;
            $seen[$id] = true;
            $status = (string) $row->status;
            if (isset($tooOld[$id])) {
                $status = 'refused';
            } elseif ($status === 'refused') {
                $why = (string) $row->refusal;
                if ($row->refusal === null || str_contains($why, 'Printing needs agent') || str_contains($why, 'does not run Windows')) {
                    $status = 'idle'; // the PC was updated since: not refused any more
                } else {
                    $refusedIds[$id] = true;
                    $stored[$id] = $why;
                }
            }
            // A PC that has no printer assigned and was never sent anything is not "waiting" for anything.
            if ($status === 'idle' && ! isset($assigned[$id])) {
                continue;
            }
            $byStatus[$status] = ($byStatus[$status] ?? 0) + 1;
            $deviceStatus[$id] = $status;
        }
        foreach (array_keys(array_diff_key($tooOld, $seen)) as $id) {
            $byStatus['refused'] = ($byStatus['refused'] ?? 0) + 1;
            $deviceStatus[(string) $id] = 'refused';
        }

        return ['enabled' => $enabled, 'by_status' => $byStatus, 'device_status' => $deviceStatus, 'refused_ids' => $refusedIds, 'too_old' => $tooOld, 'stored' => $stored, 'not_ready' => $notReady];
    }

    private const AGENT_REASON = 'The agent on this PC is too old for printing. Update it first.';

    /** One short, translatable sentence for the refusal text the sync engine stored (which names the PC). */
    public function reason(?string $refusal): ?string
    {
        if ($refusal === null || $refusal === '') {
            return null;
        }

        return match (true) {
            str_contains($refusal, 'turned off') => 'Printing is turned off for this organization.',
            str_contains($refusal, 'being removed') => 'This PC is being removed from DMS.',
            str_contains($refusal, 'does not run Windows') => 'This PC does not run Windows.',
            str_contains($refusal, 'Printing needs agent') => self::AGENT_REASON,
            default => 'DMS cannot change printers on this PC right now.',
        };
    }

    /**
     * The one status word the device page shows for the printer sync.
     */
    private function syncStatus(Device $device, mixed $sync, bool $noPrinters, ?string $refusalText): string
    {
        $status = (string) ($sync?->status ?? 'idle');

        if ($refusalText !== null && $this->sync->onlyMeant([(string) $device->id => true]) !== []) {
            return 'refused';
        }
        if (($noPrinters || $refusalText !== null) && in_array($status, ['idle', 'refused'], true)) {
            return 'nothing';
        }

        return $status === 'refused' ? 'idle' : $status;
    }

    /**
     * Everything the device page shows about printing.
     *
     * @return array<string,mixed>
     */
    public function forDevice(Device $device): array
    {
        $groupIds = DB::table('device_group_memberships')->where('device_id', $device->id)->pluck('device_group_id')->map(fn ($id) => (string) $id)->all();
        $assignments = PrinterAssignment::query()
            ->where(fn ($q) => $q->where(fn ($d) => $d->where('target_type', 'device')->where('target_id', $device->id))
                ->when($groupIds !== [], fn ($q2) => $q2->orWhere(fn ($g) => $g->where('target_type', 'group')->whereIn('target_id', $groupIds))))
            ->get();
        // The effective configuration: printers of direct assignments and of every print profile this PC gets.
        $effective = app(PrintProfileResolver::class)->forDevice($device);
        // Directly assigned printers that are turned off stay listed (as before profiles existed); the resolver only has enabled ones.
        $printers = collect($effective['printers'])->pluck('printer')->filter()
            ->concat(Printer::query()->whereIn('id', $assignments->pluck('printer_id')->unique()->all())->get())
            ->unique(fn (Printer $p) => (string) $p->id)
            ->sortBy(fn (Printer $p) => mb_strtolower((string) $p->name))->values();
        $groupNames = $groupIds === [] ? collect() : DeviceGroup::query()->whereIn('id', $groupIds)->pluck('name', 'id');
        $states = PrintDeviceState::query()->where('device_id', $device->id)->get()->keyBy('printer_id');
        $sync = PrintDeviceSync::query()->where('device_id', $device->id)->first();
        $inv = (array) data_get($device->tags, 'inventory.printers', []);
        $pnp = (array) ($inv['point_and_print'] ?? []);
        $refusalText = $this->sync->refusal($device);
        $deviceRefusal = $this->sync->deviceRefusal($device);

        return [
            'enabled' => $this->settings->enabled(),
            'printers' => $printers->map(function (Printer $p) use ($assignments, $states, $groupNames, $effective, $device) {
                $via = $assignments->where('printer_id', $p->id)->map(fn ($a) => $a->target_type === 'device' ? 'this PC' : (string) ($groupNames[$a->target_id] ?? 'a group'))->unique()->values()->all();
                $row = $effective['printers'][(string) $p->id] ?? null;
                $s = $states->get($p->id);
                // A shared printer whose name has a space is not sent to an agent that would reject it (PrintDesiredState): say why.
                $needsAgent = $p->kind === 'smb' && PrintingRules::smbShareNeedsNewerAgent((string) $p->queue_name, (string) $device->agent_version);

                return [
                    'printer' => $p, 'via' => $via,
                    'status' => $needsAgent ? 'agent_too_old' : $s?->status,
                    'message' => $needsAgent ? 'The name of this shared printer has a space. That needs agent '.PrintingRules::SMB_SPACES_MIN_AGENT_VERSION.' or newer. The other printers of this PC are not affected.' : $s?->message,
                    'observed_at' => $s?->observed_at,
                    // The profile that decides this printer's settings (the first one in the conflict order that has it).
                    'profile' => $row['profile'] ?? null,
                    'settings' => (array) ($row['settings'] ?? []),
                    'ticket' => ($row['ticket_id'] ?? null) !== null,
                    'settings_status' => $s?->settings_status,
                    'settings_message' => $s?->settings_message,
                ];
            })->all(),
            'profiles' => array_map(fn (array $p) => ['profile' => $p['profile'], 'via' => $p['via'], 'groups' => $p['groups']], $effective['profiles']),
            'default' => $effective['default'],
            'papercut' => $effective['papercut'],
            'conflicts' => $effective['conflicts'],
            'sync' => $sync,
            'sync_status' => $this->syncStatus($device, $sync, $printers->isEmpty(), $refusalText),
            'refusal' => $this->reason($refusalText),
            'agent_old' => $deviceRefusal !== null && str_contains($deviceRefusal, 'Printing needs agent'),
            'can_sync' => $deviceRefusal === null,
            'reported' => $inv !== [],
            'installed' => array_slice((array) ($inv['printers'] ?? []), 0, 50),
            'wpp' => (bool) ($inv['wpp_enabled'] ?? false),
            'point_and_print' => $this->pointAndPrint($pnp),
            'weak' => (bool) ($inv['weak_point_and_print'] ?? false) || collect($this->pointAndPrint($pnp))->contains(fn ($r) => $r['weak']),
        ];
    }

    /**
     * Point and Print values the agent read (read only; DMS never writes them). A weak value is flagged, never offered as a fix.
     *
     * @param  array<string,mixed>  $pnp
     * @return list<array{label:string,value:string,weak:bool}>
     */
    public function pointAndPrint(array $pnp): array
    {
        // key => [label, the safe value]
        $rules = [
            'restrict_driver_installation_to_administrators' => ['Only administrators install printer drivers', 1],
            'no_warning_no_elevation_on_install' => ['No warning or elevation when installing drivers', 0],
            'update_prompt_settings' => ['No prompt when updating drivers', 0],
            'rpc_use_named_pipe_protocol' => ['RPC over named pipes', 0],
            'rpc_authn_level_privacy_enabled' => ['RPC privacy (encrypted printing)', 1],
        ];
        $rows = [];
        foreach ($rules as $key => [$label, $safe]) {
            if (! array_key_exists($key, $pnp) || $pnp[$key] === null) {
                // Not configured: Windows uses its own safe default for every one of these values.
                $rows[] = ['label' => $label, 'value' => 'Windows default (safe)', 'weak' => false];

                continue;
            }
            $v = (int) $pnp[$key];
            $rows[] = ['label' => $label, 'value' => match ($v) { 1 => 'Yes', 0 => 'No', default => (string) $v }, 'weak' => $v !== $safe];
        }

        return $rows;
    }

    /** @return array<string,mixed> */
    public function forGroup(DeviceGroup $group): array
    {
        $assigned = PrinterAssignment::query()->where('target_type', 'group')->where('target_id', $group->id)->get();
        $printers = Printer::query()->whereIn('id', $assigned->pluck('printer_id')->all())->orderBy('name')->get();

        $members = $this->sync->devicesForGroup((string) $group->id);
        $blocked = $printers->isEmpty() ? 0 : Device::query()->whereIn('id', $members)->get(['id', 'hostname', 'os_name', 'agent_version'])
            ->filter(fn (Device $d) => $this->sync->deviceRefusal($d) !== null)->count();

        $profileAssignments = PrintProfileAssignment::query()->where('target_type', 'group')->where('target_id', $group->id)->get();
        $profiles = PrintProfile::query()->whereIn('id', $profileAssignments->pluck('profile_id')->all())->orderByDesc('priority')->orderBy('name')->get();
        $others = PrintProfile::query()->whereNotIn('id', $profiles->pluck('id')->all())->orderBy('name')->limit(200)->get(['id', 'name']);

        return [
            'enabled' => $this->settings->enabled(), 'printers' => $printers, 'members' => count($members), 'blocked' => $blocked, 'authority' => $this->settings->printerAuthority(),
            'profiles' => $profiles->map(fn (PrintProfile $p) => ['profile' => $p, 'assignment_id' => (string) $profileAssignments->firstWhere('profile_id', $p->id)?->id])->all(),
            'other_profiles' => $others,
        ];
    }
}
