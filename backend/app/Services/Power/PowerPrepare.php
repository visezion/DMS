<?php

namespace App\Services\Power;

use App\Models\Backup\DeviceBackupKey;
use App\Models\Device;
use App\Models\Power\PowerReadiness;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Classroom\ClassroomJobs;

/**
 * Queues the power_prepare job (check = read only, apply = make the PC ready for Wake-on-LAN, undo = restore what apply saved).
 *
 * A PC with an agent older than 1.15.0 gets no job. When the BIOS opt-in is on and the organization has a BIOS password, the password goes to the PC
 * sealed to the PC's own key (see BiosPassword). Every readiness result carries that key, so a PC DMS has not checked yet has none: it is told to run
 * Check first (unless its last report says the BIOS has no password, then the switch is sent without one). The audit record says only
 * "BIOS password used: yes/no".
 */
final class PowerPrepare
{
    public const QUEUED = 'queued';
    public const NEEDS_AGENT = 'needs_agent';
    public const NEEDS_CHECK = 'needs_check';

    public function __construct(
        private readonly ClassroomJobs $jobs,
        private readonly BiosPassword $bios,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @param  list<string>  $deviceIds
     * @return array<string,array{status:string,hostname:string,job_id?:string}> per PC
     */
    public function request(array $deviceIds, string $mode, bool $bios, ?User $actor): array
    {
        if (! in_array($mode, PowerWake::MODES, true)) {
            throw new \InvalidArgumentException('Unknown mode.');
        }
        $out = [];
        foreach (Device::query()->whereIn('id', $deviceIds)->orderBy('hostname')->get() as $device) {
            $out[(string) $device->id] = $this->one($device, $mode, $bios && $mode !== 'check', $actor) + ['hostname' => (string) $device->hostname];
        }

        return $out;
    }

    /** @return array{status:string,job_id?:string} */
    private function one(Device $device, string $mode, bool $bios, ?User $actor): array
    {
        if (PowerWake::refusal($device) !== null) {
            return ['status' => self::NEEDS_AGENT];
        }
        $sealed = null;
        if ($bios && $this->bios->isSet()) {
            $key = DeviceBackupKey::query()->where('device_id', $device->id)->first();
            if ($key !== null) {
                $sealed = $this->bios->sealedFor((string) $device->id, $key);
            } elseif (PowerReadiness::query()->find($device->id)?->report['bios']['password_set'] ?? true) {
                return ['status' => self::NEEDS_CHECK];
            }
        }
        $job = $this->jobs->queue($device, PowerWake::JOB_TYPE, [
            'schema' => PowerWake::PAYLOAD_SCHEMA, 'mode' => $mode, 'nic' => true, 'fast_startup_off' => true,
            'bios' => ['enable' => $bios, 'password_sealed' => $sealed],
        ], $actor?->id, now()->addHours(2), 70);
        $this->audit->log('power.prepare.'.$mode, 'device', (string) $device->id, null, [
            'job_id' => (string) $job->id, 'bios_requested' => $bios, 'bios_password_used' => $sealed !== null ? 'yes' : 'no',
        ], $actor?->id);

        return ['status' => self::QUEUED, 'job_id' => (string) $job->id];
    }
}
