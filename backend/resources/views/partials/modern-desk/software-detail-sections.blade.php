{{--
    Modern view, one package: dresses the page's own sections (versions, Install on PCs, Add a version, install history, delete) as
    glass lenses and inset-grouped lists. Markup, routes, fields and scripts are the classic page's; only the look changes here.
--}}
<style>
    html[data-ui="modern"] .pkg-page { font-family: var(--lg-font); color: var(--lg-text); gap: 18px; }
    html[data-ui="modern"] .pkg-page > .space-y-6 > * { margin: 0; }
    html[data-ui="modern"] .pkg-page { display: grid; grid-template-columns: minmax(0, 1fr); align-content: start; }
    html[data-ui="modern"] .pkg-page > :not([hidden]) { margin-top: 0 !important; }

    {{-- Text colors that the page sets with utility classes, as the glass palette. --}}
    html[data-ui="modern"] .pkg-page :is(.text-slate-900, .text-slate-800, .text-slate-700, .text-sky-800, .text-sky-700) { color: var(--lg-text) !important; }
    html[data-ui="modern"] .pkg-page :is(.text-slate-600, .text-slate-500, .text-slate-400) { color: var(--lg-text-2) !important; }
    html[data-ui="modern"] .pkg-page :is(.text-amber-700, .text-amber-800) { color: var(--lg-warn) !important; }
    html[data-ui="modern"] .pkg-page .text-emerald-700 { color: var(--lg-ok) !important; }
    html[data-ui="modern"] .pkg-page :is(.text-red-700, .text-red-600) { color: var(--lg-bad) !important; }
    html[data-ui="modern"] .pkg-page :is(.border-slate-200, .border-slate-300) { border-color: var(--lg-sep) !important; }
    html[data-ui="modern"] .pkg-page a.underline { text-decoration: none; border-bottom: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .pkg-page a.underline:hover { border-bottom-color: var(--lg-text); }
    html[data-ui="modern"] .pkg-page code { padding: 1px 7px; border-radius: 8px; font-size: .8em; color: var(--lg-text); background: rgba(0, 0, 0, .28); }

    {{-- Section sheets (Versions, Add a version, Install history, Delete package). --}}
    html[data-ui="modern"] .pkg-page > .ds-card { position: relative; isolation: isolate; border-radius: var(--lg-r-xl); border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); color: var(--lg-text); scroll-margin-top: 150px; animation: swd-sec .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .pkg-page > .ds-card::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    @keyframes swd-sec { from { opacity: 0; transform: translateY(18px); } }
    html[data-ui="modern"] .pkg-page > .ds-card .ds-card__header { border-bottom: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .pkg-page > .ds-card .ds-card__title { font-size: 1.35rem; font-weight: 750; letter-spacing: -.025em; color: var(--lg-text); }
    html[data-ui="modern"] .pkg-page > .ds-card .ds-card__desc { color: var(--lg-text-2); }
    html[data-ui="modern"] .pkg-page > .pkg-danger { border-color: rgba(251, 113, 133, .38) !important; }
    html[data-ui="modern"] .pkg-page > .pkg-danger .ds-card__title { color: var(--lg-bad); }

    {{-- A version: a glass lens with its rollout bar, the facts as an inset list and Install on PCs as a sheet. --}}
    html[data-ui="modern"] .pkg-page [data-version] { position: relative; border: 1px solid var(--lg-sep); border-radius: var(--lg-r-lg); background: rgba(0, 0, 0, .16); padding: 18px 20px; transition: background .25s, border-color .25s; }
    html[data-ui="modern"] .pkg-page [data-version]:target { border-color: rgba(255, 255, 255, .55); }
    html[data-ui="modern"] .pkg-page [data-version] > div:first-child p.text-base { font-size: 1.45rem; font-weight: 800; letter-spacing: -.03em; display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
    html[data-ui="modern"] .pkg-page [data-version] .ds-badge { border-radius: 99px; background: var(--lg-control); color: var(--lg-text); border: 0; }
    html[data-ui="modern"] .pkg-page .pkg-facts { gap: 0; padding: 4px 14px; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .2); font-size: 13.5px; }
    html[data-ui="modern"] .pkg-page .pkg-facts dt { padding: 9px 20px 9px 0; font-weight: 600; font-size: 12px; letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .pkg-page .pkg-facts dd { padding: 9px 0; color: var(--lg-text); border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .pkg-page .pkg-facts dt:first-of-type, html[data-ui="modern"] .pkg-page .pkg-facts dt:first-of-type + dd { border-top: 0; }
    html[data-ui="modern"] .pkg-page [data-version] > details { border: 1px solid var(--lg-sep); border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .05); overflow: hidden; }
    html[data-ui="modern"] .pkg-page [data-version] > details > summary { padding: 12px 16px; font-weight: 650; color: var(--lg-text); transition: background .2s; }
    html[data-ui="modern"] .pkg-page [data-version] > details > summary:hover { background: var(--lg-control); }
    html[data-ui="modern"] .pkg-page [data-version] > details[open] > summary { background: var(--lg-control); }
    html[data-ui="modern"] .pkg-page [data-version] > details > form { border-color: var(--lg-sep) !important; animation: swd-sec .4s var(--lg-spring); }
    html[data-ui="modern"] .pkg-page details summary:focus-visible { outline: 2px solid #fff; outline-offset: -2px; }

    {{-- Rollout bar of a version: success, waiting and failed PCs. --}}
    html[data-ui="modern"] .swd-roll { display: grid !important; gap: 6px; margin: 14px 0 0; }
    html[data-ui="modern"] .swd-roll__bar { display: flex; gap: 3px; height: 8px; overflow: hidden; border-radius: 99px; background: var(--lg-control); }
    html[data-ui="modern"] .swd-roll__bar > span { flex-basis: 0; min-width: 8px; border-radius: 99px; transform-origin: left; animation: swd-grow .9s var(--lg-spring) backwards .2s; }
    @keyframes swd-grow { from { transform: scaleX(0); } }
    html[data-ui="modern"] .swd-roll__bar .is-ok { background: var(--lg-ok); }
    html[data-ui="modern"] .swd-roll__bar .is-warn { background: var(--lg-warn); }
    html[data-ui="modern"] .swd-roll__bar .is-bad { background: var(--lg-bad); }
    html[data-ui="modern"] .swd-roll__bar .is-none { background: var(--lg-sep); }
    html[data-ui="modern"] .swd-roll__text { display: flex; flex-wrap: wrap; gap: 4px 16px; margin: 0; font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .swd-roll__text b { font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .swd-roll__text .is-ok b { color: var(--lg-ok); }
    html[data-ui="modern"] .swd-roll__text .is-bad b { color: var(--lg-bad); }
    html[data-ui="modern"] .swd-roll__text .is-warn b { color: var(--lg-warn); }

    {{-- Fields: glass wells. --}}
    html[data-ui="modern"] .pkg-page :is(input.ds-input, select.ds-input, textarea.ds-input, input[type="search"]) { border: 1px solid var(--lg-border); border-radius: 14px; background: rgba(0, 0, 0, .26); color: var(--lg-text); transition: border-color .2s, background .2s; }
    html[data-ui="modern"] .pkg-page :is(.ds-input, textarea)::placeholder { color: var(--lg-text-3); }
    html[data-ui="modern"] .pkg-page :is(.ds-input, textarea):focus { outline: 0; border-color: rgba(255, 255, 255, .6); background: rgba(0, 0, 0, .34); }
    html[data-ui="modern"] .pkg-page select.ds-input option { color: #111; }
    html[data-ui="modern"] .pkg-page .ds-help { color: var(--lg-text-3); }
    html[data-ui="modern"] .pkg-page .ds-error, html[data-ui="modern"] .pkg-page .border-red-500 { color: var(--lg-bad); }
    html[data-ui="modern"] .pkg-page .border-red-500 { border-color: var(--lg-bad) !important; }
    html[data-ui="modern"] .pkg-page label.block > span:first-child { color: var(--lg-text-2); }

    {{-- One PC / A group / Every PC and the file source: segmented controls. --}}
    html[data-ui="modern"] .pkg-page .pkg-choice { display: inline-flex; flex-wrap: nowrap; gap: 2px; padding: 4px; border-radius: 99px; background: var(--lg-control); border: 1px solid var(--lg-border); max-width: 100%; overflow-x: auto; scrollbar-width: none; }
    html[data-ui="modern"] .pkg-page .pkg-choice label { position: relative; flex: none; gap: 0; padding: 7px 16px; border: 0; border-radius: 99px; color: var(--lg-text-2); background: transparent; white-space: nowrap; transition: background .35s var(--lg-spring), color .2s; }
    html[data-ui="modern"] .pkg-page .pkg-choice label input { position: absolute; opacity: 0; width: 0; height: 0; margin: 0; pointer-events: none; }
    html[data-ui="modern"] .pkg-page .pkg-choice label:has(input:checked) { border: 0; background: var(--lg-control-on); color: var(--lg-on-light) !important; box-shadow: 0 2px 10px rgba(0, 0, 0, .28); }
    html[data-ui="modern"] .pkg-page .pkg-choice label:has(input:focus-visible) { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] .pkg-page .pkg-chip { border: 0; background: var(--lg-control); color: var(--lg-text); transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .pkg-page .pkg-chip:hover { background: rgba(255, 255, 255, .24); }
    html[data-ui="modern"] .pkg-page .pkg-chip:active { transform: scale(.95); }

    {{-- Add a version: numbered steps as light discs, the drop zone as a dashed lens. --}}
    html[data-ui="modern"] .pkg-page .pkg-step__num { background: var(--lg-control-on); color: var(--lg-on-light); font-weight: 800; }
    html[data-ui="modern"] .pkg-page .pkg-drop { border: 1.5px dashed rgba(255, 255, 255, .34); border-radius: var(--lg-r-lg); background: rgba(0, 0, 0, .18); color: var(--lg-text); cursor: pointer; transition: border-color .2s, background .25s, transform .3s var(--lg-spring); }
    html[data-ui="modern"] .pkg-page .pkg-drop:hover { border-color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .pkg-page .pkg-drop.is-over { border-color: #fff; background: rgba(255, 255, 255, .12); transform: scale(1.01); }
    html[data-ui="modern"] .pkg-page .pkg-drop .ds-icon { color: var(--lg-text-2) !important; }
    html[data-ui="modern"] .pkg-page [data-upload-bar-wrap] { background: var(--lg-control); }
    html[data-ui="modern"] .pkg-page [data-upload-bar] { background: var(--lg-control-on); }
    html[data-ui="modern"] .pkg-page details:not([data-version] > details) { border-radius: var(--lg-r-md); border-color: var(--lg-sep) !important; }
    html[data-ui="modern"] .pkg-page .ds-alert { border-radius: var(--lg-r-md); }

    {{-- Buttons in the sections. --}}
    html[data-ui="modern"] .pkg-page .ds-btn { border-radius: 99px; transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .pkg-page .ds-btn:active { transform: scale(.97); }
    html[data-ui="modern"] .pkg-page .ds-btn--primary { border: 0; background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .pkg-page .ds-btn--primary:hover { background: #fff; }
    html[data-ui="modern"] .pkg-page .ds-btn--secondary, html[data-ui="modern"] .pkg-page .ds-btn--ghost { border: 0; background: var(--lg-control); color: var(--lg-text); }
    html[data-ui="modern"] .pkg-page .ds-btn--danger { border: 0; background: rgba(251, 113, 133, .16); color: var(--lg-bad); }
    html[data-ui="modern"] .pkg-page .ds-btn--danger:hover { background: rgba(251, 113, 133, .28); }

    {{-- Install history: rows, not a grid. --}}
    html[data-ui="modern"] .pkg-page .ds-table { border-collapse: separate; border-spacing: 0; }
    html[data-ui="modern"] .pkg-page .ds-table th { position: sticky; top: 0; z-index: 1; padding: 11px 16px; font-size: 11px; font-weight: 650; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-2); background: rgba(20, 20, 24, .86); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); border-bottom: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .pkg-page .ds-table td { padding: 12px 16px; color: var(--lg-text); border-bottom: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .pkg-page .ds-table tbody tr { transition: background .2s; }
    html[data-ui="modern"] .pkg-page .ds-table tbody tr:hover { background: rgba(255, 255, 255, .06); }

    @media (max-width: 760px) {
        html[data-ui="modern"] .pkg-page [data-version] { padding: 14px; }
        html[data-ui="modern"] .pkg-page .ds-table th, html[data-ui="modern"] .pkg-page .ds-table td { padding: 10px 12px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .pkg-page *, html[data-ui="modern"] .pkg-page > .ds-card, html[data-ui="modern"] .swd-roll__bar > span { animation: none !important; transition: none !important; }
    }
</style>
