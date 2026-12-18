{{--
    Modern view, Updates app: the glass skin the classic markup of the Updates pages wears (update triage deck, patch run lanes, run
    pipeline, device card). Pure CSS on the page's own elements and on a few mu-only marks; nothing here changes a form or a route.
    Included once by the x-patch.page component.
--}}
<style>
    html[data-ui="modern"] [data-patch-page] > [data-patch-error], html[data-ui="modern"] [data-patch-page] > [data-patch-status] { border-radius: var(--lg-r-md); }
    html[data-ui="modern"] [data-patch-page] .pr-field { min-height: 40px; border-radius: 99px !important; padding: 0 16px; }
    html[data-ui="modern"] [data-patch-page] select.pr-field { padding-right: 34px; }

    {{-- Updates: the triage deck. Every update is a card with a severity spine; its decision buttons sit at the right. --}}
    html[data-ui="modern"] [data-ops-triage] > .ds-card__header { display: none; }
    html[data-ui="modern"] [data-ops-triage], html[data-ui="modern"] [data-ops-triage] .ds-card__body { padding: 0 !important; background: transparent !important; border: 0 !important; box-shadow: none !important; }
    html[data-ui="modern"] [data-ops-triage] nav[aria-label="Filter"] { display: flex; flex-wrap: nowrap; gap: 2px; width: fit-content; max-width: 100%; padding: 4px; border-radius: 99px; border: 1px solid var(--lg-border); background: var(--lg-control); overflow-x: auto; scrollbar-width: none; }
    html[data-ui="modern"] [data-ops-triage] .pr-tab { flex: none; border: 0 !important; border-radius: 99px !important; padding: 7px 16px; font-size: 13.5px; font-weight: 600; color: var(--lg-text-2) !important; background: transparent !important; box-shadow: none !important; text-decoration: none; transition: background .3s var(--lg-spring), color .2s; }
    html[data-ui="modern"] [data-ops-triage] .pr-tab.is-active { color: var(--lg-on-light) !important; background: var(--lg-control-on) !important; box-shadow: 0 2px 8px rgba(0, 0, 0, .25) !important; }
    html[data-ui="modern"] [data-ops-triage] > .ds-card__body > ul { margin-top: 16px !important; display: grid; gap: 12px; }
    html[data-ui="modern"] [data-update-row] { position: relative; display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: 10px 22px; padding: 16px 22px 16px 28px !important; border-radius: var(--lg-r-lg) !important; border: 1px solid var(--lg-border) !important; background: var(--lg-fill), var(--lg-tint) !important; -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); overflow: hidden; animation: ops-rise .55s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 40ms + .08s); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] [data-update-row]:hover { transform: translateY(-2px); }
    html[data-ui="modern"] [data-update-row] .ops-spine { position: absolute; left: 0; top: 0; bottom: 0; width: 7px; background: var(--lg-text-3); }
    html[data-ui="modern"] [data-update-row][data-sev="critical"] .ops-spine { background: var(--lg-bad); }
    html[data-ui="modern"] [data-update-row][data-sev="important"] .ops-spine { background: var(--lg-warn); }
    html[data-ui="modern"] [data-update-row] .ops-meter { position: absolute; left: 7px; right: 0; bottom: 0; height: 3px; background: transparent; }
    html[data-ui="modern"] [data-update-row] .ops-meter i { display: block; height: 100%; width: var(--w, 0%); background: var(--lg-text); opacity: .55; transform-origin: left; animation: ops-grow-x 1s var(--lg-spring) backwards .4s; }
    html[data-ui="modern"] [data-update-row] > div:first-child { grid-column: 1; min-width: 0; }
    html[data-ui="modern"] [data-update-row] > div:first-child > div:first-child { display: grid; gap: 8px; }
    html[data-ui="modern"] [data-update-row] > div:first-child p.font-medium { font-size: 1.05rem; font-weight: 650; letter-spacing: -.015em; color: var(--lg-text); }
    html[data-ui="modern"] [data-update-row] :is(.text-slate-500, .text-slate-600) { color: var(--lg-text-3) !important; }
    html[data-ui="modern"] [data-update-row] > p { grid-column: 1; margin: 0 !important; }
    html[data-ui="modern"] [data-update-row] > form { grid-column: 2; grid-row: 1 / span 2; margin: 0 !important; justify-content: flex-end; }
    html[data-ui="modern"] [data-update-row] > form label { color: var(--lg-text-3) !important; }
    @media (max-width: 860px) {
        html[data-ui="modern"] [data-update-row] { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] [data-update-row] > form { grid-column: 1; grid-row: auto; justify-content: flex-start; }
    }

    {{-- Patch runs: window lanes. A lane bar on the left carries the state. --}}
    html[data-ui="modern"] [data-runs] > .ds-card__header { display: none; }
    html[data-ui="modern"] [data-runs], html[data-ui="modern"] [data-runs] .ds-card__body { padding: 0 !important; background: transparent !important; border: 0 !important; box-shadow: none !important; }
    html[data-ui="modern"] [data-runs] ul { display: grid; gap: 12px; }
    html[data-ui="modern"] [data-run-row] { position: relative; padding: 18px 22px 18px 30px !important; border: 1px solid var(--lg-border) !important; border-radius: var(--lg-r-lg); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); overflow: hidden; animation: ops-rise .55s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 40ms + .08s); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] [data-run-row]:hover { transform: translateX(4px); }
    html[data-ui="modern"] [data-run-row] > div > a { font-size: 1.1rem; font-weight: 700; letter-spacing: -.02em; color: var(--lg-text) !important; text-decoration: none; }
    html[data-ui="modern"] [data-run-row] > div > a:hover { text-decoration: underline; }
    html[data-ui="modern"] [data-run-row] .text-slate-500 { color: var(--lg-text-3) !important; }
    html[data-ui="modern"] [data-run-row] .ops-spine { position: absolute; left: 0; top: 0; bottom: 0; width: 8px; background: var(--lg-text-3); }
    html[data-ui="modern"] [data-run-row][data-state="running"] .ops-spine, html[data-ui="modern"] [data-run-row][data-state="scheduled"] .ops-spine { background: linear-gradient(var(--lg-text), rgba(245, 245, 247, .25), var(--lg-text)); background-size: 100% 200%; animation: ops-lane 1.6s linear infinite; }
    html[data-ui="modern"] [data-run-row][data-state="awaiting_approval"] .ops-spine { background: var(--lg-warn); }
    html[data-ui="modern"] [data-run-row][data-state="needs_attention"] .ops-spine { background: var(--lg-bad); }
    html[data-ui="modern"] [data-run-row][data-state="completed"] .ops-spine { background: var(--lg-ok); }
    @keyframes ops-lane { to { background-position: 0 -200%; } }

    {{-- Run detail: a pipeline of dots per PC. --}}
    html[data-ui="modern"] [data-run-devices] > .ds-card__header { display: none; }
    html[data-ui="modern"] [data-run-devices], html[data-ui="modern"] [data-run-devices] .ds-card__body { padding: 0 !important; background: transparent !important; border: 0 !important; box-shadow: none !important; }
    html[data-ui="modern"] [data-run-device] { position: relative; border-radius: var(--lg-r-lg) !important; border: 1px solid var(--lg-border) !important; background: var(--lg-fill), var(--lg-tint) !important; -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); padding: 16px 22px !important; animation: ops-rise .55s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 45ms + .1s); }
    html[data-ui="modern"] [data-run-device] > div > a { font-size: 1.1rem; font-weight: 700; letter-spacing: -.02em; color: var(--lg-text) !important; text-decoration: none; }
    html[data-ui="modern"] [data-run-device] :is(.text-slate-500, .text-slate-600) { color: var(--lg-text-3) !important; }
    html[data-ui="modern"] [data-run-device] [data-device-error] { color: var(--lg-bad) !important; }
    html[data-ui="modern"] [data-run-device] .ops-pipe { display: flex; align-items: center; gap: 0; margin: 12px 0 4px; }
    html[data-ui="modern"] [data-run-device] .ops-pipe i { position: relative; flex: 1; height: 4px; border-radius: 4px; background: var(--lg-control); }
    html[data-ui="modern"] [data-run-device] .ops-pipe i.is-done { background: var(--lg-text); }
    html[data-ui="modern"] [data-run-device] .ops-pipe i.is-now { background: linear-gradient(90deg, var(--lg-text), var(--lg-control)); }
    html[data-ui="modern"] [data-run-device] .ops-pipe i.is-now::after { content: ""; position: absolute; right: -4px; top: -5px; width: 14px; height: 14px; border-radius: 50%; background: var(--lg-text); animation: ops-pulse 1.6s ease-in-out infinite; }
    html[data-ui="modern"] [data-run-device][data-state="done"] .ops-pipe i { background: var(--lg-ok); }
    html[data-ui="modern"] [data-run-device][data-state="failed"] .ops-pipe i.is-done, html[data-ui="modern"] [data-run-device][data-state="attention"] .ops-pipe i.is-done { background: var(--lg-bad); }
    html[data-ui="modern"] [data-run-device][data-state="attention"] .ops-pipe i.is-now::after, html[data-ui="modern"] [data-run-device][data-state="failed"] .ops-pipe i.is-now::after { background: var(--lg-bad); animation: none; }
    html[data-ui="modern"] [data-run-device] .pr-btn { border-radius: 99px; padding: 6px 14px; font-weight: 600; border: 1px solid var(--lg-border); background: var(--lg-control); color: var(--lg-text); cursor: pointer; }
    html[data-ui="modern"] [data-run-device] .pr-btn-primary { background: var(--lg-control-on); color: var(--lg-on-light); border-color: transparent; }
    html[data-ui="modern"] [data-run-device] details summary { color: var(--lg-text-2); }
    html[data-ui="modern"] [data-run-device] .pr-btn:active { transform: scale(.97); }

    {{-- Device card. --}}
    html[data-ui="modern"] [data-device-missing] ul > li, html[data-ui="modern"] [data-device-history] ul > li { border-color: var(--lg-sep) !important; }
    html[data-ui="modern"] [data-device-missing] ul > li .font-medium { color: var(--lg-text); }

    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] [data-patch-page] *, html[data-ui="modern"] [data-patch-page] *::before, html[data-ui="modern"] [data-patch-page] *::after { animation: none !important; transition: none !important; }
    }
</style>
