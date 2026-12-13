<?php

declare(strict_types=1);

namespace App\Services\Printing;

use App\Models\ConnectorInstance;
use App\Models\Printing\Printer;
use App\Models\Printing\PrintProfile;
use App\Models\Printing\PrintProfilePrinter;
use App\Models\Printing\PrintTicket;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Export and import of print profiles (JSON format "dms.print-profile.v1"), so a profile made once can be used on another DMS
 * server or by another organisation. The file holds the profile, its printers by address (a print server connector only by its
 * name, never its settings or secrets), the printer settings and the PrintTickets. Import first shows a plan (which printers are
 * reused, which are created, what cannot be imported), then creates everything through PrinterService and PrintProfileService, so
 * the same checks apply as for a profile made by hand. The new profile is created switched off and without assignments.
 */
final class PrintProfileTransfer
{
    public const FORMAT = 'dms.print-profile.v1';
    public const MAX_BYTES = 2097152;
    private const PRINTER_FIELDS = ['name', 'kind', 'queue_name', 'ipp_url', 'host', 'port', 'protocol', 'lpr_queue', 'driver_name', 'location', 'comment'];

    public function __construct(
        private readonly PrinterService $printers,
        private readonly PrintProfileService $profiles,
        private readonly AuditLogger $audit,
    ) {
    }

    /** @return array<string,mixed> the export document */
    public function export(PrintProfile $profile, ?int $userId = null): array
    {
        $rows = PrintProfilePrinter::query()->where('profile_id', $profile->id)->orderBy('sort')->get();
        $printers = Printer::query()->whereIn('id', $rows->pluck('printer_id')->all())->get()->keyBy(fn (Printer $p) => (string) $p->id);
        $connectors = ConnectorInstance::query()->whereIn('id', $printers->pluck('connector_instance_id')->filter()->unique()->all())->pluck('name', 'id');
        $tickets = PrintTicket::query()->whereIn('id', $rows->pluck('print_ticket_id')->filter()->unique()->all())->get()->keyBy(fn (PrintTicket $t) => (string) $t->id);

        $list = [];
        foreach ($rows as $row) {
            $printer = $printers->get((string) $row->printer_id);
            if ($printer === null) {
                continue;
            }
            $entry = [];
            foreach (self::PRINTER_FIELDS as $field) {
                $entry[$field] = $printer->{$field};
            }
            $entry['connector'] = $printer->connector_instance_id ? (string) ($connectors[$printer->connector_instance_id] ?? '') : null;
            $entry['settings'] = is_array($row->settings) ? $row->settings : null;
            $ticket = $row->print_ticket_id ? $tickets->get((string) $row->print_ticket_id) : null;
            $entry['print_ticket'] = $ticket ? ['name' => $ticket->name, 'xml' => $ticket->xml] : null;
            $list[] = $entry;
        }
        $default = $profile->default_printer_id ? $printers->get((string) $profile->default_printer_id)?->name : null;
        $this->audit->log('printing.profile.exported', 'print_profile', (string) $profile->id, null, ['name' => $profile->name, 'printers' => count($list)], $userId);

        return [
            'format' => self::FORMAT,
            'exported_at' => now()->toIso8601String(),
            'profile' => [
                'name' => $profile->name, 'description' => $profile->description, 'priority' => $profile->priority,
                'default_printer' => $default, 'default_printer_mode' => $profile->default_printer_mode,
                'papercut_mode' => $profile->papercut_mode, 'papercut_server' => $profile->papercut_server,
            ],
            'printers' => $list,
        ];
    }

