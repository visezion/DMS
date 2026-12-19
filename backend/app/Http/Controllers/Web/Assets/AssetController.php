<?php

namespace App\Http\Controllers\Web\Assets;

use App\Http\Controllers\Controller;
use App\Models\Assets\Asset;
use App\Models\Helpdesk\Ticket;
use App\Models\Identity\DirectoryUser;
use App\Services\Assets\AssetCsv;
use App\Services\Assets\AssetInventorySync;
use App\Services\Assets\AssetRegistry;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The asset register: list, create, edit, assign, service history, retire, labels, CSV import/export. */
class AssetController extends Controller
{
    public function __construct(private readonly AssetRegistry $registry)
    {
    }

    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');
        $kind = (string) $request->query('kind', '');
        $assets = Asset::query()
            ->when($q !== '', function ($b) use ($q) {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';
                $b->where(fn ($w) => $w->where('asset_tag', 'like', $like)->orWhere('name', 'like', $like)->orWhere('serial_number', 'like', $like)
                    ->orWhere('model', 'like', $like)->orWhere('manufacturer', 'like', $like)->orWhere('assigned_label', 'like', $like)->orWhere('room', 'like', $like));
            })
            ->when(isset(Asset::STATUSES[$status]), fn ($b) => $b->where('status', $status))
            ->when(isset(Asset::KINDS[$kind]), fn ($b) => $b->where('kind', $kind))
            ->orderBy('asset_tag')->paginate(30)->withQueryString();

