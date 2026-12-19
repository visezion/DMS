<x-assets.page title="Asset register" description="Every device and piece of equipment" help="Every device and piece of equipment with its tag, owner, location, purchase and warranty data. Managed computers appear here by themselves from the agent inventory.">
    {{-- Modern view only: the tag shelf (partials/modern-desk/assets-register); it hides the two classic blocks marked data-areg-classic. --}}
    @include('partials.modern-desk.assets-kit')
    @include('partials.modern-desk.assets-register')
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-areg-classic>
        <form method="get" class="flex flex-wrap items-end gap-2" data-asset-filter>
            <label class="text-xs text-slate-600">Search<input class="pr-field" name="q" value="{{ $q }}" placeholder="Tag, name, serial" maxlength="100"><span class="pr-hint block">Also searches model, person and room.</span></label>
            <label class="text-xs text-slate-600">Status
                <select name="status" class="pr-field"><option value="">Any</option>@foreach (\App\Models\Assets\Asset::STATUSES as $k => $l)<option value="{{ $k }}" @selected($status === $k)>{{ $l }}</option>@endforeach</select>
            </label>
            <label class="text-xs text-slate-600">Kind
                <select name="kind" class="pr-field"><option value="">Any</option>@foreach (\App\Models\Assets\Asset::KINDS as $k => $l)<option value="{{ $k }}" @selected($kind === $k)>{{ $l }}</option>@endforeach</select>
            </label>
            <button class="pr-btn pr-btn-secondary" type="submit">Filter</button>
        </form>
        <div class="mt-3 flex flex-wrap gap-2">
            @if ($can['manage'])
                <a class="pr-btn" href="{{ route('admin.assets.register.create') }}">Add asset</a>
                <a class="pr-btn pr-btn-secondary" href="{{ route('admin.assets.register.import') }}">Import CSV</a>
                <form method="post" action="{{ route('admin.assets.register.sync') }}">@csrf<button class="pr-btn pr-btn-secondary" type="submit" title="Creates an asset for every enrolled device that has none yet">Sync from inventory</button></form>
            @endif
            <a class="pr-btn pr-btn-secondary" href="{{ route('admin.assets.register.export') }}">Export CSV</a>
            <a class="pr-btn pr-btn-secondary" href="{{ route('admin.assets.register.labels', array_filter(['status' => $status])) }}" target="_blank" rel="noopener">Print labels</a>
        </div>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-areg-classic>
        @if ($assets->isEmpty() && ($q !== '' || $status !== '' || $kind !== ''))
            <x-protection.empty title="No asset matches this filter">Clear the search or choose another status or kind.</x-protection.empty>
        @elseif ($assets->isEmpty())
            <x-protection.empty title="No assets yet">Enrolled devices appear after their first inventory report, or use Sync from inventory. Monitors, printers and other equipment can be added by hand or imported from CSV.</x-protection.empty>
        @else
            <div class="overflow-x-auto">
                <table class="pr-table w-full text-sm" data-asset-table>
                    <thead><tr><th>Tag</th><th>Name</th><th>Kind</th><th>Model</th><th>Serial</th><th>Status</th><th>Assigned to</th><th>Location</th><th>Warranty ends</th></tr></thead>
                    <tbody>
                    @foreach ($assets as $a)
                        <tr data-asset-row>
                            <td><a class="font-medium text-skyline underline" href="{{ route('admin.assets.register.show', ['assetId' => $a->id]) }}">{{ $a->asset_tag }}</a></td>
                            <td><span translate="no">{{ $a->name }}</span> @if ($a->device_id)<x-protection.badge tone="sky">managed</x-protection.badge>@endif</td>
                            <td>{{ \App\Models\Assets\Asset::KINDS[$a->kind] ?? $a->kind }}</td>
                            <td>{{ trim($a->manufacturer.' '.$a->model) }}</td>
                            <td>{{ $a->serial_number }}</td>
                            <td><x-protection.badge :tone="match ($a->status) { 'deployed' => 'emerald', 'in_repair' => 'amber', 'retired', 'disposed' => 'slate', default => 'sky' }">{{ \App\Models\Assets\Asset::STATUSES[$a->status] ?? $a->status }}</x-protection.badge></td>
                            <td>{{ $a->assigned_label }}</td>
                            <td translate="no">{{ $a->locationLabel() }}</td>
                            <td>{{ $a->warranty_end?->toDateString() }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-3">{{ $assets->links() }}</div>
        @endif
    </section>
</x-assets.page>
