<?php

declare(strict_types=1);

namespace App\Services\Printing;

use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\PackageVersion;
use App\Models\Printing\PrintDeviceState;
use App\Models\Printing\Printer;
use App\Models\Printing\PrinterAssignment;
use App\Models\Printing\PrintProfile;
use App\Models\Printing\PrintProfilePrinter;
use App\Services\AuditLogger;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Creates, changes and removes printers and decides who gets them. Every value goes through PrintingRules first; connectors,
 * driver packages, devices and groups are looked up with the tenant scope (a missing one is a validation error, never a leak).
 * Each change queues a fresh print_sync for the PCs it reaches at once (PrintSyncService::syncNow, bounded); the reconciler picks up the rest.
 * Audit records carry names, kinds and addresses only: no secrets exist on these rows.
 */
final class PrinterService
{
    /** The only fields a form may set. */
    private const FIELDS = ['name', 'kind', 'connector_instance_id', 'queue_name', 'ipp_url', 'host', 'port', 'protocol', 'lpr_queue', 'driver_name', 'driver_package_version_id', 'location', 'comment', 'enabled'];

    public function __construct(private readonly PrintSyncService $sync, private readonly AuditLogger $audit)
    {
    }

    /**
     * @param  array<string,mixed>  $input
     *
     * @throws ValidationException
     */
    public function create(array $input, ?int $userId = null): Printer
    {
        $data = $this->normalize($input, null);
        $printer = Printer::query()->create($data + ['id' => (string) Str::uuid(), 'created_by' => $userId]);
        $this->audit->log('printing.printer.created', 'printer', (string) $printer->id, null, $this->safe($printer), $userId);

        return $printer;
    }

    /**
     * @param  array<string,mixed>  $input
     *
     * @throws ValidationException
     */
    public function update(Printer $printer, array $input, ?int $userId = null): Printer
    {
        $before = $this->safe($printer);
        $data = $this->normalize($input, $printer);
        $printer->fill($data)->save();
        $this->audit->log('printing.printer.updated', 'printer', (string) $printer->id, $before, $this->safe($printer), $userId);
        $this->sync->syncNow($this->sync->devicesForPrinter($printer));

        return $printer;
    }

    /** Removes the printer and its assignments. The PCs it reached are marked so the agent removes it from them. Returns how many PCs were reached. */
    public function delete(Printer $printer, ?int $userId = null): int
    {
        $devices = $this->sync->devicesForPrinter($printer);
        $before = $this->safe($printer);
        PrinterAssignment::query()->where('printer_id', $printer->id)->delete();
        \App\Models\Printing\PrintProfilePrinter::query()->where('printer_id', $printer->id)->delete();
        \App\Models\Printing\PrintProfile::query()->where('default_printer_id', $printer->id)->update(['default_printer_id' => null, 'default_printer_mode' => 'none']);
        PrintDeviceState::query()->where('printer_id', $printer->id)->update(['printer_id' => null]);
        $printer->delete();
        $this->audit->log('printing.printer.deleted', 'printer', (string) $printer->id, $before, ['devices_affected' => count($devices)], $userId);
        $this->sync->syncNow($devices);

        return count($devices);
    }

