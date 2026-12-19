<x-assets.page title="Import assets" description="Import assets from a CSV file" help="Upload a CSV file. You see a preview first and nothing is saved until you confirm. Rows are matched by asset tag, else by serial number; a matching row updates that asset, any other row creates one.">
    {{-- Modern view only: the intake slot (partials/modern-desk/assets-import); it hides the classic upload block marked data-aimp-classic. --}}
    @include('partials.modern-desk.assets-kit')
    @include('partials.modern-desk.assets-import')
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-aimp-classic>
        <form method="post" action="{{ route('admin.assets.register.import.preview') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3" data-import-form>
            @csrf
            <label class="text-xs text-slate-600">CSV file (up to 2 MB, {{ \App\Services\Assets\AssetCsv::MAX_ROWS }} rows)<input class="pr-field" type="file" name="file" accept=".csv,text/csv,text/plain" required></label>
            <button class="pr-btn" type="submit">Preview</button>
            <a class="pr-btn pr-btn-secondary" href="{{ route('admin.assets.register.export') }}">Download current register as a template</a>
        </form>
        <p class="mt-3 text-xs text-slate-500">Columns: {{ implode(', ', $columns) }}. The first row names the columns. Status values: in_stock, deployed, in_repair, retired, disposed. Dates like 2025-09-30. Warranty information is supplied by you here; DMS does not scrape manufacturer websites.</p>
        <p class="mt-1 text-xs text-slate-500">Kind values: computer, server, monitor, printer, projector, network, phone, peripheral, other.</p>
    </section>
    @if ($preview)
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-import-preview>
            <h3 class="text-lg font-semibold text-slate-900">Preview</h3>
            @foreach ($preview['errors'] as $err)
                {{-- "Line 4: unknown status 'weird'." is shown in parts so the sentence is translated and the value stays as written. --}}
                @if (preg_match("/^Line (\d+): unknown (status|condition|kind) '(.*)'\.$/s", $err, $e))<p class="mt-1 text-sm text-rose-700"><span>Line {{ $e[1] }}:</span> <span>unknown {{ $e[2] }}</span> <code>{{ $e[3] }}</code></p>
                @elseif (preg_match('/^Line (\d+): (.+)$/s', $err, $e))<p class="mt-1 text-sm text-rose-700"><span>Line {{ $e[1] }}:</span> <span>{{ $e[2] }}</span></p>
                @else<p class="mt-1 text-sm text-rose-700"><span>{{ $err }}</span></p>@endif
            @endforeach
            @if ($preview['rows'] === [])
                <p class="mt-2 text-sm text-slate-600">No importable rows.</p>
            @else
                <p class="mt-2 text-sm text-slate-600">{{ collect($preview['rows'])->where('__action', 'create')->count() }} to create, {{ collect($preview['rows'])->where('__action', 'update')->count() }} to update.</p>
                <div class="mt-2 overflow-x-auto"><table class="pr-table w-full text-sm"><thead><tr><th>Line</th><th>Action</th><th>Tag</th><th>Name</th><th>Serial</th><th>Status</th><th>Changes</th></tr></thead><tbody>
                    @foreach (array_slice($preview['rows'], 0, 100) as $r)<tr><td>{{ $r['__line'] }}</td><td><span>{{ $r['__action'] }}</span></td><td translate="no">{{ $r['asset_tag'] ?? '' }}</td><td translate="no">{{ $r['name'] ?? '' }}</td><td translate="no">{{ $r['serial_number'] ?? '' }}</td><td translate="no">{{ $r['status'] ?? '' }}</td>
                        <td class="text-xs" data-import-changes>@if (($r['__action'] ?? '') !== 'update')<span>-</span>@elseif (($r['__changes'] ?? []) === [])<span>No changes</span>@else @foreach ($r['__changes'] as $field => [$was, $now])<div><code translate="no">{{ $field }}</code>: @if ($was === null)<span>(empty)</span>@else<span translate="no">{{ $was }}</span>@endif <span translate="no">&rarr;</span> <span translate="no">{{ $now }}</span></div>@endforeach @endif</td></tr>@endforeach
                </tbody></table></div>
                <form method="post" action="{{ route('admin.assets.register.import.apply') }}" class="mt-3">@csrf<input type="hidden" name="token" value="{{ $token }}"><button class="pr-btn" type="submit">Import {{ count($preview['rows']) }} row(s)</button></form>
            @endif
        </section>
    @endif
</x-assets.page>
