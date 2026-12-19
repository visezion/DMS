{{--
    Modern view, Endpoint Intelligence: "The Cortex dial". One app for the whole workflow: a glass dial of eight stages (Detect, Investigate, Correlate,
    Explain, Decide, Act, Review, Control) with a sliding thumb that glides to the stage you are on, a large stage word with what the page is for and
    the next steps as capsules, and (for Autonomous Response) a second dial for its five sections. Below it every card, readout and table of the
    intelligence pages is restyled as liquid glass (rules at the end of this file; every one is scoped with :has(.mu-ei) so no other page changes).
    Included by the intelligence pages (smart-nav, the autonomous subnav and the device pages). It only links to pages the viewer may open
    (the same permissions as the sidebar); the classic workflow card it replaces stays in the page, hidden in the modern view (data-ei-classic).
--}}
@php
    $eiViewer = auth()->user();
    $eiCan = static fn (?string $p): bool => $eiViewer !== null && $p !== null && method_exists($eiViewer, 'hasPermission') && $eiViewer->hasPermission($p);

    // key => [label, stage word, route, permission, icon, what the page is for, next steps]
    $eiStages = [
        'health' => ['Fleet health', 'Detect', 'admin.intelligence.health', 'health.read', 'heart-pulse', 'Start here to see which devices need attention first and whether the telemetry is fresh enough to trust.'],
        'risk' => ['Risk', 'Investigate', 'admin.intelligence.risk', 'risk.read', 'shield-alert', 'Use risk to understand why an endpoint or the fleet is unsafe and which signals are driving priority.'],
        'incidents' => ['Incidents', 'Correlate', 'admin.intelligence.incidents', 'incidents.read', 'siren', 'Incidents group related signals into one narrative so the operator can follow the event from cause to response.'],
        'assistant' => ['Assistant', 'Explain', 'admin.intelligence.assistant', 'assistant.use', 'sparkles', 'Use the assistant when you want a faster explanation, likely causes, or safer next steps without reading every raw signal yourself.'],
        'approvals' => ['Approvals', 'Decide', 'admin.intelligence.approvals', 'remediation.approve', 'user-check', 'Approvals is the human checkpoint before higher-impact response actions are allowed to run.'],
        'remediation' => ['Remediation', 'Act', 'admin.intelligence.remediation', 'remediation.read', 'wrench', 'Remediation is where plans are validated, executed, and monitored until they succeed or require rollback.'],
        'actions' => ['Action history', 'Review', 'admin.intelligence.actions', 'remediation.read', 'history', 'Action history shows what the response actions did: which ran, which failed and which were rolled back.'],
        'autonomy' => ['Autonomy', 'Control', 'admin.intelligence.autonomy', 'autonomy.manage', 'sliders-horizontal', 'Autonomy defines how much the platform can do automatically and where human approval must still apply.'],
    ];
    $eiNext = [
        'health' => ['risk', 'assistant'], 'risk' => ['incidents', 'remediation'], 'incidents' => ['approvals', 'remediation'], 'assistant' => ['risk', 'remediation'],
        'approvals' => ['remediation', 'actions'], 'remediation' => ['actions', 'autonomy'], 'actions' => ['remediation', 'autonomy'], 'autonomy' => ['remediation', 'assistant'],
    ];
    $eiPatterns = [
        'health' => ['admin.intelligence.health*', 'admin.intelligence.telemetry*'], 'risk' => ['admin.intelligence.risk*', 'admin.intelligence.executive*'],
        'incidents' => ['admin.intelligence.incidents*'], 'assistant' => ['admin.intelligence.assistant*'], 'approvals' => ['admin.intelligence.approvals*'],
        'remediation' => ['admin.intelligence.remediation*'], 'actions' => ['admin.intelligence.actions*'],
        'autonomy' => ['admin.intelligence.autonomy*', 'admin.intelligence.autonomous*'],
    ];
    $eiKey = 'health';
    foreach ($eiPatterns as $k => $patterns) {
        foreach ($patterns as $pattern) {
            if (request()->routeIs($pattern)) {
                $eiKey = $k;
                break 2;
            }
        }
    }
    $eiKeys = array_keys($eiStages);
    $eiIndex = (int) array_search($eiKey, $eiKeys, true);
    $eiCur = $eiStages[$eiKey];
    // The Control stage opens Autonomy settings, or the autonomous decisions for a viewer who can only read those.
    $eiHref = function (string $k) use ($eiStages, $eiCan): ?string {
        [, , $route, $perm] = $eiStages[$k];
        if ($k === 'autonomy' && ! $eiCan($perm) && $eiCan('autonomous.read')) {
            return route('admin.intelligence.autonomous.decisions');
        }

        return $eiCan($perm) ? route($route) : null;
    };
    // Object pages (one device, one incident, one decision) keep the dial but show a compact stage line instead of the big word.
    $eiDetail = request()->routeIs('admin.intelligence.health.device', 'admin.intelligence.telemetry.device', 'admin.intelligence.executive', 'admin.intelligence.incidents.timeline', 'admin.intelligence.autonomous.decisions.show');
    $eiScore = request()->routeIs('admin.intelligence.health.device') && isset($health) && $health !== null && is_numeric($health->score ?? null) ? max(0, min(100, (int) round((float) $health->score))) : null;
    $eiAuto = request()->routeIs('admin.intelligence.autonomous*');
    $eiAutoItems = [
        ['admin.intelligence.autonomous.decisions', 'Decisions', 'gavel'],
        ['admin.intelligence.autonomous.policies', 'Policies', 'sliders-horizontal'],
        ['admin.intelligence.autonomous.mappings', 'Mappings', 'network'],
        ['admin.intelligence.autonomous.catalog', 'Catalog', 'boxes'],
        ['admin.intelligence.autonomous.simulate', 'Simulation', 'flask-conical'],
    ];
    $eiAutoIndex = 0;
    foreach ($eiAutoItems as $i => $item) {
        if (request()->routeIs($item[0].'*')) {
            $eiAutoIndex = $i;
        }
    }
