<?php

namespace App\Http\Controllers\Web\Protection;

use App\Exceptions\ProtectionException;
use App\Models\ProtectionEngineRelease;
use App\Services\Protection\EngineAutoSetup;
use App\Services\Protection\EngineBuildService;
use App\Services\Protection\EngineReleaseService;
use App\Services\Protection\Queries\ProtectionReleaseQuery;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Engine and Driver Releases. Only protection ENGINE releases are registered; a release zip may bundle the test-signed
 * native kernel driver (`driver/driver.json`), which is read on registration and shown per release (never a separate
 * driver deployment). Deploying a release goes through ProtectionActionController
 * (`engine_install`), so it gets the same review step and the same service checks as every other command.
 */
class ProtectionReleaseController extends ProtectionWebController
{
    public function index(Request $request, ProtectionReleaseQuery $releases, EngineAutoSetup $setup, EngineBuildService $builder): View
    {
        $activeStable = ProtectionEngineRelease::query()
            ->where('channel', EngineAutoSetup::CHANNEL)->where('platform', EngineBuildService::PLATFORM)
            ->where('status', ProtectionEngineRelease::STATUS_ACTIVE)->first();
        // A newer server build that waits as a draft because an uploaded package is active: the page offers to switch.
        $waiting = ProtectionEngineRelease::query()
            ->where('channel', EngineAutoSetup::CHANNEL)->where('platform', EngineBuildService::PLATFORM)
            ->where('status', ProtectionEngineRelease::STATUS_DRAFT)->where('origin', EngineReleaseService::ORIGIN_SERVER_BUILD)
            ->orderByDesc('created_at')->first();
        if ($waiting !== null && $activeStable !== null && version_compare((string) $waiting->version, (string) $activeStable->version, '<=')) {
            $waiting = null;
        }
        $engine = [
            'state' => $setup->state(),
            'availability' => $builder->availability(),
            'active' => $activeStable,
            'waiting' => $waiting,
        ];

        $filters = [];
        if (in_array($request->query('status'), ['draft', 'active', 'retired'], true)) {
            $filters['status'] = \App\Support\QueryText::get($request, 'status');
        }
        if (in_array($request->query('channel'), ProtectionReleaseQuery::channels(), true)) {
            $filters['channel'] = \App\Support\QueryText::get($request, 'channel');
        }
        if (in_array($request->query('platform'), ProtectionReleaseQuery::platforms(), true)) {
            $filters['platform'] = \App\Support\QueryText::get($request, 'platform');
        }

        return view('admin.protection.releases', [
            'can' => $this->access($request)->flags(),
            'releases' => $this->linkable($releases->releases($filters, 25, $this->pageNumber($request)), $request),
            'active' => $releases->active(),
            'filters' => $filters,
            'channels' => ProtectionReleaseQuery::channels(),
            'platforms' => ProtectionReleaseQuery::platforms(),
            'groups' => $this->groupOptions(),
            'engine' => $engine,
            'uploadLimits' => [
                'upload_max_filesize' => (string) ini_get('upload_max_filesize'),
                'post_max_size' => (string) ini_get('post_max_size'),
                'service_max_mb' => (int) (EngineReleaseService::MAX_UPLOAD_KB / 1024),
                'directory' => 'storage/app/'.EngineReleaseService::STORAGE_DIR,
            ],
        ]);
    }

    /**
     * Upload an artifact (multipart) or register one that already sits in storage/app/protection-engine-releases.
     * The SHA-256 and the size are always computed by the server.
     */
    public function store(Request $request, EngineReleaseService $releases): RedirectResponse
    {
        $file = $request->file('artifact');
        if ($file !== null && ! $file->isValid()) {
            return $this->failure($request, ProtectionException::validation(['artifact' => ['The upload failed: '.$file->getErrorMessage().' Large files depend on upload_max_filesize and post_max_size in php.ini; you can also copy the file into storage/app/'.EngineReleaseService::STORAGE_DIR.' and register its path.']]), 'admin.protection.releases');
        }

        $validator = Validator::make($request->all(), [
            'artifact' => ['nullable', 'file', 'max:'.EngineReleaseService::MAX_UPLOAD_KB],
            'artifact_path' => ['nullable', 'string', 'max:500'],
        ]);
        if ($validator->fails()) {
            return redirect()->back(302, [], route('admin.protection.releases'))->withErrors($validator)->withInput();
        }

        $meta = $request->only(['version', 'channel', 'platform', 'notes']);
        $userId = $this->actor($request)->id;

        try {
            if ($request->hasFile('artifact')) {
                $release = $releases->registerUpload($request->file('artifact'), $meta, $userId);
            } elseif ($request->filled('artifact_path')) {
                $release = $releases->registerExisting((string) $request->input('artifact_path'), $meta, $userId);
            } else {
                // Every problem of the form is listed together: the version is checked as well as the missing file.
                $problems = [];
                $version = $meta['version'] ?? null;
                if (! is_string($version) || preg_match('/^\d+\.\d+\.\d+([-+][0-9A-Za-z.-]+)?$/', trim($version)) !== 1 || strlen(trim($version)) > 64) {
                    $problems['version'] = ['Must look like 1.2.3 (optionally with a -prerelease or +build suffix).'];
                }
                $problems['artifact'] = ['Choose an artifact file to upload, or give the path of a file in storage/app/'.EngineReleaseService::STORAGE_DIR.'.'];

                throw ProtectionException::validation($problems);
            }
        } catch (ProtectionException $e) {
            return $this->failure($request, $e, 'admin.protection.releases');
        }

        return redirect()->route('admin.protection.releases')->with('status', 'Release '.$release->version.' ('.$release->channel.', '.$release->platform.') registered as a draft. SHA-256 '.$release->sha256.'.');
    }

