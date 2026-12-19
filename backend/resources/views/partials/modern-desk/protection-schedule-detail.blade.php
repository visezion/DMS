{{--
    Modern view, Workstation Protection > Maintenance > one schedule: the "window card". A 24-hour dial with the window drawn as an arc (its start time in
    the middle), the repeat as a sentence with the weekdays lit, then the target, the last run, the tasks as a numbered list and how each device is
    handled as an inset list. The status strip above it (partials/modern-desk/protection-admin-strip) carries state, next run, window and task count;
    the header buttons (Pause, Edit, Delete) and the run history stay the classic ones. Modern view only (.mu-only).
    Included by admin/protection/schedule-detail.blade.php; reads $schedule, $taskLines, $next, $overdue.
--}}
@php
    use App\Support\Protection\ProtectionFormat;

    $psRule = (array) ($schedule['recurrence'] ?? []);
    $psType = (string) ($psRule['type'] ?? '');
    $psDays = array_map('intval', (array) ($psRule['weekdays'] ?? []));
    $psNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
    $psTime = (string) ($schedule['local_start_time'] ?? '');
    $psDur = max(0, min(1440, (int) ($schedule['duration_minutes'] ?? 0)));
    $psStart = preg_match('/^(\d{1,2}):(\d{2})/', $psTime, $m) === 1 ? ((int) $m[1]) * 60 + (int) $m[2] : 0;
    $psEnd = $psStart + $psDur;
    $psEndLabel = sprintf('%02d:%02d', intdiv($psEnd % 1440, 60), $psEnd % 60);
    $psC = 2 * M_PI * 52;
    $psDash = round($psC * $psDur / 1440, 2);
    $psRot = round($psStart / 1440 * 360 - 90, 2);
    $psSummary = (array) ($schedule['execution_summary'] ?? []);
@endphp
<section class="mu-only psd-root" data-mu-desk="protection-schedule" aria-label="Schedule">
    <div class="psd-when psd-glass">
        <div class="psd-dial" style="--c: {{ round($psC, 2) }}; --dash: {{ $psDash }}">
            <svg viewBox="0 0 160 160" aria-hidden="true" focusable="false">
                <circle class="psd-dial__track" cx="80" cy="80" r="52" />
                <circle class="psd-dial__arc" cx="80" cy="80" r="52" stroke-dasharray="{{ $psDash }} {{ round($psC, 2) }}" transform="rotate({{ $psRot }} 80 80)" />
                <g class="psd-dial__ticks" translate="no"><text x="80" y="9" text-anchor="middle">00</text><text x="152" y="80" text-anchor="middle">06</text><text x="80" y="152" text-anchor="middle">12</text><text x="8" y="80" text-anchor="middle">18</text></g>
            </svg>
            <div class="psd-dial__mid" translate="no"><b>{{ $psTime }}</b><span>&rarr; {{ $psEndLabel }}@if ($psEnd > 1440) +1 @endif</span></div>
        </div>
        <div class="psd-when__text">
            <p class="psd-cap"><x-icon name="calendar-clock" :size="14" /> <span>When</span></p>
            <h3>{{ ProtectionFormat::recurrence($schedule) }}</h3>
            <p class="psd-dim"><span>{{ ProtectionFormat::minutes($schedule['duration_minutes']) }}</span> <span>window</span></p>
            @if ($psType === 'weekly')
                <div class="psd-days" role="list">@foreach ($psNames as $n => $name)<span role="listitem" @if (in_array($n, $psDays, true)) class="is-on" @endif>{{ $name }}</span>@endforeach</div>
            @elseif ($psType === 'monthly')
                <div class="psd-days"><span class="is-on wide"><span>day</span> <b translate="no">{{ $psRule['day_of_month'] ?? '?' }}</b></span></div>
            @endif
        </div>
    </div>

    <div class="psd-grid">
        <div class="psd-glass psd-card">
            <p class="psd-cap"><x-icon name="monitor" :size="14" /> <span>Target</span></p>
            <h3>{{ $schedule['target']['name'] ?? 'Unknown target' }}</h3>
            <p class="psd-dim">({{ $schedule['target']['type'] }})</p>
            <p class="psd-cap psd-gap"><x-icon name="history" :size="14" /> <span>Last run</span></p>
            <div class="psd-last"><x-protection.time :value="$schedule['last_run_at']" />@if ($schedule['last_run_status'])<x-protection.badge>{{ $schedule['last_run_status'] }}</x-protection.badge>@endif</div>
            @if ($schedule['enabled'] && $next && $overdue)<p class="psd-warn"><x-icon name="triangle-alert" :size="14" /> <span>overdue: is the scheduler running?</span></p>@endif
        </div>

        <div class="psd-glass psd-card">
            <p class="psd-cap"><x-icon name="list-checks" :size="14" /> <span>Tasks</span></p>
            <ol class="psd-tasks">
                @foreach ($taskLines as $line)<li style="--i: {{ $loop->index }}"><b aria-hidden="true">{{ $loop->iteration }}</b><span>{{ $line }}</span></li>@endforeach
            </ol>
        </div>

        <div class="psd-glass psd-card">
            <p class="psd-cap"><x-icon name="settings" :size="14" /> <span>Options</span></p>
            <ul class="psd-rows">
                <li><span>{{ $schedule['require_no_users'] ? 'only when nobody is signed in' : 'starts even with users signed in' }}</span></li>
                <li><span>restart delay</span><b translate="no">{{ $schedule['restart_delay_seconds'] }} s</b></li>
                <li><span>devices at once</span><b translate="no">{{ $schedule['max_concurrency'] }}</b></li>
                <li><span>Lock users</span><em>@if ($schedule['lock_users'])<span>requested, but this engine build refuses it. Saving the schedule switches it off.</span>@else<span>not requested</span>@endif</em></li>
            </ul>
        </div>
    </div>
