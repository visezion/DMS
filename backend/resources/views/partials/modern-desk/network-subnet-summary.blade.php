{{-- Modern view: the rich summary line of one subnet card (inside the <summary> of the classic details). Reads $row from subnetStats(). --}}
@php
    $ntS = $row['subnet'];
    $ntHosts = max(1, (int) $row['hosts']);
    $ntEnrolled = min(100, $row['enrolled'] / $ntHosts * 100);
    $ntUnknown = min(100 - $ntEnrolled, $row['unknown'] / $ntHosts * 100);
    $ntOther = max(0, min(100 - $ntEnrolled - $ntUnknown, ($row['seen'] - $row['enrolled'] - $row['unknown']) / $ntHosts * 100));
    $ntU = (int) min(100, max(0, $row['utilisation'] ?? 0));
    $ntTone = $row['conflicts'] > 0 || $ntU >= 95 ? 'bad' : ($ntU >= 85 ? 'warn' : null);
@endphp
<span class="mu-only nt-sub">
    <span class="nt-ringwrap"><span class="nt-ring" style="--p: {{ $ntU }}" @if ($ntTone) data-tone="{{ $ntTone }}" @endif></span><b translate="no">{{ $row['utilisation'] !== null ? $ntU.'%' : '-' }}</b></span>
    <span class="nt-sub__id"><strong translate="no">{{ $ntS->cidr }}</strong><small translate="no">{{ $ntS->name }}@if ($ntS->vlan_id) &middot; VLAN {{ $ntS->vlan_id }}@endif @if ($ntS->site) &middot; {{ $ntS->site }}@endif</small></span>
    <x-icon name="chevron-down" :size="18" class="nt-sub__chev" />
    <span class="nt-sub__bar" aria-hidden="true"><i style="width: {{ round($ntEnrolled, 1) }}%"></i><i style="width: {{ round($ntUnknown, 1) }}%"></i><i style="width: {{ round($ntOther, 1) }}%"></i></span>
    <span class="nt-sub__meta">
        <span class="nt-chip">{{ $row['seen'] }} of {{ $row['hosts'] }}</span>
        <span class="nt-chip">{{ $row['enrolled'] }} enrolled</span>
        @if ($row['unknown'] > 0)<span class="nt-chip" data-tone="warn"><i></i>{{ $row['unknown'] }} unknown</span>@endif
        @if ($row['conflicts'] > 0)<span class="nt-chip" data-tone="bad"><i></i>{{ $row['conflicts'] }} address conflict(s)</span>@endif
        @if ($ntS->sweep_enabled)<span class="nt-chip" data-tone="ok"><i></i>Sweeping</span>@endif
    </span>
</span>
