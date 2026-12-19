<x-network.page title="Subnets" description="Known networks and how full they are" help="The networks DMS knows about, how many of their addresses were seen, and how full they are. Subnets are found automatically from the agents; you can add or correct them.">
    @if (($runningSweeps ?? collect())->isNotEmpty())
        <meta http-equiv="refresh" content="30">
        <div class="rounded-2xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-950" role="status" data-sweep-running>
            @foreach ($runningSweeps as $sweep)
                <p><strong>Sweep running</strong> <span>of</span> @if ($sweep['cidr'])<span translate="no">{{ $sweep['cidr'] }}</span>@else<span>a subnet</span>@endif @if ($sweep['host'])<span>from</span> <span translate="no">{{ $sweep['host'] }}</span>@endif <span>started</span> <span translate="no">{{ $sweep['since']?->diffForHumans() }}</span></p>
            @endforeach
            <p class="mt-1 text-xs">New addresses appear when the sweep finishes, usually within one or two minutes. This page refreshes by itself until then.</p>
        </div>
    @endif
    @include('partials.modern-desk.network-subnets')
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-net-classic>
        @if ($stats->isEmpty())
            <p class="text-sm text-slate-600">No subnets yet.</p>
        @else
            @include('admin.network.partials.subnet-table', ['stats' => $stats])
        @endif
    </section>
    @foreach ($stats as $row)
        @php $s = $row['subnet']; @endphp
        <details class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm" data-subnet-edit="{{ $s->cidr }}" id="subnet-{{ $s->id }}">
            <summary class="cursor-pointer text-sm font-semibold"><span translate="no" data-net-classic>{{ $s->cidr }} {{ $s->name }}</span>@include('partials.modern-desk.network-subnet-summary', ['row' => $row])</summary>
            @if ($can['manage'])
                <form method="post" action="{{ route('admin.network.subnets.update', ['subnetId' => $s->id]) }}" class="mt-3 grid gap-3 sm:grid-cols-4">@csrf
                    <div class="ds-field"><label class="ds-label">Name</label><input name="name" value="{{ $s->name }}" class="ds-input"></div>
                    <div class="ds-field"><label class="ds-label">VLAN</label><input name="vlan_id" value="{{ $s->vlan_id }}" inputmode="numeric" class="ds-input"></div>
                    <div class="ds-field"><label class="ds-label">Gateway</label><input name="gateway" value="{{ $s->gateway }}" class="ds-input"></div>
                    <div class="ds-field"><label class="ds-label">Site</label><input name="site" value="{{ $s->site }}" class="ds-input"></div>
                    @if ($can['probe'])
                        <div class="sm:col-span-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm dark:border-amber-500/40 dark:bg-amber-500/10" data-sweep-block>
                            <p class="font-semibold text-amber-950 dark:text-amber-200">Active sweep (off by default)</p>
                            <p class="text-xs text-amber-900 dark:text-amber-200">A sweep sends one ping to each address of this subnet (at most 254, slowly) from the computer you choose. Otherwise DMS only reads what the computers already know.</p>
                            <div class="mt-3 grid gap-3 sm:grid-cols-3">
                                <label class="flex items-center gap-2 text-sm sm:col-span-3"><input type="hidden" name="sweep_enabled" value="0"><input type="checkbox" name="sweep_enabled" value="1" @checked($s->sweep_enabled)> Allow sweeping this subnet</label>
                                <div class="ds-field sm:col-span-2"><label class="ds-label">Computer that sweeps</label>
                                    <select name="sweep_agent_device_id" class="ds-select"><option value="">Choose...</option>@foreach ($sensors as $d)<option value="{{ $d->id }}" @selected($s->sweep_agent_device_id === $d->id)>{{ $d->hostname }}</option>@endforeach</select></div>
                                <div class="ds-field"><label class="ds-label">Every (hours)</label><input name="sweep_interval_hours" value="{{ $s->sweep_interval_hours }}" inputmode="numeric" class="ds-input"></div>
                            </div>
                        </div>
                    @endif
                    <div class="sm:col-span-4"><x-ui.button type="submit" variant="primary" size="sm">Save</x-ui.button></div>
                </form>
                <div class="mt-2 flex flex-wrap gap-2">
                    @if ($can['probe'])
                        <form method="post" action="{{ route('admin.network.subnets.discover', ['subnetId' => $s->id]) }}" class="flex flex-wrap gap-2">@csrf
                            <select name="device_id" class="ds-select"><option value="">Computer to ask...</option>@foreach ($sensors as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select>
                            <x-ui.button type="submit" size="sm">{{ $s->sweep_enabled ? 'Sweep now' : 'Read network info now' }}</x-ui.button>
                        </form>
                    @endif
                    <form method="post" action="{{ route('admin.network.subnets.delete', ['subnetId' => $s->id]) }}" onsubmit="return confirm('Remove this subnet from the list?');">@csrf<x-ui.button type="submit" size="sm">Remove</x-ui.button></form>
                </div>
            @endif
        </details>
    @endforeach
    @if ($can['manage'])
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-net-sheet id="add-subnet">
            <h3 class="font-semibold text-slate-900">Add a subnet</h3>
            <form method="post" action="{{ route('admin.network.subnets.store') }}" class="mt-3 grid gap-3 sm:grid-cols-5">@csrf
                <div class="ds-field"><label class="ds-label">Network (like 192.168.10.0/24)</label><input name="cidr" required value="{{ old('cidr') }}" class="ds-input @error('cidr') is-invalid @enderror"><x-ui.field-error name="cidr" /></div>
                <div class="ds-field"><label class="ds-label">Name</label><input name="name" value="{{ old('name') }}" class="ds-input @error('name') is-invalid @enderror"><x-ui.field-error name="name" /></div>
                <div class="ds-field"><label class="ds-label">VLAN</label><input name="vlan_id" value="{{ old('vlan_id') }}" inputmode="numeric" class="ds-input @error('vlan_id') is-invalid @enderror"><x-ui.field-error name="vlan_id" /></div>
                <div class="ds-field"><label class="ds-label">Gateway</label><input name="gateway" value="{{ old('gateway') }}" class="ds-input @error('gateway') is-invalid @enderror"><x-ui.field-error name="gateway" /></div>
                <div class="flex items-start pt-6"><x-ui.button type="submit" variant="primary" size="sm">Add</x-ui.button></div>
            </form>
        </section>
    @endif
</x-network.page>
