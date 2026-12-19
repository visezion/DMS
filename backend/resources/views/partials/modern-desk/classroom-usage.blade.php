{{--
    Modern view, Rooms usage: "The heat floor". Each room is a row of 17 lamps, one per hour from 06 to 22; a lamp glows brighter the larger the share
    of the room's PCs that were in use in that hour (a green rim from 70 percent), so a busy lecture block reads at a glance. Recent sessions are a
    timeline under it. Included by admin/classroom/usage.blade.php, so it reads that view's $occupancy, $runs, $summary, $rooms, $days, $tz, $orgTz.
    The period is a segmented control of plain links to the same route with the same days query. The numbers are the classic ones (sign-ins reported
    while sessions ran). Room and session names are typed data and are always escaped. Shown only in the modern view (.mu-only); it replaces the classic
    number cards, the table and the session list (data-usage-summary, data-occupancy, data-run-usage).
--}}
@php
    $hfHours = range(6, 22);
@endphp
<section class="mu-only cr-hf" data-mu-desk="classroom-usage" aria-label="Usage">
    <header class="cr-hf__head">
        <dl class="cr-hf__nums">
            <div><dd translate="no">{{ count($occupancy) }}</dd><dt>Rooms</dt></div>
            <div><dd translate="no">{{ collect($occupancy)->sum('signins') }}</dd><dt>Sign-ins</dt></div>
            <div><dd translate="no">{{ $runs->count() }}</dd><dt>Recent sessions</dt></div>
        </dl>
        <nav class="cr-hf__seg" aria-label="Days">
            @foreach ([7, 14, 30, 90] as $hfD)<a href="{{ route('admin.classroom.usage', ['days' => $hfD]) }}" @if ($days === $hfD) aria-current="true" @endif><span translate="no">{{ $hfD }}</span></a>@endforeach
        </nav>
    </header>

    <div class="cr-hf__floor">
        <h3>Busiest PCs in use, by hour of the day (last {{ $days }} days)</h3>
        <div class="cr-hf__scroll">
            <div class="cr-hf__grid">
                <div class="cr-hf__axis" aria-hidden="true"><span></span>@foreach ($hfHours as $h)<span translate="no">{{ $h }}</span>@endforeach</div>
                @forelse ($occupancy as $row)
                    <div class="cr-hf__row" style="--r: {{ $loop->index }}">
                        <div class="cr-hf__room"><strong translate="no">{{ $row['room']->name }}</strong><span><span translate="no">{{ $row['pcs'] }}</span> <span>PCs</span> · <span translate="no">{{ $row['signins'] }}</span> <span>Sign-ins</span></span></div>
                        @foreach ($hfHours as $h)
                            @php $v = $row['hours'][$h]; $pct = $row['pcs'] > 0 ? min(100, (int) round($v * 100 / $row['pcs'])) : 0; @endphp
                            <span class="cr-lamp" @if ($v > 0) data-on @endif @if ($pct >= 70) data-hot @endif style="--p: {{ $pct }}; --c: {{ $loop->index }}" title="{{ $v }} of {{ $row['pcs'] }} PCs" translate="no">{{ $v }}</span>
                        @endforeach
                    </div>
                @empty
                    <p class="cr-hf__none"><span>No sessions have run yet</span></p>
                @endforelse
            </div>
        </div>
    </div>

    <div class="cr-hf__runs">
        <h3>Recent sessions</h3>
        <p class="cr-hf__tz">@if ($orgTz)<span>Times are shown in the time zone</span> <span translate="no">{{ $tz }}</span>@else<span>Times are shown in the time zone of your browser:</span> <span translate="no" data-browser-zone>{{ $tz }}</span>@endif</p>
        <ol>
            @forelse ($runs as $run)
                <li style="--r: {{ $loop->index }}">
                    <span class="cr-hf__when" translate="no" data-utc="{{ $run->starts_at->utc()->toIso8601String() }}" data-fmt="datetime">{{ $run->starts_at->timezone($tz)->format('Y-m-d H:i') }}</span>
                    <span class="cr-hf__what"><strong translate="no">{{ $run->title }}</strong> <span translate="no">{{ $rooms[$run->room_id]->name ?? '' }}</span></span>
                    <span class="cr-hf__who"><span>{{ $summary[$run->id]['students'] ?? 0 }} {{ ($summary[$run->id]['students'] ?? 0) === 1 ? 'user' : 'users' }} on {{ $summary[$run->id]['pcs'] ?? 0 }} {{ ($summary[$run->id]['pcs'] ?? 0) === 1 ? 'PC' : 'PCs' }}</span></span>
                </li>
            @empty
                <li class="cr-hf__none"><span>No sessions have run yet</span></li>
            @endforelse
        </ol>
    </div>
</section>

