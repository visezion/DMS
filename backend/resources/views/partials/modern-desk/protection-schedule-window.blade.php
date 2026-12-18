{{--
    Modern view, Workstation Protection > Maintenance > schedule form (create and edit): the "window planner". The form keeps all its fields and routes;
    this adds a live preview that sits beside it: the window drawn on a 24-hour track, a month calendar with the days a window opens, and the first
    five windows. It is drawn from the form's own fields in the browser (wall-clock time of the chosen zone, as the server uses it); the exact list
    for "now" is still the server's "Preview the next 5 windows". Fields that do not apply to the chosen repeat are dimmed (never disabled).
    The weekday boxes become day pills, the check boxes become switches, the five groups of fields are numbered. Modern view only (.mu-only).
    Included by admin/protection/schedule-form.blade.php; reads $weekdayNames.
--}}
<aside class="mu-only ps-view" data-ps-view aria-label="Maintenance window">
    <div class="ps-glass ps-card">
        <p class="ps-cap"><x-icon name="calendar-clock" :size="14" /> <span>Maintenance window</span></p>
        <div class="ps-time" aria-live="polite"><b data-ps-from translate="no">--:--</b><span aria-hidden="true">&rarr;</span><b data-ps-to translate="no">--:--</b><em data-ps-next-day hidden translate="no">+1</em></div>
        <p class="ps-sub"><span data-ps-len translate="no"></span> <span class="ps-dot" aria-hidden="true">&middot;</span> <span data-ps-zone translate="no"></span></p>
        <div class="ps-track" aria-hidden="true"><i class="ps-seg" data-ps-seg="a"></i><i class="ps-seg" data-ps-seg="b"></i></div>
        <div class="ps-ticks" aria-hidden="true" translate="no"><span>00</span><span>06</span><span>12</span><span>18</span><span>24</span></div>
    </div>
    <div class="ps-glass ps-card">
        <div class="ps-cal__bar">
            <button type="button" class="ps-nav" data-ps-prev aria-label="Previous month"><x-icon name="arrow-left" :size="16" /></button>
            <strong data-ps-month translate="no"></strong>
            <button type="button" class="ps-nav" data-ps-nextm aria-label="Next month"><x-icon name="arrow-right" :size="16" /></button>
        </div>
        <div class="ps-cal" data-ps-cal translate="no"></div>
    </div>
    <div class="ps-glass ps-card">
        <p class="ps-cap"><x-icon name="list-checks" :size="14" /> <span>First windows</span></p>
        <ol class="ps-next" data-ps-next translate="no"></ol>
        <p class="ps-empty" data-ps-none hidden><span>No window opens with these settings yet.</span></p>
        <p class="ps-note"><span>Estimated from the form. Use "Preview the next 5 windows" for the exact list.</span></p>
    </div>
</aside>

