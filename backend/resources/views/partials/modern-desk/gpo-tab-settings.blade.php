{{--
    Modern view, GPO page, Settings: "The settings pane". A control-panel sidebar in front of the editor form: a find-a-setting search, a segmented filter
    (All, Set, Computer, User), the groups of the form as a jump list with "set of total" counts, and a floating Apply bar (the form's own Save button).
    The fields are the page's real inputs; the sidebar only shows and hides them and scrolls to a group, so every setting, the other-registry-settings table and
    the base_version field stay exactly as before. Modern view only (.mu-only).
--}}
@include('partials.modern-desk.gl-kit')
<aside class="mu-only gl-app gl-setnav" data-mu-desk="gpo-tab-settings" aria-label="Settings sidebar">
    <div class="gl-sn__box mu-lg">
        <label class="gl-search"><span class="sr-only">Find a setting</span><input type="search" placeholder="Find a setting" data-gl-find autocomplete="off"></label>
        <div class="gl-seg" role="group" aria-label="Filter the settings">
            <button type="button" data-gl-filter="all" aria-pressed="true">All</button>
            <button type="button" data-gl-filter="set" aria-pressed="false">Set <span class="gl-n" translate="no" data-gl-set-count>0</span></button>
            <button type="button" data-gl-filter="MACHINE" aria-pressed="false">Computer</button>
            <button type="button" data-gl-filter="USER" aria-pressed="false">User</button>
        </div>
        <nav class="gl-sn__nav" aria-label="Setting groups" data-gl-nav></nav>
        <p class="gl-sn__none" data-gl-none hidden>No setting matches</p>
    </div>
</aside>

<script>
(function () {
  function boot() {
    var side = document.querySelector('[data-mu-desk="gpo-tab-settings"]');
    var form = document.querySelector('[data-gpo-settings-form]');
    if (!side || !form) { return; }
    var input = side.querySelector('[data-gl-find]');
    var nav = side.querySelector('[data-gl-nav]');
    var none = side.querySelector('[data-gl-none]');
    var setCount = side.querySelector('[data-gl-set-count]');
    var controls = Array.prototype.slice.call(form.querySelectorAll('[data-catalog]'));
    var rows = controls.map(function (c) { return { c: c, row: c.closest('.ds-field'), text: (c.closest('.ds-field') || c).textContent.toLowerCase().replace(/\s+/g, ' ') }; });
    var cards = Array.prototype.slice.call(form.querySelectorAll(':scope > .ds-card')).filter(function (card) { return card.querySelector('[data-catalog]'); });
    var kind = 'all';
    function isSet(c) { return c.value !== ''; }
    var buttons = cards.map(function (card) {
        var b = document.createElement('button');
        b.type = 'button';
        var title = (card.querySelector('.ds-card__title') || {}).textContent || '';
        var label = document.createElement('span'); label.textContent = title.trim();
        var n = document.createElement('b'); n.setAttribute('translate', 'no');
        b.appendChild(label); b.appendChild(n);
        b.addEventListener('click', function () { card.scrollIntoView({ behavior: 'smooth', block: 'start' }); });
        nav.appendChild(b);
        return { b: b, n: n, card: card };
    });
    function counts() {
        var total = 0;
        buttons.forEach(function (o) {
            var inCard = rows.filter(function (r) { return o.card.contains(r.c); });
            var set = inCard.filter(function (r) { return isSet(r.c); }).length;
            o.n.textContent = set + '/' + inCard.length; total += set;
        });
        if (setCount) { setCount.textContent = total; }
    }
    function run() {
        var q = input.value.trim().toLowerCase(), shown = 0;
        rows.forEach(function (r) {
            var cls = r.c.getAttribute('data-gl-class');
            var ok = (q === '' || r.text.indexOf(q) !== -1) && (kind === 'all' || (kind === 'set' ? isSet(r.c) : cls === kind));
            if (r.row) { r.row.hidden = !ok; }
            if (ok) { shown++; }
        });
        buttons.forEach(function (o) {
            var any = rows.some(function (r) { return o.card.contains(r.c) && r.row && !r.row.hidden; });
            o.card.hidden = !any; o.b.hidden = !any;
            if (q !== '' || kind !== 'all') { o.card.querySelectorAll('details').forEach(function (d) { var has = Array.prototype.some.call(d.querySelectorAll('.ds-field'), function (f) { return !f.hidden; }); d.hidden = !has; if (has) { d.open = true; } }); }
        });
        if (none) { none.hidden = shown > 0; }
    }
    input.addEventListener('input', run);
    side.querySelectorAll('[data-gl-filter]').forEach(function (b) {
        b.addEventListener('click', function () { kind = b.getAttribute('data-gl-filter'); side.querySelectorAll('[data-gl-filter]').forEach(function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); }); run(); });
    });
    form.addEventListener('change', counts);
    counts();
  }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
})();
</script>