</section>

@once
<style>
    html[data-ui="modern"] [data-psd-classic] { display: none !important; }
    html[data-ui="modern"] .mu-only.psd-root { display: grid !important; gap: 14px; color: var(--lg-text); font-family: var(--lg-font); }
    html[data-ui="modern"] .psd-root :is(h3, p, ol, ul) { margin: 0; }
    html[data-ui="modern"] .psd-glass { position: relative; isolation: isolate; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); border-radius: var(--lg-r-xl); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"] .psd-glass::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .psd-when { display: flex; flex-wrap: wrap; align-items: center; gap: 22px 34px; padding: 24px 30px; animation: psd-rise .55s var(--lg-spring) backwards; }
    html[data-ui="modern"] .psd-dial { position: relative; flex: none; width: 190px; height: 190px; }
    html[data-ui="modern"] .psd-dial svg { width: 100%; height: 100%; }
    html[data-ui="modern"] .psd-dial__track { fill: none; stroke: rgba(0, 0, 0, .3); stroke-width: 12; }
    html[data-ui="modern"] .psd-dial__arc { fill: none; stroke: #f5f5f7; stroke-width: 12; stroke-linecap: round; filter: drop-shadow(0 0 6px rgba(255, 255, 255, .45)); animation: psd-draw 1.1s var(--lg-spring) .15s backwards; }
    html[data-ui="modern"] .psd-dial__ticks text { fill: var(--lg-text-3); font: 600 8px var(--lg-font); dominant-baseline: middle; }
    html[data-ui="modern"] .psd-dial__mid { position: absolute; inset: 0; display: grid; align-content: center; justify-items: center; gap: 2px; }
    html[data-ui="modern"] .psd-dial__mid b { font-size: 30px; font-weight: 700; letter-spacing: -.04em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .psd-dial__mid span { font-size: 13px; color: var(--lg-text-2); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .psd-when__text { flex: 1 1 280px; display: grid; gap: 8px; min-width: 0; }
    html[data-ui="modern"] .psd-when__text h3 { font-size: clamp(1.3rem, 1rem + 1vw, 1.8rem); font-weight: 700; letter-spacing: -.03em; line-height: 1.15; overflow-wrap: anywhere; }
    html[data-ui="modern"] .psd-cap { display: flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .psd-dim { color: var(--lg-text-2); font-size: 14px; }
    html[data-ui="modern"] .psd-days { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px; }
    html[data-ui="modern"] .psd-days > span { display: grid; place-items: center; min-width: 48px; height: 38px; padding: 0 12px; border-radius: 999px; background: var(--lg-control); border: 1px solid var(--lg-border); color: var(--lg-text-3); font-size: 13px; font-weight: 650; animation: psd-pop .4s var(--lg-spring) backwards; }
    html[data-ui="modern"] .psd-days > span:nth-child(2) { animation-delay: .04s; }
    html[data-ui="modern"] .psd-days > span:nth-child(3) { animation-delay: .08s; }
    html[data-ui="modern"] .psd-days > span:nth-child(4) { animation-delay: .12s; }
    html[data-ui="modern"] .psd-days > span:nth-child(5) { animation-delay: .16s; }
    html[data-ui="modern"] .psd-days > span:nth-child(6) { animation-delay: .2s; }
    html[data-ui="modern"] .psd-days > span:nth-child(7) { animation-delay: .24s; }
    html[data-ui="modern"] .psd-days > span.is-on { background: #f5f5f7; color: var(--lg-on-light); border-color: #fff; }
    html[data-ui="modern"] .psd-days > span.wide { display: inline-flex; gap: 6px; align-items: center; }
    html[data-ui="modern"] .psd-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 14px; align-items: start; }
    html[data-ui="modern"] .psd-card { display: grid; gap: 8px; padding: 20px 22px; animation: psd-rise .5s var(--lg-spring) .12s backwards; }
    html[data-ui="modern"] .psd-card:nth-child(2) { animation-delay: .18s; }
    html[data-ui="modern"] .psd-card:nth-child(3) { animation-delay: .24s; }
    html[data-ui="modern"] .psd-card h3 { font-size: 19px; font-weight: 650; letter-spacing: -.02em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .psd-gap { margin-top: 10px; }
    html[data-ui="modern"] .psd-last { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; font-size: 14px; }
    html[data-ui="modern"] .psd-warn { display: flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 999px; background: rgba(251, 113, 133, .14); color: var(--lg-bad); font-size: 12.5px; font-weight: 650; justify-self: start; }
    html[data-ui="modern"] .psd-tasks { list-style: none; padding: 0; display: grid; gap: 4px; }
    html[data-ui="modern"] .psd-tasks li { display: grid; grid-template-columns: 28px minmax(0, 1fr); gap: 10px; align-items: start; padding: 6px 0; font-size: 14px; animation: psd-rise .4s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 45ms + 250ms); overflow-wrap: anywhere; }
    html[data-ui="modern"] .psd-tasks li + li { box-shadow: inset 0 1px 0 var(--lg-sep); }
    html[data-ui="modern"] .psd-tasks b { display: grid; place-items: center; width: 26px; height: 26px; border-radius: 50%; background: var(--lg-control); border: 1px solid var(--lg-border); font-size: 12px; }
    html[data-ui="modern"] .psd-rows { list-style: none; padding: 0; display: grid; }
    html[data-ui="modern"] .psd-rows li { display: flex; justify-content: space-between; gap: 14px; padding: 9px 0; font-size: 14px; color: var(--lg-text-2); }
    html[data-ui="modern"] .psd-rows li + li { box-shadow: inset 0 1px 0 var(--lg-sep); }
    html[data-ui="modern"] .psd-rows b { color: var(--lg-text); font-weight: 650; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .psd-rows em { font-style: normal; color: var(--lg-text); text-align: right; font-size: 13px; }
    html[data-ui="modern"] .psd-history { border-radius: var(--lg-r-xl); }
    @keyframes psd-rise { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: none; } }
    @keyframes psd-pop { from { opacity: 0; transform: scale(.5); } to { opacity: 1; transform: none; } }
    @keyframes psd-draw { from { stroke-dasharray: 0 var(--c); } }
    @media (max-width: 640px) {
        html[data-ui="modern"] .psd-when { padding: 18px; justify-content: center; }
        html[data-ui="modern"] .psd-dial { width: 160px; height: 160px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] :is(.psd-when, .psd-card, .psd-dial__arc, .psd-days > span, .psd-tasks li) { animation: none !important; }
    }
</style>
@endonce
