<?php

namespace App\Http\Controllers\Web\Packages;

use App\Http\Controllers\Controller;
use App\Services\Packages\AppCatalogService;
use App\Services\Packages\PackageUrlImportService;
use App\Services\Packages\WingetIndex;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

/**
 * Easier packages: the app catalog (one click turns a common app into a winget package, or any winget id) and "Import from a download
 * URL" (DMS downloads the installer, recognises it and suggests silent switches; the admin confirms).
 */
class AppCatalogController extends Controller
{
    public function catalog(Request $request, AppCatalogService $catalog, WingetIndex $index): View
    {
        $apps = $catalog->apps();
        $query = mb_substr(trim((string) $request->query('q', '')), 0, 100);
        $results = $query !== '' ? $index->search($query) : [];
        $existing = $catalog->packageIdsByWingetId(array_column($results, 'id'));

        return view('admin.packages.catalog', [
            'apps' => $apps,
            'categories' => $apps->pluck('category')->unique()->values(),
            'wingetQuery' => $query,
            'wingetResults' => array_map(fn (array $r) => $r + ['package_id' => $existing[strtolower($r['id'])] ?? null], $results),
            'wingetIndex' => $index->status(),
        ]);
    }

    /** "Update now" on the App catalog: downloads the winget catalog index at once instead of waiting for the daily run. */
    public function refreshWingetIndex(Request $request, WingetIndex $index, AuditLogger $audit): RedirectResponse
    {
        try {
            $apps = $index->sync();
        } catch (RuntimeException $e) {
            return back()->withErrors(['winget_index' => $e->getMessage()]);
        }
        $audit->log('packages.winget_index.refreshed', 'winget_index', 'winget-index', null, ['apps' => $apps], $request->user()?->id);

        return back()->with('status', 'The winget catalog was updated.');
    }

    public function add(Request $request, AppCatalogService $catalog): RedirectResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:64']]);
        try {
            $package = $catalog->addFromCatalog($data['key'], $request->user()?->id);
        } catch (RuntimeException $e) {
            return back()->withErrors(['catalog' => $e->getMessage()]);
        }

        return redirect()->route('admin.packages.show', $package->id)->with('status', 'The app is ready as a package. Deploy it to devices or a group below.');
    }

    public function addWinget(Request $request, AppCatalogService $catalog): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'winget_id' => ['required', 'string', 'max:128'],
            'scope' => ['nullable', 'in:machine,user'],
        ]);
        try {
            $package = $catalog->addWingetId((string) ($data['name'] ?? ''), $data['winget_id'], (string) ($data['scope'] ?? 'machine'), $request->user()?->id);
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['winget_id' => $e->getMessage()]);
        }

        return redirect()->route('admin.packages.show', $package->id)->with('status', 'The app is ready as a package. Deploy it to devices or a group below.');
    }

    public function importForm(Request $request, PackageUrlImportService $imports): View
    {
        $import = null;
        if (is_string($request->query('import'))) {
            try {
                $import = $imports->owned($request->query('import'), (int) $request->user()->id);
            } catch (RuntimeException) {
                $import = null;
            }
        }

        return view('admin.packages.import-url', ['import' => $import]);
    }

    public function importStart(Request $request, PackageUrlImportService $imports): RedirectResponse
    {
        $data = $request->validate(['url' => ['required', 'url', 'max:2000']]);
        try {
            $import = $imports->start($data['url'], (int) $request->user()->id);
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['url' => $e->getMessage()]);
        }

        return redirect()->route('admin.packages.import.form', ['import' => $import['id']]);
    }

    public function importStatus(Request $request, string $importId, PackageUrlImportService $imports): JsonResponse
    {
        try {
            $import = $imports->owned($importId, (int) $request->user()->id);
        } catch (RuntimeException $e) {
            return response()->json(['status' => 'missing', 'error' => $e->getMessage()], 404);
        }

        return response()->json(['status' => $import['status'], 'error' => $import['error'] ?? null]);
    }

    public function importConfirm(Request $request, string $importId, PackageUrlImportService $imports): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'publisher' => ['nullable', 'string', 'max:255'],
            'version' => ['required', 'string', 'max:100'],
            'silent_args' => ['nullable', 'string', 'max:500'],
            'detection_type' => ['nullable', 'in:file,product_code,registry,version'],
            'detection_value' => ['nullable', 'string', 'max:1000'],
        ]);
        try {
            $package = $imports->confirm($importId, (int) $request->user()->id, $data);
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['import' => $e->getMessage()]);
        }

        return redirect()->route('admin.packages.show', $package->id)->with('status', 'Package created from the download. PCs download the file from this DMS server.');
    }

    public function importDiscard(Request $request, string $importId, PackageUrlImportService $imports): RedirectResponse
    {
        try {
            $imports->discard($importId, (int) $request->user()->id);
        } catch (RuntimeException) {
            // already gone
        }

        return redirect()->route('admin.packages.import.form')->with('status', 'The download was discarded.');
    }
}
