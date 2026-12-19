{{--
    Modern view, Windows sign-in > Authentication activity: a live "Console" app. A success ring and a drawing line chart on top, a pill
    filter bar (the same GET form and field names as the classic page), and the attempts as a timeline stream. Reads the page's own data
    ($stats, $rows, $filters, $filterErrors, $devices, $canDevices, $successResults). Shown only in the modern view (.mu-only).
--}}
@php
    $muSeries = array_values($stats['series']);
    $muN = max(1, count($muSeries));
    $muW = 720; $muH = 150;
    $muMax = max(1, collect($muSeries)->map(fn ($p) => $p['ok'] + $p['failed'])->max() ?? 1);
    $muPt = function (int $i, int $v) use ($muN, $muW, $muH, $muMax): string {
        $x = $muN > 1 ? round($i * ($muW / ($muN - 1)), 1) : round($muW / 2, 1);
        $y = round($muH - ($v / $muMax) * ($muH - 8) - 2, 1);

        return $x.','.$y;
    };
    $muTotalLine = implode(' ', array_map(fn ($p, $i) => $muPt($i, $p['ok'] + $p['failed']), $muSeries, array_keys($muSeries)));
    $muFailLine = implode(' ', array_map(fn ($p, $i) => $muPt($i, $p['failed']), $muSeries, array_keys($muSeries)));
    $muOk = (int) $stats['successful']; $muBad = (int) $stats['failed']; $muAll = $muOk + $muBad;
    $muRate = $muAll > 0 ? round($muOk / $muAll * 100) : null;
    $muCirc = 2 * M_PI * 52;
    $muFmt = fn (?int $ms) => $ms === null ? '-' : $ms.' ms';
    $muWin = ['1h' => 'Last hour', '24h' => 'Last 24 hours', '7d' => 'Last 7 days', '30d' => 'Last 30 days'];
@endphp

