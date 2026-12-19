{{--
    Modern view, Rooms bookings: "The agenda". Coming-up sessions read like a day-by-day agenda in a calendar app: a big date on the left of each day,
    then one glass row per session with its time span, room, strict mark and live state, and the series (recurring sessions) as a compact list on
    the side. Included by admin/classroom/timetable.blade.php, so it reads that view's $runs, $sessions, $rooms, $tz, $orgTz, $can. The cancel and end
    buttons are the classic forms (same routes, CSRF and confirmation texts). Session titles and room names are typed data and are always escaped.
    The times carry data-utc, so the page's own script shows them in the browser time zone when the organization has none. Shown only in the modern
    view (.mu-only); it replaces the classic number cards and the two lists (data-bookings-summary, data-upcoming-runs, data-sessions). The "Add a
    session" form stays the classic one, restyled as a sheet by the rules below.
--}}
@php
    $tgLocale = app()->getLocale();
    $tgDays = $runs->groupBy(fn ($run) => $run->starts_at->copy()->timezone($tz)->format('Y-m-d'));
@endphp
<section class="mu-only cr-ag" data-mu-desk="classroom-agenda" aria-label="Bookings">
    <div class="cr-ag__main">
        <p class="cr-ag__tz">@if ($orgTz)<span>Times are shown in the time zone</span> <span translate="no">{{ $tz }}</span>@else<span>Times are shown in the time zone of your browser:</span> <span translate="no" data-browser-zone>{{ $tz }}</span>@endif</p>
        @forelse ($tgDays as $tgDay => $tgRuns)
            @php $tgDate = \Carbon\Carbon::createFromFormat('Y-m-d', $tgDay, $tz)->locale($tgLocale); @endphp
            <div class="cr-ag__day" style="--d: {{ $loop->index }}" data-ag-day="{{ $tgDay }}">
                <div class="cr-ag__date" aria-hidden="true" translate="no"><b>{{ $tgDate->format('j') }}</b><span>{{ $tgDate->isoFormat('ddd MMM') }}</span></div>
                <ol class="cr-ag__list">
                    @foreach ($tgRuns as $run)
                        <li class="cr-ev" data-ag-start="{{ $run->starts_at->utc()->toIso8601String() }}" data-state="{{ $run->state }}" @if ($run->exam_mode) data-strict @endif style="--e: {{ $loop->index }}">
                            <div class="cr-ev__time" translate="no"><span data-utc="{{ $run->starts_at->utc()->toIso8601String() }}" data-fmt="time">{{ $run->starts_at->timezone($tz)->format('H:i') }}</span><span data-utc="{{ $run->ends_at->utc()->toIso8601String() }}" data-fmt="time">{{ $run->ends_at->timezone($tz)->format('H:i') }}</span></div>
                            <div class="cr-ev__what">
                                <strong translate="no">{{ $run->title }}</strong>
                                <span class="cr-ev__meta"><span translate="no">{{ $rooms[$run->room_id]->name ?? '' }}</span>
                                    <em class="cr-ev__state"><i aria-hidden="true"></i><span>{{ $run->state }}</span></em>
                                    @if ($run->exam_mode)<em class="cr-ev__strict"><i aria-hidden="true"></i><span>strict session</span></em>@endif
                                </span>
                            </div>
                            @if ($can['manage'])
                                <form class="cr-ev__act" method="post" action="{{ route('admin.classroom.runs.cancel', ['runId' => $run->id]) }}" onsubmit="return confirm('{{ $run->state === 'active' ? 'End this session now?' : 'Cancel this session?' }}');">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">{{ $run->state === 'active' ? 'End now' : 'Cancel this one' }}</button></form>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </div>
        @empty
            <div class="cr-ag__empty"><span>Nothing scheduled.</span></div>
        @endforelse
    </div>

    <aside class="cr-ag__series" aria-label="Scheduled sessions">
        <h3>Scheduled sessions</h3>
        <ul>
            @forelse ($sessions as $s)
                <li>
                    <strong translate="no">{{ $s->title }}@if ($s->course_code) <small>({{ $s->course_code }})</small>@endif</strong>
                    <span class="cr-ag__sub"><span translate="no">{{ $rooms[$s->room_id]->name ?? '' }}</span> · <span>{{ $s->duration_minutes }} min</span> · @if ($s->recurrence === 'none')<span>once</span>@else<span>{{ $s->recurrence }} until {{ $s->recurrence_until?->format('Y-m-d') }}</span>@endif</span>
                    @if ($can['manage'])<form method="post" action="{{ route('admin.classroom.timetable.cancel', ['sessionId' => $s->id]) }}" onsubmit="return confirm('Cancel this whole session series? Every coming session of it is canceled.');">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Cancel series</button></form>@endif
                </li>
            @empty
                <li class="cr-ag__none"><span>No sessions yet</span></li>
            @endforelse
        </ul>
    </aside>