    /**
     * What an import would do, without changing anything.
     *
     * @return array{profile_name:string,printers:list<array{name:string,action:string,note:string}>,errors:list<string>}
     */
    public function plan(string $json): array
    {
        $doc = $this->parse($json);
        $errors = [];
        $out = [];
        foreach ($doc['printers'] as $i => $p) {
            [$action, $note] = $this->matchPrinter($p);
            if ($action === 'error') {
                $errors[] = 'Printer "'.$p['name'].'": '.$note;
            }
            // Everything the import checks later is checked here too, so the preview never promises an import that then fails.
            if (is_array($p['settings'] ?? null) && $p['settings'] !== []) {
                if ($p['kind'] === 'smb') {
                    $errors[] = 'Printer "'.$p['name'].'": a shared printer on a print server takes its settings from the print server.';
                } else {
                    try {
                        PrintSettings::normalize($p['settings']);
                    } catch (PrintSettingsException $e) {
                        $errors[] = 'Printer "'.$p['name'].'": '.implode(' ', $e->errors);
                    }
                }
            }
            if (is_array($p['print_ticket'] ?? null)) {
                try {
                    PrintTicketXml::clean((string) ($p['print_ticket']['xml'] ?? ''));
                } catch (InvalidArgumentException $e) {
                    $errors[] = 'Printer "'.$p['name'].'": '.$e->getMessage();
                }
            }
            $out[] = ['name' => (string) $p['name'], 'action' => $action, 'note' => $note];
        }
        $priority = $doc['profile']['priority'] ?? 50;
        if (! is_int($priority) || $priority < 0 || $priority > 1000) {
            $errors[] = 'The priority must be a whole number from 0 to 1000.';
        }
        if (! in_array($doc['profile']['papercut_mode'] ?? 'inherit', PrintProfile::PAPERCUT_MODES, true)
            || ! in_array($doc['profile']['default_printer_mode'] ?? 'none', PrintProfile::DEFAULT_MODES, true)) {
            $errors[] = 'This is not a DMS print profile file (format '.self::FORMAT.').';
        }

        return ['profile_name' => $this->profiles->freeName(mb_substr(trim((string) $doc['profile']['name']), 0, 70)), 'printers' => $out, 'errors' => $errors];
    }

    /** @throws ValidationException when the file cannot be imported */
    public function import(string $json, ?int $userId = null): PrintProfile
    {
        $plan = $this->plan($json);
        if ($plan['errors'] !== []) {
            throw ValidationException::withMessages(['file' => implode(' ', $plan['errors'])]);
        }
        $doc = $this->parse($json);

        try {
            $profile = $this->createFromDocument($doc, $plan, $userId);
        } catch (ValidationException $e) {
            // The index page shows the import errors under "file".
            throw ValidationException::withMessages(['file' => implode(' ', array_merge(...array_values($e->errors())))]);
        }
        $this->audit->log('printing.profile.imported', 'print_profile', (string) $profile->id, null, ['name' => $profile->name, 'printers' => count($doc['printers'])], $userId);

        return $profile;
    }

    /** @param array<string,mixed> $doc @param array<string,mixed> $plan */
    private function createFromDocument(array $doc, array $plan, ?int $userId): PrintProfile
    {
        return DB::transaction(function () use ($doc, $plan, $userId): PrintProfile {
            $rows = [];
            $defaultId = '';
            foreach ($doc['printers'] as $p) {
                [$action, , $existing] = $this->matchPrinter($p) + [2 => null];
                $printer = $action === 'reuse' ? $existing : $this->printers->create($this->printerInput($p), $userId);
                $ticketId = null;
                if (is_array($p['print_ticket'] ?? null) && is_string($p['print_ticket']['xml'] ?? null)) {
                    try {
                        $xml = PrintTicketXml::clean($p['print_ticket']['xml']);
                    } catch (InvalidArgumentException $e) {
                        throw ValidationException::withMessages(['file' => 'The PrintTicket of '.$p['name'].' cannot be used: '.$e->getMessage()]);
                    }
                    $ticketId = (string) PrintTicket::query()->create([
                        'id' => (string) Str::uuid(), 'name' => mb_substr((string) ($p['print_ticket']['name'] ?? 'Imported settings of '.$p['name']), 0, 80),
                        'source' => 'upload', 'xml' => $xml, 'sha256' => hash('sha256', $xml), 'created_by' => $userId,
                    ])->id;
                }
                $rows[] = ['printer_id' => (string) $printer->id, 'settings' => is_array($p['settings'] ?? null) ? $p['settings'] : [], 'print_ticket_id' => $ticketId];
                if ($doc['profile']['default_printer'] !== null && $p['name'] === $doc['profile']['default_printer']) {
                    $defaultId = (string) $printer->id;
                }
            }
            $server = is_array($doc['profile']['papercut_server'] ?? null) ? $doc['profile']['papercut_server'] : null;
            $host = $server ? (string) (($server['server-name'] ?? '') !== '' ? $server['server-name'] : ($server['server-ip'] ?? '')) : '';

            return $this->profiles->create([
                'name' => $plan['profile_name'],
                'description' => $doc['profile']['description'] ?? null,
                'priority' => (int) ($doc['profile']['priority'] ?? 50),
                'enabled' => false,
                'printers' => $rows,
                'default_printer_id' => $defaultId,
                'default_printer_mode' => $defaultId === '' ? 'none' : (string) ($doc['profile']['default_printer_mode'] ?? 'none'),
                'papercut_mode' => (string) ($doc['profile']['papercut_mode'] ?? 'inherit'),
                'papercut_server' => ['host' => $host, 'port' => (string) ($server['server-port'] ?? '9191')],
            ], $userId);
        });
    }

