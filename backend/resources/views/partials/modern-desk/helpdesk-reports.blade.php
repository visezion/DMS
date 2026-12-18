{{--
    Modern view, Helpdesk reports: "The scorecard". One page that reads like a report card: a large Open-now figure with its priority bar, the
    period's created and resolved counts as paired bars, two SLA rings (response and resolution kept), the status bar, and the technicians as an inset
    list with a workload bar each. Included by admin/helpdesk/reports.blade.php, so it reads that view's $r (HelpdeskReports::summary), $days and $dur.
    Real numbers only; nothing is compared with a benchmark. The period form stays the classic one. Shown only in the modern view (.mu-only); it
    replaces the classic stat tiles, three lists and technician table (data-reports-classic).
--}}
@php
    $T = \App\Models\Helpdesk\Ticket::class;
    $rpPriorityOpen = collect($T::PRIORITIES)->map(fn ($l, $k) => ['key' => $k, 'label' => $l, 'n' => (int) ($r['by_priority_open'][$k] ?? 0), 'mttr' => $r['mttr_by_priority'][$k] ?? null]);
    $rpOpenSum = max(1, $rpPriorityOpen->sum('n'));
    $rpPeriodMax = max(1, (int) $r['created_in_period'], (int) $r['resolved_in_period']);
    $rpStatus = collect($T::STATUSES)->map(fn ($l, $k) => ['key' => $k, 'n' => (int) ($r['by_status'][$k] ?? 0)]);
    $rpStatusSum = max(1, $rpStatus->sum('n'));
    $rpKept = function (int $breaches) use ($r): ?int {
        $made = (int) $r['created_in_period'];

        return $made === 0 ? null : (int) round(100 * max(0, $made - $breaches) / $made);
    };
    $rpRings = [['label' => 'Response SLA breached', 'n' => (int) $r['response_breaches'], 'pct' => $rpKept((int) $r['response_breaches'])], ['label' => 'Resolution SLA breached', 'n' => (int) $r['resolve_breaches'], 'pct' => $rpKept((int) $r['resolve_breaches'])]];
    $rpTechMax = max(1, collect($r['by_technician'])->max('open') ?? 1);
    $rpCirc = 2 * M_PI * 38;
@endphp

