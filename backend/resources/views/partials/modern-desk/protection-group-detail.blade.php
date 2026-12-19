{{--
    Modern view, Protection > one room or group: the "Room view". Included by admin/protection/group-detail.blade.php with $group, $statusCounts,
    $activeStatus, $totalAll and the $tabUrl closure it already built. A gauge shows the room at a glance, and the state filter is one
    segmented control (the same links as the classic tab row, which is hidden in the modern view). The member list, the search and the
    bulk-action form stay exactly as they are.
--}}
@php
    use App\Services\Protection\ProtectionStatus;
    use App\Support\Protection\ProtectionFormat;

    $muTone = [
        'protected' => ['#34d399', 0], 'maintenance' => ['#f4f4f5', 1], 'pending_restart' => ['#fbbf24', 2], 'unprotected' => ['#f59e0b', 2],
        'error' => ['#fb7185', 3], 'unsupported' => ['#a1a1aa', 4], 'offline' => ['#71717a', 5], 'unknown' => ['#52525b', 6],
    ];
    $muOrder = collect(ProtectionStatus::DISPLAY_STATUSES)->sortBy(fn ($k) => $muTone[$k][1] ?? 9)->values()->all();
    $muAll = max(0, (int) $totalAll);
    $cursor = 0.0;
    $stops = [];
    foreach ($muOrder as $key) {
        $n = (int) ($statusCounts[$key] ?? 0);
        if ($n === 0 || $muAll === 0) { continue; }
        $end = $cursor + $n / $muAll * 360;
        $stops[] = ($muTone[$key][0] ?? '#52525b').' '.round($cursor, 2).'deg '.round($end, 2).'deg';
        $cursor = $end;
    }
    $muRing = $stops === [] ? 'rgba(255,255,255,.12)' : 'conic-gradient('.implode(', ', $stops).')';
    $muProtected = $muAll > 0 ? (int) round(((int) ($statusCounts['protected'] ?? 0)) / $muAll * 100) : null;
    $muAttention = (int) (($statusCounts['unprotected'] ?? 0) + ($statusCounts['pending_restart'] ?? 0) + ($statusCounts['error'] ?? 0));
@endphp

<section class="mu-only mu-gd mu-lg" data-mu-desk="protection-group-detail" aria-label="Room view">
    <div class="mu-gd-gauge" role="img" aria-label="{{ $group->name }}: {{ \App\Support\Admin\UiText::t('status of '.$muAll.' devices') }}">
        <i class="mu-gd-ring" style="background: {{ $muRing }}"></i>
        <span><b translate="no">{{ $muProtected === null ? '-' : $muProtected.'%' }}</b><small>protected</small></span>
    </div>
    <div class="mu-gd-main">
        <h2>{{ $group->name }}</h2>
        <p class="mu-gd-facts">
            <span><b translate="no">{{ number_format($muAll) }}</b> {{ \Illuminate\Support\Str::plural('computer', $muAll) }}</span>
            <span class="mu-gd-fact" data-tone="{{ $muAttention > 0 ? 'warn' : 'ok' }}"><i aria-hidden="true"></i>@if ($muAttention > 0)<b translate="no">{{ number_format($muAttention) }}</b> <span>Needs attention</span>@else<span>Nothing needs attention</span>@endif</span>
        </p>
        <nav class="mu-gd-seg" aria-label="Filter members by status">
            <a href="{{ $tabUrl(null) }}" class="{{ $activeStatus === [] ? 'is-on' : '' }}" @if ($activeStatus === []) aria-current="true" @endif><span>All</span> <b translate="no">{{ number_format($muAll) }}</b></a>
            @foreach ($muOrder as $key)
                @php $n = (int) ($statusCounts[$key] ?? 0); @endphp
                <a href="{{ $tabUrl($key) }}" class="{{ $activeStatus === [$key] ? 'is-on' : '' }}" @if ($activeStatus === [$key]) aria-current="true" @endif data-seg-status="{{ $key }}"><i style="background: {{ $muTone[$key][0] ?? '#52525b' }}" aria-hidden="true"></i><span>{{ ProtectionFormat::statusLabel($key) }}</span> <b translate="no">{{ number_format($n) }}</b></a>
            @endforeach
        </nav>
    </div>
</section>

