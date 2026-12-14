<?php

namespace App\Services\Printing;

use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\Printing\Printer;
use App\Models\Printing\PrintTicket;
use InvalidArgumentException;

/**
 * What one PC should have, computed from the print profiles and the printer assignments (the contract is
 * docs/strategy/PRINTING.md, job print_sync; who wins between profiles is PrintProfileResolver).
 *
 * The printers of a device are the union of the enabled printers of its print profiles and of the printers assigned to the
 * device itself and to every group it belongs to (one printer reached twice appears once). Agents from
 * PrintingRules::SETTINGS_MIN_AGENT_VERSION on also get the printer settings, the base PrintTicket and the default printer;
 * older agents get the printers only (they would ignore the new fields silently). The result is a payload with integers,
 * booleans and strings only, printers sorted by key, and a desired_hash: the sha256 of the canonical JSON (keys sorted at every
 * level, no escaping of slashes or unicode) of the core {manage_printers, printers, papercut[, default_printer]}. Nothing secret is
 * ever read here: the PaperCut block carries only the three client values.
 */
final class PrintDesiredState
{
    public const SCHEMA = 1;

    /** All PrintTickets of one payload together stay under this size; a printer whose ticket would not fit gets none. */
    public const MAX_TICKET_BYTES_PER_PAYLOAD = 1048576;

    public function __construct(private readonly PrintingSettings $settings, private readonly PrintProfileResolver $resolver)
    {
    }

    /**
     * @return array{payload:array<string,mixed>,hash:string,skipped:list<string>} skipped lists printers left out because they are
     *     incomplete (names only), so a page can say so
     */
    public function forDevice(Device $device): array
    {
        $skipped = [];
        $manage = $this->settings->managesPrinters();
        $resolved = $this->resolver->forDevice($device);
        $withSettings = PrintingRules::agentAtLeast($device->agent_version, PrintingRules::SETTINGS_MIN_AGENT_VERSION);
        $printers = $manage ? $this->printersFor($resolved, $withSettings, $skipped, (string) $device->agent_version) : [];
        $default = $withSettings ? ($manage ? $this->defaultPrinter($resolved, $printers) : null) : false;

        return $this->build($manage, $printers, $this->papercut($resolved['papercut']), $skipped, $default);
    }

    /**
     * The payload that takes every DMS printer (and, when it was managed, the PaperCut client config) off a PC.
     *
     * @return array{payload:array<string,mixed>,hash:string,skipped:list<string>}
     */
    public function removeAll(bool $papercutManaged): array
    {
        return $this->build(true, [], $papercutManaged ? ['present' => false] : null, []);
    }

    /**
     * @param  list<array<string,mixed>>  $printers
     * @param  array<string,mixed>|null  $papercut
     * @param  list<string>  $skipped
     * @param  array<string,string>|null|false  $default  false: the agent is too old for the field, so it is left out entirely
     * @return array{payload:array<string,mixed>,hash:string,skipped:list<string>}
     */
    private function build(bool $manage, array $printers, ?array $papercut, array $skipped, array|null|false $default = false): array
    {
        usort($printers, fn (array $a, array $b) => strcmp((string) $a['key'], (string) $b['key']));
        $core = ['manage_printers' => $manage, 'printers' => $printers, 'papercut' => $papercut];
        if ($default !== false) {
            $core['default_printer'] = $default;
        }
        $hash = self::hash($core);

        return ['payload' => ['schema' => self::SCHEMA, 'desired_hash' => $hash] + $core, 'hash' => $hash, 'skipped' => $skipped];
    }

    /** sha256 hex of the canonical JSON of a desired-state core. */
    public static function hash(array $core): string
    {
        return hash('sha256', self::canonical($core));
    }

