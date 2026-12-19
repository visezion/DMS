{{--
    Modern view, Network > Subnets: the address space band. Every subnet is a block as wide as its size (capped) and filled to its use; the
    amber fill means almost full. Below, the subnet cards (see network-subnet-summary) open to the same edit, sweep and remove forms as the
    classic page. Included by admin/network/subnets.blade.php; reads $stats and $can. Modern view only (.mu-only).
--}}
<section class="mu-only nt-root" data-mu-desk="network-subnets" aria-label="Subnets">
    <div class="nt-head">
        <div>
            <p class="nt-eyebrow"><x-icon name="globe" :size="14" /> <span>Network</span></p>
            <h2>Subnets</h2>
            <p>Known networks and how full they are</p>
        </div>
        @if ($can['manage'])<a class="nt-capsule" data-primary href="#add-subnet"><x-icon name="plus" :size="15" /><span>Add a subnet</span></a>@endif
    </div>

    @if ($stats->isEmpty())
        <div class="nt-empty nt-glass">
            <x-icon name="globe" :size="40" />
            <h3>No subnets yet</h3>
            <p>They appear after the first discovery, or add one under Subnets.</p>
        </div>
    @else
        <div class="nt-space nt-glass" data-net-space>
            @foreach ($stats as $row)
                @php $ntU = (int) min(100, max(0, $row['utilisation'] ?? 0)); @endphp
                <a href="#subnet-{{ $row['subnet']->id }}" style="--w: {{ max(1, min(4, (int) round(log(max(2, $row['hosts']), 2) / 2.5))) }}; --u: {{ $ntU }}; --i: {{ $loop->index }}" @if ($ntU >= 85 || $row['conflicts'] > 0) data-tone="warn" @endif>
                    <b translate="no">{{ $row['subnet']->cidr }}</b>
                    <span translate="no">{{ $row['subnet']->name }}</span>
                </a>
            @endforeach
        </div>
    @endif
</section>