<div class="mu-only hd-rp" data-mu-desk="helpdesk-reports">
<div class="hd-rp__grid">
    <section class="hd-rp__open" aria-label="Open now">
        <span class="hd-rp__k">Open now</span>
        <strong class="hd-rp__big" translate="no">{{ $r['open_total'] }}</strong>
        <div class="hd-rp__stack" role="img" aria-label="Open by priority">
            @foreach ($rpPriorityOpen as $p)
                @if ($p['n'] > 0)<i data-p="{{ $p['key'] }}" style="flex-grow: {{ $p['n'] }}"></i>@endif
            @endforeach
        </div>
        <ul class="hd-rp__legend">
            @foreach ($rpPriorityOpen as $p)
                <li data-p="{{ $p['key'] }}"><i aria-hidden="true"></i><span>{{ $p['label'] }}</span> <b translate="no">{{ $p['n'] }}</b> <small>(<span>Mean time to resolve</span> {{ $dur($p['mttr']) }})</small></li>
            @endforeach
        </ul>
    </section>

    <section class="hd-rp__period" aria-label="Created in period">
        <div class="hd-rp__bar"><span class="hd-rp__k">Created in period</span><div class="hd-rp__track"><i style="width: {{ round(100 * $r['created_in_period'] / $rpPeriodMax) }}%"></i></div><b translate="no">{{ $r['created_in_period'] }}</b></div>
        <div class="hd-rp__bar"><span class="hd-rp__k">Resolved in period</span><div class="hd-rp__track"><i data-ok style="width: {{ round(100 * $r['resolved_in_period'] / $rpPeriodMax) }}%"></i></div><b translate="no">{{ $r['resolved_in_period'] }}</b></div>
        <div class="hd-rp__mttr"><span class="hd-rp__k">Mean time to resolve</span><strong>{{ $dur($r['mttr_minutes']) }}</strong><small>created to resolved</small></div>
    </section>

    <section class="hd-rp__rings" aria-label="SLA">
        @foreach ($rpRings as $ring)
            <div class="hd-ring" data-tone="{{ $ring['n'] > 0 ? 'warn' : 'ok' }}">
                <svg viewBox="0 0 100 100" width="104" height="104" aria-hidden="true">
                    <circle cx="50" cy="50" r="38" class="hd-ring__bg"/>
                    @if ($ring['pct'] !== null)<circle cx="50" cy="50" r="38" class="hd-ring__fg" style="stroke-dasharray: {{ round($rpCirc * $ring['pct'] / 100, 1) }} {{ round($rpCirc, 1) }}" transform="rotate(-90 50 50)"/>@endif
                </svg>
                <strong translate="no">{{ $ring['n'] }}</strong>
                <span class="hd-rp__k">{{ $ring['label'] }}</span>
            </div>
        @endforeach
    </section>

    <section class="hd-rp__status" aria-label="By status (all time)">
        <span class="hd-rp__k">By status (all time)</span>
        <div class="hd-rp__stack hd-rp__stack--status">
            @foreach ($rpStatus as $s)@if ($s['n'] > 0)<i data-s="{{ $s['key'] }}" style="flex-grow: {{ $s['n'] }}"></i>@endif @endforeach
        </div>
        <ul class="hd-rp__legend hd-rp__legend--cols">
            @foreach ($rpStatus as $s)<li data-s="{{ $s['key'] }}"><i aria-hidden="true"></i><span>{{ $T::statusLabel($s['key']) }}</span> <b translate="no">{{ $s['n'] }}</b></li>@endforeach
        </ul>
        <span class="hd-rp__k hd-rp__k--gap">Created in period by type</span>
        <ul class="hd-rp__chips">
            @foreach ($T::TYPES as $k => $l)<li><span>{{ $l }}</span> <b translate="no">{{ $r['by_type'][$k] ?? 0 }}</b></li>@endforeach
        </ul>
        <p class="hd-rp__src"><span>By source:</span> @forelse ($r['by_source'] as $src => $n){{ $T::sourceLabel($src) }} {{ $n }}@if (! $loop->last), @endif @empty<span>None yet</span>@endforelse</p>
    </section>

    <section class="hd-rp__tech" aria-label="By technician">
        <span class="hd-rp__k">By technician</span>
        <ul class="hd-rp__people">
            @forelse ($r['by_technician'] as $tech)
                <li>
                    <span class="hd-rp__who">@if (! empty($tech['unassigned']))<span>Unassigned</span>@else<span translate="no">{{ $tech['name'] }}</span>@endif</span>
                    <span class="hd-rp__load" title="{{ $tech['open'] }}"><i style="width: {{ round(100 * $tech['open'] / $rpTechMax) }}%"></i></span>
                    <span class="hd-rp__cell"><b translate="no">{{ $tech['open'] }}</b><small>Open tickets</small></span>
                    <span class="hd-rp__cell"><b translate="no">{{ $tech['resolved'] }}</b><small>Resolved in period</small></span>
                    <span class="hd-rp__cell"><b>{{ $dur($tech['mttr_minutes']) }}</b><small>Mean time to resolve</small></span>
                    <span class="hd-rp__cell" @if ($tech['breached'] > 0) data-tone="bad" @endif><b translate="no">{{ $tech['breached'] }}</b><small>Resolution SLA breached (all time)</small></span>
                </li>
            @empty
                <li class="hd-rp__none">No tickets yet.</li>
            @endforelse
        </ul>
    </section>
</div>
</div>

