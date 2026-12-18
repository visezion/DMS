{{--
    Modern view, Software usage > one licensed program ("the usage timeline"): a hero with the program and how it is recognized, a strip of the
    key numbers, and a day-by-day timeline of columns (PCs per day, drawn up from the baseline, with the hours as a line over them). Below, the
    PCs that used it as a ranked list and the PCs that have it installed but did not use it as chips linking to each PC. Included by
    admin/software-usage/show.blade.php; reads $program, $s, $hosts, $coverage, $days, $can, $cost, $maxPcs, $maxMinutes, $perPc and $unused
    from that view, nothing extra. The classic stat cards and tables stay in the page (data-sushow-classic) and are hidden here.
--}}
@php
    $ssDays = $s['per_day']->sortBy('day')->values();
    $ssN = max(1, $ssDays->count());
    $ssPts = $ssDays->map(fn ($d, $i) => [round(($i + .5) / $ssN * 100, 2), round(46 - 42 * (int) $d->minutes / $maxMinutes, 2)]);
    $ssLine = $ssPts->map(fn ($p, $i) => ($i === 0 ? 'M' : 'L').$p[0].' '.$p[1])->implode(' ');
    $ssMaxPc = max(1, (int) $perPc->max('minutes'));
    $ssPartial = $coverage['reporting'] < $coverage['enrolled'];
