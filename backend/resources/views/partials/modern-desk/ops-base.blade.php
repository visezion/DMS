{{--
    Modern view, Software and updates > Operations apps (Jobs, Updates, Agent delivery): the shared glass pieces the ops-* pages build on
    (title block, capsule buttons, status pills and dots, segmented control, rise and pulse motion). Black-and-white glass; color only on
    status marks. Every rule starts with the modern view selector. Included once per page by each ops-* partial.
--}}
<style>
    html[data-ui="modern"] .ops-app { display: grid !important; gap: 18px; font-family: var(--lg-font); color: var(--lg-text); min-width: 0; }
    html[data-ui="modern"] .ops-app > * { min-width: 0; }
    html[data-ui="modern"] .ops-title { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 12px 24px; animation: ops-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .ops-title__eyebrow { margin: 0 0 4px; font-size: 12.5px; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .ops-title h2 { margin: 0; font-size: clamp(2rem, 3.6vw, 3.1rem); font-weight: 800; letter-spacing: -.04em; line-height: 1.04; color: var(--lg-text); overflow-wrap: anywhere; }
    html[data-ui="modern"] .ops-title p.ops-title__sub { margin: 6px 0 0; font-size: 15px; color: var(--lg-text-2); max-width: 60ch; }
    html[data-ui="modern"] .ops-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
    html[data-ui="modern"] .ops-actions form { margin: 0; display: inline-flex; }

    html[data-ui="modern"] .ops-btn { display: inline-flex; align-items: center; justify-content: center; gap: 7px; padding: 9px 17px; border-radius: 99px; border: 1px solid var(--lg-border); font: inherit; font-size: 13.5px; font-weight: 600; line-height: 1.2; cursor: pointer; text-decoration: none; color: var(--lg-text) !important; background: var(--lg-control); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); transition: transform .3s var(--lg-spring), background .2s, box-shadow .2s; }
    html[data-ui="modern"] .ops-btn:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .ops-btn:active { transform: scale(.97); }
    html[data-ui="modern"] .ops-btn:focus-visible, html[data-ui="modern"] .ops-seg a:focus-visible, html[data-ui="modern"] .ops-seg button:focus-visible { outline: 2px solid var(--lg-text); outline-offset: 2px; }
    html[data-ui="modern"] .ops-btn--primary { color: var(--lg-on-light) !important; background: var(--lg-control-on); border-color: transparent; box-shadow: 0 6px 18px rgba(0, 0, 0, .28); }
    html[data-ui="modern"] .ops-btn--primary:hover { background: #fff; }
    html[data-ui="modern"] .ops-btn--danger { color: var(--lg-bad) !important; }
    html[data-ui="modern"] .ops-btn--sm { padding: 6px 13px; font-size: 12.5px; }
    html[data-ui="modern"] .ops-btn[disabled] { opacity: .5; pointer-events: none; }

    html[data-ui="modern"] .ops-pill { display: inline-flex; align-items: center; gap: 7px; padding: 4px 11px; border-radius: 99px; font-size: 12.5px; font-weight: 600; color: var(--lg-text-2); background: var(--lg-control); white-space: nowrap; }
    html[data-ui="modern"] .ops-pill::before { content: ""; width: 8px; height: 8px; border-radius: 50%; background: var(--lg-text-3); flex: none; }
    html[data-ui="modern"] .ops-pill[data-s="ok"]::before { background: var(--lg-ok); }
    html[data-ui="modern"] .ops-pill[data-s="warn"]::before { background: var(--lg-warn); }
    html[data-ui="modern"] .ops-pill[data-s="bad"]::before { background: var(--lg-bad); }
    html[data-ui="modern"] .ops-pill[data-s="run"]::before { background: var(--lg-text); animation: ops-pulse 1.6s ease-in-out infinite; }
    html[data-ui="modern"] .ops-pill[data-s="bare"]::before { display: none; }
    html[data-ui="modern"] .ops-pill[data-s="ok"] { color: var(--lg-ok); }
    html[data-ui="modern"] .ops-pill[data-s="warn"] { color: var(--lg-warn); }
    html[data-ui="modern"] .ops-pill[data-s="bad"] { color: var(--lg-bad); }
    html[data-ui="modern"] .ops-pill[data-s="run"] { color: var(--lg-text); }
    html[data-ui="modern"] .ops-pill[data-s="bare"] { color: var(--lg-text-2); }

    html[data-ui="modern"] .ops-seg { display: flex; flex-wrap: nowrap; gap: 2px; width: fit-content; max-width: 100%; padding: 4px; border-radius: 99px; border: 1px solid var(--lg-border); background: var(--lg-control); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); overflow-x: auto; scrollbar-width: none; }
    html[data-ui="modern"] .ops-seg::-webkit-scrollbar { display: none; }
    html[data-ui="modern"] .ops-seg a, html[data-ui="modern"] .ops-seg button { display: inline-flex; align-items: center; gap: 7px; flex: none; padding: 7px 16px; border: 0; border-radius: 99px; font: inherit; font-size: 13.5px; font-weight: 600; cursor: pointer; text-decoration: none; color: var(--lg-text-2) !important; background: transparent; transition: background .3s var(--lg-spring), color .2s; }
    html[data-ui="modern"] .ops-seg a:hover, html[data-ui="modern"] .ops-seg button:hover { color: var(--lg-text) !important; }
    html[data-ui="modern"] .ops-seg .is-on { color: var(--lg-on-light) !important; background: var(--lg-control-on); box-shadow: 0 2px 8px rgba(0, 0, 0, .25); }
    html[data-ui="modern"] .ops-seg small { font-size: 11.5px; font-weight: 700; opacity: .7; font-variant-numeric: tabular-nums; }

    html[data-ui="modern"] .ops-field { display: flex; align-items: center; gap: 10px; min-width: 0; padding: 0 16px; height: 44px; border-radius: 99px; border: 1px solid var(--lg-border); background: var(--lg-control); color: var(--lg-text-2); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); }
    html[data-ui="modern"] .ops-field:focus-within { border-color: rgba(255, 255, 255, .55); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page .ops-field input:not([type="checkbox"]):not([type="radio"]):not([type="range"]):not([type="color"]):not([type="file"]):not([type="hidden"]) { flex: 1; min-width: 0; height: 100%; border: 0 !important; outline: 0 !important; box-shadow: none !important; background: transparent !important; color: var(--lg-text) !important; padding: 0 !important; font-size: 14px; border-radius: 0 !important; min-height: 0 !important; }
    html[data-ui="modern"] .ops-empty { display: grid; justify-items: center; gap: 8px; padding: 38px 20px; text-align: center; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .ops-empty h3 { margin: 4px 0 0; font-size: 1.25rem; letter-spacing: -.02em; }
    html[data-ui="modern"] .ops-empty p { margin: 0; color: var(--lg-text-2); max-width: 46ch; }
    html[data-ui="modern"] .ops-alert { padding: 12px 18px; border-radius: var(--lg-r-md); font-size: 14px; border: 1px solid var(--lg-border); background: var(--lg-control); }
    html[data-ui="modern"] .ops-alert[data-s="warn"] { border-color: rgba(251, 191, 36, .5); }
    html[data-ui="modern"] .ops-alert[data-s="bad"] { border-color: rgba(251, 113, 133, .5); }
    html[data-ui="modern"] .ops-mono { font-family: ui-monospace, "SF Mono", Consolas, monospace; font-size: .92em; }
    html[data-ui="modern"] .ops-rise { animation: ops-rise .6s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 45ms + .08s); }

    @keyframes ops-rise { from { opacity: 0; transform: translateY(18px) scale(.985); } to { opacity: 1; transform: none; } }
    @keyframes ops-pulse { 0%, 100% { box-shadow: 0 0 0 0 rgba(245, 245, 247, .55); } 50% { box-shadow: 0 0 0 7px rgba(245, 245, 247, 0); } }
    @media (max-width: 640px) {
        html[data-ui="modern"] .ops-title h2 { font-size: 2rem; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .ops-app, html[data-ui="modern"] .ops-app *, html[data-ui="modern"] .ops-app *::before, html[data-ui="modern"] .ops-app *::after { animation: none !important; transition: none !important; }
    }
</style>
