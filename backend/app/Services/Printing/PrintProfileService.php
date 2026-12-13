<?php

declare(strict_types=1);

namespace App\Services\Printing;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Printing\Printer;
use App\Models\Printing\PrintProfile;
use App\Models\Printing\PrintCapture;
use App\Models\Printing\PrintProfileAssignment;
use App\Models\Printing\PrintProfilePrinter;
use App\Models\Printing\PrintTicket;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Creates, changes, copies and removes print profiles and decides who gets them. Every value is checked first (PrintSettings for
 * the printer settings, PrintingRules for the PaperCut values); printers, tickets, devices and groups are looked up with the tenant
 * scope, so another organisation's row is "not found", never used. Each change queues a fresh print_sync at once for the PCs it
 * reached before and reaches now (PrintSyncService::syncNow, bounded); the reconciler picks up the rest. Audited, no secrets.
 */
final class PrintProfileService
{
    public const MAX_PRINTERS = 50;

    /** PCs queued inside the web request; the others are marked dirty and queued by dms:printing:tick within 5 minutes. */
    public const SYNC_NOW_LIMIT = 50;

    public function __construct(private readonly PrintSyncService $sync, private readonly AuditLogger $audit)
    {
    }

    /**
     * @param  array<string,mixed>  $input  name, description, priority, enabled, printers[{printer_id, settings, print_ticket_id}],
     *     default_printer_id, default_printer_mode, papercut_mode, papercut_server{server-name, server-ip, server-port}
     *
     * @throws ValidationException
     */
    public function create(array $input, ?int $userId = null): PrintProfile
    {
        [$data, $printers] = $this->normalize($input, null);
        $profile = DB::transaction(function () use ($data, $printers, $userId): PrintProfile {
            $profile = PrintProfile::query()->create($data + ['id' => (string) Str::uuid(), 'created_by' => $userId]);
            $this->savePrinters($profile, $printers);

            return $profile;
        });
        $this->audit->log('printing.profile.created', 'print_profile', (string) $profile->id, null, $this->safe($profile), $userId);

        return $profile;
    }

    /** @throws ValidationException */
    public function update(PrintProfile $profile, array $input, ?int $userId = null): PrintProfile
    {
        $before = $this->safe($profile);
        $devicesBefore = $this->sync->devicesForProfile($profile);
        [$data, $printers] = $this->normalize($input, $profile);
        DB::transaction(function () use ($profile, $data, $printers): void {
            $profile->fill($data)->save();
            $this->savePrinters($profile, $printers);
        });
        $this->audit->log('printing.profile.updated', 'print_profile', (string) $profile->id, $before, $this->safe($profile), $userId);
        $this->sync->syncNow(array_values(array_unique(array_merge($devicesBefore, $this->sync->devicesForProfile($profile)))), self::SYNC_NOW_LIMIT);

        return $profile;
    }

    /** Removes the profile and its assignments; the PCs lose what only this profile gave them. Returns the PCs reached. */
    public function delete(PrintProfile $profile, ?int $userId = null): int
    {
        $devices = $this->sync->devicesForProfile($profile);
        $before = $this->safe($profile);
        DB::transaction(function () use ($profile): void {
            PrintProfileAssignment::query()->where('profile_id', $profile->id)->delete();
            PrintProfilePrinter::query()->where('profile_id', $profile->id)->delete();
            $profile->delete();
        });
        $this->audit->log('printing.profile.deleted', 'print_profile', (string) $profile->id, $before, ['devices_affected' => count($devices)], $userId);
        $this->sync->syncNow($devices, self::SYNC_NOW_LIMIT);

        return count($devices);
    }

    /** A disabled copy named "<name> (copy)" with the same printers and settings and no assignments. */
    public function duplicate(PrintProfile $profile, ?int $userId = null): PrintProfile
    {
        $name = $this->freeName(mb_substr((string) $profile->name, 0, 72).' (copy)');
        $copy = DB::transaction(function () use ($profile, $name, $userId): PrintProfile {
            $copy = PrintProfile::query()->create([
                'id' => (string) Str::uuid(), 'name' => $name, 'description' => $profile->description, 'priority' => $profile->priority,
                'enabled' => false, 'default_printer_id' => $profile->default_printer_id, 'default_printer_mode' => $profile->default_printer_mode,
                'papercut_mode' => $profile->papercut_mode, 'papercut_server' => $profile->papercut_server, 'created_by' => $userId,
            ]);
            foreach (PrintProfilePrinter::query()->where('profile_id', $profile->id)->orderBy('sort')->get() as $row) {
                PrintProfilePrinter::query()->create([
                    'id' => (string) Str::uuid(), 'profile_id' => $copy->id, 'printer_id' => $row->printer_id, 'settings' => $row->settings,
                    'print_ticket_id' => $row->print_ticket_id, 'sort' => $row->sort,
                ]);
            }

            return $copy;
        });
        $this->audit->log('printing.profile.duplicated', 'print_profile', (string) $copy->id, null, ['from' => $profile->name] + $this->safe($copy), $userId);

        return $copy;
    }

