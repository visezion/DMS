<?php

namespace App\Services\Printing;

use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\Printing\Printer;
use App\Models\Printing\PrinterAssignment;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What one PC should have, computed from the assignments (the contract is docs/strategy/PRINTING.md, job print_sync).
 *
 * The printers of a device are the union of the enabled printers assigned to the device itself and to every group it belongs to
 * (one printer reached twice appears once). The result is a payload with integers and strings only, printers sorted by key, and a
 * desired_hash: the sha256 of the canonical JSON (keys sorted at every level, no escaping of slashes or unicode) of
 * {manage_printers, printers, papercut}. Nothing secret is ever read here: the PaperCut block carries only the three client values.
 */
final class PrintDesiredState
{
    public const SCHEMA = 1;

    public function __construct(private readonly PrintingSettings $settings)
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
        $printers = $manage ? $this->printersFor($device, $skipped) : [];

        return $this->build($manage, $printers, $this->papercut(), $skipped);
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
     * @return array{payload:array<string,mixed>,hash:string,skipped:list<string>}
     */
    private function build(bool $manage, array $printers, ?array $papercut, array $skipped): array
    {
        usort($printers, fn (array $a, array $b) => strcmp((string) $a['key'], (string) $b['key']));
        $core = ['manage_printers' => $manage, 'printers' => $printers, 'papercut' => $papercut];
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
     * @param  list<string>  $skipped
     * @return list<array<string,mixed>>
     */
    private function printersFor(Device $device, array &$skipped): array
    {
        $groupIds = DB::table('device_group_memberships')
            ->join('device_groups', 'device_groups.id', '=', 'device_group_memberships.device_group_id')
            ->where('device_group_memberships.device_id', $device->id)
            ->when($device->tenant_id !== null, fn ($q) => $q->where('device_groups.tenant_id', $device->tenant_id))
            ->pluck('device_group_memberships.device_group_id')->map(fn ($id) => (string) $id)->all();

        $printerIds = PrinterAssignment::query()
            ->where(function ($q) use ($device, $groupIds): void {
                $q->where(fn ($d) => $d->where('target_type', 'device')->where('target_id', $device->id));
                if ($groupIds !== []) {
                    $q->orWhere(fn ($g) => $g->where('target_type', 'group')->whereIn('target_id', $groupIds));
                }
            })
            ->pluck('printer_id')->unique()->values()->all();
        if ($printerIds === []) {
            return [];
        }

        $rows = Printer::query()->whereIn('id', $printerIds)->where('enabled', true)
            ->when($device->tenant_id !== null, fn ($q) => $q->where('tenant_id', $device->tenant_id))->get();
        $connectors = ConnectorInstance::query()->whereIn('id', $rows->pluck('connector_instance_id')->filter()->unique()->all())->get()->keyBy('id');

        $out = [];
        foreach ($rows as $printer) {
            $entry = $this->entry($printer, $connectors->get($printer->connector_instance_id));
            if ($entry === null) {
                $skipped[] = (string) $printer->name;

                continue;
            }
            $out[] = $entry;
        }

        return $out;
    }

    /**
     * One payload entry, or null when the printer is incomplete or does not pass the contract rules (it is then left out rather than
     * sent: the agent rejects the whole job for one bad entry).
     *
     * @return array<string,mixed>|null
     */
    private function entry(Printer $printer, ?ConnectorInstance $connector): ?array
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
                if (! PrintingRules::host($host) || ! PrintingRules::queue($queue)) {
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

    /** True when every PC is meant to get the PaperCut client settings (a connector, a client package and a valid server are set). */
    public function managesPaperCutClient(): bool
    {
        return $this->papercut() !== null;
    }

    /**
     * The PaperCut client block: null (not managed) unless a client package is chosen and a PaperCut server is known: the one set on
     * the PaperCut client page, or else the PaperCut connector's address (only its three non-secret values are read).
     *
     * @return array{present:bool,config:array<string,string>}|null
     */
    private function papercut(): ?array
    {
        if ($this->settings->papercutPackageVersionId() === null) {
            return null;
        }
        $server = $this->settings->papercutClientServer();
        if ($server !== null) {
            return ['present' => true, 'config' => $server];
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

        return ['present' => true, 'config' => $candidate];
    }
}
