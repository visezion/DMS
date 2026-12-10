<?php

namespace App\Http\Controllers\Web\Imaging;

use App\Http\Controllers\Controller;
use App\Models\Imaging\GoldenImage;
use App\Models\Imaging\GoldenImageVersion;
use App\Models\Imaging\ImagingFile;
use App\Services\Imaging\ImageLibraryService;
use App\Services\Imaging\ImagingException;
use App\Services\Imaging\WimInspector;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Windows images and their versions: create an image, add versions from uploaded or registered WIM files, approve, retire, delete. */
class ImageLibraryController extends Controller
{
    public function index(Request $request): View
    {
        $images = GoldenImage::query()->withCount('versions')->orderBy('name')->get();
        $versions = GoldenImageVersion::query()->whereIn('golden_image_id', $images->pluck('id'))->orderByDesc('version')->get()->groupBy('golden_image_id');

        return view('admin.imaging.index', [
            'images' => $images,
            'versionsByImage' => $versions,
            'pendingFiles' => $this->unattachedFiles(ImagingFile::KIND_IMAGE),
            'canManage' => (bool) $request->user()?->hasPermission('imaging.manage'),
            'setup' => $setup = app(\App\Services\Imaging\ImagingSetupGuide::class)->steps(),
            'setupSummary' => app(\App\Services\Imaging\ImagingSetupGuide::class)->summary($setup),
        ]);
    }

    public function store(Request $request, ImageLibraryService $library): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'architecture' => ['required', 'in:amd64,arm64'],
        ]);
        try {
            $image = $library->createImage($data['name'], $data['description'] ?? null, $data['architecture'], $request->user()?->id);
        } catch (ImagingException $e) {
            return back()->withInput()->withErrors(['imaging' => $e->getMessage()]);
        }

        return redirect()->route('admin.imaging.show', $image)->with('status', '"'.$image->name.'" image created. Now add its first version.');
    }

    public function show(Request $request, GoldenImage $image, WimInspector $inspector): View
    {
        return view('admin.imaging.show', [
            'image' => $image,
            'versions' => $image->versions()->with('file')->get(),
            'readyFiles' => $this->unattachedFiles(ImagingFile::KIND_IMAGE)->where('status', ImagingFile::STATUS_READY)->values(),
            'pendingFiles' => $this->unattachedFiles(ImagingFile::KIND_IMAGE),
            'canManage' => (bool) $request->user()?->hasPermission('imaging.manage'),
            'canDeploy' => (bool) $request->user()?->hasPermission('imaging.deploy'),
            'canCapture' => (bool) $request->user()?->hasPermission('imaging.capture'),
            'devices' => $request->user()?->hasPermission('imaging.capture') ? \App\Models\Device::query()->orderBy('hostname')->limit(1000)->get(['id', 'hostname']) : collect(),
            'sealProfiles' => \App\Models\Imaging\AgentSealProfile::query()->with('token')->whereNull('revoked_at')->where('expires_at', '>', now())->orderBy('name')->get()->filter(fn ($p) => $p->state() === 'active')->values(),
            'wimlib' => $inspector->available(),
        ]);
    }

    public function update(Request $request, GoldenImage $image, ImageLibraryService $library): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:1000']]);

        return $this->attempt(fn () => $library->updateImage($image, $data['name'], $data['description'] ?? null, $request->user()?->id), 'Image saved.');
    }

    public function destroy(Request $request, GoldenImage $image, ImageLibraryService $library): RedirectResponse
    {
        try {
            $library->deleteImage($image, $request->user()?->id);
        } catch (ImagingException $e) {
            return back()->withErrors(['imaging' => $e->getMessage()]);
        }

        return redirect()->route('admin.imaging.index')->with('status', 'Image deleted.');
    }

    public function storeVersion(Request $request, GoldenImage $image, ImageLibraryService $library): RedirectResponse
    {
        // "source" is "<file id>:<image index>": one choice per Windows edition inside each checked WIM file.
        $data = $request->validate([
            'source' => ['required', 'string', 'regex:/^[0-9a-fA-F-]{36}:\d{1,3}$/'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        [$fileId, $index] = explode(':', $data['source']);
        $file = ImagingFile::query()->findOrFail($fileId);

        return $this->attempt(function () use ($library, $image, $file, $index, $data, $request) {
            $version = $library->addVersion($image, $file, (int) $index, $data['notes'] ?? null, $request->user()?->id);

            return 'Version '.$version->version.' added as a draft.'.($version->fleetBlocker() ? ' '.$version->fleetBlocker() : ' Approve it to make it available.');
        });
    }

    public function updateVersion(Request $request, GoldenImageVersion $version, ImageLibraryService $library): RedirectResponse
    {
        $data = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
            'pilot_required' => ['required', 'integer', 'min:0', 'max:50'],
            'boot_signer' => ['nullable', 'in:pca2011,uefi2023,both'],
        ]);

        return $this->attempt(fn () => $library->updateVersion($version, $data['notes'] ?? null, (int) $data['pilot_required'], $data['boot_signer'] ?? null, $request->user()?->id), 'Version '.$version->version.' saved.');
    }

    public function attest(Request $request, GoldenImageVersion $version, ImageLibraryService $library): RedirectResponse
    {
        $data = $request->validate([
            'generalized' => ['required', 'in:yes,no'],
            'contains_agent' => ['required', 'in:yes,no,sealed'],
            'confirm' => ['accepted'],
        ]);

        return $this->attempt(fn () => $library->attestGeneralized($version, $data['generalized'] === 'yes', $data['contains_agent'] !== 'no', $request->user()?->id, $data['contains_agent'] === 'sealed'), 'Version '.$version->version.' updated.');
    }

    public function approve(Request $request, GoldenImageVersion $version, ImageLibraryService $library): RedirectResponse
    {
        return $this->attempt(fn () => $library->approve($version, $request->user()?->id), 'Version '.$version->version.' approved. It can now be deployed to pilot computers.');
    }

    public function retire(Request $request, GoldenImageVersion $version, ImageLibraryService $library): RedirectResponse
    {
        return $this->attempt(fn () => $library->retire($version, $request->user()?->id), 'Version '.$version->version.' retired. It is no longer offered for deployment.');
    }

    public function destroyVersion(Request $request, GoldenImageVersion $version, ImageLibraryService $library): RedirectResponse
    {
        return $this->attempt(fn () => $library->deleteVersion($version, $request->user()?->id), 'Version '.$version->version.' and its file were deleted.');
    }

    /** Files of a kind that no image, boot environment or driver pack uses yet (still uploading, being checked, ready or failed). */
    private function unattachedFiles(string $kind)
    {
        $used = GoldenImageVersion::query()->pluck('file_id');

        return ImagingFile::query()->where('kind', $kind)->whereNotIn('id', $used)->latest()->limit(50)->get();
    }

    private function attempt(callable $action, ?string $success = null): RedirectResponse
    {
        try {
            $result = $action();
        } catch (ImagingException $e) {
            return back()->withInput()->withErrors(['imaging' => $e->getMessage()]);
        }

        return back()->with('status', is_string($result) ? $result : (string) $success);
    }
}
