{{--
    Modern view, Printing: "The Print Room". The printing pages are one little app: a glass rail on the left lists the sections as capsules (like the
    paper path of a copier: the page you are on is the sheet in the light capsule) with a lamp that says whether printing is on and who manages the
    printers; on a phone the rail becomes a swipeable dock above the page. Included by components/printing/page.blade.php (so every printing page
    gets it) with the tab list it already builds. Lists of printers, print profiles, PCs and PrintTickets keep their markup (one form, one set of
    checkboxes) and are drawn as glass cards by the CSS below; rows carry data-state / data-cell for that. Shown only in the modern view (.mu-only).
    The classic tab row is hidden there (data-pr-classic).
--}}
@php
    $prIcons = [
        'admin.printing.index' => 'layout-dashboard',
        'admin.printing.printers.index' => 'printer',
        'admin.printing.profiles.index' => 'sliders-horizontal',
        'admin.printing.servers' => 'server',
        'admin.printing.papercut-client' => 'file-text',
        'admin.printing.settings' => 'settings',
    ];
@endphp
<nav class="mu-only mu-lg pr-rail" data-pr-rail aria-label="Printing sections">
    <div class="pr-rail__head">
        <span class="pr-rail__paper" aria-hidden="true"><x-icon name="printer" :size="22" /></span>
        <div>
            <strong>Print Room</strong>
            <span class="pr-lamp" data-pr-lamp="{{ $prOn ? 'on' : 'off' }}"><i aria-hidden="true"></i>{{ $prOn ? 'Printing is on' : 'Printing is off' }}</span>
        </div>
    </div>
    <ul class="pr-rail__list">
        @foreach ($prTabs as $t)
            @php $active = request()->routeIs(...$t['patterns']); @endphp
            <li style="--i: {{ $loop->index }}">
                <a href="{{ route($t['route']) }}" class="pr-rail__item" data-pr-nav="{{ $t['route'] }}" @if ($active) aria-current="page" @endif>
                    <x-icon :name="$prIcons[$t['route']] ?? 'printer'" :size="18" />
                    <span>{{ $t['label'] }}</span>
                </a>
            </li>
        @endforeach
    </ul>
    <p class="pr-rail__who" data-pr-who>{{ $prPapercut ? 'PaperCut Print Deploy manages the printers' : 'DMS manages the printers' }}</p>
</nav>
<script>(function () { var a = document.querySelector('[data-pr-rail] [aria-current="page"]'); var l = a && a.closest('.pr-rail__list'); if (l && l.scrollWidth > l.clientWidth) { l.scrollLeft = Math.max(0, a.offsetLeft - 16); } })();</script>

<style>
html[data-ui="modern"] [data-pr-classic] { display: none !important; }

/* ---- shell: rail on the left, the page on the right ---- */
html[data-ui="modern"] [data-printing-page] { display: grid; grid-template-columns: 232px minmax(0, 1fr); column-gap: 22px; row-gap: 0; grid-auto-rows: min-content; align-items: start; font-family: var(--lg-font); }
html[data-ui="modern"] [data-printing-page] > * { grid-column: 2; min-width: 0; margin: 0 0 16px !important; animation: pr-rise .7s var(--lg-spring) backwards; }
html[data-ui="modern"] [data-printing-page] > :nth-child(2) { animation-delay: .04s; }
html[data-ui="modern"] [data-printing-page] > :nth-child(3) { animation-delay: .08s; }
html[data-ui="modern"] [data-printing-page] > :nth-child(4) { animation-delay: .12s; }
html[data-ui="modern"] [data-printing-page] > :nth-child(5) { animation-delay: .16s; }
html[data-ui="modern"] [data-printing-page] > :nth-child(n+6) { animation-delay: .2s; }
html[data-ui="modern"] [data-printing-page] > .pr-rail { grid-column: 1; grid-row: 1 / span 60; position: sticky; top: 14px; align-self: start; margin-bottom: 0 !important; }
html[data-ui="modern"] [data-printing-page] .ds-page-header h1 { font-family: var(--lg-font); font-weight: 800; letter-spacing: -.035em; }
@keyframes pr-rise { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: none; } }

