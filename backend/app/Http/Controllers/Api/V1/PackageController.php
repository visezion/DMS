<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\PackageFile;
use App\Models\PackageVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PackageController extends Controller
{
    /**
     * Package metadata for a device. Requires device request authentication (route middleware) and the device
     * may only read versions that are assigned to it: a job run for this device, in the device's tenant, whose
     * payload references the package version. Anything else answers 404 so ids cannot be probed.
     */
    public function downloadMeta(Request $request, string $packageVersionId): JsonResponse
    {
        $device = $request->attributes->get('authenticated_device');
        if (! $device instanceof Device) {
            abort(404);
        }

        $assigned = DB::table('job_runs')
            ->join('jobs', 'jobs.id', '=', 'job_runs.job_id')
            ->where('job_runs.device_id', $device->id)
            ->where('jobs.payload->package_version_id', $packageVersionId)
            ->when(
                ! empty($device->tenant_id),
                fn ($query) => $query->where(fn ($q) => $q->whereNull('jobs.tenant_id')->orWhere('jobs.tenant_id', $device->tenant_id)),
                fn ($query) => $query->whereNull('jobs.tenant_id')
            )
            ->exists();
        if (! $assigned) {
            abort(404);
        }

        $version = PackageVersion::query()->findOrFail($packageVersionId);
        $packageTenantId = DB::table('packages')->where('id', $version->package_id)->value('tenant_id');
        if (! empty($packageTenantId) && (string) $packageTenantId !== (string) $device->tenant_id) {
            abort(404);
        }
        $file = PackageFile::query()->where('package_version_id', $version->id)->first();

        return response()->json([
            'package_version_id' => $version->id,
            'version' => $version->version,
            'file' => $file ? [
                'file_name' => $file->file_name,
                'source_uri' => $file->source_uri,
                'size_bytes' => $file->size_bytes,
                'sha256' => $file->sha256,
                'signature_type' => $file->signature_type,
                'signature_metadata' => $file->signature_metadata,
            ] : null,
            'install_args' => $version->install_args,
            'detection_rules' => $version->detection_rules,
        ]);
    }
}
