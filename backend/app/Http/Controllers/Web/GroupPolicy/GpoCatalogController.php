<?php

namespace App\Http\Controllers\Web\GroupPolicy;

use App\Http\Controllers\Controller;
use App\Models\GroupPolicy\GpoCatalogEntry;
use App\Services\AuditLogger;
use App\Services\GroupPolicy\GpoEntryValidator;
use App\Services\GroupPolicy\GpoSettingsCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/** The list of settings the GPO editor offers: the built-in ones, and the organisation's own (add, edit, delete). */
class GpoCatalogController extends Controller
{
    use HandlesGpoErrors;

    public function index(Request $request): View
    {
        return view('admin.group-policy.catalog', [
            'builtIn' => GpoSettingsCatalog::all(),
            'categories' => GpoSettingsCatalog::CATEGORIES,
            'custom' => GpoCatalogEntry::query()->where(fn ($q) => $q->whereNull('source')->orWhere('source', 'not like', 'admx:%'))->orderBy('label')->get(),
            'templates' => \App\Services\GroupPolicy\AdmxImporter::templates(),
            'editing' => $request->query('edit') ? GpoCatalogEntry::query()->find($request->query('edit')) : null,
        ] + $this->common($request));
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        [$data, $error] = $this->validated($request, null);
        if ($error !== null) {
            return back()->withInput()->withErrors(['gpo' => $error]);
        }
        $entry = GpoCatalogEntry::query()->create($data + ['created_by' => $request->user()?->id, 'updated_by' => $request->user()?->id]);
        $audit->log('gpo.catalog.created', 'gpo_catalog_entry', $entry->id, null, $entry->only(['label', 'class', 'keyname', 'valuename', 'type']), $request->user()?->id);

        return redirect()->route('admin.gpo.catalog')->with('status', '"'.$entry->label.'" added. It now appears in every GPO under "Your own settings".');
    }

    public function update(Request $request, string $id, AuditLogger $audit): RedirectResponse
    {
        $entry = GpoCatalogEntry::query()->findOrFail($id);
        [$data, $error] = $this->validated($request, $entry);
        if ($error !== null) {
            return back()->withInput()->withErrors(['gpo' => $error]);
        }
        $before = $entry->only(['label', 'class', 'keyname', 'valuename', 'type', 'options']);
        $entry->update($data + ['updated_by' => $request->user()?->id]);
        $audit->log('gpo.catalog.updated', 'gpo_catalog_entry', $entry->id, $before, $entry->only(['label', 'class', 'keyname', 'valuename', 'type', 'options']), $request->user()?->id);

        return redirect()->route('admin.gpo.catalog')->with('status', '"'.$entry->label.'" saved. GPOs that already set it keep their value.');
    }

    public function destroy(Request $request, string $id, AuditLogger $audit): RedirectResponse
    {
        $entry = GpoCatalogEntry::query()->findOrFail($id);
        $audit->log('gpo.catalog.deleted', 'gpo_catalog_entry', $entry->id, $entry->only(['label', 'class', 'keyname', 'valuename', 'type']), null, $request->user()?->id);
        $entry->delete();

        return redirect()->route('admin.gpo.catalog')->with('status', 'Removed from the list. GPOs that set it keep the value; it shows under "Other registry settings" there.');
    }

    /** @return array{0:array<string,mixed>,1:?string} */
    private function validated(Request $request, ?GpoCatalogEntry $existing): array
    {
        $in = $request->validate([
            'label' => ['required', 'string', 'max:160'],
            'help' => ['nullable', 'string', 'max:500'],
            'class' => ['required', 'in:MACHINE,USER'],
            'keyname' => ['required', 'string', 'max:600'],
            'valuename' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:REG_SZ,REG_EXPAND_SZ,REG_DWORD,REG_QWORD'],
            'options' => ['nullable', 'string', 'max:4000'],
            'range_min' => ['nullable', 'integer', 'min:0'],
            'range_max' => ['nullable', 'integer', 'min:0'],
        ]);
        $numeric = in_array($in['type'], ['REG_DWORD', 'REG_QWORD'], true);
        $options = [];
        foreach (preg_split('/\R/', trim((string) ($in['options'] ?? ''))) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$value, $label] = array_map('trim', array_pad(explode('=', $line, 2), 2, ''));
            if ($value === '' || isset($options[$value])) {
                return [[], 'Each allowed value needs its own line as "value = label", without repeating a value.'];
            }
            $options[$value] = $label !== '' ? $label : $value;
        }
        if (count($options) > 50) {
            return [[], 'Up to 50 allowed values.'];
        }
        $range = $numeric && isset($in['range_min'], $in['range_max']) ? [(int) $in['range_min'], (int) $in['range_max']] : null;
        if ($range !== null && $range[0] > $range[1]) {
            return [[], 'The smallest value must not be larger than the largest.'];
        }
        try {
            // Checks the key, the value name and that every allowed value (or the range ends) fits the type.
            $samples = $options !== [] ? array_keys($options) : ($range ?? [$numeric ? 0 : 'x']);
            foreach ($samples as $sample) {
                $entry = GpoEntryValidator::validate(['class' => $in['class'], 'keyname' => $in['keyname'], 'valuename' => $in['valuename'], 'type' => $in['type'], 'data' => (string) $sample]);
            }
        } catch (InvalidArgumentException $e) {
            return [[], $e->getMessage()];
        }
        $match = GpoSettingsCatalog::match($entry->class, $entry->keyname, $entry->valuename, GpoSettingsCatalog::withCustom());
        if ($match !== null && $match['key'] !== ($existing ? 'custom_'.$existing->id : null)) {
            return [[], 'This registry value is already in the list as "'.$match['label'].'".'];
        }

        return [[
            'label' => trim($in['label']), 'help' => trim((string) ($in['help'] ?? '')) ?: null, 'class' => $entry->class,
            'keyname' => $entry->keyname, 'valuename' => $entry->valuename, 'type' => $entry->type,
            'options' => $options !== [] ? array_map('strval', $options) : null,
            'range_min' => $range[0] ?? null, 'range_max' => $range[1] ?? null,
        ], null];
    }
}