<style>
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is([data-usage-summary], [data-occupancy], [data-run-usage]) { display: none !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf.mu-only { display: grid !important; grid-template-columns: minmax(0, 1fr); gap: 16px; font-family: var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf > :is(header, .cr-hf__floor, .cr-hf__runs) { position: relative; isolation: isolate; border-radius: var(--lg-r-xl); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur);
        border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); animation: cr-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 14px; padding: 16px 22px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__nums { display: flex; flex-wrap: wrap; gap: 28px; margin: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__nums > div { display: flex; flex-direction: column-reverse; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__nums dd { margin: 0; font-size: 32px; font-weight: 750; letter-spacing: -.04em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__nums dt { font-size: 11.5px; font-weight: 650; letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__seg { display: inline-flex; padding: 4px; gap: 2px; border-radius: 999px; background: rgba(255, 255, 255, .1); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__seg a:is(:link, :visited) { min-width: 52px; padding: 8px 16px; border-radius: 999px; text-align: center; font-size: 14px; font-weight: 650; color: var(--lg-text-2) !important; text-decoration: none; transition: background-color .25s var(--lg-spring), transform .25s var(--lg-spring); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__seg a[aria-current="true"] { background: var(--lg-control-on); color: var(--lg-on-light) !important; box-shadow: 0 4px 12px rgba(0, 0, 0, .3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__seg a:active { transform: scale(.94); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__floor { padding: 20px 22px 24px; animation-delay: .07s !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf h3 { margin: 0 0 14px; font-size: 13px; font-weight: 650; letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__scroll { overflow-x: auto; padding-bottom: 6px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__grid { display: grid; gap: 8px; min-width: 760px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.cr-hf__axis, .cr-hf__row) { display: grid; grid-template-columns: 150px repeat(17, minmax(0, 1fr)); gap: 6px; align-items: center; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__axis span { text-align: center; font-size: 11.5px; color: var(--lg-text-3); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__row { animation: cr-rise .5s var(--lg-spring) backwards; animation-delay: calc(var(--r, 0) * 70ms + 140ms); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__room { display: grid; min-width: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__room strong { font-size: 15px; overflow-wrap: anywhere; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__room span { font-size: 12px; color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-lamp { aspect-ratio: 1; display: grid; place-items: center; border-radius: 12px; font-size: 12px; font-weight: 700; font-variant-numeric: tabular-nums; color: transparent;
        background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .06); transition: transform .25s var(--lg-spring); animation: cr-lamp .5s var(--lg-spring) backwards; animation-delay: calc(var(--c, 0) * 18ms + var(--r, 0) * 40ms + 200ms); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-lamp[data-on] { color: var(--lg-on-light); background: rgba(255, 255, 255, calc(.22 + var(--p) * .0072)); border-color: rgba(255, 255, 255, .5); box-shadow: 0 0 calc(var(--p) * .2px) rgba(255, 255, 255, .35); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-lamp[data-on]:not([data-hot]) { color: var(--lg-text); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-lamp[data-hot] { box-shadow: 0 0 0 2px var(--lg-ok), 0 0 18px rgba(255, 255, 255, .4); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-lamp:hover { transform: scale(1.18); position: relative; z-index: 2; color: var(--lg-text); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-lamp[data-on]:hover { color: var(--lg-on-light); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__none { margin: 0; color: var(--lg-text-2); list-style: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__runs { padding: 20px 22px; animation-delay: .14s !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__tz { margin: -6px 0 12px; font-size: 13px; color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__runs ol { list-style: none; margin: 0; padding: 0 0 0 20px; position: relative; display: grid; gap: 4px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__runs ol::before { content: ""; position: absolute; left: 5px; top: 10px; bottom: 10px; width: 2px; border-radius: 2px; background: linear-gradient(180deg, rgba(255, 255, 255, .5), rgba(255, 255, 255, .08)); transform-origin: top; animation: cr-line 1s var(--lg-spring) .3s both; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__runs li { position: relative; display: grid; grid-template-columns: 150px minmax(0, 1fr) auto; gap: 12px; align-items: baseline; padding: 10px 14px; border-radius: 16px; animation: cr-rise .5s var(--lg-spring) backwards; animation-delay: calc(var(--r, 0) * 50ms + 250ms); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__runs li::before { content: ""; position: absolute; left: -20px; top: 17px; width: 12px; height: 12px; border-radius: 50%; background: #f4f4f5; box-shadow: 0 0 0 4px rgba(255, 255, 255, .15); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__runs li:hover { background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__when { font-size: 13.5px; color: var(--lg-text-2); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__what { overflow-wrap: anywhere; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__what span { color: var(--lg-text-2); margin-left: 6px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__who { font-size: 13.5px; color: var(--lg-text-2); }
    @keyframes cr-lamp { from { opacity: 0; transform: scale(.4); } to { opacity: 1; transform: none; } }
    @keyframes cr-line { from { transform: scaleY(0); } to { transform: scaleY(1); } }
    @media (max-width: 640px) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf__runs li { grid-template-columns: 1fr; gap: 2px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf *, html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-hf > * { animation: none !important; transition: none !important; }
    }
</style>
