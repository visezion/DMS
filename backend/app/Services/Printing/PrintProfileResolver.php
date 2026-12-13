<?php

namespace App\Services\Printing;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Printing\Printer;
use App\Models\Printing\PrinterAssignment;
use App\Models\Printing\PrintProfile;
use App\Models\Printing\PrintProfileAssignment;
use App\Models\Printing\PrintProfilePrinter;
use Illuminate\Support\Facades\DB;

/**
 * What the print profiles (and the plain printer assignments) give one PC, with the reason for every value.
 *
 * Order of the profiles of a PC: assigned to the PC itself first, then through a group; then the higher priority; then the name.
 * - Printers: every enabled printer of every enabled profile, plus the printers assigned directly (union).
 * - Settings of a printer: the first profile in that order that has the printer decides all of them (no per-key mixing).
 * - Default printer and PaperCut client: the first profile that sets them.
 * Later profiles that wanted something else are listed as conflicts, so the pages can say who wins.
 */
final class PrintProfileResolver
{
    /**
     * @return array{
     *   profiles:list<array{profile:PrintProfile,via:string,groups:list<string>}>,
     *   printers:array<string,array{printer:Printer,settings:array<string,mixed>,ticket_id:?string,profile:?PrintProfile,direct:bool}>,
     *   default:?array{printer:Printer,mode:string,profile:PrintProfile},
     *   papercut:?array{mode:string,server:?array<string,string>,profile:PrintProfile},
     *   conflicts:list<array{kind:string,subject:string,winner:string,loser:string,reason:string}>
     * }
     */
    public function forDevice(Device $device): array
    {
        $groupIds = $this->groupIds($device);
        $profiles = $this->orderedProfiles($device, $groupIds);
        $profileIds = array_map(fn (array $p) => (string) $p['profile']->id, $profiles);

        $rows = $profileIds === [] ? collect() : PrintProfilePrinter::query()->whereIn('profile_id', $profileIds)->orderBy('sort')->get()->groupBy('profile_id');
        $directIds = PrinterAssignment::query()
            ->where(function ($q) use ($device, $groupIds): void {
                $q->where(fn ($d) => $d->where('target_type', 'device')->where('target_id', $device->id));
                if ($groupIds !== []) {
                    $q->orWhere(fn ($g) => $g->where('target_type', 'group')->whereIn('target_id', $groupIds));
                }
            })->pluck('printer_id')->map(fn ($id) => (string) $id)->unique()->values()->all();

        $wanted = array_values(array_unique(array_merge($directIds, $rows->flatten(1)->pluck('printer_id')->map(fn ($id) => (string) $id)->all())));
        $printerRows = $wanted === [] ? collect() : Printer::query()->whereIn('id', $wanted)->where('enabled', true)
            ->when($device->tenant_id !== null, fn ($q) => $q->where('tenant_id', $device->tenant_id))->get()->keyBy(fn (Printer $p) => (string) $p->id);

        // Why the winner is ahead of the loser, so a page can give the fix that works (raising the priority never beats a profile
        // given to the PC itself; seen on the TESTPC lab, where the page said to raise a priority of 900 against 50).
        $via = [];
        foreach ($profiles as $entry) {
            $via[(string) $entry['profile']->id] = $entry['via'];
        }
        $why = fn (PrintProfile $winner, PrintProfile $loser): string => ($via[(string) $winner->id] ?? '') === 'device' && ($via[(string) $loser->id] ?? '') !== 'device'
            ? 'direct' : ((int) $winner->priority > (int) $loser->priority ? 'priority' : 'name');

        $printers = [];
        $conflicts = [];
        foreach ($profiles as $entry) {
            $profile = $entry['profile'];
            foreach ($rows->get((string) $profile->id, collect()) as $row) {
                $printer = $printerRows->get((string) $row->printer_id);
                if ($printer === null) {
                    continue;
                }
                $settings = is_array($row->settings) ? $row->settings : [];
                $key = (string) $printer->id;
                if (! isset($printers[$key])) {
                    $printers[$key] = ['printer' => $printer, 'settings' => $settings, 'ticket_id' => $row->print_ticket_id ? (string) $row->print_ticket_id : null, 'profile' => $profile, 'direct' => false];
                } elseif (($settings !== [] || $row->print_ticket_id) && ($printers[$key]['settings'] != $settings || $printers[$key]['ticket_id'] !== ($row->print_ticket_id ? (string) $row->print_ticket_id : null))) {
                    $conflicts[] = ['kind' => 'settings', 'subject' => (string) $printer->name, 'winner' => (string) $printers[$key]['profile']->name, 'loser' => (string) $profile->name, 'reason' => $why($printers[$key]['profile'], $profile)];
                }
            }
        }
        foreach ($directIds as $id) {
            if (isset($printers[$id])) {
                $printers[$id]['direct'] = true;
            } elseif ($printerRows->has($id)) {
                $printers[$id] = ['printer' => $printerRows->get($id), 'settings' => [], 'ticket_id' => null, 'profile' => null, 'direct' => true];
            }
        }

        $default = null;
        $papercut = null;
        foreach ($profiles as $entry) {
            $profile = $entry['profile'];
            if ($profile->default_printer_mode !== 'none' && $profile->default_printer_id !== null) {
                $target = $printers[(string) $profile->default_printer_id]['printer'] ?? null;
                if ($target !== null) {
                    if ($default === null) {
                        $default = ['printer' => $target, 'mode' => (string) $profile->default_printer_mode, 'profile' => $profile];
                    } elseif ((string) $default['printer']->id !== (string) $target->id || $default['mode'] !== $profile->default_printer_mode) {
                        $conflicts[] = ['kind' => 'default_printer', 'subject' => (string) $target->name, 'winner' => (string) $default['profile']->name, 'loser' => (string) $profile->name, 'reason' => $why($default['profile'], $profile)];
                    }
                }
            }
            if ($profile->papercut_mode !== 'inherit') {
                $server = is_array($profile->papercut_server) && PrintingRules::paperCutConfig($profile->papercut_server) ? $profile->papercut_server : null;
                if ($papercut === null) {
                    $papercut = ['mode' => (string) $profile->papercut_mode, 'server' => $server, 'profile' => $profile];
                } elseif ($papercut['mode'] !== $profile->papercut_mode || $papercut['server'] != $server) {
                    $conflicts[] = ['kind' => 'papercut', 'subject' => 'PaperCut client', 'winner' => (string) $papercut['profile']->name, 'loser' => (string) $profile->name, 'reason' => $why($papercut['profile'], $profile)];
                }
            }
        }

        return ['profiles' => $profiles, 'printers' => $printers, 'default' => $default, 'papercut' => $papercut, 'conflicts' => $conflicts];
    }

