{{-- Modern view: the liquid glass kit. Included last, so it finishes the look of the shell (window, title bar, dock, menu card, top bar
     pieces, menus, dialogs, search palette) and restyles the generic components (page headers, cards, heroes, stat tiles, tables, forms,
     buttons, tabs, chips, alerts, pagination, popovers, modals, empty states, progress) that every page without its own design uses.
     Black-and-white glass: rim light, sheen, depth, big continuous radii, springy motion. Color stays on status marks only.
     Tokens (--lg-*) and the .mu-lg class live in partials/modern-ui. Every rule starts with the modern view selector. --}}
<style>
    html[data-ui="modern"][data-theme] body.admin-layout-shell { font-family: var(--lg-font); -webkit-font-smoothing: antialiased; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(button, input, select, textarea) { font-family: inherit; }

    {{-- ==== Shell ======================================================================================================== --}}
    {{-- The page window: a big liquid glass pane. It stays dark enough that text reads over bright pictures. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-main { border-radius: 32px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-main::before {
        background: var(--lg-sheen), var(--mu-glass-fill), rgba(0, 0, 0, .12); border: 1px solid var(--lg-border); border-top-color: rgba(255, 255, 255, .34);
        box-shadow: 0 40px 110px rgba(0, 0, 0, .5), 0 4px 14px rgba(0, 0, 0, .25), var(--lg-edge);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .mu-titlebar {
        border-radius: 32px 32px 0 0; padding: 0 12px 0 20px; height: 44px; font-family: var(--lg-font); font-size: 13px; font-weight: 600; letter-spacing: -.005em; color: var(--lg-text);
        background: linear-gradient(180deg, rgba(255, 255, 255, .10), rgba(255, 255, 255, .03)); border-bottom: 1px solid var(--lg-sep);
        backdrop-filter: blur(24px) saturate(160%); -webkit-backdrop-filter: blur(24px) saturate(160%);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .mu-titlebar__app { color: var(--lg-text-3); font-weight: 500; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .mu-titlebar__app::before { color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .mu-titlebar__tools button {
        font-family: var(--lg-font); border-radius: 999px; min-width: 32px; height: 28px; color: var(--lg-text-2);
        transition: background-color .2s var(--lg-spring), transform .25s var(--lg-spring), color .2s ease;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .mu-titlebar__tools button:hover { background: var(--lg-control); color: #fff; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .mu-titlebar__tools button:active { transform: scale(.92); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .mu-titlebar__tools button[aria-pressed="true"] { background: var(--lg-control); color: #fff; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page { padding: 26px 30px 32px; gap: 20px; }

    {{-- Dock and menu card: glass lenses with a rim and a sheen. --}}
    @media (min-width: 1024px) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-sidebar {
            background: var(--lg-sheen), var(--mu-pane-fill), rgba(8, 8, 12, .18) !important; border: 1px solid var(--lg-border) !important; border-top-color: rgba(255, 255, 255, .5) !important;
            box-shadow: 0 22px 54px rgba(0, 0, 0, .34), 0 2px 8px rgba(0, 0, 0, .18), var(--lg-edge);
        }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .mu-only.mu-groupmenu {
            border-radius: 30px; background: var(--lg-sheen), var(--mu-pane-fill), rgba(8, 8, 12, .24); border: 1px solid var(--lg-border); border-top-color: rgba(255, 255, 255, .5);
            box-shadow: 0 26px 64px rgba(0, 0, 0, .34), 0 2px 8px rgba(0, 0, 0, .18), var(--lg-edge); font-family: var(--lg-font);
        }
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.ds-nav-link, .ds-nav-summary) { transition: background-color .22s var(--lg-spring), border-color .22s ease, color .2s ease, transform .3s var(--lg-spring); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-sidebar :is(.ds-nav-link.is-active, .ds-nav-link[aria-current="page"], .ds-nav-group.has-active > .ds-nav-summary) {
        background: rgba(255, 255, 255, .26); border-color: rgba(255, 255, 255, .42); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .7), 0 6px 16px rgba(0, 0, 0, .2);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-sidebar :is(.ds-nav-link.is-active, .ds-nav-group.has-active > .ds-nav-summary) > .ds-icon:first-child { filter: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .mu-groupmenu__head { font-size: 17px; font-weight: 700; letter-spacing: -.02em; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .mu-groupmenu a.mu-groupmenu__item:is(:link, :visited) { border-radius: 16px; min-height: 42px; transition: background-color .22s var(--lg-spring), color .15s ease, transform .3s var(--lg-spring); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .mu-groupmenu a.mu-groupmenu__item.is-active:is(:link, :visited) {
        background: rgba(255, 255, 255, .26); border-color: rgba(255, 255, 255, .4); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .7), 0 6px 16px rgba(0, 0, 0, .2);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .mu-groupmenu a.mu-groupmenu__item.is-active .ds-icon { filter: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .mu-groupmenu__sub a:is(:link, :visited) { border-radius: 12px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .mu-groupmenu__count { font-family: var(--lg-font); font-weight: 600; color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .mu-groupmenu__more > summary { font-family: var(--lg-font); border-radius: 14px; }

    {{-- Top bar pieces: capsules with a rim. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-topbar :is(.mu-menubar-brand, .ds-crumb, .mu-clock, .ds-search-btn, .ds-icon-btn, .ds-chip-btn, .topbar-locale-form) {
        background: var(--lg-sheen), var(--mu-pane-fill) !important; font-family: var(--lg-font); font-weight: 600;
        border: 1px solid var(--lg-border) !important; border-top-color: rgba(255, 255, 255, .5) !important;
        box-shadow: 0 10px 28px rgba(0, 0, 0, .26), 0 1px 4px rgba(0, 0, 0, .16), var(--lg-edge) !important;
        transition: transform .3s var(--lg-spring), background .2s ease, box-shadow .2s ease;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-topbar :is(.mu-menubar-brand, .ds-search-btn, .ds-icon-btn, .ds-chip-btn, .topbar-locale-form):hover {
        background: var(--lg-sheen), linear-gradient(180deg, rgba(255, 255, 255, .24), rgba(14, 16, 24, .26)) !important; transform: translateY(-1px) scale(1.03);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-topbar :is(.mu-menubar-brand, .ds-search-btn, .ds-icon-btn, .ds-chip-btn, .topbar-locale-form):active { transform: scale(.94); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-crumb, html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-topbar kbd { font-family: var(--lg-font); }

    {{-- Menus, popovers, dialogs, palette: thick glass that opens with a spring. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.ds-menu, .ds-help__panel, .ds-drawer, #cmdk-dialog, .cmdk__panel, [role="menu"], [role="listbox"], dialog, .ds-page details > .absolute, .ds-page details[open] > div[class*="absolute"]) {
        background: var(--lg-sheen), linear-gradient(145deg, rgba(255, 255, 255, .13), rgba(255, 255, 255, .05)), rgba(26, 26, 32, .9) !important;
        border: 1px solid var(--lg-border) !important; border-top-color: rgba(255, 255, 255, .5) !important; border-radius: var(--lg-r-md);
        box-shadow: 0 30px 70px rgba(0, 0, 0, .5), 0 3px 10px rgba(0, 0, 0, .25), var(--lg-edge) !important;
        backdrop-filter: blur(34px) saturate(190%); -webkit-backdrop-filter: blur(34px) saturate(190%); color: var(--lg-text);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.ds-menu, .ds-help__panel, [role="menu"], .cmdk__panel):not(.hidden):not([hidden]) { animation: mu-lg-pop .38s var(--lg-spring) both; transform-origin: top right; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page details[open] > :is(.absolute, div[class*="absolute"]) { animation: mu-lg-pop .38s var(--lg-spring) both; transform-origin: top left; }
    @keyframes mu-lg-pop { from { opacity: 0; transform: scale(.92) translateY(-8px); } }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cmdk__panel { border-radius: var(--lg-r-xl) !important; transform-origin: top center; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cmdk__backdrop { background: rgba(0, 0, 0, .42); backdrop-filter: blur(10px) saturate(130%); -webkit-backdrop-filter: blur(10px) saturate(130%); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cmdk__bar { border-bottom: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cmdk__bar:focus-within { box-shadow: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cmdk__item a { border-radius: 14px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cmdk__item.is-active a { background: rgba(255, 255, 255, .18); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .35); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-menu :is(a, button.ds-menu-item) { border-radius: 12px; transition: background-color .18s ease; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-menu :is(a, button.ds-menu-item):hover { background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell dialog::backdrop { background: rgba(0, 0, 0, .45); backdrop-filter: blur(8px); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell dialog[open] { border-radius: var(--lg-r-xl); animation: mu-lg-pop .42s var(--lg-spring) both; transform-origin: center; }
    {{-- Modals built from a fixed layer and a box. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .fixed:is([class*="bg-black"], [class*="bg-slate-9"], [class*="bg-gray-9"], [class*="bg-zinc-9"]) { backdrop-filter: blur(8px); -webkit-backdrop-filter: blur(8px); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .fixed :is(.bg-white, [class*="bg-white/"]) {
        background: var(--lg-sheen), linear-gradient(145deg, rgba(255, 255, 255, .13), rgba(255, 255, 255, .05)), rgba(28, 28, 34, .84) !important;
        border: 1px solid var(--lg-border) !important; border-top-color: rgba(255, 255, 255, .5) !important; border-radius: var(--lg-r-lg) !important;
        box-shadow: 0 30px 80px rgba(0, 0, 0, .5), var(--lg-edge) !important; backdrop-filter: blur(34px) saturate(190%) !important; -webkit-backdrop-filter: blur(34px) saturate(190%) !important;
    }

    {{-- ==== Page header: a large title ===================================================================================== --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page-header { border-bottom: 0; padding: 4px 0 6px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page-header h1 { font-family: var(--lg-font); font-size: clamp(1.8rem, 1.2rem + 1.6vw, 2.4rem); font-weight: 700; letter-spacing: -.035em; line-height: 1.08; color: var(--lg-text); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page-header p.ds-page-header__desc { font-size: 15px; color: var(--lg-text-2); letter-spacing: -.005em; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page-header__eyebrow { font-family: var(--lg-font); font-size: 12px; font-weight: 600; letter-spacing: .02em; text-transform: none; color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page-header__icon {
        width: 52px; height: 52px; margin: 0; border-radius: 17px; border: 1px solid var(--lg-border); border-top-color: rgba(255, 255, 255, .5);
        background: var(--lg-sheen), var(--lg-fill); box-shadow: var(--lg-edge), 0 10px 24px rgba(0, 0, 0, .25);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page-header__icon::after { display: none; animation: none; }

    {{-- ==== Panels: inset glass ============================================================================================ --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.ds-card, .ds-hero, .ds-stat),
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(.bg-white, [class*="bg-white/"]):not(.rounded-full):not(.rounded) {
        background: var(--lg-sheen), linear-gradient(160deg, rgba(255, 255, 255, .105), rgba(255, 255, 255, .04)), rgba(8, 8, 12, .16) !important;
        border: 1px solid rgba(255, 255, 255, .13) !important; border-top-color: rgba(255, 255, 255, .34) !important; border-radius: var(--lg-r-lg) !important;
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, .34), inset 0 -1px 0 rgba(255, 255, 255, .05), 0 14px 34px rgba(0, 0, 0, .2) !important;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(.bg-white, [class*="bg-white/"]).rounded-full { border-radius: 999px !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(.bg-white, [class*="bg-white/"]).rounded { border-radius: var(--lg-r-sm) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.ds-card, .ds-hero, .ds-stat, .bg-white) :is(.ds-card, .ds-stat, .bg-white, [class*="bg-white/"]):not(.rounded-full) {
        background: rgba(255, 255, 255, .055) !important; border-color: rgba(255, 255, 255, .1) !important; border-top-color: rgba(255, 255, 255, .2) !important;
        border-radius: var(--lg-r-md) !important; box-shadow: inset 0 1px 0 rgba(255, 255, 255, .18) !important;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-card--flush { overflow: hidden; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-card__header { border-bottom-color: var(--lg-sep); padding: 16px 22px 13px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-card__title { font-size: 16px; font-weight: 650; letter-spacing: -.015em; color: var(--lg-text); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-card__desc { color: var(--lg-text-2); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-card__body { padding: 18px 22px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-hero { border-radius: var(--lg-r-xl) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-hero::before { display: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-hero__title { font-weight: 700; letter-spacing: -.03em; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-hero__eyebrow { font-family: var(--lg-font); letter-spacing: .01em; text-transform: none; color: var(--lg-text-3); }
    {{-- Stat tiles: one glass strip of big numbers. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page .ds-stats {
        border: 1px solid rgba(255, 255, 255, .13); border-top-color: rgba(255, 255, 255, .34); border-radius: var(--lg-r-lg);
        background: var(--lg-sheen), linear-gradient(160deg, rgba(255, 255, 255, .09), rgba(255, 255, 255, .03)), rgba(8, 8, 12, .2); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .3), 0 14px 34px rgba(0, 0, 0, .18);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page .ds-stats > .ds-stat { border-left-color: var(--lg-sep) !important; padding: 16px 20px; box-shadow: none !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page .ds-stats .ds-stat::after { display: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-stat__label { font-family: var(--lg-font); font-size: 12.5px; font-weight: 600; letter-spacing: 0; color: var(--lg-text-2); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-stat__value { font-weight: 700; letter-spacing: -.035em; text-shadow: none; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page .ds-stats .ds-stat__value { font-size: 1.9rem; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-stat__hint { color: var(--lg-text-2); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell a.ds-stat { transition: transform .35s var(--lg-spring), background-color .2s ease; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell a.ds-stat:hover { transform: translateY(-2px) scale(1.01); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell a.ds-stat:active { transform: scale(.98); }

    {{-- ==== Tables: clean list rows with inset separators ================================================================== --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page table { border-collapse: separate; border-spacing: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(.ds-table th, th) {
        font-family: var(--lg-font); font-size: 12px; font-weight: 600; letter-spacing: .01em; text-transform: none; color: var(--lg-text-3) !important;
        background: rgba(255, 255, 255, .045) !important; border-bottom: 1px solid var(--lg-sep) !important; padding-top: 10px; padding-bottom: 10px;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page thead :is(th:first-child) { border-top-left-radius: var(--lg-r-md); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page thead :is(th:last-child) { border-top-right-radius: var(--lg-r-md); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(.ds-table td, tbody td) { position: relative; border-bottom: 0 !important; padding-top: 13px; padding-bottom: 13px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page tbody tr:not(:last-child) > td::after { content: ""; position: absolute; left: 0; right: 0; bottom: 0; height: 1px; background: var(--lg-sep); pointer-events: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page tbody tr:not(:last-child) > td:first-child::after { left: 18px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page tbody tr:hover > td { background: rgba(255, 255, 255, .075) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page tbody tr:hover > td:first-child { border-top-left-radius: 14px; border-bottom-left-radius: 14px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page tbody tr:hover > td:last-child { border-top-right-radius: 14px; border-bottom-right-radius: 14px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page .divide-y > * { border-color: var(--lg-sep); }

    {{-- ==== Forms: glass fields ============================================================================================ --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.ds-input, .ds-textarea, .ds-select),
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(input:not([type="checkbox"]):not([type="radio"]):not([type="range"]):not([type="color"]):not([type="file"]):not([type="hidden"]), select, textarea) {
        background-color: rgba(255, 255, 255, calc(.075 + var(--mu-frost) * .08)) !important; border: 1px solid rgba(255, 255, 255, .16) !important; border-top-color: rgba(255, 255, 255, .1) !important;
        border-radius: 14px; color: var(--lg-text) !important; box-shadow: inset 0 2px 5px rgba(0, 0, 0, .22), inset 0 -1px 0 rgba(255, 255, 255, .08);
        transition: border-color .2s ease, box-shadow .25s var(--lg-spring), background-color .2s ease;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.ds-input, .ds-select, select):not([multiple]):not([size]) { min-height: 40px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.ds-textarea, textarea) { border-radius: 16px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(input, select, textarea):focus {
        border-color: rgba(255, 255, 255, .7) !important; background-color: rgba(255, 255, 255, .11) !important; outline: none;
        box-shadow: inset 0 2px 5px rgba(0, 0, 0, .2), 0 0 0 4px rgba(255, 255, 255, .14) !important;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-label { font-weight: 600; font-size: 13px; color: var(--lg-text-2); letter-spacing: -.005em; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(input, textarea)::placeholder { color: var(--lg-text-3) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page input[type="file"]::file-selector-button {
        border-radius: 999px; padding: 6px 14px; background: var(--lg-control); border: 1px solid rgba(255, 255, 255, .24); color: var(--lg-text); font-weight: 600; font-family: inherit; transition: background-color .2s ease;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page input[type="file"]::file-selector-button:hover { background: rgba(255, 255, 255, .24); }
    {{-- Checkboxes and radios: glass marks with a light check. They stay real inputs. Hidden ones (sr-only, peer) are left alone. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(input[type="checkbox"], input[type="radio"]):not(.sr-only):not(.peer):not(.hidden):not([role="switch"]):not(.mu-switch) {
        -webkit-appearance: none; appearance: none; flex: none; width: 19px; height: 19px; margin: 0; vertical-align: -4px; cursor: pointer; position: relative;
        background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .34); box-shadow: inset 0 1px 3px rgba(0, 0, 0, .25);
        transition: background-color .2s ease, border-color .2s ease, transform .3s var(--lg-spring);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page input[type="checkbox"]:not(.sr-only):not(.peer):not(.hidden):not([role="switch"]):not(.mu-switch) { border-radius: 6px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page input[type="radio"]:not(.sr-only):not(.peer):not(.hidden) { border-radius: 50%; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page input[type="checkbox"]:checked:not(.sr-only):not(.peer):not(.hidden):not([role="switch"]):not(.mu-switch) {
        background: var(--lg-control-on) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3E%3Cpath d='M3.5 8.4l3 3 6-6.6' fill='none' stroke='%230b0b0f' stroke-width='2.2' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E") center / 80% no-repeat; border-color: #fff;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page input[type="checkbox"]:indeterminate:not(.sr-only):not(.peer):not(.hidden):not([role="switch"]):not(.mu-switch) {
        background: var(--lg-control-on) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3E%3Cpath d='M4 8h8' stroke='%230b0b0f' stroke-width='2.2' stroke-linecap='round'/%3E%3C/svg%3E") center / 80% no-repeat; border-color: #fff;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page input[type="radio"]:checked:not(.sr-only):not(.peer):not(.hidden):not([role="switch"]):not(.mu-switch) { background: radial-gradient(circle, #0b0b0f 0 28%, var(--lg-control-on) 32%); border-color: #fff; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(input[type="checkbox"], input[type="radio"]):disabled { opacity: .5; cursor: not-allowed; }
    {{-- iOS switch: opt in with class mu-switch or role="switch" on a real checkbox. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page input[type="checkbox"]:is(.mu-switch, [role="switch"]) {
        -webkit-appearance: none; appearance: none; flex: none; width: 46px; height: 28px; margin: 0; border-radius: 999px; cursor: pointer; position: relative; vertical-align: middle;
        background: rgba(255, 255, 255, .18); border: 1px solid rgba(255, 255, 255, .22); box-shadow: inset 0 2px 5px rgba(0, 0, 0, .3); transition: background-color .3s var(--lg-spring);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page input[type="checkbox"]:is(.mu-switch, [role="switch"])::after {
        content: ""; position: absolute; top: 2px; left: 2px; width: 22px; height: 22px; border-radius: 50%; background: #fff; box-shadow: 0 2px 6px rgba(0, 0, 0, .4); transition: transform .35s var(--lg-spring);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page input[type="checkbox"]:is(.mu-switch, [role="switch"]):checked { background: var(--lg-control-on); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page input[type="checkbox"]:is(.mu-switch, [role="switch"]):checked::after { transform: translateX(18px); background: #0b0b0f; }
    {{-- Range: a slim glass track with a light knob. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page input[type="range"] { -webkit-appearance: none; appearance: none; height: 6px; border-radius: 999px; background: rgba(255, 255, 255, .22); border: 0; padding: 0; box-shadow: inset 0 1px 2px rgba(0, 0, 0, .3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page input[type="range"]::-webkit-slider-thumb { -webkit-appearance: none; width: 22px; height: 22px; border-radius: 50%; background: #f5f5f7; border: 0; box-shadow: 0 2px 8px rgba(0, 0, 0, .4); cursor: pointer; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page input[type="range"]::-moz-range-thumb { width: 22px; height: 22px; border-radius: 50%; background: #f5f5f7; border: 0; box-shadow: 0 2px 8px rgba(0, 0, 0, .4); cursor: pointer; }

    {{-- ==== Buttons: capsules ============================================================================================== --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-btn {
        border-radius: 999px; min-height: 40px; padding: 0 20px; font-weight: 600; letter-spacing: -.005em; text-shadow: none;
        transition: background-color .2s ease, border-color .2s ease, transform .35s var(--lg-spring), box-shadow .25s ease, opacity .2s ease;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-btn--sm { min-height: 32px; padding: 0 14px; font-size: 13px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-btn--primary {
        background: var(--lg-control-on); color: var(--lg-on-light); border: 1px solid #fff; box-shadow: 0 8px 22px rgba(0, 0, 0, .28), inset 0 1px 0 #fff;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-btn--primary:hover:not(:disabled) { background: #fff; filter: none; transform: translateY(-1px); box-shadow: 0 12px 28px rgba(0, 0, 0, .32), inset 0 1px 0 #fff; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.ds-btn--secondary, .ds-btn--ghost:hover, .ds-icon-btn, .ds-chip-btn):not(.ds-topbar *) {
        background: var(--lg-sheen), var(--lg-control); border: 1px solid rgba(255, 255, 255, .24); border-top-color: rgba(255, 255, 255, .5); color: var(--lg-text); box-shadow: var(--lg-edge), 0 6px 16px rgba(0, 0, 0, .16);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.ds-btn--secondary, .ds-icon-btn, .ds-chip-btn):not(.ds-topbar *):hover:not(:disabled) { background: var(--lg-sheen), rgba(255, 255, 255, .24); color: #fff; transform: translateY(-1px); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-btn--ghost { background: transparent; border-color: transparent; box-shadow: none; color: var(--lg-text-2); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-btn--danger,
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-btn--danger:hover:not(:disabled) {
        background: var(--lg-sheen), var(--lg-control); color: var(--lg-bad); border: 1px solid rgba(251, 113, 133, .55); box-shadow: var(--lg-edge);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-btn--danger:hover:not(:disabled) { background: var(--lg-sheen), rgba(251, 113, 133, .12); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.ds-btn, .ds-chip-btn, .ds-icon-btn):active:not(:disabled) { transform: scale(.96); transition-duration: .1s; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-icon-btn { border-radius: 999px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-chip-btn { border-radius: 999px; }

    {{-- ==== Tabs: a segmented control ====================================================================================== --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(.ds-tabs, .ds-subtabs):not(.mu-appnav *) {
        width: fit-content; max-width: 100%; gap: 2px; padding: 4px; border-radius: 999px; border: 1px solid rgba(255, 255, 255, .12); border-top-color: rgba(255, 255, 255, .06);
        background: rgba(0, 0, 0, .26); box-shadow: inset 0 2px 6px rgba(0, 0, 0, .3), 0 1px 0 rgba(255, 255, 255, .1);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(.ds-tabs .ds-tab, .ds-subtabs a):not(.mu-appnav *) {
        display: inline-flex; align-items: center; gap: 7px; padding: 7px 16px; border-radius: 999px; border: 0; border-bottom: 0; margin: 0; font-size: 13.5px; font-weight: 600; letter-spacing: -.005em;
        color: var(--lg-text-2); text-shadow: none; white-space: nowrap; transition: background-color .3s var(--lg-spring), color .2s ease, transform .3s var(--lg-spring);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(.ds-tabs .ds-tab, .ds-subtabs a):not(.mu-appnav *):hover { color: #fff; background: rgba(255, 255, 255, .1); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(.ds-tabs .ds-tab, .ds-subtabs a):not(.mu-appnav *):active { transform: scale(.96); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(.ds-tabs .ds-tab, .ds-subtabs a):not(.mu-appnav *):is(.is-active, [aria-selected="true"], [aria-current="page"]) {
        background: var(--lg-control-on); color: var(--lg-on-light); box-shadow: 0 3px 10px rgba(0, 0, 0, .3), inset 0 1px 0 #fff; text-shadow: none;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(.ds-tabs, .ds-subtabs) .ds-tab:is(.is-active, [aria-selected="true"]) .ds-icon { color: var(--lg-on-light); }

    {{-- ==== Chips, badges, pills ========================================================================================== --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.ds-badge, .ds-chip) {
        border-radius: 999px; font-weight: 600; letter-spacing: -.005em; text-shadow: none; background: var(--lg-sheen), rgba(255, 255, 255, .1);
        border: 1px solid rgba(255, 255, 255, .2); border-top-color: rgba(255, 255, 255, .38); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .22);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.ds-badge, .ds-chip)[data-tone="success"] { color: var(--ds-success-fg); border-color: rgba(52, 211, 153, .45); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.ds-badge, .ds-chip)[data-tone="warning"] { color: var(--ds-warning-fg); border-color: rgba(251, 191, 36, .45); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.ds-badge, .ds-chip)[data-tone="danger"] { color: var(--ds-danger-fg); border-color: rgba(251, 113, 133, .5); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page span:is(.rounded-full, .rounded-md, .rounded-lg):is([class*="px-2"], [class*="px-3"]):is([class*="text-xs"], [class*="text-[11px]"], [class*="text-[10px]"]):not(.bg-white):not([class*="bg-white/"]):not([class*="-50"]):not([class*="-100"]):not([class*="-500"]):not([class*="-600"]) {
        border-radius: 999px;
    }

    {{-- ==== Alerts ========================================================================================================== --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-alert {
        position: relative; padding: 14px 18px 14px 24px; border-radius: var(--lg-r-md); line-height: 1.45;
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, .3), 0 10px 26px rgba(0, 0, 0, .18) !important; border-top-color: rgba(255, 255, 255, .4) !important;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-alert::before { content: ""; position: absolute; left: 10px; top: 12px; bottom: 12px; width: 4px; border-radius: 4px; background: var(--mu-tint-dot, rgba(255, 255, 255, .5)); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.bg-amber-50, .bg-amber-100, .bg-emerald-50, .bg-emerald-100, .bg-rose-50, .bg-rose-100, .bg-red-50, .bg-red-100, .bg-green-50, .bg-yellow-50, .bg-orange-50, .bg-sky-50, .bg-blue-50, [class*="bg-amber-50/"], [class*="bg-rose-50/"], [class*="bg-emerald-50/"]):not(.ds-alert):not(button):not(.rounded-full):not(.rounded) {
        border-radius: var(--lg-r-md) !important;
    }

    {{-- ==== Pagination ======================================================================================================= --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page nav[role="navigation"] :is(a, span[aria-current] > span, span[aria-disabled] > span, span.cursor-not-allowed) {
        border-radius: 999px !important; min-height: 34px; background: var(--lg-sheen), var(--lg-control) !important; color: var(--lg-text) !important; border: 1px solid rgba(255, 255, 255, .22) !important;
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, .3) !important; transition: background-color .2s ease, transform .3s var(--lg-spring);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page nav[role="navigation"] a:hover { background: var(--lg-sheen), rgba(255, 255, 255, .26) !important; transform: translateY(-1px); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page nav[role="navigation"] span[aria-current="page"] > span { background: var(--lg-control-on) !important; color: var(--lg-on-light) !important; border-color: #fff !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page nav[role="navigation"] :is(span.inline-flex, span.relative) { border-radius: 999px; box-shadow: none !important; }

    {{-- ==== Empty states, code, progress ===================================================================================== --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-empty { padding: 3rem 1.5rem; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-empty__icon {
        width: 64px; height: 64px; padding: 0; display: grid; place-items: center; border-radius: 22px; color: var(--lg-text-2); box-shadow: var(--lg-edge), 0 12px 28px rgba(0, 0, 0, .2);
        background: var(--lg-sheen), var(--lg-fill); border: 1px solid var(--lg-border); box-sizing: border-box;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-empty__title { font-size: 1.15rem; font-weight: 700; letter-spacing: -.02em; color: var(--lg-text); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-empty__text { color: var(--lg-text-2); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(pre, code.block, div.bg-slate-950, div.bg-slate-900) {
        border-radius: var(--lg-r-md); border-color: rgba(255, 255, 255, .14); box-shadow: inset 0 2px 8px rgba(0, 0, 0, .4), inset 0 1px 0 rgba(255, 255, 255, .06);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-progress { height: 8px; background: rgba(0, 0, 0, .3); box-shadow: inset 0 1px 3px rgba(0, 0, 0, .4), 0 1px 0 rgba(255, 255, 255, .12); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-progress > * { background: linear-gradient(180deg, #fff, #d4d4d8); box-shadow: inset 0 1px 0 #fff; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-progress[data-tone="success"] > * { background: var(--lg-ok); box-shadow: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-progress[data-tone="warning"] > * { background: var(--lg-warn); box-shadow: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-progress[data-tone="danger"] > * { background: var(--lg-bad); box-shadow: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell :focus-visible { outline: 2px solid rgba(255, 255, 255, .85); outline-offset: 3px; border-radius: inherit; }

    {{-- ==== Reduced motion and small screens ==== --}}
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell * { transition-duration: .01ms !important; animation-duration: .01ms !important; animation-iteration-count: 1 !important; }
    }
    @media (max-width: 700px) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page .ds-stats > .ds-stat { border-left: 0 !important; border-top: 1px solid var(--lg-sep) !important; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page .ds-stats > .ds-stat:first-child { border-top: 0 !important; }
    }
    @media (max-width: 1023px) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-main { border-radius: 26px; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .mu-titlebar { border-radius: 26px 26px 0 0; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page { padding: 18px 14px 22px; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-card__body { padding: 16px; }
    }
</style>
