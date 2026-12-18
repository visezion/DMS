{{--
    Modern view, Imaging app: "The image bay". Shared styles for every /admin/imaging page. The modern head (a glass lens with the page title),
    the disc shelf, the departures board, the flight tracker and the gauge all sit on the liquid glass tokens of partials/modern-ui.blade.php.
    Black-and-white; color only on small status marks. Pages without a bespoke partial get the same glass treatment through [data-img-page].
--}}
@once
<style>
    html[data-ui="modern"] [data-img-classic] { display: none !important; }

    /* ---- Motion ---- */
    @keyframes mi-rise { from { opacity: 0; transform: translateY(14px) scale(.985); } }
    @keyframes mi-draw { from { transform: scaleX(0); } }
    @keyframes mi-pulse { 0% { box-shadow: 0 0 0 0 rgba(255, 255, 255, .5); } 100% { box-shadow: 0 0 0 9px rgba(255, 255, 255, 0); } }
    @keyframes mi-pulse-warn { 0% { box-shadow: 0 0 0 0 rgba(251, 191, 36, .55); } 100% { box-shadow: 0 0 0 9px rgba(251, 191, 36, 0); } }
    @keyframes mi-spin { to { transform: rotate(360deg); } }
    @keyframes mi-ring { from { stroke-dashoffset: var(--len); } }

    /* ---- The head of every Imaging page ---- */
    html[data-ui="modern"] .mi-head.mu-only { display: flex !important; align-items: center; gap: 16px; padding: 18px 22px; border-radius: var(--lg-r-xl); animation: mi-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mi-head__disc { position: relative; flex: none; width: 52px; height: 52px; border-radius: 50%; display: grid; place-items: center; color: #0b0b0f;
        background: conic-gradient(from 20deg, #f4f4f5, #a1a1aa 22%, #f4f4f5 44%, #d4d4d8 66%, #71717a 84%, #f4f4f5); box-shadow: 0 6px 18px rgba(0, 0, 0, .35), inset 0 1px 0 rgba(255, 255, 255, .8); }
    html[data-ui="modern"] .mi-head__disc::after { content: ""; position: absolute; inset: 40%; border-radius: 50%; background: rgba(14, 14, 18, .85); box-shadow: inset 0 1px 2px rgba(0, 0, 0, .6); }
    html[data-ui="modern"] .mi-head__disc > svg { display: none; }
    html[data-ui="modern"] .mi-head__text { min-width: 0; }
    html[data-ui="modern"] .mi-head__eyebrow { margin: 0 0 2px; font: 600 11.5px/1.2 var(--lg-font); letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-2); text-shadow: 0 1px 6px rgba(0, 0, 0, .5); }
    html[data-ui="modern"] .mi-head__title { margin: 0; font: 700 clamp(24px, 3.4vw, 34px)/1.1 var(--lg-font); letter-spacing: -.03em; color: var(--lg-text); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mi-head__desc { margin: 4px 0 0; font: 400 14px/1.4 var(--lg-font); color: var(--lg-text-2); }

    /* ---- Status marks ---- */
    html[data-ui="modern"] .mi-dot { display: inline-block; flex: none; width: 9px; height: 9px; border-radius: 50%; background: #a1a1aa; vertical-align: middle; }
    html[data-ui="modern"] .mi-dot--ok { background: var(--lg-ok, #34d399); }
    html[data-ui="modern"] .mi-dot--warn { background: var(--lg-warn, #fbbf24); }
    html[data-ui="modern"] .mi-dot--bad { background: var(--lg-bad, #fb7185); }
    html[data-ui="modern"] .mi-dot--live { background: #f4f4f5; animation: mi-pulse 1.6s ease-out infinite; }
    html[data-ui="modern"] .mi-dot--warn.mi-dot--pulse { animation: mi-pulse-warn 1.8s ease-out infinite; }
    html[data-ui="modern"] .mi-state { display: inline-flex; align-items: center; gap: 7px; font: 600 13px/1 var(--lg-font); color: var(--lg-text); }

    /* ---- Capsule buttons and the segmented control ---- */
    html[data-ui="modern"] .mi-btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-height: 36px; padding: 0 16px; border-radius: 999px; border: 1px solid var(--lg-border);
        background: var(--lg-control, rgba(255, 255, 255, .12)); color: var(--lg-text); font: 600 13.5px/1 var(--lg-font); text-decoration: none; cursor: pointer; transition: transform .25s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .mi-btn:hover { background: rgba(255, 255, 255, .2); }
    html[data-ui="modern"] .mi-btn:active { transform: scale(.97); }
    html[data-ui="modern"] .mi-btn:focus-visible, html[data-ui="modern"] .mi-seg a:focus-visible, html[data-ui="modern"] .mi-disc:focus-visible, html[data-ui="modern"] .mi-row:focus-visible { outline: 2px solid #f4f4f5; outline-offset: 2px; }
    html[data-ui="modern"] .mi-btn--primary { background: #f5f5f7; color: #0b0b0f; border-color: transparent; }
    html[data-ui="modern"] .mi-btn--primary:hover { background: #fff; }
    html[data-ui="modern"] .mi-btn--danger { color: var(--lg-bad, #fb7185); }
    html[data-ui="modern"] .mi-btn--sm { min-height: 30px; padding: 0 12px; font-size: 12.5px; }
    html[data-ui="modern"] .mi-seg { display: inline-flex; flex-wrap: wrap; gap: 2px; padding: 3px; border-radius: 999px; background: rgba(0, 0, 0, .28); border: 1px solid rgba(255, 255, 255, .1); }
    html[data-ui="modern"] body.admin-layout-shell .mi-seg a { padding: 7px 14px; border-radius: 999px; font: 600 13px/1 var(--lg-font); color: var(--lg-text-2); text-decoration: none; transition: background .25s var(--lg-spring), color .2s; }
    html[data-ui="modern"] .mi-seg a:hover { color: var(--lg-text); }
    html[data-ui="modern"] body.admin-layout-shell .mi-seg a[aria-current="true"] { background: #f5f5f7; color: #0b0b0f; box-shadow: 0 2px 8px rgba(0, 0, 0, .3); }

    /* ---- Setup pipeline (Images) ---- */
    html[data-ui="modern"] .mi-pipe { padding: 20px 22px; border-radius: var(--lg-r-xl); animation: mi-rise .55s .05s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mi-pipe__top { display: flex; align-items: center; justify-content: space-between; gap: 14px; flex-wrap: wrap; }
    html[data-ui="modern"] .mi-pipe__title { margin: 0; font: 700 20px/1.2 var(--lg-font); letter-spacing: -.02em; }
    html[data-ui="modern"] .mi-pipe__sum { margin: 2px 0 0; font: 400 13.5px/1.4 var(--lg-font); color: var(--lg-text-2); }
    html[data-ui="modern"] .mi-pipe__sum strong { color: var(--lg-text); }
    html[data-ui="modern"] .mi-pipe__bar { height: 4px; margin: 14px 0 6px; border-radius: 4px; background: rgba(255, 255, 255, .12); overflow: hidden; }
    html[data-ui="modern"] .mi-pipe__bar i { display: block; height: 100%; width: var(--p, 0%); border-radius: inherit; background: #f4f4f5; transform-origin: left; animation: mi-draw 1s .25s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mi-pipe__toggle { all: unset; cursor: pointer; padding: 7px 14px; border-radius: 999px; border: 1px solid var(--lg-border); font: 600 12.5px/1 var(--lg-font); color: var(--lg-text-2); }
    html[data-ui="modern"] .mi-pipe__toggle:focus-visible { outline: 2px solid #f4f4f5; outline-offset: 2px; }
    html[data-ui="modern"] .mi-steps { list-style: none; margin: 8px 0 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 8px; }
    html[data-ui="modern"] .mi-step { position: relative; display: flex; gap: 11px; align-items: flex-start; padding: 12px 13px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .05); border: 1px solid transparent; animation: mi-rise .5s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 45ms + .15s); }
    html[data-ui="modern"] .mi-step[data-next="1"] { background: rgba(255, 255, 255, .11); border-color: rgba(255, 255, 255, .32); }
    html[data-ui="modern"] .mi-step__node { margin-top: 3px; }
    html[data-ui="modern"] .mi-step__body { min-width: 0; flex: 1; }
    html[data-ui="modern"] .mi-step__title { margin: 0; font: 600 14px/1.3 var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"] .mi-step__opt { font-weight: 400; color: var(--lg-text-3); }
    html[data-ui="modern"] .mi-step__detail { margin: 3px 0 0; font: 400 12.5px/1.4 var(--lg-font); color: var(--lg-text-2); }
    html[data-ui="modern"] .mi-step .mi-btn { margin-top: 9px; }
    html[data-ui="modern"] .mi-step[data-done="1"] .mi-step__title { color: var(--lg-text-2); }

    /* ---- Disc shelf (Images) ---- */
    html[data-ui="modern"] .mi-shelf__head { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; margin: 6px 4px 12px; flex-wrap: wrap; }
    html[data-ui="modern"] .mi-shelf__head h2 { margin: 0; font: 700 22px/1.2 var(--lg-font); letter-spacing: -.025em; color: var(--lg-text); }
    html[data-ui="modern"] .mi-stat { display: inline-flex; gap: 18px; flex-wrap: wrap; font: 400 13px/1 var(--lg-font); color: var(--lg-text-2); }
    html[data-ui="modern"] .mi-stat b { color: var(--lg-text); font-weight: 700; font-size: 15px; margin-right: 4px; }
    html[data-ui="modern"] .mi-discs { display: grid; grid-template-columns: repeat(auto-fill, minmax(270px, 1fr)); gap: 14px; }
    html[data-ui="modern"] .mi-disc { display: grid; grid-template-columns: auto 1fr; gap: 6px 16px; align-items: center; padding: 18px; border-radius: var(--lg-r-lg); text-decoration: none; color: var(--lg-text);
        animation: mi-rise .55s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 55ms + .2s); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mi-disc:hover { transform: translateY(-3px); }
    html[data-ui="modern"] .mi-disc:active { transform: scale(.97); }
    html[data-ui="modern"] .mi-disc__cd { position: relative; width: 62px; height: 62px; border-radius: 50%; grid-row: span 2;
        background: conic-gradient(from 10deg, #f4f4f5, #a1a1aa 20%, #e4e4e7 40%, #71717a 62%, #d4d4d8 80%, #f4f4f5); box-shadow: 0 8px 20px rgba(0, 0, 0, .4), inset 0 1px 0 rgba(255, 255, 255, .8); transition: transform 1.2s var(--lg-spring); }
    html[data-ui="modern"] .mi-disc__cd::after { content: ""; position: absolute; inset: 38%; border-radius: 50%; background: rgba(14, 14, 18, .9); box-shadow: inset 0 1px 2px rgba(0, 0, 0, .7); }
    html[data-ui="modern"] .mi-disc:hover .mi-disc__cd { transform: rotate(200deg); }
    html[data-ui="modern"] .mi-disc[data-empty="1"] .mi-disc__cd { background: conic-gradient(from 10deg, rgba(255, 255, 255, .22), rgba(255, 255, 255, .06) 50%, rgba(255, 255, 255, .22)); box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .2); }
    html[data-ui="modern"] .mi-disc__name { margin: 0; font: 650 16.5px/1.25 var(--lg-font); letter-spacing: -.015em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mi-disc__sub { margin: 0; font: 400 12.5px/1.35 var(--lg-font); color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mi-disc__meta { grid-column: 1 / -1; display: flex; gap: 8px; flex-wrap: wrap; align-items: center; padding-top: 12px; margin-top: 4px; border-top: 1px solid var(--lg-sep); font: 400 12.5px/1 var(--lg-font); color: var(--lg-text-2); }
    html[data-ui="modern"] .mi-chip { display: inline-flex; align-items: center; gap: 6px; padding: 5px 10px; border-radius: 999px; background: rgba(255, 255, 255, .1); font: 600 12px/1 var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"] .mi-empty { padding: 36px 20px; text-align: center; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .mi-empty h3 { margin: 12px 0 4px; font: 700 20px/1.2 var(--lg-font); letter-spacing: -.02em; }
    html[data-ui="modern"] .mi-empty p { margin: 0 auto 16px; max-width: 46ch; color: var(--lg-text-2); font: 400 14px/1.45 var(--lg-font); }
    html[data-ui="modern"] .mi-empty .mi-disc__cd { margin: 0 auto; display: block; animation: mi-spin 14s linear infinite; }

    /* ---- Departures board (Deployments) ---- */
    html[data-ui="modern"] .mi-tally { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; animation: mi-rise .5s .05s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mi-tally > div { padding: 16px 18px; border-radius: var(--lg-r-lg); display: flex; flex-direction: column; gap: 6px; }
    html[data-ui="modern"] .mi-tally b { font: 700 clamp(28px, 4vw, 40px)/1 var(--lg-font); letter-spacing: -.03em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mi-tally span { font: 600 12.5px/1 var(--lg-font); color: var(--lg-text-2); display: inline-flex; align-items: center; gap: 7px; }
    html[data-ui="modern"] .mi-bar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
    html[data-ui="modern"] .mi-list { list-style: none; margin: 0; padding: 6px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .mi-row { display: grid; grid-template-columns: minmax(130px, 1.1fr) minmax(130px, 1.4fr) minmax(150px, 1fr) minmax(120px, .9fr) auto; gap: 8px 16px; align-items: center; padding: 13px 16px; border-radius: var(--lg-r-md);
        animation: mi-rise .45s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 28ms + .1s); transition: background .2s; }
    html[data-ui="modern"] .mi-row + .mi-row { box-shadow: 0 -1px 0 var(--lg-sep); }
    html[data-ui="modern"] .mi-row:hover { background: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .mi-row__host { font: 650 15px/1.25 var(--lg-font); color: var(--lg-text); text-decoration: none; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mi-row__sub, html[data-ui="modern"] .mi-row small { display: block; font: 400 12px/1.35 var(--lg-font); color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mi-row__err { color: var(--lg-bad, #fb7185) !important; }
    html[data-ui="modern"] .mi-track { display: flex; gap: 4px; margin-top: 7px; }
    html[data-ui="modern"] .mi-track i { flex: 1; height: 4px; border-radius: 4px; background: rgba(255, 255, 255, .14); transform-origin: left; }
    html[data-ui="modern"] .mi-track i.is-on { background: #f4f4f5; animation: mi-draw .6s calc(var(--k, 0) * 90ms + .3s) var(--lg-spring) backwards; }
    html[data-ui="modern"] .mi-track.is-ok i.is-on { background: var(--lg-ok, #34d399); }
    html[data-ui="modern"] .mi-track.is-bad i.is-end { background: var(--lg-bad, #fb7185); }
    html[data-ui="modern"] .mi-pager { padding: 12px 8px 4px; }

    /* ---- Flight tracker (one deployment) ---- */
    html[data-ui="modern"] .mi-flight { padding: 24px; border-radius: var(--lg-r-xl); animation: mi-rise .55s .05s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mi-flight__top { display: flex; justify-content: space-between; gap: 16px; align-items: flex-start; flex-wrap: wrap; }
    html[data-ui="modern"] .mi-flight__host { margin: 4px 0 6px; font: 700 clamp(28px, 4.4vw, 44px)/1.05 var(--lg-font); letter-spacing: -.035em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mi-flight__what { margin: 0; font: 400 14px/1.4 var(--lg-font); color: var(--lg-text-2); }
    html[data-ui="modern"] .mi-dock { display: flex; gap: 8px; flex-wrap: wrap; }
    html[data-ui="modern"] .mi-dock form { margin: 0; }
    html[data-ui="modern"] .mi-legs { list-style: none; margin: 26px 0 6px; padding: 0; display: grid; grid-template-columns: repeat(5, 1fr); gap: 0; position: relative; }
    html[data-ui="modern"] .mi-leg { position: relative; padding-top: 24px; padding-right: 8px; font: 400 12.5px/1.35 var(--lg-font); color: var(--lg-text-3); }
    html[data-ui="modern"] .mi-leg::before { content: ""; position: absolute; left: 0; right: 0; top: 4px; height: 3px; border-radius: 3px; background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mi-leg.is-on::before { background: #f4f4f5; transform-origin: left; animation: mi-draw .7s calc(var(--k, 0) * .16s + .3s) var(--lg-spring) backwards; }
    html[data-ui="modern"] .mi-leg.is-on.is-ok::before { background: var(--lg-ok, #34d399); }
    html[data-ui="modern"] .mi-leg.is-bad::before { background: var(--lg-bad, #fb7185); }
    html[data-ui="modern"] .mi-leg b { display: block; font: 600 13px/1.3 var(--lg-font); color: var(--lg-text-2); }
    html[data-ui="modern"] .mi-leg.is-on b { color: var(--lg-text); }
    html[data-ui="modern"] .mi-leg time { display: block; margin-top: 2px; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mi-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 10px; margin-top: 20px; }
    html[data-ui="modern"] .mi-facts > div { padding: 12px 14px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mi-facts dt { font: 600 11.5px/1.2 var(--lg-font); letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .mi-facts dd { margin: 4px 0 0; font: 500 14px/1.4 var(--lg-font); color: var(--lg-text); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mi-note { margin-top: 16px; padding: 12px 14px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .07); border-left: 3px solid #a1a1aa; font: 400 13.5px/1.45 var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"] .mi-note--bad { border-left-color: var(--lg-bad, #fb7185); }

    /* ---- Gauge (Readiness) ---- */
    html[data-ui="modern"] .mi-gauge { display: grid; grid-template-columns: auto 1fr; gap: 26px; align-items: center; padding: 24px 28px; border-radius: var(--lg-r-xl); animation: mi-rise .55s .05s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mi-ring { position: relative; width: 132px; height: 132px; }
    html[data-ui="modern"] .mi-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); }
    html[data-ui="modern"] .mi-ring circle { fill: none; stroke-width: 9; stroke-linecap: round; }
    html[data-ui="modern"] .mi-ring circle:first-child { stroke: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mi-ring circle:last-child { stroke: #f4f4f5; stroke-dasharray: var(--len); stroke-dashoffset: var(--off); animation: mi-ring 1.2s .25s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mi-ring[data-all="1"] circle:last-child { stroke: var(--lg-ok, #34d399); }
    html[data-ui="modern"] .mi-ring b { position: absolute; inset: 0; display: grid; place-items: center; font: 700 34px/1 var(--lg-font); letter-spacing: -.03em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mi-gauge h2 { margin: 0; font: 700 24px/1.2 var(--lg-font); letter-spacing: -.025em; }
    html[data-ui="modern"] .mi-gauge p { margin: 6px 0 0; font: 400 14px/1.5 var(--lg-font); color: var(--lg-text-2); max-width: 70ch; }
    html[data-ui="modern"] .mi-crit { list-style: none; margin: 0; padding: 6px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .mi-crit li { display: flex; gap: 14px; align-items: flex-start; padding: 14px 16px; animation: mi-rise .45s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 40ms + .2s); }
    html[data-ui="modern"] .mi-crit li + li { box-shadow: 0 -1px 0 var(--lg-sep); }
    html[data-ui="modern"] .mi-crit .mi-dot { margin-top: 5px; }
    html[data-ui="modern"] .mi-crit strong { display: block; font: 600 14.5px/1.35 var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"] .mi-crit span { display: block; margin-top: 2px; font: 400 12.5px/1.45 var(--lg-font); color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mi-crit em { margin-left: auto; flex: none; font: 600 12px/1 var(--lg-font); font-style: normal; color: var(--lg-text-2); padding-top: 4px; }

    /* ---- Other Imaging pages: the same glass, no amber or colored blocks ---- */
    html[data-ui="modern"] body.admin-layout-shell [data-img-page] > * { animation: mi-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"] body.admin-layout-shell [data-img-page] > *:nth-child(2) { animation-delay: .06s; }
    html[data-ui="modern"] body.admin-layout-shell [data-img-page] > *:nth-child(3) { animation-delay: .12s; }
    html[data-ui="modern"] body.admin-layout-shell [data-img-page] > *:nth-child(n+4) { animation-delay: .18s; }
    html[data-ui="modern"] body.admin-layout-shell [data-img-page] :is([class*="bg-amber"], [class*="bg-emerald"], [class*="bg-rose"], [class*="bg-sky"], [class*="bg-slate-50"]) { background: rgba(255, 255, 255, .07) !important; }
    html[data-ui="modern"] body.admin-layout-shell [data-img-page] :is([class*="border-amber"], [class*="border-emerald"], [class*="border-slate-"]) { border-color: rgba(255, 255, 255, .16) !important; }
    html[data-ui="modern"] body.admin-layout-shell [data-img-page] :is(.text-amber-700, .text-amber-800) { color: var(--lg-warn, #fbbf24) !important; }
    html[data-ui="modern"] body.admin-layout-shell [data-img-page] :is(.text-emerald-700, .text-emerald-600) { color: var(--lg-ok, #34d399) !important; }
    html[data-ui="modern"] body.admin-layout-shell [data-img-page] :is(.text-rose-700, .text-rose-600) { color: var(--lg-bad, #fb7185) !important; }
    html[data-ui="modern"] body.admin-layout-shell [data-img-page] :is(.text-slate-500, .text-slate-600) { color: var(--lg-text-2) !important; }
    html[data-ui="modern"] body.admin-layout-shell [data-img-page] .bg-sky-600 { background: #f4f4f5 !important; }
    html[data-ui="modern"] body.admin-layout-shell [data-img-page] .ds-card { border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] body.admin-layout-shell [data-img-page] .ds-card__title { font-size: 16px; letter-spacing: -.015em; }
    html[data-ui="modern"] body.admin-layout-shell [data-img-page] :is(.ds-table tbody tr):hover { background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] body.admin-layout-shell [data-img-page] .ds-table-wrap { overflow-x: auto; }
    html[data-ui="modern"] body.admin-layout-shell [data-img-page] :is(input, select, textarea) { max-width: 100%; }

    @media (max-width: 860px) {
        html[data-ui="modern"] .mi-row { grid-template-columns: 1fr auto; }
        html[data-ui="modern"] .mi-row > :nth-child(2), html[data-ui="modern"] .mi-row > :nth-child(3), html[data-ui="modern"] .mi-row > :nth-child(4) { grid-column: 1 / -1; }
        html[data-ui="modern"] .mi-gauge { grid-template-columns: 1fr; justify-items: start; }
        html[data-ui="modern"] .mi-legs { grid-template-columns: 1fr; gap: 14px; }
        html[data-ui="modern"] .mi-leg { padding-top: 14px; }
    }
    @media (max-width: 520px) {
        html[data-ui="modern"] .mi-head { padding: 14px 16px; gap: 12px; }
        html[data-ui="modern"] .mi-head__disc { width: 42px; height: 42px; }
        html[data-ui="modern"] .mi-tally { gap: 6px; }
        html[data-ui="modern"] .mi-tally > div { padding: 12px; }
        html[data-ui="modern"] .mi-flight, html[data-ui="modern"] .mi-pipe { padding: 16px; }
        html[data-ui="modern"] .mi-seg { display: flex; overflow-x: auto; flex-wrap: nowrap; max-width: 100%; }
        html[data-ui="modern"] .mi-seg a { white-space: nowrap; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mi-head, html[data-ui="modern"] .mi-pipe, html[data-ui="modern"] .mi-step, html[data-ui="modern"] .mi-disc, html[data-ui="modern"] .mi-tally, html[data-ui="modern"] .mi-row,
        html[data-ui="modern"] .mi-flight, html[data-ui="modern"] .mi-gauge, html[data-ui="modern"] .mi-crit li, html[data-ui="modern"] .mi-pipe__bar i, html[data-ui="modern"] .mi-track i,
        html[data-ui="modern"] .mi-leg::before, html[data-ui="modern"] .mi-ring circle, html[data-ui="modern"] .mi-dot, html[data-ui="modern"] .mi-empty .mi-disc__cd,
        html[data-ui="modern"] body.admin-layout-shell [data-img-page] > * { animation: none !important; }
        html[data-ui="modern"] .mi-disc, html[data-ui="modern"] .mi-disc__cd, html[data-ui="modern"] .mi-btn { transition: none; }
    }
</style>
@endonce
