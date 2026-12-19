{{--
    Modern view, Workstation Protection (computers, one PC, batch, recovery, review): the shared liquid-glass pieces of these pages.
    CSS only, included once by each page partial. The classic header and tabs are replaced by each page's own hero; the classic sections
    stay in the page (same forms, routes and fields) and are only re-skinned here as glass lenses.
--}}
<style>
    html[data-ui="modern"] .protection-shell:has(.mu-pd) > .ds-page-header { display: none !important; }
    @media (min-width: 901px) {
        html[data-ui="modern"] .protection-shell:has(.mu-pd) > :is(.ds-tabs, .ds-subtabs) { display: none !important; }
    }
    html[data-ui="modern"] [data-pd-classic] { display: none !important; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) { font-family: var(--lg-font); }

    html[data-ui="modern"] .mu-pd { display: grid !important; gap: 14px; color: var(--lg-text); font-family: var(--lg-font); min-width: 0; }
    html[data-ui="modern"] .mu-pd * { box-sizing: border-box; }
    html[data-ui="modern"] .mu-pd :is(a, button, summary, input, select):focus-visible { outline: 2px solid #f5f5f7; outline-offset: 2px; }

    html[data-ui="modern"] .mu-pd-hero { padding: 22px 24px; border-radius: var(--lg-r-xl); animation: mu-pd-rise .6s var(--lg-spring) both; }
    html[data-ui="modern"] .mu-pd-eyebrow { margin: 0 0 4px; font-size: 12px; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pd-title { margin: 0; font-size: clamp(1.9rem, 4.2vw, 2.9rem); line-height: 1.04; font-weight: 750; letter-spacing: -.035em; color: var(--lg-text); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-pd-sub { margin: 8px 0 0; max-width: 60ch; font-size: 15px; line-height: 1.45; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-pd-row { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
    html[data-ui="modern"] .mu-pd-between { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 14px; }

    html[data-ui="modern"] .mu-pd-btn:is(a, button) {
        display: inline-flex; align-items: center; justify-content: center; gap: 7px; min-height: 38px; padding: 0 18px; border-radius: 999px; cursor: pointer;
        font: 600 14px/1 var(--lg-font); letter-spacing: -.01em; text-decoration: none; color: var(--lg-text); background: var(--lg-control);
        border: 1px solid var(--lg-border); box-shadow: var(--lg-edge); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur);
        transition: transform .25s var(--lg-spring), background .2s, box-shadow .2s;
    }
    html[data-ui="modern"] .mu-pd-btn:is(a, button):hover { background: rgba(255, 255, 255, .24); }
    html[data-ui="modern"] .mu-pd-btn:is(a, button):active { transform: scale(.97); }
    html[data-ui="modern"] .mu-pd-btn--primary:is(a, button) { background: var(--lg-control-on); color: var(--lg-on-light); border-color: transparent; }
    html[data-ui="modern"] .mu-pd-btn--primary:is(a, button):hover { background: #fff; }

    html[data-ui="modern"] .mu-pd-dot { display: inline-block; flex: none; width: 9px; height: 9px; border-radius: 50%; background: var(--pd-c, #a1a1aa); box-shadow: 0 0 0 3px color-mix(in srgb, var(--pd-c, #a1a1aa) 22%, transparent); }
    html[data-ui="modern"] [data-state="ok"] { --pd-c: var(--lg-ok); }
    html[data-ui="modern"] [data-state="warn"] { --pd-c: var(--lg-warn); }
    html[data-ui="modern"] [data-state="bad"] { --pd-c: var(--lg-bad); }
    html[data-ui="modern"] [data-state="maint"] { --pd-c: #f4f4f5; }
    html[data-ui="modern"] [data-state="off"] { --pd-c: #71717a; }
    html[data-ui="modern"] [data-state="na"] { --pd-c: #a1a1aa; }
    html[data-ui="modern"] :is([data-state="warn"], [data-state="maint"], [data-state="bad"]) .mu-pd-dot, html[data-ui="modern"] .mu-pd-dot--live { animation: mu-pd-pulse 2.2s ease-in-out infinite; }

    html[data-ui="modern"] .mu-pd-seg { display: inline-flex; max-width: 100%; padding: 3px; gap: 2px; overflow-x: auto; scrollbar-width: none; border-radius: 999px; background: rgba(0, 0, 0, .28); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-pd-seg::-webkit-scrollbar { display: none; }
    html[data-ui="modern"] .mu-pd-seg > a { display: inline-flex; align-items: center; gap: 6px; flex: none; padding: 7px 14px; border-radius: 999px; font-size: 13px; font-weight: 600; text-decoration: none; white-space: nowrap; color: var(--lg-text-2); transition: background .25s var(--lg-spring), color .2s, transform .25s var(--lg-spring); }
    html[data-ui="modern"] .mu-pd-seg > a:hover { color: var(--lg-text); }
    html[data-ui="modern"] .mu-pd-seg > a:active { transform: scale(.96); }
    html[data-ui="modern"] .mu-pd-seg > a.is-on, html[data-ui="modern"] .mu-pd-seg > a[aria-current] { background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .mu-pd-seg > a small { font-size: 11.5px; font-weight: 600; opacity: .6; font-variant-numeric: tabular-nums; }

    html[data-ui="modern"] .mu-pd-list { margin: 0; padding: 0; list-style: none; border-radius: var(--lg-r-md); overflow: hidden; background: rgba(0, 0, 0, .22); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-pd-list > li { display: flex; align-items: center; justify-content: space-between; gap: 14px; padding: 11px 16px; font-size: 14px; position: relative; }
    html[data-ui="modern"] .mu-pd-list > li + li::before { content: ""; position: absolute; top: 0; left: 16px; right: 0; height: 1px; background: var(--lg-sep); }
    html[data-ui="modern"] .mu-pd-list > li > span:first-child { color: var(--lg-text-2); flex: none; }
    html[data-ui="modern"] .mu-pd-list > li > :last-child { text-align: right; font-weight: 600; color: var(--lg-text); min-width: 0; overflow-wrap: anywhere; }

    html[data-ui="modern"] .mu-pd-meter { height: 7px; border-radius: 999px; background: rgba(255, 255, 255, .14); overflow: hidden; }
    html[data-ui="modern"] .mu-pd-meter > i { display: block; height: 100%; width: var(--w, 0%); border-radius: inherit; background: var(--pd-c, #f4f4f5); transform-origin: left; animation: mu-pd-grow .9s var(--lg-spring) both .25s; }

    html[data-ui="modern"] .protection-shell:has(.mu-pd) > :is(section, details, article, form):not(.mu-pd, [data-pd-classic], .pd-plain),
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pd-plain > :is(section, details, article):not([data-pd-classic]),
    html[data-ui="modern"] .protection-shell:has(.mu-pd) [data-pd-glass] {
        position: relative; isolation: isolate; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur);
        border: 1px solid var(--lg-border); border-radius: var(--lg-r-lg); box-shadow: var(--lg-edge), var(--lg-shadow); color: var(--lg-text);
        animation: mu-pd-rise .6s var(--lg-spring) both;
    }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) > :is(section, details, article, form):not(.mu-pd, [data-pd-classic], .pd-plain)::before,
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pd-plain > :is(section, details, article):not([data-pd-classic])::before,
    html[data-ui="modern"] .protection-shell:has(.mu-pd) [data-pd-glass]::before {
        content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none;
    }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pd-plain:is(section, form, div) { padding: 0 !important; background: none !important; border: 0 !important; box-shadow: none !important; -webkit-backdrop-filter: none !important; backdrop-filter: none !important; animation: none !important; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pd-plain > :is(section, article):not([data-pd-classic]) { padding: 18px 20px; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pd-plain { display: grid; gap: 14px; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pd-plain > * { margin-top: 0 !important; margin-bottom: 0 !important; }
    html[data-ui="modern"] .pd-confirm { position: sticky; bottom: 14px; z-index: 20; padding: 12px 16px; border-radius: 999px; background: var(--lg-fill), rgba(14, 14, 18, .82); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), 0 18px 44px rgba(0, 0, 0, .45); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) > details > summary { cursor: pointer; font-size: 16px; font-weight: 650; letter-spacing: -.01em; list-style: none; display: flex; align-items: center; justify-content: space-between; gap: 12px; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) > details > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) > details > summary::after { content: ""; width: 8px; height: 8px; flex: none; border-right: 2px solid var(--lg-text-3); border-bottom: 2px solid var(--lg-text-3); transform: rotate(45deg); transition: transform .3s var(--lg-spring); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) > details[open] > summary::after { transform: rotate(-135deg); }

    html[data-ui="modern"] .protection-shell:has(.mu-pd) :is([class~="bg-amber-50"], [class~="bg-rose-50"], [class~="bg-sky-50"], [class~="bg-white"]):not(.mu-pd-hero, .protection-shell > *, .pd-plain > *, [data-pd-glass]) {
        background: rgba(0, 0, 0, .2) !important; border-color: var(--lg-sep) !important; color: var(--lg-text) !important; box-shadow: none;
    }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) [class~="bg-amber-50"] { border-left: 3px solid var(--lg-warn) !important; border-radius: var(--lg-r-sm); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) [class~="bg-rose-50"] { border-left: 3px solid var(--lg-bad) !important; border-radius: var(--lg-r-sm); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) :is([class*="text-amber-"], [class*="text-rose-"], [class*="text-sky-"]) { color: var(--lg-text-2) !important; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) :is([class*="text-slate-9"], [class*="text-slate-8"], [class*="text-slate-7"]) { color: var(--lg-text) !important; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) :is([class*="text-slate-6"], [class*="text-slate-5"], [class*="text-slate-4"]) { color: var(--lg-text-3) !important; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) :is(.font-semibold, h3, h4)[class*="text-"] { color: var(--lg-text); }

    html[data-ui="modern"] .protection-shell:has(.mu-pd) :is(.pr-field, input[type="text"], input[type="password"], input[type="number"], select, textarea) {
        border-radius: 14px; background: rgba(0, 0, 0, .3); border: 1px solid var(--lg-sep); color: var(--lg-text); min-height: 40px;
        transition: border-color .2s, background .2s, box-shadow .2s;
    }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) :is(.pr-field, input, select, textarea):focus { border-color: rgba(255, 255, 255, .55); box-shadow: 0 0 0 3px rgba(255, 255, 255, .14); outline: none; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pr-label { font-size: 12px; font-weight: 600; letter-spacing: .02em; color: var(--lg-text-2); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pr-btn { border-radius: 999px; min-height: 38px; font-weight: 600; transition: transform .25s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pr-btn:active:not(:disabled) { transform: scale(.97); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pr-btn-primary { background: var(--lg-control-on); color: var(--lg-on-light); border-color: transparent; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pr-btn-secondary { background: var(--lg-control); color: var(--lg-text); border: 1px solid var(--lg-border); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pr-btn-danger { background: rgba(251, 113, 133, .16); color: #fecdd3; border: 1px solid rgba(251, 113, 133, .45); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pr-btn-caution { background: rgba(251, 191, 36, .14); color: #fde68a; border: 1px solid rgba(251, 191, 36, .45); }

    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pr-table { border-collapse: separate; border-spacing: 0; width: 100%; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pr-table thead th { font-size: 11.5px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); background: transparent; border-bottom: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pr-table td { border-bottom: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pr-table tbody tr:last-child td { border-bottom: 0; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) .pr-table tbody tr:hover td { background: rgba(255, 255, 255, .05); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) :is([class*="border-sky-"], [class*="border-orange-"], [class*="border-violet-"], [class*="border-indigo-"]):is(.rounded-full) { background: rgba(255, 255, 255, .12) !important; border-color: var(--lg-border) !important; color: var(--lg-text) !important; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) :is([class*="border-amber-"]).rounded-full { background: rgba(251, 191, 36, .16) !important; border-color: rgba(251, 191, 36, .5) !important; color: #fde68a !important; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) :is([class*="border-rose-"]).rounded-full { background: rgba(251, 113, 133, .16) !important; border-color: rgba(251, 113, 133, .5) !important; color: #fecdd3 !important; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd) [class*="border-emerald-"].rounded-full { background: rgba(52, 211, 153, .16) !important; border-color: rgba(52, 211, 153, .5) !important; color: #a7f3d0 !important; }

    @keyframes mu-pd-rise { from { opacity: 0; transform: translateY(16px) scale(.985); } to { opacity: 1; transform: none; } }
    @keyframes mu-pd-grow { from { transform: scaleX(0); } to { transform: scaleX(1); } }
    @keyframes mu-pd-pulse { 50% { box-shadow: 0 0 0 7px color-mix(in srgb, var(--pd-c, #a1a1aa) 6%, transparent); } }
    @media (max-width: 900px) {
        html[data-ui="modern"] .mu-pd-hero { padding: 18px 16px; border-radius: var(--lg-r-lg); }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .protection-shell:has(.mu-pd), html[data-ui="modern"] .protection-shell:has(.mu-pd) * { animation: none !important; transition: none !important; }
    }
</style>
