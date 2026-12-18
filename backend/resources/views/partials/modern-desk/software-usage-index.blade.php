{{--
    Modern view, Software usage > Licensed programs ("the seat rail"): every licensed program is a glass lane with one rail: the seats you
    own are the track, the PCs that really used it fill the rail, a notch marks the suggested seats and hatched space is paid but idle.
    A coverage ring says how many enrolled PCs report usage. Included by admin/software-usage/index.blade.php; reads $rows, $coverage,
    $days, $can, $currency and the $cost closure from that view, nothing extra. Routes, the export, the add button and the currency form
    are unchanged; the classic table and stat cards stay in the page (data-suidx-classic) and are hidden here.
--}}
@php
    $siCov = (int) $coverage['enrolled'] > 0 ? (int) round(100 * (int) $coverage['reporting'] / (int) $coverage['enrolled']) : 0;
    $siPartial = $coverage['reporting'] < $coverage['enrolled'];
    $siPeriods = \App\Services\SoftwareUsage\SoftwareUsageReport::PERIODS;
@endphp
<section class="mu-only mu-ak mu-sui" data-mu-desk="software-usage-index" aria-label="Software usage">
    <header class="mu-sui-head mu-lg" style="--i: 0">
        <div class="mu-sui-head__t">
            <p class="mu-ak-eyebrow">Software usage</p>
            <h2 class="mu-ak-title">Seats you pay for, seats in use</h2>
            <p class="mu-ak-sub">Which licensed programs are really used</p>
            <nav class="mu-ak-seg" aria-label="Period">
                @foreach ($siPeriods as $p)<a href="{{ route('admin.software-usage.index', ['days' => $p]) }}" data-mu-period-link="{{ $p }}" @if ($p === (int) $days) aria-current="true" @endif><span>Last</span> <span>{{ $p }}</span> <span>days</span></a>@endforeach
            </nav>
        </div>
        <div class="mu-sui-cov" data-mu-coverage>
            <div class="mu-sui-ring" role="img" aria-label="{{ $siCov }}%">
                <svg viewBox="0 0 80 80" aria-hidden="true"><circle class="t" cx="40" cy="40" r="32" /><circle class="b" cx="40" cy="40" r="32" pathLength="100" stroke-dasharray="{{ $siCov }} 100" /></svg>
                <strong translate="no">{{ $coverage['reporting'] }}<small>/{{ $coverage['enrolled'] }}</small></strong>
            </div>
            <p><b>PCs reporting usage</b><br><span class="mu-ak-sub">Enrolled PCs</span></p>
        </div>
    </header>

    <div class="mu-sui-note mu-lg" data-tone="{{ $siPartial ? 'warn' : 'info' }}" style="--i: 1">
        <x-icon name="{{ $siPartial ? 'triangle-alert' : 'circle-check' }}" :size="18" />
        <div>
            <p>Only PCs with agent 1.14.0 or newer report program usage. Older agents report nothing, so their PCs do not count as users and are never listed as "installed but unused".</p>
            @if ($siPartial)<p><b>Not every PC reports yet, so the numbers below are lower than the real use. Suggested seats are scaled up by the share of PCs that report.</b></p>@endif
            <p>No user names are collected: only which program ran on which PC on which day, and for how many minutes.</p>
        </div>
    </div>

    <div class="mu-sui-bar" style="--i: 2">
        <h3>Licensed programs <small translate="no">{{ count($rows) }}</small></h3>
        <div class="mu-sui-bar__a">
            <a class="mu-ak-btn" href="{{ route('admin.software-usage.export', ['days' => $days]) }}"><x-icon name="download" :size="15" /> <span>Export CSV</span></a>
            @if ($can['manage'])<a class="mu-ak-btn mu-ak-btn--primary" href="{{ route('admin.software-usage.create') }}"><x-icon name="plus" :size="15" /> <span>Add a licensed program</span></a>@endif
        </div>
    </div>

    @if ($rows === [])
        <div class="mu-ak-empty mu-lg" style="--i: 3" data-mu-no-programs>
            <x-icon name="package" :size="34" />
            <strong>No licensed programs yet.</strong>
            <p>Open the All programs tab to see what is used most, then choose Track as a licensed program on the ones you pay for.</p>
            <div class="mu-sui-bar__a">
                <a class="mu-ak-btn" href="{{ route('admin.software-usage.all', ['days' => $days]) }}"><x-icon name="activity" :size="15" /> <span>All programs</span></a>
                @if ($can['manage'])<a class="mu-ak-btn mu-ak-btn--primary" href="{{ route('admin.software-usage.create') }}"><x-icon name="plus" :size="15" /> <span>Add a licensed program</span></a>@endif
            </div>
        </div>
    @else
        <ul class="mu-sui-lanes" data-mu-programs>
            @foreach ($rows as $r)
                @php
                    $p = $r['program'];
                    $own = $r['seats_owned'];
                    $scale = max(1, (int) ($own ?? 0), (int) $r['used_pcs'], (int) ($r['suggested_seats'] ?? 0));
                    $usedPct = round(100 * (int) $r['used_pcs'] / $scale, 1);
                    $ownPct = $own !== null ? round(100 * (int) $own / $scale, 1) : null;
                    $sugPct = $r['suggested_seats'] !== null ? round(100 * (int) $r['suggested_seats'] / $scale, 1) : null;
                    $over = $own !== null && (int) $r['used_pcs'] > (int) $own;
                @endphp
                <li class="mu-sui-lane mu-lg" style="--i: {{ min($loop->index, 12) + 3 }}">
                    <div class="mu-sui-lane__h">
                        <a href="{{ route('admin.software-usage.show', ['programId' => $p->id, 'days' => $days]) }}" class="mu-sui-lane__n" translate="no">{{ $p->name }} <x-icon name="arrow-right" :size="14" /></a>
                        <span class="mu-sui-saving">
                            @if ($r['possible_saving'] !== null)<b translate="no">{{ $cost($r['possible_saving']) }}</b> <small>Possible saving</small>
                            @elseif ($r['spare_seats'] !== null && $r['spare_seats'] > 0)<span><span translate="no">{{ $r['spare_seats'] }}</span> <span>spare seats, no cost set</span></span>
                            @else<small>None</small>@endif
                        </span>
                    </div>
                    <div class="mu-sui-rail" role="img" aria-label="{{ $r['used_pcs'] }} / {{ $own ?? '-' }}">
                        @if ($ownPct !== null)<i class="mu-sui-rail__own" style="--w: {{ $ownPct }}%"></i>@endif
                        <i class="mu-sui-rail__used" @if ($over) data-over @endif style="--w: {{ $usedPct }}%"></i>
                        @if ($sugPct !== null)<i class="mu-sui-rail__sug" style="--x: {{ $sugPct }}%" title="Suggested seats"></i>@endif
                    </div>
                    <dl class="mu-sui-facts" data-program="{{ $p->id }}">
                        <div data-col="seats"><dt>Seats owned</dt><dd>@if ($own !== null)<span translate="no">{{ $own }}</span>@else<span>Not set</span>@endif</dd></div>
                        <div data-col="installed"><dt>Installed on</dt><dd>@if ($r['installed_pcs'] !== null)<span translate="no">{{ $r['installed_pcs'] }}</span>@else<span title="Give the installed software name of this program to count installations.">Unknown</span>@endif</dd></div>
                        <div data-col="used"><dt>Used on</dt><dd translate="no">{{ $r['used_pcs'] }}</dd></div>
                        <div data-col="hours"><dt>Total hours</dt><dd translate="no">{{ number_format($r['total_hours'], 1) }}</dd></div>
                        <div data-col="peak"><dt>Peak PCs on one day</dt><dd translate="no">{{ $r['peak_pcs'] }}</dd></div>
                        <div data-col="unused"><dt>Installed but unused</dt><dd>@if ($r['unused_installed_pcs'] !== null)<span translate="no">{{ $r['unused_installed_pcs'] }}</span>@else<span>Unknown</span>@endif</dd></div>
                        <div data-col="suggested"><dt>Suggested seats</dt><dd>@if ($r['suggested_seats'] !== null)<span translate="no">{{ $r['suggested_seats'] }}</span>@else<span>Not enough data</span>@endif</dd></div>
                    </dl>
                </li>
            @endforeach
        </ul>
        <p class="mu-sui-foot">Used means the program ran for at least one minute on the PC in the period. Suggested seats are the most PCs that used the program on one day, scaled up when only some PCs report. Installed counts come from the software inventory and need the installed software name of the program; without it they show Unknown.</p>
    @endif

    @if ($can['manage'])
        <article class="mu-ak-glass mu-lg" style="--i: 4" data-mu-currency>
            <h3>Currency label</h3>
            <p class="mu-ak-sub">Free text shown next to costs, for example a currency code or symbol. Nothing is assumed when it is empty.</p>
            <form method="post" action="{{ route('admin.software-usage.settings') }}" class="mu-sui-cur">@csrf
                <input type="hidden" name="days" value="{{ $days }}">
                <label class="mu-ak-field"><span>Currency label</span><input name="currency" value="{{ old('currency', $currency) }}" maxlength="20"></label>
                <button class="mu-ak-btn mu-ak-btn--primary" type="submit">Save</button>
            </form>
        </article>
    @endif
