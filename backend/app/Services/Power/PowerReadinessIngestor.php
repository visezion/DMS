<?php

namespace App\Services\Power;

use App\Models\Backup\DeviceBackupKey;
use App\Models\Device;
use App\Services\Backup\EndpointBackupService;
use App\Models\DmsJob;
use App\Models\Power\PowerReadiness;
use Carbon\CarbonImmutable;

/**
 * Stores what a PC reported for a power_prepare job (check, apply or undo). The report is never trusted: only the fields DMS uses are kept,
 * every string is cut to 200 characters without control characters, every list to 16 entries and every enum value outside its list becomes
 * "unknown". Anything else the agent sends (sleep states, wake-timer data, ...) is ignored.
 */
final class PowerReadinessIngestor
{
    public const MAX_TEXT = 200;
    public const MAX_ITEMS = 16;

    public const FAST_STARTUP = ['off', 'on', 'forced_on_by_policy', 'unknown'];
    public const BIOS_VENDORS = ['dell', 'hp', 'lenovo', 'other'];
    public const BIOS_WOL = ['enabled', 'disabled', 'unknown'];
    public const BIOS_STATUS = ['not_requested', 'enabled', 'changed', 'pending_restart', 'password_required', 'not_supported', 'failed'];
    public const WOL_FROM_OFF = ['ready', 'needs_bios', 'no_wired_nic', 'unknown'];

    /** Called from the check-in for every finished job; ignores anything that is not a power_prepare job for this PC. */
    public function ingestJobResult(Device $device, DmsJob $job, ?array $result, string $runStatus): void
    {
        if (! PowerWake::isPrepareJobType($job->job_type) || (string) $job->target_id !== (string) $device->id) {
            return;
        }
        $runStatus = strtolower($runStatus);
        if (in_array($runStatus, ['running', 'pending', 'queued', 'acked'], true)) {
            return;
        }
        $this->forgetSealedPassword($job);
        $mode = is_array($job->payload) && in_array($job->payload['mode'] ?? null, PowerWake::MODES, true) ? (string) $job->payload['mode'] : null;

        $report = $runStatus === 'success' && is_array($result) ? self::clean($result) : null;
        if ($report !== null) {
            $this->storeDeviceKey($device, $result['device_key'] ?? null);
        }
        $row = PowerReadiness::query()->firstOrNew(['device_id' => $device->id]);
        if ($report === null) {
            $message = is_array($result) ? self::text($result['message'] ?? $result['error'] ?? '') : '';
            $row->forceFill([
                'checked_at' => now(), 'mode' => $mode ?? $row->mode,
                'report' => ['errors' => [$message !== '' ? $message : 'The PC could not run the check.']] + (is_array($row->report) ? $row->report : []),
            ])->save();

            return;
        }
        $row->forceFill([
            'checked_at' => $report['checked_at'], 'mode' => $report['mode'] ?? $mode, 'report' => $report,
            'wol_from_off' => $report['methods']['wol_from_off'], 'bios_status' => $report['bios']['status'],
        ])->save();
    }