    /** @throws ValidationException */
    public function assign(PrintProfile $profile, string $targetType, string $targetId, ?int $userId = null): PrintProfileAssignment
    {
        $devices = $this->targetDevices($targetType, $targetId);
        $assignment = PrintProfileAssignment::query()->firstOrCreate(
            ['profile_id' => $profile->id, 'target_type' => $targetType, 'target_id' => $targetId],
            ['id' => (string) Str::uuid(), 'created_by' => $userId],
        );
        if ($assignment->wasRecentlyCreated) {
            $this->audit->log('printing.profile.assigned', 'print_profile', (string) $profile->id, null, ['profile' => $profile->name, 'target_type' => $targetType, 'target_id' => $targetId, 'devices_affected' => count($devices)], $userId);
        }
        $this->sync->syncNow($devices, self::SYNC_NOW_LIMIT);

        return $assignment;
    }

    /** @throws \Illuminate\Database\Eloquent\ModelNotFoundException when the assignment is not this profile's */
    public function unassign(PrintProfile $profile, string $assignmentId, ?int $userId = null): int
    {
        $assignment = PrintProfileAssignment::query()->where('profile_id', $profile->id)->findOrFail($assignmentId);
        $devices = $assignment->target_type === 'group' ? $this->sync->devicesForGroup((string) $assignment->target_id) : [(string) $assignment->target_id];
        $this->audit->log('printing.profile.unassigned', 'print_profile', (string) $profile->id, ['profile' => $profile->name, 'target_type' => $assignment->target_type, 'target_id' => $assignment->target_id], ['devices_affected' => count($devices)], $userId);
        $assignment->delete();
        $this->sync->syncNow($devices, self::SYNC_NOW_LIMIT);

        return count($devices);
    }

    /**
     * The PrintTickets with their size and the profiles that use each (a ticket is used by a printer row of a profile), newest first.
     *
     * @return list<array{id:string,name:string,source:string,bytes:int,created_at:?\Illuminate\Support\Carbon,profiles:list<array{id:string,name:string}>}>
     */
    public function ticketList(): array
    {
        $tickets = PrintTicket::query()->selectRaw('id, name, source, created_at, length(xml) as bytes')->orderByDesc('created_at')->limit(200)->get();
        if ($tickets->isEmpty()) {
            return [];
        }
        $rows = PrintProfilePrinter::query()->whereIn('print_ticket_id', $tickets->pluck('id')->all())->get(['profile_id', 'print_ticket_id']);
        $profiles = PrintProfile::query()->whereIn('id', $rows->pluck('profile_id')->unique()->all())->pluck('name', 'id');
        $used = [];
        foreach ($rows as $row) {
            $used[(string) $row->print_ticket_id][(string) $row->profile_id] = ['id' => (string) $row->profile_id, 'name' => (string) ($profiles[$row->profile_id] ?? '')];
        }

        return $tickets->map(fn ($t) => [
            'id' => (string) $t->id, 'name' => (string) $t->name, 'source' => (string) $t->source, 'bytes' => (int) $t->bytes, 'created_at' => $t->created_at,
            'profiles' => array_values(collect($used[(string) $t->id] ?? [])->sortBy('name')->all()),
        ])->all();
    }

