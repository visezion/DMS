<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\PackageFile;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PackageAdminController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(PackageModel::query()->paginate(25));
    }

    public function store(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $payload = $request->validate([
            'name' => ['required', 'string'],
            'slug' => ['required', 'string', 'max:255', new \App\Rules\FreeSlug(PackageModel::class)],
            'package_type' => ['required', 'string'],
            'publisher' => ['nullable', 'string'],
        ]);

        $package = PackageModel::query()->create(['id' => (string) Str::uuid(), ...$payload]);
        $auditLogger->log('package.create', 'package', $package->id, null, $package->toArray(), $request->user()?->id);

        return response()->json($package, 201);
    }

    public function addVersion(Request $request, string $packageId, AuditLogger $auditLogger): JsonResponse
    {
        $payload = $request->validate([
            'version' => ['required', 'string'],
            'channel' => ['nullable', 'string'],
            'install_args' => ['nullable', 'array'],
            'detection_rules' => ['required', 'array'],
            'file' => ['nullable', 'array'],
            'file.file_name' => ['required_with:file', 'string', 'max:255', 'regex:/^[^\\\\\/\x00-\x1f]+$/'],
            'file.source_uri' => ['required_with:file', 'string', 'max:2048'],
            'file.size_bytes' => ['required_with:file', 'integer', 'min:0'],
            'file.sha256' => ['required_with:file', 'string', 'regex:/^[A-Fa-f0-9]{64}$/'],
            'file.signature_type' => ['nullable', 'string', 'max:64'],
            'file.signature_metadata' => ['nullable', 'array'],
        ]);

        // Artifact paths are only ever set by the server when it stores an upload; a caller must not point the download at any file.
        if (is_array($payload['file']['signature_metadata'] ?? null)) {
            unset($payload['file']['signature_metadata']['storage_path']);
        }
        if (str_starts_with(strtolower(trim((string) ($payload['file']['source_uri'] ?? ''))), 'uploaded://')) {
            return response()->json(['message' => 'file.source_uri may not use the uploaded:// scheme.'], 422);
        }
        PackageModel::query()->findOrFail($packageId);

        $version =PackageVersion::query()->create([
            'id' => (string) Str::uuid(),
            'package_id' => $packageId,
            'version' => $payload['version'],
            'channel' => $payload['channel'] ?? 'stable',
            'install_args' => $payload['install_args'] ?? null,
            'detection_rules' => $payload['detection_rules'],
        ]);

        if (! empty($payload['file'])) {
            PackageFile::query()->create([
                'id' => (string) Str::uuid(),
                'package_version_id' => $version->id,
                'file_name' => $payload['file']['file_name'],
                'source_uri' => $payload['file']['source_uri'],
                'size_bytes' => $payload['file']['size_bytes'],
                'sha256' => strtolower($payload['file']['sha256']),
                'signature_type' => $payload['file']['signature_type'] ?? null,
                'signature_metadata' => $payload['file']['signature_metadata'] ?? null,
            ]);
        }

        $auditLogger->log('package.version.create', 'package_version', $version->id, null, $version->toArray(), $request->user()?->id);
        return response()->json($version, 201);
    }
}
