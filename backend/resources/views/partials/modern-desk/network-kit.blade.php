{{--
    Modern view, Network: "Topology map". Shared by every Network page (included once by components/network/page.blade.php): the node strip that
    replaces the section menu and all CSS of the page-specific layouts (hub and tiers, address space band, radar, rack faceplates, port LEDs,
    Spotlight search). Black-and-white liquid glass; only the small status marks (green, amber, red) carry meaning. Shown only in the modern
    view (.mu-only); the classic header and tabs stay in the page and are hidden by data-net-classic.
--}}
@php
    $ntNodes = [
        ['label' => 'Overview', 'route' => 'admin.network.index', 'on' => ['admin.network.index'], 'icon' => 'network'],
        ['label' => 'Subnets', 'route' => 'admin.network.subnets', 'on' => ['admin.network.subnets*'], 'icon' => 'globe'],
        ['label' => 'Unknown devices', 'route' => 'admin.network.unknown', 'on' => ['admin.network.unknown'], 'icon' => 'triangle-alert'],
        ['label' => 'Switches and ports', 'route' => 'admin.network.switches', 'on' => ['admin.network.switches*'], 'icon' => 'server'],
        ['label' => 'Find an address', 'route' => 'admin.network.search', 'on' => ['admin.network.search'], 'icon' => 'search'],
        ['label' => 'Settings', 'route' => 'admin.network.settings', 'on' => ['admin.network.settings'], 'icon' => 'settings'],
    ];
@endphp
<nav class="mu-only nt-nav" aria-label="Network sections" data-mu-net>
    <ol>
        @foreach ($ntNodes as $ntN)
            @php $ntOn = request()->routeIs(...$ntN['on']); @endphp
            <li style="--i: {{ $loop->index }}"><a href="{{ route($ntN['route']) }}" class="nt-node @if ($ntOn) is-on @endif" @if ($ntOn) aria-current="page" @endif><span class="nt-node__dot"><x-icon :name="$ntN['icon']" :size="18" /></span><span class="nt-node__label">{{ $ntN['label'] }}</span></a></li>
        @endforeach
    </ol>
</nav>

