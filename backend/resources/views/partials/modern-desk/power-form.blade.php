{{--
    Modern view, Power schedules > New / Edit: "The ticket". A glass boarding-pass strip at the top follows the form while you fill it:
    wake and shutdown times on a 24 hour bar, the weekdays and how many groups and PCs are chosen. Below it the classic form is skinned
    as inset glass groups (time quick picks added), and the save bar is a floating glass dock that no longer covers the fields.
    Included by admin/power/form.blade.php; it reads that view's $schedule, $days, $selected only (no extra queries). Every field, name,
    route and the password confirmation stay in the classic form. Shown only in the modern view (.mu-only).
--}}
<section class="mu-only mu-pwf-ticket" data-mu-pwf aria-label="{{ \App\Support\Admin\UiText::t('Power schedule') }}">
    <div class="mu-pwf-ticket__times">
        <div class="mu-pwf-t">
            <x-icon name="sun" :size="20" />
            <span class="mu-pwf-t__label">Wake-up</span>
            <strong translate="no" data-mu-pwf-wake>--:--</strong>
        </div>
        <div class="mu-pwf-bar" aria-hidden="true">
            <i class="mu-pwf-bar__seg" data-mu-pwf-seg="0"></i><i class="mu-pwf-bar__seg" data-mu-pwf-seg="1"></i>
            <span class="mu-pwf-bar__ticks" translate="no"><b>00</b><b>06</b><b>12</b><b>18</b><b>24</b></span>
        </div>
        <div class="mu-pwf-t">
            <x-icon name="moon" :size="20" />
            <span class="mu-pwf-t__label">Shutdown</span>
            <strong translate="no" data-mu-pwf-off>--:--</strong>
        </div>
    </div>
    <div class="mu-pwf-ticket__meta">
        <ul class="mu-pwf-days" aria-label="{{ \App\Support\Admin\UiText::t('Weekdays') }}">
            @foreach ([1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'] as $muN => $muL)
                <li data-mu-pwf-day="{{ $muN }}" data-on="{{ in_array($muN, $days, true) ? 1 : 0 }}">{{ $muL }}</li>
            @endforeach
        </ul>
        <p class="mu-pwf-count"><x-icon name="monitor" :size="15" /> <strong translate="no" data-mu-pwf-groups>0</strong> <span>Groups</span> <strong translate="no" data-mu-pwf-pcs>0</strong> <span>PCs</span></p>
    </div>
</section>

<style>
    html[data-ui="modern"] .mu-only.mu-pwf-ticket { display: grid !important; gap: 14px; padding: 18px 22px; border-radius: var(--lg-r-xl); position: relative; isolation: isolate; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); color: var(--lg-text); font-family: var(--lg-font); animation: mu-pwf-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mu-pwf-ticket::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .mu-pwf-ticket__times { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; gap: 18px; align-items: center; }
    html[data-ui="modern"] .mu-pwf-t { display: grid; justify-items: center; gap: 2px; min-width: 6.5rem; }
    html[data-ui="modern"] .mu-pwf-t > svg { color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-pwf-t strong { font-size: clamp(1.8rem, 3vw, 2.6rem); line-height: 1.05; font-weight: 800; letter-spacing: -.04em; font-variant-numeric: tabular-nums; transition: opacity .25s; }
    html[data-ui="modern"] .mu-pwf-t__label { font-size: 12px; color: var(--lg-text-3); letter-spacing: .04em; }
    html[data-ui="modern"] .mu-pwf-bar { position: relative; height: 14px; border-radius: 99px; background: rgba(255, 255, 255, .1); border: 1px solid var(--lg-sep); margin-bottom: 16px; }
    html[data-ui="modern"] .mu-pwf-bar__seg { position: absolute; top: 0; bottom: 0; left: 0; width: 0; border-radius: 99px; background: linear-gradient(90deg, rgba(255, 255, 255, .55), #fff); box-shadow: 0 0 12px rgba(255, 255, 255, .45); transition: left .5s var(--lg-spring), width .5s var(--lg-spring); }
    html[data-ui="modern"] .mu-pwf-bar__ticks { position: absolute; left: 0; right: 0; top: 18px; display: flex; justify-content: space-between; font-size: 10.5px; color: var(--lg-text-3); font-variant-numeric: tabular-nums; font-weight: 500; }
    html[data-ui="modern"] .mu-pwf-ticket__meta { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px 18px; padding-top: 12px; border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-pwf-days { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .mu-pwf-days li { padding: 4px 12px; border-radius: 99px; font-size: 12.5px; color: var(--lg-text-3); border: 1px dashed rgba(255, 255, 255, .22); transition: background .25s, color .25s, transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mu-pwf-days li[data-on="1"] { background: var(--lg-control-on); color: var(--lg-on-light); border-color: transparent; font-weight: 600; transform: scale(1.04); }
    html[data-ui="modern"] .mu-pwf-count { margin: 0; display: inline-flex; align-items: center; gap: 6px; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-pwf-count strong { color: var(--lg-text); font-variant-numeric: tabular-nums; }

    {{-- The classic form, skinned as inset glass groups --}}
    html[data-ui="modern"] [data-power-form] { font-family: var(--lg-font); }
    html[data-ui="modern"] [data-power-form] .pf-card { position: relative; isolation: isolate; border-radius: var(--lg-r-xl); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); padding-bottom: 1rem; }
    html[data-ui="modern"] [data-power-form] .pf-card::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] [data-power-form] .pf-row { border-top-color: var(--lg-sep); }
    html[data-ui="modern"] [data-power-form] .pf-row { animation: mu-pwf-rise .55s var(--lg-spring) backwards; }
    html[data-ui="modern"] [data-power-form] .pf-row:nth-child(2) { animation-delay: .06s; } html[data-ui="modern"] [data-power-form] .pf-row:nth-child(3) { animation-delay: .12s; }
    html[data-ui="modern"] [data-power-form] .pf-row:nth-child(4) { animation-delay: .18s; } html[data-ui="modern"] [data-power-form] .pf-row:nth-child(5) { animation-delay: .24s; }
    html[data-ui="modern"] [data-power-form] .pf-head__icon { border-radius: 14px; background: var(--lg-control); border-color: var(--lg-border); color: var(--lg-text); }
    html[data-ui="modern"] [data-power-form] .pf-head__title { font-weight: 700; letter-spacing: -.02em; color: var(--lg-text); }
    html[data-ui="modern"] [data-power-form] .pf-head__text { color: var(--lg-text-2); }
    html[data-ui="modern"] [data-power-form] .pf-req { color: var(--lg-bad); }
    html[data-ui="modern"] [data-power-form] .pf-input { border-radius: var(--lg-r-sm); background: rgba(255, 255, 255, .08); border-color: var(--lg-border); color: var(--lg-text); transition: border-color .2s, background .2s; }
    html[data-ui="modern"] [data-power-form] .pf-input:focus { outline: 0; border-color: rgba(255, 255, 255, .7); background: rgba(255, 255, 255, .14); box-shadow: 0 0 0 3px rgba(255, 255, 255, .14); }
    html[data-ui="modern"] [data-power-form] select.pf-input option { color: #0b0b0f; }
    html[data-ui="modern"] [data-power-form] .pf-pick { border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); border-color: var(--lg-sep); transition: border-color .25s, background .25s, box-shadow .25s; }
    html[data-ui="modern"] [data-power-form] .pf-pick:has(input:checked) { border-color: rgba(255, 255, 255, .55); background: rgba(255, 255, 255, .12); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .25); }
    html[data-ui="modern"] [data-power-form] .pf-pick__count { background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] [data-power-form] .pf-pick__item { border-radius: var(--lg-r-sm); }
    html[data-ui="modern"] [data-power-form] .pf-pick__item:hover { background: rgba(255, 255, 255, .1); }
    html[data-ui="modern"] [data-power-form] .pf-pick__item:has(input:checked) { background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] [data-power-form] .pf-day .ds-day-chip { border-radius: 99px; transition: transform .35s var(--lg-spring), background .2s; }
    html[data-ui="modern"] [data-power-form] .pf-day input:checked + .ds-day-chip { background: var(--lg-control-on); color: var(--lg-on-light); border-color: transparent; transform: scale(1.05); }
    html[data-ui="modern"] [data-power-form] .pf-day:active .ds-day-chip { transform: scale(.95); }
    html[data-ui="modern"] [data-power-form] .pf-preset { background: var(--lg-control); border: 1px solid var(--lg-border); color: var(--lg-text); }
    html[data-ui="modern"] [data-power-form] .pf-preset:hover { background: rgba(255, 255, 255, .24); }
    html[data-ui="modern"] [data-power-form] .pf-time { border-radius: var(--lg-r-md); border-color: var(--lg-sep); background: rgba(255, 255, 255, .07); }
    html[data-ui="modern"] [data-power-form] .pf-time > .ds-icon, html[data-ui="modern"] [data-power-form] .pf-time--off > .ds-icon { color: var(--lg-text); }
    html[data-ui="modern"] [data-power-form] .pf-time__label { color: var(--lg-text-2); }
    html[data-ui="modern"] [data-power-form] .pf-choice { border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); border-color: var(--lg-sep); }
    html[data-ui="modern"] [data-power-form] .pf-choice:has(input:checked) { border-color: rgba(255, 255, 255, .55); background: rgba(255, 255, 255, .12); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .25); }
    html[data-ui="modern"] [data-power-form] .pf-choice__title { color: var(--lg-text); }
    html[data-ui="modern"] [data-power-form] .pf-choice__text { color: var(--lg-text-2); }
    html[data-ui="modern"] [data-power-form] [data-sign-out-confirm] { border-radius: var(--lg-r-md); border-color: rgba(251, 191, 36, .45) !important; background: rgba(251, 191, 36, .1) !important; color: var(--lg-text) !important; }
    html[data-ui="modern"] [data-power-form] [data-sign-out-confirm][hidden] { display: none; }
    html[data-ui="modern"] [data-power-form] .pf-quick { display: flex; flex-wrap: wrap; gap: 6px; margin-top: .55rem; }
    html[data-ui="modern"] [data-power-form] .pf-quick button { padding: 2px 11px; border-radius: 99px; font-size: 12.5px; font-variant-numeric: tabular-nums; color: var(--lg-text); background: var(--lg-control); border: 1px solid var(--lg-border); transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] [data-power-form] .pf-quick button:hover { background: rgba(255, 255, 255, .26); }
    html[data-ui="modern"] [data-power-form] .pf-quick button:active { transform: scale(.94); }

    {{-- The save dock: a glass capsule that stays under the fields instead of floating over them --}}
    html[data-ui="modern"] [data-power-form] .pf-foot { position: sticky; bottom: 14px; margin: 14px 14px 0; padding: 14px 18px; border: 1px solid var(--lg-border); border-radius: var(--lg-r-lg); background: linear-gradient(145deg, rgba(255, 255, 255, .12), rgba(255, 255, 255, .04)), rgba(14, 14, 18, .95); -webkit-backdrop-filter: blur(34px) saturate(180%); backdrop-filter: blur(34px) saturate(180%); box-shadow: var(--lg-edge), 0 18px 40px rgba(0, 0, 0, .45); }
    html[data-ui="modern"] [data-power-form] .pf-foot .pf-switch { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] [data-power-form] input:checked + .pf-switch { background: var(--lg-control-on); }
    html[data-ui="modern"] [data-power-form] input:checked + .pf-switch::after { background: var(--lg-on-light, #0b0b0f); }
    html[data-ui="modern"] [data-power-form] .pf-foot input:not([type="checkbox"]):not([type="hidden"]) { background: rgba(0, 0, 0, .55) !important; }
    html[data-ui="modern"] [data-power-form] .pf-pw button { color: var(--lg-text-2); }
    html[data-ui="modern"] [data-power-form] .pf-foot :is(.ds-btn, button[type="submit"]) { border-radius: 99px; }
    @media (max-width: 767px) { html[data-ui="modern"] [data-power-form] .pf-foot { position: static; margin: 10px; } html[data-ui="modern"] .mu-pwf-ticket__times { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); } html[data-ui="modern"] .mu-pwf-bar { grid-column: 1 / -1; grid-row: 2; } }
    @keyframes mu-pwf-rise { from { opacity: 0; transform: translateY(14px); } }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-pwf-ticket, html[data-ui="modern"] .mu-pwf-ticket *, html[data-ui="modern"] [data-power-form] .pf-row, html[data-ui="modern"] [data-power-form] * { animation: none !important; transition: none !important; }
    }
</style>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        var root = document.querySelector('[data-mu-pwf]');
        if (!root) { return; }
        var q = function (s) { return root.querySelector(s); };
        var wake = document.querySelector('[data-time-wake]'), off = document.querySelector('[data-time-shutdown]');
        var mins = function (v) { var m = /^(\d{1,2}):(\d{2})/.exec(v || ''); return m ? (+m[1]) * 60 + (+m[2]) : null; };
        var segs = root.querySelectorAll('[data-mu-pwf-seg]');
        function put(el, a, b) { el.style.left = (a / 1440 * 100) + '%'; el.style.width = Math.max(b - a, 0) / 1440 * 100 + '%'; el.style.opacity = b > a ? 1 : 0; }
        function paint() {
            var w = mins(wake && wake.value), o = mins(off && off.value);
            q('[data-mu-pwf-wake]').textContent = w === null ? '--:--' : wake.value.slice(0, 5);
            q('[data-mu-pwf-off]').textContent = o === null ? '--:--' : off.value.slice(0, 5);
            var a = [0, 0], b = [0, 0];
            if (w !== null && o !== null) { if (w < o) { a = [w, o]; } else if (o < w) { a = [w, 1440]; b = [0, o]; } }
            else if (w !== null) { a = [w, 1440]; } else if (o !== null) { a = [0, o]; }
            put(segs[0], a[0], a[1]); put(segs[1], b[0], b[1]);
            var on = {};
            document.querySelectorAll('[data-day]').forEach(function (c) { if (c.checked) { on[c.value] = 1; } });
            root.querySelectorAll('[data-mu-pwf-day]').forEach(function (li) { li.setAttribute('data-on', on[li.getAttribute('data-mu-pwf-day')] ? 1 : 0); });
            var g = document.querySelector('[data-power-groups]'), d = document.querySelector('[data-power-devices]');
            var n = function (box) { return box ? box.querySelectorAll('input[type=checkbox]:checked').length : 0; };
            q('[data-mu-pwf-groups]').textContent = n(g); q('[data-mu-pwf-pcs]').textContent = n(d);
        }
        document.addEventListener('input', paint); document.addEventListener('change', paint);
        document.querySelectorAll('[data-preset]').forEach(function (b) { b.addEventListener('click', function () { setTimeout(paint, 0); }); });
        // Quick picks under each time field.
        [[wake, ['06:00', '07:30', '08:00']], [off, ['17:00', '19:00', '22:00']]].forEach(function (pair) {
            var input = pair[0]; if (!input) { return; }
            var holder = input.closest('.pf-time'); if (!holder) { return; }
            var row = document.createElement('div'); row.className = 'pf-quick';
            pair[1].forEach(function (t) {
                var btn = document.createElement('button'); btn.type = 'button'; btn.textContent = t; btn.setAttribute('translate', 'no');
                btn.addEventListener('click', function (e) { e.preventDefault(); input.value = t; input.dispatchEvent(new Event('input', { bubbles: true })); });
                row.appendChild(btn);
            });
            input.parentNode.appendChild(row);
        });
        paint();
    });
</script>
