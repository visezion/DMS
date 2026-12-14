<?php

namespace App\Services\Printing;

use App\Models\ConnectorInstance;
use InvalidArgumentException;

/**
 * Validation and constants shared by the backend and (as the same rules) by the agent's PrintPayload.
 * The patterns are the contract in docs/strategy/PRINTING.md. They are written without delimiters; every validator here
 * matches them with the "D" modifier so a trailing newline never slips through. Strings only: nothing is ever interpolated
 * into a shell, the agent builds its own argument lists from validated values.
 */
final class PrintingRules
{
    /** Agent job type: the whole desired printer state of one device. */
    public const JOB_SYNC = 'print_sync';

    /** Agent job type: read the options of one printer on one PC (read only, from a print profile page). */
    public const JOB_CAPTURE = 'print_capture';

    /** First agent version that understands print_sync and reports the printers inventory section. */
    public const MIN_AGENT_VERSION = '1.10.0';

    /** First agent version that applies printer settings and the default printer, and runs print_capture. */
    public const SETTINGS_MIN_AGENT_VERSION = '1.13.0';

    /**
     * First agent version that accepts a shared printer (smb) name with spaces. An older agent rejects the whole print_sync job for
     * one invalid value, so such a printer is never sent to it (the PC page says it needs a newer agent) and its other printers still sync.
     */
    public const SMB_SPACES_MIN_AGENT_VERSION = '1.13.1';

    public const KINDS = ['ipp', 'smb', 'tcpip'];
    public const PROTOCOLS = ['raw', 'lpr'];
    public const TARGET_TYPES = ['device', 'group'];
    public const AUTHORITIES = ['dms', 'papercut_print_deploy'];

    public const NAME = '^[A-Za-z0-9][A-Za-z0-9 ._()-]{0,63}$';
    public const HOST = '^[A-Za-z0-9](?:[A-Za-z0-9-]{0,62})(?:\.[A-Za-z0-9-]{1,63})*$';
    /** HOST for connector config schemas: a dotted quad must be a real IPv4 address (octets 0-255), so 999.1.1.1 is refused. */
    public const HOST_STRICT = '^(?!(?=\d+\.\d+\.\d+\.\d+$)(?!(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)$))[A-Za-z0-9](?:[A-Za-z0-9-]{0,62})(?:\.[A-Za-z0-9-]{1,63})*$';
    public const QUEUE = '^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$';
    /** A shared printer name on a print server: QUEUE plus single spaces inside the name (never first or last). No quote, tab, slash or control character. */
    public const SMB_SHARE = '^[A-Za-z0-9](?:[A-Za-z0-9._ -]{0,78}[A-Za-z0-9._-])?$';
    public const DRIVER ='^[A-Za-z0-9][A-Za-z0-9 ()._+,/-]{0,199}$';
    public const IPP_PATH = '^/[A-Za-z0-9._/-]{0,200}$';

    /** Allowed keys of the PaperCut client config.properties values DMS writes. */
    public const PAPERCUT_KEYS = ['server-name', 'server-ip', 'server-port'];

    /** True for the job types that belong to the printing module (made only by the Printing pages, never by hand or remediation). */
    public static function isPrintJobType(?string $type): bool
    {
        return $type === self::JOB_SYNC || $type === self::JOB_CAPTURE;
    }

    /** True when an agent version (as reported, suffixes ignored) is at least $minimum. */
    public static function agentAtLeast(?string $version, string $minimum): bool
    {
        $v = trim((string) $version);

        return $v !== '' && version_compare(preg_replace('/[^0-9.].*$/', '', $v) ?: '0', $minimum, '>=');
    }

    /** True when a job of this type must never be retried automatically (the reconciler re-queues instead). */
    public static function disablesAutoRetry(?string $type): bool
    {
        return self::isPrintJobType($type);
    }

    public static function name(mixed $value): bool
    {
        return self::match(self::NAME, $value);
    }

    /** Hostname or IPv4 address (no IPv6, no userinfo, no port). */
    public static function host(mixed $value): bool
    {
        if (! self::match(self::HOST, $value)) {
            return false;
        }
        // Four number groups look like an IPv4 address: every group must be 0-255 (999.1.1.1 is not a host name either).
        if (preg_match('/^\d+\.\d+\.\d+\.\d+$/D', (string) $value) === 1) {
            return filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        }

        return true;
    }