    /**
     * Deletes a PrintTicket nobody uses. A ticket that a printer of a profile uses is refused and the profiles are named: deleting
     * it would silently change what the PCs of those profiles get.
     *
     * @throws ValidationException
     */
    public function deleteTicket(PrintTicket $ticket, ?int $userId = null): void
    {
        $profileIds = PrintProfilePrinter::query()->where('print_ticket_id', $ticket->id)->pluck('profile_id')->unique()->all();
        if ($profileIds !== []) {
            $names = PrintProfile::query()->whereIn('id', $profileIds)->orderBy('name')->pluck('name')->map(fn ($n) => str_replace('"', "'", (string) $n))->all();
            throw ValidationException::withMessages(['ticket' => 'This PrintTicket cannot be deleted: a printer of the print profile "'.implode(', ', array_slice($names, 0, 5)).'" uses it. Choose another PrintTicket there first.']);
        }
        $before = ['name' => $ticket->name, 'source' => $ticket->source, 'sha256' => $ticket->sha256];
        PrintCapture::query()->where('print_ticket_id', $ticket->id)->update(['print_ticket_id' => null]);
        $ticket->delete();
        $this->audit->log('printing.ticket.deleted', 'print_ticket', (string) $ticket->id, $before, null, $userId);
    }

    /** How many PCs the profile reaches now. */
    public function affectedCount(PrintProfile $profile): int
    {
        return count($this->sync->devicesForProfile($profile));
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array{0:array<string,mixed>,1:list<array{printer_id:string,settings:?array<string,mixed>,print_ticket_id:?string}>}
     *
     * @throws ValidationException
     */
    public function normalize(array $input, ?PrintProfile $existing): array
    {
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80 || preg_match('/[\x00-\x1F\x7F]/u', $name) === 1) {
            $errors['name'] = 'Give the profile a name of 1 to 80 characters.';
        } elseif (PrintProfile::query()->where('name', $name)->when($existing !== null, fn ($q) => $q->whereKeyNot($existing->id))->exists()) {
            $errors['name'] = 'Another print profile already has this name.';
        }
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 500 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $description) === 1) {
            $errors['description'] = 'The description can be at most 500 characters.';
        }
        $priorityRaw = $input['priority'] ?? 50;
        $priority = is_int($priorityRaw) ? $priorityRaw : (is_string($priorityRaw) && ctype_digit(trim($priorityRaw)) ? (int) trim($priorityRaw) : -1);
        if ($priority < 0 || $priority > 1000) {
            $errors['priority'] = 'The priority must be a whole number from 0 to 1000.';
        }

        // Printers with their settings.
        $printers = [];
        $list = $input['printers'] ?? [];
        if (! is_array($list) || count($list) > self::MAX_PRINTERS) {
            $errors['printers'] = 'A profile can have at most '.self::MAX_PRINTERS.' printers.';
            $list = [];
        }
        $ids = [];
        foreach ($list as $i => $row) {
            $id = is_array($row) ? (string) ($row['printer_id'] ?? '') : '';
            if (! Str::isUuid($id) || isset($ids[$id])) {
                $errors['printers.'.$i] = 'Choose each printer once.';

                continue;
            }
            $ids[$id] = true;
            try {
                $settings = PrintSettings::normalize(is_array($row['settings'] ?? null) ? $row['settings'] : []);
            } catch (PrintSettingsException $e) {
                foreach ($e->errors as $field => $message) {
                    $errors['printers.'.$i.'.settings.'.$field] = $message;
                }
                $settings = [];
            }
            $ticket = trim((string) ($row['print_ticket_id'] ?? ''));
            if ($ticket !== '' && (! Str::isUuid($ticket) || ! PrintTicket::query()->whereKey($ticket)->exists())) {
                $errors['printers.'.$i.'.print_ticket_id'] = 'That PrintTicket was not found.';
                $ticket = '';
            }
            $printers[] = ['printer_id' => $id, 'settings' => $settings === [] ? null : $settings, 'print_ticket_id' => $ticket === '' ? null : $ticket];
        }
        $found = $ids === [] ? collect() : Printer::query()->whereIn('id', array_keys($ids))->get()->keyBy(fn (Printer $p) => (string) $p->id);
        foreach ($printers as $i => $row) {
            $printer = $found->get($row['printer_id']);
            if ($printer === null) {
                $errors['printers.'.$i] = 'That printer was not found.';
            } elseif ($printer->kind === 'smb' && ($row['settings'] !== null || $row['print_ticket_id'] !== null)) {
                $errors['printers.'.$i.'.settings'] = 'Settings for '.$printer->name.' come from its print server (a shared queue). Set them on the print server, or leave them as they are here.';
            }
        }

        // Default printer.
        $mode = (string) ($input['default_printer_mode'] ?? 'none');
        $defaultId = trim((string) ($input['default_printer_id'] ?? ''));
        if (! in_array($mode, PrintProfile::DEFAULT_MODES, true)) {
            $errors['default_printer_mode'] = 'Choose how the default printer is set.';
        } elseif ($mode !== 'none' && ! isset($ids[$defaultId])) {
            $errors['default_printer_id'] = 'The default printer must be one of the printers of this profile.';
        }

        // PaperCut client.
        $papercutMode = (string) ($input['papercut_mode'] ?? 'inherit');
        $server = null;
        if (! in_array($papercutMode, PrintProfile::PAPERCUT_MODES, true)) {
            $errors['papercut_mode'] = 'Choose what the profile does with the PaperCut client.';
        } elseif ($papercutMode === 'on') {
            $raw = is_array($input['papercut_server'] ?? null) ? $input['papercut_server'] : [];
            $host = trim((string) ($raw['host'] ?? ''));
            $port = trim((string) ($raw['port'] ?? '9191')) ?: '9191';
            if ($host !== '') {
                $isIp = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
                $server = ['server-name' => $isIp ? '' : $host, 'server-ip' => $isIp ? $host : '', 'server-port' => $port];
                if (! PrintingRules::paperCutConfig($server)) {
                    $errors['papercut_server'] = 'Give the PaperCut server as a host name or IPv4 address and a port from 1 to 65535.';
                    $server = null;
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $enabled = $input['enabled'] ?? true;

        return [[
            'name' => $name,
            'description' => $description === '' ? null : $description,
            'priority' => $priority,
            'enabled' => is_bool($enabled) ? $enabled : in_array($enabled, ['1', 1, 'true', 'on'], true),
            'default_printer_id' => $mode === 'none' ? null : $defaultId,
            'default_printer_mode' => $mode,
            'papercut_mode' => $papercutMode,
            'papercut_server' => $papercutMode === 'on' ? $server : null,
        ], $printers];
    }

    /** @param list<array{printer_id:string,settings:?array<string,mixed>,print_ticket_id:?string}> $printers */
    private function savePrinters(PrintProfile $profile, array $printers): void
    {
        $keep = [];
        foreach ($printers as $sort => $row) {
            $existing = PrintProfilePrinter::query()->where('profile_id', $profile->id)->where('printer_id', $row['printer_id'])->first();
            $values = ['settings' => $row['settings'], 'print_ticket_id' => $row['print_ticket_id'], 'sort' => $sort];
            if ($existing === null) {
                $existing = PrintProfilePrinter::query()->create($values + ['id' => (string) Str::uuid(), 'profile_id' => $profile->id, 'printer_id' => $row['printer_id']]);
            } else {
                $existing->fill($values)->save();
            }
            $keep[] = (string) $existing->id;
        }
        PrintProfilePrinter::query()->where('profile_id', $profile->id)->whereNotIn('id', $keep === [] ? [''] : $keep)->delete();
    }

    /** @return list<string> */
    private function targetDevices(string $type, string $id): array
    {
        if (! in_array($type, PrintingRules::TARGET_TYPES, true) || ! Str::isUuid($id)) {
            throw ValidationException::withMessages(['target_id' => 'Choose a computer or a group.']);
        }
        if ($type === 'device') {
            if (! Device::query()->whereKey($id)->exists()) {
                throw ValidationException::withMessages(['target_id' => 'That computer was not found.']);
            }

            return [$id];
        }
        if (! DeviceGroup::query()->whereKey($id)->exists()) {
            throw ValidationException::withMessages(['target_id' => 'That group was not found.']);
        }

        return $this->sync->devicesForGroup($id);
    }

    public function freeName(string $wanted): string
    {
        $name = $wanted;
        for ($n = 2; PrintProfile::query()->where('name', $name)->exists() && $n < 100; $n++) {
            $name = mb_substr($wanted, 0, 74).' '.$n;
        }
        if (PrintProfile::query()->where('name', $name)->exists()) {
            $name = mb_substr($wanted, 0, 70).' '.Str::lower(Str::random(6));
        }

        return $name;
    }

    /** @return array<string,mixed> what the audit log keeps of a profile (no secrets exist on it) */
    private function safe(PrintProfile $profile): array
    {
        return [
            'name' => $profile->name, 'priority' => $profile->priority, 'enabled' => (bool) $profile->enabled,
            'default_printer_id' => $profile->default_printer_id, 'default_printer_mode' => $profile->default_printer_mode,
            'papercut_mode' => $profile->papercut_mode, 'papercut_server' => $profile->papercut_server,
            'printers' => PrintProfilePrinter::query()->where('profile_id', $profile->id)->orderBy('sort')->get(['printer_id', 'settings', 'print_ticket_id'])->toArray(),
        ];
    }
}
