{{--
    Modern view, Network overview: the topology map. One hub (the numbers and a quick address search) feeds a tier of switches and a tier of subnets
    (each subnet is a node with a fill ring and its problems). Included by admin/network/index.blade.php; reads $stats, $switches, $addressCount,
    $unknownCount, $conflicts, $ouiCount and $can. No extra queries. Shown only in the modern view (.mu-only); the classic cards are hidden there.
--}}
<section class="mu-only nt-root" data-mu-desk="network-index" aria-label="Network overview">
    <div class="nt-head">
        <div>
            <p class="nt-eyebrow"><x-icon name="network" :size="14" /> <span>Network</span></p>
            <h2>Network overview</h2>
            <p>What the agents can see</p>
        </div>
    </div>

    @if ($conflicts->isNotEmpty())
        <div class="nt-notice" data-tone="bad" role="alert" data-conflicts>
            <x-icon name="triangle-alert" :size="18" />
            <div>
                <strong>Two devices are using the same address</strong>
                <ul>
                    @foreach ($conflicts as $c)<li>{{ $c->ip }}: {{ $c->previous_mac }} and {{ $c->conflict_mac ?? $c->mac }} (seen {{ $c->conflict_at->diffForHumans() }})</li>@endforeach
                </ul>
            </div>
        </div>
    @endif

    <div class="nt-hub nt-glass">
        <div class="nt-hub__facts">
            <div class="nt-fact"><strong>{{ $stats->count() }}</strong><span>Subnets</span></div>
            <div class="nt-fact"><strong>{{ $addressCount }}</strong><span>Addresses seen</span></div>
            <a href="{{ route('admin.network.unknown') }}" class="nt-fact" @if ($unknownCount > 0) data-tone="warn" @endif><strong>{{ $unknownCount }}</strong><span>Unknown devices</span></a>
            <div class="nt-fact"><strong>{{ $switches->count() }}</strong><span>Switches</span></div>
        </div>
        <form method="get" action="{{ route('admin.network.search') }}" class="nt-hub__find" role="search">
            <input name="q" placeholder="Find an address" aria-label="Find an address" autocomplete="off">
            <button type="submit" class="nt-capsule" data-primary><x-icon name="search" :size="15" /><span>Search</span></button>
        </form>
    </div>

    @if ($ouiCount === 0)
        <p class="nt-notice" data-tone="info"><x-icon name="info" :size="18" /> <span>Vendor names are not shown yet. Import the free IEEE vendor list under <a href="{{ route('admin.network.settings') }}">Settings</a>.</span></p>
    @endif

    @if ($stats->isEmpty() && $switches->isEmpty())
        <div class="nt-empty nt-glass">
            <x-icon name="network" :size="40" />
            <h3>No subnets yet</h3>
            <p>They appear after the first discovery, or add one under Subnets.</p>
            <div>
                <a class="nt-capsule" data-primary href="{{ route('admin.network.subnets') }}"><x-icon name="plus" :size="15" /><span>Add a subnet</span></a>
                <a class="nt-capsule" href="{{ route('admin.network.switches') }}"><x-icon name="plus" :size="15" /><span>Add a switch</span></a>
            </div>
        </div>
    @endif

    @if ($switches->isNotEmpty())
        <div class="nt-tierwrap">
            <p class="nt-tier__cap">Switches</p>
            <ul class="nt-tier" data-net-switches>
                @foreach ($switches as $s)
                    @php $ntS = $s->last_poll_status === 'ok' ? 'ok' : ($s->last_poll_status === 'failed' ? 'bad' : 'warn'); @endphp
                    <li style="--i: {{ $loop->index }}">
                        <a class="nt-node-card nt-glass" href="{{ route('admin.network.switches.show', ['switchId' => $s->id]) }}">
                            <span class="nt-node-card__top">
                                <span class="nt-led" data-s="{{ $ntS }}" aria-hidden="true"></span>
                                <span><strong translate="no">{{ $s->name }}</strong><small translate="no">{{ $s->address }}</small></span>
                            </span>
                            <small>@if ($s->last_poll_status === 'ok')<span>read</span> <span>{{ $s->last_polled_at?->diffForHumans() }}</span>@elseif ($s->last_poll_status === 'failed')<span>last read failed</span>@else<span>not read yet</span>@endif</small>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($stats->isNotEmpty())
        <div class="nt-tierwrap">
            <p class="nt-tier__cap">Subnets</p>
            <ul class="nt-tier" data-net-subnets>
                @foreach ($stats as $row)
                    @php
                        $s = $row['subnet'];
                        $ntU = (int) min(100, max(0, $row['utilisation'] ?? 0));
                        $ntTone = $row['conflicts'] > 0 || $ntU >= 95 ? 'bad' : ($ntU >= 85 ? 'warn' : null);
                    @endphp
                    <li style="--i: {{ $loop->index }}">
                        <a class="nt-node-card nt-glass" href="{{ route('admin.network.subnets') }}#subnet-{{ $s->id }}">
                            <span class="nt-node-card__top">
                                <span class="nt-ringwrap"><span class="nt-ring" style="--p: {{ $ntU }}" @if ($ntTone) data-tone="{{ $ntTone }}" @endif></span><b translate="no">{{ $row['utilisation'] !== null ? $ntU.'%' : '-' }}</b></span>
                                <span><strong translate="no">{{ $s->cidr }}</strong><small translate="no">{{ $s->name }}@if ($s->vlan_id) &middot; VLAN {{ $s->vlan_id }}@endif</small></span>
                            </span>
                            <span class="nt-chips">
                                <span class="nt-chip">{{ $row['seen'] }} of {{ $row['hosts'] }}</span>
                                @if ($row['unknown'] > 0)<span class="nt-chip" data-tone="warn"><i></i>{{ $row['unknown'] }} unknown</span>@endif
                                @if ($row['conflicts'] > 0)<span class="nt-chip" data-tone="bad"><i></i>{{ $row['conflicts'] }} address conflict(s)</span>@endif
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</section>
