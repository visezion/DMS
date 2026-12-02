<x-network.page title="Find an address" description="Find by IP, MAC, name or vendor" help="Search by IP address, MAC address, name or vendor.">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <form method="get" action="{{ route('admin.network.search') }}" class="flex gap-2">
            <input name="q" value="{{ $term }}" placeholder="192.168.10.7, aa:bb:cc, printer, HP" class="w-full max-w-md rounded border-slate-300 text-sm">
            <button class="pr-btn pr-btn-primary pr-btn-sm" type="submit">Search</button>
        </form>
        @if ($term !== '')
            @if ($results->isEmpty())<p class="mt-3 text-sm text-slate-600">Nothing found for "{{ $term }}".</p>
            @else
                <table class="mt-3 w-full text-left text-sm" data-search-results>
                    <thead class="text-xs uppercase tracking-wide text-slate-500"><tr><th class="py-1 pr-3">Address</th><th class="pr-3">MAC</th><th class="pr-3">Vendor</th><th class="pr-3">Name</th><th class="pr-3">Status</th><th>Last seen</th></tr></thead>
                    <tbody>@foreach ($results as $a)<tr class="border-t border-slate-100"><td class="py-1 pr-3 font-mono">{{ $a->ip }}</td><td class="pr-3 font-mono">{{ $a->mac }}</td><td class="pr-3">{{ $a->vendor }}</td><td class="pr-3">{{ $a->hostname }}</td><td class="pr-3">{{ $a->device_id ? 'enrolled device' : $a->status }}</td><td>{{ $a->last_seen_at?->diffForHumans() }}</td></tr>@endforeach</tbody>
                </table>
            @endif
        @endif
    </section>
</x-network.page>
