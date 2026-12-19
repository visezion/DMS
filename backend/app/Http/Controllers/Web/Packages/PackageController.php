<?php

namespace App\Http\Controllers\Web\Packages;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\PackageFile;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Services\AuditLogger;
use App\Services\Packages\PackageDeliveryService;
use App\Services\Packages\PackagePayloadBuilder;
use App\Services\Packages\PackageUninstallService;
use App\Services\Packages\RemoteArtifactService;
use App\Services\Packages\WindowsStoreIconResolver;
use App\Support\Admin\ReadsControlPlaneSettings;
use App\Support\UploadFileName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PackageController extends Controller
{
    use ReadsControlPlaneSettings;

    public function packages(Request $request): View
    {
        // Modern view: the library search and type shelf ask the whole library (?q=, ?type=), not just the open page. Without
        // them the page is exactly the classic one.
        $libraryQuery = mb_substr(trim((string) $request->query('q', '')), 0, 100);
        $libraryType = strtolower(trim((string) $request->query('type', '')));
        $libraryType = in_array($libraryType, ['winget', 'msi', 'exe', 'custom', 'config_file', 'archive_bundle'], true) ? $libraryType : '';
        $query = PackageModel::query()->latest('updated_at');
        if ($libraryQuery !== '') {
            $like = '%'.str_replace(['%', '_', '\\'], ' ', $libraryQuery).'%';
            $query->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('slug', 'like', $like)->orWhere('publisher', 'like', $like)->orWhere('package_type', 'like', $like));
        }
        if ($libraryType !== '') {
            $query->where('package_type', $libraryType);
        }
        $packages = $query->paginate(20)->withQueryString();
        $libraryTypeCounts = PackageModel::query()->selectRaw('lower(coalesce(package_type, \'custom\')) as kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind');
        $packageIds = $packages->pluck('id');
        $versions = PackageVersion::query()
            ->whereIn('package_id', $packageIds)
            ->orderByDesc('created_at')
            ->get();

        $filesByVersion = PackageFile::query()
            ->whereIn('package_version_id', $versions->pluck('id'))
            ->get()
            ->keyBy('package_version_id');

        $versionIds = $versions->pluck('id')->all();
        $deploymentJobs = DmsJob::query()
            ->whereIn('job_type', ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive', 'uninstall_package', 'uninstall_msi', 'uninstall_exe', 'uninstall_archive'])
            ->latest('created_at')
            ->limit(300)
            ->get()
            ->filter(function (DmsJob $job) use ($versionIds) {
                $payload = is_array($job->payload) ? $job->payload : [];
                $packageVersionId = (string) ($payload['package_version_id'] ?? '');
                return $packageVersionId !== '' && in_array($packageVersionId, $versionIds, true);
            })
            ->values();

        $deploymentDeviceIds = $deploymentJobs->where('target_type', 'device')->pluck('target_id')->filter()->unique()->values();
        $deploymentGroupIds = $deploymentJobs->where('target_type', 'group')->pluck('target_id')->filter()->unique()->values();
        $deploymentDeviceNames = Device::query()->whereIn('id', $deploymentDeviceIds)->pluck('hostname', 'id');
        $deploymentGroupNames = DeviceGroup::query()->whereIn('id', $deploymentGroupIds)->pluck('name', 'id');
        $versionsById = $versions->keyBy('id');
        $packagesById = $packages->getCollection()->keyBy('id');

        return view('admin.packages', [
            'packages' => $packages,
            'versionsByPackage' => $versions->groupBy('package_id'),
            'filesByVersion' => $filesByVersion,
            'devices' => Device::query()->orderBy('hostname')->get(['id', 'hostname']),
            'groups' => DeviceGroup::query()->orderBy('name')->get(['id', 'name']),
            'deploymentJobs' => $deploymentJobs,
            'deploymentDeviceNames' => $deploymentDeviceNames,
            'deploymentGroupNames' => $deploymentGroupNames,
            'versionsById' => $versionsById,
            'packagesById' => $packagesById,
            'libraryQuery' => $libraryQuery,
            'libraryType' => $libraryType,
            'libraryTypeCounts' => $libraryTypeCounts,
        ]);
    }

    public function packageDetail(Request $request, string $packageId): View
    {
        $package = PackageModel::query()->findOrFail($packageId);
        $versions = PackageVersion::query()
            ->where('package_id', $package->id)
            ->latest('created_at')
            ->get();

        $filesByVersion = PackageFile::query()
            ->whereIn('package_version_id', $versions->pluck('id'))
            ->get()
            ->keyBy('package_version_id');

        $versionIds = $versions->pluck('id')->all();
        $deploymentJobs = DmsJob::query()
            ->whereIn('job_type', ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive', 'uninstall_package', 'uninstall_msi', 'uninstall_exe', 'uninstall_archive'])
            ->latest('created_at')
            ->limit(500)
            ->get()
            ->filter(function (DmsJob $job) use ($versionIds) {
                $payload = is_array($job->payload) ? $job->payload : [];
                $packageVersionId = (string) ($payload['package_version_id'] ?? '');
                return $packageVersionId !== '' && in_array($packageVersionId, $versionIds, true);
            })
            ->values();

        $deviceNames = Device::query()
            ->whereIn('id', $deploymentJobs->where('target_type', 'device')->pluck('target_id')->unique()->values())
            ->pluck('hostname', 'id');
        $groupNames = DeviceGroup::query()
            ->whereIn('id', $deploymentJobs->where('target_type', 'group')->pluck('target_id')->unique()->values())
            ->pluck('name', 'id');

        $runSummaryByJob = JobRun::query()
            ->selectRaw(
                "job_id,
                count(*) as total_runs,
                sum(case when status = 'success' then 1 else 0 end) as success_runs,
                sum(case when status = 'failed' then 1 else 0 end) as failed_runs,
                sum(case when status in ('pending','acked','running') then 1 else 0 end) as pending_runs"
            )
            ->whereIn('job_id', $deploymentJobs->pluck('id'))
            ->groupBy('job_id')
            ->get()
            ->keyBy('job_id');

        // A new version starts from the newest one: its install settings and how DMS checks it.
        $latest = $versions->first();
        $latestDetection = $latest ? PackagePayloadBuilder::detectionToForm(is_array($latest->detection_rules) ? $latest->detection_rules : []) : null;
        $runTotals = ['success' => 0, 'failed' => 0, 'pending' => 0];
        foreach ($deploymentJobs as $job) {
            if (! str_starts_with((string) $job->job_type, 'install_')) {
                continue;
            }
            $summary = $runSummaryByJob[$job->id] ?? null;
            $runTotals['success'] += (int) ($summary->success_runs ?? 0);
            $runTotals['failed'] += (int) ($summary->failed_runs ?? 0);
            $runTotals['pending'] += (int) ($summary->pending_runs ?? 0);
        }

        return view('admin.package-detail', [
            'package' => $package,
            'latestVersion' => $latest,
            'latestDetection' => $latestDetection,
            'runTotals' => $runTotals,
            'maxArtifactBytes' => (int) config('dms.max_package_artifact_kb', 1048576) * 1024,
            'defaultPublicBase' => rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/'),
            'versions' => $versions,
            'filesByVersion' => $filesByVersion,
            'deploymentJobs' => $deploymentJobs,
            'runSummaryByJob' => $runSummaryByJob,
            'deviceNames' => $deviceNames,
            'groupNames' => $groupNames,
            'devices' => Device::query()->orderBy('hostname')->get(['id', 'hostname']),
            'groups' => DeviceGroup::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function createPackage(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', new \App\Rules\FreeSlug(PackageModel::class)],
            'publisher' => ['nullable', 'string', 'max:255'],
            'package_type' => ['required', 'in:winget,msi,exe,custom,config_file,archive_bundle'],
        ]);

        $package = PackageModel::query()->create([
            'id' => (string) Str::uuid(),
            ...$data,
        ]);

        $auditLogger->log('package.create.web', 'package', $package->id, null, $package->toArray(), $request->user()?->id);

        return back()->with('status', 'Package created.');
    }

    /**
     * Saves a new version. The page sends it with a progress bar (Accept: application/json): it then gets JSON (422 with the
     * errors per field, or the page to open next) instead of a redirect.
     */
    public function createPackageVersion(Request $request, string $packageId, AuditLogger $auditLogger): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'max:100'],
            'channel' => ['nullable', 'string', 'max:100'],
            'source_uri' => ['nullable', 'url'],
            'sha256' => ['nullable', 'string', 'size:64'],
            'size_bytes' => ['nullable', 'integer', 'min:0'],
            'file_name' => ['nullable', 'string', 'max:255'],
            'install_args_json' => ['nullable', 'json'],
            'uninstall_args_json' => ['nullable', 'json'],
            'artifact' => ['nullable', 'file', 'max:'.(int) config('dms.max_package_artifact_kb', 1048576)],
            'detection_type' => ['required', 'in:registry,file,product_code,version'],
            'detection_value' => ['required', 'string', 'max:1000'],
            'config_target_path' => ['nullable', 'string', 'max:1000'],
            'backup_existing' => ['nullable', 'boolean'],
            'restart_service' => ['nullable', 'string', 'max:120'],
            // The plain install and uninstall fields of the page (the JSON fields stay for anything they do not cover).
            'silent_args' => ['nullable', 'string', 'max:1000'],
            'msi_args' => ['nullable', 'string', 'max:1000'],
            'winget_id' => ['nullable', 'string', 'max:128', 'regex:/^[A-Za-z0-9][A-Za-z0-9.+_-]{0,127}$/'],
            'winget_scope' => ['nullable', 'in:machine,user'],
            'extract_to' => ['nullable', 'string', 'max:500'],
            'archive_options' => ['nullable', 'boolean'],
            'clean_target' => ['nullable', 'boolean'],
            'strip_top_level' => ['nullable', 'boolean'],
            'post_install_command' => ['nullable', 'string', 'max:2000'],
            'uninstall_command' => ['nullable', 'string', 'max:2000'],
            'product_code' => ['nullable', 'string', 'regex:/^\{[0-9A-Fa-f-]{36}\}$/'],
            'remove_path' => ['nullable', 'string', 'max:500'],
        ], [
            'product_code.regex' => 'A product code looks like {23170F69-40C1-2702-2409-000001000000}.',
            'winget_id.regex' => 'A winget ID looks like Vendor.App, for example 7zip.7zip.',
        ]);

        $fail = function (array $errors) use ($request): RedirectResponse|JsonResponse {
            if ($request->expectsJson()) {
                return response()->json(['message' => (string) reset($errors), 'errors' => array_map(fn ($m) => [(string) $m], $errors)], 422);
            }

            return back()->withErrors($errors)->withInput();
        };

        $hasSourceUri = ! empty($data['source_uri']);
        $hasSha256 = ! empty($data['sha256']);
        if ($hasSourceUri xor $hasSha256) {
            $message = 'A download link needs its SHA-256 checksum, and a checksum needs its link: fill in both, or upload the file instead.';

            return $fail(['package_version' => $message, $hasSourceUri ? 'sha256' : 'source_uri' => $message]);
        }

        $detection = PackagePayloadBuilder::detectionFromForm((string) $data['detection_type'], (string) $data['detection_value']);
        if ($detection === null) {
            return $fail([
                'detection_value' => match ((string) $data['detection_type']) {
                    'registry' => 'Registry detection needs key path|value name|expected value, for example HKLM\\SOFTWARE\\Vendor\\App|Version|2.1.',
                    'version' => 'Version detection needs file path|minimum version, for example C:\\Program Files\\App\\app.exe|2.1.0.',
                    'product_code' => 'A product code looks like {23170F69-40C1-2702-2409-000001000000}.',
                    default => 'File detection needs one file path, for example C:\\Program Files\\7-Zip\\7z.exe.',
                },
            ]);
        }

        $package = PackageModel::query()->findOrFail($packageId);
        $installArgs = [];
        if (! empty($data['install_args_json'])) {
            $installArgs = json_decode($data['install_args_json'], true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($installArgs)) {
                return $fail(['install_args_json' => 'Extra install settings must be a JSON object, for example {"silent_args":"/S"}.']);
            }
        }
        $uninstallArgs = [];
        if (! empty($data['uninstall_args_json'])) {
            $uninstallArgs = json_decode($data['uninstall_args_json'], true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($uninstallArgs)) {
                return $fail(['uninstall_args_json' => 'Extra uninstall settings must be a JSON object, for example {"command":"C:\\\\App\\\\uninstall.exe /S"}.']);
            }
        }

        // The plain fields win over the same keys in the JSON fields.
        $filled = fn (string $key): ?string => isset($data[$key]) && trim((string) $data[$key]) !== '' ? trim((string) $data[$key]) : null;
        $type = (string) $package->package_type;
        if (in_array($type, ['exe', 'custom'], true) && $filled('silent_args') !== null) {
            $installArgs['silent_args'] = $filled('silent_args');
        }
        if ($type === 'msi' && $filled('msi_args') !== null) {
            $installArgs['msi_args'] = $filled('msi_args');
        }
        if ($type === 'winget') {
            if ($filled('winget_id') !== null) {
                $installArgs['winget_id'] = $filled('winget_id');
            }
            if ($filled('winget_scope') !== null) {
                $installArgs['scope'] = $filled('winget_scope');
            }
        }
        if ($type === 'archive_bundle') {
            if ($filled('extract_to') !== null) {
                $installArgs['extract_to'] = $filled('extract_to');
            }
            if (! empty($data['archive_options'])) {
                $installArgs['clean_target'] = (bool) ($data['clean_target'] ?? false);
                $installArgs['strip_top_level'] = (bool) ($data['strip_top_level'] ?? false);
            }
            if ($filled('post_install_command') !== null) {
                $installArgs['post_install_command'] = $filled('post_install_command');
            }
            if (trim((string) ($installArgs['extract_to'] ?? $installArgs['target_dir'] ?? $installArgs['install_dir'] ?? '')) === '') {
                return $fail(['extract_to' => 'Choose the folder the ZIP archive is extracted to, for example C:\\Apps\\MyApp.']);
            }
            if ($filled('remove_path') !== null) {
                $uninstallArgs['remove_path'] = $filled('remove_path');
            }
        }
        if ($filled('uninstall_command') !== null) {
            $uninstallArgs['uninstall_command'] = $filled('uninstall_command');
        }
        if ($type === 'msi' && $filled('product_code') !== null) {
            $uninstallArgs['product_code'] = strtoupper((string) $filled('product_code'));
        }
        if ($type === 'config_file') {
            $targetPath = trim((string) ($data['config_target_path'] ?? ''));
            if ($targetPath === '') {
                return $fail([
                    'config_target_path' => 'Config file package requires target path (for example C:\\ProgramData\\Vendor\\config.json).',
                ]);
            }
            $installArgs['config_target_path'] = $targetPath;
            $installArgs['backup_existing'] = (bool) ($data['backup_existing'] ?? true);
            if (! empty($data['restart_service'])) {
                $installArgs['restart_service'] = trim((string) $data['restart_service']);
            }
        }
        $installArgs = $installArgs === [] ? null : $installArgs;
        $uninstallArgs = $uninstallArgs === [] ? null : $uninstallArgs;

        $version = PackageVersion::query()->create([
            'id' => (string) Str::uuid(),
            'package_id' => $packageId,
            'version' => $data['version'],
            'channel' => $data['channel'] ?? 'stable',
            'install_args' => $installArgs,
            'uninstall_args' => $uninstallArgs,
            // Stored in the shape the agent checks (file path, product code, registry path/name/expected, version path/min_version).
            'detection_rules' => $detection,
        ]);

        if ($request->hasFile('artifact')) {
            $artifact = $request->file('artifact');
            $safeArtifactName = app(UploadFileName::class)->safeUploadFileName((string) $artifact->getClientOriginalName());
            $storedPath = $artifact->storeAs(
                'package-artifacts/'.$package->id.'/'.$version->id,
                Str::uuid().'_'.$safeArtifactName
            );

            PackageFile::query()->create([
                'id' => (string) Str::uuid(),
                'package_version_id' => $version->id,
                'file_name' => $safeArtifactName,
                'source_uri' => 'uploaded://'.$storedPath,
                'size_bytes' => (int) ($artifact->getSize() ?? 0),
                'sha256' => strtolower(hash_file('sha256', $artifact->getRealPath())),
                'signature_metadata' => [
                    'storage_path' => $storedPath,
                ],
            ]);
        } elseif (! empty($data['source_uri']) && ! empty($data['sha256'])) {
            PackageFile::query()->create([
                'id' => (string) Str::uuid(),
                'package_version_id' => $version->id,
                'file_name' => $data['file_name'] ?? basename(parse_url($data['source_uri'], PHP_URL_PATH) ?: 'package.bin'),
                'source_uri' => $data['source_uri'],
                'size_bytes' => (int) ($data['size_bytes'] ?? 0),
                'sha256' => strtolower($data['sha256']),
            ]);
        }

        $auditLogger->log('package.version.create.web', 'package_version', $version->id, null, $version->toArray(), $request->user()?->id);

        if ($request->expectsJson()) {
            session()->flash('status', 'Package version created.');

            return response()->json(['status' => 'created', 'version_id' => $version->id, 'redirect' => route('admin.packages.show', $package->id).'#version-'.$version->id]);
        }

        return back()->with('status', 'Package version created.');
    }

    public function deletePackageVersion(Request $request, string $packageId, string $versionId, AuditLogger $auditLogger): RedirectResponse
    {
        $package = PackageModel::query()->findOrFail($packageId);
        $version = PackageVersion::query()
            ->where('id', $versionId)
            ->where('package_id', $package->id)
            ->firstOrFail();

        $before = $version->toArray();
        $files = PackageFile::query()->where('package_version_id', $version->id)->get();
        $queuedUninstalls = app(PackageUninstallService::class)->queueUninstallForInstalledDevices([$version], $request->user()?->id);
        $deployCleanup = $this->deletePackageDeploymentData([$version->id]);

        $deletedArtifacts = 0;
        foreach ($files as $file) {
            $deletedArtifacts += $this->deletePackageArtifactForFile($file) ? 1 : 0;
        }
        \Illuminate\Support\Facades\Storage::deleteDirectory('package-artifacts/'.$package->id.'/'.$version->id);

        \DB::transaction(function () use ($version) {
            PackageFile::query()->where('package_version_id', $version->id)->delete();
            PackageVersion::query()->where('id', $version->id)->delete();
        });

        $auditLogger->log('package.version.delete.web', 'package_version', $version->id, $before, [
            'package_id' => $package->id,
            'deleted_files' => $files->count(),
            'deleted_artifacts' => $deletedArtifacts,
            'deleted_jobs' => $deployCleanup['jobs'],
            'deleted_job_runs' => $deployCleanup['job_runs'],
            'queued_uninstall_jobs' => $queuedUninstalls,
        ], $request->user()?->id);

        return back()->with('status', "Package version deleted. Queued {$queuedUninstalls} uninstall job(s).");
    }

    public function deletePackage(Request $request, string $packageId, AuditLogger $auditLogger): RedirectResponse
    {
        $package = PackageModel::query()->findOrFail($packageId);
        $before = $package->toArray();
        $versions = PackageVersion::query()->where('package_id', $package->id)->get(['id']);
        $fullVersions = PackageVersion::query()->where('package_id', $package->id)->get();
        $versionIds = $versions->pluck('id')->values()->all();
        $files = PackageFile::query()->whereIn('package_version_id', $versionIds)->get();
        $queuedUninstalls = app(PackageUninstallService::class)->queueUninstallForInstalledDevices($fullVersions->all(), $request->user()?->id);
        $deployCleanup = $this->deletePackageDeploymentData($versionIds);

        $deletedArtifacts = 0;
        foreach ($files as $file) {
            $deletedArtifacts += $this->deletePackageArtifactForFile($file) ? 1 : 0;
        }
        \Illuminate\Support\Facades\Storage::deleteDirectory('package-artifacts/'.$package->id);

        \DB::transaction(function () use ($package, $versionIds) {
            if ($versionIds !== []) {
                PackageFile::query()->whereIn('package_version_id', $versionIds)->delete();
                PackageVersion::query()->whereIn('id', $versionIds)->delete();
            }
            PackageModel::query()->where('id', $package->id)->delete();
        });

        $auditLogger->log('package.delete.web', 'package', $package->id, $before, [
            'deleted_versions' => count($versionIds),
            'deleted_files' => $files->count(),
            'deleted_artifacts' => $deletedArtifacts,
            'deleted_jobs' => $deployCleanup['jobs'],
            'deleted_job_runs' => $deployCleanup['job_runs'],
            'queued_uninstall_jobs' => $queuedUninstalls,
        ], $request->user()?->id);

        return redirect()->route('admin.packages')->with('status', "Package deleted. Queued {$queuedUninstalls} uninstall job(s).");
    }

    public function deployPackageVersion(Request $request, string $versionId, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'target_scope' => ['required', 'in:all,device,group'],
            'target_id' => ['nullable', 'uuid'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'stagger_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'expires_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
            'public_base_url' => ['nullable', 'url'],
        ], [], [
            'stagger_seconds' => trans('validation.labels.stagger_seconds'),
            'expires_hours' => trans('validation.labels.signed_url_hours'),
            'public_base_url' => trans('validation.labels.server_address'),
        ]);

        if ($data['target_scope'] !== 'all' && empty($data['target_id'])) {
            return back()->withErrors(['package_deploy' => 'Choose the PC or the group, or choose Every PC.', 'target_id' => 'Choose the PC or the group, or choose Every PC.'])->withInput();
        }

        $version = PackageVersion::query()->findOrFail($versionId);
        $package = PackageModel::query()->findOrFail($version->package_id);
        $installArgs = is_array($version->install_args) ? $version->install_args : [];
        $detection = app(PackageDeliveryService::class)->normalizeDetectionRule(is_array($version->detection_rules) ? $version->detection_rules : []);
        $priority = (int) ($data['priority'] ?? 100);
        $staggerSeconds = (int) ($data['stagger_seconds'] ?? 0);

        $jobType = '';
        $payload = [
            'package_id' => $package->id,
            'package_version_id' => $version->id,
        ];
        if ($detection !== null) {
            $payload['detection'] = $detection;
        }

        if ($package->package_type === 'winget') {
            $wingetId = (string) ($installArgs['winget_id'] ?? $package->slug);
            if ($wingetId === '') {
                return back()->withErrors(['package_deploy' => 'Winget package requires install_args_json {"winget_id":"..."} or a valid package slug.'])->withInput();
            }
            $jobType = 'install_package';
            $payload['winget_id'] = $wingetId;
            $payload += \App\Services\Packages\PackagePayloadBuilder::wingetOptions(is_array($installArgs ?? null) ? $installArgs : []);
        } elseif ($package->package_type === 'config_file') {
            $file = PackageFile::query()->where('package_version_id', $version->id)->first();
            if (! $file) {
                return back()->withErrors(['package_deploy' => 'Config file package requires an artifact or source URI with SHA256.'])->withInput();
            }

            $requestPublicBase = rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/');
            $publicBaseUrl = rtrim((string) ($data['public_base_url'] ?? $requestPublicBase), '/');
            if (app(PackageDeliveryService::class)->isLocalOnlyHost($publicBaseUrl)) {
                return back()->withErrors([
                    'package_deploy' => 'Package download link cannot use localhost/127.0.0.1. Use a LAN IP or DNS host reachable from client PCs.',
                    'public_base_url' => 'Package download link cannot use localhost/127.0.0.1. Use a LAN IP or DNS host reachable from client PCs.',
                ])->withInput();
            }

            $downloadUrl = app(PackageDeliveryService::class)->resolvePackageArtifactDownloadUrl(
                $request,
                $file,
                (int) ($data['expires_hours'] ?? 24),
                $publicBaseUrl
            );
            $configuredTargetPath = trim((string) ($installArgs['config_target_path'] ?? ''));
            if ($configuredTargetPath === '') {
                return back()->withErrors(['package_deploy' => 'Config file package requires install_args_json {"config_target_path":"C:\\\\path\\\\config.json"}'])->withInput();
            }
            $targetPath = app(PackageDeliveryService::class)->resolveConfigDeployTargetPath($configuredTargetPath, (string) $file->file_name);

            $jobType = 'install_exe';
            $payload['path'] = 'powershell.exe';
            $payload['silent_args'] = app(PackageDeliveryService::class)->buildConfigFilePushPowerShellArgs(
                $downloadUrl,
                strtolower((string) $file->sha256),
                $targetPath,
                (bool) ($installArgs['backup_existing'] ?? true),
                isset($installArgs['restart_service']) ? trim((string) $installArgs['restart_service']) : null
            );
            $payload['file_name'] = $file->file_name;
            $payload = app(\App\Services\Packages\PackageIntegrity::class)->apply($payload, $file);
            $payload['config_target_path'] = $targetPath;
        } elseif ($package->package_type === 'archive_bundle') {
            $file = PackageFile::query()->where('package_version_id', $version->id)->first();
            if (! $file) {
                return back()->withErrors(['package_deploy' => 'Archive bundle package requires an artifact or source URI with SHA256.'])->withInput();
            }

            $requestPublicBase = rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/');
            $publicBaseUrl = rtrim((string) ($data['public_base_url'] ?? $requestPublicBase), '/');
            if (app(PackageDeliveryService::class)->isLocalOnlyHost($publicBaseUrl)) {
                return back()->withErrors([
                    'package_deploy' => 'Package download link cannot use localhost/127.0.0.1. Use a LAN IP or DNS host reachable from client PCs.',
                    'public_base_url' => 'Package download link cannot use localhost/127.0.0.1. Use a LAN IP or DNS host reachable from client PCs.',
                ])->withInput();
            }

            $downloadUrl = app(PackageDeliveryService::class)->resolvePackageArtifactDownloadUrl(
                $request,
                $file,
                (int) ($data['expires_hours'] ?? 24),
                $publicBaseUrl
            );
            $extractTo = trim((string) (
                $installArgs['extract_to']
                ?? $installArgs['target_dir']
                ?? $installArgs['install_dir']
                ?? ''
            ));
            if ($extractTo === '') {
                return back()->withErrors(['package_deploy' => 'Archive bundle deploy requires install_args_json {"extract_to":"C:\\\\path\\\\folder"}'])->withInput();
            }
            $extension = strtolower(pathinfo((string) $file->file_name, PATHINFO_EXTENSION));
            if ($extension !== 'zip') {
                return back()->withErrors(['package_deploy' => 'Archive bundle currently supports .zip artifacts only.'])->withInput();
            }

            $jobType = 'install_archive';
            $payload['download_url'] = $downloadUrl;
            $payload = app(\App\Services\Packages\PackageIntegrity::class)->apply($payload, $file);
            $payload['file_name'] = (string) $file->file_name;
            $payload['extract_to'] = $extractTo;
            $payload['clean_target'] = (bool) ($installArgs['clean_target'] ?? false);
            $payload['strip_top_level'] = (bool) ($installArgs['strip_top_level'] ?? false);
            if (! empty($installArgs['post_install_command'])) {
                $payload['post_install_command'] = (string) $installArgs['post_install_command'];
            }
            if (array_key_exists('keep_artifact', $installArgs)) {
                $payload['keep_artifact'] = (bool) $installArgs['keep_artifact'];
            }
        } else {
            $file = PackageFile::query()->where('package_version_id', $version->id)->first();
            if (! $file) {
                return back()->withErrors(['package_deploy' => 'No package artifact found for this version. Upload a file or configure source URI first.'])->withInput();
            }

            $requestPublicBase = rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/');
            $publicBaseUrl = rtrim((string) ($data['public_base_url'] ?? $requestPublicBase), '/');
            if (app(PackageDeliveryService::class)->isLocalOnlyHost($publicBaseUrl)) {
                return back()->withErrors([
                    'package_deploy' => 'Package download link cannot use localhost/127.0.0.1. Use a LAN IP or DNS host reachable from client PCs.',
                    'public_base_url' => 'Package download link cannot use localhost/127.0.0.1. Use a LAN IP or DNS host reachable from client PCs.',
                ])->withInput();
            }

            $downloadUrl = app(PackageDeliveryService::class)->resolvePackageArtifactDownloadUrl(
                $request,
                $file,
                (int) ($data['expires_hours'] ?? 24),
                $publicBaseUrl
            );
            $extension = strtolower(pathinfo($file->file_name, PATHINFO_EXTENSION));
            if (! in_array($extension, ['msi', 'exe'], true) && in_array((string) $package->package_type, ['msi', 'exe'], true) && $extension === '') {
                // Extensionless artifact (e.g. "download"): fall back to the package type.
                $extension = (string) $package->package_type;
                $file->file_name = $file->file_name.'.'.$extension;
            }
            if ($extension === 'msi') {
                $jobType = 'install_msi';
            } elseif ($extension === 'exe') {
                $jobType = 'install_exe';
            } else {
                return back()->withErrors([
                    'package_deploy' => 'Only .msi and .exe artifacts are supported for remote package deploy.',
                ])->withInput();
            }

            $payload['download_url'] = $downloadUrl;
            $payload = app(\App\Services\Packages\PackageIntegrity::class)->apply($payload, $file);
            $payload['file_name'] = $file->file_name;
            if ($jobType === 'install_exe') {
                $payload['silent_args'] = (string) ($installArgs['silent_args'] ?? '/S');
            }
            if ($jobType === 'install_msi') {
                $payload['msi_args'] = (string) ($installArgs['msi_args'] ?? '/qn /norestart');
            }
        }

        $createdJobs = 0;
        $createdRuns = 0;
        if ($data['target_scope'] === 'all') {
            $deviceIds = Device::query()->pluck('id');
            $index = 0;
            foreach ($deviceIds as $deviceId) {
                $job = DmsJob::query()->create([
                    'id' => (string) Str::uuid(),
                    'job_type' => $jobType,
                    'status' => 'queued',
                    'priority' => $priority,
                    'payload' => $payload,
                    'target_type' => 'device',
                    'target_id' => $deviceId,
                    'created_by' => $request->user()?->id,
                ]);
                JobRun::query()->create([
                    'id' => (string) Str::uuid(),
                    'job_id' => $job->id,
                    'device_id' => $deviceId,
                    'status' => 'pending',
                    'next_retry_at' => $staggerSeconds > 0 ? now()->addSeconds($index * $staggerSeconds) : null,
                ]);
                $createdJobs++;
                $createdRuns++;
                $index++;
            }
        } elseif ($data['target_scope'] === 'group') {
            $targetId = (string) $data['target_id'];
            DeviceGroup::query()->findOrFail($targetId);

            $job = DmsJob::query()->create([
                'id' => (string) Str::uuid(),
                'job_type' => $jobType,
                'status' => 'queued',
                'priority' => $priority,
                'payload' => $payload,
                'target_type' => 'group',
                'target_id' => $targetId,
                'created_by' => $request->user()?->id,
            ]);
            $createdJobs++;

            $deviceIds = \DB::table('device_group_memberships')
                ->where('device_group_id', $targetId)
                ->pluck('device_id');
            $index = 0;
            foreach ($deviceIds as $deviceId) {
                JobRun::query()->create([
                    'id' => (string) Str::uuid(),
                    'job_id' => $job->id,
                    'device_id' => $deviceId,
                    'status' => 'pending',
                    'next_retry_at' => $staggerSeconds > 0 ? now()->addSeconds($index * $staggerSeconds) : null,
                ]);
                $createdRuns++;
                $index++;
            }
        } else {
            $targetId = (string) $data['target_id'];
            Device::query()->findOrFail($targetId);
            $job = DmsJob::query()->create([
                'id' => (string) Str::uuid(),
                'job_type' => $jobType,
                'status' => 'queued',
                'priority' => $priority,
                'payload' => $payload,
                'target_type' => 'device',
                'target_id' => $targetId,
                'created_by' => $request->user()?->id,
            ]);
            JobRun::query()->create([
                'id' => (string) Str::uuid(),
                'job_id' => $job->id,
                'device_id' => $targetId,
                'status' => 'pending',
            ]);
            $createdJobs++;
            $createdRuns++;
        }

        $auditLogger->log('package.deploy.web', 'package_version', $version->id, null, [
            'package_id' => $package->id,
            'job_type' => $jobType,
            'target_scope' => $data['target_scope'],
            'target_id' => $data['target_id'] ?? null,
            'created_jobs' => $createdJobs,
            'created_runs' => $createdRuns,
        ], $request->user()?->id);

        return back()->with('status', "Package deploy queued. Jobs: {$createdJobs}, runs: {$createdRuns}.");
    }

    public function downloadPackageFile(string $packageFileId)
    {
        $packageFile = PackageFile::query()->findOrFail($packageFileId);
        $storedPath = app(PackageDeliveryService::class)->resolvePackageArtifactStoragePath($packageFile) ?? '';
        if ($storedPath === '' || ! is_file(storage_path('app'.DIRECTORY_SEPARATOR.$storedPath))) {
            abort(404, 'Package artifact not found');
        }

        return response()->download(
            storage_path('app'.DIRECTORY_SEPARATOR.$storedPath),
            $packageFile->file_name
        );
    }

    public function downloadPackageFilePublic(string $packageFileId)
    {
        abort_unless(
            strtolower($this->settingString('packages.download_url_mode', 'signed')) === 'public',
            404
        );

        $packageFile = PackageFile::query()->findOrFail($packageFileId);
        $storedPath = app(PackageDeliveryService::class)->resolvePackageArtifactStoragePath($packageFile) ?? '';
        if ($storedPath === '' || ! is_file(storage_path('app'.DIRECTORY_SEPARATOR.$storedPath))) {
            abort(404, 'Package artifact not found');
        }

        return response()->download(
            storage_path('app'.DIRECTORY_SEPARATOR.$storedPath),
            $packageFile->file_name
        );
    }

    private function deletePackageDeploymentData(array $packageVersionIds): array
    {
        $packageVersionIds = array_values(array_filter(array_map(static fn ($id) => (string) $id, $packageVersionIds)));
        if ($packageVersionIds === []) {
            return ['jobs' => 0, 'job_runs' => 0];
        }

        $candidateJobs = DmsJob::query()
            ->whereIn('job_type', ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive', 'uninstall_package', 'uninstall_msi', 'uninstall_exe', 'uninstall_archive'])
            ->where(function ($query) use ($packageVersionIds) {
                foreach ($packageVersionIds as $id) {
                    $query->orWhere('payload', 'like', '%'.$id.'%');
                }
            })
            ->get();

        $jobIds = $candidateJobs
            ->filter(function (DmsJob $job) use ($packageVersionIds) {
                $payload = is_array($job->payload) ? $job->payload : [];
                $versionId = (string) ($payload['package_version_id'] ?? '');
                return in_array($versionId, $packageVersionIds, true);
            })
            ->pluck('id')
            ->values();

        if ($jobIds->isEmpty()) {
            return ['jobs' => 0, 'job_runs' => 0];
        }

        $deletedRuns = JobRun::query()->whereIn('job_id', $jobIds)->delete();
        $deletedJobs = DmsJob::query()->whereIn('id', $jobIds)->delete();

        return [
            'jobs' => (int) $deletedJobs,
            'job_runs' => (int) $deletedRuns,
        ];
    }

    public function packageWindowsStoreIcon(Request $request): JsonResponse|RedirectResponse
    {
        // The package cards use this address as an <img> source: an image request is sent on to the
        // store picture (https, Microsoft hosts only); a script still gets the JSON.
        $wantsImage = ! $request->expectsJson() && str_contains(strtolower((string) $request->header('Accept', '')), 'image/');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255'],
        ]);

        $name = trim((string) ($data['name'] ?? ''));
        $slug = trim((string) ($data['slug'] ?? ''));

        if ($name === '' && $slug === '') {
            return response()->json(['icon_url' => null], 404);
        }

        $cacheKey = 'packages.windows_store_icon.'.sha1(strtolower($name.'|'.$slug));
        $resolved = Cache::remember($cacheKey, now()->addHours(12), function () use ($name, $slug) {
            return app(WindowsStoreIconResolver::class)->resolveWindowsStoreIcon($name, $slug !== '' ? $slug : null);
        });

        if (! is_array($resolved) || ! is_string($resolved['icon_url'] ?? null) || trim((string) $resolved['icon_url']) === '') {
            return response()->json(['icon_url' => null], 404);
        }

        if ($wantsImage) {
            $iconUrl = (string) $resolved['icon_url'];
            $host = strtolower((string) parse_url($iconUrl, PHP_URL_HOST));
            $trusted = str_starts_with($iconUrl, 'https://') && ($host === 'microsoft.com' || str_ends_with($host, '.microsoft.com') || str_ends_with($host, '.s-microsoft.com'));
            if (! $trusted) {
                return response()->json(['icon_url' => null], 404);
            }

            return redirect()->away($iconUrl)->setCache(['private' => true, 'max_age' => 43200]);
        }

        return response()->json([
            'icon_url' => (string) $resolved['icon_url'],
            'product_id' => (string) ($resolved['product_id'] ?? ''),
            'title' => (string) ($resolved['title'] ?? ''),
        ]);
    }

    public function packageSha256FromUri(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source_uri' => ['required', 'url', 'max:2000'],
        ]);

        try {
            $resolved = app(RemoteArtifactService::class)->computeRemoteArtifactSha256((string) $data['source_uri']);
            return response()->json($resolved);
        } catch (\Throwable $e) {
            return response()->json([
                'error' => 'Unable to fetch SHA256 from Source URI: '.$e->getMessage(),
            ], 422);
        }
    }

    private function deletePackageArtifactForFile(PackageFile $file): bool
    {
        $storagePath = app(PackageDeliveryService::class)->resolvePackageArtifactStoragePath($file);
        if ($storagePath === null || $storagePath === '') {
            return false;
        }

        try {
            return \Illuminate\Support\Facades\Storage::delete($storagePath);
        } catch (\Throwable) {
            return false;
        }
    }
}