<section class="mu-only mud mud-act" data-mu-desk="logon-activity" aria-label="Authentication activity">
    <header class="mud-head">
        <div>
            <p class="mud-eyebrow">Windows sign-in</p>
            <h1 class="mud-title">Authentication activity</h1>
            <p class="mud-sub">Windows sign-ins, successes and failures</p>
        </div>
    </header>

    @if (! empty($filterErrors))
        <div class="mud-act-warn mu-lg mud-glass" role="alert">
            @foreach ($filterErrors as $filterError)<p>{{ $filterError }}</p>@endforeach
        </div>
    @endif

    <div class="mud-act-top">
        <div class="mu-lg mud-glass mud-glass--xl mud-act-ring mud-rise" style="--i:0">
            <svg viewBox="0 0 130 130" role="img" aria-label="Success rate">
                <circle cx="65" cy="65" r="52" class="mud-act-ring__bg" />
                <circle cx="65" cy="65" r="52" class="mud-act-ring__fg" stroke-dasharray="{{ $muCirc }}" style="--len: {{ $muCirc }}; --off: {{ $muRate === null ? $muCirc : round($muCirc * (1 - $muRate / 100), 1) }}" transform="rotate(-90 65 65)" />
                <text x="65" y="63" text-anchor="middle" class="mud-act-ring__n">{{ $muRate === null ? '-' : $muRate.'%' }}</text>
                <text x="65" y="82" text-anchor="middle" class="mud-act-ring__l">Successful</text>
            </svg>
            <dl class="mud-act-counts">
                <div data-mu-kpi="successful"><dt><span class="mud-chip" data-tone="success">Successful</span></dt><dd>{{ $muOk }}</dd></div>
                <div data-mu-kpi="failed"><dt><span class="mud-chip" data-tone="{{ $muBad > 0 ? 'danger' : 'success' }}">Failed</span></dt><dd>{{ $muBad }}</dd></div>
            </dl>
        </div>

        <div class="mu-lg mud-glass mud-glass--xl mud-act-chart mud-rise" style="--i:1">
            <div class="mud-act-chart__head">
                <h2>{{ $stats['hourly'] ? 'Sign-ins per hour' : 'Sign-ins per day' }}</h2>
                <span class="mud-hint">Successful (accent) and failed (red) sign-ins.</span>
            </div>
            <svg viewBox="0 0 {{ $muW }} {{ $muH + 20 }}" role="img" aria-label="Sign-ins over time" preserveAspectRatio="none" class="mud-act-chart__svg">
                <line x1="0" y1="{{ $muH }}" x2="{{ $muW }}" y2="{{ $muH }}" class="mud-act-axis" />
                @if (count($muSeries) > 0)
                    <polyline points="{{ $muTotalLine }}" class="mud-act-line" pathLength="1" />
                    <polyline points="{{ $muFailLine }}" class="mud-act-line mud-act-line--bad" pathLength="1" />
                @endif
                <text x="2" y="{{ $muH + 15 }}" class="mud-act-t">{{ $muSeries[0]['label'] ?? '' }}</text>
                <text x="{{ $muW - 2 }}" y="{{ $muH + 15 }}" text-anchor="end" class="mud-act-t">{{ $muSeries[count($muSeries) - 1]['label'] ?? '' }}</text>
                <text x="{{ $muW - 2 }}" y="11" text-anchor="end" class="mud-act-t">max {{ $muMax }}</text>
            </svg>
            <div class="mud-act-lat">
                <span data-mu-kpi="avg"><small>Average latency</small><b>{{ $muFmt($stats['avg_latency_ms']) }}</b></span>
                <span data-mu-kpi="p95"><small>95th percentile latency</small><b>{{ $muFmt($stats['p95_latency_ms']) }}</b></span>
            </div>
        </div>
    </div>

    <form method="GET" action="{{ route('admin.identity.logon.activity') }}" class="mu-lg mud-glass mud-act-bar mud-rise" style="--i:2" role="search">
        <div class="mud-seg" role="radiogroup" aria-label="Time window">
            @foreach ($muWin as $k => $label)
                <label class="mud-act-opt {{ $filters['window'] === $k ? 'is-on' : '' }}"><input type="radio" name="window" value="{{ $k }}" @checked($filters['window'] === $k)><span>{{ $label }}</span></label>
            @endforeach
        </div>
        <label class="mud-field"><span>Result</span>
            <select name="result"><option value="">All</option><option value="success" @selected(($filters['result'] ?? '') === 'success')>Successful</option><option value="failed" @selected(($filters['result'] ?? '') === 'failed')>Failed</option></select></label>
        <label class="mud-field"><span>User</span><input name="user" value="{{ $filters['user'] ?? '' }}" maxlength="190"></label>
        <label class="mud-field"><span>Computer</span><input name="computer" value="{{ $filters['computer'] ?? '' }}" maxlength="190"></label>
        <label class="mud-field"><span>From (optional)</span><input type="datetime-local" name="from" value="{{ is_string(request()->query('from')) ? request()->query('from') : '' }}"></label>
        <label class="mud-field"><span>To (optional)</span><input type="datetime-local" name="to" value="{{ is_string(request()->query('to')) ? request()->query('to') : '' }}"></label>
        <button type="submit" class="mud-btn mud-btn--primary"><x-icon name="search" :size="16" /> <span>Apply</span></button>
    </form>

    <div class="mu-lg mud-glass mud-glass--flush mud-rise" style="--i:3">
        <h2 class="mud-act-h"><x-icon name="list-checks" :size="18" /> <span>Sign-in attempts</span></h2>
        @if ($rows->count() === 0)
            <div class="mud-empty"><x-icon name="activity" :size="32" /><h3>No sign-in attempts in this period.</h3><p>Try a longer time window or clear the filters.</p></div>
        @else
            <ol class="mud-act-stream" data-mu-activity-stream>
                @foreach ($rows as $i => $e)
                    @php $muGood = in_array($e->result, $successResults, true); @endphp
                    <li style="--i: {{ min($i, 14) }}" class="mud-act-ev">
                        <span class="mud-act-dot" data-tone="{{ $muGood ? 'success' : 'danger' }}" aria-hidden="true"></span>
                        <time class="mud-act-time" translate="no">{{ $e->at->format('Y-m-d H:i:s') }}</time>
                        <div class="mud-act-who">
                            <strong translate="no">{{ $e->username }}</strong>
                            <small>
                                @if ($e->device_id && $canDevices)<a href="{{ route('admin.devices.show', $e->device_id) }}" translate="no">{{ $e->computer ?: ($devices[$e->device_id] ?? $e->device_id) }}</a>@else<span translate="no">{{ $e->computer ?: '-' }}</span>@endif
                                <span class="mud-act-op">{{ str_replace('_', ' ', $e->op) }}</span>
                                @if ($e->reason)<span class="mud-act-reason" translate="no">{{ $e->reason }}</span>@endif
                            </small>
                        </div>
                        <span class="mud-chip" data-tone="{{ $muGood ? 'success' : 'danger' }}">{{ str_replace('_', ' ', $e->result) }}</span>
                        <span class="mud-act-ms" translate="no">{{ $e->latency_ms !== null ? $e->latency_ms.' ms' : '-' }}</span>
                    </li>
                @endforeach
            </ol>
        @endif
        <div class="mud-pager">{{ $rows->links() }}</div>
    </div>
