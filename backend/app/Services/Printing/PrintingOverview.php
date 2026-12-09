<?php

declare(strict_types=1);

namespace App\Services\Printing;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Printing\PrintDeviceState;
use App\Models\Printing\PrintDeviceSync;
use App\Models\Printing\Printer;
use App\Models\Printing\PrinterAssignment;
use Illuminate\Support\Facades\DB;

/** Read-only numbers and rows for the Printing pages, the device panel and the group section. No secrets are read here. */
final class PrintingOverview
{
    public function __construct(private readonly PrintSyncService $sync, private readonly PrintingSettings $settings)
    {
    }

    /** @return array<string,mixed> */
    public function summary(): array
    {
        $byStatus = PrintDeviceSync::query()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status')->map(fn ($c) => (int) $c)->all();
        $refused = PrintDeviceSync::query()->where('status', 'refused')->whereNotNull('refusal')->orderByDesc('updated_at')->limit(10)->get(['device_id', 'refusal']);
        $hosts = Device::query()->whereIn('id', $refused->pluck('device_id')->all())->pluck('hostname', 'id');

        return [
            'enabled' => $this->settings->enabled(),
            'authority' => $this->settings->printerAuthority(),
            'printers' => Printer::query()->count(),
            'printers_enabled' => Printer::query()->where('enabled', true)->count(),
            'assignments' => PrinterAssignment::query()->count(),
            'by_status' => $byStatus,
            'refused' => $refused->map(fn ($r) => ['device_id' => (string) $r->device_id, 'hostname' => (string) ($hosts[$r->device_id] ?? ''), 'reason' => $this->reason((string) $r->refusal)])->values()->all(),
        ];
    }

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
            str_contains($refusal, 'Printing needs agent') => 'The agent on this PC is too old for printing. Update it first.',
            default => 'DMS cannot change printers on this PC right now.',
        };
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
                ->orWhere(fn ($g) => $g->where('target_type', 'group')->whereIn('target_id', $groupIds ?: ['-'])))
            ->get();
        $printers = Printer::query()->whereIn('id', $assignments->pluck('printer_id')->unique()->all())->orderBy('name')->get();
        $groupNames = DeviceGroup::query()->whereIn('id', $groupIds ?: ['-'])->pluck('name', 'id');
        $states = PrintDeviceState::query()->where('device_id', $device->id)->get()->keyBy('printer_id');
        $sync = PrintDeviceSync::query()->where('device_id', $device->id)->first();
        $inv = (array) data_get($device->tags, 'inventory.printers', []);
        $pnp = (array) ($inv['point_and_print'] ?? []);

        return [
            'enabled' => $this->settings->enabled(),
            'printers' => $printers->map(function (Printer $p) use ($assignments, $states, $groupNames) {
                $via = $assignments->where('printer_id', $p->id)->map(fn ($a) => $a->target_type === 'device' ? 'this PC' : (string) ($groupNames[$a->target_id] ?? 'a group'))->unique()->values()->all();
                $s = $states->get($p->id);

                return ['printer' => $p, 'via' => $via, 'status' => $s?->status, 'message' => $s?->message, 'observed_at' => $s?->observed_at];
            })->all(),
            'sync' => $sync,
            'refusal' => $this->reason($this->sync->refusal($device)),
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

        return ['enabled' => $this->settings->enabled(), 'printers' => $printers, 'members' => count($this->sync->devicesForGroup((string) $group->id))];
    }
}
