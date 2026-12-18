{{--
    Modern view, Power schedules > one schedule: "The flight deck". An object view: a glass hero with a 24 hour dial (the stretch where its
    PCs are kept on, a hand for the time now), the state, the days, wake and shutdown times, the next action and the safety settings,
    and an actions dock that jumps to Edit, Test it now, readiness, history and turn off or delete. Included by admin/power/show.blade.php,
    so it reads that view's $schedule, $plan, $zone, $now, $nowPct, $next, $reach, $todayIso, $dayNames, $Plan and $can; no extra query.
    The classic summary stays underneath (data-power-summary) and is hidden in the modern view; the sections below it are the classic
    ones with a glass skin, so every form, password field and confirmation is unchanged. Shown only in the modern view (.mu-only).
--}}
@php
    $muPt = fn (float $r, float $min): array => [round(100 + $r * sin($min / 1440 * 2 * M_PI), 2), round(100 - $r * cos($min / 1440 * 2 * M_PI), 2)];
    $muArc = function (float $r, float $a, float $b) use ($muPt): string {
        if ($b - $a >= 1440) {
            [$x1, $y1] = $muPt($r, $a); [$x2, $y2] = $muPt($r, $a + 720); [$x3, $y3] = $muPt($r, $a + 1440);

            return 'M'.$x1.' '.$y1.' A'.$r.' '.$r.' 0 0 1 '.$x2.' '.$y2.' A'.$r.' '.$r.' 0 0 1 '.$x3.' '.$y3;
        }
        [$x1, $y1] = $muPt($r, $a); [$x2, $y2] = $muPt($r, $b);

        return 'M'.$x1.' '.$y1.' A'.$r.' '.$r.' 0 '.(($b - $a) > 720 ? 1 : 0).' 1 '.$x2.' '.$y2;
    };
    $muNowMin = $Plan::nowMinute($now, $displayZone);
    $muNext = ($next && $schedule->enabled) ? $next : null;
    $muLeft = $muNext ? $Plan::timeLeft($now, $muNext['at']) : null;