<style>
    html[data-ui="modern"] [data-x-classic-gd] { display: none !important; }
    html[data-ui="modern"] .mu-only.mu-gd { display: grid !important; grid-template-columns: 150px minmax(0, 1fr); gap: 26px; align-items: center; padding: 26px 30px; border-radius: var(--lg-r-xl); font-family: var(--lg-font); animation: mu-gd-rise .6s var(--lg-spring) both; }
    html[data-ui="modern"] .mu-gd-gauge { position: relative; width: 150px; height: 150px; display: grid; place-items: center; }
    html[data-ui="modern"] .mu-gd-ring { position: absolute; inset: 0; border-radius: 50%; -webkit-mask: radial-gradient(farthest-side, transparent 70%, #000 72%); mask: radial-gradient(farthest-side, transparent 70%, #000 72%); animation: mu-gd-draw 1.2s var(--lg-spring) .15s both; }
    html[data-ui="modern"] .mu-gd-gauge span { display: grid; justify-items: center; line-height: 1.1; }
    html[data-ui="modern"] .mu-gd-gauge b { font-size: 2rem; font-weight: 700; letter-spacing: -.04em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-gd-gauge small { font-size: 11px; letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-gd-main { min-width: 0; display: grid; gap: 12px; }
    html[data-ui="modern"] .mu-gd-main h2 { margin: 0; font-size: clamp(1.6rem, 3.4vw, 2.3rem); font-weight: 700; letter-spacing: -.035em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-gd-facts { margin: 0; display: flex; flex-wrap: wrap; gap: 6px 18px; font-size: 14.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-gd-facts b { color: var(--lg-text); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-gd-fact { display: inline-flex; align-items: center; gap: 7px; }
    html[data-ui="modern"] .mu-gd-fact i { width: 8px; height: 8px; border-radius: 50%; background: var(--lg-ok); }
    html[data-ui="modern"] .mu-gd-fact[data-tone="warn"] i { background: var(--lg-warn); animation: mu-gd-pulse 2.2s ease-in-out infinite; }
    html[data-ui="modern"] .mu-gd-seg { display: flex; gap: 4px; padding: 4px; border-radius: 999px; background: rgba(0, 0, 0, .22); overflow-x: auto; scrollbar-width: none; max-width: 100%; }
    html[data-ui="modern"] .mu-gd-seg::-webkit-scrollbar { display: none; }
    html[data-ui="modern"] .mu-gd-seg a:is(:link, :visited) { flex: none; display: inline-flex; align-items: center; gap: 7px; min-height: 34px; padding: 0 14px; border-radius: 999px; font-size: 13px; font-weight: 600; color: var(--lg-text-2); text-decoration: none; white-space: nowrap; transition: background .3s var(--lg-spring), color .2s, transform .25s var(--lg-spring); }
    html[data-ui="modern"] .mu-gd-seg a i { width: 8px; height: 8px; border-radius: 50%; }
    html[data-ui="modern"] .mu-gd-seg a b { font-variant-numeric: tabular-nums; opacity: .7; }
    html[data-ui="modern"] .mu-gd-seg a:hover { color: var(--lg-text); background: rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .mu-gd-seg a:active { transform: scale(.96); }
    html[data-ui="modern"] .mu-gd-seg a.is-on:is(:link, :visited) { background: var(--lg-control-on); color: var(--lg-on-light); box-shadow: 0 2px 10px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .mu-gd-seg a:focus-visible { outline: 2px solid var(--lg-text); outline-offset: 1px; }
    @keyframes mu-gd-rise { from { opacity: 0; transform: translateY(16px) scale(.98); } to { opacity: 1; transform: none; } }
    @keyframes mu-gd-draw { from { opacity: 0; transform: rotate(-140deg) scale(.8); } to { opacity: 1; transform: none; } }
    @keyframes mu-gd-pulse { 50% { opacity: .4; } }
    @media (max-width: 700px) {
        html[data-ui="modern"] .mu-only.mu-gd { grid-template-columns: minmax(0, 1fr); justify-items: start; padding: 20px 16px; gap: 16px; }
        html[data-ui="modern"] .mu-gd-gauge { width: 112px; height: 112px; }
        html[data-ui="modern"] .mu-gd-main { width: 100%; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-gd, html[data-ui="modern"] .mu-gd * { animation: none !important; transition: none !important; }
    }
</style>
