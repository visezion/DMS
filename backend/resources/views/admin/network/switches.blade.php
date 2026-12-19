<x-network.page title="Switches and ports" description="Switches read over SNMP" help="Switches are read over SNMP by a computer that can reach them (so switches on other networks work too). You see their ports and which devices are plugged into each port.">
    @include('partials.modern-desk.network-switches')
    <section class="ds-card" style="padding:1.25rem" data-net-classic>
        @forelse ($switches as $s)
            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 py-2 first:border-0" data-switch="{{ $s->address }}">
                <div><a class="font-semibold underline" href="{{ route('admin.network.switches.show', ['switchId' => $s->id]) }}" translate="no">{{ $s->name }}</a>
                    <span class="text-sm text-slate-600"><span translate="no">{{ $s->address }}</span> &middot; @if ($s->last_poll_status === 'ok')<span>read</span> <span>{{ $s->last_polled_at?->diffForHumans() }}</span>@elseif ($s->last_poll_status === 'failed')<span>last read failed</span>: <span translate="no">{{ $s->last_error }}</span>@else<span>not read yet</span>@endif</span></div>
                @if ($can['probe'])<form method="post" action="{{ route('admin.network.switches.poll', ['switchId' => $s->id]) }}">@csrf<x-ui.button type="submit" size="sm">Poll now</x-ui.button></form>@endif
            </div>
        @empty
            <x-ui.empty icon="server" title="No switches added yet." text="Add a switch below to see which device is plugged into which port." />
        @endforelse
    </section>
    @if ($can['manage'])
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-net-sheet id="add-switch">
            <h3 class="font-semibold text-slate-900">Add a switch</h3>
            @if ($credentials->isEmpty())<p class="mt-1 text-sm text-amber-800 dark:text-amber-300"><span>Save SNMP credentials under</span> <a class="underline" href="{{ route('admin.network.settings') }}">Settings</a> <span>first.</span></p>@endif
            @include('admin.network.partials.switch-form', ['action' => route('admin.network.switches.store'), 'switch' => null, 'credentials' => $credentials, 'probes' => $probes])
        </section>
    @endif
</x-network.page>