@endphp
<section class="mu-only mu-pws" data-mu-pws aria-label="{{ \App\Support\Admin\UiText::t('Power schedule') }}">
    <div class="mu-pws__dial">
        <svg viewBox="-8 -8 216 216" focusable="false" aria-hidden="true">
            <circle class="mu-pws__track" cx="100" cy="100" r="84" />
            @foreach ($plan['segments'] as $muSeg)
                <path class="mu-pws__arc" data-on="{{ $schedule->enabled ? 1 : 0 }}" pathLength="100" d="{{ $muArc(84, $muSeg[0], $muSeg[1]) }}" />
            @endforeach
            @for ($muH = 0; $muH < 24; $muH++)
                @php [$muX1, $muY1] = $muPt(96, $muH * 60); [$muX2, $muY2] = $muPt($muH % 6 === 0 ? 89 : 93, $muH * 60); @endphp
                <line class="mu-pws__tick" x1="{{ $muX1 }}" y1="{{ $muY1 }}" x2="{{ $muX2 }}" y2="{{ $muY2 }}" />
            @endfor
            <g class="mu-pws__hand" data-mu-pws-hand style="transform: rotate({{ round($muNowMin / 1440 * 360, 2) }}deg)"><line x1="100" y1="42" x2="100" y2="12" /><circle cx="100" cy="12" r="4" /></g>
        </svg>
        <div class="mu-pws__center">
            @if ($muLeft)
                <strong translate="no">{{ $muLeft['hours'] }}:{{ str_pad((string) $muLeft['minutes'], 2, '0', STR_PAD_LEFT) }}</strong>
                <span>Time left:</span>
            @else
                <x-icon name="power" :size="30" />
            @endif
        </div>
    </div>

    <div class="mu-pws__body">
        <div class="mu-pws__state">
            <span class="mu-pws__pill" data-on="{{ $schedule->enabled ? 1 : 0 }}"><i aria-hidden="true"></i> <span>{{ $schedule->enabled ? 'Turned on' : 'Turned off' }}</span></span>
            <span class="mu-pws__zone" translate="no">{{ $zone }}</span>
        </div>
        <div class="mu-pws__times">
            <div><x-icon name="sun" :size="18" /><span>Wake-up</span><strong translate="no">{{ $schedule->wake_at ?? '-' }}</strong></div>
            <div><x-icon name="moon" :size="18" /><span>Shutdown</span><strong translate="no">{{ $schedule->shutdown_at ?? '-' }}</strong></div>
            <div><x-icon name="monitor" :size="18" /><span>PCs covered</span><strong translate="no">{{ $reach }}</strong></div>
        </div>
        <ul class="mu-pws__days" aria-label="{{ \App\Support\Admin\UiText::t('Days of the week') }}">
            @foreach ($dayNames as $muIso => $muLabel)
                <li data-on="{{ in_array($muIso, $schedule->dayList(), true) ? 1 : 0 }}" @if ($muIso === $todayIso) data-today="1" @endif>{{ $muLabel }}</li>
            @endforeach
        </ul>
        <p class="mu-pws__next" data-mu-pws-next>
            <x-icon name="clock" :size="16" />
            @if ($muNext)
                <span class="mu-pws__lbl">Next action</span>
                <strong>{{ $muNext['action'] === 'wake' ? 'Wake' : 'Shut down' }}</strong>
                <span>{{ $dayNames[(int) $muNext['at']->setTimezone($zone)->dayOfWeekIso] }}</span> <strong translate="no">{{ $muNext['at']->setTimezone($zone)->format('Y-m-d H:i') }}</strong>
            @else
                <span>Nothing is planned while the schedule is turned off.</span>
            @endif
        </p>
        <ul class="mu-pws__facts">
            <li data-ok="{{ $schedule->skip_if_signed_in ? 1 : 0 }}"><x-icon :name="$schedule->skip_if_signed_in ? 'shield-check' : 'triangle-alert'" :size="15" /> <span>{{ $schedule->skip_if_signed_in ? 'The PC is left on.' : 'The user gets the warning and is signed out by the shutdown.' }}</span></li>
            <li><x-icon name="clock" :size="15" /> <strong translate="no">{{ $schedule->warn_minutes }}</strong> <span>minutes</span> <span class="mu-pws__dim">Warning before shutdown</span></li>
            <li><x-icon name="router" :size="15" /> <span>{{ $schedule->keep_relay ? 'One PC stays on in each network to send the wake-up signal.' : 'No PC is kept on by this schedule.' }}</span></li>
        </ul>
        @if ($schedule->excludedDates() !== [])
            <p class="mu-pws__holidays"><span class="mu-pws__dim">Holidays</span> @foreach ($schedule->excludedDates() as $muDate)<span class="mu-pws__chip" translate="no">{{ $muDate }}</span>@endforeach</p>
        @endif
        <nav class="mu-pws__dock" aria-label="{{ \App\Support\Admin\UiText::t('Power schedule') }}">
            @if ($can['manage'])
                <a class="mu-pws__go mu-pws__go--main" href="{{ route('admin.power.edit', ['scheduleId' => $schedule->id]) }}"><x-icon name="pencil" :size="15" /> <span>Edit</span></a>
                <a class="mu-pws__go" href="#pw-actions"><x-icon name="play" :size="15" /> <span>Test it now</span></a>
            @endif
            <a class="mu-pws__go" href="#pw-readiness"><x-icon name="list-checks" :size="15" /> <span>Wake-up readiness</span></a>
            <a class="mu-pws__go" href="#pw-runs"><x-icon name="history" :size="15" /> <span>Run history</span></a>
            @if ($can['manage'])
                <a class="mu-pws__go" href="#pw-danger"><x-icon name="triangle-alert" :size="15" /> <span>Turn off or delete</span></a>
            @endif
        </nav>
    </div>
</section>