    /** @return list<string> */
    public function groupIds(Device $device): array
    {
        return DB::table('device_group_memberships')
            ->join('device_groups', 'device_groups.id', '=', 'device_group_memberships.device_group_id')
            ->where('device_group_memberships.device_id', $device->id)
            ->when($device->tenant_id !== null, fn ($q) => $q->where('device_groups.tenant_id', $device->tenant_id))
            ->pluck('device_group_memberships.device_group_id')->map(fn ($id) => (string) $id)->all();
    }

    /**
     * The enabled profiles of a PC in winning order.
     *
     * @param  list<string>  $groupIds
     * @return list<array{profile:PrintProfile,via:string,groups:list<string>}>
     */
    private function orderedProfiles(Device $device, array $groupIds): array
    {
        $assignments = PrintProfileAssignment::query()
            ->where(function ($q) use ($device, $groupIds): void {
                $q->where(fn ($d) => $d->where('target_type', 'device')->where('target_id', $device->id));
                if ($groupIds !== []) {
                    $q->orWhere(fn ($g) => $g->where('target_type', 'group')->whereIn('target_id', $groupIds));
                }
            })->get();
        if ($assignments->isEmpty()) {
            return [];
        }
        $profiles = PrintProfile::query()->whereIn('id', $assignments->pluck('profile_id')->unique()->all())->where('enabled', true)
            ->when($device->tenant_id !== null, fn ($q) => $q->where('tenant_id', $device->tenant_id))->get()->keyBy(fn ($p) => (string) $p->id);
        $groupNames = DeviceGroup::query()->whereIn('id', $assignments->where('target_type', 'group')->pluck('target_id')->unique()->all())->pluck('name', 'id');

        $out = [];
        foreach ($assignments as $a) {
            $profile = $profiles->get((string) $a->profile_id);
            if ($profile === null) {
                continue;
            }
            $id = (string) $profile->id;
            $out[$id] ??= ['profile' => $profile, 'via' => 'group', 'groups' => []];
            if ($a->target_type === 'device') {
                $out[$id]['via'] = 'device';
            } else {
                $out[$id]['groups'][] = (string) ($groupNames[$a->target_id] ?? $a->target_id);
            }
        }
        $list = array_values($out);
        usort($list, function (array $a, array $b): int {
            if ($a['via'] !== $b['via']) {
                return $a['via'] === 'device' ? -1 : 1;
            }
            if ($a['profile']->priority !== $b['profile']->priority) {
                return $b['profile']->priority <=> $a['profile']->priority;
            }

            return strcmp(mb_strtolower((string) $a['profile']->name), mb_strtolower((string) $b['profile']->name)) ?: strcmp((string) $a['profile']->id, (string) $b['profile']->id);
        });

        return $list;
    }
}
