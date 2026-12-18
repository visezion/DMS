{{--
    Modern view, shared kit of the Group Policy and Application control apps ("gl-"): liquid-glass building blocks that sit on the
    tokens of modern-ui (--lg-*): app title row, segmented navigation, capsule buttons and fields, inset grouped lists, status pills,
    rings and bars, the staggered rise. Each page partial adds only its own layout. Included once per page with @include (the @once keeps
    a single copy). Black-and-white; color only on the status marks (green, amber, red).
--}}
@once
<style>
    html[data-ui="modern"] [data-gl-classic] { display: none !important; }

    html[data-ui="modern"] .mu-only.gl-app { position: relative; display: grid !important; gap: 16px; grid-template-columns: minmax(0, 1fr); margin-bottom: 18px; color: var(--lg-text); font-family: var(--lg-font); isolation: isolate; min-width: 0; }
    html[data-ui="modern"] .gl-app :is(h1, h2, h3, h4, p, ul, ol, dl, dd, figure) { margin: 0; }
    html[data-ui="modern"] .gl-app :is(ul, ol) { list-style: none; padding: 0; }
    html[data-ui="modern"] .gl-app :is(h1, h2, h3, h4) { color: #fff !important; font-family: var(--lg-font) !important; text-transform: none; }
    html[data-ui="modern"] .gl-app a:is(:link, :visited) { text-decoration: none; color: inherit; }
    html[data-ui="modern"] .gl-app :is(a, button, summary, input, select, textarea):focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] .gl-app [hidden] { display: none !important; }
    html[data-ui="modern"] .gl-app code, html[data-ui="modern"] .gl-app .gl-mono { font-family: ui-monospace, "SF Mono", Consolas, monospace; font-size: .92em; }
    html[data-ui="modern"] .gl-app .gl-wrap { overflow-wrap: anywhere; }

    html[data-ui="modern"] .gl-rise { animation: gl-rise .65s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 70ms); }
    @keyframes gl-rise { from { opacity: 0; transform: translateY(18px) scale(.985); } }
    @keyframes gl-pulse { 0%, 100% { box-shadow: 0 0 0 0 currentColor; } 50% { box-shadow: 0 0 0 5px transparent; } }
    @keyframes gl-draw { from { transform: scaleX(0); } }
    @keyframes gl-sweep { from { background-position: 200% 0; } to { background-position: -100% 0; } }

    {{-- App title row: big title, caption, segmented navigation --}}
    html[data-ui="modern"] .gl-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 12px 24px; padding: 4px 6px 0; }
    html[data-ui="modern"] .gl-head h1 { font-size: clamp(1.7rem, 3.2vw, 2.6rem); font-weight: 700; letter-spacing: -.04em; line-height: 1.08; overflow-wrap: anywhere; text-wrap: balance; }
    html[data-ui="modern"] .gl-cap { font-size: 11.5px; letter-spacing: .16em; text-transform: uppercase; color: var(--lg-text-3); display: inline-flex; align-items: center; gap: 7px; }
    html[data-ui="modern"] .gl-app .gl-sub { color: var(--lg-text-2); font-size: 14px; margin-top: 9px; max-width: 62ch; }
    html[data-ui="modern"] .gl-seg { display: inline-flex; flex-wrap: wrap; gap: 2px; padding: 3px; border-radius: 99px; background: var(--lg-control); border: 1px solid var(--lg-border); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); max-width: 100%; }
    html[data-ui="modern"] .gl-seg :is(a, button) { display: inline-flex; align-items: center; gap: 6px; padding: 7px 15px; border-radius: 99px; border: 0; background: transparent; color: var(--lg-text-2); font: 600 13px var(--lg-font); cursor: pointer; white-space: nowrap; transition: background .3s var(--lg-spring), color .2s, transform .25s var(--lg-spring); }
    html[data-ui="modern"] .gl-seg :is(a, button):hover { color: #fff; }
    html[data-ui="modern"] .gl-seg :is(a, button):active { transform: scale(.96); }
    html[data-ui="modern"] .gl-seg :is([aria-current="page"], [aria-pressed="true"]) { background: var(--lg-control-on); color: var(--lg-on-light); box-shadow: 0 2px 10px rgba(0, 0, 0, .25); }
    html[data-ui="modern"] .gl-seg .gl-n { font-size: 11px; opacity: .7; font-variant-numeric: tabular-nums; }

    {{-- Messages (status, errors) keep their classic alerts; the modern notices use the same words --}}
    html[data-ui="modern"] .gl-notice { display: flex; gap: 10px; align-items: flex-start; padding: 12px 16px; border-radius: var(--lg-r-md); font-size: 13.5px; color: var(--lg-text); }
    html[data-ui="modern"] .gl-notice[data-tone="warn"] { box-shadow: var(--lg-edge), var(--lg-shadow), inset 3px 0 0 var(--lg-warn); }
    html[data-ui="modern"] .gl-notice[data-tone="bad"] { box-shadow: var(--lg-edge), var(--lg-shadow), inset 3px 0 0 var(--lg-bad); }
    html[data-ui="modern"] .gl-notice[data-tone="ok"] { box-shadow: var(--lg-edge), var(--lg-shadow), inset 3px 0 0 var(--lg-ok); }

    {{-- Surfaces --}}
    html[data-ui="modern"] .gl-card { padding: 20px 22px; border-radius: var(--lg-r-lg); min-width: 0; }
    html[data-ui="modern"] .gl-card > h2, html[data-ui="modern"] .gl-card__title { font-size: 1.15rem; font-weight: 650; letter-spacing: -.02em; }
    html[data-ui="modern"] .gl-card__sub { font-size: 13px; color: var(--lg-text-2); margin-top: 3px; }
    html[data-ui="modern"] .gl-card__head { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 6px 14px; margin-bottom: 12px; }

    {{-- Inset grouped list --}}
    html[data-ui="modern"] .gl-list { border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .1); overflow: hidden; }
    html[data-ui="modern"] .gl-row { position: relative; display: flex; flex-wrap: wrap; align-items: center; gap: 8px 14px; padding: 13px 16px; min-width: 0; transition: background .2s; }
    html[data-ui="modern"] .gl-row + .gl-row::before { content: ""; position: absolute; left: 16px; right: 0; top: 0; height: 1px; background: var(--lg-sep); }
    html[data-ui="modern"] a.gl-row:hover, html[data-ui="modern"] .gl-row:is(:hover, :focus-within):not(.gl-row--flat) { background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .gl-row__main { flex: 1 1 220px; min-width: 0; display: grid; gap: 2px; }
    html[data-ui="modern"] .gl-row__main strong { font-weight: 600; font-size: 14.5px; color: #fff; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-row__main small { font-size: 12.5px; color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-empty { padding: 28px 18px; text-align: center; color: var(--lg-text-2); display: grid; gap: 6px; justify-items: center; }
    html[data-ui="modern"] .gl-empty strong { color: #fff; font-size: 1.02rem; }

    {{-- Status pill: a dot and words --}}
    html[data-ui="modern"] .gl-pill { display: inline-flex; align-items: center; gap: 6px; padding: 3px 11px 3px 9px; border-radius: 99px; font-size: 12px; font-weight: 600; color: var(--lg-text); background: var(--lg-control); border: 1px solid rgba(255, 255, 255, .12); white-space: nowrap; }
    html[data-ui="modern"] .gl-pill::before { content: ""; width: 7px; height: 7px; border-radius: 50%; background: rgba(255, 255, 255, .45); flex: none; }
    html[data-ui="modern"] .gl-pill[data-tone="ok"]::before { background: var(--lg-ok); color: var(--lg-ok); }
    html[data-ui="modern"] .gl-pill[data-tone="warn"]::before { background: var(--lg-warn); color: var(--lg-warn); }
    html[data-ui="modern"] .gl-pill[data-tone="bad"]::before { background: var(--lg-bad); color: var(--lg-bad); }
    html[data-ui="modern"] .gl-pill[data-live]::before { animation: gl-pulse 2s ease-in-out infinite; }
    html[data-ui="modern"] .gl-pill--plain::before { display: none; }

    {{-- Capsule buttons and fields --}}
    html[data-ui="modern"] .gl-btn { display: inline-flex; align-items: center; justify-content: center; gap: 7px; padding: 9px 18px; border-radius: 99px; border: 1px solid var(--lg-border); background: var(--lg-control); color: var(--lg-text); font: 600 13.5px var(--lg-font); cursor: pointer; white-space: nowrap; box-shadow: inset 0 1px 0 rgba(255, 255, 255, .25); transition: transform .3s var(--lg-spring), background .2s; text-decoration: none; }
    html[data-ui="modern"] .gl-btn:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .gl-btn:active { transform: scale(.97); }
    html[data-ui="modern"] .gl-btn[data-primary], html[data-ui="modern"] .gl-app a.gl-btn[data-primary]:is(:link, :visited) { background: var(--lg-control-on); color: var(--lg-on-light) !important; border-color: transparent; }
    html[data-ui="modern"] .gl-btn[data-primary] * { color: inherit; }
    html[data-ui="modern"] .gl-btn[data-primary]:hover { background: #fff; }
    html[data-ui="modern"] .gl-btn[data-danger] { color: var(--lg-bad) !important; }
    html[data-ui="modern"] .gl-btn[data-danger][data-primary] { background: var(--lg-bad); color: #1a0508 !important; }
    html[data-ui="modern"] .gl-btn[data-sm] { padding: 6px 13px; font-size: 12.5px; }
    html[data-ui="modern"] .gl-btn:disabled, html[data-ui="modern"] .gl-btn[disabled] { opacity: .45; cursor: not-allowed; }
    html[data-ui="modern"] .gl-field { display: grid; gap: 5px; font-size: 12.5px; color: var(--lg-text-2); min-width: 0; }
    html[data-ui="modern"] .gl-field :is(input:not([type="checkbox"]):not([type="radio"]):not([type="file"]), select, textarea) { width: 100%; min-width: 0; padding: 10px 14px; border-radius: 14px; font: 500 14px var(--lg-font); }
    html[data-ui="modern"] .gl-field input[type="file"] { width: 100%; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-search { position: relative; display: block; min-width: 0; }
    html[data-ui="modern"] .gl-search input { width: 100%; padding: 9px 16px; border-radius: 99px; font: 500 13.5px var(--lg-font); }

    {{-- Bars and rings --}}
    html[data-ui="modern"] .gl-bar { position: relative; height: 6px; border-radius: 99px; background: rgba(255, 255, 255, .14); overflow: hidden; min-width: 60px; }
    html[data-ui="modern"] .gl-bar > i { position: absolute; inset: 0 auto 0 0; width: var(--p, 0%); border-radius: inherit; background: #f4f4f5; transform-origin: left; animation: gl-draw 1s var(--lg-spring) backwards .3s; }
    html[data-ui="modern"] .gl-bar[data-tone="ok"] > i { background: var(--lg-ok); }
    html[data-ui="modern"] .gl-bar[data-tone="warn"] > i { background: var(--lg-warn); }
    html[data-ui="modern"] .gl-ring { --d: 64px; position: relative; display: grid; place-items: center; width: var(--d); height: var(--d); flex: none; border-radius: 50%; background: conic-gradient(#f4f4f5 calc(var(--p, 0) * 1%), rgba(255, 255, 255, .14) 0); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .gl-ring::before { content: ""; position: absolute; inset: 6px; border-radius: 50%; background: rgba(12, 12, 16, .86); }
    html[data-ui="modern"] .gl-ring > b { position: relative; font-size: calc(var(--d) * .25); font-weight: 650; color: #fff; letter-spacing: -.02em; }
    html[data-ui="modern"] .gl-ring[data-tone="ok"] { background: conic-gradient(var(--lg-ok) calc(var(--p, 0) * 1%), rgba(255, 255, 255, .14) 0); }

    {{-- Disclosure (details) used for secondary actions --}}
    html[data-ui="modern"] .gl-more > summary { list-style: none; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }
    html[data-ui="modern"] .gl-more > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] .gl-more[open] > summary { margin-bottom: 10px; }

    @media (max-width: 760px) {
        html[data-ui="modern"] .gl-card { padding: 16px; }
        html[data-ui="modern"] .gl-row { padding: 12px; }
        html[data-ui="modern"] .gl-head { align-items: flex-start; }
        html[data-ui="modern"] .gl-seg { width: 100%; overflow-x: auto; flex-wrap: nowrap; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] :is(.gl-rise, .gl-bar > i) { animation: none !important; }
        html[data-ui="modern"] .gl-pill[data-live]::before { animation: none !important; }
        html[data-ui="modern"] .gl-app * { transition: none !important; animation: none !important; }
    }
</style>
@endonce