</section>

<style>
    html[data-ui="modern"] [data-suidx-classic] { display: none !important; }
    html[data-ui="modern"] [data-su-period-classic] { display: none !important; }
    html[data-ui="modern"] .mu-sui-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 20px; padding: 24px 28px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .mu-sui-head__t { display: grid; gap: 8px; justify-items: start; }
    html[data-ui="modern"] .mu-sui-cov { display: flex; align-items: center; gap: 14px; font-size: 14px; }
    html[data-ui="modern"] .mu-sui-ring { position: relative; width: 92px; height: 92px; flex: none; }
    html[data-ui="modern"] .mu-sui-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); fill: none; stroke-width: 7; stroke-linecap: round; }
    html[data-ui="modern"] .mu-sui-ring .t { stroke: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mu-sui-ring .b { stroke: #f4f4f5; animation: mu-sui-arc 1.2s var(--lg-spring) .3s backwards; }
    @keyframes mu-sui-arc { from { stroke-dasharray: 0 100; } }
    html[data-ui="modern"] .mu-sui-ring strong { position: absolute; inset: 0; display: grid; place-items: center; font-size: 21px; font-weight: 700; letter-spacing: -.03em; }
    html[data-ui="modern"] .mu-sui-ring small { font-size: 12px; font-weight: 500; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-sui-note { display: flex; gap: 12px; align-items: flex-start; padding: 14px 18px; border-radius: var(--lg-r-md); font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-sui-note > div { display: grid; gap: 5px; }
    html[data-ui="modern"] .mu-sui-note[data-tone="warn"] { border-color: rgba(251, 191, 36, .45); }
    html[data-ui="modern"] .mu-sui-note[data-tone="warn"] > svg { color: var(--lg-warn); }
    html[data-ui="modern"] .mu-sui-note > svg { flex: none; margin-top: 1px; }
    html[data-ui="modern"] .mu-sui-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; }
    html[data-ui="modern"] .mu-sui-bar h3 { font-size: 21px; font-weight: 700; letter-spacing: -.03em; }
    html[data-ui="modern"] .mu-sui-bar h3 small { font-size: 13px; color: var(--lg-text-3); margin-left: 6px; }
    html[data-ui="modern"] .mu-sui-bar__a { display: flex; flex-wrap: wrap; gap: 8px; justify-content: center; }
    html[data-ui="modern"] .mu-sui-lanes { display: grid; gap: 14px; }
    html[data-ui="modern"] .mu-sui-lane { display: grid; gap: 14px; padding: 18px 22px; border-radius: var(--lg-r-xl); animation: mu-ak-rise .6s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 70ms); transition: transform .45s var(--lg-spring); }
    html[data-ui="modern"] .mu-sui-lane:hover { transform: translateY(-3px); }
    html[data-ui="modern"] .mu-sui-lane__h { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 8px; }
    html[data-ui="modern"] .mu-sui-lane__n { display: inline-flex; align-items: center; gap: 8px; font-size: 20px; font-weight: 700; letter-spacing: -.03em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-sui-saving { font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-sui-saving b { font-size: 16px; color: var(--lg-text); }
    html[data-ui="modern"] .mu-sui-rail { position: relative; height: 16px; border-radius: 99px; background: rgba(0, 0, 0, .35); box-shadow: inset 0 1px 3px rgba(0, 0, 0, .5); overflow: visible; }
    html[data-ui="modern"] .mu-sui-rail i { position: absolute; top: 0; bottom: 0; left: 0; border-radius: 99px; transform-origin: 0 50%; }
    html[data-ui="modern"] .mu-sui-rail__own { width: var(--w); background: repeating-linear-gradient(135deg, rgba(255, 255, 255, .22) 0 6px, rgba(255, 255, 255, .08) 6px 12px); box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .mu-sui-rail__used { width: var(--w); min-width: 6px; background: linear-gradient(90deg, #d4d4d8, #f4f4f5); box-shadow: 0 0 10px rgba(255, 255, 255, .25); animation: mu-ak-fill 1s var(--lg-spring) .3s backwards; }
    html[data-ui="modern"] .mu-sui-rail__used[data-over] { background: linear-gradient(90deg, #d4d4d8, var(--lg-bad)); }
    html[data-ui="modern"] .mu-sui-rail__sug { left: var(--x) !important; width: 3px; margin-left: -1px; top: -5px !important; bottom: -5px !important; border-radius: 2px !important; background: var(--lg-warn); }
    html[data-ui="modern"] .mu-sui-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); gap: 10px 16px; }
    html[data-ui="modern"] .mu-sui-facts dt { font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-sui-facts dd { font-size: 17px; font-weight: 700; letter-spacing: -.02em; }
    html[data-ui="modern"] .mu-sui-foot { font-size: 12px; color: var(--lg-text-3); padding: 0 6px; }
    html[data-ui="modern"] [data-mu-currency] { display: grid; gap: 10px; }
    html[data-ui="modern"] [data-mu-currency] h3 { font-size: 19px; font-weight: 700; letter-spacing: -.025em; }
    html[data-ui="modern"] .mu-sui-cur { display: flex; flex-wrap: wrap; align-items: end; gap: 10px; }
    html[data-ui="modern"] .mu-sui-cur .mu-ak-field { width: 180px; }
    @media (max-width: 720px) { html[data-ui="modern"] .mu-sui-head { padding: 18px; } html[data-ui="modern"] .mu-sui-lane { padding: 16px; } html[data-ui="modern"] .mu-ak-seg { max-width: 100%; overflow-x: auto; flex-wrap: nowrap; } }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mu-sui *, html[data-ui="modern"] .mu-sui-lane { animation: none !important; } }
</style>
