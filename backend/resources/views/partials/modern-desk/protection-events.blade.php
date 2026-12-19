{{--
    Modern view, Protection > History: the "Flight recorder". Included by admin/protection/events.blade.php with its $events, $trend, $filters,
    $fromInput, $toInput and $activeSeverity. The 14 day chart grows bar by bar, a severity segmented control narrows the list, and every
    event is a row of one inset list with a state dot, what happened, where and when (details still fold open). Same data, filters and
    pagination as the classic table, which is hidden in the modern view together with its chart and number row.
--}}
@php
    use App\Support\Protection\ProtectionFormat;

    $muMax = max(1, collect($trend)->max(fn ($day) => $day['info'] + $day['warning'] + $day['critical']));
    $muSum = fn (string $k) => (int) collect($trend)->sum($k);
    $muQuery = request()->query();
    unset($muQuery['page']);
    $muSevUrl = fn (?string $sev) => route('admin.protection.events', array_filter(array_merge($muQuery, ['severity' => $sev]), fn ($v) => $v !== null && $v !== ''));
    $muBare = array_diff_key($filters, ['order' => 1]) === [] && $fromInput === '' && $toInput === '';
@endphp

<section class="mu-only mu-ev" data-mu-desk="protection-events" aria-label="Flight recorder">
    <div class="mu-ev-chart mu-lg">
        <div class="mu-ev-head">
            <h2>Last 14 days</h2>
            <ul class="mu-ev-key">
                <li><i data-sev="info"></i><span>info</span> <b translate="no">{{ number_format($muSum('info')) }}</b></li>
                <li><i data-sev="warning"></i><span>warning</span> <b translate="no">{{ number_format($muSum('warning')) }}</b></li>
                <li><i data-sev="critical"></i><span>critical</span> <b translate="no">{{ number_format($muSum('critical')) }}</b></li>
            </ul>
        </div>
        <div class="mu-ev-bars" role="img" aria-label="Protection events per day, split by severity">
            @foreach ($trend as $day)
                @php $dayTotal = $day['info'] + $day['warning'] + $day['critical']; @endphp
                <div class="mu-ev-day" style="--mu-i: {{ $loop->index }}; --mu-h: {{ $dayTotal === 0 ? 0 : max(5, round($dayTotal / $muMax * 100, 1)) }}%" title="{{ $day['date'] }}: {{ $dayTotal }} events ({{ $day['critical'] }} critical, {{ $day['warning'] }} warning, {{ $day['info'] }} info)">
                    <div class="mu-ev-col">
                        @if ($dayTotal > 0)
                            <div class="mu-ev-stack">
                                @if ($day['critical'] > 0)<i data-sev="critical" style="flex: {{ $day['critical'] }}"></i>@endif
                                @if ($day['warning'] > 0)<i data-sev="warning" style="flex: {{ $day['warning'] }}"></i>@endif
                                @if ($day['info'] > 0)<i data-sev="info" style="flex: {{ $day['info'] }}"></i>@endif
                            </div>
                        @endif
                    </div>
                    <small translate="no">{{ substr($day['date'], 5) }}</small>
                </div>
            @endforeach
        </div>
    </div>

    <div class="mu-ev-list mu-lg">
        <div class="mu-ev-head">
            <nav class="mu-ev-seg" aria-label="Severity">
                <a href="{{ $muSevUrl(null) }}" class="{{ $activeSeverity === [] ? 'is-on' : '' }}">Any severity</a>
                @foreach (['critical', 'warning', 'info'] as $sev)
                    <a href="{{ $muSevUrl($sev) }}" class="{{ $activeSeverity === [$sev] ? 'is-on' : '' }}" data-seg-severity="{{ $sev }}"><i data-sev="{{ $sev }}"></i><span>{{ $sev }}</span></a>
                @endforeach
            </nav>
            <p>@if ($events->total() > 0)Showing {{ $events->firstItem() }}-{{ $events->lastItem() }} of {{ number_format($events->total()) }}@else No events to show @endif</p>
        </div>

        @if ($events->total() === 0)
            <div class="mu-ev-empty">
                <x-icon name="history" :size="30" />
                <strong>{{ $muBare ? 'No protection event has been recorded yet' : 'No event matches these filters' }}</strong>
                <span>Events arrive with device reports and when the server sees a status change. Old events are pruned after the retention period set in Protection Settings.</span>
            </div>
        @else
            <ol class="mu-ev-rows">
                @foreach ($events as $event)
                    <li class="mu-ev-row" data-mu-event-row="{{ $event['id'] }}" data-sev="{{ $event['severity'] }}">
                        <i class="mu-ev-dot" data-sev="{{ $event['severity'] }}" aria-hidden="true"></i>
                        <div class="mu-ev-main">
                            <p class="mu-ev-title"><strong title="{{ $event['type'] }}">{{ ProtectionFormat::eventTypeLabel($event['type']) }}</strong> <span class="mu-ev-sev" data-sev="{{ $event['severity'] }}">{{ $event['severity'] }}</span></p>
                            @if ($event['message'])<p class="mu-ev-msg">{{ $event['message'] }}</p>@endif
                            @if (! empty($event['details']))<details class="mu-ev-details"><summary>details</summary><pre>{{ ProtectionFormat::json($event['details']) }}</pre></details>@endif
                            <p class="mu-ev-meta"><a href="{{ route('admin.protection.devices.show', ['deviceId' => $event['device_id']]) }}">{{ $event['hostname'] ?? $event['device_id'] }}</a> <span>{{ $event['source'] }}</span></p>
                        </div>
                        <div class="mu-ev-when"><x-protection.time :value="$event['occurred_at']" /><small><span>Received</span> <x-protection.time :value="$event['received_at']" :relative="false" /></small></div>
                    </li>
                @endforeach
            </ol>
            <div class="mu-ev-pager">{{ $events->links('admin.protection.partials.pagination') }}</div>
        @endif
    </div>