    /**
     * The print profiles that contain each printer, by printer id: name, id, whether the printer is the profile's default printer and
     * how many printers the profile has. Read only; used by the printer pages and the delete confirmation.
     *
     * @param  list<string>  $printerIds
     * @return array<string,list<array{id:string,name:string,default:bool,printers:int}>>
     */
    public function profilesUsing(array $printerIds): array
    {
        if ($printerIds === []) {
            return [];
        }
        $rows = PrintProfilePrinter::query()->whereIn('printer_id', $printerIds)->get(['profile_id', 'printer_id']);
        if ($rows->isEmpty()) {
            return [];
        }
        $profiles = PrintProfile::query()->whereIn('id', $rows->pluck('profile_id')->unique()->all())->get()->keyBy(fn (PrintProfile $p) => (string) $p->id);
        $counts = PrintProfilePrinter::query()->whereIn('profile_id', $profiles->keys()->all())->selectRaw('profile_id, count(*) as c')->groupBy('profile_id')->pluck('c', 'profile_id');
        $out = [];
        foreach ($rows as $row) {
            $profile = $profiles->get((string) $row->profile_id);
            if ($profile === null) {
                continue;
            }
            $out[(string) $row->printer_id][] = [
                'id' => (string) $profile->id, 'name' => (string) $profile->name,
                'default' => (string) $profile->default_printer_id === (string) $row->printer_id && $profile->default_printer_mode !== 'none',
                'printers' => (int) ($counts[(string) $profile->id] ?? 0),
            ];
        }
        foreach ($out as $id => $list) {
            usort($list, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));
            $out[$id] = $list;
        }

