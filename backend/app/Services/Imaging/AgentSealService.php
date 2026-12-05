<?php

namespace App\Services\Imaging;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DeviceIdentity;
use App\Models\DmsJob;
use App\Models\EnrollmentToken;
use App\Models\Imaging\AgentSealProfile;
use App\Models\Imaging\ImageDeployment;
use App\Models\JobRun;
use App\Services\AuditLogger;
use App\Services\Identity\Logon\LogonJobService;
use App\Services\Protection\MaintenanceTaskBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sealed agent for golden images. A reference PC carries the DMS agent without any identity, only the server address, the server trust
 * and the image enrolment token of a profile (multi-use, scoped to one group, with an expiry). The agent stays silent until sysprep
 * /generalize gave Windows a new machine SID; every PC made from the image then creates its own keys and enrols into the group. The
 * token is baked into images, so it is stable for the profile's lifetime (stored encrypted, shown again only to imaging.deploy, audited)
 * and revoking the profile stops every image that carries it.
 *
 * Keep the record: when a PC made from the image reports the SMBIOS UUID and serial number of a device that is in the profile's group
 * and has been silent for a while, it takes over that device record (re-imaged with another tool), with its old keys revoked. Otherwise
 * it becomes a new device.
 */
class AgentSealService
{
    public const MIN_AGENT_VERSION = '1.8.1';
    public const JOB_TYPE = 'agent_seal';
    /** A device record is only taken over when it has been silent at least this long (a working PC keeps its record). */
    public const REUSE_SILENT_MINUTES = 15;

    private const JUNK_SERIALS = ['', '0', 'none', 'default string', 'to be filled by o.e.m.', 'system serial number', '0123456789', 'not specified', 'n/a', 'oem'];
    private const JUNK_UUIDS = ['00000000-0000-0000-0000-000000000000', 'ffffffff-ffff-ffff-ffff-ffffffffffff', '03000200-0400-0500-0006-000700080009'];

    public function __construct(private readonly AuditLogger $audit, private readonly DomainRejoinService $rejoin)
    {
    }

    /** @return array{0:AgentSealProfile,1:string} the profile and its plain token (shown right away) */
    public function create(string $name, string $groupId, int $maxUses, int $days, bool $domainJoin, bool $reuseRecords, ?int $actor): array
    {
        if (! DeviceGroup::query()->whereKey($groupId)->exists()) {
            throw new ImagingException('Choose the group the PCs made from the image join.');
        }
        if ($maxUses < 1 || $maxUses > 5000 || $days < 1 || $days > 730) {
            throw new ImagingException('A sealed-agent profile enrols 1 to 5000 PCs and is valid 1 to 730 days (images live long: choose the time the image will be used).');
        }
        if ($domainJoin && ($reason = $this->rejoin->unavailableReason()) !== null) {
            throw new ImagingException('Domain join cannot be prepared: '.$reason);
        }

        $plain = 'dmsimg_'.Str::random(56);
        $expires = now()->addDays($days);

        return DB::transaction(function () use ($name, $groupId, $maxUses, $domainJoin, $reuseRecords, $actor, $plain, $expires) {
            $token = EnrollmentToken::query()->create([
                'id' => (string) Str::uuid(), 'token_hash' => hash('sha256', $plain), 'expires_at' => $expires, 'created_by' => $actor,
                'purpose' => 'seal', 'group_id' => $groupId, 'max_uses' => $maxUses,
            ]);
            $profile = AgentSealProfile::query()->create([
                'id' => (string) Str::orderedUuid(), 'name' => mb_substr(trim($name) ?: 'Sealed agent', 0, 120), 'group_id' => $groupId,
                'enrollment_token_id' => $token->id, 'token_encrypted' => $plain, 'max_uses' => $maxUses, 'domain_join' => $domainJoin,
                'reuse_records' => $reuseRecords, 'expires_at' => $expires, 'created_by' => $actor,
            ]);
            $this->audit->log('imaging.seal.profile_created', 'agent_seal_profile', $profile->id, null, $profile->only(['name', 'group_id', 'max_uses', 'domain_join', 'reuse_records']) + ['expires_at' => $expires->toIso8601String()], $actor);

            return [$profile, $plain];
        });
    }

    /** The plain token again (for the install command on another reference PC). Audited. */
    public function revealToken(AgentSealProfile $profile, ?int $actor): string
    {
        if ($profile->state() !== 'active') {
            throw new ImagingException('This profile is '.$profile->state().': its token no longer enrols PCs.');
        }
        $this->audit->log('imaging.seal.token_viewed', 'agent_seal_profile', $profile->id, null, null, $actor);

        return (string) $profile->token_encrypted;
    }