<style>
    html[data-ui="modern"] [data-power-summary] { display: none !important; }
    html[data-ui="modern"] .mu-only.mu-pws { display: grid !important; grid-template-columns: minmax(220px, 300px) minmax(0, 1fr); gap: 28px; align-items: center; padding: 26px 30px; border-radius: var(--lg-r-xl); position: relative; isolation: isolate; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); color: var(--lg-text); font-family: var(--lg-font); animation: mu-pws-rise .7s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mu-pws::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .mu-pws__dial { position: relative; width: 100%; max-width: 300px; aspect-ratio: 1; justify-self: center; }
    html[data-ui="modern"] .mu-pws__dial svg { display: block; width: 100%; height: 100%; overflow: visible; }
    html[data-ui="modern"] .mu-pws__track { fill: none; stroke: rgba(255, 255, 255, .1); stroke-width: 14; }
    html[data-ui="modern"] .mu-pws__arc { fill: none; stroke: #fff; stroke-width: 14; stroke-linecap: round; stroke-dasharray: 100; filter: drop-shadow(0 0 7px rgba(255, 255, 255, .6)); animation: mu-pws-draw 1.1s var(--lg-spring) backwards .2s; }
    html[data-ui="modern"] .mu-pws__arc[data-on="0"] { stroke: rgba(255, 255, 255, .3); stroke-width: 4; stroke-dasharray: 2 3; filter: none; animation: none; }
    html[data-ui="modern"] .mu-pws__tick { stroke: rgba(255, 255, 255, .35); stroke-width: 1; stroke-linecap: round; }
    html[data-ui="modern"] .mu-pws__hand { transform-box: view-box; transform-origin: 100px 100px; transition: transform 1s linear; }
    html[data-ui="modern"] .mu-pws__hand line { stroke: #fff; stroke-width: 1.6; stroke-linecap: round; }
    html[data-ui="modern"] .mu-pws__hand circle { fill: #fff; transform-box: fill-box; transform-origin: center; animation: mu-pws-pulse 2.2s ease-in-out infinite; }
    html[data-ui="modern"] .mu-pws__center { position: absolute; inset: 0; display: grid; place-content: center; justify-items: center; gap: 2px; pointer-events: none; }
    html[data-ui="modern"] .mu-pws__center strong { font-size: clamp(1.6rem, 3vw, 2.3rem); font-weight: 800; letter-spacing: -.04em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pws__center span { font-size: 11.5px; letter-spacing: .1em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pws__center svg { width: 30px; height: 30px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pws__body { display: grid; gap: 16px; min-width: 0; }
    html[data-ui="modern"] .mu-pws__state { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
    html[data-ui="modern"] .mu-pws__pill { display: inline-flex; align-items: center; gap: 8px; padding: 5px 14px; border-radius: 99px; font-size: 13px; font-weight: 600; background: var(--lg-control); border: 1px solid var(--lg-border); }
    html[data-ui="modern"] .mu-pws__pill i { width: 9px; height: 9px; border-radius: 50%; background: rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .mu-pws__pill[data-on="1"] i { background: var(--lg-ok); box-shadow: 0 0 10px rgba(52, 211, 153, .8); animation: mu-pws-beat 2.4s ease-in-out infinite; }
    html[data-ui="modern"] .mu-pws__zone { padding: 5px 12px; border-radius: 99px; font-size: 12px; color: var(--lg-text-2); border: 1px solid var(--lg-sep); font-family: var(--mu-mono, ui-monospace, monospace); }
    html[data-ui="modern"] .mu-pws__times { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
    html[data-ui="modern"] .mu-pws__times > div { display: grid; gap: 2px; justify-items: start; padding: 14px 16px; border-radius: var(--lg-r-md); border: 1px solid var(--lg-sep); background: rgba(255, 255, 255, .07); }
    html[data-ui="modern"] .mu-pws__times > div > svg { color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-pws__times span { font-size: 12px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pws__times strong { font-size: clamp(1.5rem, 2.4vw, 2rem); line-height: 1.1; font-weight: 800; letter-spacing: -.04em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pws__days { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .mu-pws__days li { padding: 4px 13px; border-radius: 99px; font-size: 12.5px; color: var(--lg-text-3); border: 1px dashed rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .mu-pws__days li[data-on="1"] { background: var(--lg-control-on); color: var(--lg-on-light); border-color: transparent; font-weight: 600; }
    html[data-ui="modern"] .mu-pws__days li[data-today="1"] { box-shadow: 0 0 0 2px rgba(255, 255, 255, .55), 0 0 12px rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .mu-pws__next { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; margin: 0; font-size: 14px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-pws__next strong { color: var(--lg-text); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pws__lbl::after { content: ":"; }
    html[data-ui="modern"] .mu-pws__facts { list-style: none; margin: 0; padding: 0; display: grid; border-radius: var(--lg-r-md); border: 1px solid var(--lg-sep); background: rgba(255, 255, 255, .05); overflow: hidden; }
    html[data-ui="modern"] .mu-pws__facts li { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; padding: 10px 16px; font-size: 13.5px; color: var(--lg-text); }
    html[data-ui="modern"] .mu-pws__facts li + li { border-top: 1px solid var(--lg-sep); margin-left: 16px; padding-left: 0; }
    html[data-ui="modern"] .mu-pws__facts li > svg { color: var(--lg-text-2); flex: none; }
    html[data-ui="modern"] .mu-pws__facts li[data-ok="1"] > svg { color: var(--lg-ok); }
    html[data-ui="modern"] .mu-pws__facts li[data-ok="0"] > svg { color: var(--lg-warn); }
    html[data-ui="modern"] .mu-pws__dim { color: var(--lg-text-3); font-size: 12.5px; }
    html[data-ui="modern"] .mu-pws__holidays { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin: 0; }
    html[data-ui="modern"] .mu-pws__chip { padding: 2px 10px; border-radius: 99px; font-size: 12px; background: var(--lg-control); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-pws__dock { display: flex; flex-wrap: wrap; gap: 8px; padding: 6px; border-radius: 99px; background: rgba(255, 255, 255, .08); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-pws__go { display: inline-flex; align-items: center; gap: 7px; padding: 8px 16px; border-radius: 99px; font-size: 13.5px; font-weight: 600; color: var(--lg-text) !important; text-decoration: none; background: var(--lg-control); border: 1px solid var(--lg-border); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .28); transition: transform .35s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .mu-pws__go:hover { background: rgba(255, 255, 255, .26); transform: translateY(-1px); }
    html[data-ui="modern"] .mu-pws__go:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-pws__go--main { background: var(--lg-control-on); color: var(--lg-on-light) !important; border-color: transparent; }
    html[data-ui="modern"] .mu-pws__go--main:hover { background: #fff; }
    html[data-ui="modern"] .mu-pws :focus-visible { outline: 2px solid #fff; outline-offset: 2px; }

    {{-- The classic sections below the hero, in glass; the sky, sky-blue and slate tints become neutral glass --}}
    html[data-ui="modern"] [data-power-show] > section:not(.mu-only) { position: relative; isolation: isolate; background: var(--lg-fill), var(--lg-tint) !important; -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border) !important; border-radius: var(--lg-r-lg) !important; box-shadow: var(--lg-edge), var(--lg-shadow) !important; color: var(--lg-text); font-family: var(--lg-font); scroll-margin-top: 90px; }
    html[data-ui="modern"] [data-power-show] > section:not(.mu-only)::before, html[data-ui="modern"] [data-power-show] > div > section::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] [data-power-show] > div > section { position: relative; isolation: isolate; background: var(--lg-fill), var(--lg-tint) !important; -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border) !important; border-radius: var(--lg-r-lg) !important; box-shadow: var(--lg-edge), var(--lg-shadow) !important; scroll-margin-top: 90px; }
    html[data-ui="modern"] [data-power-show] section h3 { letter-spacing: -.02em; color: var(--lg-text) !important; }
    html[data-ui="modern"] [data-power-show] section :is(.bg-sky-50, .bg-sky-100, .bg-slate-50, .bg-slate-100, .bg-slate-200, .bg-white, .bg-emerald-100, .bg-amber-100, .bg-rose-50, .bg-amber-50) { background: rgba(255, 255, 255, .09) !important; color: var(--lg-text) !important; border-color: var(--lg-sep) !important; }
    html[data-ui="modern"] [data-power-show] section :is(.text-sky-800, .text-slate-900, .text-slate-800, .text-slate-700, .text-sky-600) { color: var(--lg-text) !important; }
    html[data-ui="modern"] [data-power-show] section :is(.text-slate-600, .text-slate-500, .text-slate-400) { color: var(--lg-text-2) !important; }
    html[data-ui="modern"] [data-power-show] section :is(.text-rose-700, .text-rose-800, .text-rose-900) { color: var(--lg-bad) !important; }
    html[data-ui="modern"] [data-power-show] section :is(.border-slate-200, .border-slate-100, .border-sky-200, .border-amber-200, .border-rose-200, .border-emerald-200, .border-slate-300) { border-color: var(--lg-sep) !important; }
    html[data-ui="modern"] [data-power-show] [data-run-wake] { background: var(--lg-control) !important; color: var(--lg-text) !important; border: 1px solid var(--lg-border) !important; border-radius: 99px !important; }
    html[data-ui="modern"] [data-power-show] [data-run-shutdown] { background: var(--lg-control-on) !important; color: var(--lg-on-light) !important; border-color: transparent !important; border-radius: 99px !important; }
    html[data-ui="modern"] [data-power-show] :is([data-run-wake], [data-run-shutdown]):active { transform: scale(.97); }
    html[data-ui="modern"] [data-power-show] [data-power-danger] { border-color: rgba(251, 113, 133, .4) !important; }
    html[data-ui="modern"] [data-power-show] [data-power-danger] h3 { color: var(--lg-bad) !important; }
    @keyframes mu-pws-rise { from { opacity: 0; transform: translateY(16px); } }
    @keyframes mu-pws-draw { from { stroke-dashoffset: 100; } }
    @keyframes mu-pws-pulse { 50% { transform: scale(1.5); } }
    @keyframes mu-pws-beat { 50% { box-shadow: 0 0 2px rgba(52, 211, 153, .4); } }
    @media (max-width: 860px) {
        html[data-ui="modern"] .mu-only.mu-pws { grid-template-columns: minmax(0, 1fr); padding: 18px; }
        html[data-ui="modern"] .mu-pws__dial { max-width: 230px; }
        html[data-ui="modern"] .mu-pws__times > div { padding: 10px; }
        html[data-ui="modern"] .mu-pws__dock { border-radius: var(--lg-r-md); }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-pws, html[data-ui="modern"] .mu-pws * { animation: none !important; transition: none !important; }
    }
</style>

<script>
    (function () {
        var hand = document.querySelector('[data-mu-pws-hand]');
        if (!hand) { return; }
        var base = {{ $muNowMin }} * 60, born = Date.now();
        setInterval(function () { hand.style.transform = 'rotate(' + (((base + Math.floor((Date.now() - born) / 1000)) % 86400) / 86400 * 360).toFixed(2) + 'deg)'; }, 5000);
    })();
</script>
