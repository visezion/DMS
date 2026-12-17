<?php

namespace App\Services\Imaging;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\EnrollmentToken;
use App\Models\Imaging\DriverPack;
use App\Models\Imaging\GoldenImageVersion;
use App\Models\Imaging\ImagingFile;
use App\Models\Imaging\ImagingKit;
use App\Models\JobRun;
use App\Services\AuditLogger;
use App\Services\Identity\LapsService;
use App\Services\Protection\MaintenanceTaskBuilder;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * USB imaging kits for new or broken PCs (bare metal). The admin builds the stick on a Windows PC with the Microsoft ADK and the DMS
 * tool New-DmsImagingKit.ps1, from a kit configuration downloaded here. The configuration carries signed download links (image, WinPE,
 * driver packs, agent), the answer-file template and a multi-use, group-scoped enrolment token; the token is shown once per download
 * (a new download replaces it). A PC imaged from the stick enrols into the kit's group; DMS then joins it to the domain offline
 * (job domain_join_odj) and takes over its local administrator.
 */
class ImagingKitService
{
    public const NAME_PATTERN = '/^[A-Za-z0-9-]{1,10}\{(serial|mac|n:[1-4])\}$/';
    public const NAME_PLACEHOLDER = 'DMSKITNAME';
    public const PASSWORD_PLACEHOLDER = 'DmsKit#Placeholder1';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ImageDeploymentService $deployments,
        private readonly DomainRejoinService $rejoin,
        private readonly UnattendBuilder $unattend,
    ) {
    }

    public function create(GoldenImageVersion $version, string $groupId, string $name, string $pattern, int $maxUses, int $days, bool $unattendedWipe, bool $domainJoin, ?int $actor): ImagingKit
    {
        if (($blocker = $this->deployments->versionBlocker($version)) !== null) {
            throw new ImagingException($blocker);
        }
        if (! $version->pilotPassed()) {
            throw new ImagingException("Version {$version->version} has not passed its pilot yet: a kit puts it on any PC, so finish the pilot first.");
        }
        if (! DeviceGroup::query()->whereKey($groupId)->exists()) {
            throw new ImagingException('Choose the group the new PCs join.');
        }
        if (preg_match(self::NAME_PATTERN, $pattern) !== 1) {
            throw new ImagingException('The name pattern is a prefix of up to 10 letters, digits or dashes followed by {serial}, {mac} or {n:3} (a counter with 3 digits).');
        }
        if ($maxUses < 1 || $maxUses > 1000 || $days < 1 || $days > 30) {
            throw new ImagingException('A kit enrols 1 to 1000 PCs and is valid 1 to 30 days.');
        }
        $kit = ImagingKit::query()->create([
            'id' => (string) Str::orderedUuid(), 'name' => mb_substr(trim($name) ?: 'USB kit', 0, 120), 'golden_image_version_id' => $version->id,
            'group_id' => $groupId, 'name_pattern' => $pattern, 'unattended_wipe' => $unattendedWipe, 'domain_join' => $domainJoin,
            'max_uses' => $maxUses, 'expires_at' => now()->addDays($days), 'created_by' => $actor,
        ]);
        $this->audit->log('imaging.kit.created', 'imaging_kit', $kit->id, null, $kit->only(['name', 'name_pattern', 'max_uses', 'unattended_wipe', 'domain_join']) + ['expires_at' => $kit->expires_at->toIso8601String()], $actor);

        return $kit;
    }

    /**
     * The kit configuration (kit.json for New-DmsImagingKit.ps1). Every download issues a new enrolment token and revokes the previous
     * one; enrolments already done keep working.
     *
     * @return array<string,mixed>
     */
    public function configuration(ImagingKit $kit, ?int $actor): array
    {
        if (! $kit->isUsable()) {
            throw new ImagingException('This kit is revoked or expired.');
        }
        $version = $kit->version()->with(['file', 'image'])->firstOrFail();
        if (($blocker = $this->deployments->versionBlocker($version)) !== null) {
            throw new ImagingException('The kit\'s image version can no longer be used: '.$blocker);
        }
        // The limit counts every PC the kit enrolled, across all downloads of its configuration.
        $remaining = $kit->max_uses - (int) $kit->enrolled_count;
        if ($remaining < 1) {
            throw new ImagingException('This kit has enrolled all '.$kit->max_uses.' PCs it may enrol. Create a new kit.');
        }
        $boot = $this->deployments->activeBootEnvironment($version->image->architecture);
        if ($boot === null) {
            throw new ImagingException('There is no active boot environment for '.$version->image->architecture.' computers.');
        }
        $previous = $kit->token;
        $plain = Str::random(64);
        $token = EnrollmentToken::query()->create([
            'id' => (string) Str::uuid(), 'token_hash' => hash('sha256', $plain), 'expires_at' => $kit->expires_at, 'created_by' => $actor,
            'purpose' => 'kit', 'group_id' => $kit->group_id, 'max_uses' => $remaining,
        ]);
        if ($previous !== null) {
            $previous->forceFill(['revoked_at' => now()])->save();
        }
        $kit->forceFill(['enrollment_token_id' => $token->id])->save();

        $base = app(MaintenanceTaskBuilder::class)->artifactBaseUrl();
        $link = fn (?ImagingFile $f) => $f === null ? null : [
            'url' => rtrim($base, '/').URL::temporarySignedRoute('imaging.file.download', $kit->expires_at, ['file' => $f->id, 'kit' => $kit->id], absolute: false),
            'sha256' => (string) $f->sha256, 'size_bytes' => (int) $f->expected_bytes, 'file_name' => $f->file_name,
        ];
        $packs = DriverPack::query()->where('status', 'active')->where('architecture', $version->image->architecture)->with('file')->get()
            ->map(fn (DriverPack $p) => ['manufacturer' => $p->manufacturer, 'model' => $p->model, 'sku' => $p->sku] + (array) $link($p->file))->values()->all();
        $agent = \App\Models\AgentRelease::query()->where('is_active', true)->latest()->first();
        $links = app(\App\Services\Agent\AgentReleaseLinkService::class);
        $this->audit->log('imaging.kit.configuration', 'imaging_kit', $kit->id, null, ['token_rotated' => $previous !== null], $actor);

        return [
            'format' => 'dms.imaging-kit.v1',
            'kit_id' => $kit->id,
            'name' => $kit->name,
            'created_at' => now()->toIso8601String(),
            'expires_at' => $kit->expires_at->toIso8601String(),
            'api_base_url' => rtrim($base, '/').'/api/v1',
            'enrollment_token' => $plain,
            'name_pattern' => $kit->name_pattern,
            'unattended_wipe' => $kit->unattended_wipe,
            'image' => $link($version->file) + ['index' => $version->wim_index, 'name' => $version->wim_image_name, 'version' => $version->version, 'image_name' => $version->image->name, 'version_id' => $version->id, 'image_id' => $version->golden_image_id],
            'winpe' => ['wim' => $link($boot->wimFile), 'sdi' => $link($boot->sdiFile), 'boot_signer' => $boot->boot_signer],
            'drivers' => $packs,
            'agent_package' => $agent ? [
                'url' => $links->buildSignedUrl($base, 'agent.release.download', $kit->expires_at, ['releaseId' => $agent->id, 'tenant' => $links->releaseTenantRouteValue($agent)]),
                'sha256' => strtolower((string) $agent->sha256), 'file_name' => (string) $agent->file_name,
            ] : null,
            'trust_bundle_b64' => ($bundle = app(\App\Services\Trust\TrustRootService::class)->trustBundle()) !== null ? base64_encode((string) json_encode($bundle, JSON_UNESCAPED_SLASHES)) : null,
            'bootstrap_script' => ImageDeploymentService::bootstrapScript(),
            'unattend_template' => $this->unattend->build([
                'computer_name' => self::NAME_PLACEHOLDER,
                'odj_blob' => null,
                'local_admin_password' => self::PASSWORD_PLACEHOLDER,
                'bootstrap_path' => 'C:\\DMSRecovery\\stage\\bootstrap\\imaging-bootstrap.ps1',
                'locale' => (string) config('imaging.locale', 'en-US'),
                'architecture' => $version->image->architecture,
            ]),
            'unattend_name_placeholder' => self::NAME_PLACEHOLDER,
            'unattend_password_placeholder' => UnattendBuilder::encodePassword(self::PASSWORD_PLACEHOLDER),
        ];
    }

    public function revoke(ImagingKit $kit, ?int $actor): void
    {
        $kit->forceFill(['revoked_at' => now()])->save();
        EnrollmentToken::query()->whereKey($kit->enrollment_token_id)->update(['revoked_at' => now()]);
        $this->audit->log('imaging.kit.revoked', 'imaging_kit', $kit->id, null, null, $actor);
    }

    /** A PC imaged from the kit enrolled: take over its local administrator and join it to the domain. */
    public function onKitEnrolled(EnrollmentToken $token, Device $device): void
    {
        $kit = ImagingKit::query()->where('enrollment_token_id', $token->id)->first();
        if ($kit !== null) {
            ImagingKit::query()->whereKey($kit->id)->increment('enrolled_count');
        }
        $this->audit->log('imaging.kit.enrolled', 'device', $device->id, null, ['kit' => $kit?->name, 'hostname' => $device->hostname], null, $device->id);
        try {
            $laps = app(LapsService::class);
            $laps->queueRotate($laps->enroll($device, UnattendBuilder::LOCAL_ADMIN), null, 'Imaged from a USB kit: take over the local administrator.');
        } catch (Throwable $e) {
            report($e);
        }
        if ($kit !== null && $kit->domain_join && $this->rejoin->unavailableReason() === null) {
            $job = DmsJob::query()->create([
                'id' => (string) Str::uuid(), 'job_type' => ImageDeploymentService::JOB_DOMAIN_JOIN, 'status' => 'queued', 'priority' => 70,
                'payload' => ['restart_delay_seconds' => 60], 'target_type' => 'device', 'target_id' => $device->id, 'expires_at' => now()->addDays(2),
            ]);
            JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);
        }
    }

    /** The offline domain join blob for a kit PC that has a waiting domain_join_odj job (handed out once per job). */
    public function domainJoinBlob(Device $device): string
    {
        // Claimed under a row lock so two requests cannot both get the blob; released again when provisioning fails.
        $job = \Illuminate\Support\Facades\DB::transaction(function () use ($device) {
            $job = DmsJob::query()->where('job_type', ImageDeploymentService::JOB_DOMAIN_JOIN)->where('target_id', $device->id)
                ->whereIn('status', ['queued', 'running'])->latest()->lockForUpdate()->first();
            if ($job === null) {
                throw new ImagingException('No domain join is waiting for this computer.', 404);
            }
            if (! empty($job->payload['blob_issued_at'])) {
                throw new ImagingException('The domain join data was already handed out for this job.', 409);
            }
            $job->forceFill(['payload' => $job->payload + ['blob_issued_at' => now()->toIso8601String()]])->save();

            return $job;
        });
        $fromAdmin = ($job->payload['source'] ?? null) === \App\Services\Identity\Logon\RemoteDomainJoin::SOURCE;
        try {
            $blob = $this->rejoin->provision((string) $device->hostname, $fromAdmin ? ($job->payload['ou'] ?? null) : null);
        } catch (\Throwable $e) {
            $payload = $job->payload;
            unset($payload['blob_issued_at']);
            $job->forceFill(['payload' => $payload])->save();
            throw $e;
        }
        $this->audit->log($fromAdmin ? 'identity.domain_join.issued' : 'imaging.kit.domain_join', 'device', $device->id, null, ['hostname' => $device->hostname, 'job_id' => $job->id], null, $device->id);

        return $blob;
    }

    /** @return list<string> the library files a kit's links may fetch */
    public function fileIds(string $kitId): array
    {
        $kit = ImagingKit::query()->with('version.image')->find($kitId);
        if ($kit === null || ! $kit->isUsable() || $kit->version === null) {
            return [];
        }
        $boot = $this->deployments->activeBootEnvironment($kit->version->image->architecture);
        $packs = DriverPack::query()->where('status', 'active')->pluck('file_id')->all();

        return array_values(array_filter([$kit->version->file_id, $boot?->wim_file_id, $boot?->sdi_file_id, ...$packs]));
    }
}