    public function revoke(AgentSealProfile $profile, ?int $actor): void
    {
        $profile->forceFill(['revoked_at' => now()])->save();
        EnrollmentToken::query()->whereKey($profile->enrollment_token_id)->update(['revoked_at' => now()]);
        $this->audit->log('imaging.seal.profile_revoked', 'agent_seal_profile', $profile->id, null, null, $actor);
    }

    /** The commands that install a sealed agent on a fresh reference PC (with the agent package extracted to the current folder). */
    public function installCommands(string $plainToken): string
    {
        $api = rtrim(app(MaintenanceTaskBuilder::class)->artifactBaseUrl(), '/').'/api/v1';

        return implode("\n", [
            '# As administrator, in the folder of the extracted DMS agent package:',
            "Set-Content -LiteralPath \"\$env:TEMP\\dms-seal-token.txt\" -Value '".$plainToken."' -NoNewline",
            "powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\\installer\\windows-service-install.ps1 -Sealed -SealTokenFile \"\$env:TEMP\\dms-seal-token.txt\" -ApiBaseUrl '".$api."'",
            "Remove-Item -LiteralPath \"\$env:TEMP\\dms-seal-token.txt\" -Force",
            '# Check (the agent stays silent until sysprep):',
            "& 'C:\\Program Files\\DMS Agent\\Dms.Agent.Service.exe' seal-status",
            '# Then: sysprep /generalize /oobe /shutdown and capture the image.',
        ]);
    }

    /** Why this enrolled PC cannot be sealed from the dashboard now, or null. */
    public function sealBlocker(Device $device, AgentSealProfile $profile): ?string
    {
        $version = (string) $device->agent_version;
        if ($version === '' || version_compare(self::numeric($version), self::MIN_AGENT_VERSION, '<')) {
            return 'It runs agent '.($version !== '' ? $version : 'unknown').'; sealing needs agent '.self::MIN_AGENT_VERSION.' or newer.';
        }
        if ($profile->state() !== 'active') {
            return 'The profile is '.$profile->state().'.';
        }
        if (! empty($device->tags['imaging']['sealed_at'] ?? null)) {
            return 'It is already sealed.';
        }
        if (ImageDeployment::query()->where('device_id', $device->id)->whereIn('status', ImageDeployment::ACTIVE)->exists()) {
            return 'A re-image or capture of this PC is in progress.';
        }
        if (DmsJob::query()->where('job_type', self::JOB_TYPE)->where('target_id', $device->id)->whereIn('status', ['queued', 'running'])->exists()) {
            return 'A seal of this PC is already waiting.';
        }

        return null;
    }

