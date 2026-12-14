<?php

declare(strict_types=1);

namespace App\Services\Printing;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Printing\PrintCapture;
use App\Models\Printing\PrintTicket;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * "Read options from a PC": queues the read-only job print_capture for one printer on one PC and stores what the PC reports
 * (docs/strategy/PRINTING.md, "Agent job print_capture"). The result is bounded and cleaned here again: names and namespaces must
 * pass the PrintSettings rules, display text is trimmed and stripped of control characters, the PrintTicket must pass
 * PrintTicketXml. A result for another PC, another job or a capture that is already finished is ignored.
 */
final class PrintCaptureService
{
    public const MAX_FEATURES = 100;
    public const MAX_OPTIONS = 200;

    public function __construct(private readonly PrintSyncService $sync, private readonly AuditLogger $audit)
    {
    }

    /** @throws ValidationException */
    public function request(Device $device, string $printerName, ?int $userId = null): PrintCapture
    {
        $printerName = trim($printerName);
        if (! self::validPrinterName($printerName)) {
            throw ValidationException::withMessages(['printer_name' => 'Choose a printer from the list of this PC.']);
        }
        $refusal = $this->sync->deviceRefusal($device);
        if ($refusal === null && ! PrintingRules::agentAtLeast($device->agent_version, PrintingRules::SETTINGS_MIN_AGENT_VERSION)) {
            $refusal = '"'.$device->hostname.'" runs agent "'.($device->agent_version ?: 'unknown').'". Reading printer options needs agent '.PrintingRules::SETTINGS_MIN_AGENT_VERSION.' or newer.';
        }
        if ($refusal !== null) {
            throw ValidationException::withMessages(['device_id' => $refusal]);
        }

        $capture = DB::transaction(function () use ($device, $printerName, $userId): PrintCapture {
            $job = DmsJob::query()->create([
                'id' => (string) Str::uuid(),
                'tenant_id' => $device->tenant_id,
                'job_type' => PrintingRules::JOB_CAPTURE,
                'status' => 'queued',
                'priority' => 60,
                'payload' => ['printer_name' => $printerName],
                'target_type' => 'device',
                'target_id' => $device->id,
                'created_by' => $userId,
                'expires_at' => now()->addMinutes(60),
            ]);
            JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

            return PrintCapture::query()->create([
                'id' => (string) Str::uuid(), 'tenant_id' => $device->tenant_id, 'device_id' => $device->id, 'printer_name' => $printerName,
                'job_id' => $job->id, 'status' => 'pending', 'created_by' => $userId,
            ]);
        });
        $this->audit->log('printing.capture.requested', 'device', (string) $device->id, null, ['printer' => $printerName, 'capture_id' => $capture->id], $userId);

        return $capture;
    }

    /** Captures the PC never answered within an hour are marked failed, so they stop hiding an earlier finished one. */
    public function expireStale(): int
    {
        return PrintCapture::query()->where('status', 'pending')->where('created_at', '<', now()->subMinutes(60))
            ->update(['status' => 'failed', 'message' => 'The PC did not answer within an hour. Check that it is online, then read the options again.', 'updated_at' => now()]);
    }

    /** Stores the reported options (called from the check-in when a print_capture result arrives). */
    public function ingestJobResult(Device $device, DmsJob $job, ?array $result, string $runStatus): void
    {
        if ($job->job_type !== PrintingRules::JOB_CAPTURE || (string) $job->target_id !== (string) $device->id) {
            return;
        }
        $runStatus = strtolower($runStatus);
        if (in_array($runStatus, ['running', 'pending', 'queued', 'acked'], true)) {
            return;
        }
        $capture = PrintCapture::query()->where('job_id', $job->id)->where('device_id', $device->id)->where('status', 'pending')->first();
        if ($capture === null) {
            return;
        }
        if (! in_array($runStatus, ['success', 'completed'], true) || ! is_array($result)) {
            $message = is_array($result) ? self::text($result['error'] ?? $result['message'] ?? '', 500) : '';
            $capture->forceFill(['status' => 'failed', 'message' => $message !== '' ? $message : 'The PC could not read the printer options.'])->save();

            return;
        }

        $features = $this->features($result['features'] ?? null);
        $current = $this->current($result['current'] ?? null);
        $ticketId = null;
        $xml = is_string($result['print_ticket'] ?? null) ? $result['print_ticket'] : '';
        $note = ($result['print_ticket_truncated'] ?? false) === true ? 'The current settings were too large to read completely.' : '';
        if ($xml !== '') {
            try {
                $clean = PrintTicketXml::clean($xml);
                $ticketId = (string) PrintTicket::query()->create([
                    'id' => (string) Str::uuid(), 'tenant_id' => $device->tenant_id, 'name' => mb_substr('Settings of '.$capture->printer_name.' on '.$device->hostname, 0, 80),
                    'source' => 'captured', 'source_device_id' => $device->id, 'source_printer' => $capture->printer_name,
                    'xml' => $clean, 'sha256' => hash('sha256', $clean),
                ])->id;
            } catch (InvalidArgumentException $e) {
                $note = 'The current settings were not kept: '.$e->getMessage();
            }
        }
        $capture->forceFill([
            'status' => 'done', 'message' => $note === '' ? null : mb_substr($note, 0, 500), 'driver' => self::text($result['driver'] ?? '', 200) ?: null,
            'capabilities' => $features, 'current' => $current, 'print_ticket_id' => $ticketId,
        ])->save();
    }

