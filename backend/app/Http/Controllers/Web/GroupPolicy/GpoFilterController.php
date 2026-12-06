<?php

namespace App\Http\Controllers\Web\GroupPolicy;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\GroupPolicy\AdmxImporter;
use App\Services\GroupPolicy\GpoDirectoryReader;
use App\Services\GroupPolicy\GpoFilters;
use App\Services\GroupPolicy\GpoRules;
use App\Services\GroupPolicy\GpoTransfer;
use App\Models\GroupPolicy\GpoCatalogEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Who a GPO applies to (security filtering, WMI filters), GPOs as files (export, import, Registry.pol of a GPMC backup) and
 * Administrative Templates (ADMX) for the settings list.
 */
class GpoFilterController extends Controller
{
    use HandlesGpoErrors;

    public function __construct(private readonly GpoFilters $filters, private readonly GpoDirectoryReader $reader)
    {
    }

    public function securityFilter(Request $request, string $guid): RedirectResponse
    {
        $data = $request->validate(['sids' => ['required', 'array', 'min:1', 'max:20'], 'sids.*' => ['string', 'max:190']]);

        return $this->attempt(function () use ($guid, $data, $request) {
            $this->filters->setSecurityFilter($guid, $data['sids'], $request->user()?->id);

            return $this->back($guid, 'Security filtering saved. PCs use it at their next Group Policy refresh.');
        });
    }

    public function wmiLink(Request $request, string $guid): RedirectResponse
    {
        $data = $request->validate(['filter_id' => ['nullable', 'string', 'max:40']]);

        return $this->attempt(function () use ($guid, $data, $request) {
            $this->filters->setWmiFilter($guid, $data['filter_id'] ?? null, $request->user()?->id);

            return $this->back($guid, ($data['filter_id'] ?? null) ? 'WMI filter linked. PCs check it at their next Group Policy refresh.' : 'WMI filter removed from this GPO.');
        });
    }

    public function wmiIndex(Request $request): View
    {
        try {
            $filters = $this->filters->wmiFilters();
            $error = null;
        } catch (Throwable $e) {
            $filters = [];
            $error = 'Could not read the WMI filters from the domain controller: '.$e->getMessage();
        }
        $gpoNames = [];
        try {
            foreach ($this->reader->gpos() as $gpo) {
                $gpoNames[$gpo->guid] = $gpo->name;
            }
        } catch (Throwable) {
        }

        return view('admin.group-policy.wmi-filters', ['filters' => $filters, 'readError' => $error, 'gpoNames' => $gpoNames] + $this->common($request));
    }