html[data-ui="modern"] .pr-rail { padding: 16px 12px 14px; border-radius: var(--lg-r-xl); color: var(--lg-text); }
html[data-ui="modern"] .pr-rail__head { display: flex; align-items: center; gap: 12px; padding: 4px 8px 14px; }
html[data-ui="modern"] .pr-rail__paper { display: grid; place-items: center; width: 42px; height: 42px; border-radius: 14px; background: var(--lg-control-on); color: var(--lg-on-light); flex: none; }
html[data-ui="modern"] .pr-rail__head strong { display: block; font-size: 1.12rem; font-weight: 800; letter-spacing: -.03em; line-height: 1.15; }
html[data-ui="modern"] .pr-lamp { display: inline-flex; align-items: center; gap: 6px; font-size: .74rem; color: var(--lg-text-2); }
html[data-ui="modern"] .pr-lamp i { width: 8px; height: 8px; border-radius: 50%; background: var(--lg-warn); box-shadow: 0 0 0 0 transparent; }
html[data-ui="modern"] .pr-lamp[data-pr-lamp="on"] i { background: var(--lg-ok); animation: pr-pulse 2.4s ease-out infinite; }
@keyframes pr-pulse { 0% { box-shadow: 0 0 0 0 rgba(52, 211, 153, .55); } 100% { box-shadow: 0 0 0 9px rgba(52, 211, 153, 0); } }
html[data-ui="modern"] .pr-rail__list { list-style: none; margin: 0; padding: 0; display: grid; gap: 4px; }
html[data-ui="modern"] .pr-rail__list li { animation: pr-rise .6s var(--lg-spring) backwards; animation-delay: calc(.1s + var(--i) * .05s); }
html[data-ui="modern"] .pr-rail__item { display: flex; align-items: center; gap: 10px; padding: 10px 14px; border-radius: 999px; color: var(--lg-text-2); font-size: .9rem; font-weight: 600; text-decoration: none; transition: background .35s var(--lg-spring), color .25s, transform .25s var(--lg-spring); }
html[data-ui="modern"] .pr-rail__item:hover { background: var(--lg-control); color: var(--lg-text); }
html[data-ui="modern"] .pr-rail__item:active { transform: scale(.97); }
html[data-ui="modern"] .pr-rail__item:focus-visible { outline: 2px solid var(--lg-text); outline-offset: 2px; }
html[data-ui="modern"] .pr-rail__item[aria-current="page"] { background: var(--lg-control-on); color: var(--lg-on-light); box-shadow: 0 6px 18px rgba(0, 0, 0, .28); }
html[data-ui="modern"] .pr-rail__who { margin: 12px 8px 0; padding-top: 12px; border-top: 1px solid var(--lg-sep); font-size: .74rem; color: var(--lg-text-3); }

