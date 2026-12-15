<?php

namespace App\Services\Power;

use App\Models\Backup\DeviceBackupKey;
use App\Models\ControlPlaneSetting;
use App\Services\AuditLogger;
use App\Services\Backup\EndpointBackupService;
use Illuminate\Support\Facades\Crypt;

/**
 * The organization's BIOS administrator password, only for Dell, HP and Lenovo BIOS that have one. It is stored encrypted with the application
 * key, never shown again, and leaves the server only sealed to one PC's own key ("dms-bios-v1", the twin of "dms-backup-v1": P-256 ECDH + HKDF-SHA256 +
 * AES-256-GCM, info "dms-bios-v1|kid|device id (lower case)|bios"). It is not written to logs, audit records, job results or any page.
 */
final class BiosPassword
{
    public const KEY = 'power.bios_password';
    public const SCHEME = 'dms-bios-v1';
    public const PURPOSE = 'bios';
    public const MAX_LENGTH = 64;

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function isSet(): bool
    {
        $v = ControlPlaneSetting::query()->find(self::KEY)?->value;

        return is_array($v) && is_string($v['value'] ?? null) && $v['value'] !== '';
    }

    public function save(string $password, ?int $by): void
    {
        ControlPlaneSetting::query()->updateOrCreate(['key' => self::KEY], ['value' => ['value' => Crypt::encryptString($password)], 'updated_by' => $by]);
        $this->audit->log('power.bios_password.set', 'power_schedule', 'settings', null, ['bios_password' => 'set'], $by);
    }

    public function clear(?int $by): void
    {
        ControlPlaneSetting::query()->where('key', self::KEY)->delete();
        $this->audit->log('power.bios_password.clear', 'power_schedule', 'settings', null, ['bios_password' => 'cleared'], $by);
    }

    /** The password sealed to this PC's key, or null when no password is set. Throws when it is set but the PC has no key yet. */
    public function sealedFor(string $deviceId, DeviceBackupKey $key): ?string
    {
        $plain = $this->plain();
        if ($plain === null) {
            return null;
        }

        return EndpointBackupService::sealTo($plain, $key, $deviceId, self::SCHEME, self::PURPOSE);
    }

    private function plain(): ?string
    {
        $v = ControlPlaneSetting::query()->find(self::KEY)?->value;
        $raw = is_array($v) && is_string($v['value'] ?? null) ? $v['value'] : '';
        if ($raw === '') {
            return null;
        }
        try {
            return Crypt::decryptString($raw);
        } catch (\Throwable) {
            return null;
        }
    }
}