    /** Print Schema features that can hold the paper tray, in the order the agent tries them (PrintTicketBuilder). */
    public const TRAY_FEATURES = ['PageInputBin', 'DocumentInputBin', 'JobInputBin'];

    /** The options of a finished capture by Print Schema name ("PageInputBin"; a list of names: the first one that has options), for the profile form. */
    public static function optionsOf(?PrintCapture $capture, string|array $feature): array
    {
        foreach ((array) $feature as $wanted) {
            foreach ((array) ($capture?->capabilities ?? []) as $f) {
                if (($f['name'] ?? null) === $wanted && ($f['ns'] ?? null) === PrintSettings::PSK) {
                    $options = array_values(array_filter((array) ($f['options'] ?? []), fn ($o) => ($o['name'] ?? '') !== ''));
                    if ($options !== []) {
                        return $options;
                    }
                }
            }
        }

        return [];
    }

    /** The tray feature the printer really has (some, such as Xerox, report JobInputBin), or null. The agent applies input_bin to the same one. */
    public static function trayFeature(?PrintCapture $capture): ?string
    {
        foreach (self::TRAY_FEATURES as $name) {
            if (self::optionsOf($capture, $name) !== []) {
                return $name;
            }
        }

        return null;
    }

    /** Features that are not one of the standard settings (vendor options), for the advanced part of the form. */
    public static function vendorFeatures(?PrintCapture $capture): array
    {
        $standard = ['PageOutputColor', 'JobDuplexAllDocumentsContiguously', 'PageMediaSize', 'PageOrientation', 'DocumentCollate', 'PageOutputQuality', 'JobNUpAllDocumentsContiguously', 'PageInputBin', 'PageMediaType'];
        $tray = self::trayFeature($capture);
        $out = [];
        foreach ((array) ($capture?->capabilities ?? []) as $f) {
            if ($tray !== null && ($f['ns'] ?? '') === PrintSettings::PSK && ($f['name'] ?? '') === $tray) {
                continue; // shown as "Paper tray"
            }
            if (($f['ns'] ?? '') === PrintSettings::PSK && in_array($f['name'] ?? '', $standard, true)) {
                continue;
            }
            $options = array_values(array_filter((array) ($f['options'] ?? []), fn ($o) => ($o['name'] ?? '') !== ''));
            if ($options !== []) {
                $out[] = ['ns' => $f['ns'], 'name' => $f['name'], 'display' => $f['display'] ?? $f['name'], 'options' => $options];
            }
        }

        return $out;
    }

    public static function validPrinterName(string $name): bool
    {
        if (PrintingRules::name($name)) {
            return true;
        }
        // A shared queue: \\host\queue
        return preg_match('/^\\\\\\\\([^\\\\]+)\\\\([^\\\\]+)$/D', $name, $m) === 1 && PrintingRules::host($m[1]) && PrintingRules::smbShare($m[2]);
    }

    /** @return list<array{ns:string,name:string,display:string,options:list<array{ns:string,name:string,display:string}>}> */
    private function features(mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? array_slice($list, 0, self::MAX_FEATURES) : [] as $f) {
            $ref = is_array($f) ? PrintSettings::ref(['ns' => $f['ns'] ?? null, 'name' => $f['name'] ?? null]) : null;
            if ($ref === null) {
                continue;
            }
            $options = [];
            foreach (is_array($f['options'] ?? null) ? array_slice($f['options'], 0, self::MAX_OPTIONS) : [] as $o) {
                if (! is_array($o)) {
                    continue;
                }
                $name = (string) ($o['name'] ?? '');
                $oref = $name === '' ? ['ns' => '', 'name' => ''] : PrintSettings::ref(['ns' => $o['ns'] ?? null, 'name' => $name]);
                if ($oref === null) {
                    continue;
                }
                $options[] = $oref + ['display' => self::text($o['display'] ?? '', 200) ?: $oref['name']];
            }
            $out[] = $ref + ['display' => self::text($f['display'] ?? '', 200) ?: $ref['name'], 'options' => $options];
        }

        return $out;
    }

    /** @return array<string,mixed> only values that pass PrintSettings */
    private function current(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $keep = array_intersect_key($value, array_flip(['color', 'duplex', 'paper_size', 'orientation', 'collate', 'quality', 'pages_per_sheet']));
        $out = [];
        foreach ($keep as $k => $v) {
            try {
                $out += PrintSettings::normalize([$k => $v]);
            } catch (PrintSettingsException) {
                // a value the dashboard does not know is left out
            }
        }

        return $out;
    }

    private static function text(mixed $value, int $max): string
    {
        $s = is_scalar($value) ? (string) $value : '';
        $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';

        return mb_substr(trim($s), 0, $max);
    }
}