    /** JSON with the keys of every object sorted (lists keep their order), slashes and unicode unescaped. */
    public static function canonical(mixed $value): string
    {
        return (string) json_encode(self::sortKeys($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $isList = array_is_list($value);
        $out = array_map(fn ($v) => self::sortKeys($v), $value);
        if (! $isList) {
            ksort($out, SORT_STRING);
        }
        // An empty array that must be an object never occurs in this payload (config always has keys).
        return $out;
    }

    /**
     * @param  array<string,mixed>  $resolved  PrintProfileResolver::forDevice()
     * @param  list<string>  $skipped
     * @return list<array<string,mixed>>
     */
    private function printersFor(array $resolved, bool $withSettings, array &$skipped, string $agentVersion = ''): array
    {
        $rows = collect($resolved['printers']);
        if ($rows->isEmpty()) {
            return [];
        }
        $connectorIds = $rows->map(fn (array $r) => $r['printer']->connector_instance_id)->filter()->unique()->values()->all();
        $connectors = ConnectorInstance::query()->whereIn('id', $connectorIds)->get()->keyBy('id');
        $ticketIds = $withSettings ? $rows->pluck('ticket_id')->filter()->unique()->values()->all() : [];
        $tickets = $ticketIds === [] ? collect() : PrintTicket::query()->whereIn('id', $ticketIds)->pluck('xml', 'id');

        $out = [];
        $ticketBytes = 0;
        foreach ($rows->sortBy(fn (array $r) => (string) $r['printer']->id) as $row) {
            $printer = $row['printer'];
            $entry = $this->entry($printer, $connectors->get($printer->connector_instance_id), $agentVersion);
            if ($entry === null) {
                $skipped[] = (string) $printer->name;

                continue;
            }
            if ($withSettings && $printer->kind !== 'smb') {
                if ($row['settings'] !== [] && PrintSettings::valid($row['settings'])) {
                    $entry['settings'] = $row['settings'];
                }
                $xml = $row['ticket_id'] !== null ? (string) ($tickets[$row['ticket_id']] ?? '') : '';
                if ($xml !== '') {
                    if ($ticketBytes + strlen($xml) <= self::MAX_TICKET_BYTES_PER_PAYLOAD) {
                        $entry['print_ticket'] = $xml;
                        $ticketBytes += strlen($xml);
                    } else {
                        $skipped[] = $printer->name.' (PrintTicket left out: too many large tickets for one PC)';
                    }
                }
            }
            $out[] = $entry;
        }

        return $out;
    }

    /**
     * The default_printer block: the winning profile's default, when that printer is in the payload.
     *
     * @param  array<string,mixed>  $resolved
     * @param  list<array<string,mixed>>  $printers
     * @return array{name:string,mode:string,stamp:string}|null
     */
    private function defaultPrinter(array $resolved, array $printers): ?array
    {
        $winner = $resolved['default'] ?? null;
        if ($winner === null) {
            return null;
        }
        foreach ($printers as $entry) {
            if ((string) $entry['key'] !== (string) $winner['printer']->id) {
                continue;
            }
            $name = $entry['kind'] === 'smb' ? '\\\\'.$entry['host'].'\\'.$entry['queue'] : (string) $entry['name'];
            $stamp = substr(hash('sha256', $winner['profile']->id.'|'.$entry['key'].'|'.$winner['mode']), 0, 16);

            return ['name' => $name, 'mode' => $winner['mode'], 'stamp' => $stamp];
        }

        return null;
    }

    /**
     * One payload entry, or null when the printer is incomplete or does not pass the contract rules (it is then left out rather than
     * sent: the agent rejects the whole job for one bad entry).
     *
     * @return array<string,mixed>|null
     */
    private function entry(Printer $printer, ?ConnectorInstance $connector, string $agentVersion = ''): ?array
    {
        $name = (string) $printer->name;
        if (! PrintingRules::name($name)) {
            return null;
        }
        $base = ['key' => (string) $printer->id, 'name' => $name, 'kind' => (string) $printer->kind];
        $driver = trim((string) ($printer->driver_name ?? ''));
        if (! PrintingRules::driver($driver)) {
            return null;
        }

        switch ($printer->kind) {
            case 'ipp':
                if ($connector !== null) {
                    try {
                        $url = PrintingRules::buildCupsIppUrl($connector, (string) $printer->queue_name);
                    } catch (InvalidArgumentException) {
                        return null;
                    }
                } else {
                    $url = (string) $printer->ipp_url;
                }

                return PrintingRules::ippUrl($url) ? $base + ['ipp_url' => $url] : null;
            case 'smb':
                $host = $connector !== null ? trim((string) (((array) $connector->config)['host'] ?? '')) : '';
                $queue = (string) $printer->queue_name;
                if (! PrintingRules::host($host) || ! PrintingRules::smbShare($queue) || PrintingRules::smbShareNeedsNewerAgent($queue, $agentVersion)) {
                    return null;
                }

                return $base + ['host' => $host, 'queue' => $queue, 'driver' => $driver];
            case 'tcpip':
                $host = (string) $printer->host;
                $port = $printer->port === null ? 9100 : (int) $printer->port;
                $protocol = (string) ($printer->protocol ?: 'raw');
                $lpr = (string) ($printer->lpr_queue ?? '');
                if (! PrintingRules::host($host) || ! PrintingRules::port($port) || ! PrintingRules::protocol($protocol)
                    || ($lpr !== '' && ! PrintingRules::queue($lpr)) || $driver === '') {
                    return null;
                }

                return $base + ['host' => $host, 'port' => $port, 'protocol' => $protocol, 'lpr_queue' => $lpr, 'driver' => $driver];
        }

        return null;
    }

    /** True when PCs without a profile choice get the PaperCut client settings (a client package and a valid server are set). */
    public function managesPaperCutClient(): bool
    {
        return $this->papercut(null) !== null;
    }

    /**
     * The PaperCut client block. A print profile that turns the client on or off wins (on: its own server, else the organisation's;
     * off: remove what DMS wrote). Without a profile choice: null (not managed) unless a client package is chosen and a PaperCut
     * server is known: the one set on the PaperCut client page, or else the PaperCut connector's address (only its three
     * non-secret values are read).
     *
     * @param  array{mode:string,server:?array<string,string>}|null  $profile
     * @return array{present:bool,config?:array<string,string>}|null
     */
    private function papercut(?array $profile): ?array
    {
        if ($profile !== null && $profile['mode'] === 'off') {
            return ['present' => false];
        }
        if ($profile !== null && $profile['mode'] === 'on') {
            $server = $profile['server'] ?? $this->organisationServer();

            return $server === null ? null : ['present' => true, 'config' => $server];
        }
        if ($this->settings->papercutPackageVersionId() === null) {
            return null;
        }
        $server = $this->organisationServer();

        return $server === null ? null : ['present' => true, 'config' => $server];
    }

    /** @return array<string,string>|null the server on the PaperCut client page, else the connector's client values */
    private function organisationServer(): ?array
    {
        $server = $this->settings->papercutClientServer();
        if ($server !== null) {
            return $server;
        }
        $instance = ConnectorInstance::query()->where('connector', 'papercut')->where('enabled', true)->orderBy('created_at')->first();
        if ($instance === null) {
            return null;
        }
        $config = (array) $instance->config;
        $host = trim((string) ($config['server_host'] ?? ''));
        $name = trim((string) ($config['server_name'] ?? ''));
        $port = (string) ((int) ($config['client_port'] ?? 9191) ?: 9191);
        $isIp = preg_match('/^[0-9]{1,3}(\.[0-9]{1,3}){3}$/D', $host) === 1;
        $serverName = $name !== '' ? $name : ($isIp ? '' : $host);
        $serverIp = $isIp ? $host : '';
        $candidate = ['server-name' => $serverName, 'server-ip' => $serverIp, 'server-port' => $port];
        if (! PrintingRules::paperCutConfig($candidate) || ($serverName === '' && $serverIp === '')) {
            return null;
        }

        return $candidate;
    }
}
