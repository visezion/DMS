<x-network.page :title="$switch->name" description="Network switch" help="Its ports and the devices plugged into each port.">
    @include('partials.modern-desk.network-switch')
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-net-classic>
        <p class="text-sm text-slate-600"><span translate="no">{{ $switch->address }}</span> &middot;
            @if ($switch->last_poll_status === 'ok')<span>read</span> <span>{{ $switch->last_polled_at?->diffForHumans() }}</span>
            @elseif ($switch->last_poll_status === 'failed')<span class="text-rose-700" data-poll-failed><span>last read failed</span>: <span translate="no">{{ $switch->last_error }}</span></span>
            @else<span>not read yet</span>@endif</p>
        @if ($switch->sys_descr || $switch->sys_uptime_seconds)
            <p class="mt-1 text-xs text-slate-500">@if ($switch->sys_descr)<span translate="no">{{ $switch->sys_descr }}</span> @endif @if ($switch->sys_uptime_seconds)<span>Up</span> <span>{{ \Illuminate\Support\Carbon::now()->subSeconds($switch->sys_uptime_seconds)->diffForHumans(null, true) }}</span>@endif</p>
        @endif
        @foreach ((array) $switch->warnings as $w)<p class="mt-1 text-xs text-amber-800">{{ $w }}</p>@endforeach
        <div class="mt-3 flex flex-wrap gap-2">
            @if ($can['probe'])<form method="post" action="{{ route('admin.network.switches.poll', ['switchId' => $switch->id]) }}">@csrf<x-ui.button type="submit" variant="primary" size="sm">Poll now</x-ui.button></form>@endif
            @if ($can['manage'])<form method="post" action="{{ route('admin.network.switches.delete', ['switchId' => $switch->id]) }}" onsubmit="return confirm('Remove this switch and its port list?');">@csrf<x-ui.button type="submit" size="sm">Remove</x-ui.button></form>@endif
        </div>
        @if ($can['manage'])<details class="mt-3"><summary class="cursor-pointer text-sm font-semibold">Edit</summary>@include('admin.network.partials.switch-form', ['action' => route('admin.network.switches.update', ['switchId' => $switch->id]), 'switch' => $switch, 'credentials' => $credentials, 'probes' => $probes])</details>@endif
    </section>
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-net-classic>
        <h3 class="font-semibold text-slate-900">Ports</h3>
        @forelse ($topology['ports'] as $row)
            @php $p = $row['port']; @endphp
            <div class="border-t border-slate-100 py-2 first:border-0" data-port="{{ $p->if_index }}">
                <p class="text-sm"><span class="font-semibold">@if ($p->name)<span translate="no">{{ $p->name }}</span>@else<span>Port {{ $p->if_index }}</span>@endif</span>
                    <span class="{{ $p->oper_status === 'up' ? 'text-emerald-700' : 'text-slate-500' }}"><span>{{ $p->oper_status ?? 'unknown' }}</span></span>
                    @if ($p->speed_mbps) &middot; {{ $p->speed_mbps >= 1000 ? ($p->speed_mbps / 1000).' Gbit/s' : $p->speed_mbps.' Mbit/s' }} @endif
                    @if ($p->alias) &middot; <span translate="no">{{ $p->alias }}</span> @endif
                    @if ($p->in_bps !== null) &middot; in {{ number_format($p->in_bps / 1000000, 2) }} / out {{ number_format(($p->out_bps ?? 0) / 1000000, 2) }} Mbit/s @endif</p>
                @if ($p->neighbor_name || $p->neighbor_chassis)<p class="text-xs text-slate-600"><span>Connects to:</span> <span translate="no">{{ $p->neighbor_name ?? $p->neighbor_chassis }} {{ $p->neighbor_port }}</span> <span>(uplink)</span></p>@endif
                @if ($row['devices']->isNotEmpty() && ! $row['uplink'])
                    <ul class="mt-1 text-xs text-slate-700">
                        @foreach ($row['devices'] as $d)
                            <li>@if ($d['address']?->ip)<span translate="no">{{ $d['address']->ip }}</span>@else<span>no address seen</span>@endif <span class="font-mono" translate="no">{{ $d['mac'] }}</span> <span translate="no">{{ $d['address']?->hostname }} {{ $d['address']?->vendor }}</span> @if ($d['vlan'])<span>(VLAN {{ $d['vlan'] }})</span>@endif
                                @if ($d['address'] && $d['address']->status === 'unknown' && ! $d['address']->device_id)<span class="text-amber-700">unknown device</span>@endif</li>
                        @endforeach
                    </ul>
                @elseif ($row['uplink'] && $row['devices']->isNotEmpty())
                    <p class="text-xs text-slate-500"><span>{{ $row['devices']->count() }} device(s) reachable through this port.</span></p>
                @endif
            </div>
        @empty
            <p class="mt-2 text-sm text-slate-600">No ports yet. Poll the switch.</p>
        @endforelse
    </section>
</x-network.page>