    /** Seals an enrolled reference PC (job agent_seal). Its device record stops reporting afterwards. */
    public function dispatchSeal(Device $device, AgentSealProfile $profile, string $reason, ?int $actor): DmsJob
    {
        if (($blocker = $this->sealBlocker($device, $profile)) !== null) {
            throw new ImagingException($blocker);
        }
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(), 'job_type' => self::JOB_TYPE, 'status' => 'queued', 'priority' => 70,
            'payload' => ['profile_id' => $profile->id, 'reason' => mb_substr($reason, 0, 500)],
            'target_type' => 'device', 'target_id' => $device->id, 'created_by' => $actor, 'expires_at' => now()->addDays(2),
        ]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);
        $this->audit->log('imaging.seal.requested', 'device', $device->id, null, ['profile' => $profile->name, 'reason' => mb_substr($reason, 0, 300), 'job_id' => $job->id], $actor, $device->id);

        return $job;
    }

    /** The token for this PC's waiting agent_seal job (handed out once per job). */
    public function sealToken(Device $device): string
    {
        // Claimed under a row lock so two requests cannot both get the token.
        [$job, $profile] = DB::transaction(function () use ($device) {
            $job = DmsJob::query()->where('job_type', self::JOB_TYPE)->where('target_id', $device->id)->whereIn('status', ['queued', 'running'])->latest()->lockForUpdate()->first();
            if ($job === null) {
                throw new ImagingException('No seal is waiting for this computer.', 404);
            }
            if (! empty($job->payload['token_issued_at'])) {
                throw new ImagingException('The image token was already handed out for this seal.', 409);
            }
            $profile = AgentSealProfile::query()->find((string) ($job->payload['profile_id'] ?? ''));
            if ($profile === null || $profile->state() !== 'active') {
                throw new ImagingException('The sealed-agent profile of this seal is no longer active.', 409);
            }
            $job->forceFill(['payload' => $job->payload + ['token_issued_at' => now()->toIso8601String()]])->save();

            return [$job, $profile];
        });
        $this->audit->log('imaging.seal.token_issued', 'device', $device->id, null, ['profile' => $profile->name], null, $device->id);

        return (string) $profile->token_encrypted;
    }

    /** agent_seal finished: on success the PC has no identity any more, so its old keys are revoked and the record is marked sealed. */
    public function onSealJobResult(DmsJob $job, JobRun $run, bool $ok, string $message): void
    {
        $device = Device::query()->find($run->device_id);
        if ($device === null) {
            return;
        }
        if (! $ok) {
            $this->audit->log('imaging.seal.failed', 'device', $device->id, null, ['error' => mb_substr($message, 0, 300)], null, $device->id);

            return;
        }
        $tags = is_array($device->tags) ? $device->tags : [];
        $tags['imaging'] = array_merge(is_array($tags['imaging'] ?? null) ? $tags['imaging'] : [], [
            'sealed_at' => now()->toIso8601String(), 'seal_profile_id' => (string) ($job->payload['profile_id'] ?? ''),
        ]);
        $device->forceFill(['tags' => $tags])->save();
        DeviceIdentity::query()->where('device_id', $device->id)->update(['revoked' => true, 'valid_to' => now()]);
        try {
            app(\App\Services\Pki\PkiService::class)->revokeDevice($device->id, 'Agent sealed for a golden image');
        } catch (Throwable $e) {
            report($e);
        }
        $this->audit->log('imaging.seal.done', 'device', $device->id, null, ['job_id' => $job->id], null, $device->id);
    }

    /**
     * A PC made from a sealed image enrols: the device record it takes over (same SMBIOS UUID and serial number, in the profile's group,
     * silent for a while), or null for a new record.
     *
     * @param  array<string,mixed>  $facts  the enrolment's device_facts
     */
    public function reusableDevice(EnrollmentToken $token, array $facts): ?Device
    {
        $profile = AgentSealProfile::query()->where('enrollment_token_id', $token->id)->first();
        if ($profile === null || ! $profile->reuse_records) {
            return null;
        }
        $uuid = strtolower(trim((string) ($facts['inventory']['device_identity']['smbios_uuid'] ?? '')));
        $serial = trim((string) ($facts['serial_number'] ?? ''));
        if (in_array($uuid, self::JUNK_UUIDS, true) || preg_match('/^[0-9a-f-]{36}$/', $uuid) !== 1 || in_array(strtolower($serial), self::JUNK_SERIALS, true)) {
            return null;
        }
        $members = DB::table('device_group_memberships')->where('device_group_id', $profile->group_id)->pluck('device_id')->all();
        if ($members === []) {
            return null;
        }
        $silentSince = now()->subMinutes(self::REUSE_SILENT_MINUTES);

        return Device::query()->whereIn('id', $members)->where('serial_number', $serial)
            ->where(fn ($q) => $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', $silentSince))
            ->get()
            ->first(fn (Device $d) => strtolower(trim((string) ($d->tags['inventory']['device_identity']['smbios_uuid'] ?? ''))) === $uuid);
    }

    /** After a PC made from a sealed image enrolled: remember the profile, and join it to the domain when the profile asks for it. */
    public function onSealEnrolled(EnrollmentToken $token, Device $device, bool $reused): void
    {
        $profile = AgentSealProfile::query()->where('enrollment_token_id', $token->id)->first();
        $tags = is_array($device->tags) ? $device->tags : [];
        $imaging = is_array($tags['imaging'] ?? null) ? $tags['imaging'] : [];
        unset($imaging['sealed_at']);
        $tags['imaging'] = array_merge($imaging, ['seal_profile_id' => $profile?->id, 'enrolled_from_sealed_image_at' => now()->toIso8601String()]);
        $device->forceFill(['tags' => $tags])->save();
        $this->audit->log('imaging.seal.enrolled', 'device', $device->id, null, ['profile' => $profile?->name, 'hostname' => $device->hostname, 'kept_record' => $reused], null, $device->id);

        if ($profile !== null && $profile->domain_join && LogonJobService::domainJoinedOf($device) !== true && $this->rejoin->unavailableReason() === null) {
            $job = DmsJob::query()->create([
                'id' => (string) Str::uuid(), 'job_type' => ImageDeploymentService::JOB_DOMAIN_JOIN, 'status' => 'queued', 'priority' => 70,
                'payload' => ['restart_delay_seconds' => 60], 'target_type' => 'device', 'target_id' => $device->id, 'expires_at' => now()->addDays(2),
            ]);
            JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);
        }
    }

    /** @return array{active:int,enrolled:int} */
    public function counts(AgentSealProfile $profile): array
    {
        return ['enrolled' => (int) ($profile->token?->use_count ?? 0), 'active' => $profile->state() === 'active' ? 1 : 0];
    }

    private static function numeric(string $version): string
    {
        return preg_replace('/[^0-9.].*$/', '', $version) ?: '0';
    }
}
