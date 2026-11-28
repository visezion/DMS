<?php

namespace App\Http\Controllers\Api\V1\Protection;

use App\Exceptions\ProtectionException;
use App\Models\Device;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEngineRelease;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\EngineReleaseService;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionCommandService;
use App\Services\Protection\ProtectionPresenter;
use App\Services\Protection\Queries\ProtectionReleaseQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Engine releases: list/register/upload, lifecycle, deployment, and the signed artifact download used by devices.
 */
class ReleaseController extends ProtectionApiController
{
    public function index(Request $request, ProtectionReleaseQuery $releases): JsonResponse
    {
        $params = $this->validated($request->query(), [
            'status' => ['nullable', 'string', 'in:draft,active,retired'],
            'channel' => ['nullable', 'string', 'in:'.implode(',', EngineReleaseService::CHANNELS)],
            'platform' => ['nullable', 'string', 'in:'.implode(',', EngineReleaseService::PLATFORMS)],
        ]);
        $paging = $this->paging($request);

        return $this->paginated($releases->releases($params, $paging['per_page'], $paging['page']));
    }

    /**
     * Upload (multipart `artifact`) or register a file that already sits in storage/app/protection-engine-releases
     * (`artifact_path`). The hash and size are computed by the server.
     */
    public function store(Request $request, EngineReleaseService $releases): JsonResponse
    {
        $this->validated($request->all(), [
            'artifact' => ['nullable', 'file', 'max:'.EngineReleaseService::MAX_UPLOAD_KB],
            'artifact_path' => ['nullable', 'string', 'max:500'],
        ]);

        $meta = $request->only(['version', 'channel', 'platform', 'notes']);
        $userId = $this->actor($request)->id;

        if ($request->hasFile('artifact')) {
            $release = $releases->registerUpload($request->file('artifact'), $meta, $userId);
        } elseif ($request->filled('artifact_path')) {
            $release = $releases->registerExisting((string) $request->input('artifact_path'), $meta, $userId);
        } else {
            throw ProtectionException::validation(['artifact' => ['Upload an artifact file or give an artifact_path.']]);
        }

        return response()->json(ProtectionPresenter::release($release), 201);
    }

    public function update(Request $request, string $releaseId, EngineReleaseService $releases): JsonResponse
    {
        $release = $this->find($releaseId);
        $changes = $request->only(['notes', 'channel']);

        return response()->json(ProtectionPresenter::release($releases->update($release, $changes, $this->actor($request)->id)));
    }

    public function activate(Request $request, string $releaseId, EngineReleaseService $releases): JsonResponse
    {
        return response()->json(ProtectionPresenter::release($releases->activate($this->find($releaseId), $this->actor($request)->id)));
    }

    public function retire(Request $request, string $releaseId, EngineReleaseService $releases): JsonResponse
    {
        return response()->json(ProtectionPresenter::release($releases->retire($this->find($releaseId), $this->actor($request)->id)));
    }

    public function destroy(Request $request, string $releaseId, EngineReleaseService $releases): JsonResponse
    {
        $releases->delete($this->find($releaseId), $this->actor($request)->id);

        return response()->json(['deleted' => true]);
    }

    /**
     * Deploys the release: one `protection_engine_install` command (signed temporary artifact URL, sha256, size) per device.
     */
    public function deploy(Request $request, string $releaseId, ProtectionCommandService $commands): JsonResponse
    {
        $release = $this->find($releaseId);
        $data = $this->validated($request->all(), [
            'targets' => ['required', 'array'],
            'targets.device_ids' => ['nullable', 'array', 'max:'.ProtectionCommandService::MAX_TARGETS],
            'targets.device_ids.*' => ['uuid'],
            'targets.group_ids' => ['nullable', 'array', 'max:200'],
            'targets.group_ids.*' => ['uuid'],
            'targets.all' => ['nullable', 'boolean'],
            'force' => ['nullable', 'boolean'],
            'allow_downgrade' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
            'expires_in_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'stagger_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'public_base_url' => ['nullable', 'url', 'max:255'],
        ]);

        $result = $commands->submit(new CommandSubmission(
            action: ProtectionActionCatalog::ENGINE_INSTALL,
            params: ['release_id' => $release->id, 'force' => (bool) ($data['force'] ?? false), 'allow_downgrade' => (bool) ($data['allow_downgrade'] ?? false)],
            deviceIds: array_values((array) ($data['targets']['device_ids'] ?? [])),
            groupIds: array_values((array) ($data['targets']['group_ids'] ?? [])),
            allDevices: (bool) ($data['targets']['all'] ?? false),
            reason: $data['reason'] ?? null,
            origin: 'human',
            requestedBy: $this->actor($request)->id,
            idempotencyKey: $request->header('Idempotency-Key') ?: null,
            expiresInMinutes: isset($data['expires_in_minutes']) ? (int) $data['expires_in_minutes'] : null,
            staggerSeconds: isset($data['stagger_seconds']) ? (int) $data['stagger_seconds'] : null,
            publicBaseUrl: $data['public_base_url'] ?? null,
        ));

        $hostnames = Device::query()->whereIn('id', array_map(fn (ProtectionCommand $c) => $c->device_id, $result->commands))->pluck('hostname', 'id');

        return response()->json([
            'release' => ProtectionPresenter::release($release),
            'batch_id' => $result->batchId,
            'summary' => $result->summary(),
            'commands' => array_map(fn (ProtectionCommand $c) => ProtectionPresenter::command($c, $hostnames[$c->device_id] ?? null), $result->commands),
            'skipped' => $result->skipped,
        ], $result->createdCount() > 0 ? 201 : 200);
    }

    /**
     * Signed-URL download used by the agent (no credentials; the relative signature authorises it).
     */
    public function download(string $releaseId): StreamedResponse
    {
        $release = ProtectionEngineRelease::query()->withoutGlobalScopes()->find($releaseId);
        if ($release === null || $release->status === ProtectionEngineRelease::STATUS_RETIRED || ! Storage::disk('local')->exists($release->artifact_path)) {
            throw ProtectionException::notFound('Engine artifact not found.');
        }

        return Storage::disk('local')->download($release->artifact_path, $release->file_name, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-SHA256' => $release->sha256,
        ]);
    }

    private function find(string $releaseId): ProtectionEngineRelease
    {
        return ProtectionEngineRelease::query()->find($releaseId) ?? throw ProtectionException::notFound('Engine release not found.');
    }
}