@endphp
<section class="mu-only mu-ak mu-sus" data-mu-desk="software-usage-show" aria-label="Licensed program">
    <a class="mu-sus-back" href="{{ route('admin.software-usage.index', ['days' => $days]) }}"><x-icon name="arrow-left" :size="14" /> <span>Licensed programs</span></a>

    <header class="mu-sus-hero mu-lg" style="--i: 0">
        <div class="mu-sus-hero__t">
            <p class="mu-ak-eyebrow">Licensed program</p>
            <h2 class="mu-ak-title" translate="no">{{ $program->name }}</h2>
            <p class="mu-ak-sub">Use of this licensed program on your PCs</p>
            <ul class="mu-sus-how" aria-label="How it is recognized">
                <li><span>Program files:</span> <code translate="no">{{ implode(', ', $program->exeNames()) }}</code></li>
                @if ($program->match_path_contains)<li><span>Path contains:</span> <code translate="no">{{ $program->match_path_contains }}</code></li>@endif
                @if ($program->match_name_contains)<li><span>Installed software name contains:</span> <b translate="no">{{ $program->match_name_contains }}</b></li>@endif
                @if ($program->cost_per_seat !== null)<li><span>Cost per seat:</span> <b translate="no">{{ $cost($program->cost_per_seat) }}</b></li>@endif
            </ul>
            @if ($program->notes)<p class="mu-ak-sub" translate="no">{{ $program->notes }}</p>@endif
        </div>
        <div class="mu-sus-hero__a">
            <nav class="mu-ak-seg" aria-label="Period">
                @foreach (\App\Services\SoftwareUsage\SoftwareUsageReport::PERIODS as $p)<a href="{{ route('admin.software-usage.show', ['programId' => $program->id, 'days' => $p]) }}" data-mu-period-link="{{ $p }}" @if ($p === (int) $days) aria-current="true" @endif><span>Last</span> <span>{{ $p }}</span> <span>days</span></a>@endforeach
            </nav>
            @if ($can['manage'])<a class="mu-ak-btn mu-ak-btn--primary" href="{{ route('admin.software-usage.edit', ['programId' => $program->id]) }}"><x-icon name="pencil" :size="15" /> <span>Edit</span></a>@endif
        </div>
    </header>

    @if ($ssPartial)
        <div class="mu-sus-note mu-lg" style="--i: 1" data-mu-coverage-note>
            <x-icon name="triangle-alert" :size="18" />
            <p><span>PCs reporting usage:</span> <b translate="no">{{ $coverage['reporting'] }}</b> <span>of</span> <b translate="no">{{ $coverage['enrolled'] }}</b>. <span>Only PCs with agent 1.14.0 or newer report usage. The suggested seats are scaled up by this share.</span></p>
        </div>
    @endif

    <dl class="mu-sus-strip mu-lg" style="--i: 2" data-mu-program-stats>
        <div><dt>Seats owned</dt><dd translate="no">{{ $s['seats_owned'] ?? '-' }}</dd></div>
        <div><dt>Used on PCs</dt><dd translate="no">{{ $s['used_pcs'] }}</dd></div>
        <div><dt>Total hours</dt><dd translate="no">{{ number_format($s['total_hours'], 1) }}</dd></div>
        <div><dt>Peak PCs on one day</dt><dd translate="no">{{ $s['peak_pcs'] }}</dd></div>
        <div title="{{ $s['installed_pcs'] === null ? 'Give the installed software name of this program to count installations.' : '' }}"><dt>Installed on PCs</dt><dd>@if ($s['installed_pcs'] === null)<span>Unknown</span>@else<span translate="no">{{ $s['installed_pcs'] }}</span>@endif</dd></div>
        <div><dt>Installed but unused</dt><dd>@if ($s['unused_installed_pcs'] === null)<span>Unknown</span>@else<span translate="no">{{ $s['unused_installed_pcs'] }}</span>@endif</dd></div>
        <div><dt>Suggested seats</dt><dd>@if ($s['suggested_seats'] === null)<span>Not enough data</span>@else<span translate="no">{{ $s['suggested_seats'] }}</span>@endif</dd></div>
        <div><dt>Possible saving</dt><dd>@if ($s['possible_saving'] === null)<span>None</span>@else<span translate="no">{{ $cost($s['possible_saving']) }}</span>@endif</dd></div>
    </dl>

    <article class="mu-ak-glass mu-lg mu-sus-card" style="--i: 3" data-mu-per-day>
        <h3>PCs and hours per day</h3>
        @if ($ssDays->isEmpty())
            <div class="mu-ak-empty" data-mu-no-usage><x-icon name="activity" :size="30" /><strong>No use of this program was reported in this period.</strong></div>
        @else
            <div class="mu-sus-legend"><span><i></i> <span>PCs</span></span><span><i data-k="h"></i> <span>Hours</span></span></div>
            <div class="mu-sus-scroll">
                <div class="mu-sus-chart" style="--n: {{ $ssN }}">
                    <ol class="mu-sus-cols">
                        @foreach ($ssDays as $d)
                            <li style="--h: {{ round(100 * (int) $d->pcs / $maxPcs) }}%; --k: {{ min($loop->index, 40) }}" data-day="{{ substr((string) $d->day, 0, 10) }}" tabindex="0" title="{{ substr((string) $d->day, 0, 10) }}: {{ (int) $d->pcs }} / {{ number_format(((int) $d->minutes) / 60, 1) }}">
                                <b translate="no">{{ (int) $d->pcs }}</b>
                                <i></i>
                                <small translate="no">{{ substr((string) $d->day, 5, 5) }}</small>
                            </li>
                        @endforeach
                    </ol>
                    @if ($ssDays->count() > 1)<svg class="mu-sus-line" viewBox="0 0 100 50" preserveAspectRatio="none" aria-hidden="true"><path d="{{ $ssLine }}" pathLength="1" /></svg>@endif
                </div>
            </div>
        @endif
    </article>

    <div class="mu-sus-two">
        <article class="mu-ak-glass mu-lg mu-sus-card" style="--i: 4" data-mu-using-pcs>
            <h3>PCs that used it</h3>
            @if ($perPc->isEmpty())
                <div class="mu-ak-empty"><x-icon name="monitor" :size="30" /><strong>No PC used this program in this period.</strong></div>
            @else
                <ol class="mu-ak-group mu-sus-rank">
                    @foreach ($perPc as $r)
                        <li data-pc="{{ $r->device_id }}" style="--k: {{ min($loop->index, 25) }}">
                            <a class="mu-sus-rank__n" href="{{ route('admin.devices.show', ['deviceId' => $r->device_id]) }}" translate="no">{{ $hosts[$r->device_id] ?? $r->device_id }}</a>
                            <span class="mu-sus-rank__bar" aria-hidden="true"><i style="--w: {{ round(100 * (int) $r->minutes / $ssMaxPc) }}%"></i></span>
                            <span class="mu-sus-rank__v"><b translate="no">{{ number_format(((int) $r->minutes) / 60, 1) }}</b> <small>Hours</small></span>
                            <span class="mu-sus-rank__v"><b translate="no">{{ (int) $r->launches }}</b> <small>Launches</small></span>
                            <span class="mu-sus-rank__v"><b translate="no">{{ substr((string) $r->last_day, 0, 10) }}</b> <small>Last used</small></span>
                        </li>
                    @endforeach
                </ol>
            @endif
        </article>

        <article class="mu-ak-glass mu-lg mu-sus-card" style="--i: 5" data-mu-unused-pcs>
            <h3>PCs that have it installed but did not use it</h3>
            @if ($unused === null)
                <div class="mu-sus-note mu-sus-note--in" data-mu-unused-unknown><x-icon name="triangle-alert" :size="18" /><p>This cannot be known yet. Edit the program and give the installed software name (as Windows lists it), and make sure the PCs have a software inventory.</p></div>
            @elseif ($unused === [])
                <div class="mu-ak-empty"><x-icon name="circle-check" :size="30" /><strong>Every PC that reports usage and has the program installed used it in this period.</strong></div>
            @else
                <p class="mu-ak-sub">Only PCs that report usage are listed. DMS never removes a program by itself: open a PC to decide.</p>
                <ul class="mu-sus-chips">
                    @foreach ($unused as $deviceId)
                        <li><a class="mu-ak-btn mu-ak-btn--sm" href="{{ route('admin.devices.show', ['deviceId' => $deviceId]) }}" translate="no">{{ $hosts[$deviceId] ?? $deviceId }}</a></li>
                    @endforeach
                </ul>
            @endif
        </article>
    </div>
