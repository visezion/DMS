<x-assets.page title="Import assets" description="Import assets from a CSV file" help="Upload a CSV file. You see a preview first and nothing is saved until you confirm. Rows are matched by asset tag, else by serial number; a matching row updates that asset, any other row creates one.">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <form method="post" action="{{ route('admin.assets.register.import.preview') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3" data-import-form>
            @csrf
            <label class="text-xs text-slate-600">CSV file (up to 2 MB, {{ \App\Services\Assets\AssetCsv::MAX_ROWS }} rows)<input class="pr-field" type="file" name="file" accept=".csv,text/csv,text/plain" required></label>
            <button class="pr-btn" type="submit">Preview</button>
            <a class="pr-btn pr-btn-secondary" href="{{ route('admin.assets.register.export') }}">Download current register as a template</a>
        </form>
        <p class="mt-3 text-xs text-slate-500">Columns: {{ implode(', ', $columns) }}. The first row names the columns. Status values: in_stock, deployed, in_repair, retired, disposed. Dates like 2025-09-30. Warranty information is supplied by you here; DMS does not scrape manufacturer websites.</p>
    </section>
    @if ($preview)
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-import-preview>
            <h3 class="text-lg font-semibold text-slate-900">Preview</h3>
            @foreach ($preview['errors'] as $err)<p class="mt-1 text-sm text-rose-700">{{ $err }}</p>@endforeach
            @if ($preview['rows'] === [])
                <p class="mt-2 text-sm text-slate-600">No importable rows.</p>
            @else
                <p class="mt-2 text-sm text-slate-600">{{ collect($preview['rows'])->where('__action', 'create')->count() }} to create, {{ collect($preview['rows'])->where('__action', 'update')->count() }} to update.</p>
                <div class="mt-2 overflow-x-auto"><table class="pr-table w-full text-sm"><thead><tr><th>Line</th><th>Action</th><th>Tag</th><th>Name</th><th>Serial</th><th>Status</th></tr></thead><tbody>
                    @foreach (array_slice($preview['rows'], 0, 100) as $r)<tr><td>{{ $r['__line'] }}</td><td>{{ $r['__action'] }}</td><td>{{ $r['asset_tag'] ?? '' }}</td><td>{{ $r['name'] ?? '' }}</td><td>{{ $r['serial_number'] ?? '' }}</td><td>{{ $r['status'] ?? '' }}</td></tr>@endforeach
                </tbody></table></div>
                <form method="post" action="{{ route('admin.assets.register.import.apply') }}" class="mt-3">@csrf<input type="hidden" name="token" value="{{ $token }}"><button class="pr-btn" type="submit">Import {{ count($preview['rows']) }} row(s)</button></form>
            @endif
        </section>
    @endif
</x-assets.page>
