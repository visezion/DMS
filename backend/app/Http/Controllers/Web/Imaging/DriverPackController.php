<?php

namespace App\Http\Controllers\Web\Imaging;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Imaging\DriverPack;
use App\Models\Imaging\ImagingFile;
use App\Services\Imaging\ImageLibraryService;
use App\Services\Imaging\ImagingException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Driver packs added offline after an image is applied, matched to computers by manufacturer, model and optional SKU. */
class DriverPackController extends Controller
{
    public function index(Request $request): View
    {
        return view('admin.imaging.drivers', [
            'packs' => DriverPack::query()->with('file')->orderBy('manufacturer')->orderBy('model')->get(),
            'files' => ImagingFile::query()->where('kind', ImagingFile::KIND_DRIVER_PACK)->whereNotIn('id', DriverPack::query()->pluck('file_id'))->latest()->limit(50)->get(),
            'models' => $this->fleetModels(),
            'canManage' => (bool) $request->user()?->hasPermission('imaging.manage'),
        ]);
    }

    public function store(Request $request, ImageLibraryService $library): RedirectResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'manufacturer' => ['required', 'string', 'max:120'],
            'model' => ['required', 'string', 'max:160'],
            'sku' => ['nullable', 'string', 'max:80'],
            'architecture' => ['required', 'in:amd64,arm64'],
            'file_id' => ['required', 'uuid'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        try {
            $pack = $library->createDriverPack($data['label'], $data['manufacturer'], $data['model'], $data['sku'] ?? null, $data['architecture'],
                ImagingFile::query()->findOrFail($data['file_id']), $data['notes'] ?? null, $request->user()?->id);
        } catch (ImagingException $e) {
            return back()->withInput()->withErrors(['imaging' => $e->getMessage()]);
        }

        return back()->with('status', 'Driver pack "'.$pack->label.'" added for '.$pack->manufacturer.' '.$pack->model.'.');
    }

    public function toggle(Request $request, DriverPack $pack, ImageLibraryService $library): RedirectResponse
    {
        $library->setDriverPackStatus($pack, $pack->status !== 'active', $request->user()?->id);

        return back()->with('status', '"'.$pack->label.'" is now '.($pack->status === 'active' ? 'used' : 'not used').' when imaging.');
    }

    public function destroy(Request $request, DriverPack $pack, ImageLibraryService $library): RedirectResponse
    {
        $library->deleteDriverPack($pack, $request->user()?->id);

        return back()->with('status', 'Driver pack deleted.');
    }

    /**
     * Manufacturer / model / SKU combinations the agents report, with counts and whether a driver pack covers them, so the admin
     * knows which packs are missing.
     *
     * @return list<array{manufacturer:string,model:string,sku:?string,count:int}>
     */
    private function fleetModels(): array
    {
        $rows = [];
        Device::query()->select(['id', 'tags'])->chunk(500, function ($devices) use (&$rows) {
            foreach ($devices as $device) {
                $identity = is_array($device->tags['inventory']['device_identity'] ?? null) ? $device->tags['inventory']['device_identity'] : [];
                $manufacturer = trim((string) ($identity['manufacturer'] ?? ''));
                $model = trim((string) ($identity['model'] ?? ''));
                if ($manufacturer === '' || $model === '') {
                    continue;
                }
                $sku = trim((string) ($identity['system_sku'] ?? $identity['sku'] ?? '')) ?: null;
                $key = mb_strtolower($manufacturer.'|'.$model.'|'.$sku);
                $rows[$key] ??= ['manufacturer' => $manufacturer, 'model' => $model, 'sku' => $sku, 'count' => 0];
                $rows[$key]['count']++;
            }
        });
        usort($rows, fn ($a, $b) => $b['count'] <=> $a['count']);

        return array_slice(array_values($rows), 0, 50);
    }
}