<style>
    html[data-ui="modern"] .gl-pane[data-gl-pane="settings"] { display: grid; gap: 16px; align-items: start; }
    @media (min-width: 1000px) {
        html[data-ui="modern"] .gl-pane[data-gl-pane="settings"] { grid-template-columns: 270px minmax(0, 1fr); }
        html[data-ui="modern"] .gl-pane[data-gl-pane="settings"] > .gl-setnav { position: sticky; top: 12px; }
    }
    html[data-ui="modern"] .gl-pane[data-gl-pane="settings"] > * { min-width: 0; }
    html[data-ui="modern"] .gl-sn__box { display: grid; gap: 12px; padding: 14px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .gl-sn__box .gl-seg { width: 100%; }
    html[data-ui="modern"] .gl-sn__box .gl-seg :is(a, button) { padding: 6px 11px; flex: 1 1 auto; justify-content: center; }
    html[data-ui="modern"] .gl-sn__nav { display: grid; gap: 2px; max-height: calc(100vh - 330px); overflow: auto; }
    html[data-ui="modern"] .gl-sn__nav button { display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 8px 11px; border: 0; border-radius: 11px; background: transparent; color: var(--lg-text-2); font: 550 13px var(--lg-font); text-align: left; cursor: pointer; transition: background .2s, color .2s, transform .25s var(--lg-spring); }
    html[data-ui="modern"] .gl-sn__nav button:hover { background: rgba(255, 255, 255, .1); color: #fff; }
    html[data-ui="modern"] .gl-sn__nav button:active { transform: scale(.97); }
    html[data-ui="modern"] .gl-sn__nav button[hidden] { display: none; }
    html[data-ui="modern"] .gl-sn__nav b { font-size: 11px; opacity: .7; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .gl-sn__none { color: var(--lg-text-2); font-size: 13px; }
    @media (max-width: 999px) { html[data-ui="modern"] .gl-sn__nav { grid-auto-flow: column; grid-auto-columns: max-content; overflow-x: auto; max-height: none; } }

    {{-- The form beside the sidebar: groups as glass sections, fields on a two-column inset grid, a floating Apply bar --}}
    html[data-ui="modern"] [data-gpo-settings-form] { display: grid; gap: 16px; }
    html[data-ui="modern"] [data-gpo-settings-form] > .ds-card[hidden], html[data-ui="modern"] [data-gpo-settings-form] .ds-field[hidden], html[data-ui="modern"] [data-gpo-settings-form] details[hidden] { display: none !important; }
    html[data-ui="modern"] [data-gpo-settings-form] > .ds-card { scroll-margin-top: 80px; }
    html[data-ui="modern"] [data-gpo-settings-form] .ds-card__body .grid > .ds-field { padding: 12px 14px; border-radius: 14px; background: rgba(255, 255, 255, .05); border: 1px solid rgba(255, 255, 255, .08); align-content: start; }
    html[data-ui="modern"] [data-gpo-settings-form] details { border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .05); border-color: rgba(255, 255, 255, .1) !important; }
    html[data-ui="modern"] [data-gpo-settings-form] .gl-applybar { position: sticky; bottom: 14px; z-index: 5; justify-self: center; width: fit-content; max-width: 100%; padding: 8px 10px 8px 18px; border-radius: 99px; background: rgba(22, 22, 26, .82); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); }
    html[data-ui="modern"] [data-gpo-settings-form] .gl-applybar .text-xs { color: var(--lg-text-2); }
</style>
