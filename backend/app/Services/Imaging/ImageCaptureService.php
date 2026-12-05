<?php

namespace App\Services\Imaging;

use App\Models\Device;
use App\Models\Imaging\BootEnvironment;
use App\Models\Imaging\GoldenImage;
use App\Models\Imaging\ImageDeployment;
use App\Models\Imaging\ImagingFile;
use App\Services\AuditLogger;
use App\Services\Identity\Logon\LogonJobService;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * Capturing a reference PC as a new version of an image (a deployment of kind "capture"):
 *
 *  1. create  : job image_capture. The agent checks the PC (BitLocker off, no pending restart, no Native Protection), stages the WinPE,
 *               fetches the reference PC's own personalization (its name, domain join, rebind token) and starts a detached script that
 *               removes the DMS agent and engine, runs sysprep /generalize /oobe /quit, arms the WinPE capture and restarts.
 *  2. WinPE   : captures the volume (DISM, compressed, integrity), records its SHA-256, then gives the reference PC its answer file back.
 *  3. back    : the reference PC comes back named and joined, re-installs the agent (same device record) and reports the capture.
 *  4. upload  : the agent uploads the WIM in signed chunks; the server checks the hash and adds it as a draft version (generalized).
 */
class ImageCaptureService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ImageDeploymentService $deployments,
        private readonly ChunkedUploadService $uploads,
        private readonly ImageLibraryService $library,
    ) {
    }

    public function create(GoldenImage $image, Device $device, ?int $actor, string $reason, ?\App\Models\Imaging\AgentSealProfile $sealProfile = null): ImageDeployment
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new ImagingException('Give a reason of at least 5 characters (it is kept in the audit log).');
        }
        if (($why = $this->deployments->deviceBlocker($device)) !== null) {
            throw new ImagingException($device->hostname.': '.$why);
        }
        if ($sealProfile !== null) {
            if ($sealProfile->state() !== 'active') {
                throw new ImagingException('The sealed-agent profile is '.$sealProfile->state().'.');
            }
            if (version_compare(preg_replace('/[^0-9.].*$/', '', (string) $device->agent_version) ?: '0', AgentSealService::MIN_AGENT_VERSION, '<')) {
                throw new ImagingException($device->hostname.': keeping a sealed agent in the image needs agent '.AgentSealService::MIN_AGENT_VERSION.' or newer.');
            }
        }
        $boot = $this->deployments->activeBootEnvironment($image->architecture);
        if ($boot === null) {
            throw new ImagingException('There is no active boot environment (WinPE) for '.$image->architecture.' computers.');
        }
        $deployment = ImageDeployment::query()->create([
            'id' => (string) Str::orderedUuid(),
            'kind' => 'capture',
            'device_id' => $device->id,
            'golden_image_id' => $image->id,
            'boot_environment_id' => $boot->id,
            'status' => ImageDeployment::QUEUED,
            'reason' => mb_substr($reason, 0, 500),
            'computer_name' => strtoupper((string) $device->hostname),
            'domain_join' => LogonJobService::domainJoinedOf($device) === true,
            'options' => array_filter(['reinstall_engine' => true, 'seal_profile_id' => $sealProfile?->id]),
            'requested_by' => $actor,
        ]);
        $ttl = now()->addDays(2);
        $payload = [
            'deployment_id' => $deployment->id,
            'capture_id' => 'cap-'.substr(str_replace('-', '', $deployment->id), 0, 20),
            'capture_name' => mb_substr($image->name.' '.now()->format('Y-m-d'), 0, 120),
            'winpe' => [
                'wim' => $this->spec($boot->wimFile, $deployment, $ttl),
                'sdi' => $this->spec($boot->sdiFile, $deployment, $ttl),
                'architecture' => $boot->architecture,
            ],
            'restart_delay_seconds' => 60,
            'keep_sealed_agent' => $sealProfile !== null,
        ];
        $job = \App\Models\DmsJob::query()->create([
            'id' => (string) Str::uuid(), 'job_type' => ImageDeploymentService::JOB_CAPTURE, 'status' => 'queued', 'priority' => 75,
            'payload' => $payload, 'target_type' => 'device', 'target_id' => $device->id, 'created_by' => $actor, 'expires_at' => $ttl,
        ]);
        \App\Models\JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);
        $deployment->forceFill(['status' => ImageDeployment::ARMING, 'deploy_job_id' => $job->id])->save();
        $this->audit->log('imaging.capture.requested', 'image_deployment', $deployment->id, null, ['device' => $device->hostname, 'image' => $image->name, 'reason' => $deployment->reason], $actor, $device->id);

        return $deployment;
    }

    public function onCaptureJobResult(ImageDeployment $deployment, bool $ok, string $message): void
    {
        if ($deployment->status !== ImageDeployment::ARMING) {
            return; // a late or repeated result
        }
        $ok ? $deployment->forceFill(['status' => ImageDeployment::ARMED, 'armed_at' => now()])->save()
            : $this->deployments->fail($deployment, 'Preparing the capture failed: '.$message);
    }

    /** @param  array<string,mixed>  $result  the runner's result (cleaned) */
    public function onCaptureReport(ImageDeployment $deployment, Device $device, array $result): void
    {
        if (! ($result['ok'] ?? false) || ! is_string($result['capture_sha256'] ?? null)) {
            $this->deployments->fail($deployment, 'The capture failed in WinPE: '.($result['message'] ?? 'no capture recorded'));

            return;
        }
        $deployment->forceFill(['status' => ImageDeployment::UPLOADING])->save();
        $this->audit->log('imaging.capture.captured', 'image_deployment', $deployment->id, null, ['size' => $result['capture_size_bytes'] ?? null], null, $device->id);
    }

    public function startUpload(ImageDeployment $deployment, int $size, string $sha256): ImagingFile
    {
        if ($deployment->kind !== 'capture' || ! in_array($deployment->status, [ImageDeployment::ENROLLED, ImageDeployment::UPLOADING], true)) {
            throw new ImagingException('This capture is not waiting for its upload.', 409);
        }
        $expected = (string) ($deployment->result['capture_sha256'] ?? '');
        if ($expected !== '' && ! hash_equals(strtolower($expected), $sha256)) {
            throw new ImagingException('The hash does not match the capture the WinPE recorded.', 422);
        }
        if ($deployment->capture_file_id && ($file = ImagingFile::query()->find($deployment->capture_file_id)) && $file->status === ImagingFile::STATUS_UPLOADING) {
            return $file;
        }
        // One upload per capture, also when two start requests race.
        return \Illuminate\Support\Facades\DB::transaction(function () use ($deployment, $size, $sha256) {
            $locked = ImageDeployment::query()->whereKey($deployment->id)->lockForUpdate()->first();
            if ($locked->capture_file_id && ($existing = ImagingFile::query()->find($locked->capture_file_id)) && $existing->status === ImagingFile::STATUS_UPLOADING) {
                return $existing;
            }
            $file = $this->uploads->startCapture(((string) ($locked->result['capture_file'] ?? 'capture.wim')), $size, $sha256, $locked->device_id);
            $locked->forceFill(['status' => ImageDeployment::UPLOADING, 'capture_file_id' => $file->id])->save();
            $deployment->refresh();

            return $file;
        });
    }

    /** @param  resource  $body */
    public function appendChunk(ImageDeployment $deployment, int $start, int $length, int $total, $body): ImagingFile
    {
        $file = $deployment->capture_file_id ? ImagingFile::query()->find($deployment->capture_file_id) : null;
        if ($file === null || $deployment->status !== ImageDeployment::UPLOADING) {
            throw new ImagingException('Start the capture upload first.', 409);
        }

        return $this->uploads->append($file, $start, $length, $total, $body);
    }

    /** The capture was hashed and read: add it to the image as a draft version (generalized: DMS ran sysprep), or fail. */
    public function onCaptureFileProcessed(ImagingFile $file): void
    {
        $deployment = ImageDeployment::query()->where('capture_file_id', $file->id)->first();
        if ($deployment === null) {
            return;
        }
        if (! $file->isReady()) {
            $this->deployments->fail($deployment, 'The uploaded capture failed its checks: '.$file->error);

            return;
        }
        $image = GoldenImage::query()->find($deployment->golden_image_id);
        try {
            $device = Device::query()->find($deployment->device_id);
            $version = $this->library->addVersion($image, $file, 1, 'Captured from '.($device?->hostname ?? 'a reference PC').' on '.now()->format('Y-m-d').'.', $deployment->requested_by);
        } catch (Throwable $e) {
            $this->deployments->fail($deployment, 'The capture could not become a version: '.$e->getMessage());

            return;
        }
        if (! empty($deployment->options['seal_profile_id']) && $version->contains_agent === null) {
            // The server could not look inside (no wimlib): DMS sealed the agent itself before sysprep.
            $version->forceFill(['contains_agent' => true, 'agent_sealed' => true])->save();
        }
        $deployment->forceFill(['status' => ImageDeployment::DONE, 'captured_version_id' => $version->id, 'finished_at' => now()])->save();
        $this->audit->log('imaging.capture.done', 'image_deployment', $deployment->id, null, ['version' => $version->version], null, $deployment->device_id);
    }

    /** @return array<string,mixed> */
    private function spec(?ImagingFile $file, ImageDeployment $deployment, \Illuminate\Support\Carbon $expires): array
    {
        if ($file === null || ! $file->isReady()) {
            throw new ImagingException('A file of the boot environment is missing or not checked.');
        }
        $base = app(\App\Services\Protection\MaintenanceTaskBuilder::class)->artifactBaseUrl();
        $path = URL::temporarySignedRoute('imaging.file.download', $expires, ['file' => $file->id, 'deployment' => $deployment->id], absolute: false);

        return ['url' => rtrim($base, '/').$path, 'sha256' => (string) $file->sha256, 'size_bytes' => (int) $file->expected_bytes, 'chunk_size' => (int) $file->chunk_size, 'chunk_hashes' => array_values((array) $file->chunk_hashes), 'file_name' => $file->file_name];
    }
}