<style>
    html[data-ui="modern"] [data-net-classic] { display: none !important; }
    {{-- The Rooms section menu (a row of tall tiles) is replaced by the node strip on the Network pages. --}}
    html[data-ui="modern"] body.admin-layout-shell:has([data-mu-net]) .mu-appnav { display: none !important; }
    html[data-ui="modern"] [data-network-page] { gap: 18px; }

    html[data-ui="modern"] .nt-nav { position: relative; margin: 0 0 4px; overflow-x: auto; scrollbar-width: none; }
    html[data-ui="modern"] .nt-nav::-webkit-scrollbar { display: none; }
    html[data-ui="modern"] .nt-nav ol { position: relative; display: flex; justify-content: space-between; gap: 6px; margin: 0; padding: 4px 6px 2px; list-style: none; min-width: max-content; }
    html[data-ui="modern"] .nt-nav ol::before { content: ""; position: absolute; left: 7%; right: 7%; top: 25px; height: 2px; border-radius: 2px; background: linear-gradient(90deg, rgba(255, 255, 255, .06), rgba(255, 255, 255, .34), rgba(255, 255, 255, .06)); transform-origin: left; animation: nt-draw .9s var(--lg-spring) backwards; }
    html[data-ui="modern"] .nt-nav li { position: relative; flex: 1 1 0; display: flex; justify-content: center; animation: nt-rise .5s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 55ms); }
    html[data-ui="modern"] .nt-node { display: flex; flex-direction: column; align-items: center; gap: 7px; min-width: 88px; padding: 0 6px; color: var(--lg-text-2); text-decoration: none; font: 600 12.5px/1.2 var(--lg-font); letter-spacing: -.005em; text-align: center; transition: transform .3s var(--lg-spring), color .2s ease; }
    html[data-ui="modern"] .nt-node__dot { display: grid; place-items: center; width: 42px; height: 42px; border-radius: 50%; position: relative; z-index: 1; background: var(--lg-fill), var(--lg-tint); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), 0 8px 20px rgba(0, 0, 0, .28); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); transition: transform .3s var(--lg-spring), background .2s ease, color .2s ease; }
    html[data-ui="modern"] .nt-node:hover { color: var(--lg-text); }
    html[data-ui="modern"] .nt-node:hover .nt-node__dot { transform: translateY(-2px) scale(1.06); }
    html[data-ui="modern"] .nt-node:active .nt-node__dot { transform: scale(.94); }
    html[data-ui="modern"] .nt-node.is-on { color: var(--lg-text); }
    html[data-ui="modern"] .nt-node.is-on .nt-node__dot { background: #f5f5f7; color: var(--lg-on-light); border-color: #fff; box-shadow: 0 0 0 5px rgba(255, 255, 255, .14), 0 10px 26px rgba(0, 0, 0, .35); }
    html[data-ui="modern"] .nt-node:focus-visible { outline: none; }
    html[data-ui="modern"] .nt-node:focus-visible .nt-node__dot { outline: 2px solid #fff; outline-offset: 3px; }

    {{-- Page head (every page has its own title block). --}}
    html[data-ui="modern"] .mu-only.nt-root { display: grid !important; gap: 18px; color: var(--lg-text); font-family: var(--lg-font); }
    html[data-ui="modern"] .nt-root :is(h1, h2, h3, p, ul, ol, dl, dd) { margin: 0; }
    html[data-ui="modern"] .nt-root [hidden] { display: none !important; }
    html[data-ui="modern"] .nt-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 14px; animation: nt-rise .55s var(--lg-spring) backwards; }
    html[data-ui="modern"] .nt-head h2 { font-size: clamp(1.9rem, 1.3rem + 1.8vw, 2.6rem); font-weight: 700; letter-spacing: -.04em; line-height: 1.04; }
    html[data-ui="modern"] .nt-head p { margin-top: 6px; color: var(--lg-text-2); font-size: 15px; max-width: 62ch; }
    html[data-ui="modern"] .nt-eyebrow { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 6px; font-size: 12px; font-weight: 600; color: var(--lg-text-3); }
    html[data-ui="modern"] .nt-glass { position: relative; isolation: isolate; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); border-radius: var(--lg-r-lg); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"] .nt-glass::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .nt-capsule { display: inline-flex; align-items: center; gap: 7px; min-height: 36px; padding: 0 15px; border-radius: 999px; border: 1px solid var(--lg-border); background: var(--lg-control); color: var(--lg-text); font: 600 13px/1 var(--lg-font); text-decoration: none; cursor: pointer; transition: transform .25s var(--lg-spring), background .2s ease; }
    html[data-ui="modern"] .nt-capsule:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .nt-capsule:active { transform: scale(.97); }
    html[data-ui="modern"] .nt-capsule[data-primary] { background: #f5f5f7; color: var(--lg-on-light); border-color: #fff; }
    html[data-ui="modern"] .nt-capsule[data-primary]:hover { background: #fff; }
    html[data-ui="modern"] .nt-capsule:focus-visible, html[data-ui="modern"] .nt-search input:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] .nt-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; background: var(--lg-control); font-size: 12px; font-weight: 600; color: var(--lg-text-2); white-space: nowrap; }
    html[data-ui="modern"] .nt-chip i { width: 7px; height: 7px; border-radius: 50%; background: var(--lg-text-3); }
    html[data-ui="modern"] .nt-chip[data-tone="ok"] i { background: var(--lg-ok); }
    html[data-ui="modern"] .nt-chip[data-tone="warn"] i { background: var(--lg-warn); }
    html[data-ui="modern"] .nt-chip[data-tone="bad"] i { background: var(--lg-bad); }
    html[data-ui="modern"] .nt-mono { font-family: ui-monospace, "SF Mono", "Cascadia Mono", Consolas, monospace; letter-spacing: 0; }

    {{-- Overview: hub -> switches -> subnets --}}
    html[data-ui="modern"] .nt-hub { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 18px 28px; padding: 22px 26px; max-width: 920px; margin: 0 auto; width: 100%; animation: nt-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .nt-hub__facts { display: flex; flex-wrap: wrap; gap: 8px 30px; }
    html[data-ui="modern"] .nt-fact { display: grid; gap: 2px; text-decoration: none; color: inherit; }
    html[data-ui="modern"] .nt-fact strong { font-size: 34px; font-weight: 700; letter-spacing: -.04em; line-height: 1; }
    html[data-ui="modern"] .nt-fact span { font-size: 12.5px; font-weight: 600; color: var(--lg-text-2); }
    html[data-ui="modern"] .nt-fact[data-tone="warn"] strong::after { content: ""; display: inline-block; width: 9px; height: 9px; margin-left: 8px; border-radius: 50%; background: var(--lg-warn); vertical-align: middle; animation: nt-pulse 1.8s ease-in-out infinite; }
    html[data-ui="modern"] .nt-hub__find { display: flex; gap: 8px; flex: 1 1 260px; max-width: 360px; }
    html[data-ui="modern"] .nt-hub__find input { flex: 1; min-width: 0; height: 40px; padding: 0 16px; border-radius: 999px; border: 1px solid var(--lg-border); background: rgba(0, 0, 0, .22); color: var(--lg-text); font: 500 14px var(--lg-font); }
    html[data-ui="modern"] .nt-hub__find input::placeholder { color: var(--lg-text-3); }
    html[data-ui="modern"] .nt-tier { position: relative; display: flex; flex-wrap: wrap; justify-content: center; gap: 16px; margin: 0; padding: 0; list-style: none; }
    html[data-ui="modern"] .nt-tier__cap { text-align: center; margin: 0 0 2px; font-size: 12px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .nt-tierwrap { display: grid; gap: 10px; position: relative; }
    html[data-ui="modern"] .nt-tierwrap::before { content: ""; position: absolute; left: 50%; top: -18px; width: 2px; height: 18px; margin-left: -1px; background: rgba(255, 255, 255, .3); transform-origin: top; animation: nt-grow .5s var(--lg-spring) .25s backwards; }
    html[data-ui="modern"] .nt-tier > li { position: relative; padding-top: 18px; flex: 0 1 218px; min-width: 0; animation: nt-rise .55s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 60ms + .15s); }
    html[data-ui="modern"] .nt-tier > li::before { content: ""; position: absolute; top: 0; left: -8px; right: -8px; height: 2px; background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .nt-tier > li::after { content: ""; position: absolute; top: 0; left: 50%; width: 2px; height: 18px; margin-left: -1px; background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .nt-tier > li:first-child::before { left: 50%; }
    html[data-ui="modern"] .nt-tier > li:last-child::before { right: 50%; }
    html[data-ui="modern"] .nt-tier > li:only-child::before { display: none; }
    html[data-ui="modern"] .nt-node-card { display: grid; gap: 10px; padding: 14px 16px; height: 100%; color: inherit; text-decoration: none; transition: transform .35s var(--lg-spring), background .2s ease; }
    html[data-ui="modern"] a.nt-node-card:hover { transform: translateY(-3px); }
    html[data-ui="modern"] a.nt-node-card:active { transform: scale(.97); }
    html[data-ui="modern"] a.nt-node-card:focus-visible { outline: 2px solid #fff; outline-offset: 3px; }
    html[data-ui="modern"] .nt-node-card__top { display: flex; align-items: center; gap: 12px; min-width: 0; }
    html[data-ui="modern"] .nt-node-card__top > div { min-width: 0; }
    html[data-ui="modern"] .nt-node-card strong { display: block; font-size: 15px; font-weight: 650; letter-spacing: -.015em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .nt-node-card small { display: block; margin-top: 1px; font-size: 12.5px; color: var(--lg-text-2); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .nt-ring { --p: 0; flex: none; position: relative; width: 46px; height: 46px; border-radius: 50%; background: conic-gradient(#f5f5f7 calc(var(--p) * 1%), rgba(255, 255, 255, .16) 0); -webkit-mask: radial-gradient(circle, transparent 57%, #000 60%); mask: radial-gradient(circle, transparent 57%, #000 60%); animation: nt-sweep .9s var(--lg-spring) backwards; }
    html[data-ui="modern"] .nt-ring[data-tone="warn"] { background: conic-gradient(var(--lg-warn) calc(var(--p) * 1%), rgba(255, 255, 255, .16) 0); }
    html[data-ui="modern"] .nt-ring[data-tone="bad"] { background: conic-gradient(var(--lg-bad) calc(var(--p) * 1%), rgba(255, 255, 255, .16) 0); }
    html[data-ui="modern"] .nt-ringwrap { flex: none; position: relative; display: grid; place-items: center; }
    html[data-ui="modern"] .nt-ringwrap b { position: absolute; font-size: 11px; font-weight: 700; letter-spacing: -.02em; }
    html[data-ui="modern"] .nt-led { display: inline-block; flex: none; width: 10px; height: 10px; border-radius: 50%; background: rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .nt-led[data-s="ok"] { background: var(--lg-ok); box-shadow: 0 0 0 3px rgba(52, 211, 153, .18); }
    html[data-ui="modern"] .nt-led[data-s="warn"] { background: var(--lg-warn); box-shadow: 0 0 0 3px rgba(251, 191, 36, .18); }
    html[data-ui="modern"] .nt-led[data-s="bad"] { background: var(--lg-bad); box-shadow: 0 0 0 3px rgba(251, 113, 133, .18); }
    html[data-ui="modern"] .nt-notice { display: flex; align-items: flex-start; gap: 10px; padding: 14px 18px; border-radius: var(--lg-r-md); font-size: 14px; }
    html[data-ui="modern"] .nt-notice[data-tone="bad"] { background: rgba(251, 113, 133, .12); border: 1px solid rgba(251, 113, 133, .4); }
    html[data-ui="modern"] .nt-notice[data-tone="info"] { background: var(--lg-control); border: 1px solid var(--lg-border); color: var(--lg-text-2); }
    html[data-ui="modern"] .nt-notice ul { padding-left: 0; list-style: none; margin-top: 4px; color: var(--lg-text-2); font-size: 13px; }
    html[data-ui="modern"] .nt-notice a { color: var(--lg-text); text-decoration: underline; }
    html[data-ui="modern"] .nt-empty { display: grid; justify-items: center; gap: 10px; padding: 34px 20px; text-align: center; }
    html[data-ui="modern"] .nt-empty h3 { font-size: 20px; font-weight: 650; letter-spacing: -.02em; }
    html[data-ui="modern"] .nt-empty p { color: var(--lg-text-2); font-size: 14px; max-width: 46ch; }
    html[data-ui="modern"] .nt-empty > div { display: flex; flex-wrap: wrap; gap: 8px; justify-content: center; margin-top: 6px; }

    {{-- Subnets: address space band + expandable subnet cards --}}
    html[data-ui="modern"] .nt-space { display: flex; flex-wrap: wrap; gap: 6px; padding: 12px; }
    html[data-ui="modern"] .nt-space a { position: relative; flex: var(--w, 1) 1 110px; min-width: 0; height: 74px; padding: 10px 12px; border-radius: 16px; overflow: hidden; display: flex; flex-direction: column; justify-content: flex-end; text-decoration: none; color: var(--lg-text); background: rgba(255, 255, 255, .07); border: 1px solid rgba(255, 255, 255, .14); transition: transform .3s var(--lg-spring); animation: nt-rise .5s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 50ms); }
    html[data-ui="modern"] .nt-space a::before { content: ""; position: absolute; left: 0; bottom: 0; top: 0; width: calc(var(--u, 0) * 1%); background: linear-gradient(180deg, rgba(255, 255, 255, .26), rgba(255, 255, 255, .12)); transform-origin: left; animation: nt-draw .9s var(--lg-spring) .2s backwards; }
    html[data-ui="modern"] .nt-space a[data-tone="warn"]::before { background: linear-gradient(180deg, rgba(251, 191, 36, .45), rgba(251, 191, 36, .2)); }
    html[data-ui="modern"] .nt-space a:hover { transform: translateY(-2px); }
    html[data-ui="modern"] .nt-space a:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] .nt-space b, html[data-ui="modern"] .nt-space span { position: relative; display: block; font-size: 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    html[data-ui="modern"] .nt-space b { font-size: 13.5px; font-weight: 650; }
    html[data-ui="modern"] .nt-space span { color: var(--lg-text-2); }
    html[data-ui="modern"] [data-subnet-edit] { position: relative; isolation: isolate; border-radius: var(--lg-r-lg) !important; background: var(--lg-fill), var(--lg-tint) !important; -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border) !important; box-shadow: var(--lg-edge), var(--lg-shadow) !important; padding: 0 !important; color: var(--lg-text); animation: nt-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"] [data-subnet-edit] > summary { list-style: none; padding: 16px 20px; cursor: pointer; }
    html[data-ui="modern"] [data-subnet-edit] > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] [data-subnet-edit] > summary:focus-visible { outline: 2px solid #fff; outline-offset: -4px; border-radius: var(--lg-r-lg); }
    html[data-ui="modern"] [data-subnet-edit] > :not(summary) { margin-left: 20px; margin-right: 20px; }
    html[data-ui="modern"] [data-subnet-edit] > :last-child { margin-bottom: 18px; }
    html[data-ui="modern"] [data-subnet-edit][open] > summary { border-bottom: 1px solid var(--lg-sep); margin-bottom: 14px; }
    html[data-ui="modern"] .mu-only.nt-sub { display: grid !important; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: 6px 16px; }
    html[data-ui="modern"] .nt-sub__id strong { font-size: 17px; font-weight: 650; letter-spacing: -.02em; }
    html[data-ui="modern"] .nt-sub__id small { display: block; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .nt-sub__bar { grid-column: 2; display: flex; height: 8px; border-radius: 6px; overflow: hidden; background: rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .nt-sub__bar i { display: block; height: 100%; transform-origin: left; animation: nt-draw .8s var(--lg-spring) .2s backwards; }
    html[data-ui="modern"] .nt-sub__bar i:nth-child(1) { background: #f5f5f7; }
    html[data-ui="modern"] .nt-sub__bar i:nth-child(2) { background: var(--lg-warn); }
    html[data-ui="modern"] .nt-sub__bar i:nth-child(3) { background: rgba(255, 255, 255, .42); }
    html[data-ui="modern"] .nt-sub__meta { grid-column: 2 / 4; display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .nt-chips { display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .nt-sub__chev { color: var(--lg-text-3); transition: transform .3s var(--lg-spring); }
    html[data-ui="modern"] [data-subnet-edit][open] .nt-sub__chev { transform: rotate(180deg); }

    {{-- Unknown devices: radar + inbox list --}}
    html[data-ui="modern"] .nt-radar { position: relative; flex: none; width: 92px; height: 92px; border-radius: 50%; border: 1px solid var(--lg-border); background: radial-gradient(circle, transparent 28%, rgba(255, 255, 255, .12) 29%, transparent 30%, transparent 58%, rgba(255, 255, 255, .12) 59%, transparent 60%), rgba(0, 0, 0, .25); overflow: hidden; }
    html[data-ui="modern"] .nt-radar::before { content: ""; position: absolute; inset: 0; background: conic-gradient(from 0deg, rgba(255, 255, 255, .5), rgba(255, 255, 255, 0) 28%); animation: nt-spin 4.5s linear infinite; }
    html[data-ui="modern"] .nt-radar i { position: absolute; width: 7px; height: 7px; border-radius: 50%; background: var(--lg-warn); box-shadow: 0 0 0 3px rgba(251, 191, 36, .2); animation: nt-pulse 2s ease-in-out infinite; }
    html[data-ui="modern"] .nt-radar[data-clear] i { display: none; }
    html[data-ui="modern"] .nt-radar[data-clear] { border-color: rgba(52, 211, 153, .5); }
    html[data-ui="modern"] .nt-head--radar { gap: 22px; justify-content: flex-start; align-items: center; }
    html[data-ui="modern"] .nt-inbox { padding: 0; overflow: hidden; }
    html[data-ui="modern"] .nt-inbox > li { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: 14px; padding: 14px 18px; margin-left: 0; animation: nt-rise .45s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 30ms); }
    html[data-ui="modern"] .nt-inbox > li + li { box-shadow: inset 0 1px 0 var(--lg-sep); }
    html[data-ui="modern"] .nt-inbox, html[data-ui="modern"] .nt-rows { list-style: none; padding: 0; }
    html[data-ui="modern"] .nt-glyph { display: grid; place-items: center; width: 42px; height: 42px; border-radius: 14px; background: var(--lg-control); border: 1px solid var(--lg-border); font-size: 15px; font-weight: 700; color: var(--lg-text); }
    html[data-ui="modern"] .nt-row__main { min-width: 0; display: grid; gap: 2px; }
    html[data-ui="modern"] .nt-row__main strong { font-size: 16px; font-weight: 650; letter-spacing: -.015em; }
    html[data-ui="modern"] .nt-row__main span { font-size: 13px; color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"] .nt-row__acts { display: flex; flex-wrap: wrap; gap: 6px; justify-content: flex-end; }
    html[data-ui="modern"] .nt-row__acts form { margin: 0; }
    html[data-ui="modern"] .nt-fold { padding: 0; overflow: hidden; }
    html[data-ui="modern"] .nt-fold > summary { list-style: none; cursor: pointer; padding: 14px 20px; font-size: 15px; font-weight: 650; display: flex; align-items: center; justify-content: space-between; }
    html[data-ui="modern"] .nt-fold > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] .nt-fold > summary:focus-visible { outline: 2px solid #fff; outline-offset: -3px; border-radius: var(--lg-r-lg); }

    {{-- Switches: rack --}}
    html[data-ui="modern"] .nt-rack { list-style: none; margin: 0; padding: 14px 0; display: grid; gap: 14px; position: relative; }
    html[data-ui="modern"] .nt-unit { position: relative; display: grid; grid-template-columns: 22px minmax(0, 1fr) auto 22px; align-items: center; gap: 16px; padding: 14px 0; border-radius: 14px; background: linear-gradient(180deg, rgba(255, 255, 255, .13), rgba(255, 255, 255, .05)); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), 0 12px 28px rgba(0, 0, 0, .28); animation: nt-rise .55s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 70ms); }
    html[data-ui="modern"] .nt-unit::before, html[data-ui="modern"] .nt-unit::after { content: ""; grid-row: 1; width: 12px; height: 12px; border-radius: 50%; justify-self: center; background: radial-gradient(circle at 35% 30%, rgba(255, 255, 255, .6), rgba(255, 255, 255, .12) 70%); box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .nt-unit::before { grid-column: 1; }
    html[data-ui="modern"] .nt-unit::after { grid-column: 4; }
    html[data-ui="modern"] .nt-unit__id { grid-column: 2; grid-row: 1; min-width: 0; display: grid; gap: 4px; }
    html[data-ui="modern"] .nt-unit__id a { font-size: 18px; font-weight: 700; letter-spacing: -.02em; color: var(--lg-text); text-decoration: none; display: inline-flex; align-items: center; gap: 10px; }
    html[data-ui="modern"] .nt-unit__id a:hover { text-decoration: underline; }
    html[data-ui="modern"] .nt-unit__id a:focus-visible { outline: 2px solid #fff; outline-offset: 3px; border-radius: 6px; }
    html[data-ui="modern"] .nt-unit__id small { font-size: 13px; color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"] .nt-unit__side { grid-column: 3; grid-row: 1; display: grid; gap: 8px; justify-items: end; }
    html[data-ui="modern"] .nt-unit__side form { margin: 0; }
    html[data-ui="modern"] .nt-ports { display: grid; grid-auto-flow: column; grid-template-rows: repeat(2, 11px); gap: 4px; padding: 7px; border-radius: 8px; background: rgba(0, 0, 0, .35); box-shadow: inset 0 1px 3px rgba(0, 0, 0, .5); }
    html[data-ui="modern"] .nt-ports i { display: block; width: 14px; height: 11px; border-radius: 3px; background: rgba(255, 255, 255, .12); }
    html[data-ui="modern"] .nt-ports i[data-s="up"] { background: var(--lg-ok); box-shadow: 0 0 6px rgba(52, 211, 153, .5); }
    html[data-ui="modern"] .nt-ports--big { grid-template-rows: repeat(2, 30px); gap: 7px; padding: 14px 16px; border-radius: 12px; overflow-x: auto; max-width: 100%; scrollbar-width: thin; }
    html[data-ui="modern"] .nt-ports--big a { display: grid; place-items: center; width: 34px; height: 30px; border-radius: 6px; background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .18); color: var(--lg-text-3); font-size: 11px; font-weight: 700; text-decoration: none; transition: transform .25s var(--lg-spring); animation: nt-rise .4s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 14ms); }
    html[data-ui="modern"] .nt-ports--big a[data-s="up"] { background: rgba(52, 211, 153, .22); border-color: rgba(52, 211, 153, .65); color: var(--lg-text); }
    html[data-ui="modern"] .nt-ports--big a[data-uplink] { border-radius: 6px 6px 12px 12px; box-shadow: 0 0 0 2px rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .nt-ports--big a:hover, html[data-ui="modern"] .nt-ports--big a:focus-visible { transform: translateY(-3px) scale(1.1); outline: none; border-color: #fff; }
    html[data-ui="modern"] .nt-face { display: grid; gap: 16px; padding: 22px 26px; animation: nt-rise .55s var(--lg-spring) backwards; }
    html[data-ui="modern"] .nt-face__top { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-start; gap: 14px; }
    html[data-ui="modern"] .nt-face__top h2 { font-size: clamp(1.7rem, 1.2rem + 1.4vw, 2.3rem); font-weight: 700; letter-spacing: -.04em; line-height: 1.06; }
    html[data-ui="modern"] .nt-face__top p { margin-top: 6px; color: var(--lg-text-2); font-size: 14px; overflow-wrap: anywhere; }
    html[data-ui="modern"] .nt-face__acts { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .nt-face__acts form { margin: 0; }
    html[data-ui="modern"] .nt-legend { display: flex; flex-wrap: wrap; gap: 14px; font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .nt-legend span { display: inline-flex; align-items: center; gap: 6px; }
    html[data-ui="modern"] .nt-legend i { width: 14px; height: 10px; border-radius: 3px; background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .nt-legend i[data-s="up"] { background: rgba(52, 211, 153, .4); }
    html[data-ui="modern"] .nt-portlist { padding: 0; overflow: hidden; }
    html[data-ui="modern"] .nt-portlist > li { display: grid; grid-template-columns: auto minmax(0, 1fr) minmax(120px, 220px); gap: 6px 16px; align-items: center; padding: 13px 20px; scroll-margin-top: 80px; transition: background .25s ease; }
    html[data-ui="modern"] .nt-portlist > li + li { box-shadow: inset 0 1px 0 var(--lg-sep); }
    html[data-ui="modern"] .nt-portlist > li:target { background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .nt-portlist .nt-row__main strong { font-size: 15px; }
    html[data-ui="modern"] .nt-portlist ul { list-style: none; padding: 0; grid-column: 2 / -1; display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .nt-bps { display: grid; gap: 4px; font-size: 11.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .nt-bps .nt-bps__row { display: grid; grid-template-columns: 26px 1fr auto; align-items: center; gap: 6px; }
    html[data-ui="modern"] .nt-bps em { display: block; height: 5px; border-radius: 4px; background: rgba(255, 255, 255, .12); overflow: hidden; font-style: normal; }
    html[data-ui="modern"] .nt-bps em::after { content: ""; display: block; height: 100%; width: calc(var(--p, 0) * 1%); background: #f5f5f7; border-radius: 4px; transform-origin: left; animation: nt-draw .8s var(--lg-spring) .2s backwards; }

    {{-- Find an address: Spotlight --}}
    html[data-ui="modern"] .nt-spot { display: grid; gap: 16px; justify-items: center; padding: 34px 20px 8px; }
    html[data-ui="modern"] .nt-spot h2 { font-size: clamp(1.8rem, 1.2rem + 1.8vw, 2.5rem); font-weight: 700; letter-spacing: -.04em; text-align: center; }
    html[data-ui="modern"] .nt-search { box-sizing: border-box; max-width: 100%; display: flex; align-items: center; gap: 12px; width: min(680px, 100%); padding: 8px 8px 8px 20px; border-radius: 999px; transition: box-shadow .3s var(--lg-spring), transform .3s var(--lg-spring); }
    html[data-ui="modern"] .nt-search:focus-within { transform: scale(1.015); box-shadow: var(--lg-edge), 0 0 0 4px rgba(255, 255, 255, .2), var(--lg-shadow); }
    html[data-ui="modern"] .nt-search input { flex: 1 1 0; min-width: 0; width: 0; height: 44px; border: 0 !important; background: transparent !important; box-shadow: none !important; padding: 0 !important; color: var(--lg-text); font: 500 18px var(--lg-font); letter-spacing: -.01em; outline: 0; }
    html[data-ui="modern"] .nt-search input::placeholder { color: var(--lg-text-3); }
    html[data-ui="modern"] .nt-spot p.nt-hint { color: var(--lg-text-3); font-size: 13px; text-align: center; max-width: 60ch; }
    html[data-ui="modern"] .nt-group { display: grid; gap: 8px; }
    html[data-ui="modern"] .nt-group > h3 { padding: 0 8px; font-size: 12px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .nt-rows { padding: 0; overflow: hidden; }
    html[data-ui="modern"] .nt-rows > li { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: 14px; padding: 13px 18px; animation: nt-rise .4s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 28ms); }
    html[data-ui="modern"] .nt-rows > li + li { box-shadow: inset 0 1px 0 var(--lg-sep); }
    html[data-ui="modern"] .nt-rows a { color: var(--lg-text); }
    html[data-ui="modern"] .nt-rows a.nt-row__link { text-decoration: none; font-weight: 650; }
    html[data-ui="modern"] .nt-rows a.nt-row__link:hover { text-decoration: underline; }
    html[data-ui="modern"] .nt-rows a.nt-row__link:focus-visible { outline: 2px solid #fff; outline-offset: 2px; border-radius: 4px; }
    html[data-ui="modern"] .nt-side { text-align: right; display: grid; gap: 4px; justify-items: end; font-size: 12.5px; color: var(--lg-text-2); }

    {{-- Settings: grouped sheets --}}
    html[data-ui="modern"] [data-net-sheet] { position: relative; isolation: isolate; border-radius: var(--lg-r-lg) !important; background: var(--lg-fill), var(--lg-tint) !important; -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border) !important; box-shadow: var(--lg-edge), var(--lg-shadow) !important; color: var(--lg-text); animation: nt-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"] [data-net-sheet] :is(h3, p, label, td, th, span, div):not(.ds-help) { color: inherit; }
    html[data-ui="modern"] [data-net-sheet] > h3 { font-size: 17px; font-weight: 650; letter-spacing: -.02em; }
    html[data-ui="modern"] [data-net-sheet] a { color: var(--lg-text); }
    html[data-ui="modern"] .nt-stats { display: flex; flex-wrap: wrap; gap: 8px; }

    @keyframes nt-rise { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: none; } }
    @keyframes nt-draw { from { transform: scaleX(0); } to { transform: scaleX(1); } }
    @keyframes nt-grow { from { transform: scaleY(0); } to { transform: scaleY(1); } }
    @keyframes nt-sweep { from { --p: 0; opacity: .2; } to { opacity: 1; } }
    @keyframes nt-spin { to { transform: rotate(360deg); } }
    @keyframes nt-pulse { 0%, 100% { opacity: 1; transform: scale(1); } 50% { opacity: .45; transform: scale(.8); } }
    @media (max-width: 720px) {
        html[data-ui="modern"] .nt-unit { grid-template-columns: 14px minmax(0, 1fr) 14px; }
        html[data-ui="modern"] .nt-unit__side { grid-column: 2; grid-row: 2; justify-items: start; }
        html[data-ui="modern"] .nt-ports { max-width: 100%; overflow-x: auto; }
        html[data-ui="modern"] .nt-inbox > li, html[data-ui="modern"] .nt-rows > li { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .nt-row__acts, html[data-ui="modern"] .nt-side { justify-content: flex-start; justify-items: start; text-align: left; }
        html[data-ui="modern"] .nt-portlist > li { grid-template-columns: auto minmax(0, 1fr); }
        html[data-ui="modern"] .nt-bps { grid-column: 1 / -1; }
        html[data-ui="modern"] .mu-only.nt-sub { grid-template-columns: minmax(0, 1fr) auto; }
        html[data-ui="modern"] .nt-sub__bar, html[data-ui="modern"] .nt-sub__meta { grid-column: 1 / -1; }
        html[data-ui="modern"] .nt-tier > li { flex-basis: 100%; }
        html[data-ui="modern"] .nt-hub { padding: 18px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] :is(.nt-nav ol::before, .nt-nav li, .nt-head, .nt-hub, .nt-tier > li, .nt-tierwrap::before, .nt-space a, .nt-space a::before, [data-subnet-edit], .nt-sub__bar i, .nt-ring, .nt-radar::before, .nt-radar i, .nt-fact::after, .nt-unit, .nt-ports--big a, .nt-face, .nt-bps em::after, .nt-inbox > li, .nt-rows > li, [data-net-sheet]) { animation: none !important; }
        html[data-ui="modern"] :is(.nt-node, .nt-node__dot, .nt-capsule, .nt-node-card, .nt-space a, .nt-search) { transition: none !important; }
    }
</style>