    public function update(Request $request, string $releaseId, EngineReleaseService $releases): RedirectResponse
    {
        $release = $this->find($releaseId);
        $changes = [];
        if ($request->exists('notes')) {
            $changes['notes'] = trim((string) $request->input('notes')) !== '' ? trim((string) $request->input('notes')) : null;
        }
        if ($request->filled('channel')) {
            $changes['channel'] = (string) $request->input('channel');
        }

        try {
            $releases->update($release, $changes, $this->actor($request)->id);
        } catch (ProtectionException $e) {
            return $this->failure($request, $e, 'admin.protection.releases');
        }

        return redirect()->back(302, [], route('admin.protection.releases'))->with('status', 'Release '.$release->version.' updated.');
    }

    public function activate(Request $request, string $releaseId, EngineReleaseService $releases): RedirectResponse
    {
        $release = $this->find($releaseId);

        try {
            $releases->activate($release, $this->actor($request)->id);
        } catch (ProtectionException $e) {
            return $this->failure($request, $e, 'admin.protection.releases');
        }

        return redirect()->back(302, [], route('admin.protection.releases'))->with('status', 'Release '.$release->version.' is now the active '.$release->channel.' release for '.$release->platform.'. The previously active one was retired.');
    }

    public function retire(Request $request, string $releaseId, EngineReleaseService $releases): RedirectResponse
    {
        $release = $this->find($releaseId);

        try {
            $releases->retire($release, $this->actor($request)->id);
        } catch (ProtectionException $e) {
            return $this->failure($request, $e, 'admin.protection.releases');
        }

        return redirect()->back(302, [], route('admin.protection.releases'))->with('status', 'Release '.$release->version.' retired. It can no longer be deployed.');
    }

    public function destroy(Request $request, string $releaseId, EngineReleaseService $releases): RedirectResponse
    {
        $release = $this->find($releaseId);

        try {
            $releases->delete($release, $this->actor($request)->id);
        } catch (ProtectionException $e) {
            return $this->failure($request, $e, 'admin.protection.releases');
        }

        return redirect()->route('admin.protection.releases')->with('status', 'Release '.$release->version.' deleted and its file removed.');
    }

    /**
     * "Build now": the scheduler builds within a minute (the page follows it). Without a running scheduler (a test machine started
     * with php artisan serve) the build runs in this request instead, so the button always does something.
     */
    public function build(Request $request, EngineAutoSetup $setup, EngineBuildService $builder): RedirectResponse
    {
        $availability = $builder->availability();
        if (! $availability['ok']) {
            return redirect()->route('admin.protection.releases')->withErrors(['engine_build' => 'This server cannot build the engine. '.$availability['reason']]);
        }
        if (! $setup->request($this->actor($request)->id)) {
            return redirect()->route('admin.protection.releases')->with('status', 'The engine is already being built. This page shows when it is ready.');
        }
        if (! $setup->schedulerAlive()) {
            @set_time_limit(EngineBuildService::BUILD_TIMEOUT_SECONDS * 2);
            $result = $setup->run();

            return $result['status'] === 'failed'
                ? redirect()->route('admin.protection.releases')->withErrors(['engine_build' => $result['message']])
                : redirect()->route('admin.protection.releases')->with('status', $result['message']);
        }

        return redirect()->route('admin.protection.releases')->with('status', 'DMS is building the engine. It usually takes one to three minutes; this page shows when it is ready.');
    }

    /** What the build is doing, for the page to follow without reloading. */
    public function buildStatus(EngineAutoSetup $setup): JsonResponse
    {
        $state = $setup->state();

        return response()->json([
            'status' => $state['status'],
            'version' => $state['version'],
            'message' => $state['message'],
        ]);
    }

    private function find(string $releaseId): ProtectionEngineRelease
    {
        abort_unless(Str::isUuid($releaseId), 404);

        return ProtectionEngineRelease::query()->find($releaseId) ?? abort(404);
    }
}
