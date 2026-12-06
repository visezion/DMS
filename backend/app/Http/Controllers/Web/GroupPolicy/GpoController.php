<?php

namespace App\Http\Controllers\Web\GroupPolicy;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\GroupPolicy\GpoChange;
use App\Models\GroupPolicy\GpoDeviceReportGpo;
use App\Models\GroupPolicy\GpoSettingsCache;
use App\Services\GroupPolicy\GpoConflictDetector;
use App\Services\GroupPolicy\GpoDirectoryReader;
use App\Services\GroupPolicy\GpoEntryValidator;
use App\Services\GroupPolicy\GpoRegistryEntry;
use App\Services\GroupPolicy\GpoRules;
use App\Services\GroupPolicy\GpoService;
use App\Services\GroupPolicy\GpoSettingsCatalog;
use App\Services\GroupPolicy\GroupPolicyAvailability;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use Throwable;

/** Group Policy objects: the list, one GPO (settings, links, status, history, PCs) and the changes to a GPO itself. */
class GpoController extends Controller
{
    use HandlesGpoErrors;

    public function __construct(
        private readonly GroupPolicyAvailability $availability,
        private readonly GpoDirectoryReader $reader,
        private readonly GpoService $service,
    ) {
    }

    public function index(Request $request): View
    {
        [$gpos, $readError] = $this->read(fn () => $this->reader->gpos());
        [$containers] = $this->read(fn () => $this->reader->containers());
        $linkCounts = [];
        foreach ((array) $containers as $container) {
            foreach ($container->links as $link) {
                $linkCounts[$link->guid] = ($linkCounts[$link->guid] ?? 0) + 1;
            }
        }
        $applied = GpoDeviceReportGpo::query()->where('state', 'applied')->selectRaw('gpo_guid, count(distinct device_id) as n')->groupBy('gpo_guid')->pluck('n', 'gpo_guid');

        return view('admin.group-policy.index', [
            'gpos' => (array) $gpos,
            'readError' => $readError,
            'linkCounts' => $linkCounts,
            'applied' => $applied,
            'conflicts' => app(GpoConflictDetector::class)->countsByGpo(),
            'cached' => GpoSettingsCache::query()->pluck('version_number', 'gpo_guid'),
        ] + $this->common($request));
    }

    public function show(Request $request, string $guid): View
    {
        $guid = GpoRules::normalizeGuid($guid);
        [$gpo, $readError] = $this->read(fn () => $this->reader->gpo((string) $guid));
        abort_if($gpo === null && $readError === null, 404);
        [$links] = $this->read(fn () => $this->reader->linksOf((string) $guid));
        [$containers] = $this->read(fn () => $this->reader->containers());
        $cache = GpoSettingsCache::query()->where('gpo_guid', $guid)->first();
        $entries = array_map(fn ($row) => GpoRegistryEntry::fromArray((array) $row), (array) ($cache?->entries ?? []));
        $catalog = GpoSettingsCatalog::withCustom();
        $catalogValues = [];
        $other = [];
        foreach ($entries as $entry) {
            if (($def = GpoSettingsCatalog::match($entry->class, $entry->keyname, $entry->valuename, $catalog)) !== null && ! $entry->readOnly()) {
                $catalogValues[$def['key']] = (string) $entry->data;
            } else {
                $other[] = $entry;
            }
        }
        $tab = in_array($request->query('tab'), ['settings', 'links', 'status', 'filtering', 'history', 'pcs'], true) ? $request->query('tab') : 'settings';
        $filtering = null;
        $filteringError = null;
        if ($tab === 'filtering' && $gpo !== null && $this->availability->management()->available) {
            // Read live from the domain controller (samba-tool dsacl get), only on this tab.
            try {
                $filters = app(\App\Services\GroupPolicy\GpoFilters::class);
                $filtering = [
                    'security' => $filters->securityFilter((string) $guid),
                    'groups' => array_values(array_filter($this->reader->securityGroups(), fn ($g) => ! $g['builtin'])),
                    'wmi' => $this->reader->wmiFilters(),
                    'wmi_current' => $filters->wmiFilterOf((string) $guid),
                ];
            } catch (Throwable $e) {
                $filteringError = 'Could not read the filtering of this GPO from the domain controller: '.$e->getMessage();
            }
        }
        $reports = GpoDeviceReportGpo::query()->where('gpo_guid', $guid)->orderBy('state')->get();
        $deviceNames = Device::query()->whereIn('id', $reports->pluck('device_id')->unique()->all())->pluck('hostname', 'id');

        return view('admin.group-policy.show', [
            'guid' => $guid,
            'gpo' => $gpo,
            'readError' => $readError,
            'tab' => $tab,
            'filtering' => $filtering,
            'filteringError' => $filteringError,
            'links' => (array) $links,
            'containers' => (array) $containers,
            'cache' => $cache,
            'stale' => $cache !== null && $gpo !== null && $cache->version_number !== $gpo->versionNumber,
            'catalog' => $catalog,
            'categories' => GpoSettingsCatalog::CATEGORIES,
            'catalogValues' => $catalogValues,
            'other' => $other,
            'conflicts' => app(GpoConflictDetector::class)->forGpo((string) $guid),
            'history' => GpoChange::query()->where('gpo_guid', $guid)->latest()->limit(50)->get(),
            'reports' => $reports,
            'deviceNames' => $deviceNames,
        ] + $this->common($request));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:200']]);

        return $this->attempt(function () use ($data, $request) {
            $change = $this->service->create($data['name'], $request->user()?->id);

            return redirect()->route('admin.gpo.show', trim((string) $change->gpo_guid, '{}'))->with('status', 'GPO "'.$data['name'].'" created. Add settings, then link it to an OU.');
        });
    }