        return $out;
    }

    /** True when a printer with this name exists (Windows printer names are not case sensitive, so "Lab 1" and "lab 1" are the same name). */
    public static function nameTaken(string $name, ?string $exceptId = null): bool
    {
        return Printer::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
    }

    /**
     * What saving a printer would refuse, without saving: the plain messages (empty when it is valid). A printer of that name that
     * already exists is not checked here: an import decides about it itself (it may reuse that printer).
     *
     * @param  array<string,mixed>  $input
     * @return list<string>
     */
    public function problems(array $input): array
    {
        try {
            $this->normalize($input, null, false);
        } catch (ValidationException $e) {
            return array_values(array_unique(array_merge(...array_values($e->errors()))));
        }

        return [];
    }

    /**
     * "Add printer by address": the address a person copies from a PC or a print server, turned into a printer.
     * - http(s)://host:631/printers/queue or ipp(s)://... : an IPP printer (http becomes ipp, https becomes ipps)
     * - \\host\queue : a shared queue on a Samba or Windows print server that is connected in DMS with that host name
     * A direct TCP/IP printer needs a driver name, so it is added with the full printer form instead. The name is the queue name
     * unless one is given; an existing printer with the same address is returned instead of a copy.
     *
     * @throws ValidationException
     */
    public function createFromAddress(string $address, ?string $name, ?int $userId = null): Printer
    {
        $address = trim($address);
        $name = trim((string) $name);
        if (preg_match('#^(https?|ipps?)://([^/\s]+)(/[^\s]*)$#Di', $address, $m) === 1) {
            $url = PrintingRules::toIppAddress($address);
            $parts = PrintingRules::parseIppUrl($url);
            if ($parts === null) {
                throw ValidationException::withMessages(['address' => 'This printer address is not valid. Example: http://print.example.org:631/printers/lab1']);
            }
            $existing = Printer::query()->where('kind', 'ipp')->whereNull('connector_instance_id')->where('ipp_url', $url)->first();
            if ($existing !== null) {
                return $existing;
            }
            $queue = basename($parts['path']);

            return $this->create(['name' => $this->nameFor($name, $queue), 'kind' => 'ipp', 'ipp_url' => $url, 'enabled' => true], $userId);
        }
        if (preg_match('/^\\\\\\\\([^\\\\\s]+)\\\\([^\\\\\r\n\t]+)$/D', $address, $m) === 1) {
            [$host, $queue] = [$m[1], $m[2]];
            if (! PrintingRules::host($host) || ! PrintingRules::smbShare($queue)) {
                throw ValidationException::withMessages(['address' => 'This shared printer address is not valid. Example: \\\\print.example.org\\lab1']);
            }
            $connector = ConnectorInstance::query()->where('connector', 'smb_print_server')->get()
                ->first(fn (ConnectorInstance $c) => strcasecmp(trim((string) (((array) $c->config)['host'] ?? '')), $host) === 0);
            if ($connector === null) {
                throw ValidationException::withMessages(['address' => 'Connect the print server "'.$host.'" first (Printing, Print servers), then add its shared printers.']);
            }
            $existing = Printer::query()->where('kind', 'smb')->where('connector_instance_id', $connector->id)->where('queue_name', $queue)->first();
            if ($existing !== null) {
                return $existing;
            }

            return $this->create(['name' => $this->nameFor($name, $queue), 'kind' => 'smb', 'connector_instance_id' => (string) $connector->id, 'queue_name' => $queue, 'enabled' => true], $userId);
        }

        throw ValidationException::withMessages(['address' => 'Paste a printer address such as http://print.example.org:631/printers/lab1 or \\\\print.example.org\\lab1. Direct TCP/IP printers are added on the Printers page.']);
    }

    /** A free printer name from the given name or the queue name (characters the rules do not allow become a dash). */
    private function nameFor(string $wanted, string $queue): string
    {
        $base = $wanted !== '' ? $wanted : $queue;
        $base = trim((string) preg_replace('/[^A-Za-z0-9 ._()-]+/', '-', $base), ' -.') ?: 'Printer';
        $base = mb_substr(preg_match('/^[A-Za-z0-9]/', $base) === 1 ? $base : 'P '.$base, 0, 60);
        $name = $base;
        for ($n = 2; self::nameTaken($name) && $n < 100; $n++) {
            $name = $base.' '.$n;
        }

        return $name;
    }

    /** How many PCs the printer reaches now (the blast radius shown before a change). */
    public function affectedCount(Printer $printer): int
    {
        return count($this->sync->devicesForPrinter($printer));
    }

    /** How many of the PCs the printer reaches cannot get it now (agent too old, not Windows). */
    public function blockedCount(Printer $printer): int
    {
        $ids = $this->sync->devicesForPrinter($printer);
        if ($ids === []) {
            return 0;
        }
        $blocked = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (Device::query()->whereIn('id', $chunk)->get(['id', 'hostname', 'os_name', 'agent_version']) as $d) {
                if ($this->sync->deviceRefusal($d) !== null) {
                    $blocked++;
                }
            }
        }

        return $blocked;
    }

    /**
     * @throws ValidationException when the target is not a device or group of this organization
     */
    public function assign(Printer $printer, string $targetType, string $targetId, ?int $userId = null): PrinterAssignment
    {
        $devices = $this->targetDevices($targetType, $targetId);
        $assignment = PrinterAssignment::query()->firstOrCreate(
            ['printer_id' => $printer->id, 'target_type' => $targetType, 'target_id' => $targetId],
            ['id' => (string) Str::uuid(), 'created_by' => $userId],
        );
        if ($assignment->wasRecentlyCreated) {
            $this->audit->log('printing.assignment.created', 'printer', (string) $printer->id, null, ['printer' => $printer->name, 'target_type' => $targetType, 'target_id' => $targetId, 'devices_affected' => count($devices)], $userId);
        }
        $this->sync->syncNow($devices);

        return $assignment;
    }

    /** More PCs than this in one group need the admin password again (same rule as print profiles). */
    public const BIG_REACH = 25;

    /**
     * Why DMS can or cannot list the queues of a print server: ok, ssh_off (SSH not turned on), host_key (SSH on but the host key is
     * not confirmed yet) or windows (a Windows print server: DMS lists its shared printers instead, not CUPS queues).
     */
    public static function queueReason(ConnectorInstance $server): string
    {
        $config = (array) $server->config;
        if ($server->connector === 'smb_print_server' && ! (bool) ($config['cups_backend'] ?? true)) {
            return 'windows';
        }
        if (! (bool) ($config['ssh_enabled'] ?? false)) {
            return 'ssh_off';
        }

        return trim((string) ($config['ssh_host_key_sha256'] ?? '')) === '' ? 'host_key' : 'ok';
    }

    /** @param list<string> $names the queue names the import page just read (names only, kept 15 minutes for the printer form) */
    public static function rememberQueueNames(string $serverId, array $names): void
    {
        \Illuminate\Support\Facades\Cache::put('printing.queue-names.'.$serverId, array_slice(array_values($names), 0, 500), 900);
    }

    /** @return list<string> */
    public static function cachedQueueNames(string $serverId): array
    {
        $names = \Illuminate\Support\Facades\Cache::get('printing.queue-names.'.$serverId, []);

        return is_array($names) ? array_values(array_filter($names, 'is_string')) : [];
    }

    /** How many PCs a group has. */
    public function groupReach(string $groupId): int
    {
        return Str::isUuid($groupId) ? count($this->sync->devicesForGroup($groupId)) : 0;
    }

    /**
     * A group of more than BIG_REACH PCs needs the admin password again.
     *
     * @throws ValidationException
     */
    public function confirmReach(string $groupId, string $password, ?\App\Models\User $user, string $field): void
    {
        if ($this->groupReach($groupId) <= self::BIG_REACH) {
            return;
        }
        if ($password === '' || $user === null || ! \Illuminate\Support\Facades\Hash::check($password, (string) $user->password)) {
            throw ValidationException::withMessages([$field => 'This reaches more than '.self::BIG_REACH.' PCs. Type your password to confirm.']);
        }
    }

    /**
     * Gives several printers to one group through the same assign() path (audit, sync, duplicate check stay the same).
     * A printer the group already has is skipped, not changed.
     *
     * @param  iterable<Printer>  $printers
     * @return array{given:int,skipped:int,group:string}
     *
     * @throws ValidationException when the group is not one of this organization
     */
    public function assignMany(iterable $printers, string $groupId, ?int $userId = null): array
    {
        $this->targetDevices('group', $groupId); // refuses an unknown or foreign group once, before anything changes
        $given = 0;
        $skipped = 0;
        foreach ($printers as $printer) {
            $exists = PrinterAssignment::query()->where('printer_id', $printer->id)->where('target_type', 'group')->where('target_id', $groupId)->exists();
            if ($exists) {
                $skipped++;

                continue;
            }
            $this->assign($printer, 'group', $groupId, $userId);
            $given++;
        }

        return ['given' => $given, 'skipped' => $skipped, 'group' => (string) (DeviceGroup::query()->whereKey($groupId)->value('name') ?? '')];
    }

    /** @throws \Illuminate\Database\Eloquent\ModelNotFoundException when the assignment is not this printer's */
    public function unassign(Printer $printer, string $assignmentId, ?int $userId = null): int
    {
        $assignment = PrinterAssignment::query()->where('printer_id', $printer->id)->findOrFail($assignmentId);
        $devices = $assignment->target_type === 'group' ? $this->sync->devicesForGroup((string) $assignment->target_id) : [(string) $assignment->target_id];
        $this->audit->log('printing.assignment.deleted', 'printer', (string) $printer->id, ['printer' => $printer->name, 'target_type' => $assignment->target_type, 'target_id' => $assignment->target_id], ['devices_affected' => count($devices)], $userId);
        $assignment->delete();
        $this->sync->syncNow($devices);

        return count($devices);
    }

    /**
     * @return list<string> the device ids a target reaches
     *
     * @throws ValidationException
     */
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

    /**
     * Whitelists, trims and validates one printer and fills the derived fields (the IPP address of a queue on a CUPS server).
     *
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     *
     * @throws ValidationException
     */
    private function normalize(array $input, ?Printer $existing, bool $checkName = true): array
    {
        $d = [];
        foreach (self::FIELDS as $f) {
            $v = array_key_exists($f, $input) ? $input[$f] : ($existing?->{$f});
            $d[$f] = is_string($v) ? trim($v) : $v;
        }
        $kind = $d['kind'];
        if ($kind === 'ipp' && is_string($d['ipp_url']) && $d['ipp_url'] !== '') {
            // The same forms as the quick add: http:// and https:// addresses are stored as ipp:// and ipps://.
            $d['ipp_url'] = PrintingRules::toIppAddress($d['ipp_url']);
        }
        if ($kind === 'tcpip') {
            $d['port'] = ($d['port'] === null || $d['port'] === '') ? 9100 : $d['port'];
            $d['protocol'] = ($d['protocol'] === null || $d['protocol'] === '') ? 'raw' : $d['protocol'];
        }
        $errors = PrintingRules::printerErrors($d);
        if (isset($d['port']) && $d['port'] !== '' && ! is_int($d['port']) && ! (is_string($d['port']) && ctype_digit($d['port']))) {
            $errors['port'] = 'The port must be 1-65535.';
        }

        $connector = null;
        if (! empty($d['connector_instance_id'])) {
            $connector = Str::isUuid((string) $d['connector_instance_id']) ? ConnectorInstance::query()->find($d['connector_instance_id']) : null;
            if (! $connector instanceof ConnectorInstance) {
                $errors['connector_instance_id'] = 'That print server was not found.';
            } elseif ($kind === 'smb' && $connector->connector !== 'smb_print_server') {
                $errors['connector_instance_id'] = 'A shared (SMB) printer needs a Samba or Windows print server.';
            } elseif ($kind === 'ipp' && $connector->connector !== 'cups') {
                $errors['connector_instance_id'] = 'An IPP queue needs a CUPS print server.';
            } elseif ($kind === 'tcpip') {
                $errors['connector_instance_id'] = 'A direct TCP/IP printer does not use a print server.';
            }
        }
        if (! empty($d['driver_package_version_id'])) {
            if (! Str::isUuid((string) $d['driver_package_version_id']) || ! PackageVersion::query()->whereKey($d['driver_package_version_id'])->exists()) {
                $errors['driver_package_version_id'] = 'That driver package was not found.';
            }
        }
        if ($checkName && ! isset($errors['name']) && self::nameTaken((string) $d['name'], $existing !== null ? (string) $existing->id : null)) {
            $errors['name'] = 'A printer with this name already exists.';
        }
        if ($errors === [] && $kind === 'ipp' && $connector instanceof ConnectorInstance) {
            try {
                $d['ipp_url'] = PrintingRules::buildCupsIppUrl($connector, (string) $d['queue_name']);
            } catch (\InvalidArgumentException $e) {
                $errors['queue_name'] = $e->getMessage();
            }
        }
        foreach (['location', 'comment'] as $f) {
            if (is_string($d[$f]) && mb_strlen($d[$f]) > 190) {
                $errors[$f] = 'Keep it under 190 characters.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // Keep only what the kind uses, so an edit from one kind to another leaves no stale address behind.
        $keep = match ($kind) {
            'ipp' => ['connector_instance_id', 'queue_name', 'ipp_url', 'driver_name'],
            'smb' => ['connector_instance_id', 'queue_name', 'driver_name', 'driver_package_version_id'],
            default => ['host', 'port', 'protocol', 'lpr_queue', 'driver_name', 'driver_package_version_id'],
        };
        $out = ['name' => $d['name'], 'kind' => $kind, 'location' => $this->nullIfEmpty($d['location']), 'comment' => $this->nullIfEmpty($d['comment']), 'enabled' => (bool) ($d['enabled'] ?? true)];
        foreach (['connector_instance_id', 'queue_name', 'ipp_url', 'host', 'port', 'protocol', 'lpr_queue', 'driver_name', 'driver_package_version_id'] as $f) {
            $out[$f] = in_array($f, $keep, true) ? $this->nullIfEmpty($d[$f]) : null;
        }
        if ($out['port'] !== null) {
            $out['port'] = (int) $out['port'];
        }
        if ($kind === 'ipp' && $connector === null) {
            $out['queue_name'] = null;
        }

        return $out;
    }

    private function nullIfEmpty(mixed $v): mixed
    {
        return $v === '' ? null : $v;
    }

    /** @return array<string,mixed> */
    private function safe(Printer $p): array
    {
        return array_intersect_key($p->attributesToArray(), array_flip(['name', 'kind', 'connector_instance_id', 'queue_name', 'ipp_url', 'host', 'port', 'protocol', 'lpr_queue', 'driver_name', 'enabled', 'location']));
    }
}
