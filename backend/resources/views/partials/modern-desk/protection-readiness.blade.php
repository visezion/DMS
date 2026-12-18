{{--
    Modern view, Protection > Native readiness: the "Pre-flight checklist". Included by admin/protection/readiness.blade.php with $criteria and $met.
    A ring counts the criteria met, then every criterion is a row of an inset list with a check or an open circle and its evidence line.
    The experimental wording is kept. Shown only in the modern view (.mu-only); the classic summary box and list are hidden there.
--}}
@php
    $muTotal = max(1, count($criteria));
    $muDone = (int) $met === count($criteria) && count($criteria) > 0;
    $muShare = round((int) $met / $muTotal * 100, 2);
@endphp

<section class="mu-only mu-rd" data-mu-desk="protection-readiness" aria-label="Pre-flight checklist">
    <div class="mu-rd-hero mu-lg" data-readiness-summary-modern data-done="{{ $muDone ? 1 : 0 }}">
        <div class="mu-rd-ring" role="img" aria-label="{{ $met }} / {{ count($criteria) }}">
            <svg viewBox="0 0 120 120" aria-hidden="true">
                <circle class="mu-rd-track" cx="60" cy="60" r="52" />
                <circle class="mu-rd-arc" cx="60" cy="60" r="52" pathLength="100" stroke-dasharray="{{ $muShare }} 100" />
            </svg>
            <span><b translate="no">{{ $met }}</b><small translate="no">/ {{ count($criteria) }}</small></span>
        </div>
        <div class="mu-rd-text">
            <h2>{{ $muDone ? 'Every criterion holds' : 'Still experimental' }}</h2>
            <p>{{ $muDone ? 'Review the evidence, then decide whether to remove the "experimental" label.' : 'DMS Native Protection stays experimental. Test on spare lab PCs with a full disk backup until every line below holds.' }}</p>
        </div>
    </div>

    <ol class="mu-rd-list mu-lg">
        @foreach ($criteria as $c)
            <li class="mu-rd-row" data-readiness-criterion-modern="{{ $c['key'] }}" data-ok="{{ $c['ok'] ? '1' : '0' }}" style="--mu-i: {{ $loop->index }}">
                <span class="mu-rd-mark" aria-hidden="true">@if ($c['ok'])<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>@endif</span>
                <div class="mu-rd-body"><strong>{{ $c['label'] }}</strong><small>{{ $c['evidence'] }}</small></div>
                <span class="mu-rd-state">{{ $c['ok'] ? 'Met' : 'Not yet' }}</span>
            </li>
        @endforeach
    </ol>
</section>

<style>
    html[data-ui="modern"] [data-x-classic-rd] { display: none !important; }
    html[data-ui="modern"] .mu-only.mu-rd { display: grid !important; grid-template-columns: minmax(0, 1fr); gap: 16px; font-family: var(--lg-font); }
    html[data-ui="modern"] .mu-rd-hero { display: grid; grid-template-columns: 132px minmax(0, 1fr); gap: 26px; align-items: center; padding: 26px 30px; border-radius: var(--lg-r-xl); animation: mu-rd-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mu-rd-ring { position: relative; width: 132px; height: 132px; display: grid; place-items: center; }
    html[data-ui="modern"] .mu-rd-ring svg { position: absolute; inset: 0; width: 100%; height: 100%; transform: rotate(-90deg); }
    html[data-ui="modern"] .mu-rd-track { fill: none; stroke: rgba(255, 255, 255, .12); stroke-width: 9; }
    html[data-ui="modern"] .mu-rd-arc { fill: none; stroke: var(--lg-warn); stroke-width: 9; stroke-linecap: round; animation: mu-rd-draw 1.3s var(--lg-spring) .2s both; }
    html[data-ui="modern"] .mu-rd-hero[data-done="1"] .mu-rd-arc { stroke: var(--lg-ok); }
    html[data-ui="modern"] .mu-rd-ring span { display: grid; justify-items: center; line-height: 1; }
    html[data-ui="modern"] .mu-rd-ring b { font-size: 2.3rem; font-weight: 700; letter-spacing: -.04em; }
    html[data-ui="modern"] .mu-rd-ring small { margin-top: 4px; font-size: 13px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-rd-text h2 { margin: 0 0 6px; font-size: clamp(1.5rem, 3vw, 2.1rem); font-weight: 700; letter-spacing: -.03em; }
    html[data-ui="modern"] .mu-rd-text p { margin: 0; max-width: 60ch; font-size: 15px; line-height: 1.5; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-rd-list { list-style: none; margin: 0; padding: 6px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .mu-rd-row { display: grid; grid-template-columns: 30px minmax(0, 1fr) auto; gap: 14px; align-items: center; padding: 14px 16px; border-radius: var(--lg-r-md); animation: mu-rd-rise .5s var(--lg-spring) backwards; animation-delay: calc(120ms + var(--mu-i, 0) * 55ms); transition: background .2s; }
    html[data-ui="modern"] .mu-rd-row:hover { background: rgba(255, 255, 255, .07); }
    html[data-ui="modern"] .mu-rd-row + .mu-rd-row { box-shadow: 0 -1px 0 var(--lg-sep); }
    html[data-ui="modern"] .mu-rd-mark { display: grid; place-items: center; width: 28px; height: 28px; border-radius: 50%; border: 2px solid rgba(255, 255, 255, .3); color: transparent; }
    html[data-ui="modern"] .mu-rd-row[data-ok="1"] .mu-rd-mark { border-color: transparent; background: var(--lg-ok); color: #052e1a; }
    html[data-ui="modern"] .mu-rd-mark svg { width: 16px; height: 16px; }
    html[data-ui="modern"] .mu-rd-body { min-width: 0; display: grid; gap: 2px; }
    html[data-ui="modern"] .mu-rd-body strong { font-size: 15px; font-weight: 600; color: var(--lg-text); }
    html[data-ui="modern"] .mu-rd-body small { font-size: 13px; line-height: 1.4; color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-rd-state { font-size: 12px; font-weight: 600; padding: 4px 12px; border-radius: 999px; color: var(--lg-warn); background: rgba(251, 191, 36, .14); white-space: nowrap; }
    html[data-ui="modern"] .mu-rd-row[data-ok="1"] .mu-rd-state { color: var(--lg-ok); background: rgba(52, 211, 153, .14); }
    @keyframes mu-rd-rise { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }
    @keyframes mu-rd-draw { from { stroke-dasharray: 0 100; } }
    @media (max-width: 640px) {
        html[data-ui="modern"] .mu-rd-hero { grid-template-columns: minmax(0, 1fr); justify-items: start; padding: 20px 16px; gap: 16px; }
        html[data-ui="modern"] .mu-rd-row { grid-template-columns: 28px minmax(0, 1fr); }
        html[data-ui="modern"] .mu-rd-state { grid-column: 2; justify-self: start; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-rd, html[data-ui="modern"] .mu-rd * { animation: none !important; transition: none !important; }
    }
</style>