    public function wmiStore(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'], 'description' => ['nullable', 'string', 'max:1000'],
            'query' => ['required', 'array', 'min:1', 'max:10'], 'query.*' => ['nullable', 'string', 'max:2000'],
            'namespace' => ['nullable', 'array'], 'namespace.*' => ['nullable', 'string', 'max:200'],
        ]);
        $queries = [];
        foreach ($data['query'] as $i => $q) {
            $queries[] = ['query' => (string) $q, 'namespace' => (string) ($data['namespace'][$i] ?? '')];
        }

        return $this->attempt(function () use ($data, $queries, $request) {
            $this->filters->createWmiFilter($data['name'], (string) ($data['description'] ?? ''), $queries, $request->user()?->id);

            return redirect()->route('admin.gpo.wmi')->with('status', 'WMI filter created. Link it to a GPO on the GPO page (Filtering).');
        });
    }

    public function wmiDestroy(Request $request, string $id): RedirectResponse
    {
        return $this->attempt(function () use ($id, $request) {
            $this->filters->deleteWmiFilter($id, $request->user()?->id);

            return redirect()->route('admin.gpo.wmi')->with('status', 'WMI filter deleted.');
        });
    }

    /** The GPO as a DMS export file (JSON). */
    public function export(Request $request, string $guid, GpoTransfer $transfer, AuditLogger $audit): Response
    {
        try {
            $doc = $transfer->export($guid);
        } catch (Throwable $e) {
            return back()->withErrors(['gpo' => $e->getMessage()]);
        }
        $audit->log('gpo.export', 'gpo', (string) GpoRules::normalizeGuid($guid), null, ['settings' => count($doc['settings'])], $request->user()?->id);
        $file = preg_replace('/[^A-Za-z0-9._-]+/', '-', $doc['name']).'.dms-gpo.json';

        return response()->streamDownload(fn () => print(json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), $file, ['Content-Type' => 'application/json']);
    }

    /** A new GPO from a DMS export or from a Registry.pol file. */
    public function import(Request $request, GpoTransfer $transfer): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'], 'kind' => ['required', 'in:dms,registry_pol'], 'class' => ['nullable', 'in:MACHINE,USER'],
            'file' => ['required', 'file', 'max:4096'], 'with_filters' => ['nullable', 'boolean'],
        ]);
        $bytes = (string) file_get_contents($request->file('file')->getRealPath());

        return $this->attempt(function () use ($data, $bytes, $transfer, $request) {
            if ($data['kind'] === 'registry_pol') {
                $r = $transfer->importRegistryPol($bytes, (string) ($data['class'] ?? ''), $data['name'], $request->user()?->id);
                $message = 'GPO imported with '.$r['settings'].' setting(s)'.($r['skipped'] > 0 ? '; '.$r['skipped'].' entr(y/ies) DMS cannot write were skipped' : '').'. It is not linked yet.';
            } else {
                $doc = json_decode($bytes, true);
                if (! is_array($doc)) {
                    throw new \InvalidArgumentException('The file is not a DMS GPO export (JSON).');
                }
                $r = $transfer->import($doc, $data['name'], (bool) ($data['with_filters'] ?? false), $request->user()?->id);
                $message = 'GPO imported with '.$r['settings'].' setting(s). It is not linked yet.'.($r['notes'] !== [] ? ' '.implode(' ', $r['notes']) : '');
            }

            return redirect()->route('admin.gpo.show', trim($r['guid'], '{}'))->with('status', $message);
        });
    }

    public function admxImport(Request $request, AdmxImporter $importer, AuditLogger $audit): RedirectResponse
    {
        $request->validate(['admx' => ['required', 'file', 'max:8192'], 'adml' => ['nullable', 'file', 'max:8192']]);
        $name = (string) $request->file('admx')->getClientOriginalName();

        return $this->attempt(function () use ($request, $importer, $audit, $name) {
            $r = $importer->import($name, (string) file_get_contents($request->file('admx')->getRealPath()),
                $request->hasFile('adml') ? (string) file_get_contents($request->file('adml')->getRealPath()) : null, $request->user()?->id);
            $audit->log('gpo.catalog.admx_imported', 'gpo_catalog', mb_substr($name, 0, 100), null, $r, $request->user()?->id);

            return redirect()->route('admin.gpo.catalog')->with('status', 'Template imported: '.$r['added'].' setting(s) added, '.$r['duplicates'].' already in the list, '.($r['skipped'] + $r['invalid']).' DMS cannot write (lists, several values).');
        });
    }

    public function admxRemove(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['source' => ['required', 'string', 'max:120', 'starts_with:admx:']]);
        $removed = GpoCatalogEntry::query()->where('source', $data['source'])->delete();
        $audit->log('gpo.catalog.admx_removed', 'gpo_catalog', $data['source'], null, ['removed' => $removed], $request->user()?->id);

        return redirect()->route('admin.gpo.catalog')->with('status', 'Template removed from the list ('.$removed.' setting(s)). GPOs that set them keep their values.');
    }

    private function back(string $guid, string $message): RedirectResponse
    {
        return redirect()->to(route('admin.gpo.show', trim((string) GpoRules::normalizeGuid($guid), '{}')).'?tab=filtering')->with('status', $message);
    }
}