</section>

<style>
    html[data-ui="modern"] .mud-act-top { display: grid; grid-template-columns: minmax(280px, 380px) minmax(0, 1fr); gap: 16px; margin-bottom: 16px; }
    html[data-ui="modern"] .mud-act-ring { display: grid; grid-template-columns: 150px 1fr; align-items: center; gap: 18px; }
    html[data-ui="modern"] .mud-act-ring svg { width: 150px; height: 150px; }
    html[data-ui="modern"] .mud-act-ring__bg { fill: none; stroke: rgba(255, 255, 255, .14); stroke-width: 10; }
    html[data-ui="modern"] .mud-act-ring__fg { fill: none; stroke: #f5f5f7; stroke-width: 10; stroke-linecap: round; stroke-dashoffset: var(--len); animation: mud-act-ring 1.2s var(--lg-spring) .2s forwards; }
    @keyframes mud-act-ring { to { stroke-dashoffset: var(--off); } }
    html[data-ui="modern"] .mud-act-ring__n { fill: #f5f5f7; font: 750 26px var(--lg-font); letter-spacing: -.03em; }
    html[data-ui="modern"] .mud-act-ring__l { fill: rgba(235, 235, 245, .72); font: 600 10px var(--lg-font); }
    html[data-ui="modern"] .mud-act-counts { margin: 0; display: grid; gap: 14px; }
    html[data-ui="modern"] .mud-act-counts dt { margin: 0 0 4px; }
    html[data-ui="modern"] .mud-act-counts dd { margin: 0; font: 750 34px/1 var(--lg-font); letter-spacing: -.03em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mud-act-chart__head { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 6px; margin-bottom: 8px; }
    html[data-ui="modern"] .mud-act-chart__head h2 { font-size: 17px; font-weight: 650; }
    html[data-ui="modern"] .mud-act-chart__svg { width: 100%; height: 170px; display: block; overflow: visible; }
    html[data-ui="modern"] .mud-act-axis { stroke: rgba(255, 255, 255, .22); stroke-width: 1; }
    html[data-ui="modern"] .mud-act-line { fill: none; stroke: #f5f5f7; stroke-width: 2.5; stroke-linejoin: round; stroke-linecap: round; vector-effect: non-scaling-stroke; stroke-dasharray: 1; stroke-dashoffset: 1; animation: mud-draw 1.6s var(--lg-spring) .3s forwards; }
    html[data-ui="modern"] .mud-act-line--bad { stroke: #fb7185; animation-delay: .6s; }
    html[data-ui="modern"] .mud-act-t { fill: rgba(235, 235, 245, .64); font: 500 11px var(--lg-font); }
    html[data-ui="modern"] .mud-act-lat { display: flex; flex-wrap: wrap; gap: 24px; margin-top: 10px; }
    html[data-ui="modern"] .mud-act-lat span { display: grid; gap: 2px; }
    html[data-ui="modern"] .mud-act-lat small { font-size: 12px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mud-act-lat b { font: 700 20px var(--lg-font); letter-spacing: -.02em; }

    html[data-ui="modern"] .mud-act-bar { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 12px; margin-bottom: 16px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .mud-act-bar .mud-field { flex: 1 1 150px; min-width: 130px; }
    html[data-ui="modern"] .mud-act-opt { position: relative; padding: 7px 14px; border-radius: 999px; font: 600 13px/1.1 var(--lg-font); color: var(--lg-text-2); cursor: pointer; transition: background-color .25s var(--lg-spring); }
    html[data-ui="modern"] .mud-act-opt input { position: absolute; opacity: 0; inset: 0; margin: 0; cursor: pointer; }
    html[data-ui="modern"] .mud-act-opt.is-on, html[data-ui="modern"] .mud-act-opt:has(input:checked) { background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .mud-act-opt:has(input:focus-visible) { outline: 2px solid #f5f5f7; outline-offset: 2px; }
    html[data-ui="modern"] .mud-act-warn { margin-bottom: 14px; padding: 12px 18px; border-radius: var(--lg-r-md); border-color: rgba(251, 191, 36, .5); }

    html[data-ui="modern"] .mud-act-h { display: flex; align-items: center; gap: 10px; padding: 16px 20px 6px; font-size: 17px; font-weight: 650; }
    html[data-ui="modern"] .mud-act-stream { list-style: none; margin: 0; padding: 6px 20px 8px; position: relative; }
    html[data-ui="modern"] .mud-act-stream::before { content: ""; position: absolute; left: 27px; top: 14px; bottom: 14px; width: 2px; background: var(--lg-sep); }
    html[data-ui="modern"] .mud-act-ev { position: relative; display: grid; grid-template-columns: 16px 150px minmax(0, 1fr) auto 70px; align-items: center; gap: 12px; padding: 11px 0; animation: mud-rise .5s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 40ms + .3s); }
    html[data-ui="modern"] .mud-act-ev + .mud-act-ev { border-top: 1px solid rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mud-act-dot { position: relative; z-index: 1; width: 12px; height: 12px; margin-left: 2px; border-radius: 50%; background: #a1a1aa; box-shadow: 0 0 0 4px rgba(20, 20, 24, .7); }
    html[data-ui="modern"] .mud-act-dot[data-tone="success"] { background: var(--lg-ok); }
    html[data-ui="modern"] .mud-act-dot[data-tone="danger"] { background: var(--lg-bad); }
    html[data-ui="modern"] .mud-act-time { font: 500 12.5px ui-monospace, SFMono-Regular, Consolas, monospace; color: var(--lg-text-3); }
    html[data-ui="modern"] .mud-act-who { display: grid; gap: 2px; min-width: 0; }
    html[data-ui="modern"] .mud-act-who strong { font-size: 15px; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mud-act-who small { font-size: 12.5px; color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mud-act-who a { text-decoration: underline; text-underline-offset: 2px; }
    html[data-ui="modern"] .mud-act-op, html[data-ui="modern"] .mud-act-reason { margin-left: 8px; }
    html[data-ui="modern"] .mud-act-ms { font: 500 12.5px ui-monospace, Consolas, monospace; color: var(--lg-text-3); text-align: right; }
    html[data-ui="modern"] .mud-pager { padding: 0 20px 16px; }

    html[data-ui="modern"] .mud-act-bar .mud-field :is(input, select) { min-width: 0; max-width: 100%; }
    @media (max-width: 1100px) { html[data-ui="modern"] .mud-act-top { grid-template-columns: minmax(0, 1fr); } }
    @media (max-width: 760px) {
        html[data-ui="modern"] .mud-act-ring { grid-template-columns: 1fr; justify-items: center; }
        html[data-ui="modern"] .mud-act-ev { grid-template-columns: 16px minmax(0, 1fr) auto; }
        html[data-ui="modern"] .mud-act-time { grid-column: 2 / -1; grid-row: 1; }
        html[data-ui="modern"] .mud-act-who { grid-column: 2; }
        html[data-ui="modern"] .mud-act-ms { display: none; }
        html[data-ui="modern"] .mud-act-stream::before { left: 27px; }
        html[data-ui="modern"] .mud-act-bar .mud-btn { width: 100%; }
        html[data-ui="modern"] .mud-act-bar .mud-field { flex-basis: 100%; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mud-act-ring__fg { animation: none; stroke-dashoffset: var(--off); }
        html[data-ui="modern"] .mud-act-line { animation: none; stroke-dashoffset: 0; }
        html[data-ui="modern"] .mud-act-ev { animation: none; }
    }
</style>