<style>
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp.mu-only { display: block !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-reports-classic] { display: none !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp { container-type: inline-size; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__grid { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 16px; font-family: var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__grid > section { position: relative; isolation: isolate; min-width: 0; display: grid; align-content: start; gap: 12px; padding: 22px 24px; border-radius: var(--lg-r-xl);
        background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); animation: hd-rp-in .6s var(--lg-spring) backwards; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__grid > section::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__open { grid-column: span 7; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__period { grid-column: span 5; animation-delay: .07s !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__rings { grid-column: span 4; animation-delay: .14s !important; grid-template-columns: 1fr 1fr; align-content: center !important; text-align: center; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__status { grid-column: span 8; animation-delay: .1s !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__tech { grid-column: span 12; animation-delay: .17s !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__k { font-size: 12px; font-weight: 650; letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__k--gap { margin-top: 10px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__big { font-size: clamp(64px, 9vw, 112px); line-height: .95; font-weight: 750; letter-spacing: -.05em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__stack { display: flex; gap: 3px; height: 16px; border-radius: 999px; overflow: hidden; background: rgba(255, 255, 255, .08); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__stack i { min-width: 8px; border-radius: 4px; background: #a1a1aa; transform-origin: left; animation: hd-rp-grow .9s var(--lg-spring) both; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp i:is([data-p="critical"], [data-s="cancelled"]) { background: var(--lg-bad); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp i[data-p="high"] { background: var(--lg-warn); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp i[data-p="medium"] { background: #d4d4d8; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp i[data-p="low"] { background: #71717a; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp i[data-s="new"] { background: #f4f4f5; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp i[data-s="open"] { background: #d4d4d8; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp i[data-s="pending"] { background: var(--lg-warn); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp i[data-s="resolved"] { background: var(--lg-ok); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp i[data-s="closed"] { background: #71717a; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp i[data-s="cancelled"] { background: #52525b; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__legend { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; font-size: 14px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__legend--cols li { flex-wrap: nowrap; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__legend--cols { grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__legend li { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__legend li > i { width: 10px; height: 10px; border-radius: 50%; flex: none; animation: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__legend small { color: var(--lg-text-3); font-size: 12.5px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__bar { display: grid; grid-template-columns: 1fr auto; align-items: center; gap: 6px 12px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__bar b { font-size: 24px; font-weight: 700; letter-spacing: -.02em; font-variant-numeric: tabular-nums; grid-row: 1 / span 2; grid-column: 2; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__track { height: 12px; border-radius: 999px; background: rgba(255, 255, 255, .08); overflow: hidden; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__track i { display: block; height: 100%; min-width: 4px; border-radius: 999px; background: #f4f4f5; transform-origin: left; animation: hd-rp-grow .9s var(--lg-spring) both; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__track i[data-ok] { background: var(--lg-ok); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__mttr { display: grid; gap: 2px; margin-top: 8px; padding-top: 14px; border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__mttr strong { font-size: 34px; font-weight: 700; letter-spacing: -.03em; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__mttr small, html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__cell small { color: var(--lg-text-3); font-size: 12px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-ring { position: relative; display: grid; justify-items: center; gap: 6px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-ring svg { overflow: visible; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-ring__bg { fill: none; stroke: rgba(255, 255, 255, .12); stroke-width: 9; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-ring__fg { fill: none; stroke: var(--lg-ok); stroke-width: 9; stroke-linecap: round; animation: hd-ring-draw 1.2s var(--lg-spring) both; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-ring[data-tone="warn"] .hd-ring__fg { stroke: var(--lg-warn); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-ring strong { position: absolute; top: 34px; font-size: 28px; font-weight: 700; letter-spacing: -.03em; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-ring .hd-rp__k { font-size: 11px; max-width: 12ch; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__chips { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__chips li { display: inline-flex; gap: 8px; padding: 6px 14px; border-radius: 999px; font-size: 13.5px; background: var(--lg-control); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__src { margin: 0; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__people { list-style: none; margin: 0; padding: 0; border-radius: var(--lg-r-md); overflow: hidden; background: rgba(255, 255, 255, .06); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__people li { display: grid; grid-template-columns: minmax(110px, 1.2fr) minmax(60px, 1fr) repeat(4, minmax(64px, auto)); align-items: center; gap: 10px 14px; padding: 12px 16px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__people li + li { border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__none { display: block !important; color: var(--lg-text-2); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__who { font-weight: 650; overflow-wrap: anywhere; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__load { height: 8px; border-radius: 999px; background: rgba(255, 255, 255, .1); overflow: hidden; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__load i { display: block; height: 100%; min-width: 3px; border-radius: 999px; background: #f4f4f5; animation: hd-rp-grow .9s var(--lg-spring) both; transform-origin: left; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__cell { display: grid; gap: 1px; justify-items: start; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__cell b { font-size: 16px; font-weight: 700; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__cell[data-tone="bad"] b { color: var(--lg-bad); }
    @keyframes hd-rp-in { from { opacity: 0; transform: translateY(16px) scale(.985); } to { opacity: 1; transform: none; } }
    @keyframes hd-rp-grow { from { transform: scaleX(0); } to { transform: scaleX(1); } }
    @keyframes hd-ring-draw { from { stroke-dasharray: 0 400; } }
    @container (max-width: 760px) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__grid > section { grid-column: 1 / -1 !important; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__rings { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @container (max-width: 640px) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__people li { grid-template-columns: 1fr 1fr; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__who, html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__load { grid-column: 1 / -1; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp *, html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-rp__grid > section { animation: none !important; }
    }
</style>