        return view('admin.assets.register.index', ['assets' => $assets, 'q' => $q, 'status' => $status, 'kind' => $kind, 'can' => $this->can($request)]);
    }

    public function create(Request $request): View
    {
        return view('admin.assets.register.form', ['asset' => null, 'people' => $this->people(), 'suggestedTag' => $this->registry->nextTag(), 'can' => $this->can($request)]);
    }

    public function edit(Request $request, string $assetId): View
    {
        return view('admin.assets.register.form', ['asset' => Asset::query()->findOrFail($assetId), 'people' => $this->people(), 'suggestedTag' => null, 'can' => $this->can($request)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $person = $this->resolvePerson((string) $request->input('assigned_to', ''));
        $asset = $this->registry->create($data + $person, $request->user());

        return redirect()->route('admin.assets.register.show', ['assetId' => $asset->id])->with('status', 'Asset added: '.$asset->asset_tag);
    }

    public function show(Request $request, string $assetId): View
    {
        $asset = Asset::query()->findOrFail($assetId);

        return view('admin.assets.register.show', [
            'asset' => $asset->load('device'),
            'events' => $asset->events()->limit(200)->get(),
            'tickets' => Ticket::query()->where('asset_id', $asset->id)->orderByDesc('created_at')->limit(20)->get(),
            'people' => $this->people(),
            'can' => $this->can($request),
        ]);
    }

    public function update(Request $request, string $assetId): RedirectResponse
    {
        $asset = Asset::query()->findOrFail($assetId);
        $diff = $this->registry->update($asset, $this->validated($request, $asset), $request->user());
        $changed = count($diff);
        if ($request->has('assigned_to')) {
            $p = $this->resolvePerson((string) $request->input('assigned_to', ''));
            $before = [$asset->refresh()->assigned_directory_user_id, $asset->assigned_label];
            $this->registry->assign($asset, $p['assigned_directory_user_id'], $p['assigned_label'], $request->user());
            // The person counts as a changed field too (the message said 1 when room and person changed).
            $changed += $before !== [$asset->refresh()->assigned_directory_user_id, $asset->assigned_label] ? 1 : 0;
        }

        return back()->with('status', $changed === 0 ? 'Nothing changed.' : 'Saved. '.$changed.' field(s) changed and recorded in the history.');
    }

    public function service(Request $request, string $assetId): RedirectResponse
    {
        $asset = Asset::query()->findOrFail($assetId);
        $v = $request->validate([
            'type' => ['required', 'in:repair,maintenance,note'],
            'summary' => ['required', 'string', 'max:500'],
            'outcome' => ['nullable', 'in:started,completed,none'],
        ], [], app()->getLocale() === 'tr' ? ['summary' => 'özet', 'type' => 'tür', 'outcome' => 'sonuç'] : []);
        if ($v['type'] === 'note') {
            $this->registry->log($asset, 'note', $v['summary'], [], $request->user());
        } else {
            $this->registry->logService($asset, $v['type'], $v['summary'], ($v['outcome'] ?? 'none') === 'none' ? null : ($v['outcome'] ?? null), $request->user());
        }

        return back()->with('status', 'Recorded in the history.');
    }

    public function retire(Request $request, string $assetId): RedirectResponse
    {
        $asset = Asset::query()->findOrFail($assetId);
        $v = $request->validate(['final' => ['required', 'in:retired,disposed'], 'method' => ['nullable', 'string', 'max:120'], 'note' => ['nullable', 'string', 'max:300']]);
        $this->registry->retire($asset, $v['final'], $v['method'] ?? null, $v['note'] ?? null, $request->user());

        return back()->with('status', $v['final'] === 'disposed' ? 'The asset is now disposed.' : 'The asset is now retired.');
    }

    public function label(string $assetId): View
    {
        return view('admin.assets.register.labels', ['assets' => Asset::query()->whereKey($assetId)->get()->all() ?: abort(404), 'sizes' => [], 'size' => 'standard', 'sizeWidth' => self::LABEL_SIZES['standard']]);
    }

    /** Label widths (mm) a user can pick; anything else falls back to the standard one. */
    public const LABEL_SIZES = ['small' => 50, 'standard' => 62, 'large' => 90];

    public function labels(Request $request): View
    {
        $requested = array_values(array_filter((array) $request->query('ids', []), fn ($i) => is_string($i) && Str::isUuid($i)));
        $selected = $request->query('ids') !== null && $request->query('ids') !== [];
        $status = isset(Asset::STATUSES[(string) $request->query('status', '')]) ? (string) $request->query('status') : '';
        $query = Asset::query();
        $skipped = 0;
        if ($selected) {
            // Explicitly chosen assets only: ids that match nothing show an empty page, never every asset.
            $query->whereIn('id', $requested ?: ['00000000-0000-0000-0000-000000000000']);
        } elseif ($status !== '') {
            $query->where('status', $status);
        } else {
            // Retired and disposed equipment is not labelled unless the list is filtered to it or chosen by id.
            $skipped = Asset::query()->whereIn('status', ['retired', 'disposed'])->count();
            $query->whereNotIn('status', ['retired', 'disposed']);
        }
        $assets = $query->orderBy('asset_tag')->limit(200)->get()->all();
        $size = (string) $request->query('size', 'standard');

        return view('admin.assets.register.labels', [
            'assets' => $assets, 'skipped' => $skipped, 'sizes' => array_keys(self::LABEL_SIZES), 'size' => isset(self::LABEL_SIZES[$size]) ? $size : 'standard',
            'sizeWidth' => self::LABEL_SIZES[$size] ?? self::LABEL_SIZES['standard'],
        ]);
    }

    public function export(): StreamedResponse
    {
        $stream = app(AssetCsv::class)->export();

        return response()->streamDownload(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 'assets-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function importForm(Request $request): View
    {
        return view('admin.assets.register.import', ['preview' => null, 'columns' => AssetCsv::COLUMNS, 'can' => $this->can($request)]);
    }

    public function importPreview(Request $request, AssetCsv $csv): View
    {
        $request->validate(['file' => ['required', 'file', 'max:2048', 'mimetypes:text/plain,text/csv,application/csv,application/vnd.ms-excel']]);
        $parsed = $csv->parse((string) file_get_contents($request->file('file')->getRealPath()));
        $token = null;
        if ($parsed['rows'] !== []) {
            $token = Str::random(40);
            Cache::put('assets-import:'.$token, ['user' => $request->user()->id, 'rows' => $parsed['rows']], now()->addMinutes(30));
        }

        return view('admin.assets.register.import', ['preview' => $parsed, 'token' => $token, 'columns' => AssetCsv::COLUMNS, 'can' => $this->can($request)]);
    }

    public function importApply(Request $request, AssetCsv $csv): RedirectResponse
    {
        $token = (string) $request->input('token', '');
        $stash = preg_match('/^[A-Za-z0-9]{40}$/', $token) ? Cache::pull('assets-import:'.$token) : null;
        if (! is_array($stash) || (int) ($stash['user'] ?? 0) !== (int) $request->user()->id) {
            return redirect()->route('admin.assets.register.import')->withErrors(['file' => 'That preview expired. Upload the file again.']);
        }
        $r = $csv->apply($stash['rows'], $request->user());

        return redirect()->route('admin.assets.register')->with('status', "Import done: {$r['created']} created, {$r['updated']} updated.");
    }

    public function syncInventory(AssetInventorySync $sync): RedirectResponse
    {
        $r = $sync->syncAll();

        return back()->with('status', "Inventory sync done: {$r['created']} asset(s) created, {$r['updated']} updated.");
    }

    /** @return array<string,bool> */
    private function can(Request $request): array
    {
        return ['manage' => (bool) $request->user()?->hasPermission('assets.manage')];
    }

    /** @return array<string,mixed> */
    private function validated(Request $request, ?Asset $asset): array
    {
        $unique = \Illuminate\Validation\Rule::unique('assets', 'asset_tag')->ignore($asset?->id);
        $v = $request->validate([
            'asset_tag' => $asset ? ['prohibited'] : ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/', $unique],
            // An empty form created a nameless asset (GUI test): something must tell people what it is.
            'name' => ['required_without_all:model,serial_number', 'nullable', 'string', 'max:190'],
            'kind' => ['nullable', 'in:'.implode(',', array_keys(Asset::KINDS))],
            'manufacturer' => ['nullable', 'string', 'max:190'], 'model' => ['nullable', 'string', 'max:190'], 'serial_number' => ['nullable', 'string', 'max:190'],
            'status' => ['nullable', 'in:'.implode(',', array_keys(Asset::STATUSES))],
            'condition' => ['nullable', 'in:'.implode(',', array_keys(Asset::CONDITIONS))],
            'site' => ['nullable', 'string', 'max:120'], 'building' => ['nullable', 'string', 'max:120'], 'room' => ['nullable', 'string', 'max:120'],
            'supplier' => ['nullable', 'string', 'max:190'], 'purchase_date' => ['nullable', 'date'], 'purchase_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'currency' => ['nullable', 'string', 'max:8'], 'invoice_ref' => ['nullable', 'string', 'max:120'],
            'warranty_end' => ['nullable', 'date', function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                if (filled($value) && filled($request->input('purchase_date')) && strtotime((string) $value) < strtotime((string) $request->input('purchase_date'))) {
                    $fail('The warranty cannot end before the purchase date.');
                }
            }], 'warranty_provider' => ['nullable', 'string', 'max:190'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        return $v;
    }

    /** @return array{assigned_directory_user_id:?string,assigned_label:?string} */
    private function resolvePerson(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return ['assigned_directory_user_id' => null, 'assigned_label' => null];
        }
        $lower = mb_strtolower($text);
        $person = DirectoryUser::query()->where('state', 'active')
            ->where(fn ($q) => $q->whereRaw('lower(username) = ?', [$lower])->orWhereRaw('lower(email) = ?', [$lower])->orWhereRaw('lower(display_name) = ?', [$lower]))
            ->orderBy('username')->first();

        return ['assigned_directory_user_id' => $person?->id, 'assigned_label' => $person ? ($person->display_name ?: $person->username) : mb_substr($text, 0, 190)];
    }

    /** @return array<int,string> */
    private function people(): array
    {
        return DirectoryUser::query()->where('state', 'active')->orderBy('display_name')->limit(500)->get(['display_name', 'username', 'email'])
            ->map(fn ($p) => $p->display_name ?: $p->username)->unique()->values()->all();
    }
}
