<?php

namespace App\Http\Controllers\Api\V1\Imaging;

use App\Http\Controllers\Controller;
use App\Models\Backup\DeviceBackupKey;
use App\Models\Device;
use App\Models\Imaging\ImageDeployment;
use App\Models\Imaging\ImagingFile;
use App\Services\Backup\EndpointBackupService;
use App\Services\Identity\Logon\RemoteDomainJoin;
use App\Services\Imaging\ImageCaptureService;
use App\Services\Imaging\ImageDeploymentService;
use App\Services\Imaging\ImagingException;
use App\Services\Imaging\ImagingFileResponder;
use App\Services\Imaging\ImagingKitService;
use App\Services\Protection\MaintenanceTaskBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Imaging endpoints for agents (device-authenticated, a device acts only for itself): the one-time personalization of a deployment,
 * the WinPE runner's result, the capture upload of a reference PC and the offline domain join blob of a USB-kit PC. Library files are
 * downloaded through a signed link bound to the deployment (download()).
 */
class ImagingDeviceController extends Controller
{
    public function personalize(Request $request, string $deployment, ImageDeploymentService $service): JsonResponse
    {
        $device = $this->device($request);
        $row = ImageDeployment::query()->whereKey($deployment)->where('device_id', $device->id)->first();
        if ($row === null) {
            return response()->json(['message' => 'Unknown deployment.'], 404);
        }
        try {
            // A deployment and a capture both bring the PC back as itself: same answer file, rebind token and bootstrap.
            $data = $service->personalize($row, $device, app(MaintenanceTaskBuilder::class)->artifactBaseUrl());
        } catch (ImagingException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        return response()->json($data)->header('Cache-Control', 'no-store');
    }

    /** The runner's result.json (bounded: a report is a few KB). */
    public function report(Request $request, ImageDeploymentService $service): JsonResponse
    {
        $data = $request->validate(['result' => ['required', 'array']]);
        if (strlen((string) json_encode($data['result'])) > 65536) {
            return response()->json(['message' => 'The report is too large.'], 413);
        }
        $deployment = $service->onRecoveryReport($this->device($request), $data['result']);

        return response()->json(['accepted' => $deployment !== null, 'status' => $deployment?->status]);
    }

    /** Capture upload, start or resume: {size_bytes, sha256}. */
    public function captureStart(Request $request, string $deployment, ImageCaptureService $captures): JsonResponse
    {
        $data = $request->validate(['size_bytes' => ['required', 'integer', 'min:1'], 'sha256' => ['required', 'string', 'size:64']]);
        try {
            $file = $captures->startUpload($this->owned($request, $deployment), (int) $data['size_bytes'], strtolower($data['sha256']));
        } catch (ImagingException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        return response()->json(['file_id' => $file->id, 'received_bytes' => (int) $file->received_bytes, 'chunk_bytes' => (int) $file->chunk_size]);
    }

    /** One capture chunk: raw body, "Content-Range: bytes <start>-<end>/<total>" (the request signature covers the body). */
    public function captureChunk(Request $request, string $deployment, ImageCaptureService $captures): JsonResponse
    {
        if (preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/', (string) $request->header('Content-Range'), $m) !== 1 || (int) $m[2] < (int) $m[1]) {
            return response()->json(['message' => 'Content-Range is required.'], 400);
        }
        $body = $request->getContent(true);
        try {
            $file = $captures->appendChunk($this->owned($request, $deployment), (int) $m[1], (int) $m[2] - (int) $m[1] + 1, (int) $m[3], $body);
        } catch (ImagingException $e) {
            return response()->json(array_filter(['message' => $e->getMessage(), 'offset' => $e->offset], fn ($v) => $v !== null), $e->status);
        }

        return response()->json(['received_bytes' => (int) $file->received_bytes, 'status' => $file->status]);
    }

    /**
     * A PC with a waiting domain_join_odj job (USB-kit PC after enrolment, or "Join to the domain" from DMS): the offline domain join
     * blob for its name, handed out once. Agent 1.15.10+ sends a one-time P-256 public key (seal_key, base64 SPKI) and gets the blob
     * sealed to it (dms-odj-v1), so the machine secret never crosses the network readable. Without a key (older agent) a join started
     * from DMS is only given over HTTPS; a USB-kit join keeps working as before. The key is checked before the blob is claimed, so a bad key never uses up the job.
     */
    public function domainJoin(Request $request, ImagingKitService $kits, RemoteDomainJoin $join): JsonResponse
    {
        $device = $this->device($request);
        $sealKey = $request->input('seal_key');
        $kid = (string) $request->input('seal_kid', 'odj');
        $key = null;
        if (is_string($sealKey) && $sealKey !== '') {
            if (strlen($sealKey) > 512 || preg_match('/^[A-Za-z0-9_-]{1,32}$/', $kid) !== 1 || EndpointBackupService::publicKeyPem($sealKey) === null) {
                return response()->json(['message' => 'The one-time key for the domain join data is not a valid P-256 public key.'], 422);
            }
            $key = (new DeviceBackupKey)->forceFill(['key_id' => $kid, 'public_key_b64' => $sealKey]);
        } elseif (! $request->isSecure() && ($join->waiting($device)?->payload['source'] ?? null) === RemoteDomainJoin::SOURCE) {
            return response()->json(['message' => 'This server does not use HTTPS and this agent cannot receive the domain join data encrypted: update the agent to '.RemoteDomainJoin::MIN_AGENT_VERSION.' or newer.'], 426);
        }
        try {
            $blob = $kits->domainJoinBlob($device);
        } catch (ImagingException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }
        if ($key === null) {
            return response()->json(['blob' => $blob])->header('Cache-Control', 'no-store');
        }

        return response()->json(['sealed_blob' => EndpointBackupService::sealTo($blob, $key, (string) $device->id, 'dms-odj-v1', 'domain-join')])
            ->header('Cache-Control', 'no-store');
    }

    /** A reference PC being sealed (job agent_seal): the image enrolment token of the profile (once per job). */
    public function seal(Request $request, \App\Services\Imaging\AgentSealService $seals): JsonResponse
    {
        try {
            $token = $seals->sealToken($this->device($request));
        } catch (ImagingException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        return response()->json(['token' => $token])->header('Cache-Control', 'no-store');
    }

    /** A library file for an agent: the signed link is bound to one deployment (or kit) and the file must belong to it. */
    public function download(Request $request, string $file, ImagingFileResponder $responder): Response
    {
        // The signed link is the authorisation and there is no signed-in organisation: look the records up across organisations.
        [$row, $allowed] = \App\Support\Tenancy::runAsPlatform(function () use ($file, $request) {
            $row = ImagingFile::query()->findOrFail($file);
            $allowed = [];
            if (($deploymentId = (string) $request->query('deployment', '')) !== '') {
                $deployment = ImageDeployment::query()->with('version')->find($deploymentId);
                if ($deployment !== null && $deployment->isActive()) {
                    $boot = $deployment->boot_environment_id ? \App\Models\Imaging\BootEnvironment::query()->find($deployment->boot_environment_id) : null;
                    $pack = $deployment->driver_pack_id ? \App\Models\Imaging\DriverPack::query()->find($deployment->driver_pack_id) : null;
                    $allowed = array_filter([$deployment->version?->file_id, $boot?->wim_file_id, $boot?->sdi_file_id, $pack?->file_id]);
                }
            } elseif (($kitId = (string) $request->query('kit', '')) !== '') {
                $allowed = app(ImagingKitService::class)->fileIds($kitId);
            }

            return [$row, $allowed];
        });
        abort_unless(in_array($row->id, $allowed, true), 403, 'This link does not cover that file.');
        try {
            return $responder->respond($row);
        } catch (ImagingException $e) {
            abort($e->status, $e->getMessage());
        }
    }

    private function owned(Request $request, string $deployment): ImageDeployment
    {
        $row = ImageDeployment::query()->whereKey($deployment)->where('device_id', $this->device($request)->id)->first();
        if ($row === null) {
            throw new ImagingException('Unknown deployment.', 404);
        }

        return $row;
    }

    private function device(Request $request): Device
    {
        $device = $request->attributes->get('authenticated_device');
        abort_unless($device instanceof Device, 401);

        return $device;
    }
}