@endphp

<section class="mu-only mu-ei" data-ei="{{ $eiKey }}" @if ($eiDetail) data-ei-detail @endif aria-label="Endpoint Intelligence">
    <nav class="mu-ei__dial mu-lg" aria-label="Endpoint Intelligence stages" style="--ei-n: {{ count($eiKeys) }}; --ei-i: {{ $eiIndex }}">
        <span class="mu-ei__thumb" aria-hidden="true"></span>
        @foreach ($eiKeys as $i => $k)
            @php $href = $eiHref($k); @endphp
            @if ($href !== null)
                <a class="mu-ei__seg" href="{{ $href }}" data-ei-stage="{{ $k }}" @if ($k === $eiKey) aria-current="page" @endif>
                    <x-icon :name="$eiStages[$k][4]" :size="18" />
                    <b>{{ $eiStages[$k][0] }}</b>
                    <small>{{ $eiStages[$k][1] }}</small>
                </a>
            @else
                <span class="mu-ei__seg is-locked" data-ei-stage="{{ $k }}" aria-disabled="true" title="You do not have access to this stage.">
                    <x-icon :name="$eiStages[$k][4]" :size="18" />
                    <b>{{ $eiStages[$k][0] }}</b>
                    <small>{{ $eiStages[$k][1] }}</small>
                </span>
            @endif
        @endforeach
    </nav>

    <div class="mu-ei__lede" @if ($eiDetail) data-compact @endif>
        <p class="mu-ei__step"><span>Stage</span> <span translate="no">{{ $eiIndex + 1 }}</span> <span>of</span> <span translate="no">{{ count($eiKeys) }}</span></p>
        <h2 class="mu-ei__word">{{ $eiCur[1] }}</h2>
        @if ($eiScore !== null)
            <div class="mu-ei__gauge" role="img" aria-label="Health Score {{ $eiScore }}" style="--ei-score: {{ $eiScore }}">
                <svg viewBox="0 0 80 80" width="76" height="76" aria-hidden="true"><circle cx="40" cy="40" r="34" fill="none" stroke="currentColor" stroke-opacity=".16" stroke-width="7"/><circle class="mu-ei__gauge-arc" cx="40" cy="40" r="34" fill="none" stroke="currentColor" stroke-width="7" stroke-linecap="round" pathLength="100" stroke-dasharray="100" stroke-dashoffset="{{ 100 - $eiScore }}" transform="rotate(-90 40 40)"/></svg>
                <b>{{ $eiScore }}</b>
            </div>
        @else
            <p class="mu-ei__msg">{{ $eiCur[5] }}</p>
        @endif
        <div class="mu-ei__next">
            @foreach ($eiNext[$eiKey] as $nk)
                @php $nHref = $eiHref($nk); @endphp
                @if ($nHref !== null)
                    <a class="mu-ei__cap" href="{{ $nHref }}"><x-icon :name="$eiStages[$nk][4]" :size="15" /><span>{{ $eiStages[$nk][0] }}</span></a>
                @endif
            @endforeach
        </div>
    </div>

    @if ($eiAuto)
        <nav class="mu-ei__sub mu-lg" aria-label="Autonomous Response sections" style="--ei-n: {{ count($eiAutoItems) }}; --ei-i: {{ $eiAutoIndex }}">
            <span class="mu-ei__thumb" aria-hidden="true"></span>
            @foreach ($eiAutoItems as $i => [$route, $label, $icon])
                @if ($eiCan('autonomous.read'))
                    <a class="mu-ei__seg" href="{{ route($route) }}" @if ($i === $eiAutoIndex) aria-current="page" @endif><x-icon :name="$icon" :size="16" /><b>{{ $label }}</b></a>
                @endif
            @endforeach
        </nav>
    @endif
