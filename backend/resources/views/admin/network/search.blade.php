<x-network.page title="Find an address" description="Find by IP, MAC, name or vendor" help="Search by IP address, MAC address, name or vendor. It looks through the addresses DMS has seen on the network and through the names of enrolled computers.">
    @include('partials.modern-desk.network-search')
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-net-classic>
        <form method="get" action="{{ route('admin.network.search') }}" class="flex gap-2">
            <input name="q" value="{{ $term }}" placeholder="192.168.10.7, aa:bb:cc, printer, HP" class="ds-input max-w-md">
            <x-ui.button type="submit" variant="primary" size="sm">Search</x-ui.button>
        </form>
        <p class="mt-2 text-xs text-slate-500">Searches the addresses seen on the network (IP, MAC, name, vendor) and the names of enrolled computers. An address appears here after a computer or a sweep has reported it.</p>
        @if ($term !== '')
            @if ($results->isEmpty() && $devices->isEmpty())
                <p class="mt-3 text-sm text-slate-600" data-search-empty><span>Nothing found.</span> <span>Searched for:</span> <span translate="no">{{ $term }}</span></p>
            @endif
            @if ($results->isNotEmpty())
                <table class="mt-3 w-full text-left text-sm" data-search-results>
                    <thead class="text-xs uppercase tracking-wide text-slate-500"><tr><th class="py-1 pr-3">Address</th><th class="pr-3">MAC</th><th class="pr-3">Vendor</th><th class="pr-3">Name</th><th class="pr-3">Status</th><th>Last seen</th></tr></thead>
                    <tbody>@foreach ($results as $a)<tr class="border-t border-slate-100"><td class="py-1 pr-3 font-mono" translate="no">{{ $a->ip }}</td><td class="pr-3 font-mono" translate="no">{{ $a->mac }}</td><td class="pr-3" translate="no">{{ $a->vendor }}</td><td class="pr-3" translate="no">{{ $a->hostname }}</td><td class="pr-3"><span>{{ $a->device_id ? 'enrolled device' : $a->status }}</span></td><td><span>{{ $a->last_seen_at?->diffForHumans() }}</span></td></tr>@endforeach</tbody>
                </table>
            @endif
            @if ($devices->isNotEmpty())
                <h3 class="mt-4 text-sm font-semibold text-slate-900">Enrolled computers with this name</h3>
                <ul class="mt-1 text-sm" data-search-devices>
                    @foreach ($devices as $d)
                        <li class="border-t border-slate-100 py-1"><a class="underline" href="{{ route('admin.devices.show', ['deviceId' => $d->id]) }}" translate="no">{{ $d->hostname }}</a> <span class="text-xs text-slate-500">No address seen on the network yet.</span></li>
                    @endforeach
                </ul>
            @endif
        @endif
    </section>
</x-network.page>
