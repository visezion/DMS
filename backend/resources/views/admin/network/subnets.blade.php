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
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        @if ($stats->isEmpty())
            <p class="text-sm text-slate-600">No subnets yet.</p>
        @else
            @include('admin.network.partials.subnet-table', ['stats' => $stats])
        @endif
    </section>
    @foreach ($stats as $row)
        @php $s = $row['subnet']; @endphp
        <details class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm" data-subnet-edit="{{ $s->cidr }}">
            <summary class="cursor-pointer text-sm font-semibold"><span translate="no">{{ $s->cidr }} {{ $s->name }}</span></summary>
            @if ($can['manage'])
                <form method="post" action="{{ route('admin.network.subnets.update', ['subnetId' => $s->id]) }}" class="mt-3 grid gap-2 sm:grid-cols-4">@csrf
                    <label class="text-xs">Name<input name="name" value="{{ $s->name }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                    <label class="text-xs">VLAN<input name="vlan_id" value="{{ $s->vlan_id }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                    <label class="text-xs">Gateway<input name="gateway" value="{{ $s->gateway }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                    <label class="text-xs">Site<input name="site" value="{{ $s->site }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                    @if ($can['probe'])
                        <div class="sm:col-span-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm">
                            <p class="font-semibold text-amber-950">Active sweep (off by default)</p>
                            <p class="text-xs text-amber-900">A sweep sends one ping to each address of this subnet (at most 254, slowly) from the computer you choose. Otherwise DMS only reads what the computers already know.</p>
                            <label class="mt-2 flex items-center gap-2"><input type="hidden" name="sweep_enabled" value="0"><input type="checkbox" name="sweep_enabled" value="1" @checked($s->sweep_enabled)> Allow sweeping this subnet</label>
                            <label class="mt-1 block text-xs">Computer that sweeps
                                <select name="sweep_agent_device_id" class="mt-1 rounded border-slate-300 text-sm"><option value="">Choose...</option>@foreach ($sensors as $d)<option value="{{ $d->id }}" @selected($s->sweep_agent_device_id === $d->id)>{{ $d->hostname }}</option>@endforeach</select></label>
                            <label class="ml-3 text-xs">Every (hours)<input name="sweep_interval_hours" value="{{ $s->sweep_interval_hours }}" class="mt-1 w-20 rounded border-slate-300 text-sm"></label>
                        </div>
                    @endif
                    <div class="sm:col-span-4"><button class="pr-btn pr-btn-primary pr-btn-sm" type="submit">Save</button></div>
                </form>
                <div class="mt-2 flex flex-wrap gap-2">
                    @if ($can['probe'])
                        <form method="post" action="{{ route('admin.network.subnets.discover', ['subnetId' => $s->id]) }}" class="flex gap-2">@csrf
                            <select name="device_id" class="rounded border-slate-300 text-sm"><option value="">Computer to ask...</option>@foreach ($sensors as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select>
                            <button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">{{ $s->sweep_enabled ? 'Sweep now' : 'Read network info now' }}</button>
                        </form>
                    @endif
                    <form method="post" action="{{ route('admin.network.subnets.delete', ['subnetId' => $s->id]) }}" onsubmit="return confirm('Remove this subnet from the list?');">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Remove</button></form>
                </div>
            @endif
        </details>
    @endforeach
    @if ($can['manage'])
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 class="font-semibold text-slate-900">Add a subnet</h3>
            <form method="post" action="{{ route('admin.network.subnets.store') }}" class="mt-3 grid gap-2 sm:grid-cols-5">@csrf
                <label class="text-xs">Network (like 192.168.10.0/24)<input name="cidr" required value="{{ old('cidr') }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                <label class="text-xs">Name<input name="name" value="{{ old('name') }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                <label class="text-xs">VLAN<input name="vlan_id" value="{{ old('vlan_id') }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                <label class="text-xs">Gateway<input name="gateway" value="{{ old('gateway') }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                <div class="flex items-end"><button class="pr-btn pr-btn-primary pr-btn-sm" type="submit">Add</button></div>
            </form>
        </section>
    @endif
</x-network.page>
