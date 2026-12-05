<?php

namespace App\Http\Controllers\Web\Imaging;

use App\Http\Controllers\Controller;
use App\Models\Imaging\BootEnvironment;
use App\Models\Imaging\ImagingFile;
use App\Services\Imaging\ImageLibraryService;
use App\Services\Imaging\ImagingException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The WinPE boot environments the organisation built with its own ADK; one is active per architecture. */
class BootEnvironmentController extends Controller
{
    public function index(Request $request): View
    {
        $used = BootEnvironment::query()->pluck('wim_file_id')->merge(BootEnvironment::query()->pluck('sdi_file_id'));

        return view('admin.imaging.boot', [
            'environments' => BootEnvironment::query()->with(['wimFile', 'sdiFile'])->latest()->get(),
            'wimFiles' => ImagingFile::query()->where('kind', ImagingFile::KIND_BOOT_WIM)->whereNotIn('id', $used)->latest()->limit(50)->get(),
            'sdiFiles' => ImagingFile::query()->where('kind', ImagingFile::KIND_BOOT_SDI)->whereNotIn('id', $used)->latest()->limit(50)->get(),
            'canManage' => (bool) $request->user()?->hasPermission('imaging.manage'),
        ]);
    }

    public function store(Request $request, ImageLibraryService $library): RedirectResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'wim_file_id' => ['required', 'uuid'],
            'sdi_file_id' => ['required', 'uuid'],
            'adk_version' => ['nullable', 'string', 'max:40'],
            'boot_signer' => ['required', 'in:pca2011,uefi2023,both,unknown'],
            'drivers' => ['nullable', 'string', 'max:4000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        try {
            $environment = $library->createBootEnvironment(
                $data['label'], ImagingFile::query()->findOrFail($data['wim_file_id']), ImagingFile::query()->findOrFail($data['sdi_file_id']),
                $data['adk_version'] ?? null, $data['boot_signer'], preg_split('/\r\n|\r|\n/', (string) ($data['drivers'] ?? '')) ?: [],
                $data['notes'] ?? null, $request->user()?->id,
            );
        } catch (ImagingException $e) {
            return back()->withInput()->withErrors(['imaging' => $e->getMessage()]);
        }

        return back()->with('status', 'Boot environment "'.$environment->label.'" added. Activate it to use it.');
    }

    public function activate(Request $request, BootEnvironment $environment, ImageLibraryService $library): RedirectResponse
    {
        $library->activateBootEnvironment($environment, $request->user()?->id);

        return back()->with('status', '"'.$environment->label.'" is now the active boot environment for '.$environment->architecture.' computers.');
    }

    public function retire(Request $request, BootEnvironment $environment, ImageLibraryService $library): RedirectResponse
    {
        $library->retireBootEnvironment($environment, $request->user()?->id);

        return back()->with('status', '"'.$environment->label.'" retired.');
    }

    public function destroy(Request $request, BootEnvironment $environment, ImageLibraryService $library): RedirectResponse
    {
        try {
            $library->deleteBootEnvironment($environment, $request->user()?->id);
        } catch (ImagingException $e) {
            return back()->withErrors(['imaging' => $e->getMessage()]);
        }

        return back()->with('status', 'Boot environment deleted.');
    }
}
