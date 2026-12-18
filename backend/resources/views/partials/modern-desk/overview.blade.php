{{--
    Modern view, Overview: the home screen is the Command Center board (partials/command-center/board), the same panels as the
    full-screen Command Center: what needs attention, server resources, the greeting, the control graph with the orbit of PCs, the
    fleet map, the Jobs / Health / Fleet console and the activity stream. Included by admin/dashboard.blade.php, so it reads that
    view's data (DashboardController::dashboard). Shown only in the modern view (.mu-only); the classic page below it stays the
    same, and the modern skin hides only the parts this screen already shows.
--}}
<section class="mu-only mu-ccboard" data-mu-desk="overview" aria-label="Command Center">
    @include('partials.command-center.board', ['ccBoardActions' => true])
</section>

<style>
    {{-- What this screen shows already is not repeated below it; everything else of the classic page stays. --}}
    html[data-ui="modern"] .ov > .ds-page-header,
    html[data-ui="modern"] .ov [data-attention-strip],
    html[data-ui="modern"] .ov [data-overview-kpis],
    html[data-ui="modern"] .ov [data-job-activity-card],
    html[data-ui="modern"] .ov [data-security-card],
    html[data-ui="modern"] .ov [data-quick-actions] { display: none !important; }
    html[data-ui="modern"] .ov .ov-row { grid-template-columns: repeat(auto-fit, minmax(min(100%, 380px), 1fr)) !important; }

    {{-- The board, as on the Command Center: smoky glass windows that follow the Glass slider (--mu-frost). --}}
    html[data-ui="modern"] .mu-only.mu-ccboard {
        --cc-line: rgba(255, 255, 255, .12); --cc-line-strong: rgba(255, 255, 255, .34); --cc-text: #eef2f7; --cc-dim: #e3e9f1; --cc-faint: #c9d2de;
        --cc-cyan: #5eead4; --cc-cyan-soft: rgba(255, 255, 255, .10); --cc-ok: #34d399; --cc-warn: #fbbf24; --cc-bad: #fb7185; --cc-idle: #8aa0bf; --cc-r: 22px;
        --cc-mono: ui-monospace, "Cascadia Mono", "Segoe UI Mono", Consolas, "Liberation Mono", monospace;
        display: block !important; container: mu-ccboard / inline-size; margin-bottom: 22px; color: var(--cc-text); font-size: 14px; line-height: 1.45;
        animation: mu-ccboard-in .5s cubic-bezier(.2, .8, .2, 1) both;
    }
    @keyframes mu-ccboard-in { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-ccboard a { color: inherit; text-decoration: none; }
    html[data-ui="modern"] .mu-ccboard :is(h1, h2, p, ul) { margin: 0; padding: 0; }
    html[data-ui="modern"] .mu-ccboard .cc-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
    html[data-ui="modern"] .mu-ccboard :focus-visible { outline: 2px solid var(--cc-cyan); outline-offset: 2px; border-radius: 8px; }
    html[data-ui="modern"] .mu-ccboard .cc-glass {
        position: relative; border-radius: var(--cc-r);
        background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30)));
        -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)) saturate(calc(115% + var(--mu-frost, 0) * 40%));
        backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)) saturate(calc(115% + var(--mu-frost, 0) * 40%));
        border: 1px solid rgba(255, 255, 255, .12); border-top-color: rgba(255, 255, 255, .22); border-left-color: rgba(255, 255, 255, .16);
        box-shadow: 0 24px 60px rgba(0, 0, 0, .45), inset 0 1px 0 rgba(255, 255, 255, .10); text-shadow: 0 1px 2px rgba(0, 0, 0, .8);
    }
    html[data-ui="modern"] .mu-ccboard .cc-glass::before { content: ""; position: absolute; inset: 0; border-radius: inherit; pointer-events: none; background: linear-gradient(150deg, rgba(255, 255, 255, .07) 0%, rgba(255, 255, 255, 0) 30%); }
    html[data-ui="modern"] .mu-ccboard .cc-glass > * { position: relative; }
    html[data-ui="modern"] .mu-ccboard .cc-btn { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 10px; border: 1px solid var(--cc-line); background: rgba(255, 255, 255, .03); color: var(--cc-text); font: inherit; font-size: 13px; white-space: nowrap; cursor: pointer; }
    html[data-ui="modern"] .mu-ccboard .cc-btn:hover { border-color: var(--cc-line-strong); background: var(--cc-cyan-soft); }

    {{-- Layout: attention and resources on the left, the greeting across the top, the graph and fleet in the middle, the console and stream on the right. --}}
    html[data-ui="modern"] .mu-ccboard .cc-main { display: grid; grid-template-columns: 280px minmax(0, 1fr) 470px; grid-template-rows: auto 1fr auto; gap: 18px; min-width: 0; }
    html[data-ui="modern"] .mu-ccboard .cc-side { grid-row: 1 / 4; display: flex; flex-direction: column; gap: 14px; min-width: 0; }
    html[data-ui="modern"] .mu-ccboard .cc-center { display: grid; gap: 14px; grid-column: 2; grid-row: 2 / 4; min-width: 0; align-content: start; }
    html[data-ui="modern"] .mu-ccboard .cc-right { grid-column: 3; grid-row: 2 / 4; display: flex; flex-direction: column; gap: 14px; min-width: 0; }
    html[data-ui="modern"] .mu-ccboard .cc-panel { padding: 16px 18px; min-width: 0; }
    html[data-ui="modern"] .mu-ccboard .cc-h { display: flex; align-items: center; gap: 10px; margin: 0 0 12px; font-size: 16px; font-weight: 600; color: var(--cc-text); }
    html[data-ui="modern"] .mu-ccboard :is(.cc-h, .cc-stat, .cc-stream, .cc-core) svg, html[data-ui="modern"] .mu-ccboard .cc-hero-icon { color: #fff; filter: drop-shadow(0 1px 2px rgba(0, 0, 0, .55)); }
    html[data-ui="modern"] .mu-ccboard .cc-h .cc-live { margin-left: auto; }
    html[data-ui="modern"] .mu-ccboard .cc-sub { color: var(--cc-dim); font-size: 12.5px; margin: -8px 0 12px; }
    html[data-ui="modern"] .mu-ccboard .cc-live { display: inline-flex; align-items: center; gap: 7px; font-size: 12px; font-weight: 500; color: var(--cc-text); padding: 4px 11px; border-radius: 999px; border: 1px solid rgba(255, 255, 255, .16); background: rgba(0, 0, 0, .40); }
    html[data-ui="modern"] .mu-ccboard .cc-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--cc-ok); box-shadow: 0 0 10px var(--cc-ok); display: inline-block; flex: none; }
    html[data-ui="modern"] .mu-ccboard .cc-dot--warn { background: var(--cc-warn); box-shadow: 0 0 10px var(--cc-warn); }
    html[data-ui="modern"] .mu-ccboard .cc-dot--bad { background: var(--cc-bad); box-shadow: 0 0 10px var(--cc-bad); }
    html[data-ui="modern"] .mu-ccboard .cc-dot--idle { background: var(--cc-idle); box-shadow: none; }
    html[data-ui="modern"] .mu-ccboard .cc-na { color: var(--cc-faint); font-size: 12.5px; }

    {{-- Areas, server resources, needs attention --}}
    html[data-ui="modern"] .mu-ccboard .cc-nav { list-style: none; display: grid; gap: 2px; }
    html[data-ui="modern"] .mu-ccboard .cc-nav a { display: flex; align-items: center; gap: 12px; padding: 9px 10px; border-radius: 10px; color: var(--cc-text); border: 1px solid transparent; }
    html[data-ui="modern"] .mu-ccboard .cc-nav a:hover { background: var(--cc-cyan-soft); border-color: var(--cc-line); }
    html[data-ui="modern"] .mu-ccboard .cc-nav svg { color: var(--cc-dim); }
    html[data-ui="modern"] .mu-ccboard .cc-nav .cc-count { margin-left: auto; font-variant-numeric: tabular-nums; color: var(--cc-dim); font-size: 12.5px; }
    html[data-ui="modern"] .mu-ccboard .cc-meter { margin: 0 0 14px; }
    html[data-ui="modern"] .mu-ccboard .cc-meter-top { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 2px 10px; margin-bottom: 7px; }
    html[data-ui="modern"] .mu-ccboard .cc-meter-top span:last-child { color: var(--cc-dim); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-ccboard .cc-bar { height: 5px; border-radius: 99px; background: rgba(255, 255, 255, .12); overflow: hidden; }
    html[data-ui="modern"] .mu-ccboard .cc-bar i { display: block; height: 100%; border-radius: 99px; background: linear-gradient(90deg, #5eead4, #a7f3d0); box-shadow: 0 0 8px rgba(94, 234, 212, .5); }
    html[data-ui="modern"] .mu-ccboard .cc-bar--warn i { background: linear-gradient(90deg, #f59e0b, #fbbf24); box-shadow: 0 0 8px rgba(251, 191, 36, .5); }
    html[data-ui="modern"] .mu-ccboard .cc-bar--bad i { background: linear-gradient(90deg, #e11d48, #fb7185); box-shadow: 0 0 8px rgba(251, 113, 133, .5); }
    html[data-ui="modern"] .mu-ccboard .cc-attn { list-style: none; display: grid; gap: 6px; }
    html[data-ui="modern"] .mu-ccboard .cc-attn a { display: flex; gap: 10px; align-items: center; padding: 8px 10px; border-radius: 10px; border: 1px solid rgba(251, 191, 36, .25); background: linear-gradient(140deg, rgba(251, 191, 36, .14), rgba(255, 255, 255, .03)); }
    html[data-ui="modern"] .mu-ccboard .cc-attn a:hover { border-color: rgba(251, 191, 36, .55); }
    html[data-ui="modern"] .mu-ccboard .cc-attn svg { color: var(--cc-warn); flex: none; }

    {{-- Greeting --}}
    html[data-ui="modern"] .mu-ccboard .cc-hero { grid-column: 2 / 4; display: flex; flex-wrap: wrap; align-items: center; gap: 14px 22px; padding: 16px 22px; }
    html[data-ui="modern"] .mu-ccboard .cc-hero-icon { width: 52px; height: 52px; border-radius: 14px; display: grid; place-items: center; border: 1px solid rgba(255, 255, 255, .32); background: rgba(255, 255, 255, .14); flex: none; }
    html[data-ui="modern"] .mu-ccboard .cc-hero h1 { font-size: 23px; font-weight: 600; line-height: 1.25; color: var(--cc-text); letter-spacing: 0; }
    html[data-ui="modern"] .mu-ccboard .cc-hero p { margin-top: 4px; color: var(--cc-dim); }
    html[data-ui="modern"] .mu-ccboard .cc-hero-stats { margin-left: auto; display: flex; }
    html[data-ui="modern"] .mu-ccboard .cc-stat { display: flex; align-items: center; gap: 12px; padding: 4px 22px; border-left: 1px solid var(--cc-line); }
    html[data-ui="modern"] .mu-ccboard .cc-stat b { display: block; font-weight: 600; }
    html[data-ui="modern"] .mu-ccboard .cc-stat span { color: var(--cc-dim); font-size: 12.5px; }
    html[data-ui="modern"] .mu-ccboard .cc-hero-actions { display: flex; gap: 8px; padding-left: 18px; border-left: 1px solid var(--cc-line); }

    {{-- Control graph and the orbit of PCs around the core --}}
    html[data-ui="modern"] .mu-ccboard .cc-graph-wrap { position: relative; min-height: 430px; }
    html[data-ui="modern"] .mu-ccboard .cc-graph { position: relative; display: grid; grid-template-columns: 1fr 1.3fr 1fr; grid-template-rows: auto auto auto; gap: 26px 40px; align-items: center; padding: 6px 4px; }
    html[data-ui="modern"] .mu-ccboard .cc-wires { position: absolute; inset: 0; width: 100%; height: 100%; pointer-events: none; overflow: visible; }
    html[data-ui="modern"] .mu-ccboard .cc-wires path { fill: none; stroke: rgba(255, 255, 255, .35); stroke-width: 1.4; }
    html[data-ui="modern"] .mu-ccboard .cc-wires path.cc-flow { stroke: rgba(94, 234, 212, .95); stroke-dasharray: 4 14; animation: mu-cc-flow 2.4s linear infinite; }
    @keyframes mu-cc-flow { to { stroke-dashoffset: -36; } }
    html[data-ui="modern"] .mu-ccboard .cc-node { position: relative; z-index: 2; display: block; padding: 13px 15px; border-radius: 14px; background: rgba(0, 0, 0, .30); border: 1px solid rgba(255, 255, 255, .12); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .06); transition: border-color .2s, box-shadow .2s, background .2s; }
    html[data-ui="modern"] .mu-ccboard a.cc-node:hover { background: rgba(0, 0, 0, .45); border-color: rgba(94, 234, 212, .45); box-shadow: 0 0 26px rgba(56, 211, 245, .18); }
    html[data-ui="modern"] .mu-ccboard .cc-node-top { display: flex; align-items: center; gap: 12px; }
    html[data-ui="modern"] .mu-ccboard .cc-node-title { font-weight: 600; }
    html[data-ui="modern"] .mu-ccboard .cc-node-state { display: flex; align-items: center; gap: 7px; font-size: 12.5px; color: var(--cc-dim); margin-top: 2px; }
    html[data-ui="modern"] .mu-ccboard .cc-node-line { margin: 10px 0 8px; color: var(--cc-dim); font-size: 12.5px; }
    html[data-ui="modern"] .mu-ccboard .cc-node-bar { display: flex; align-items: center; gap: 12px; }
    html[data-ui="modern"] .mu-ccboard .cc-node-bar .cc-bar { flex: 1; }
    html[data-ui="modern"] .mu-ccboard .cc-node-bar b { font-size: 12.5px; font-weight: 600; font-variant-numeric: tabular-nums; min-width: 34px; text-align: right; }
    html[data-ui="modern"] .mu-ccboard .cc-core {
        grid-column: 2; grid-row: 2; justify-self: center; position: relative; z-index: 1; width: 178px; height: 178px; border-radius: 50%; display: grid; place-items: center; text-align: center; overflow: visible;
        background: radial-gradient(circle at 50% 35%, rgba(94, 234, 212, .16), rgba(0, 0, 0, .55) 60%, rgba(0, 0, 0, .70)); border: 2px solid rgba(94, 234, 212, .8);
        box-shadow: 0 0 30px rgba(56, 211, 245, .55), 0 0 80px rgba(56, 211, 245, .25), inset 0 0 30px rgba(56, 211, 245, .25);
    }
    html[data-ui="modern"] .mu-ccboard .cc-core::before { content: ""; position: absolute; inset: -12px; border-radius: 50%; border: 1px solid rgba(56, 211, 245, .25); animation: mu-cc-pulse 3.2s ease-out infinite; }
    @keyframes mu-cc-pulse { from { transform: scale(.92); opacity: 1; } to { transform: scale(1.18); opacity: 0; } }
    html[data-ui="modern"] .mu-ccboard .cc-core > div { position: relative; z-index: 1; }
    html[data-ui="modern"] .mu-ccboard .cc-core b { display: block; font-size: 18px; margin-top: 6px; }
    html[data-ui="modern"] .mu-ccboard .cc-core span { color: var(--cc-dim); font-size: 12.5px; }
    html[data-ui="modern"] .mu-ccboard .cc-core em { display: inline-flex; align-items: center; gap: 6px; font-style: normal; font-size: 12.5px; margin-top: 6px; }
    html[data-ui="modern"] .mu-ccboard .cc-n-devices { grid-column: 1; grid-row: 1; }
    html[data-ui="modern"] .mu-ccboard .cc-n-jobs { grid-column: 3; grid-row: 1; }
    html[data-ui="modern"] .mu-ccboard .cc-n-policies { grid-column: 1; grid-row: 2; }
    html[data-ui="modern"] .mu-ccboard .cc-n-security { grid-column: 3; grid-row: 2; }
    html[data-ui="modern"] .mu-ccboard .cc-n-power { grid-column: 1; grid-row: 3; }
    html[data-ui="modern"] .mu-ccboard .cc-n-health { grid-column: 3; grid-row: 3; }
    html[data-ui="modern"] .mu-ccboard .cc-orbit { position: absolute; left: 50%; top: 50%; width: 340px; height: 340px; transform: translate(-50%, -50%); z-index: 0; overflow: visible; }
    html[data-ui="modern"] .mu-ccboard .cc-orbit-ring { fill: none; stroke: rgba(255, 255, 255, .28); stroke-width: 1; }
    html[data-ui="modern"] .mu-ccboard .cc-orbit-ring--dash { stroke-dasharray: 2 6; stroke: rgba(94, 234, 212, .45); animation: mu-cc-spin 90s linear infinite reverse; transform-origin: 170px 170px; }
    html[data-ui="modern"] .mu-ccboard .cc-orbit-spin { animation: mu-cc-spin 240s linear infinite; transform-origin: 170px 170px; }
    html[data-ui="modern"] .mu-ccboard .cc-orbit:is(:hover, :focus-within) .cc-orbit-spin { animation-play-state: paused; }
    @keyframes mu-cc-spin { to { transform: rotate(360deg); } }
    html[data-ui="modern"] .mu-ccboard .cc-od { fill: #8a93a6; stroke: rgba(0, 0, 0, .35); stroke-width: .6; transition: r .15s; }
    html[data-ui="modern"] .mu-ccboard .cc-od--on { fill: #5eead4; filter: drop-shadow(0 0 3px rgba(94, 234, 212, .9)); }
    html[data-ui="modern"] .mu-ccboard .cc-od--pending { fill: #fbbf24; }
    html[data-ui="modern"] .mu-ccboard .cc-od--quarantined { fill: #fb7185; filter: drop-shadow(0 0 3px rgba(251, 113, 133, .9)); }
    html[data-ui="modern"] .mu-ccboard .cc-orbit a:is(:hover, :focus) .cc-od { r: 6; }

    {{-- Fleet map --}}
    html[data-ui="modern"] .mu-ccboard .cc-fleet { display: grid; grid-template-columns: minmax(0, 1fr) 250px; gap: 16px; }
    html[data-ui="modern"] .mu-ccboard :is(.cc-dots, .cc-kv) { border-radius: 12px; background: rgba(0, 0, 0, .30); border: 1px solid rgba(255, 255, 255, .12); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mu-ccboard .cc-dots { display: flex; flex-wrap: wrap; gap: 6px; align-content: flex-start; min-height: 120px; padding: 12px; }
    html[data-ui="modern"] .mu-ccboard .cc-dots a { width: 14px; height: 14px; border-radius: 4px; background: var(--cc-idle); opacity: .75; transition: transform .15s; }
    html[data-ui="modern"] .mu-ccboard .cc-dots a.on { background: #5eead4; opacity: 1; box-shadow: 0 0 8px rgba(94, 234, 212, .7); }
    html[data-ui="modern"] .mu-ccboard .cc-dots a.pending { background: var(--cc-warn); opacity: .85; }
    html[data-ui="modern"] .mu-ccboard .cc-dots a.quarantined { background: var(--cc-bad); opacity: 1; }
    html[data-ui="modern"] .mu-ccboard .cc-dots a:hover { transform: scale(1.35); }
    html[data-ui="modern"] .mu-ccboard .cc-kv { list-style: none; padding: 12px 14px; display: grid; gap: 9px; }
    html[data-ui="modern"] .mu-ccboard .cc-kv li { display: flex; align-items: center; gap: 10px; font-size: 13px; }
    html[data-ui="modern"] .mu-ccboard .cc-kv li b { margin-left: auto; font-weight: 600; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-ccboard .cc-legend { display: flex; flex-wrap: wrap; gap: 14px; margin-top: 10px; color: var(--cc-dim); font-size: 12px; }
    html[data-ui="modern"] .mu-ccboard .cc-legend span { display: inline-flex; align-items: center; gap: 6px; }
    html[data-ui="modern"] .mu-ccboard .cc-sw { width: 10px; height: 10px; border-radius: 3px; display: inline-block; }
    html[data-ui="modern"] .mu-ccboard .cc-empty { color: var(--cc-dim); padding: 10px 2px; }

    {{-- Console and activity stream --}}
    html[data-ui="modern"] .mu-ccboard .cc-tabs { display: flex; gap: 4px; margin: -4px 0 12px; border-bottom: 1px solid var(--cc-line); }
    html[data-ui="modern"] .mu-ccboard .cc-tabs button { font: inherit; color: rgba(255, 255, 255, .85); background: none; border: 1px solid transparent; border-bottom: none; border-radius: 10px 10px 0 0; padding: 8px 14px; cursor: pointer; display: inline-flex; gap: 8px; align-items: center; }
    html[data-ui="modern"] .mu-ccboard .cc-tabs button[aria-selected="true"] { color: var(--cc-text); border-color: rgba(255, 255, 255, .32); background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mu-ccboard .cc-term { font-family: var(--cc-mono); font-size: 12.3px; line-height: 1.55; background: rgba(0, 0, 0, .62); border: 1px solid rgba(255, 255, 255, .10); border-radius: 12px; padding: 12px 14px; min-height: 250px; overflow-x: auto; white-space: pre; color: #e8e8ec; text-shadow: none; -webkit-backdrop-filter: blur(4px); backdrop-filter: blur(4px); }
    html[data-ui="modern"] .mu-ccboard .cc-term[hidden] { display: none; }
    html[data-ui="modern"] .mu-ccboard .cc-term .p { color: #fca5a5; }
    html[data-ui="modern"] .mu-ccboard .cc-term .ok { color: #34d399; }
    html[data-ui="modern"] .mu-ccboard .cc-term .bad { color: #fb7185; }
    html[data-ui="modern"] .mu-ccboard .cc-term .warn { color: #fbbf24; }
    html[data-ui="modern"] .mu-ccboard .cc-term .dim { color: #aeb9c8; }
    html[data-ui="modern"] .mu-ccboard .cc-caret { display: inline-block; width: 8px; height: 15px; background: #e8e8ec; vertical-align: -3px; animation: mu-cc-blink 1.1s steps(1) infinite; }
    @keyframes mu-cc-blink { 50% { opacity: 0; } }
    html[data-ui="modern"] .mu-ccboard .cc-stream { list-style: none; }
    html[data-ui="modern"] .mu-ccboard .cc-stream li { display: grid; grid-template-columns: 52px 22px 1fr; gap: 8px; align-items: start; padding: 9px 2px; border-bottom: 1px solid rgba(255, 255, 255, .07); }
    html[data-ui="modern"] .mu-ccboard .cc-stream li:last-child { border-bottom: none; }
    html[data-ui="modern"] .mu-ccboard .cc-stream time { color: var(--cc-dim); font-variant-numeric: tabular-nums; font-size: 12.5px; padding-top: 1px; }
    html[data-ui="modern"] .mu-ccboard .cc-stream b { font-weight: 600; }
    html[data-ui="modern"] .mu-ccboard .cc-stream .cc-who { color: var(--cc-dim); }
    html[data-ui="modern"] .mu-ccboard .cc-more { display: inline-flex; align-items: center; gap: 6px; margin-top: 8px; color: #fff; font-size: 13px; text-decoration: underline; text-underline-offset: 3px; text-decoration-color: rgba(255, 255, 255, .45); }

    {{-- Narrower windows: the same steps as the Command Center, measured on the window instead of the screen. --}}
    @container mu-ccboard (max-width: 1420px) {
        html[data-ui="modern"] .mu-ccboard .cc-main { grid-template-columns: 250px minmax(0, 1fr) 400px; }
        html[data-ui="modern"] .mu-ccboard .cc-hero-stats .cc-stat:nth-child(3) { display: none; }
    }
    @container mu-ccboard (max-width: 1180px) {
        html[data-ui="modern"] .mu-ccboard .cc-main { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-ccboard :is(.cc-side, .cc-right, .cc-hero, .cc-center) { grid-column: 1; grid-row: auto; }
        html[data-ui="modern"] .mu-ccboard .cc-side { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); }
        html[data-ui="modern"] .mu-ccboard .cc-hero-stats { margin-left: 0; flex-wrap: wrap; }
    }
    @container mu-ccboard (max-width: 720px) {
        html[data-ui="modern"] .mu-ccboard .cc-graph { grid-template-columns: 1fr; }
        html[data-ui="modern"] .mu-ccboard .cc-graph > * { grid-column: 1 !important; grid-row: auto !important; }
        html[data-ui="modern"] .mu-ccboard :is(.cc-wires, .cc-orbit) { display: none; }
        html[data-ui="modern"] .mu-ccboard .cc-fleet { grid-template-columns: 1fr; }
        html[data-ui="modern"] .mu-ccboard .cc-hero-actions { padding-left: 0; border-left: 0; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-ccboard, html[data-ui="modern"] .mu-ccboard *, html[data-ui="modern"] .mu-ccboard *::before { animation: none !important; transition: none !important; }
    }
</style>

<script>
    (function () {
        // The board of the Command Center on the Overview: wires of the control graph, the console tabs, and a live refresh.
        var board = document.querySelector('.mu-ccboard');
        if (!board || document.documentElement.dataset.ui !== 'modern') return;

        var drawWires = function () {
            var svg = board.querySelector('[data-cc-wires]');
            var core = board.querySelector('[data-cc-core]');
            if (!svg || !core || !svg.getClientRects().length) return;
            var box = svg.getBoundingClientRect();
            var c = core.getBoundingClientRect();
            var k = svg.clientWidth > 0 && box.width > 0 ? svg.clientWidth / box.width : 1;
            var cx = (c.left + c.width / 2 - box.left) * k, cy = (c.top + c.height / 2 - box.top) * k;
            var out = '';
            board.querySelectorAll('[data-cc-node]').forEach(function (n, i) {
                var r = n.getBoundingClientRect();
                var left = r.left + r.width / 2 < c.left + c.width / 2;
                var x = ((left ? r.right : r.left) - box.left) * k, y = (r.top + r.height / 2 - box.top) * k;
                var mx = (x + cx) / 2;
                var d = 'M' + cx.toFixed(1) + ' ' + cy.toFixed(1) + ' C' + mx.toFixed(1) + ' ' + cy.toFixed(1) + ' ' + mx.toFixed(1) + ' ' + y.toFixed(1) + ' ' + x.toFixed(1) + ' ' + y.toFixed(1);
                out += '<path d="' + d + '"/><path class="cc-flow" d="' + d + '" style="animation-delay:' + (i * .35).toFixed(2) + 's"/>';
            });
            svg.innerHTML = out;
        };

        var wireTabs = function () {
            var tabs = Array.prototype.slice.call(board.querySelectorAll('[data-cc-tab]'));
            var select = function (tab) {
                tabs.forEach(function (t) {
                    var on = t === tab;
                    t.setAttribute('aria-selected', on ? 'true' : 'false');
                    t.tabIndex = on ? 0 : -1;
                    var panel = document.getElementById(t.getAttribute('aria-controls'));
                    if (panel) panel.hidden = !on;
                });
            };
            tabs.forEach(function (t, i) {
                t.addEventListener('click', function () { select(t); });
                t.addEventListener('keydown', function (e) {
                    if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
                    e.preventDefault();
                    var next = tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
                    select(next); next.focus();
                });
            });
        };

        wireTabs();
        requestAnimationFrame(drawWires);
        window.addEventListener('load', drawWires);
        if (window.ResizeObserver) new ResizeObserver(function () { drawWires(); }).observe(board);
        else window.addEventListener('resize', drawWires);

        // Live: read the page again every 60 seconds and swap the board (only while the tab is visible).
        setInterval(function () {
            if (document.hidden || !board.isConnected) return;
            fetch(location.href, { headers: { Accept: 'text/html' }, credentials: 'same-origin' }).then(function (res) {
                if (!res.ok || res.redirected) return null;
                return res.text();
            }).then(function (html) {
                if (!html) return;
                var fresh = new DOMParser().parseFromString(html, 'text/html').querySelector('.mu-ccboard [data-cc-refresh]');
                var current = board.querySelector('[data-cc-refresh]');
                if (!fresh || !current) return;
                var selected = board.querySelector('[data-cc-tab][aria-selected="true"]');
                var selectedId = selected ? selected.id : null;
                current.replaceWith(document.importNode(fresh, true));
                wireTabs();
                if (selectedId) { var t = document.getElementById(selectedId); if (t) t.click(); }
                drawWires();
            }).catch(function () { /* offline: keep the last numbers */ });
        }, 60000);
    })();
</script>