</section>

<style>
    html[data-ui="modern"] [data-sushow-classic] { display: none !important; }
    html[data-ui="modern"] .mu-sus-back { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; color: var(--lg-text-2); justify-self: start; }
    html[data-ui="modern"] .mu-sus-hero { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 18px; padding: 26px 28px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .mu-sus-hero__t { display: grid; gap: 8px; min-width: 0; flex: 1 1 320px; }
    html[data-ui="modern"] .mu-sus-hero__t .mu-ak-title { overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-sus-hero__a { display: grid; gap: 10px; align-content: start; justify-items: end; }
    html[data-ui="modern"] .mu-sus-how { display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .mu-sus-how li { padding: 4px 11px; border-radius: 99px; font-size: 12px; color: var(--lg-text-2); background: var(--lg-control); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-sus-how :is(code, b) { color: var(--lg-text); font-weight: 600; font-family: inherit; }
    html[data-ui="modern"] .mu-sus-how code { font-family: ui-monospace, Consolas, monospace; }
    html[data-ui="modern"] .mu-sus-note { display: flex; gap: 12px; align-items: flex-start; padding: 14px 18px; border-radius: var(--lg-r-md); font-size: 13px; color: var(--lg-text-2); border-color: rgba(251, 191, 36, .45); }
    html[data-ui="modern"] .mu-sus-note > svg { color: var(--lg-warn); flex: none; }
    html[data-ui="modern"] .mu-sus-note--in { background: rgba(0, 0, 0, .22); border: 1px solid var(--lg-sep); border-radius: var(--lg-r-md); }
    html[data-ui="modern"] .mu-sus-strip { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 0; border-radius: var(--lg-r-lg); overflow: hidden; }
    html[data-ui="modern"] .mu-sus-strip > div { padding: 16px 18px; position: relative; display: grid; gap: 4px; align-content: start; }
    html[data-ui="modern"] .mu-sus-strip > div::after { content: ""; position: absolute; right: 0; top: 18%; bottom: 18%; width: 1px; background: var(--lg-sep); }
    html[data-ui="modern"] .mu-sus-strip dt { font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-sus-strip dd { font-size: 24px; font-weight: 700; letter-spacing: -.035em; overflow-wrap: anywhere; line-height: 1.15; }
    html[data-ui="modern"] .mu-sus-strip dd span:not([translate]) { font-size: 15px; font-weight: 600; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-sus-card { display: grid; gap: 14px; align-content: start; }
    html[data-ui="modern"] .mu-sus-card h3 { font-size: 19px; font-weight: 700; letter-spacing: -.025em; }
    html[data-ui="modern"] .mu-sus-legend { display: flex; gap: 14px; font-size: 12px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-sus-legend i { display: inline-block; width: 12px; height: 8px; border-radius: 3px; background: #e4e4e7; margin-right: 5px; }
    html[data-ui="modern"] .mu-sus-legend i[data-k="h"] { height: 2px; vertical-align: middle; background: var(--lg-warn); }
    html[data-ui="modern"] .mu-sus-scroll { overflow-x: auto; padding-bottom: 6px; }
    html[data-ui="modern"] .mu-sus-chart { position: relative; height: 210px; min-width: max(100%, calc(var(--n) * 26px)); }
    html[data-ui="modern"] .mu-sus-cols { position: absolute; inset: 0 0 0 0; display: grid; grid-auto-flow: column; grid-auto-columns: 1fr; gap: 5px; align-items: end; }
    html[data-ui="modern"] .mu-sus-cols li { position: relative; display: grid; grid-template-rows: 18px 1fr 18px; justify-items: center; height: 100%; outline-offset: 2px; }
    html[data-ui="modern"] .mu-sus-cols li b { font-size: 11px; color: var(--lg-text-2); align-self: end; }
    html[data-ui="modern"] .mu-sus-cols li i { width: 100%; max-width: 22px; align-self: end; height: var(--h); min-height: 3px; border-radius: 8px 8px 3px 3px; background: linear-gradient(#f4f4f5, rgba(244, 244, 245, .45)); transform-origin: 50% 100%; animation: mu-sus-grow .8s var(--lg-spring) backwards; animation-delay: calc(.2s + var(--k, 0) * 25ms); transition: filter .2s; }
    html[data-ui="modern"] .mu-sus-cols li:hover i, html[data-ui="modern"] .mu-sus-cols li:focus-visible i { filter: brightness(1.3); }
    html[data-ui="modern"] .mu-sus-cols li small { font-size: 10px; color: var(--lg-text-3); white-space: nowrap; }
    @keyframes mu-sus-grow { from { transform: scaleY(0); } }
    html[data-ui="modern"] .mu-sus-line { position: absolute; left: 0; right: 0; top: 18px; height: calc(100% - 36px); width: 100%; fill: none; stroke: var(--lg-warn); stroke-width: 2; vector-effect: non-scaling-stroke; pointer-events: none; overflow: visible; }
    html[data-ui="modern"] .mu-sus-line path { vector-effect: non-scaling-stroke; stroke-linejoin: round; }
    html[data-ui="modern"] .mu-sus-line { animation: mu-sus-reveal 1.4s var(--lg-spring) .5s backwards; }
    @keyframes mu-sus-reveal { from { clip-path: inset(-4px 100% -4px 0); } to { clip-path: inset(-4px 0 -4px 0); } }
    html[data-ui="modern"] .mu-sus-two { display: grid; grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr); gap: 16px; align-items: start; }
    html[data-ui="modern"] .mu-sus-rank { max-height: 440px; overflow: auto; }
    html[data-ui="modern"] .mu-sus-rank > li { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(40px, 1fr) repeat(3, auto); gap: 12px; }
    html[data-ui="modern"] .mu-sus-rank__n { font-weight: 700; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-sus-rank__bar { height: 6px; border-radius: 99px; background: rgba(255, 255, 255, .1); overflow: hidden; }
    html[data-ui="modern"] .mu-sus-rank__bar i { display: block; height: 100%; width: var(--w); background: #d4d4d8; border-radius: inherit; transform-origin: 0 50%; animation: mu-ak-fill .9s var(--lg-spring) backwards; animation-delay: calc(.3s + var(--k, 0) * 30ms); }
    html[data-ui="modern"] .mu-sus-rank__v { display: grid; text-align: right; font-size: 13px; }
    html[data-ui="modern"] .mu-sus-rank__v small { font-size: 10.5px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-sus-chips { display: flex; flex-wrap: wrap; gap: 8px; }
    @media (max-width: 980px) { html[data-ui="modern"] .mu-sus-two { grid-template-columns: minmax(0, 1fr); } }
    @media (max-width: 720px) {
        html[data-ui="modern"] .mu-sus-hero { padding: 18px; } html[data-ui="modern"] .mu-sus-hero__a { justify-items: start; }
        html[data-ui="modern"] .mu-sus-rank > li { grid-template-columns: minmax(0, 1fr) auto auto; } html[data-ui="modern"] .mu-sus-rank__bar { grid-column: 1 / -1; order: 5; }
        html[data-ui="modern"] .mu-sus-rank__v:nth-of-type(n+3) { display: none; }
        html[data-ui="modern"] .mu-ak-seg { max-width: 100%; overflow-x: auto; flex-wrap: nowrap; }
    }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mu-sus * { animation: none !important; } }
</style>