</section>
@unless ($orgTz)
    {{-- No organization time zone: the times follow the browser, so the days must too. Each session moves under the day it starts on in the
         browser's zone (a session at 22:22 UTC is on the next day in Nicosia), and the big date of each day is redrawn in that zone. --}}
    <script>
        (function () {
            var main = document.querySelector('[data-mu-desk="classroom-agenda"] .cr-ag__main'); if (!main) { return; }
            var days = Array.prototype.slice.call(main.querySelectorAll('[data-ag-day]')); if (!days.length) { return; }
            var lang = document.documentElement.lang || undefined;
            function p(v) { return (v < 10 ? '0' : '') + v; }
            function key(d) { return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()); }
            function tile(day, k) {
                var parts = k.split('-'), d = new Date(+parts[0], +parts[1] - 1, +parts[2]);
                var box = day.querySelector('.cr-ag__date'); if (!box) { return; }
                box.querySelector('b').textContent = String(d.getDate());
                try { box.querySelector('span').textContent = new Intl.DateTimeFormat(lang, { weekday: 'short' }).format(d) + ' ' + new Intl.DateTimeFormat(lang, { month: 'short' }).format(d); } catch (e) { }
            }
            var byKey = {};
            days.forEach(function (day) { byKey[day.getAttribute('data-ag-day')] = day; });
            var moved = false;
            main.querySelectorAll('li[data-ag-start]').forEach(function (li) {
                var d = new Date(li.getAttribute('data-ag-start')); if (isNaN(d)) { return; }
                var k = key(d), home = li.closest('[data-ag-day]');
                if (!home || home.getAttribute('data-ag-day') === k) { return; }
                var target = byKey[k];
                if (!target) {
                    target = home.cloneNode(true);
                    target.setAttribute('data-ag-day', k);
                    target.querySelector('.cr-ag__list').innerHTML = '';
                    byKey[k] = target;
                }
                target.querySelector('.cr-ag__list').appendChild(li);
                moved = true;
            });
            if (!moved) { return; }
            Object.keys(byKey).sort().forEach(function (k) {
                var day = byKey[k], list = day.querySelector('.cr-ag__list');
                if (!list.children.length) { day.remove(); return; }
                Array.prototype.slice.call(list.children).sort(function (x, y) { return new Date(x.getAttribute('data-ag-start')) - new Date(y.getAttribute('data-ag-start')); }).forEach(function (li) { list.appendChild(li); });
                tile(day, k);
                main.appendChild(day);
            });
        })();
    </script>
@endunless

<style>
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag.mu-only { display: grid !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is([data-bookings-summary], [data-upcoming-runs], [data-sessions]) { display: none !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag { display: grid; grid-template-columns: minmax(0, 1fr) minmax(260px, 340px); gap: 18px; align-items: start; font-family: var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__main { display: grid; gap: 18px; min-width: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__tz { margin: 0; padding: 0 6px; font-size: 13px; color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__day { display: grid; grid-template-columns: 84px minmax(0, 1fr); gap: 14px; animation: cr-rise .6s var(--lg-spring) backwards; animation-delay: calc(var(--d, 0) * 80ms); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__date { position: sticky; top: 8px; align-self: start; display: grid; justify-items: center; padding: 12px 0; border-radius: var(--lg-r-lg); background: var(--lg-fill), var(--lg-tint); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__date b { font-size: 34px; line-height: 1; font-weight: 750; letter-spacing: -.04em; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__date span { margin-top: 4px; font-size: 12px; font-weight: 650; letter-spacing: .05em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__list { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; min-width: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ev { position: relative; isolation: isolate; display: grid; grid-template-columns: 70px minmax(0, 1fr) auto; align-items: center; gap: 14px; padding: 14px 18px; border-radius: var(--lg-r-lg);
        background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); transition: transform .3s var(--lg-spring); animation: cr-rise .5s var(--lg-spring) backwards; animation-delay: calc(var(--d, 0) * 80ms + var(--e, 0) * 50ms + 80ms); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ev:hover { transform: translateX(4px); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ev[data-state="active"] { border-color: rgba(255, 255, 255, .55); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ev__time { display: grid; font-size: 17px; font-weight: 700; letter-spacing: -.02em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ev__time span + span { font-size: 13px; font-weight: 500; color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ev__what { display: grid; gap: 4px; min-width: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ev__what strong { font-size: 17px; font-weight: 650; letter-spacing: -.015em; overflow-wrap: anywhere; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ev__meta { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; font-size: 13.5px; color: var(--lg-text-2); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.cr-ev__state, .cr-ev__strict) { display: inline-flex; align-items: center; gap: 7px; font-style: normal; font-size: 12.5px; font-weight: 650; padding: 3px 11px; border-radius: 999px; background: var(--lg-control); border: 1px solid var(--lg-sep); text-transform: capitalize; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.cr-ev__state, .cr-ev__strict) i { width: 8px; height: 8px; border-radius: 50%; background: #a1a1aa; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ev[data-state="active"] .cr-ev__state i { background: var(--lg-ok); animation: cr-pulse 1.8s ease-in-out infinite; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ev__strict { text-transform: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ev__strict i { background: var(--lg-warn); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag :is(.pr-btn) { border-radius: 999px; min-height: 38px; padding-inline: 18px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__empty { padding: 36px; text-align: center; border-radius: var(--lg-r-xl); color: var(--lg-text-2); background: rgba(255, 255, 255, .05); border: 1px dashed rgba(255, 255, 255, .25); }
    {{-- Series --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__series { position: sticky; top: 8px; display: grid; gap: 10px; padding: 18px; border-radius: var(--lg-r-xl); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); animation: cr-rise .6s var(--lg-spring) .15s backwards; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__series h3 { margin: 0 4px; font-size: 13px; font-weight: 650; letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__series ul { list-style: none; margin: 0; padding: 0; border-radius: var(--lg-r-md); overflow: hidden; background: rgba(255, 255, 255, .06); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__series li { display: grid; gap: 4px; padding: 12px 16px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__series li + li { border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__series li strong { font-size: 15px; overflow-wrap: anywhere; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__series small { font-weight: 500; color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__sub { font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__series form { margin-top: 4px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__none { color: var(--lg-text-2); }

    {{-- The Add a session form, restyled in place as a sheet of inset rows --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-new-session] { border-radius: var(--lg-r-xl); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-new-session] form { gap: 0 !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-new-session] form > label { display: grid; grid-template-columns: minmax(120px, 36%) minmax(0, 1fr); align-items: center; gap: 4px 14px; padding: 8px 4px; border-top: 1px solid var(--lg-sep); font-size: 14px; font-weight: 600; color: var(--lg-text-2) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-new-session] form > label:first-of-type { border-top: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-new-session] form > p, html[data-ui="modern"][data-theme] body.admin-layout-shell [data-new-session] form > div:last-child { grid-column: 1 / -1; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-new-session] form > label [role="alert"] { grid-column: 2; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-new-session] form > div:last-child { padding-top: 12px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-new-session] button[type="submit"] { border-radius: 999px; min-height: 46px; padding-inline: 28px; font-weight: 650; }

    @media (max-width: 1100px) { html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag { grid-template-columns: 1fr; } html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__series { position: static; } }
    @media (max-width: 640px) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__day { grid-template-columns: 1fr; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ag__date { position: static; grid-auto-flow: column; justify-content: start; gap: 10px; padding: 10px 16px; align-items: baseline; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ev { grid-template-columns: 1fr; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ev__time { grid-auto-flow: column; justify-content: start; gap: 8px; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell [data-new-session] form > label { grid-template-columns: 1fr; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.cr-ag__day, .cr-ev, .cr-ag__series) { animation: none !important; transition: none !important; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-ev__state i { animation: none !important; }
    }
</style>