</section>

<style>
    html[data-ui="modern"] [data-x-classic-ev] { display: none !important; }
    html[data-ui="modern"] .mu-only.mu-ev { display: grid !important; grid-template-columns: minmax(0, 1fr); gap: 16px; font-family: var(--lg-font); }
    html[data-ui="modern"] .mu-ev-chart, html[data-ui="modern"] .mu-ev-list { border-radius: var(--lg-r-xl); padding: 22px 24px; animation: mu-ev-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mu-ev-list { padding: 14px 10px 10px; animation-delay: .1s; }
    html[data-ui="modern"] .mu-ev-chart .mu-ev-head { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 8px 18px; }
    html[data-ui="modern"] .mu-ev-chart h2 { margin: 0; font-size: 1.25rem; font-weight: 700; letter-spacing: -.02em; }
    html[data-ui="modern"] .mu-ev-key { list-style: none; display: flex; flex-wrap: wrap; gap: 4px 16px; margin: 0; padding: 0; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-ev-key li { display: inline-flex; align-items: center; gap: 7px; }
    html[data-ui="modern"] .mu-ev-key b { color: var(--lg-text); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-ev i[data-sev] { display: inline-block; width: 9px; height: 9px; border-radius: 50%; background: #d4d4d8; }
    html[data-ui="modern"] .mu-ev i[data-sev="warning"] { background: var(--lg-warn); }
    html[data-ui="modern"] .mu-ev i[data-sev="critical"] { background: var(--lg-bad); }
    html[data-ui="modern"] .mu-ev-bars { display: grid; grid-template-columns: repeat(14, minmax(0, 1fr)); gap: 8px; margin-top: 16px; }
    html[data-ui="modern"] .mu-ev-day { display: grid; gap: 6px; justify-items: center; }
    html[data-ui="modern"] .mu-ev-col { width: 100%; height: 120px; display: flex; align-items: flex-end; border-radius: 12px; background: rgba(255, 255, 255, .06); overflow: hidden; }
    html[data-ui="modern"] .mu-ev-stack { width: 100%; height: var(--mu-h); display: flex; flex-direction: column; gap: 2px; transform-origin: bottom; animation: mu-ev-grow .8s var(--lg-spring) backwards; animation-delay: calc(150ms + var(--mu-i, 0) * 45ms); }
    html[data-ui="modern"] .mu-ev .mu-ev-stack i[data-sev] { display: block; width: 100%; height: auto; min-height: 3px; border-radius: 6px; }
    html[data-ui="modern"] .mu-ev-day small { font-size: 11px; color: var(--lg-text-3); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-ev-list .mu-ev-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px 16px; padding: 4px 14px 12px; }
    html[data-ui="modern"] .mu-ev-list .mu-ev-head p { margin: 0; font-size: 13px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-ev-seg { display: inline-flex; gap: 3px; padding: 4px; border-radius: 999px; background: rgba(0, 0, 0, .22); max-width: 100%; overflow-x: auto; scrollbar-width: none; }
    html[data-ui="modern"] .mu-ev-seg a:is(:link, :visited) { display: inline-flex; align-items: center; gap: 7px; min-height: 32px; padding: 0 14px; border-radius: 999px; font-size: 13px; font-weight: 600; white-space: nowrap; color: var(--lg-text-2); text-decoration: none; transition: background .3s var(--lg-spring), transform .25s var(--lg-spring); }
    html[data-ui="modern"] .mu-ev-seg a[data-seg-severity] { text-transform: capitalize; }
    html[data-ui="modern"] .mu-ev-seg a:hover { background: rgba(255, 255, 255, .1); color: var(--lg-text); }
    html[data-ui="modern"] .mu-ev-seg a:active { transform: scale(.96); }
    html[data-ui="modern"] .mu-ev-seg a.is-on:is(:link, :visited) { background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .mu-ev-seg a:focus-visible { outline: 2px solid var(--lg-text); outline-offset: 1px; }
    html[data-ui="modern"] .mu-ev-rows { list-style: none; margin: 0; padding: 0; }
    html[data-ui="modern"] .mu-ev-row { display: grid; grid-template-columns: 14px minmax(0, 1fr) auto; gap: 14px; align-items: start; padding: 14px 14px; border-radius: var(--lg-r-md); transition: background .2s; }
    html[data-ui="modern"] .mu-ev-row:hover { background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mu-ev-row + .mu-ev-row { box-shadow: 0 -1px 0 var(--lg-sep); }
    html[data-ui="modern"] .mu-ev-dot { margin-top: 5px; }
    html[data-ui="modern"] .mu-ev-dot[data-sev="critical"], html[data-ui="modern"] .mu-ev-dot[data-sev="warning"] { animation: mu-ev-pulse 2.4s ease-in-out infinite; }
    html[data-ui="modern"] .mu-ev-main { min-width: 0; display: grid; gap: 3px; }
    html[data-ui="modern"] .mu-ev-main p { margin: 0; }
    html[data-ui="modern"] .mu-ev-title { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; font-size: 14.5px; color: var(--lg-text); }
    html[data-ui="modern"] .mu-ev-sev { font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-ev-sev[data-sev="warning"] { color: var(--lg-warn); }
    html[data-ui="modern"] .mu-ev-sev[data-sev="critical"] { color: var(--lg-bad); }
    html[data-ui="modern"] .mu-ev-msg { font-size: 13.5px; line-height: 1.45; color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-ev-meta { display: flex; flex-wrap: wrap; gap: 4px 12px; font-size: 12.5px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-ev-meta a { color: var(--lg-text); font-weight: 600; text-decoration: none; }
    html[data-ui="modern"] .mu-ev-meta a:hover { text-decoration: underline; text-underline-offset: 3px; }
    html[data-ui="modern"] .mu-ev-details summary { cursor: pointer; font-size: 12px; color: var(--lg-text-3); text-decoration: underline; text-underline-offset: 3px; width: fit-content; }
    html[data-ui="modern"] .mu-ev-details pre { margin: 6px 0 0; padding: 10px 12px; max-height: 240px; overflow: auto; border-radius: var(--lg-r-sm); background: rgba(0, 0, 0, .3); color: var(--lg-text-2); font-size: 12px; white-space: pre-wrap; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-ev-when { display: grid; justify-items: end; gap: 3px; text-align: right; font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-ev-when small { font-size: 11.5px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-ev-empty { display: grid; justify-items: center; gap: 6px; padding: 36px 18px; text-align: center; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-ev-empty strong { color: var(--lg-text); }
    html[data-ui="modern"] .mu-ev-pager { padding: 12px 14px 6px; }
    @keyframes mu-ev-rise { from { opacity: 0; transform: translateY(16px); } to { opacity: 1; transform: none; } }
    @keyframes mu-ev-grow { from { transform: scaleY(0); } to { transform: none; } }
    @keyframes mu-ev-pulse { 50% { opacity: .35; } }
    @media (max-width: 640px) {
        html[data-ui="modern"] .mu-ev-chart { padding: 16px 12px; }
        html[data-ui="modern"] .mu-ev-bars { gap: 4px; }
        html[data-ui="modern"] .mu-ev-day small { font-size: 9px; }
        html[data-ui="modern"] .mu-ev-row { grid-template-columns: 12px minmax(0, 1fr); padding: 12px 8px; }
        html[data-ui="modern"] .mu-ev-when { grid-column: 2; justify-items: start; text-align: left; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-ev, html[data-ui="modern"] .mu-ev * { animation: none !important; transition: none !important; }
    }
</style>
