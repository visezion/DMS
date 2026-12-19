{{--
    Modern view, App catalog: a store shelf. A large title, a search shelf for every winget app, the curated apps as glass tiles
    (squircle icon, name, category, Add / In your packages) and the "another app" form as an inset group. Included at the top of
    admin/packages/catalog.blade.php, so it reads that view's data ($apps, $wingetIndex ...). The page's own forms, routes, field
    names and scripts do the work; only the look is changed here.
--}}
@php
    $swcTotal = $apps->count();
    $swcOwned = $apps->filter(fn ($a) => ! empty($a['package']))->count();
@endphp

<header class="mu-only swc-top" data-mu-desk="software-catalog">
    <a class="swc-back" href="{{ route('admin.packages') }}"><x-icon name="arrow-left" :size="15" /> <span>Back to packages</span></a>
    <h2>App catalog</h2>
    <p class="swc-sub"><span>Common apps, ready to deploy</span></p>
    <p class="swc-counts">
        <span class="swc-count"><b translate="no">{{ $swcTotal }}</b> <span>apps</span></span>
        <span class="swc-count swc-count--ok"><span class="swc-count__dot" aria-hidden="true"></span><b translate="no">{{ $swcOwned }}</b> <span>In your packages</span></span>
    </p>
</header>

<style>
    html[data-ui="modern"] .swc-page > .ds-page-header { display: none !important; }
    html[data-ui="modern"] .swc-page { display: grid; grid-template-columns: minmax(0, 1fr); gap: 18px; font-family: var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"] .swc-page > :not([hidden]) { margin: 0 !important; }
    html[data-ui="modern"] .swc-page > * { animation: swc-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .swc-page > :nth-child(n+3) { animation-delay: .06s; }
    html[data-ui="modern"] .swc-page > :nth-child(n+5) { animation-delay: .12s; }
    @keyframes swc-rise { from { opacity: 0; transform: translateY(16px); } }

    {{-- Title block. --}}
    html[data-ui="modern"] .mu-only.swc-top { display: grid !important; justify-items: start; gap: 6px; }
    html[data-ui="modern"] .swc-back { display: inline-flex; align-items: center; gap: 6px; padding: 6px 14px 6px 10px; border-radius: 99px; font-size: 13px; font-weight: 600; color: var(--lg-text) !important; text-decoration: none; background: var(--lg-control); transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .swc-back:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .swc-back:active { transform: scale(.97); }
    html[data-ui="modern"] .swc-back:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] .swc-top h2 { margin: 8px 0 0; font-size: clamp(2.4rem, 4vw, 3.6rem); font-weight: 800; letter-spacing: -.04em; line-height: 1; color: var(--lg-text); }
    html[data-ui="modern"] .swc-sub { margin: 0; font-size: 15px; color: var(--lg-text-2); }
    html[data-ui="modern"] .swc-counts { display: flex; flex-wrap: wrap; gap: 8px; margin: 6px 0 0; }
    html[data-ui="modern"] .swc-count { display: inline-flex; align-items: center; gap: 6px; padding: 4px 13px; border-radius: 99px; font-size: 13px; color: var(--lg-text-2); background: var(--lg-control); }
    html[data-ui="modern"] .swc-count b { color: var(--lg-text); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .swc-count__dot { width: 7px; height: 7px; border-radius: 50%; background: var(--lg-ok); }

    {{-- Colors the page sets with utility classes, as the glass palette. --}}
    html[data-ui="modern"] .swc-page :is(.text-slate-900, .text-slate-800, .text-slate-700, .text-green-800) { color: var(--lg-text) !important; }
    html[data-ui="modern"] .swc-page :is(.text-slate-600, .text-slate-500, .text-slate-400) { color: var(--lg-text-2) !important; }
    html[data-ui="modern"] .swc-page .text-amber-700 { color: var(--lg-warn) !important; }
    html[data-ui="modern"] .swc-page .text-red-700 { color: var(--lg-bad) !important; }
    html[data-ui="modern"] .swc-page code { padding: 1px 7px; border-radius: 8px; font-size: .85em; color: var(--lg-text); background: rgba(0, 0, 0, .28); }

    {{-- Alerts: a glass pill with a status dot. --}}
    html[data-ui="modern"] .swc-page > p.rounded { display: flex; align-items: center; gap: 10px; padding: 12px 18px !important; border: 1px solid var(--lg-border) !important; border-radius: var(--lg-r-md) !important; background: var(--lg-fill), var(--lg-tint) !important; -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); color: var(--lg-text) !important; }
    html[data-ui="modern"] .swc-page > p.rounded::before { content: ""; flex: none; width: 8px; height: 8px; border-radius: 50%; background: var(--lg-ok); }
    html[data-ui="modern"] .swc-page > p.border-red-300::before { background: var(--lg-bad); }

    {{-- Lenses: the winget search, the filter bar and the "another app" form. --}}
    html[data-ui="modern"] .swc-page > section.rounded-2xl:not([data-catalog-grid]), html[data-ui="modern"] .swc-page > form.rounded-2xl { position: relative; isolation: isolate; padding: 22px 24px !important; border: 1px solid var(--lg-border) !important; border-radius: var(--lg-r-xl) !important; background: var(--lg-fill), var(--lg-tint) !important; -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); color: var(--lg-text-2) !important; }
    html[data-ui="modern"] .swc-page > section.rounded-2xl:not([data-catalog-grid])::before, html[data-ui="modern"] .swc-page > form.rounded-2xl::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .swc-page h3 { font-size: 1.45rem; font-weight: 750; letter-spacing: -.025em; color: var(--lg-text) !important; }
    html[data-ui="modern"] .swc-page :is(input, select) { border: 1px solid var(--lg-border) !important; border-radius: 99px !important; background: rgba(0, 0, 0, .26) !important; color: var(--lg-text) !important; padding: 10px 18px !important; transition: border-color .2s, background .2s; }
    html[data-ui="modern"] .swc-page :is(input, select)::placeholder { color: var(--lg-text-3); }
    html[data-ui="modern"] .swc-page :is(input, select):focus { outline: 0; border-color: rgba(255, 255, 255, .6) !important; background: rgba(0, 0, 0, .34) !important; }
    html[data-ui="modern"] .swc-page select option { color: #111; }
    html[data-ui="modern"] .swc-page :is(input, select):disabled { opacity: .5; }
    html[data-ui="modern"] .swc-page .swc-winget form:first-of-type input[type="search"] { width: min(520px, 100%) !important; height: 46px; }
    html[data-ui="modern"] .swc-page [data-catalog-search] { width: min(360px, 100%) !important; }
    html[data-ui="modern"] .swc-page label.text-xs { font-size: 11.5px; font-weight: 600; letter-spacing: .06em; color: var(--lg-text-3) !important; }

    {{-- Buttons: light capsule for the main action, glass for the rest. --}}
    html[data-ui="modern"] .swc-page button { font: inherit; cursor: pointer; transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .swc-page button:active { transform: scale(.96); }
    html[data-ui="modern"] .swc-page button:focus-visible, html[data-ui="modern"] .swc-page a:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] body.admin-layout-shell .swc-page button.bg-ink { border: 0 !important; border-radius: 99px !important; background: var(--lg-control-on) !important; color: var(--lg-on-light) !important; font-weight: 650; padding: 9px 20px; }
    html[data-ui="modern"] body.admin-layout-shell .swc-page button.bg-ink:hover { background: #fff !important; }
    html[data-ui="modern"] .swc-page button:disabled { opacity: .5; cursor: not-allowed; }
    html[data-ui="modern"] body.admin-layout-shell .swc-page button.rounded-full { border: 0 !important; background: var(--lg-control) !important; color: var(--lg-text) !important; padding: 7px 16px !important; font-size: 13px !important; font-weight: 600; }
    html[data-ui="modern"] body.admin-layout-shell .swc-page button.rounded-full:hover { background: rgba(255, 255, 255, .24) !important; }
    html[data-ui="modern"] body.admin-layout-shell .swc-page button.rounded-full.is-active { background: var(--lg-control-on) !important; color: var(--lg-on-light) !important; }

    {{-- Winget results: an inset list of rows. --}}
    html[data-ui="modern"] .swc-page [data-winget-results] { display: block; }
    html[data-ui="modern"] .swc-page [data-winget-results] thead { display: none; }
    html[data-ui="modern"] .swc-page [data-winget-results] tbody { display: grid; border-radius: var(--lg-r-md); overflow: hidden; background: rgba(0, 0, 0, .2); }
    html[data-ui="modern"] .swc-page [data-winget-results] tr { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1.4fr) minmax(0, .8fr) auto; align-items: center; gap: 12px; padding: 11px 16px; border: 0 !important; transition: background .2s; }
    html[data-ui="modern"] .swc-page [data-winget-results] tr + tr { border-top: 1px solid var(--lg-sep) !important; }
    html[data-ui="modern"] .swc-page [data-winget-results] tr:hover { background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .swc-page [data-winget-results] td { display: block; padding: 0 !important; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .swc-page [data-winget-results] td:first-child { font-weight: 650; color: var(--lg-text) !important; }

    {{-- Tiles. --}}
    html[data-ui="modern"] .swc-page [data-catalog-grid] { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 14px; }
    html[data-ui="modern"] .swc-page [data-catalog-app] { position: relative; isolation: isolate; display: grid; grid-template-columns: 60px minmax(0, 1fr) auto; grid-template-areas: "ico name name" "ico cat cat" "desc desc desc" "id id act"; align-items: center; gap: 4px 14px; padding: 16px 18px !important; border: 1px solid var(--lg-border) !important; border-radius: var(--lg-r-lg) !important; background: var(--lg-fill), var(--lg-tint) !important; -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); animation: swc-pop .5s var(--lg-spring) backwards; transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .swc-page [data-catalog-app]::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    @keyframes swc-pop { from { opacity: 0; transform: translateY(14px) scale(.97); } }
    html[data-ui="modern"] .swc-page [data-catalog-app]:hover { transform: translateY(-3px); }
    html[data-ui="modern"] .swc-page [data-catalog-app].hidden { display: none; }
    html[data-ui="modern"] .swc-page .mu-only.swc-ico { grid-area: ico; display: grid !important; place-items: center; width: 60px; height: 60px; border-radius: 17px; font-size: 1.35rem; font-weight: 800; letter-spacing: -.03em; color: var(--lg-on-light); background: linear-gradient(160deg, #fff, #d4d4d8); box-shadow: 0 8px 18px rgba(0, 0, 0, .3), inset 0 1px 0 #fff; transition: transform .4s var(--lg-spring); }
    html[data-ui="modern"] .swc-page [data-catalog-app]:hover .swc-ico { transform: scale(1.06) rotate(-3deg); }
    html[data-ui="modern"] .swc-page [data-catalog-app] > div:first-of-type { display: contents; }
    html[data-ui="modern"] .swc-page [data-catalog-app] > div:first-of-type > div { grid-area: name; min-width: 0; align-self: end; }
    html[data-ui="modern"] .swc-page [data-catalog-app] > div:first-of-type > div p:first-child { font-size: 16.5px; font-weight: 700; letter-spacing: -.015em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .swc-page [data-catalog-app] > div:first-of-type > span { grid-area: cat; justify-self: start; align-self: start; padding: 2px 10px; border-radius: 99px; font-size: 11px; font-weight: 600; color: var(--lg-text-2) !important; background: var(--lg-control) !important; }
    html[data-ui="modern"] .swc-page [data-catalog-app] > p.flex-1 { grid-area: desc; margin: 8px 0 4px; font-size: 13.5px; line-height: 1.45; color: var(--lg-text-2) !important; }
    html[data-ui="modern"] .swc-page [data-catalog-app] > p.font-mono { grid-area: id; margin: 0; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 11px; color: var(--lg-text-3) !important; }
    html[data-ui="modern"] .swc-page [data-catalog-app] > div.mt-3 { grid-area: act; justify-self: end; margin: 0 !important; }
    html[data-ui="modern"] body.admin-layout-shell .swc-page :is([data-catalog-open], [data-winget-results] a.border-green-300) { display: inline-flex; align-items: center; gap: 7px; padding: 6px 14px !important; border: 0 !important; border-radius: 99px !important; font-size: 12.5px !important; font-weight: 650; text-decoration: none; color: var(--lg-ok) !important; background: rgba(52, 211, 153, .14) !important; transition: background .2s, transform .3s var(--lg-spring); }
    html[data-ui="modern"] .swc-page :is([data-catalog-open], [data-winget-results] a.border-green-300):hover { background: rgba(52, 211, 153, .26) !important; }
    html[data-ui="modern"] .swc-page :is([data-catalog-open], [data-winget-results] a.border-green-300):active { transform: scale(.97); }
    html[data-ui="modern"] .swc-page [data-catalog-app] button[data-catalog-add] { padding: 7px 22px; }
    html[data-ui="modern"] .swc-page [data-catalog-empty] { text-align: center; padding: 18px; }

    @media (max-width: 760px) {
        html[data-ui="modern"] .swc-page > section.rounded-2xl:not([data-catalog-grid]), html[data-ui="modern"] .swc-page > form.rounded-2xl { padding: 16px !important; }
        html[data-ui="modern"] .swc-page [data-catalog-grid] { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .swc-page [data-winget-results] tr { grid-template-columns: minmax(0, 1fr) auto; }
        html[data-ui="modern"] .swc-page [data-winget-results] td:nth-child(2), html[data-ui="modern"] .swc-page [data-winget-results] td:nth-child(3) { grid-column: 1; font-size: 12px; }
        html[data-ui="modern"] .swc-page [data-winget-results] td:last-child { grid-column: 2; grid-row: 1 / span 3; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .swc-page, html[data-ui="modern"] .swc-page * { animation: none !important; transition: none !important; }
    }
</style>