    /**
     * @return array{profile:array<string,mixed>,printers:list<array<string,mixed>>}
     *
     * @throws ValidationException
     */
    private function parse(string $json): array
    {
        if ($json === '' || strlen($json) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['file' => 'Choose a print profile file of at most 2 MB.']);
        }
        try {
            $doc = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ValidationException::withMessages(['file' => 'This is not a DMS print profile file (it is not valid JSON).']);
        }
        if (! is_array($doc) || ($doc['format'] ?? null) !== self::FORMAT || ! is_array($doc['profile'] ?? null) || ! is_array($doc['printers'] ?? null)
            || ! array_is_list($doc['printers']) || count($doc['printers']) > PrintProfileService::MAX_PRINTERS) {
            throw ValidationException::withMessages(['file' => 'This is not a DMS print profile file (format '.self::FORMAT.').']);
        }
        if (! is_string($doc['profile']['name'] ?? null) || trim($doc['profile']['name']) === '') {
            throw ValidationException::withMessages(['file' => 'The file has no profile name.']);
        }
        foreach ($doc['printers'] as $p) {
            if (! is_array($p) || ! is_string($p['name'] ?? null) || ! is_string($p['kind'] ?? null)) {
                throw ValidationException::withMessages(['file' => 'A printer in the file has no name or kind.']);
            }
        }
        $doc['profile']['default_printer'] = is_string($doc['profile']['default_printer'] ?? null) ? $doc['profile']['default_printer'] : null;

        return $doc;
    }

    /**
     * reuse: a printer with the same name and the same address exists; create: no printer of that name; error: same name, other
     * address, or a print server connector of that name does not exist here.
     *
     * @return array{0:string,1:string,2?:Printer}
     */
    private function matchPrinter(array $p): array
    {
        $existing = Printer::query()->where('name', (string) $p['name'])->first();
        $connectorName = is_string($p['connector'] ?? null) && $p['connector'] !== '' ? $p['connector'] : null;
        $connector = $connectorName === null ? null : ConnectorInstance::query()->where('name', $connectorName)->first();
        if ($connectorName !== null && $connector === null) {
            return ['error', 'it uses the print server "'.mb_substr($connectorName, 0, 80).'", which is not connected on this DMS server. Connect it with that name first.'];
        }
        if ($existing === null) {
            return ['create', 'A new printer will be added.'];
        }
        $same = $existing->kind === $p['kind']
            && (string) $existing->queue_name === (string) ($p['queue_name'] ?? '')
            && (string) $existing->ipp_url === (string) ($p['ipp_url'] ?? '')
            && (string) $existing->host === (string) ($p['host'] ?? '')
            && (string) ($existing->connector_instance_id ?? '') === (string) ($connector?->id ?? '');

        return $same ? ['reuse', 'The existing printer with this name and address is used.', $existing]
            : ['error', 'a printer with this name already exists here with another address. Rename one of them first.'];
    }

    /** @return array<string,mixed> */
    private function printerInput(array $p): array
    {
        $input = [];
        foreach (self::PRINTER_FIELDS as $field) {
            if (array_key_exists($field, $p) && (is_scalar($p[$field]) || $p[$field] === null)) {
                $input[$field] = $p[$field];
            }
        }
        $connectorName = is_string($p['connector'] ?? null) ? $p['connector'] : '';
        if ($connectorName !== '') {
            $input['connector_instance_id'] = (string) ConnectorInstance::query()->where('name', $connectorName)->value('id');
        }
        $input['enabled'] = true;

        return $input;
    }
}