/* ---- lists drawn as glass cards (one form, one set of checkboxes: only the look changes) ---- */
html[data-ui="modern"] [data-printing-page] .ds-table-wrap { overflow: visible; background: none; border: 0; box-shadow: none; padding: 0; }
html[data-ui="modern"] [data-printing-page] .ds-table { display: block; min-width: 0 !important; width: 100%; background: none; border: 0; }
html[data-ui="modern"] [data-printing-page] .ds-table thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
html[data-ui="modern"] [data-printing-page] .ds-table tbody { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 330px), 1fr)); gap: 12px; }
html[data-ui="modern"] [data-printing-page] .ds-table tbody tr { position: relative; display: flex; flex-wrap: wrap; align-items: center; gap: 6px 14px; padding: 16px 18px; border: 1px solid var(--lg-border) !important; border-radius: var(--lg-r-lg); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-shadow); color: var(--lg-text); transition: transform .35s var(--lg-spring), border-color .25s; animation: pr-rise .6s var(--lg-spring) backwards; }
html[data-ui="modern"] [data-printing-page] .ds-table tbody tr:hover { transform: translateY(-2px); border-color: var(--lg-edge) !important; }
html[data-ui="modern"] [data-printing-page] .ds-table tbody tr[data-printer-new] { border-color: var(--lg-ok) !important; }
html[data-ui="modern"] [data-printing-page] .ds-table tbody td { display: block; padding: 0 !important; border: 0 !important; font-size: .84rem; color: var(--lg-text-2); min-width: 0; overflow-wrap: anywhere; }
html[data-ui="modern"] [data-printing-page] .ds-table tbody td a { color: inherit; }
html[data-ui="modern"] [data-printing-page] .ds-table td[data-cell="name"] { flex: 1 1 100%; font-size: 1.04rem; font-weight: 700; letter-spacing: -.02em; color: var(--lg-text); padding-right: 30px !important; }
html[data-ui="modern"] [data-printing-page] .ds-table td[data-cell="name"]::before { content: ""; display: inline-block; width: 9px; height: 9px; margin-right: 9px; border-radius: 50%; background: var(--lg-text-3); vertical-align: 1px; }
html[data-ui="modern"] [data-printing-page] .ds-table tr[data-state="on"] td[data-cell="name"]::before { background: var(--lg-ok); }
html[data-ui="modern"] [data-printing-page] .ds-table tr[data-state="warn"] td[data-cell="name"]::before { background: var(--lg-warn); }
html[data-ui="modern"] [data-printing-page] .ds-table tr[data-state="bad"] td[data-cell="name"]::before { background: var(--lg-bad); }
html[data-ui="modern"] [data-printing-page] .ds-table tbody td[data-cell="pick"] { position: absolute !important; top: 16px !important; right: 16px !important; left: auto !important; width: auto !important; }
html[data-ui="modern"] .pr-k { margin-right: 4px; font-size: .72rem; text-transform: uppercase; letter-spacing: .06em; color: var(--lg-text-3); }
html[data-ui="modern"] [data-printing-page] .ds-table td[data-cell="name"] a { text-decoration: none; }
html[data-ui="modern"] [data-printing-page] .ds-table td[data-cell="pick"] input { width: 18px; height: 18px; accent-color: #f5f5f7; }
html[data-ui="modern"] [data-printing-page] .ds-table td[data-cell="more"] { flex: 1 1 100%; }
html[data-ui="modern"] [data-printing-page] .ds-table td:last-child:not([data-cell="name"]):not([data-cell="pick"]):not([data-cell="more"]) { margin-left: auto; font-weight: 700; }
html[data-ui="modern"] [data-printing-page] .ds-table td:last-child:not([data-cell="more"]) a, html[data-ui="modern"] [data-printing-page] .ds-table td:last-child:not([data-cell="more"]) button { text-decoration: none; padding: 6px 14px; border-radius: 999px; background: var(--lg-control); color: var(--lg-text); font-size: .8rem; display: inline-block; transition: transform .25s var(--lg-spring), background .25s; }
html[data-ui="modern"] [data-printing-page] .ds-table td:last-child a:hover, html[data-ui="modern"] [data-printing-page] .ds-table td:last-child button:hover { background: var(--lg-control-on); color: var(--lg-on-light); }
html[data-ui="modern"] [data-printing-page] .ds-table td:last-child :is(a, button):active { transform: scale(.97); }

/* ---- the sync-status pills of the PCs page become a segmented control ---- */
html[data-ui="modern"] [data-printing-pcs] nav[aria-label="Sync status"] { display: flex; flex-wrap: nowrap; overflow-x: auto; gap: 4px; padding: 5px; border-radius: 999px; background: var(--lg-control); width: fit-content; max-width: 100%; scrollbar-width: none; }
html[data-ui="modern"] [data-printing-pcs] nav[aria-label="Sync status"] a { flex: none; border: 0 !important; border-radius: 999px; padding: 8px 16px !important; background: transparent !important; color: var(--lg-text-2) !important; font-weight: 600; font-size: .85rem; text-decoration: none; transition: background .35s var(--lg-spring), color .25s; }
html[data-ui="modern"] [data-printing-pcs] nav[aria-label="Sync status"] a[aria-current="page"] { background: var(--lg-control-on) !important; color: var(--lg-on-light) !important; }
html[data-ui="modern"] [data-printing-page] [data-sync-status-link] { border-radius: var(--lg-r-md); background: var(--lg-control); border-color: transparent !important; color: var(--lg-text); }

/* ---- colored panels of the classic page become neutral glass (status colors stay on the marks) ---- */
html[data-ui="modern"] [data-printing-page] :is([data-bulk-bar], .pr-import-plan) { background: var(--lg-control) !important; border-color: var(--lg-border) !important; border-radius: var(--lg-r-lg) !important; color: var(--lg-text); }
html[data-ui="modern"] [data-printing-page] [data-bulk-bar] p { color: var(--lg-text) !important; }

/* ---- phone: the rail is a swipeable dock above the page ---- */
@media (max-width: 880px) {
    html[data-ui="modern"] [data-printing-page] { grid-template-columns: minmax(0, 1fr); }
    html[data-ui="modern"] [data-printing-page] > * { grid-column: 1; }
    html[data-ui="modern"] [data-printing-page] > .pr-rail { grid-row: auto; position: static; order: -1; margin-bottom: 16px !important; border-radius: var(--lg-r-lg); }
    html[data-ui="modern"] .pr-rail__list { display: flex; overflow-x: auto; scrollbar-width: none; }
    html[data-ui="modern"] .pr-rail__item { white-space: nowrap; }
    html[data-ui="modern"] .pr-rail__who { display: none; }
    html[data-ui="modern"] [data-printing-page] .ds-table tbody { grid-template-columns: minmax(0, 1fr); }
}
@media (prefers-reduced-motion: reduce) {
    html[data-ui="modern"] [data-printing-page] > *, html[data-ui="modern"] .pr-rail__list li, html[data-ui="modern"] [data-printing-page] .ds-table tbody tr, html[data-ui="modern"] .pr-lamp i { animation: none !important; }
    html[data-ui="modern"] .pr-rail__item, html[data-ui="modern"] [data-printing-page] .ds-table tbody tr { transition: none; }
}
</style>