@once
<script>
    (function () {
        function init() {
            var form = document.querySelector('[data-ps-form]');
            var view = document.querySelector('[data-ps-view]');
            if (!form || !view) { return; }
            var lang = document.documentElement.lang || 'en';
            function f(name) { return form.querySelector('[name="' + name + '"]'); }
            function val(name) { var e = f(name); return e ? e.value : ''; }
            var DAY = 86400000;
            function parse(s) { var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s || ''); return m ? Date.UTC(+m[1], +m[2] - 1, +m[3]) : null; }
            function isoDow(t) { var d = new Date(t).getUTCDay(); return d === 0 ? 7 : d; }
            function monday(t) { return t - (isoDow(t) - 1) * DAY; }
            function daysIn(y, m) { return new Date(Date.UTC(y, m + 1, 0)).getUTCDate(); }
            function pad(n) { return (n < 10 ? '0' : '') + n; }
            function state() {
                var days = []; form.querySelectorAll('input[name="weekdays[]"]:checked').forEach(function (c) { days.push(+c.value); });
                return { type: val('recurrence_type') || 'once', every: Math.max(1, parseInt(val('recurrence_interval'), 10) || 1), start: parse(val('start_date')), end: parse(val('end_date')), days: days, dom: parseInt(val('day_of_month'), 10) || 0 };
            }
            function windows(st, max, until) {
                var out = []; if (st.start === null) { return out; }
                var lim = until === undefined ? Infinity : until;
                function ok(t) { return (st.end === null || t <= st.end) && t <= lim; }
                if (st.type === 'once') { if (ok(st.start)) { out.push(st.start); } return out; }
                if (st.type === 'daily') { for (var i = 0; i < 4000 && out.length < max; i++) { var t = st.start + i * st.every * DAY; if (!ok(t)) { break; } out.push(t); } return out; }
                if (st.type === 'weekly') {
                    var w0 = monday(st.start);
                    for (var j = 0; j < 4000 && out.length < max; j++) {
                        var d = st.start + j * DAY; if (!ok(d)) { break; }
                        var wk = Math.round((monday(d) - w0) / (7 * DAY));
                        if (wk % st.every === 0 && st.days.indexOf(isoDow(d)) !== -1) { out.push(d); }
                    }
                    return out;
                }
                if (st.type === 'monthly') {
                    var s0 = new Date(st.start); var y = s0.getUTCFullYear(); var mo = s0.getUTCMonth(); var want = st.dom || s0.getUTCDate();
                    for (var k = 0; k < 600 && out.length < max; k++) {
                        var mm = mo + k * st.every; var yy = y + Math.floor(mm / 12); var m2 = ((mm % 12) + 12) % 12;
                        var t2 = Date.UTC(yy, m2, Math.min(want, daysIn(yy, m2)));
                        if (t2 < st.start) { continue; }
                        if (!ok(t2)) { break; }
                        out.push(t2);
                    }
                }
                return out;
            }
            var viewMonth = null;
            function fmtLen(min) {
                try {
                    var h = Math.floor(min / 60), m = min % 60, parts = [];
                    if (h) { parts.push(new Intl.NumberFormat(lang, { style: 'unit', unit: 'hour', unitDisplay: 'short' }).format(h)); }
                    if (m || !h) { parts.push(new Intl.NumberFormat(lang, { style: 'unit', unit: 'minute', unitDisplay: 'short' }).format(m)); }
                    return parts.join(' ');
                } catch (e) { return min + ' min'; }
            }
            function render() {
                var st = state();
                // The window on the 24-hour track.
                var tm = /^(\d{1,2}):(\d{2})/.exec(val('local_start_time') || '');
                var dur = Math.min(1440, Math.max(0, parseInt(val('duration_minutes'), 10) || 0));
                var from = view.querySelector('[data-ps-from]'), to = view.querySelector('[data-ps-to]'), nd = view.querySelector('[data-ps-next-day]');
                var a = view.querySelector('[data-ps-seg="a"]'), b = view.querySelector('[data-ps-seg="b"]');
                if (tm) {
                    var s = (+tm[1]) * 60 + (+tm[2]); var e = s + dur; var over = e > 1440;
                    from.textContent = pad(Math.floor(s / 60)) + ':' + pad(s % 60);
                    var e2 = e % 1440; to.textContent = pad(Math.floor(e2 / 60)) + ':' + pad(e2 % 60);
                    nd.hidden = !(e >= 1440);
                    a.style.left = (s / 14.4) + '%'; a.style.width = (Math.min(e, 1440) - s) / 14.4 + '%';
                    b.style.left = '0%'; b.style.width = over ? ((e - 1440) / 14.4) + '%' : '0%';
                } else { from.textContent = '--:--'; to.textContent = '--:--'; a.style.width = '0%'; b.style.width = '0%'; nd.hidden = true; }
                view.querySelector('[data-ps-len]').textContent = dur ? fmtLen(dur) : '';
                view.querySelector('[data-ps-zone]').textContent = val('timezone');
                // Dim the fields that do not apply to this repeat.
                form.querySelectorAll('[data-ps-for]').forEach(function (n) { n.toggleAttribute('data-ps-off', n.getAttribute('data-ps-for').split(' ').indexOf(st.type) === -1); });
                // First windows.
                var list = view.querySelector('[data-ps-next]'); list.textContent = '';
                var first = windows(st, 5);
                var fmt = new Intl.DateTimeFormat(lang, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
                first.forEach(function (t, i) {
                    var li = document.createElement('li'); li.style.setProperty('--i', i);
                    var d = document.createElement('span'); d.textContent = fmt.format(new Date(t)); li.appendChild(d);
                    var tt = document.createElement('b'); tt.textContent = tm ? pad(+tm[1]) + ':' + tm[2] : ''; li.appendChild(tt);
                    list.appendChild(li);
                });
                view.querySelector('[data-ps-none]').hidden = first.length > 0;
                // Calendar: the month of the first window (or the start date), with prev and next.
                if (viewMonth === null) { var base = first[0] !== undefined ? first[0] : (st.start !== null ? st.start : Date.now()); var bd = new Date(base); viewMonth = [bd.getUTCFullYear(), bd.getUTCMonth()]; }
                var y = viewMonth[0], m = viewMonth[1];
                var first0 = Date.UTC(y, m, 1), last0 = Date.UTC(y, m, daysIn(y, m));
                var hits = {}; windows(st, 600, last0).forEach(function (t) { if (t >= first0) { hits[t] = true; } });
                var tail = {}; if (tm && dur && (+tm[1]) * 60 + (+tm[2]) + dur > 1440) { Object.keys(hits).forEach(function (t) { tail[+t + DAY] = true; }); }
                view.querySelector('[data-ps-month]').textContent = new Intl.DateTimeFormat(lang, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(first0));
                var cal = view.querySelector('[data-ps-cal]'); cal.textContent = '';
                var wd = new Intl.DateTimeFormat(lang, { weekday: 'narrow', timeZone: 'UTC' });
                for (var i = 0; i < 7; i++) { var h = document.createElement('i'); h.className = 'ps-cal__h'; h.textContent = wd.format(new Date(Date.UTC(2024, 0, 1 + i))); cal.appendChild(h); }
                for (var p = 1; p < isoDow(first0); p++) { cal.appendChild(document.createElement('span')); }
                for (var dd = 1; dd <= daysIn(y, m); dd++) {
                    var t3 = Date.UTC(y, m, dd); var c = document.createElement('span'); c.textContent = dd; c.className = 'ps-cal__d';
                    if (hits[t3]) { c.classList.add('is-win'); } else if (tail[t3]) { c.classList.add('is-tail'); }
                    cal.appendChild(c);
                }
            }
            var pv = view.querySelector('[data-ps-prev]'), nx = view.querySelector('[data-ps-nextm]');
            function shift(n) { if (viewMonth === null) { render(); } var d = new Date(Date.UTC(viewMonth[0], viewMonth[1] + n, 1)); viewMonth = [d.getUTCFullYear(), d.getUTCMonth()]; render(); }
            pv.addEventListener('click', function () { shift(-1); });
            nx.addEventListener('click', function () { shift(1); });
            var last = '';
            form.addEventListener('input', function (e) { var n = e.target && e.target.name; if (n === 'start_date' || n === 'recurrence_type') { viewMonth = null; } render(); });
            form.addEventListener('change', function (e) { var n = e.target && e.target.name; if (n === 'start_date' || n === 'recurrence_type') { viewMonth = null; } render(); });
            render();
        }
        if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
    })();