</section>

<style>
    html[data-ui="modern"] [data-ei-classic], html[data-ui="modern"] body:has(.mu-ei) [data-ei-nav] { display: none !important; }

    /* ---- The dial ---- */
    html[data-ui="modern"] .mu-only.mu-ei { display: grid; gap: 18px; margin-bottom: 20px; font-family: var(--lg-font); }
    html[data-ui="modern"] .mu-ei__dial, html[data-ui="modern"] .mu-ei__sub { position: relative; display: grid; grid-template-columns: repeat(var(--ei-n), minmax(92px, 1fr)); padding: 5px; border-radius: 999px; overflow-x: auto; scrollbar-width: none; background: var(--lg-fill), rgba(10, 10, 14, .58); }
    html[data-ui="modern"] .mu-ei__dial::-webkit-scrollbar, html[data-ui="modern"] .mu-ei__sub::-webkit-scrollbar { display: none; }
    html[data-ui="modern"] .mu-ei__sub { width: max-content; max-width: 100%; justify-self: start; grid-template-columns: repeat(var(--ei-n), minmax(110px, 1fr)); }
    html[data-ui="modern"] .mu-ei__thumb { position: absolute; z-index: 0; top: 5px; bottom: 5px; left: 5px; width: calc((100% - 10px) / var(--ei-n)); border-radius: 999px; background: var(--lg-control-on); box-shadow: 0 6px 18px rgba(0, 0, 0, .35), inset 0 1px 0 #fff;
        transform: translateX(calc(var(--ei-i) * 100%)); animation: mu-ei-glide .9s var(--lg-spring) both; }
    @keyframes mu-ei-glide { from { transform: translateX(0); opacity: .6; } to { transform: translateX(calc(var(--ei-i) * 100%)); opacity: 1; } }
    html[data-ui="modern"] .mu-ei__seg { position: relative; z-index: 1; display: grid; justify-items: center; align-content: center; gap: 1px; padding: 9px 6px 8px; border-radius: 999px; color: var(--lg-text-2); text-decoration: none; text-align: center; min-width: 0;
        transition: color .25s var(--lg-spring), transform .2s var(--lg-spring); }
    html[data-ui="modern"] .mu-ei__seg b { font-size: .8rem; font-weight: 600; letter-spacing: -.01em; white-space: nowrap; }
    html[data-ui="modern"] .mu-ei__seg small { font-size: .66rem; letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-ei__sub .mu-ei__seg { grid-auto-flow: column; justify-content: center; gap: 7px; padding: 8px 14px; }
    html[data-ui="modern"] a.mu-ei__seg:hover { color: var(--lg-text); }
    html[data-ui="modern"] a.mu-ei__seg:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-ei__seg[aria-current="page"], html[data-ui="modern"] .mu-ei__seg[aria-current="page"] small { color: var(--lg-on-light); }
    html[data-ui="modern"] .mu-ei__seg.is-locked { opacity: .38; cursor: not-allowed; }
    html[data-ui="modern"] a.mu-ei__seg:focus-visible, html[data-ui="modern"] a.mu-ei__cap:focus-visible { outline: 2px solid #f5f5f7; outline-offset: 2px; }

    /* ---- The stage word ---- */
    html[data-ui="modern"] .mu-ei__lede { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; grid-template-areas: "step msg next" "word msg next"; column-gap: 28px; align-items: center; padding: 4px 8px; animation: mu-ei-rise .7s var(--lg-spring) .12s backwards; }
    html[data-ui="modern"] .mu-ei__step { grid-area: step; font-size: .72rem; letter-spacing: .14em; text-transform: uppercase; color: var(--lg-text-3); align-self: end; }
    html[data-ui="modern"] .mu-ei__word { grid-area: word; margin: 0; font-size: clamp(2.2rem, 4.4vw, 3.4rem); line-height: 1; font-weight: 800; letter-spacing: -.045em; color: var(--lg-text); align-self: start; }
    html[data-ui="modern"] .mu-ei__msg { grid-area: msg; margin: 0; max-width: 62ch; font-size: .95rem; line-height: 1.5; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-ei__next { grid-area: next; display: flex; flex-wrap: wrap; gap: 8px; justify-content: flex-end; }
    html[data-ui="modern"] a.mu-ei__cap { display: inline-flex; align-items: center; gap: 7px; padding: 9px 16px; border-radius: 999px; font-size: .84rem; font-weight: 600; text-decoration: none; color: var(--lg-text);
        background: var(--lg-control); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge); transition: transform .2s var(--lg-spring), background .2s; }
    html[data-ui="modern"] a.mu-ei__cap:hover { background: rgba(255, 255, 255, .24); }
    html[data-ui="modern"] a.mu-ei__cap:active { transform: scale(.97); }
    @keyframes mu-ei-rise { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }

    /* ---- The pages under the dial: readouts, cards, rows (only where the dial is present) ---- */
    html[data-ui="modern"] body:has(.mu-ei) .ds-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 0; padding: 6px; border-radius: var(--lg-r-xl); overflow: hidden;
        background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); animation: mu-ei-rise .6s var(--lg-spring) .2s backwards; }
    html[data-ui="modern"] body:has(.mu-ei) .ds-stats > .ds-stat, html[data-ui="modern"] body:has(.mu-ei) .ds-stats > .contents > .ds-stat { background: transparent !important; border: 0 !important; box-shadow: none !important; padding: 16px 20px; position: relative; }
    html[data-ui="modern"] body:has(.mu-ei) .ds-stats > .ds-stat + .ds-stat::before, html[data-ui="modern"] body:has(.mu-ei) .ds-stats > .contents + .contents > .ds-stat::before { content: ""; position: absolute; left: 0; top: 18px; bottom: 18px; width: 1px; background: var(--lg-sep); }
    html[data-ui="modern"] body:has(.mu-ei) .ds-stat::after { display: none; }
    html[data-ui="modern"] body:has(.mu-ei) .ds-stat__label { font-size: .72rem; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); font-family: var(--lg-font); }
    html[data-ui="modern"] body:has(.mu-ei) .ds-stat__value { margin-top: 6px; font-family: var(--lg-font); font-size: clamp(1.7rem, 2.6vw, 2.3rem); font-weight: 700; letter-spacing: -.04em; line-height: 1.05; color: var(--lg-text); font-variant-numeric: tabular-nums; word-break: break-word; }
    html[data-ui="modern"] body:has(.mu-ei) .ds-stat__hint { color: var(--lg-text-3); font-size: .78rem; }
    html[data-ui="modern"] body:has(.mu-ei) .ds-stat[data-tone="success"] .ds-stat__value::after, html[data-ui="modern"] body:has(.mu-ei) .ds-stat[data-tone="warning"] .ds-stat__value::after, html[data-ui="modern"] body:has(.mu-ei) .ds-stat[data-tone="danger"] .ds-stat__value::after
        { content: ""; display: inline-block; width: 9px; height: 9px; margin-left: 10px; border-radius: 50%; vertical-align: middle; background: var(--lg-warn); animation: mu-ei-pulse 2.4s ease-in-out infinite; }
    html[data-ui="modern"] body:has(.mu-ei) .ds-stat[data-tone="success"] .ds-stat__value::after { background: var(--lg-ok); }
    html[data-ui="modern"] body:has(.mu-ei) .ds-stat[data-tone="danger"] .ds-stat__value::after { background: var(--lg-bad); }
    @keyframes mu-ei-pulse { 0%, 100% { box-shadow: 0 0 0 0 rgba(255, 255, 255, .0); opacity: 1; } 50% { box-shadow: 0 0 0 6px rgba(255, 255, 255, .08); opacity: .7; } }

    html[data-ui="modern"] body:has(.mu-ei) .endpoint-intelligence-shell > .ds-card, html[data-ui="modern"] body:has(.mu-ei) main .ds-card:not(.ds-card .ds-card) { border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] body:has(.mu-ei) .ds-card__header { padding-bottom: 12px; }
    html[data-ui="modern"] body:has(.mu-ei) .ds-card__title { font-family: var(--lg-font); font-size: 1.05rem; font-weight: 700; letter-spacing: -.02em; }
    html[data-ui="modern"] body:has(.mu-ei) .ds-card__desc { color: var(--lg-text-3); }
    html[data-ui="modern"] body:has(.mu-ei) .ds-table thead th { font-size: .7rem; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); font-weight: 600; }
    html[data-ui="modern"] body:has(.mu-ei) .ds-table tbody tr { transition: background .2s; }
    html[data-ui="modern"] body:has(.mu-ei) .ds-table tbody tr:hover { background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] body:has(.mu-ei) .ds-timeline { border-left-color: var(--lg-sep); }
    html[data-ui="modern"] body:has(.mu-ei) pre { border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .35); border: 1px solid var(--lg-sep); padding: 12px 14px; }


    /* Forms: a label sits above its control, controls fill the field (policies, mappings, simulation, autonomy). */
    html[data-ui="modern"] body:has(.mu-ei) form .ds-label { display: block; margin-bottom: 6px; font-size: .78rem; font-weight: 600; letter-spacing: .02em; color: var(--lg-text-2); }
    html[data-ui="modern"] body:has(.mu-ei) form :is(.ds-select, .ds-input, .ds-textarea):not([type="checkbox"], [type="radio"]) { width: 100%; max-width: 100%; box-sizing: border-box; }
    html[data-ui="modern"] body:has(.mu-ei) form select[multiple] { padding: 8px; border-radius: var(--lg-r-md); }

    /* Object pages: a compact stage line, optional score gauge. */
    html[data-ui="modern"] .mu-ei__lede[data-compact] { grid-template-columns: auto auto minmax(0, 1fr) auto; grid-template-areas: "step word msg next"; column-gap: 14px; padding: 0 8px; }
    html[data-ui="modern"] .mu-ei__lede[data-compact] .mu-ei__word { font-size: 1.25rem; letter-spacing: -.03em; align-self: center; }
    html[data-ui="modern"] .mu-ei__lede[data-compact] .mu-ei__step { align-self: center; }
    html[data-ui="modern"] .mu-ei__gauge { grid-area: msg; justify-self: end; position: relative; display: grid; place-items: center; color: var(--lg-text); }
    html[data-ui="modern"] .mu-ei__gauge b { position: absolute; font-size: 1.4rem; font-weight: 700; letter-spacing: -.04em; }
    html[data-ui="modern"] .mu-ei__gauge-arc { animation: mu-ei-gauge 1.3s var(--lg-spring) .3s both; }
    @keyframes mu-ei-gauge { from { stroke-dashoffset: 100; } }
    html[data-ui="modern"] body:has(.mu-ei) section:has(> .ds-card[data-ei-classic]) { grid-template-columns: minmax(0, 1fr) !important; }

    @media (max-width: 820px) {
        html[data-ui="modern"] .mu-ei__lede, html[data-ui="modern"] .mu-ei__lede[data-compact] { grid-template-columns: minmax(0, 1fr); grid-template-areas: "step" "word" "msg" "next"; row-gap: 8px; }
        html[data-ui="modern"] .mu-ei__gauge { justify-self: start; }
        html[data-ui="modern"] .mu-ei__next { justify-content: flex-start; }
        html[data-ui="modern"] .mu-ei__dial { grid-template-columns: repeat(var(--ei-n), 96px); }
        html[data-ui="modern"] .mu-ei__dial .mu-ei__thumb { width: 96px; transform: translateX(calc(var(--ei-i) * 96px)); animation-name: mu-ei-glide-px; }
        html[data-ui="modern"] .mu-ei__sub { grid-template-columns: repeat(var(--ei-n), 118px); }
        html[data-ui="modern"] .mu-ei__sub .mu-ei__thumb { width: 118px; transform: translateX(calc(var(--ei-i) * 118px)); animation-name: mu-ei-glide-px-sub; }
    }
    @keyframes mu-ei-glide-px { from { transform: translateX(0); opacity: .6; } to { transform: translateX(calc(var(--ei-i) * 96px)); opacity: 1; } }
    @keyframes mu-ei-glide-px-sub { from { transform: translateX(0); opacity: .6; } to { transform: translateX(calc(var(--ei-i) * 118px)); opacity: 1; } }
    @media (max-width: 820px) {
        html[data-ui="modern"] body:has(.mu-ei) .ds-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-ei__thumb, html[data-ui="modern"] .mu-ei__lede, html[data-ui="modern"] .mu-ei__gauge-arc, html[data-ui="modern"] body:has(.mu-ei) .ds-stats, html[data-ui="modern"] body:has(.mu-ei) .ds-stat__value::after { animation: none !important; }
        html[data-ui="modern"] .mu-ei__seg, html[data-ui="modern"] a.mu-ei__cap { transition: none; }
    }
</style>
<script>
    // On a narrow screen the dials scroll sideways: bring the current stage into view.
    document.querySelectorAll('.mu-ei__dial [aria-current], .mu-ei__sub [aria-current]').forEach(function (el) {
        var box = el.parentElement;
        if (box && box.scrollWidth > box.clientWidth) { box.scrollLeft = el.offsetLeft - (box.clientWidth - el.offsetWidth) / 2; }
    });
</script>
