<x-network.page title="Network overview" description="What the agents can see" help="What the computers running the DMS agent can see on the network. Nothing is scanned unless you turn a sweep on for a subnet.">
    @include('partials.modern-desk.network-index')
    <div class="space-y-5" data-net-classic>
    <section class="ds-stats" aria-label="Network summary">
        <div class="ds-stat" data-stat><p class="ds-stat__label"><x-icon name="network" :size="16" /><span>Subnets</span></p><p class="ds-stat__value" data-count-subnets>{{ $stats->count() }}</p></div>
        <div class="ds-stat" data-stat><p class="ds-stat__label"><x-icon name="globe" :size="16" /><span>Addresses seen</span></p><p class="ds-stat__value">{{ $addressCount }}</p></div>
        <a href="{{ route('admin.network.unknown') }}" class="ds-stat" data-stat @if ($unknownCount > 0) data-tone="warning" @endif><p class="ds-stat__label"><x-icon name="triangle-alert" :size="16" /><span>Unknown devices</span></p><p class="ds-stat__value" data-count-unknown>{{ $unknownCount }}</p></a>
        <div class="ds-stat" data-stat><p class="ds-stat__label"><x-icon name="server" :size="16" /><span>Switches</span></p><p class="ds-stat__value">{{ $switches->count() }}</p></div>
    </section>
    @if ($conflicts->isNotEmpty())
        <x-ui.alert tone="danger" data-conflicts>
            <h3 class="font-semibold">Two devices are using the same address</h3>
            <ul class="mt-2 space-y-1 text-sm">
                @foreach ($conflicts as $c)<li>{{ $c->ip }}: {{ $c->previous_mac }} and {{ $c->conflict_mac ?? $c->mac }} (seen {{ $c->conflict_at->diffForHumans() }})</li>@endforeach
            </ul>
        </x-ui.alert>
    @endif
    @if ($ouiCount === 0)
        <x-ui.alert tone="info">Vendor names are not shown yet. Import the free IEEE vendor list under <a class="underline" href="{{ route('admin.network.settings') }}">Settings</a>.</x-ui.alert>
    @endif
    <x-ui.card title="Subnets" icon="network">
        <x-slot:actions><x-ui.button variant="ghost" size="sm" icon="arrow-right" :href="route('admin.network.subnets')">Subnets</x-ui.button></x-slot:actions>
        @if ($stats->isEmpty())
            <x-ui.empty icon="network" title="No subnets yet" text="They appear after the first discovery, or add one under Subnets.">
                <x-ui.button variant="primary" icon="plus" :href="route('admin.network.subnets')">Add a subnet</x-ui.button>
            </x-ui.empty>
        @else
            @include('admin.network.partials.subnet-table', ['stats' => $stats])
        @endif
    </x-ui.card>
    <x-ui.card title="Switches" icon="server">
        <x-slot:actions><x-ui.button variant="ghost" size="sm" icon="arrow-right" :href="route('admin.network.switches')">Switches and ports</x-ui.button></x-slot:actions>
        @forelse ($switches as $s)
            <p class="mt-2 text-sm"><a class="underline" href="{{ route('admin.network.switches.show', ['switchId' => $s->id]) }}">{{ $s->name }}</a> ({{ $s->address }}) &middot;
                @if ($s->last_poll_status === 'ok')<span>read</span> <span>{{ $s->last_polled_at?->diffForHumans() }}</span>@elseif ($s->last_poll_status === 'failed')<span>last read failed</span>@else<span>not read yet</span>@endif</p>
        @empty
            <x-ui.empty icon="server" title="No switches added." text="Add a switch to see which device is plugged into which port.">
                <x-ui.button variant="primary" icon="plus" :href="route('admin.network.switches')">Add a switch</x-ui.button>
            </x-ui.empty>
        @endforelse
    </x-ui.card>
    </div>
</x-network.page>
