<?php

namespace App\Services\Imaging;

use App\Models\AgentRelease;
use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\EnrollmentToken;
use App\Models\Imaging\BootEnvironment;
use App\Models\Imaging\DriverPack;
use App\Models\Imaging\GoldenImageVersion;
use App\Models\Imaging\ImageDeployment;
use App\Models\Imaging\ImagingFile;
use App\Models\JobRun;
use App\Services\Agent\AgentReleaseLinkService;
use App\Services\AuditLogger;
use App\Services\Identity\LapsService;
use App\Services\Identity\Logon\LogonJobService;
use App\Services\Jobs\JobHousekeeping;
use App\Services\Protection\MaintenanceTaskBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * Re-imaging PCs with a library version (golden image deployment), end to end on the server:
 *
 *  1. create   : per PC preflight (agent, engine, boot environment, pilot gate, one deployment at a time), audited request.
 *  2. stage    : job image_stage: the agent downloads the image, the WinPE and the model's drivers (resumable, chunk-verified) and imports
 *                them into the engine (hash pinned). Can run during the day.
 *  3. deploy   : job image_deploy (now or at the scheduled time): the agent fetches the one-time personalization (answer file with the
 *                PC's name and offline domain join, rebind token, bootstrap), the engine arms the WinPE boot, the agent restarts the PC.
 *  4. rebind   : the re-imaged PC re-installs the agent and enrols with the rebind token: same device record, new keys.
 *  5. report   : the agent sends the WinPE runner's result; the deployment is done (pilot counter) or failed. No re-enrolment within
 *                imaging.stall_hours marks it stalled.
 */
class ImageDeploymentService
{
    public const JOB_STAGE = 'image_stage';
    public const JOB_DEPLOY = 'image_deploy';
    public const JOB_CAPTURE = 'image_capture';
    public const JOB_CANCEL = 'image_cancel';
    public const JOB_DOMAIN_JOIN = 'domain_join_odj';
    public const JOB_SEAL = AgentSealService::JOB_TYPE;
    public const JOB_TYPES = [self::JOB_STAGE, self::JOB_DEPLOY, self::JOB_CAPTURE, self::JOB_CANCEL, self::JOB_DOMAIN_JOIN, self::JOB_SEAL];

    public const MIN_AGENT_VERSION = '1.8.0';
    public const MIN_ENGINE_VERSION = '0.7.0';
    /** An image with a sealed agent: the WinPE runner of this engine removes the seal so DMS enrols the PC with its own token. */
    public const MIN_ENGINE_VERSION_SEALED_IMAGE = '0.7.1';
    public const BULK_LIMIT = 200;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DomainRejoinService $rejoin,
        private readonly UnattendBuilder $unattend,
        private readonly JobHousekeeping $housekeeping,
    ) {
    }

    public static function isImagingJobType(?string $type): bool
    {
        return in_array(strtolower(trim((string) $type)), self::JOB_TYPES, true);
    }

    /** Re-imaging is never repeated by itself: every imaging job runs once and its result decides. */
    public static function disablesAutoRetry(?string $type): bool
    {
        return self::isImagingJobType($type);
    }

    public function activeBootEnvironment(string $architecture): ?BootEnvironment
    {
        return BootEnvironment::query()->where('architecture', $architecture)->where('status', BootEnvironment::STATUS_ACTIVE)->with(['wimFile', 'sdiFile'])->first();
    }

    public function driverPackFor(Device $device, string $architecture): ?DriverPack
    {
        $identity = self::identityOf($device);

        return DriverPack::query()->where('status', 'active')->where('architecture', $architecture)->with('file')->get()
            ->first(fn (DriverPack $p) => $p->matches($identity['manufacturer'] ?? null, $identity['model'] ?? null, $identity['system_sku'] ?? null));
    }

    /** @return array<string,mixed> */
    public static function identityOf(Device $device): array
    {
        $tags = is_array($device->tags) ? $device->tags : [];

        return is_array($tags['inventory']['device_identity'] ?? null) ? $tags['inventory']['device_identity'] : [];
    }

    /** Why this version is not deployable to anyone, or null. */
    public function versionBlocker(GoldenImageVersion $version): ?string
    {
        if ($version->status !== GoldenImageVersion::STATUS_APPROVED) {
            return 'Only an approved version can be deployed.';
        }
        if (($blocker = $version->fleetBlocker()) !== null) {
            return $blocker;
        }
        $file = $version->file;
        if ($file === null || ! $file->isReady()) {
            return 'The image file of this version is missing or not checked.';
        }
        $image = $version->image;
        if ($image === null || $this->activeBootEnvironment($image->architecture) === null) {
            return 'There is no active boot environment (WinPE) for '.($image?->architecture ?? 'this').' computers. Add and activate one first.';
        }

        return null;
    }

    /** Why this PC cannot be re-imaged now, or null when it can. */
    public function deviceBlocker(Device $device, ?GoldenImageVersion $image = null): ?string
    {
        $version = (string) $device->agent_version;
        if ($version === '' || version_compare(self::numeric($version), self::MIN_AGENT_VERSION, '<')) {
            return 'It runs agent '.($version !== '' ? $version : 'unknown').'; re-imaging needs agent '.self::MIN_AGENT_VERSION.' or newer.';
        }
        $state = DeviceProtectionState::query()->where('device_id', $device->id)->first();
        if ($state === null || ! $state->engine_installed || version_compare(self::numeric((string) $state->engine_version), self::MIN_ENGINE_VERSION, '<')) {
            return 'Re-imaging needs the DMS protection engine '.self::MIN_ENGINE_VERSION.' or newer on the PC (it boots the recovery WinPE). Deploy the engine first.';
        }
        if ($image?->agent_sealed === true && version_compare(self::numeric((string) $state->engine_version), self::MIN_ENGINE_VERSION_SEALED_IMAGE, '<')) {
            return 'The image carries a sealed DMS agent: re-imaging needs the protection engine '.self::MIN_ENGINE_VERSION_SEALED_IMAGE.' or newer on the PC (its WinPE runner removes the seal).';
        }
        if (ImageDeployment::query()->where('device_id', $device->id)->whereIn('status', ImageDeployment::ACTIVE)->exists()) {
            return 'A re-image or capture of this PC is already in progress.';
        }
        $name = strtoupper((string) $device->hostname);
        if (preg_match('/^[A-Z0-9-]{1,15}$/', $name) !== 1 || preg_match('/^[0-9]+$/', $name) === 1) {
            return 'Its computer name "'.$device->hostname.'" cannot be given back to Windows (1 to 15 letters, digits or dashes).';
        }
        if (LogonJobService::domainJoinedOf($device) === true && ($reason = $this->rejoin->unavailableReason()) !== null) {
            return 'It is joined to the domain, but the domain join cannot be prepared: '.$reason;
        }

        return null;
    }

    /**
     * Creates one deployment per PC that passes its checks; returns them and the PCs skipped with the reason.
     *
     * @param  Collection<int,Device>  $devices
     * @param  array{reinstall_engine?:bool}  $options
     * @return array{created:list<ImageDeployment>,skipped:array<string,string>}
     */
    public function create(GoldenImageVersion $version, Collection $devices, ?int $actor, string $reason, ?Carbon $scheduledAt, bool $pilot, array $options = []): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new ImagingException('Give a reason of at least 5 characters (it is kept in the audit log).');
        }
        if (($blocker = $this->versionBlocker($version)) !== null) {
            throw new ImagingException($blocker);
        }
        if ($devices->count() > self::BULK_LIMIT) {
            throw new ImagingException('At most '.self::BULK_LIMIT.' computers per request.');
        }
        if (! $pilot && ! $version->pilotPassed()) {
            throw new ImagingException("Version {$version->version} has not passed its pilot yet ({$version->pilot_succeeded} of {$version->pilot_required} pilot computers re-imaged successfully). Deploy it as a pilot first.");
        }
        $created = [];
        $skipped = [];
        $eligible = [];
        foreach ($devices as $device) {
            if (($why = $this->deviceBlocker($device, $version)) !== null) {
                $skipped[$device->hostname] = $why;
            } else {
                $eligible[] = $device;
            }
        }
        if ($pilot && $eligible !== []) {
            // The pilot covers pilot_required PCs: only the PCs that pass their checks count.
            $used = ImageDeployment::query()->where('golden_image_version_id', $version->id)->where('pilot', true)->whereIn('status', array_merge(ImageDeployment::ACTIVE, [ImageDeployment::DONE]))->count();
            $room = max(1, $version->pilot_required) - $used;
            if (count($eligible) > $room) {
                throw new ImagingException('A pilot of this version may cover '.max(1, $version->pilot_required).' computer(s); '.$used.' already are. Choose at most '.max(0, $room).'.');
            }
        }

        foreach ($eligible as $device) {
            $deployment = ImageDeployment::query()->create([
                'id' => (string) Str::orderedUuid(),
                'kind' => 'deploy',
                'device_id' => $device->id,
                'golden_image_version_id' => $version->id,
                'boot_environment_id' => $this->activeBootEnvironment($version->image->architecture)?->id,
                'driver_pack_id' => $this->driverPackFor($device, $version->image->architecture)?->id,
                'status' => ImageDeployment::QUEUED,
                'pilot' => $pilot,
                'reason' => mb_substr($reason, 0, 500),
                'computer_name' => strtoupper((string) $device->hostname),
                'domain_join' => LogonJobService::domainJoinedOf($device) === true,
                'options' => ['reinstall_engine' => (bool) ($options['reinstall_engine'] ?? true)],
                'scheduled_at' => $scheduledAt,
                'requested_by' => $actor,
            ]);
            $this->audit->log('imaging.deploy.requested', 'image_deployment', $deployment->id, null, [
                'device' => $device->hostname, 'image' => $version->image->name, 'version' => $version->version, 'pilot' => $pilot,
                'scheduled_at' => $scheduledAt?->toIso8601String(), 'reason' => $deployment->reason,
            ], $actor, $device->id);
            try {
                $this->dispatchStage($deployment);
            } catch (Throwable $e) {
                $this->fail($deployment, $e instanceof ImagingException ? $e->getMessage() : 'The download job could not be created.');
                report($e);
            }
            $created[] = $deployment->refresh();
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    public function dispatchStage(ImageDeployment $deployment): DmsJob
    {
        $version = $deployment->version()->with(['file', 'image'])->firstOrFail();
        $boot = BootEnvironment::query()->with(['wimFile', 'sdiFile'])->findOrFail($deployment->boot_environment_id);
        $pack = $deployment->driver_pack_id ? DriverPack::query()->with('file')->find($deployment->driver_pack_id) : null;
        $ttl = now()->addDays(3);
        $payload = [
            'deployment_id' => $deployment->id,
            'baseline_id' => ImageDeployment::baselineId($version->id),
            'generalized' => true,
            'image' => $this->fileSpec($version->file, $deployment, $ttl) + [
                'index' => $version->wim_index,
                'name' => $version->wim_image_name,
                'build' => $version->os_build,
                'expanded_bytes' => $version->expanded_bytes,
            ],
            'winpe' => [
                'wim' => $this->fileSpec($boot->wimFile, $deployment, $ttl),
                'sdi' => $this->fileSpec($boot->sdiFile, $deployment, $ttl),
                'architecture' => $boot->architecture,
                'boot_signer' => $boot->boot_signer,
            ],
            'drivers' => $pack?->file ? $this->fileSpec($pack->file, $deployment, $ttl) : null,
        ];
        $job = $this->queueJob($deployment, self::JOB_STAGE, $payload, $ttl, 70);
        $deployment->forceFill(['status' => ImageDeployment::STAGING, 'stage_job_id' => $job->id, 'error' => null])->save();

        return $job;
    }

    public function dispatchDeploy(ImageDeployment $deployment): DmsJob
    {
        $version = $deployment->version()->with('image')->firstOrFail();
        $boot = BootEnvironment::query()->find($deployment->boot_environment_id);
        $payload = [
            'deployment_id' => $deployment->id,
            'baseline_id' => ImageDeployment::baselineId($version->id),
            // The firmware's 2023 boot manager needs the 2023-signed boot files on the ESP.
            'bootex' => in_array($boot?->boot_signer, ['uefi2023'], true),
            'restart_delay_seconds' => 60,
            'notify_message' => 'This computer will be re-imaged in 1 minute. Save your work now: everything on drive C: is replaced.',
            'marker' => [
                'image_id' => $version->golden_image_id,
                'image_name' => mb_substr((string) $version->image->name, 0, 120),
                'version' => (string) $version->version,
                'version_id' => $version->id,
                'deployment_id' => $deployment->id,
            ],
        ];
        $job = $this->queueJob($deployment, self::JOB_DEPLOY, $payload, now()->addHours(12), 75);
        $deployment->forceFill(['status' => ImageDeployment::ARMING, 'deploy_job_id' => $job->id])->save();

        return $job;
    }

    /**
     * The one-time personalization for the PC (device API, only for its own deployment while it is being armed): answer file, rebind
     * token and first-boot bootstrap. The domain join blob and the local password exist only in this answer; nothing secret is stored.
     *
     * @return array<string,mixed>
     */
    public function personalize(ImageDeployment $deployment, Device $device, string $publicBaseUrl): array
    {
        if ($deployment->device_id !== $device->id) {
            throw new ImagingException('This deployment is for another computer.', 403);
        }
        if (! in_array($deployment->status, [ImageDeployment::ARMING], true)) {
            throw new ImagingException('This deployment is not being armed.', 409);
        }
        if ($deployment->personalize_fetched_at !== null) {
            throw new ImagingException('The personalization was already handed out. Cancel and deploy again.', 409);
        }

        // Capture with a sealed agent: the image enrolment token the reference PC seals its agent with (only here, never in a job payload).
        $sealToken = null;
        if ($deployment->kind === 'capture' && ($profileId = (string) ($deployment->options['seal_profile_id'] ?? '')) !== '') {
            $profile = \App\Models\Imaging\AgentSealProfile::query()->find($profileId);
            if ($profile === null || $profile->state() !== 'active') {
                throw new ImagingException('The sealed-agent profile of this capture is no longer active.', 409);
            }
            $sealToken = (string) $profile->token_encrypted;
        }

        $blob = $deployment->domain_join ? $this->rejoin->provision((string) $deployment->computer_name) : null;
        $xml = $this->unattend->build([
            'computer_name' => (string) $deployment->computer_name,
            'odj_blob' => $blob,
            'local_admin_password' => UnattendBuilder::randomPassword(),
            'bootstrap_path' => 'C:\\DMSRecovery\\stage\\bootstrap\\imaging-bootstrap.ps1',
            'locale' => (string) config('imaging.locale', 'en-US'),
            'architecture' => $deployment->version?->image?->architecture
                ?? ($deployment->golden_image_id ? \App\Models\Imaging\GoldenImage::query()->find($deployment->golden_image_id)?->architecture : null)
                ?? 'amd64',
        ]);
        unset($blob);

        [$token, $tokenRow] = $this->issueToken($device, $deployment);
        $deployment->forceFill(['personalize_fetched_at' => now(), 'rebind_token_id' => $tokenRow->id])->save();
        $this->audit->log('imaging.deploy.personalized', 'image_deployment', $deployment->id, null, [
            'computer_name' => $deployment->computer_name, 'domain_join' => $deployment->domain_join,
        ], null, $device->id);

        return array_filter([
            'seal_token' => $sealToken,
        ]) + [
            'unattend_xml' => $xml,
            'bootstrap_script' => self::bootstrapScript(),
            'bootstrap_config' => [
                'deployment_id' => $deployment->id,
                'api_base_url' => rtrim($publicBaseUrl, '/').'/api/v1',
                'enrollment_token' => $token,
                'trust_bundle_b64' => ($bundle = app(\App\Services\Trust\TrustRootService::class)->trustBundle()) !== null
                    ? base64_encode((string) json_encode($bundle, JSON_UNESCAPED_SLASHES)) : null,
                'agent_package' => $this->agentPackage($publicBaseUrl),
            ],
        ];
    }

    /** The re-imaged PC enrolled with its rebind token: same device record, new keys. Hands its local administrator to LAPS. */
    public function onRebind(EnrollmentToken $token, Device $device): void
    {
        $deployment = $token->deployment_id ? ImageDeployment::query()->find($token->deployment_id) : null;
        if ($deployment === null) {
            return;
        }
        $deployment->forceFill(['status' => ImageDeployment::ENROLLED, 'enrolled_at' => now()])->save();
        $this->audit->log('imaging.deploy.enrolled', 'image_deployment', $deployment->id, null, ['device' => $device->hostname], null, $device->id);
        try {
            $laps = app(LapsService::class);
            $account = $laps->enroll($device, UnattendBuilder::LOCAL_ADMIN);
            $laps->queueRotate($account, null, 'Re-imaged: take over the local administrator created by the answer file.');
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The WinPE runner's result.json, sent by the agent after the re-imaged PC enrolled (or, for a failure before the purge, by the
     * old agent). Decides the deployment.
     *
     * @param  array<string,mixed>  $result
     */
    public function onRecoveryReport(Device $device, array $result): ?ImageDeployment
    {
        $deploymentId = (string) ($result['deployment_id'] ?? '');
        $query = ImageDeployment::query()->where('device_id', $device->id)->whereIn('status', [ImageDeployment::ARMED, ImageDeployment::ENROLLED, ImageDeployment::ARMING, ImageDeployment::STALLED]);
        $deployment = $deploymentId !== '' ? (clone $query)->whereKey($deploymentId)->first() : null;
        $deployment ??= $query->latest('armed_at')->first();
        if ($deployment === null) {
            return null;
        }
        $clean = [
            'op' => mb_substr((string) ($result['op'] ?? ''), 0, 20),
            'ok' => (bool) ($result['ok'] ?? false),
            'message' => mb_substr((string) ($result['message'] ?? ''), 0, 500),
            'attempt' => (int) ($result['attempt'] ?? 1),
            'runner_version' => mb_substr((string) ($result['runner_version'] ?? ''), 0, 20),
            'started_at' => $result['started_at'] ?? null,
            'finished_at' => $result['finished_at'] ?? null,
            'steps' => array_slice(array_map(fn ($s) => [
                'name' => mb_substr((string) ($s['name'] ?? ''), 0, 60),
                'ok' => (bool) ($s['ok'] ?? false),
                'detail' => mb_substr((string) ($s['detail'] ?? ''), 0, 300),
                'at' => $s['at'] ?? null,
            ], is_array($result['steps'] ?? null) ? $result['steps'] : []), 0, 60),
        ];
        foreach (['capture_file', 'capture_sha256', 'capture_size_bytes'] as $k) {
            if (isset($result[$k])) {
                $clean[$k] = $result[$k];
            }
        }
        $deployment->forceFill(['result' => $clean])->save();

        if ($deployment->kind === 'capture') {
            app(ImageCaptureService::class)->onCaptureReport($deployment, $device, $clean);

            return $deployment->refresh();
        }

        if ($clean['ok']) {
            DB::transaction(function () use ($deployment) {
                $deployment->forceFill(['status' => ImageDeployment::DONE, 'finished_at' => now(), 'error' => null])->save();
                if ($deployment->pilot) {
                    GoldenImageVersion::query()->whereKey($deployment->golden_image_version_id)->increment('pilot_succeeded');
                }
            });
            $this->audit->log('imaging.deploy.done', 'image_deployment', $deployment->id, null, ['device' => $device->hostname, 'pilot' => $deployment->pilot], null, $device->id);
            $this->afterDone($deployment, $device);
        } else {
            $this->fail($deployment, 'The re-image failed: '.$clean['message']);
        }

        return $deployment->refresh();
    }

    /** Result of an imaging job (stage, deploy, cancel) from the job pipeline. */
    public function onJobResult(DmsJob $job, JobRun $run, string $status, ?array $result): void
    {
        if ($job->job_type === self::JOB_SEAL) {
            app(AgentSealService::class)->onSealJobResult($job, $run, $status === 'success', is_array($result) ? (string) ($result['message'] ?? $result['error'] ?? $status) : $status);

            return;
        }
        $deployment = ImageDeployment::query()->find((string) ($job->payload['deployment_id'] ?? ''));
        if ($deployment === null || $deployment->device_id !== $run->device_id) {
            return;
        }
        $ok = $status === 'success';
        $message = is_array($result) ? (string) ($result['message'] ?? $result['error'] ?? '') : '';
        match ($job->job_type) {
            self::JOB_STAGE => $ok ? $this->staged($deployment) : $this->fail($deployment, 'Downloading or importing the image failed: '.($message ?: $status)),
            self::JOB_DEPLOY => $ok
                ? $deployment->forceFill(['status' => ImageDeployment::ARMED, 'armed_at' => now()])->save()
                : $this->fail($deployment, 'Arming the re-image failed: '.($message ?: $status)),
            self::JOB_CANCEL => $ok
                ? $this->cancelled($deployment, 'The armed re-image was withdrawn on the PC.')
                : $deployment->forceFill(['error' => 'Withdrawing the armed re-image failed: '.($message ?: $status)])->save(),
            self::JOB_CAPTURE => app(ImageCaptureService::class)->onCaptureJobResult($deployment, $ok, $message ?: $status),
            default => null,
        };
    }

    /** Cancels a deployment that has not touched the PC's disk yet. An armed one is withdrawn on the PC by an image_cancel job. */
    public function cancel(ImageDeployment $deployment, ?int $actor): void
    {
        if (! in_array($deployment->status, ImageDeployment::CANCELLABLE, true)) {
            throw new ImagingException('This deployment can no longer be cancelled (the PC is already being re-imaged or it finished).');
        }
        $this->housekeeping->cancelJobs(array_values(array_filter([$deployment->stage_job_id, $deployment->deploy_job_id])), 'cancelled: the image deployment was cancelled');
        if (in_array($deployment->status, [ImageDeployment::ARMING, ImageDeployment::ARMED], true)) {
            $this->queueJob($deployment, self::JOB_CANCEL, ['deployment_id' => $deployment->id], now()->addHours(12), 90);
            $deployment->forceFill(['error' => 'Cancel requested: waiting for the PC to withdraw the armed re-image.'])->save();
        } else {
            $this->cancelled($deployment, 'Cancelled before the PC was armed.');
        }
        $this->revokeToken($deployment);
        $this->audit->log('imaging.deploy.cancel', 'image_deployment', $deployment->id, null, ['status' => $deployment->status], $actor, $deployment->device_id);
    }

    /** Scheduler work: start due deployments, mark the ones that never came back. Returns counters. */
    public function tick(): array
    {
        $started = 0;
        foreach (ImageDeployment::query()->where('status', ImageDeployment::STAGED)->whereNotNull('scheduled_at')->where('scheduled_at', '<=', now())->limit(50)->get() as $deployment) {
            try {
                $this->dispatchDeploy($deployment);
                $started++;
            } catch (Throwable $e) {
                report($e);
                $this->fail($deployment, 'The scheduled re-image could not be started.');
            }
        }
        $hours = max(1, (int) config('imaging.stall_hours', 6));
        $stalled = 0;
        foreach (ImageDeployment::query()->where('status', ImageDeployment::ARMED)->where('armed_at', '<', now()->subHours($hours))->get() as $deployment) {
            $deployment->forceFill(['status' => ImageDeployment::STALLED, 'error' => "The PC did not come back within {$hours} hours after it was armed. Check it on site (the recovery WinPE logs are in \\DMSRecovery\\logs)."])->save();
            $this->audit->log('imaging.deploy.stalled', 'image_deployment', $deployment->id, null, null, null, $deployment->device_id);
            $stalled++;
        }

        return ['started' => $started, 'stalled' => $stalled];
    }

    /** The bootstrap that runs in the freshly applied Windows (shipped with the server, so it matches this server's API). */
    public static function bootstrapScript(): string
    {
        return (string) file_get_contents(resource_path('imaging/imaging-bootstrap.ps1'));
    }

    // ---- internals --------------------------------------------------------------------------------------------------------

    private function staged(ImageDeployment $deployment): void
    {
        $deployment->forceFill(['status' => ImageDeployment::STAGED, 'staged_at' => now()])->save();
        if ($deployment->scheduled_at === null || $deployment->scheduled_at->lte(now())) {
            $this->dispatchDeploy($deployment);
        }
    }

    private function afterDone(ImageDeployment $deployment, Device $device): void
    {
        if (! ($deployment->options['reinstall_engine'] ?? true)) {
            return;
        }
        try {
            app(ImagingFollowUp::class)->reinstallEngine($device);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function fail(ImageDeployment $deployment, string $message): void
    {
        $deployment->forceFill(['status' => ImageDeployment::FAILED, 'error' => mb_substr($message, 0, 1000), 'finished_at' => now()])->save();
        $this->revokeToken($deployment);
        $this->audit->log('imaging.deploy.failed', 'image_deployment', $deployment->id, null, ['error' => mb_substr($message, 0, 300)], null, $deployment->device_id);
    }

    private function cancelled(ImageDeployment $deployment, string $message): void
    {
        $deployment->forceFill(['status' => ImageDeployment::CANCELLED, 'error' => $message, 'finished_at' => now()])->save();
    }

    private function revokeToken(ImageDeployment $deployment): void
    {
        if ($deployment->rebind_token_id) {
            EnrollmentToken::query()->whereKey($deployment->rebind_token_id)->whereNull('used_at')->update(['revoked_at' => now()]);
        }
    }

    /** @return array{0:string,1:EnrollmentToken} the plain token (handed out once) and its row */
    private function issueToken(Device $device, ImageDeployment $deployment): array
    {
        $plain = Str::random(64);
        $identity = self::identityOf($device);
        $uuid = strtolower(trim((string) ($identity['smbios_uuid'] ?? '')));
        $row = EnrollmentToken::query()->create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $device->tenant_id,
            'token_hash' => hash('sha256', $plain),
            'expires_at' => now()->addHours(max(1, (int) config('imaging.rebind_token_hours', 72))),
            'created_by' => $deployment->requested_by,
            'purpose' => 'rebind',
            'device_id' => $device->id,
            'deployment_id' => $deployment->id,
            'hardware_uuid' => preg_match('/^[0-9a-f-]{32,36}$/', $uuid) === 1 ? $uuid : null,
            'max_uses' => 1,
        ]);

        return [$plain, $row];
    }

    /** @return array{url:string,sha256:string,file_name:string}|null the active agent release, for the bootstrap */
    private function agentPackage(string $publicBaseUrl): ?array
    {
        $release = AgentRelease::query()->where('is_active', true)->latest()->first();
        if ($release === null) {
            return null;
        }
        $links = app(AgentReleaseLinkService::class);

        return [
            'url' => $links->buildSignedUrl($publicBaseUrl, 'agent.release.download', now()->addDays(3), ['releaseId' => $release->id, 'tenant' => $links->releaseTenantRouteValue($release)]),
            'sha256' => strtolower((string) $release->sha256),
            'file_name' => (string) $release->file_name,
        ];
    }

    /** @return array{url:string,sha256:string,size_bytes:int,chunk_size:int,chunk_hashes:list<string>,file_name:string} */
    private function fileSpec(?ImagingFile $file, ImageDeployment $deployment, Carbon $expires): array
    {
        if ($file === null || ! $file->isReady()) {
            throw new ImagingException('A file of this deployment is missing or not checked.');
        }
        $base = app(MaintenanceTaskBuilder::class)->artifactBaseUrl();
        $path = URL::temporarySignedRoute('imaging.file.download', $expires, ['file' => $file->id, 'deployment' => $deployment->id], absolute: false);

        return [
            'url' => rtrim($base, '/').$path,
            'sha256' => (string) $file->sha256,
            'size_bytes' => (int) $file->expected_bytes,
            'chunk_size' => (int) $file->chunk_size,
            'chunk_hashes' => array_values((array) $file->chunk_hashes),
            'file_name' => $file->file_name,
        ];
    }

    private function queueJob(ImageDeployment $deployment, string $type, array $payload, Carbon $expires, int $priority): DmsJob
    {
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => $type,
            'status' => 'queued',
            'priority' => $priority,
            'payload' => $payload,
            'target_type' => 'device',
            'target_id' => $deployment->device_id,
            'created_by' => $deployment->requested_by,
            'expires_at' => $expires,
        ]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $deployment->device_id, 'status' => 'pending']);

        return $job;
    }

    private static function numeric(string $version): string
    {
        return preg_replace('/[^0-9.].*$/', '', $version) ?: '0';
    }
}