    /** SMB share name, CUPS queue name or LPR queue name. */
    public static function queue(mixed $value): bool
    {
        return self::match(self::QUEUE, $value);
    }

    /** A shared printer (SMB share) name: the queue rule, and a name with spaces is allowed too (agents before SMB_SPACES_MIN_AGENT_VERSION refuse those). */
    public static function smbShare(mixed $value): bool
    {
        return self::match(self::SMB_SHARE, $value);
    }

    /** True when this share name needs an agent newer than the one the PC reports (a name with a space, agent before 1.13.1). */
    public static function smbShareNeedsNewerAgent(mixed $value, ?string $agentVersion): bool
    {
        return is_string($value) && str_contains($value, ' ') && ! self::agentAtLeast($agentVersion, self::SMB_SPACES_MIN_AGENT_VERSION);
    }

    /** A driver name; the empty string means "no driver named". */
    public static function driver(mixed $value): bool
    {
        return $value === '' || self::match(self::DRIVER, $value);
    }

    public static function port(mixed $value): bool
    {
        if (is_string($value) && ! preg_match('/^[0-9]{1,5}$/D', $value)) {
            return false;
        }
        if (! is_int($value) && ! is_string($value)) {
            return false;
        }
        $n = (int) $value;

        return $n >= 1 && $n <= 65535;
    }

    public static function protocol(mixed $value): bool
    {
        return is_string($value) && in_array($value, self::PROTOCOLS, true);
    }

    /**
     * Parse an IPP address: scheme ipp or ipps, a host, an optional port 1-65535 and a path. No userinfo, query or fragment.
     *
     * @return array{scheme:string,host:string,port:?int,path:string}|null null when the address is not acceptable
     */
    public static function parseIppUrl(mixed $value): ?array
    {
        if (! is_string($value) || strlen($value) > 400) {
            return null;
        }
        $hostCore = substr(self::HOST, 1, -1);
        $pathCore = substr(self::IPP_PATH, 1, -1);
        if (! preg_match('#^(ipps?)://('.$hostCore.')(?::([0-9]{1,5}))?('.$pathCore.')$#D', $value, $m)) {
            return null;
        }
        $port = ($m[3] ?? '') !== '' ? (int) $m[3] : null;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }

        return ['scheme' => $m[1], 'host' => $m[2], 'port' => $port, 'path' => $m[4]];
    }

    public static function ippUrl(mixed $value): bool
    {
        return self::parseIppUrl($value) !== null;
    }

    /**
     * The address a person pastes, as an IPP address: http:// becomes ipp:// and https:// becomes ipps:// (the same conversion for
     * the add-printer form, the quick add and an import); ipp:// and ipps:// stay. Anything else is returned unchanged, so the
     * IPP address check reports it. The scheme is lower-cased, the rest is not touched.
     */
    public static function toIppAddress(string $address): string
    {
        $address = trim($address);
        if (preg_match('#^(https?|ipps?)://(.*)$#Dis', $address, $m) !== 1) {
            return $address;
        }
        $scheme = strtolower($m[1]);

        return (($scheme === 'https' || $scheme === 'ipps') ? 'ipps' : 'ipp').'://'.$m[2];
    }

    /**
     * PaperCut client config: exactly the keys server-name, server-ip, server-port. Name and ip are a valid host or empty,
     * the port is digits 1-65535 as a string.
     *
     * @param  array<mixed>  $config
     */
    public static function paperCutConfig(mixed $config): bool
    {
        if (! is_array($config)) {
            return false;
        }
        $keys = array_keys($config);
        sort($keys);
        $expected = self::PAPERCUT_KEYS;
        sort($expected);
        if ($keys !== $expected) {
            return false;
        }
        foreach (['server-name', 'server-ip'] as $k) {
            if (! is_string($config[$k]) || ($config[$k] !== '' && ! self::host($config[$k]))) {
                return false;
            }
        }

        return is_string($config['server-port']) && preg_match('/^[0-9]{1,5}$/D', $config['server-port']) === 1 && self::port($config['server-port']);
    }

    /**
     * The IPP address of a queue on a CUPS connector: ipps://host:port/printers/queue (ipp:// when use_tls is false).
     *
     * @throws InvalidArgumentException when the connector is not a cups connector or its host or the queue is invalid
     */
    public static function buildCupsIppUrl(ConnectorInstance $instance, string $queue): string
    {
        if ($instance->connector !== 'cups') {
            throw new InvalidArgumentException('Only a CUPS print server can build an IPP address.');
        }
        $config = (array) ($instance->config ?? []);
        $host = trim((string) ($config['host'] ?? ''));
        $port = (int) ($config['ipp_port'] ?? 631);
        if (! self::host($host)) {
            throw new InvalidArgumentException('The CUPS server address is not a valid host name.');
        }
        if (! self::queue($queue)) {
            throw new InvalidArgumentException('The queue name is not valid.');
        }
        if (! self::port($port)) {
            throw new InvalidArgumentException('The CUPS IPP port is not valid.');
        }
        $tls = array_key_exists('use_tls', $config) ? (bool) $config['use_tls'] : true;

        return ($tls ? 'ipps' : 'ipp').'://'.$host.':'.$port.'/printers/'.$queue;
    }

    /**
     * Field errors of one printer, by field name. Empty means valid. Checks the shape per kind only: that the connector and the
     * driver package belong to the tenant is the tenant guard's job (Printer::tenantParents), and the address rules for ipp on a
     * CUPS connector are applied by building the URL with buildCupsIppUrl().
     *
     * @param  array<string,mixed>  $d
     * @return array<string,string>
     */
    public static function printerErrors(array $d): array
    {
        $e = [];
        $kind = $d['kind'] ?? null;
        if (trim((string) ($d['name'] ?? '')) === '') {
            $e['name'] = 'Give the printer a name.';
        } elseif (! self::name($d['name'] ?? null)) {
            $e['name'] = 'Use 1-64 English letters (a-z, no accents or Turkish letters such as ı, ö, ü), digits, spaces and . _ ( ) -, starting with a letter or digit.';
        }
        if (! in_array($kind, self::KINDS, true)) {
            $e['kind'] = 'The kind must be ipp, smb or tcpip.';

            return $e;
        }
        $empty = fn (string $k): bool => ! isset($d[$k]) || $d[$k] === '';
        if (! $empty('driver_name') && ! self::driver($d['driver_name'])) {
            $e['driver_name'] = 'The driver name has characters that are not allowed.';
        }
        if ($kind === 'ipp') {
            if (! $empty('ipp_url') && ! self::ippUrl($d['ipp_url'])) {
                $e['ipp_url'] = 'The IPP address must look like ipps://print.example.org/printers/lab1 or ipp://print.example.org/printers/lab1. An address that starts with https:// or http:// is accepted too and is turned into ipps:// or ipp://.';
            }
            if ($empty('ipp_url') && $empty('connector_instance_id')) {
                $e['ipp_url'] = 'Give an IPP address or choose a CUPS print server.';
            }
            if (! $empty('connector_instance_id') && $empty('queue_name')) {
                $e['queue_name'] = 'Give the queue name on the print server.';
            }
        }
        if ($kind === 'smb') {
            if ($empty('connector_instance_id')) {
                $e['connector_instance_id'] = 'Choose a print server.';
            }
            if (! self::smbShare($d['queue_name'] ?? null)) {
                $e['queue_name'] = 'The share name may use letters, digits, spaces and . _ - only.';
            }
        }
        if ($kind === 'tcpip') {
            if (! self::host($d['host'] ?? null)) {
                $e['host'] = 'Give a host name or an IPv4 address.';
            }
            if (! self::port($d['port'] ?? 9100)) {
                $e['port'] = 'The port must be 1-65535.';
            }
            if (! self::protocol($d['protocol'] ?? 'raw')) {
                $e['protocol'] = 'The protocol must be raw or lpr.';
            }
            if (! $empty('lpr_queue') && ! self::queue($d['lpr_queue'])) {
                $e['lpr_queue'] = 'The LPR queue name has characters that are not allowed.';
            }
            if ($empty('driver_name')) {
                $e['driver_name'] = 'A direct TCP/IP printer needs the name of an installed driver.';
            }
        }
        if ($kind !== 'smb' && ! $empty('queue_name') && ! self::queue($d['queue_name'])) {
            $e['queue_name'] = 'The queue name may use letters, digits . _ - only.';
        }

        return $e;
    }

    private static function match(string $pattern, mixed $value): bool
    {
        return is_string($value) && preg_match('/'.str_replace('/', '\/', $pattern).'/D', $value) === 1;
    }
}
