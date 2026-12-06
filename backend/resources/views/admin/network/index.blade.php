<x-network.page title="Network overview" description="What the agents can see" help="What the computers running the DMS agent can see on the network. Nothing is scanned unless you turn a sweep on for a subnet.">
    <section class="grid gap-3 sm:grid-cols-4">
        <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm"><p class="text-xs uppercase tracking-wide text-slate-500">Subnets</p><p class="mt-1 text-2xl font-semibold" data-count-subnets>{{ $stats->count() }}</p></div>
        <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm"><p class="text-xs uppercase tracking-wide text-slate-500">Addresses seen</p><p class="mt-1 text-2xl font-semibold">{{ $addressCount }}</p></div>
        <a href="{{ route('admin.network.unknown') }}" class="rounded-2xl border border-amber-200 bg-amber-50 p-4 shadow-sm"><p class="text-xs uppercase tracking-wide text-amber-800">Unknown devices</p><p class="mt-1 text-2xl font-semibold text-amber-950" data-count-unknown>{{ $unknownCount }}</p></a>
        <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm"><p class="text-xs uppercase tracking-wide text-slate-500">Switches</p><p class="mt-1 text-2xl font-semibold">{{ $switches->count() }}</p></div>
    </section>
    @if ($conflicts->isNotEmpty())
        <section class="rounded-2xl border border-rose-200 bg-rose-50 p-5 shadow-sm" data-conflicts>
            <h3 class="font-semibold text-rose-900">Two devices are using the same address</h3>
            <ul class="mt-2 space-y-1 text-sm text-rose-950">
                @foreach ($conflicts as $c)<li>{{ $c->ip }}: {{ $c->previous_mac }} and {{ $c->conflict_mac ?? $c->mac }} (seen {{ $c->conflict_at->diffForHumans() }})</li>@endforeach
            </ul>
        </section>
    @endif
    @if ($ouiCount === 0)
        <section class="rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-600 shadow-sm">Vendor names are not shown yet. Import the free IEEE vendor list under <a class="underline" href="{{ route('admin.network.settings') }}">Settings</a>.</section>
    @endif
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h3 class="font-semibold text-slate-900">Subnets</h3>
        @if ($stats->isEmpty())
            <p class="mt-2 text-sm text-slate-600">No subnets yet. They appear after the first discovery, or add one under Subnets.</p>
        @else
            @include('admin.network.partials.subnet-table', ['stats' => $stats])
        @endif
    </section>
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h3 class="font-semibold text-slate-900">Switches</h3>
        @forelse ($switches as $s)
            <p class="mt-2 text-sm"><a class="underline" href="{{ route('admin.network.switches.show', ['switchId' => $s->id]) }}">{{ $s->name }}</a> ({{ $s->address }}) &middot;
                {{ $s->last_poll_status === 'ok' ? 'read '.$s->last_polled_at?->diffForHumans() : ($s->last_poll_status === 'failed' ? 'last read failed' : 'not read yet') }}</p>
        @empty
            <p class="mt-2 text-sm text-slate-600">No switches added.</p>
        @endforelse
    </section>
</x-network.page>
