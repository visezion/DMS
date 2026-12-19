{{--
    Modern view, Network > one switch: the faceplate. The ports are lights in two rows like the real front panel (green = up, a ring marks the
    uplink); pick a light to jump to that port's row. Below, the ports as an inset list with speed, traffic bars, the uplink neighbor and the devices
    plugged in. Poll now and Remove are the same forms as the classic page. Included by admin/network/switch.blade.php; reads $switch, $topology, $can.
--}}
@php
    $ntS = $switch->last_poll_status === 'ok' ? 'ok' : ($switch->last_poll_status === 'failed' ? 'bad' : 'warn');
    $ntRows = collect($topology['ports']);
    $ntUp = $ntRows->filter(fn ($r) => $r['port']->oper_status === 'up')->count();
@endphp
<section class="mu-only nt-root" data-mu-desk="network-switch" aria-label="Switch">
    <div class="nt-face nt-glass">
        <div class="nt-face__top">
            <div>
                <p class="nt-eyebrow"><span class="nt-led" data-s="{{ $ntS }}" aria-hidden="true"></span> <span>Network switch</span></p>
                <h2 translate="no">{{ $switch->name }}</h2>
                <p><span translate="no">{{ $switch->address }}</span> &middot;
                    @if ($switch->last_poll_status === 'ok')<span>read</span> <span>{{ $switch->last_polled_at?->diffForHumans() }}</span>
                    @elseif ($switch->last_poll_status === 'failed')<span data-poll-failed><span>last read failed</span>: <span translate="no">{{ $switch->last_error }}</span></span>
                    @else<span>not read yet</span>@endif</p>
                @if ($switch->sys_descr || $switch->sys_uptime_seconds)
                    <p>@if ($switch->sys_descr)<span translate="no">{{ $switch->sys_descr }}</span> @endif @if ($switch->sys_uptime_seconds)<span>Up</span> <span>{{ \Illuminate\Support\Carbon::now()->subSeconds($switch->sys_uptime_seconds)->diffForHumans(null, true) }}</span>@endif</p>
                @endif
                @foreach ((array) $switch->warnings as $w)<p><span class="nt-chip" data-tone="warn"><i></i>{{ $w }}</span></p>@endforeach
            </div>
            <div class="nt-face__acts">
                @if ($can['probe'])<form method="post" action="{{ route('admin.network.switches.poll', ['switchId' => $switch->id]) }}">@csrf<button type="submit" class="nt-capsule" data-primary><x-icon name="refresh-cw" :size="15" /><span>Poll now</span></button></form>@endif
                @if ($can['manage'])
                    <a class="nt-capsule" href="#edit-switch"><x-icon name="settings" :size="15" /><span>Edit</span></a>
                    <form method="post" action="{{ route('admin.network.switches.delete', ['switchId' => $switch->id]) }}" onsubmit="return confirm('Remove this switch and its port list?');">@csrf<button type="submit" class="nt-capsule"><span>Remove</span></button></form>
                @endif
            </div>
        </div>
        @if ($ntRows->isNotEmpty())
            <div class="nt-ports nt-ports--big" role="list" aria-label="Ports" data-net-faceplate>
                @foreach ($ntRows as $r)
                    @php $p = $r['port']; @endphp
                    <a role="listitem" href="#port-{{ $p->if_index }}" data-s="{{ $p->oper_status === 'up' ? 'up' : 'down' }}" @if ($r['uplink']) data-uplink @endif style="--i: {{ $loop->index }}" aria-label="Port {{ $p->if_index }}">{{ $p->if_index }}</a>
                @endforeach
            </div>
            <p class="nt-legend"><span><i data-s="up"></i> up</span><span><i></i> down</span><span><i style="box-shadow: 0 0 0 2px rgba(255,255,255,.5)"></i> uplink</span><span>{{ $ntUp }} of {{ $ntRows->count() }} ports up</span></p>
        @endif
    </div>

    <div class="nt-group">
        <h3>Ports</h3>
        @if ($ntRows->isEmpty())
            <div class="nt-empty nt-glass"><x-icon name="server" :size="40" /><p>No ports yet. Poll the switch.</p></div>
        @else
            <ul class="nt-portlist nt-glass" data-net-ports>
                @foreach ($ntRows as $row)
                    @php
                        $p = $row['port'];
                        $ntCap = max(1, (int) ($p->speed_mbps ?: 1000)) * 1000000;
                    @endphp
                    <li id="port-{{ $p->if_index }}" data-port="{{ $p->if_index }}">
                        <span class="nt-led" data-s="{{ $p->oper_status === 'up' ? 'ok' : '' }}" aria-hidden="true"></span>
                        <span class="nt-row__main">
                            <strong>@if ($p->name)<span translate="no">{{ $p->name }}</span>@else<span>Port {{ $p->if_index }}</span>@endif <span>{{ $p->oper_status ?? 'unknown' }}</span></strong>
                            <span>@if ($p->speed_mbps){{ $p->speed_mbps >= 1000 ? ($p->speed_mbps / 1000).' Gbit/s' : $p->speed_mbps.' Mbit/s' }}@endif @if ($p->alias) &middot; <span translate="no">{{ $p->alias }}</span>@endif
                                @if ($p->neighbor_name || $p->neighbor_chassis) &middot; <span>Connects to:</span> <span translate="no">{{ $p->neighbor_name ?? $p->neighbor_chassis }} {{ $p->neighbor_port }}</span> <span>(uplink)</span>@endif</span>
                        </span>
                        @if ($p->in_bps !== null)
                            <span class="nt-bps">
                                <span class="nt-bps__row"><b>in</b><em style="--p: {{ min(100, round($p->in_bps / $ntCap * 100, 1)) }}"></em><span>{{ number_format($p->in_bps / 1000000, 2) }} Mbit/s</span></span>
                                <span class="nt-bps__row"><b>out</b><em style="--p: {{ min(100, round(($p->out_bps ?? 0) / $ntCap * 100, 1)) }}"></em><span>{{ number_format(($p->out_bps ?? 0) / 1000000, 2) }} Mbit/s</span></span>
                            </span>
                        @else
                            <span></span>
                        @endif
                        @if ($row['devices']->isNotEmpty() && ! $row['uplink'])
                            <ul>
                                @foreach ($row['devices'] as $d)
                                    <li class="nt-chip" @if ($d['address'] && $d['address']->status === 'unknown' && ! $d['address']->device_id) data-tone="warn" @endif>
                                        @if ($d['address'] && $d['address']->status === 'unknown' && ! $d['address']->device_id)<i></i>@endif
                                        @if ($d['address']?->ip)<span translate="no">{{ $d['address']->ip }}</span>@else<span>no address seen</span>@endif <span class="nt-mono" translate="no">{{ $d['mac'] }}</span>@if ($d['address']?->hostname) <span translate="no">{{ $d['address']->hostname }}</span>@endif @if ($d['vlan'])<span>(VLAN {{ $d['vlan'] }})</span>@endif
                                        @if ($d['address'] && $d['address']->status === 'unknown' && ! $d['address']->device_id)<span>unknown device</span>@endif
                                    </li>
                                @endforeach
                            </ul>
                        @elseif ($row['uplink'] && $row['devices']->isNotEmpty())
                            <ul><li class="nt-chip"><span>{{ $row['devices']->count() }} device(s) reachable through this port.</span></li></ul>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    @if ($can['manage'])
        <details class="nt-fold nt-glass" id="edit-switch" data-net-sheet data-net-edit>
            <summary><span>Edit</span><x-icon name="chevron-down" :size="18" /></summary>
            <div style="padding: 0 20px 20px">@include('admin.network.partials.switch-form', ['action' => route('admin.network.switches.update', ['switchId' => $switch->id]), 'switch' => $switch, 'credentials' => $credentials, 'probes' => $probes])</div>
        </details>
        <script>document.addEventListener('click', function (e) { var a = e.target.closest && e.target.closest('a[href="#edit-switch"]'); var d = document.getElementById('edit-switch'); if (a && d) { d.open = true; } });</script>
    @endif
</section>