    /** Copy: a new, unlinked GPO with the registry settings of this one. */
    public function copy(Request $request, string $guid): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:200']]);

        return $this->attempt(function () use ($guid, $data, $request) {
            $r = $this->service->copy($guid, $data['name'], $request->user()?->id);
            $note = $r['skipped'] > 0 ? ' '.$r['skipped'].' setting(s) DMS cannot write (security settings, scripts and similar) were not copied.' : '';

            return redirect()->route('admin.gpo.show', trim((string) $r['create']->gpo_guid, '{}'))->with('status', 'Copy created with '.$r['copied'].' setting(s). It is not linked yet.'.$note);
        });
    }

    public function destroy(Request $request, string $guid): RedirectResponse
    {
        $data = $request->validate(['confirm_name' => ['required', 'string', 'max:255']]);

        return $this->attempt(function () use ($guid, $data, $request) {
            $this->service->delete($guid, $data['confirm_name'], $request->user()?->id);

            return redirect()->route('admin.gpo.index')->with('status', 'GPO deleted. A backup copy was kept on the DMS server when possible.');
        });
    }

    public function rename(Request $request, string $guid): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:200']]);

        return $this->attempt(function () use ($guid, $data, $request) {
            $this->service->rename($guid, $data['name'], $request->user()?->id);

            return $this->back($guid, 'status', 'Renamed.');
        });
    }

    public function status(Request $request, string $guid): RedirectResponse
    {
        $data = $request->validate(['computer' => ['required', 'in:0,1'], 'user' => ['required', 'in:0,1']]);

        return $this->attempt(function () use ($guid, $data, $request) {
            $this->service->setStatus($guid, $data['computer'] === '1', $data['user'] === '1', $request->user()?->id);

            return $this->back($guid, 'status', 'Status saved.');
        });
    }

    public function readSettings(Request $request, string $guid): RedirectResponse
    {
        return $this->attempt(function () use ($guid) {
            $this->service->readSettings($guid);

            return $this->back($guid, 'settings', 'Settings read from the domain controller.');
        });
    }

    /**
     * Saves the editor: catalog settings (empty = not configured) plus the advanced registry rows. The whole wanted list is
     * sent; GpoService works out what to remove and what to load.
     */
    public function settings(Request $request, string $guid): RedirectResponse
    {
        $data = $request->validate([
            'base_version' => ['required', 'integer', 'min:0'],
            'catalog' => ['array'],
            'catalog.*' => ['nullable', 'string', 'max:2048'],
            'advanced' => ['array', 'max:'.(int) config('gpo.max_entries', 500)],
            'advanced.*.class' => ['nullable', 'in:MACHINE,USER'],
            'advanced.*.keyname' => ['nullable', 'string', 'max:600'],
            'advanced.*.valuename' => ['nullable', 'string', 'max:255'],
            'advanced.*.type' => ['nullable', 'in:REG_SZ,REG_EXPAND_SZ,REG_DWORD,REG_QWORD'],
            'advanced.*.data' => ['nullable', 'string', 'max:2048'],
            'advanced.*.remove' => ['nullable', 'in:1'],
        ]);

        return $this->attempt(function () use ($data, $guid, $request) {
            $desired = [];
            $catalog = GpoSettingsCatalog::withCustom();
            try {
                foreach ((array) ($data['catalog'] ?? []) as $key => $value) {
                    if ($value !== null && trim((string) $value) !== '') {
                        $desired[] = GpoSettingsCatalog::entryFor((string) $key, $value, $catalog);
                    }
                }
                foreach ((array) ($data['advanced'] ?? []) as $row) {
                    if (! empty($row['remove']) || trim((string) ($row['keyname'] ?? '')) === '') {
                        continue;
                    }
                    $desired[] = GpoEntryValidator::validate($row);
                }
            } catch (InvalidArgumentException $e) {
                return back()->withInput()->withErrors(['gpo' => $e->getMessage()]);
            }
            $keys = array_map(fn (GpoRegistryEntry $e) => $e->key(), $desired);
            if (count($keys) !== count(array_unique($keys))) {
                return back()->withInput()->withErrors(['gpo' => 'The same registry value is set twice. Keep it once.']);
            }
            $change = $this->service->applySettings($guid, $desired, (int) $data['base_version'], $request->user()?->id);
            $after = (array) $change->after;

            return $this->back($guid, 'settings', 'Settings saved: '.($after['loaded'] ?? 0).' set, '.($after['removed'] ?? 0).' removed. PCs apply them at their next Group Policy refresh (up to 90 minutes, or Refresh now).');
        });
    }

    public function checkCapability(): RedirectResponse
    {
        $this->availability->forgetChecks();
        $capability = $this->availability->management();

        return back()->with($capability->available ? 'status' : 'warning', $capability->message);
    }

    private function back(string $guid, string $tab, string $message): RedirectResponse
    {
        return redirect()->to(route('admin.gpo.show', trim((string) GpoRules::normalizeGuid($guid), '{}')).'?tab='.$tab)->with('status', $message);
    }

    /** @return array{0:mixed,1:?string} */
    private function read(callable $fn): array
    {
        try {
            return [$fn(), null];
        } catch (Throwable $e) {
            return [null, 'Could not read Group Policy from the domain controller: '.$e->getMessage()];
        }
    }
}