</script>
<style>
    html[data-ui="modern"] .ps-form { counter-reset: ps; }
    html[data-ui="modern"] .ps-glass { position: relative; isolation: isolate; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); border-radius: var(--lg-r-xl); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"] .ps-glass::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    @media (min-width: 1100px) {
        html[data-ui="modern"] .ps-form { display: grid; grid-template-columns: minmax(0, 1fr) 360px; column-gap: 28px; row-gap: 18px; align-items: start; }
        html[data-ui="modern"] .ps-form > * { margin: 0 !important; }
        html[data-ui="modern"] .ps-form > .ps-sec, html[data-ui="modern"] .ps-form > input { grid-column: 1; }
        html[data-ui="modern"] .ps-form > .ps-rail { grid-column: 2; grid-row: 1 / span 6; position: sticky; top: 12px; align-self: start; }
    }
    html[data-ui="modern"] .ps-sec { position: relative; counter-increment: ps; border-radius: var(--lg-r-xl); animation: ps-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"] .ps-sec:nth-of-type(2) { animation-delay: .05s; }
    html[data-ui="modern"] .ps-sec:nth-of-type(3) { animation-delay: .1s; }
    html[data-ui="modern"] .ps-sec:nth-of-type(4) { animation-delay: .15s; }
    html[data-ui="modern"] .ps-sec::before { content: counter(ps); position: absolute; right: 18px; top: 16px; display: grid; place-items: center; width: 26px; height: 26px; border-radius: 50%; background: var(--lg-control); border: 1px solid var(--lg-border); color: var(--lg-text-2); font: 700 12px var(--lg-font); }
    html[data-ui="modern"] .ps-sec [data-ps-for] { transition: opacity .3s ease; }
    html[data-ui="modern"] .ps-sec [data-ps-off] { opacity: .38; }
    html[data-ui="modern"] .ps-sec #sf-time { min-height: 52px; font-size: 1.6rem; font-weight: 700; letter-spacing: -.02em; font-variant-numeric: tabular-nums; text-align: center; border-radius: var(--lg-r-md); }
    html[data-ui="modern"] .ps-days > div { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .ps-days label { position: relative; display: grid; place-items: center; line-height: 1; margin: 0; box-sizing: border-box; min-width: 52px; height: 44px; padding: 0 12px; border-radius: 999px; background: var(--lg-control); border: 1px solid var(--lg-border); color: var(--lg-text-2); font-size: 13.5px; font-weight: 650; cursor: pointer; transition: background .25s var(--lg-spring), color .2s ease, transform .25s var(--lg-spring); }
    html[data-ui="modern"] .ps-days label:active { transform: scale(.94); }
    html[data-ui="modern"] .ps-days input { position: absolute; inset: 0; opacity: 0; cursor: pointer; margin: 0; }
    html[data-ui="modern"] .ps-days label:has(input:checked) { background: #f5f5f7; color: var(--lg-on-light); border-color: #fff; }
    html[data-ui="modern"] .ps-days label:has(input:focus-visible) { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] .ps-switch { flex-direction: row-reverse; justify-content: space-between; min-height: 32px; cursor: pointer; }
    html[data-ui="modern"] .ps-switch > input { flex: none; margin: 0; }
    html[data-ui="modern"] .ps-sec > fieldset, html[data-ui="modern"] .ps-sec fieldset { border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .ps-rail [data-schedule-preview] { border-radius: var(--lg-r-xl); background: var(--lg-fill), var(--lg-tint) !important; border-color: var(--lg-border) !important; color: var(--lg-text) !important; }
    html[data-ui="modern"] .ps-rail [data-schedule-preview] * { color: inherit !important; }
    html[data-ui="modern"] .ps-actions { display: grid; grid-template-columns: 1fr; gap: 8px; }
    html[data-ui="modern"] .ps-actions > * { justify-content: center; text-align: center; min-height: 44px; }

    html[data-ui="modern"] .mu-only.ps-view { display: grid !important; gap: 12px; color: var(--lg-text); font-family: var(--lg-font); }
    html[data-ui="modern"] .ps-view :is(p, ol) { margin: 0; }
    html[data-ui="modern"] .ps-card { display: grid; gap: 8px; padding: 18px 20px; animation: ps-rise .5s var(--lg-spring) .1s backwards; }
    html[data-ui="modern"] .ps-cap { display: flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .ps-time { display: flex; align-items: baseline; gap: 10px; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .ps-time b { font-size: clamp(2rem, 1.4rem + 1.6vw, 2.7rem); font-weight: 700; letter-spacing: -.04em; line-height: 1.05; }
    html[data-ui="modern"] .ps-time span { color: var(--lg-text-3); font-size: 22px; }
    html[data-ui="modern"] .ps-time em { font-style: normal; font-size: 13px; font-weight: 700; color: var(--lg-text-2); padding: 1px 8px; border-radius: 999px; background: var(--lg-control); }
    html[data-ui="modern"] .ps-sub { display: flex; flex-wrap: wrap; gap: 6px; color: var(--lg-text-2); font-size: 13.5px; }
    html[data-ui="modern"] .ps-track { position: relative; height: 16px; margin-top: 4px; border-radius: 999px; background: rgba(0, 0, 0, .28); overflow: hidden; box-shadow: inset 0 1px 3px rgba(0, 0, 0, .35); background-image: repeating-linear-gradient(90deg, transparent 0 calc(25% - 1px), rgba(255, 255, 255, .22) calc(25% - 1px) 25%); }
    html[data-ui="modern"] .ps-seg { position: absolute; top: 2px; bottom: 2px; border-radius: 999px; background: #f5f5f7; box-shadow: 0 0 12px rgba(255, 255, 255, .45); transition: left .45s var(--lg-spring), width .45s var(--lg-spring); }
    html[data-ui="modern"] .ps-ticks { display: flex; justify-content: space-between; font-size: 11px; color: var(--lg-text-3); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .ps-cal__bar { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
    html[data-ui="modern"] .ps-cal__bar strong { font-size: 15px; font-weight: 650; text-transform: capitalize; }
    html[data-ui="modern"] .ps-nav { display: grid; place-items: center; width: 32px; height: 32px; border: 1px solid var(--lg-border); border-radius: 50%; background: var(--lg-control); color: var(--lg-text); cursor: pointer; transition: transform .25s var(--lg-spring), background .2s ease; }
    html[data-ui="modern"] .ps-nav:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .ps-nav:active { transform: scale(.9); }
    html[data-ui="modern"] .ps-nav:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] .ps-cal { display: grid; grid-template-columns: repeat(7, 1fr); gap: 4px; text-align: center; font-size: 12.5px; }
    html[data-ui="modern"] .ps-cal__h { font-style: normal; font-size: 11px; font-weight: 700; color: var(--lg-text-3); padding-bottom: 2px; }
    html[data-ui="modern"] .ps-cal__d { display: grid; place-items: center; aspect-ratio: 1; border-radius: 50%; color: var(--lg-text-2); font-variant-numeric: tabular-nums; transition: background .25s ease, transform .3s var(--lg-spring); }
    html[data-ui="modern"] .ps-cal__d.is-win { background: #f5f5f7; color: var(--lg-on-light); font-weight: 700; animation: ps-pop .4s var(--lg-spring) backwards; }
    html[data-ui="modern"] .ps-cal__d.is-tail { box-shadow: inset 0 0 0 1.5px rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .ps-next { list-style: none; padding: 0; display: grid; gap: 2px; }
    html[data-ui="modern"] .ps-next li { display: flex; justify-content: space-between; gap: 10px; padding: 7px 0; font-size: 13.5px; animation: ps-rise .35s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 40ms); }
    html[data-ui="modern"] .ps-next li + li { box-shadow: inset 0 1px 0 var(--lg-sep); }
    html[data-ui="modern"] .ps-next b { font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .ps-empty, html[data-ui="modern"] .ps-note { color: var(--lg-text-3); font-size: 12.5px; }
    @keyframes ps-rise { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: none; } }
    @keyframes ps-pop { from { transform: scale(.4); opacity: 0; } to { transform: none; opacity: 1; } }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] :is(.ps-sec, .ps-card, .ps-next li, .ps-cal__d.is-win) { animation: none !important; }
        html[data-ui="modern"] :is(.ps-seg, .ps-days label, .ps-nav) { transition: none !important; }
    }
</style>
@endonce