    /**
     * @param  array<string,mixed>  $in
     * @return array<string,mixed>
     */
    public static function clean(array $in): array
    {
        $nics = [];
        foreach (array_slice(is_array($in['nics'] ?? null) ? array_values($in['nics']) : [], 0, self::MAX_ITEMS) as $n) {
            if (! is_array($n)) {
                continue;
            }
            $nics[] = [
                'name' => self::text($n['name'] ?? ''), 'mac' => self::mac($n['mac'] ?? ''), 'link_up' => (bool) ($n['link_up'] ?? false),
                'wake_allowed' => (bool) ($n['wake_allowed'] ?? false), 'magic_only' => (bool) ($n['magic_only'] ?? false), 'wake_magic' => (bool) ($n['wake_magic'] ?? false),
                'changed' => self::texts($n['changed'] ?? []), 'pending_restart' => (bool) ($n['pending_restart'] ?? false),
                'error' => ($n['error'] ?? null) === null ? null : self::text($n['error']),
            ];
        }
        $bios = is_array($in['bios'] ?? null) ? $in['bios'] : [];
        $methods = is_array($in['methods'] ?? null) ? $in['methods'] : [];
        $at = null;
        try {
            $at = isset($in['checked_at']) && is_string($in['checked_at']) ? CarbonImmutable::parse($in['checked_at'])->utc() : null;
        } catch (\Throwable) {
            $at = null;
        }

        return [
            'schema' => PowerWake::REPORT_SCHEMA,
            'mode' => in_array($in['mode'] ?? null, PowerWake::MODES, true) ? (string) $in['mode'] : null,
            'checked_at' => ($at !== null && $at->lte(now()->addMinutes(5)) ? $at : CarbonImmutable::now())->toIso8601String(),
            'nics' => $nics,
            'fast_startup' => self::enum($in['fast_startup'] ?? null, self::FAST_STARTUP, 'unknown'),
            'freeze_active' => (bool) ($in['freeze_active'] ?? false),
            'bios' => [
                'vendor' => self::enum($bios['vendor'] ?? null, self::BIOS_VENDORS, 'other'), 'interface' => (bool) ($bios['interface'] ?? false),
                'wol' => self::enum($bios['wol'] ?? null, self::BIOS_WOL, 'unknown'), 'password_set' => isset($bios['password_set']) ? (bool) $bios['password_set'] : null,
                'status' => self::enum($bios['status'] ?? null, self::BIOS_STATUS, 'not_requested'), 'message' => self::text($bios['message'] ?? ''),
            ],
            'methods' => ['wol_from_off' => self::enum($methods['wol_from_off'] ?? null, self::WOL_FROM_OFF, 'unknown')],
            'changed' => (bool) ($in['changed'] ?? false),
            'errors' => self::texts($in['errors'] ?? []),
        ];
    }

    /**
     * The PC's own public key (the same device key the backup module seals to), reported with every readiness result. Stored only when it is a
     * P-256 public key with a plausible id; the BIOS password is sealed to it.
     */
    private function storeDeviceKey(Device $device, mixed $key): void
    {
        if (! is_array($key)) {
            return;
        }
        $pub = is_string($key['public_key'] ?? null) ? trim($key['public_key']) : '';
        $kid = is_string($key['key_id'] ?? null) ? strtolower(trim($key['key_id'])) : '';
        if ($pub === '' || strlen($pub) > 400 || preg_match('/^[0-9a-f]{8,32}$/', $kid) !== 1 || EndpointBackupService::publicKeyPem($pub) === null) {
            return;
        }
        DeviceBackupKey::query()->updateOrCreate(['device_id' => $device->id], ['tenant_id' => $device->tenant_id, 'key_id' => $kid, 'public_key_b64' => $pub]);
    }

    /** The sealed BIOS password is of no further use once the job ran: remove it from the stored job. */
    private function forgetSealedPassword(DmsJob $job): void
    {
        $payload = is_array($job->payload) ? $job->payload : [];
        if (isset($payload['bios']['password_sealed']) && $payload['bios']['password_sealed'] !== null) {
            $payload['bios']['password_sealed'] = '[removed]';
            $job->forceFill(['payload' => $payload])->save();
        }
    }

    public static function text(mixed $v): string
    {
        $s = is_scalar($v) ? (string) $v : '';
        $s = trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $s));

        return mb_substr($s, 0, self::MAX_TEXT);
    }

    /** @return list<string> */
    private static function texts(mixed $v): array
    {
        $out = [];
        foreach (array_slice(is_array($v) ? array_values($v) : [], 0, self::MAX_ITEMS) as $item) {
            $t = self::text($item);
            if ($t !== '') {
                $out[] = $t;
            }
        }

        return $out;
    }

    private static function mac(mixed $v): string
    {
        $m = strtoupper(self::text($v));

        return preg_match('/^[0-9A-F]{2}([-:][0-9A-F]{2}){5}$/', $m) === 1 ? $m : '';
    }

    /** @param list<string> $allowed */
    private static function enum(mixed $v, array $allowed, string $fallback): string
    {
        return is_string($v) && in_array($v, $allowed, true) ? $v : $fallback;
    }
}
