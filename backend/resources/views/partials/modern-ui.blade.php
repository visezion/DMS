{{--
    Modern view: the same pages, forms and permissions as the classic view, redrawn in the Command Center look: an icon dock
    (each icon opens its app; the app's pages are in a menu card beside the window), a floating top bar with a live clock, smoky black glass windows over a wallpaper, a glass
    page header with an orbit ring around its icon, teal accents and quick motion. It is a second skin, switched per browser
    (localStorage "dms-ui", set by partials/theme-init before the page paints); nothing here changes what a page does.
    Every rule is scoped to html[data-ui="modern"], so the classic view is untouched. Modern always uses the dark theme,
    whose class remaps (resources/css/app.css) it builds on. Per-area fixes live in partials/modern-ui/*.
--}}
<style>
    .mu-only { display: none !important; }
    html[data-ui="modern"] .mu-only { display: revert !important; }
    html[data-ui="modern"] .mu-only.ds-nav-link { display: flex !important; }
    html[data-ui="modern"] .mu-only.mu-clock { display: inline-flex !important; }
    {{-- The dark theme paints every header as a surface; the app screens' own headers (partials/modern-desk) stay see-through. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page header[class*="mu-"]:not(.mu-glass) { background: none !important; border-color: transparent !important; box-shadow: none !important; }
    {{-- A search pill of an app screen is one surface: the field inside it has no box of its own. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page [class*="mu-"][class*="search"] input:not([type="checkbox"]):not([type="radio"]):not([type="range"]):not([type="color"]):not([type="file"]):not([type="hidden"]) { background: transparent !important; border: 0 !important; box-shadow: none !important; outline: 0 !important; }
    .mu-when-modern { display: none; }
    html[data-ui="modern"] .mu-when-modern { display: inline; }
    html[data-ui="modern"] .mu-when-classic { display: none; }
    .mu-wall { display: none; }
    .mu-wall-cap { display: none; }

    {{-- ---- Tokens: the Command Center's smoky black glass ------------------------------------------------------------ --}}
    :root[data-ui="modern"][data-theme] {
        --mu-frost: 0;
        --mu-teal: #eef2f8;
        --mu-teal-soft: rgba(255, 255, 255, .14);
        --mu-teal-line: rgba(255, 255, 255, .42);
        {{-- The Glass slider of the account menu (--mu-frost, 0 clear .. 1 frosted) drives every glass of the modern view.
             The dock, the menu card and the top bar pieces: clear glass that turns milky frosted. --}}
        --mu-pane-fill: linear-gradient(180deg, rgba(255, 255, 255, calc(.02 + var(--mu-frost) * .32)), rgba(14, 16, 24, calc(.05 + var(--mu-frost) * .33)));
        --mu-pane-blur: blur(calc(4px + var(--mu-frost) * 60px)) saturate(calc(140% - var(--mu-frost) * 20%));
        {{-- The page window: the same smoky see-through glass as the Command Center windows (admin/command-center, --cc-glass-fill):
             the wallpaper stays sharp behind it at Clear, and it frosts with the slider. Panels inside it add no extra tint. --}}
        --mu-glass-fill: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost) * .30)));
        --mu-glass-blur: blur(calc(2px + var(--mu-frost) * 24px)) saturate(calc(115% + var(--mu-frost) * 40%));
        --mu-panel-fill: rgba(255, 255, 255, calc(.04 + var(--mu-frost) * .04));
        --mu-line: rgba(255, 255, 255, .12);
        --mu-line-top: rgba(255, 255, 255, .22);
        --mu-line-left: rgba(255, 255, 255, .16);
        --mu-glass-shadow: 0 24px 60px rgba(0, 0, 0, .45), inset 0 1px 0 rgba(255, 255, 255, .10);
        --mu-solid: rgba(50, 54, 66, .86); --mu-menu: rgba(40, 44, 54, .97);
        --mu-ease: cubic-bezier(.2, .8, .2, 1);
        --mu-r: 22px;
        {{-- Liquid glass (the phone-OS look): a clear lens with a light rim, a soft sheen and depth. Every surface of the modern view
             uses these, through the .mu-lg class or the tokens. Black-and-white only; color stays on status marks. --}}
        --lg-fill: linear-gradient(145deg, rgba(255, 255, 255, calc(.11 + var(--mu-frost) * .12)), rgba(255, 255, 255, calc(.03 + var(--mu-frost) * .08)) 55%, rgba(255, 255, 255, calc(.06 + var(--mu-frost) * .10)));
        --lg-tint: rgba(14, 14, 18, calc(.34 + var(--mu-frost) * .24));
        --lg-blur: blur(calc(18px + var(--mu-frost) * 22px)) saturate(180%);
        --lg-border: rgba(255, 255, 255, .2);
        --lg-edge: inset 0 1px 0 rgba(255, 255, 255, .5), inset 0 -1px 0 rgba(255, 255, 255, .1), inset 1px 0 0 rgba(255, 255, 255, .18), inset -1px 0 0 rgba(255, 255, 255, .08);
        --lg-shadow: 0 18px 44px rgba(0, 0, 0, .32), 0 2px 8px rgba(0, 0, 0, .18);
        --lg-sheen: linear-gradient(125deg, rgba(255, 255, 255, .26) 0%, rgba(255, 255, 255, .06) 22%, rgba(255, 255, 255, 0) 45%, rgba(255, 255, 255, 0) 75%, rgba(255, 255, 255, .08) 100%);
        --lg-r-xl: 34px; --lg-r-lg: 26px; --lg-r-md: 18px; --lg-r-sm: 12px;
        --lg-spring: cubic-bezier(.32, .72, 0, 1);
        --lg-font: -apple-system, BlinkMacSystemFont, "SF Pro Display", "SF Pro Text", "Segoe UI Variable Display", "Segoe UI", system-ui, sans-serif;
        --lg-text: #f5f5f7; --lg-text-2: rgba(235, 235, 245, .72); --lg-text-3: rgba(235, 235, 245, .64);
        --lg-sep: rgba(255, 255, 255, .12);
        --lg-control: rgba(255, 255, 255, .14); --lg-control-on: #f5f5f7; --lg-on-light: #0b0b0f;
        --lg-ok: #34d399; --lg-warn: #fbbf24; --lg-bad: #fb7185;
        --theme-page: transparent;
        --theme-sidebar: var(--mu-panel-fill);
        --theme-surface: var(--mu-panel-fill);
        --theme-surface-soft: rgba(255, 255, 255, .045);
        --theme-surface-muted: rgba(255, 255, 255, .08);
        --theme-border: rgba(255, 255, 255, .12);
        --theme-border-strong: rgba(255, 255, 255, .24);
        --theme-text: #e9eef4;
        --theme-text-strong: #ffffff;
        --theme-text-muted: #dde3ea;
        --theme-glass: var(--mu-panel-fill);
        --theme-backdrop: rgba(0, 0, 0, .6);
        --theme-shadow: var(--mu-glass-shadow);
        --ds-bg: transparent;
        --ds-surface: var(--mu-panel-fill);
        --ds-surface-2: rgba(255, 255, 255, .045);
        --ds-border: rgba(255, 255, 255, .12);
        --ds-border-strong: rgba(255, 255, 255, .24);
        --ds-text: #eef2f6;
        --ds-text-2: #cfd8e2;
        --ds-muted: #dde3ea;
        --ds-hover: rgba(255, 255, 255, .08);
        --ds-accent: var(--mu-teal);
        --ds-accent-strong: #ffffff;
        --ds-accent-text: var(--mu-teal);
        --ds-accent-soft: var(--mu-teal-soft);
        --ds-on-accent: #0b1220;
        --ds-focus: var(--mu-teal);
        --ds-success-bg: rgba(255, 255, 255, .08); --ds-success-fg: #b9f3d8; --ds-success-bd: rgba(255, 255, 255, .22); --ds-success-dot: #34d399;
        --ds-warning-bg: rgba(255, 255, 255, .08); --ds-warning-fg: #fde9a8; --ds-warning-bd: rgba(255, 255, 255, .22); --ds-warning-dot: #fbbf24;
        --ds-danger-bg: rgba(255, 255, 255, .08);   --ds-danger-fg: #ffc9d2; --ds-danger-bd: rgba(255, 255, 255, .22); --ds-danger-dot: #fb7185;
        --ds-info-bg: rgba(255, 255, 255, .10);    --ds-info-fg: #eef2f8; --ds-info-bd: rgba(255, 255, 255, .22); --ds-info-dot: #e8eef6;
        --ds-neutral-bg: rgba(255, 255, 255, .07); --ds-neutral-fg: #dbe3ec; --ds-neutral-bd: rgba(255, 255, 255, .18);
        --ds-shadow: var(--mu-glass-shadow);
        --ds-shadow-hover: 0 28px 64px rgba(0, 0, 0, .52), inset 0 1px 0 rgba(255, 255, 255, .14);
        --ds-radius: 18px;
        --ds-radius-sm: 12px;
        --ds-radius-xl: var(--mu-r);
        background: #2a2118;
    }

    {{-- ---- Wallpaper: the same choice as the Command Center (Golden hour, Night lake, your own picture) -------------- --}}
    html[data-ui="modern"] .mu-wall { display: block; position: fixed; inset: 0; z-index: 0; pointer-events: none; background-size: cover; background-position: center; view-transition-name: mu-wall; }
    html[data-ui="modern"][data-cc-wall="warm"] .mu-wall, html[data-ui="modern"]:not([data-cc-wall]) .mu-wall { background:
        radial-gradient(ellipse 22% 30% at 50% 22%, rgba(246, 236, 214, .95), rgba(246, 236, 214, 0) 70%),
        radial-gradient(ellipse 30% 22% at 18% 18%, rgba(198, 160, 98, .95), rgba(198, 160, 98, 0) 70%),
        radial-gradient(ellipse 26% 26% at 82% 20%, rgba(215, 182, 120, .9), rgba(215, 182, 120, 0) 70%),
        radial-gradient(ellipse 18% 14% at 50% 6%, rgba(130, 170, 210, .9), rgba(130, 170, 210, 0) 70%),
        radial-gradient(ellipse 14% 20% at 30% 62%, rgba(170, 52, 40, .95), rgba(170, 52, 40, 0) 70%),
        radial-gradient(ellipse 14% 18% at 62% 66%, rgba(60, 96, 150, .95), rgba(60, 96, 150, 0) 70%),
        radial-gradient(ellipse 12% 16% at 78% 60%, rgba(214, 120, 60, .95), rgba(214, 120, 60, 0) 70%),
        radial-gradient(ellipse 12% 16% at 44% 70%, rgba(236, 214, 170, .9), rgba(236, 214, 170, 0) 70%),
        radial-gradient(ellipse 16% 14% at 12% 72%, rgba(70, 110, 72, .9), rgba(70, 110, 72, 0) 70%),
        radial-gradient(ellipse 14% 12% at 90% 78%, rgba(150, 60, 110, .85), rgba(150, 60, 110, 0) 70%),
        radial-gradient(ellipse 60% 22% at 50% 92%, rgba(120, 84, 52, .95), rgba(120, 84, 52, 0) 75%),
        linear-gradient(180deg, #7a6243 0%, #9a7a50 35%, #6e5134 70%, #3e2d1e 100%); }
    html[data-ui="modern"][data-cc-wall="lake"] .mu-wall { background:
        radial-gradient(ellipse 40% 14% at 22% 22%, rgba(34, 211, 238, .28), rgba(34, 211, 238, 0) 70%),
        radial-gradient(ellipse 44% 12% at 55% 16%, rgba(129, 140, 248, .30), rgba(129, 140, 248, 0) 70%),
        radial-gradient(ellipse 40% 14% at 85% 25%, rgba(45, 212, 191, .26), rgba(45, 212, 191, 0) 70%),
        radial-gradient(ellipse 70% 16% at 52% 70%, rgba(255, 176, 122, .45), rgba(255, 176, 122, 0) 70%),
        linear-gradient(180deg, #040915 0%, #16244a 38%, #4a3263 55%, #b8645a 64%, #e59a6a 70%, #1b2440 72%, #050b18 100%); }
    {{-- Your own picture (partials/wallpaper-picture): kept at full quality and drawn whole, never cropped or enlarged
         (--mu-wall-size), over a soft blurred copy of itself that fills the rest of the screen. --}}
    html[data-ui="modern"][data-cc-wall="custom"] .mu-wall { background: #2a2118; overflow: hidden; }
    html[data-ui="modern"][data-cc-wall="custom"] .mu-wall::before { content: ""; position: absolute; inset: -60px; background: var(--mu-wall-image, none) center / cover no-repeat; filter: blur(40px) brightness(.62) saturate(1.15); }
    {{-- A soft dark edge so the windows read on bright pictures. --}}
    html[data-ui="modern"] .mu-wall::after { content: ""; position: absolute; inset: 0; background: radial-gradient(ellipse at 50% 35%, rgba(0, 0, 0, 0) 45%, rgba(0, 0, 0, .28) 100%); }
    html[data-ui="modern"][data-cc-wall="custom"] .mu-wall::after { background: radial-gradient(ellipse at 50% 35%, rgba(0, 0, 0, 0) 45%, rgba(0, 0, 0, .28) 100%), var(--mu-wall-image, none) center / var(--mu-wall-size, contain) no-repeat; }

    {{-- The painting (Thomas Cole, 1836, public domain; shipped with DMS, nothing loads from outside).
         2560 px for ordinary screens; the 3840 px copy for high-DPI (scaled) and very wide screens, so it stays sharp. --}}
    html[data-ui="modern"][data-cc-wall="painting"] .mu-wall { background: url('{{ asset('images/wallpapers/painting-cole-consummation.jpg') }}') center / cover no-repeat, #6b5a44; }
    @media (min-resolution: 1.5dppx), (min-width: 2600px) {
        html[data-ui="modern"][data-cc-wall="painting"] .mu-wall { background-image: url('{{ asset('images/wallpapers/painting-cole-consummation-4k.jpg') }}'); }
    }

    {{-- ==== The desktop: a menu bar on top, a dock capsule on the left, the page as one floating window =================== --}}
    html[data-ui="modern"] body.admin-layout-shell { background: transparent !important; color: var(--theme-text); --mu-mono: ui-monospace, "Cascadia Mono", "Segoe UI Mono", Consolas, "Liberation Mono", monospace; }
    html[data-ui="modern"] body.admin-layout-shell .ds-shell { position: relative; z-index: 1; display: block; padding: 0; }
    html[data-ui="modern"] body.admin-layout-shell .theme-select-shell { display: none !important; }

    {{-- The strip behind the floating top bar shows the wallpaper, never the page: a copy of the wallpaper clipped to that strip
         sits over the scrolled window and under the top bar pieces. --}}
    html[data-ui="modern"] .mu-wall-cap { display: block; position: fixed; top: 0; left: 0; right: 0; height: 40px; z-index: 47; pointer-events: none; clip-path: inset(0); }
    html[data-ui="modern"] .mu-wall-cap .mu-wall { view-transition-name: none; }

    {{-- ---- Menu bar: a thin strip across the top with the tray on the right ------------------------------------------- --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar {
        position: fixed; top: 0; left: 0; right: 0; z-index: 48; min-height: 40px; height: 40px; padding: 0 10px 0 14px; gap: 10px;
        background: rgba(10, 10, 14, .46) !important; border: 0 !important; border-bottom: 1px solid rgba(255, 255, 255, .10) !important; border-radius: 0; box-shadow: none;
        backdrop-filter: blur(20px) saturate(150%); -webkit-backdrop-filter: blur(20px) saturate(150%); font-size: 12.5px; view-transition-name: mu-topbar;
    }
    html[data-ui="modern"] body.admin-layout-shell .mu-menubar-brand { display: inline-flex !important; align-items: center; gap: 8px; font-weight: 700; color: #fff; text-decoration: none; padding-right: 12px; margin-right: 2px; border-right: 1px solid rgba(255, 255, 255, .14); white-space: nowrap; }
    html[data-ui="modern"] body.admin-layout-shell .mu-menubar-mark { display: inline-grid; place-items: center; width: 24px; height: 24px; border-radius: 8px; color: #fff; background: rgba(255, 255, 255, .16); border: 1px solid rgba(255, 255, 255, .3); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .4); }
    html[data-ui="modern"] body.admin-layout-shell .ds-crumb { font-family: var(--mu-mono); font-size: 12px; color: #cfd8e2; }
    html[data-ui="modern"] body.admin-layout-shell .ds-crumb strong { color: #fff; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar-right { gap: 4px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.ds-icon-btn, .ds-chip-btn, .ds-search-btn, .ds-select) {
        height: 28px; min-height: 28px; padding: 0 9px; font-size: 12px; border-radius: 8px; background: transparent !important; border-color: transparent !important; box-shadow: none;
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.ds-icon-btn, .ds-chip-btn, .ds-search-btn):hover { background: rgba(255, 255, 255, .12) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-search-btn { border: 1px solid rgba(255, 255, 255, .16) !important; background: rgba(0, 0, 0, .25) !important; min-width: 200px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-select { padding-right: 24px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar kbd { font-family: var(--mu-mono); font-size: 10.5px; }
    html[data-ui="modern"] body.admin-layout-shell .mu-clock { align-items: center; gap: 7px; padding: 0 8px; color: #fff; font-family: var(--mu-mono); font-size: 12px; font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap; }
    html[data-ui="modern"] body.admin-layout-shell .mu-clock__dot { width: 7px; height: 7px; border-radius: 50%; background: #34d399; box-shadow: 0 0 10px #34d399; animation: mu-pulse 2.4s ease-in-out infinite; }
    @keyframes mu-pulse { 50% { box-shadow: 0 0 2px #34d399; opacity: .6; } }

    {{-- ---- Dock: a slim floating capsule of icons. It never opens into the full menu: an icon opens its app's home screen,
         a name tip shows beside it, and the app's pages are in the menu card beside the window (modern-ui/group-menu). --}}
    @media (min-width: 1024px) {
        html[data-ui="modern"] body.admin-layout-shell .ds-sidebar {
            position: fixed; left: 14px; top: 50%; translate: 0 -50%; height: auto; max-height: calc(100vh - 72px); width: 58px; z-index: 46;
            padding: 6px 0; border-radius: 29px; overflow-x: hidden; overflow-y: auto; scrollbar-width: none;
            background: var(--mu-pane-fill) !important; border: 1px solid rgba(255, 255, 255, .22) !important; border-top-color: rgba(255, 255, 255, .55) !important;
            box-shadow: 0 18px 50px rgba(0, 0, 0, .35), inset 0 1px 0 rgba(255, 255, 255, .35);
            backdrop-filter: var(--mu-pane-blur); -webkit-backdrop-filter: var(--mu-pane-blur);
            view-transition-name: mu-sidebar;
        }
        html[data-ui="modern"] body.admin-layout-shell .ds-sidebar::-webkit-scrollbar { display: none; }
        {{-- Contents keep one width; the capsule shows only their icon column. --}}
        html[data-ui="modern"] body.admin-layout-shell .ds-sidebar > * { width: 290px; flex-shrink: 0; box-sizing: border-box; }
        html[data-ui="modern"] body.admin-layout-shell .ds-sidebar > .mu-home { width: 264px; }
        html[data-ui="modern"] body.admin-layout-shell .ds-sidebar :is(.ds-nav-text, .ds-nav-label, .ds-nav-chevron, .ds-brand-name, .ds-nav-tag) { opacity: 0; }
        html[data-ui="modern"] body.admin-layout-shell .ds-sidebar .ds-nav-group > ul { display: none; }
        html[data-ui="modern"] body.admin-layout-shell .ds-sidebar :is(.ds-nav > ul > li > .ds-nav-link, .ds-nav-summary, .mu-home) { width: 42px; }
        html[data-ui="modern"] body.admin-layout-shell .ds-sidebar :is(.ds-nav-text, .ds-nav-label, .ds-nav-chevron) { white-space: nowrap; }
        {{-- The brand lives in the menu bar now. --}}
        html[data-ui="modern"] body.admin-layout-shell .ds-sidebar .ds-brand { display: none; }
    }
    {{-- Mouse screens, when Settings > Branding sets the menu to open on hover (html[data-mu-dock="hover"]; the default is icons
         only): the capsule opens beside its icons when pointed at (it overlays the page; the window does not move).
         Only the names of the dock items appear, never the sub-page lists. Touch screens keep the icon capsule and the name tip. --}}
    @media (min-width: 1024px) and (hover: hover) {
        html[data-ui="modern"] body.admin-layout-shell .ds-sidebar { transition: width .22s cubic-bezier(.4, 0, .2, 1) .12s, box-shadow .25s ease .12s; }
        html[data-ui="modern"][data-mu-dock="hover"] body.admin-layout-shell .ds-sidebar:is(:hover, :focus-within) {
            width: 256px; z-index: 47; transition: width .42s cubic-bezier(.34, 1.56, .64, 1), box-shadow .3s ease;
            box-shadow: 0 34px 80px rgba(0, 0, 0, .5), inset 0 1px 0 rgba(255, 255, 255, .6), inset 0 0 38px rgba(255, 255, 255, .07);
        }
        html[data-ui="modern"] body.admin-layout-shell .ds-sidebar :is(.ds-nav > ul > li > .ds-nav-link, .ds-nav-summary, .mu-home) { transition: width .22s cubic-bezier(.4, 0, .2, 1) .12s, background-color .14s ease, border-color .14s ease, color .14s ease, transform .14s var(--mu-ease); }
        html[data-ui="modern"][data-mu-dock="hover"] body.admin-layout-shell .ds-sidebar:is(:hover, :focus-within) :is(.ds-nav > ul > li > .ds-nav-link, .ds-nav-summary, .mu-home) { width: 238px; transition: width .42s cubic-bezier(.34, 1.56, .64, 1), background-color .14s ease, border-color .14s ease, color .14s ease, transform .14s var(--mu-ease); }
        html[data-ui="modern"] body.admin-layout-shell .ds-sidebar :is(.ds-nav-text, .ds-nav-summary .ds-nav-label) { opacity: 0; transform: translateX(-12px); transition: opacity .12s ease, transform .12s ease; overflow: hidden; text-overflow: ellipsis; }
        html[data-ui="modern"][data-mu-dock="hover"] body.admin-layout-shell .ds-sidebar:is(:hover, :focus-within) :is(.ds-nav-text, .ds-nav-summary .ds-nav-label) { opacity: 1; transform: none; transition: opacity .3s ease .12s, transform .42s var(--mu-ease) .12s; }
        @for ($muI = 1; $muI <= 14; $muI++)
        html[data-ui="modern"][data-mu-dock="hover"] body.admin-layout-shell .ds-sidebar:is(:hover, :focus-within) .ds-nav > ul > li:nth-child({{ $muI }}) :is(.ds-nav-text, .ds-nav-summary .ds-nav-label) { transition-delay: {{ 90 + $muI * 28 }}ms; }
        @endfor
        html[data-ui="modern"][data-mu-dock="hover"] body.admin-layout-shell .ds-sidebar:is(:hover, :focus-within) .mu-home :is(.ds-nav-text, .ds-nav-summary .ds-nav-label) { transition-delay: 90ms; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] body.admin-layout-shell .ds-sidebar :is(.ds-nav-text, .ds-nav-summary .ds-nav-label) { transition: none !important; }
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-nav { padding: 2px 8px 4px; }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-nav-link, .ds-nav-summary) {
        min-height: 42px; padding: 0 12px; gap: 14px; border-radius: 21px; border: 1px solid transparent; color: #d6dde6;
        transition: background-color .14s ease, border-color .14s ease, color .14s ease, transform .14s var(--mu-ease);
    }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-nav-link, .ds-nav-summary) > .ds-icon:first-child { flex: none; transition: transform .16s var(--mu-ease); }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-nav-link, .ds-nav-summary):hover { background: rgba(255, 255, 255, .12); color: #fff; }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-nav-link, .ds-nav-summary):hover > .ds-icon:first-child { transform: scale(1.18); }
    html[data-ui="modern"] body.admin-layout-shell .ds-nav-group > ul { margin-left: 22px; border-left-color: rgba(255, 255, 255, .10); }
    html[data-ui="modern"] body.admin-layout-shell .ds-nav-group > ul .ds-nav-link { min-height: 32px; padding: 0 10px; border-radius: 10px; }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-nav-link.is-active, .ds-nav-link[aria-current="page"], .ds-nav-group.has-active > .ds-nav-summary) {
        background: rgba(232, 238, 246, .16); border-color: rgba(232, 238, 246, .42); color: #ffffff; box-shadow: 0 0 18px rgba(232, 238, 246, .18);
    }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-nav-link.is-active, .ds-nav-group.has-active > .ds-nav-summary) > .ds-icon:first-child { color: var(--mu-teal); filter: drop-shadow(0 0 6px rgba(232, 238, 246, .7)); }
    html[data-ui="modern"] body.admin-layout-shell .ds-nav-link.is-active::before { display: none; }
    html[data-ui="modern"] body.admin-layout-shell .mu-home { margin: 2px 8px 6px; font-weight: 650; background: rgba(232, 238, 246, .10); border-color: rgba(232, 238, 246, .30) !important; }

    {{-- ---- The window: the page floats over the painting, one dark glass window with a title bar ---------------------- --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-main {
        position: relative; margin: 56px 22px 22px 88px; min-height: calc(100vh - 78px); gap: 0; border-radius: 16px;
        transition: margin .22s var(--mu-ease);
    }
    {{-- The glass is drawn on a layer behind the window, so pop-ups inside the page stay fixed to the screen. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-main::before {
        content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; pointer-events: none;
        background: var(--mu-glass-fill); border: 1px solid rgba(255, 255, 255, .14); border-top-color: rgba(255, 255, 255, .26);
        box-shadow: 0 40px 110px rgba(0, 0, 0, .55), 0 0 0 1px rgba(0, 0, 0, .25), inset 0 1px 0 rgba(255, 255, 255, .10);
        backdrop-filter: var(--mu-glass-blur); -webkit-backdrop-filter: var(--mu-glass-blur);
    }
    {{-- Text keeps a soft shadow on the clear glass, stronger as the glass gets more frosted (milky white). --}}
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-main, .mu-groupmenu, .ds-sidebar) { text-shadow: 0 1px 2px rgba(0, 0, 0, .75), 0 0 8px rgba(0, 0, 0, calc(.45 - var(--mu-frost) * .2)); }
    html[data-ui="modern"] body.admin-layout-shell .ds-main :is(input, select, textarea, pre, code) { text-shadow: none; }
    html[data-ui="modern"][data-mu-wide="1"] body.admin-layout-shell .ds-main { margin: 48px 8px 8px 80px; }
    {{-- The window opens once per browser tab; after that only its contents change between pages. --}}
    html[data-ui="modern"][data-mu-first="1"] body.admin-layout-shell .ds-main { animation: mu-window-open .8s cubic-bezier(.16, 1, .3, 1) backwards; }
    @keyframes mu-window-open { from { opacity: 0; transform: perspective(1800px) translateY(40px) rotateX(7deg) scale(.93); filter: blur(14px); } 70% { filter: blur(0); } }
    html[data-ui="modern"] body.admin-layout-shell .mu-titlebar {
        display: flex !important; align-items: center; justify-content: space-between; gap: 12px; position: sticky; top: 40px; z-index: 25;
        height: 40px; padding: 0 10px 0 16px; border-radius: 16px 16px 0 0; border-bottom: 1px solid rgba(255, 255, 255, .09);
        background: var(--mu-panel-fill); backdrop-filter: blur(18px); -webkit-backdrop-filter: blur(18px); font-family: var(--mu-mono); font-size: 12px; color: #e5e9ef;
    }
    html[data-ui="modern"] body.admin-layout-shell .mu-titlebar__title { display: inline-flex; align-items: center; gap: 9px; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    html[data-ui="modern"] body.admin-layout-shell .mu-titlebar__title .ds-icon { color: var(--mu-teal); flex: none; }
    html[data-ui="modern"] body.admin-layout-shell .mu-titlebar__app { color: #94a3b8; }
    html[data-ui="modern"] body.admin-layout-shell .mu-titlebar__app::before { content: "\00B7"; margin: 0 8px 0 2px; color: #64748b; }
    html[data-ui="modern"] body.admin-layout-shell .mu-titlebar__tools { display: inline-flex; gap: 2px; flex: none; }
    html[data-ui="modern"] body.admin-layout-shell .mu-titlebar__tools button { display: inline-grid; place-items: center; min-width: 30px; height: 26px; padding: 0 6px; border-radius: 7px; border: 0; background: transparent; color: #cbd5e1; font: 600 12px var(--mu-mono); cursor: pointer; }
    html[data-ui="modern"] body.admin-layout-shell .mu-titlebar__tools button:hover { background: rgba(255, 255, 255, .12); color: #fff; }
    html[data-ui="modern"] body.admin-layout-shell .mu-titlebar__tools button[aria-pressed="true"] { color: var(--mu-teal); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page { zoom: var(--mu-zoom, 1); padding: 22px 26px 26px; gap: 18px; view-transition-name: mu-page; }

    {{-- ---- Inside the window: an app, not a dashboard. Flat sections on the window glass, hairlines, mono details ------- --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page-header { align-items: center; padding: 2px 0 16px; border-bottom: 1px solid rgba(255, 255, 255, .08); background: none !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page-header__main { align-items: center; gap: 16px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page-header__icon {
        position: relative; width: 42px; height: 42px; margin: 5px; border-radius: 50%; overflow: visible;
        background: radial-gradient(circle at 50% 35%, rgba(232, 238, 246, .30), rgba(0, 0, 0, .5) 70%); color: var(--mu-teal); box-shadow: 0 0 22px rgba(232, 238, 246, .30), inset 0 0 0 1px rgba(232, 238, 246, .55);
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-page-header__icon .ds-icon { filter: drop-shadow(0 0 6px rgba(232, 238, 246, .8)); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page-header__icon::after {
        content: ""; position: absolute; inset: -7px; border-radius: 50%; pointer-events: none; border: 1px dashed rgba(232, 238, 246, .5);
        background: radial-gradient(circle at 50% 2px, #eef2f8 0 2.2px, rgba(232, 238, 246, 0) 3px);
        animation: mu-spin 9s linear infinite, mu-ring-in .5s var(--mu-ease) both;
    }
    @keyframes mu-spin { to { rotate: 360deg; } }
    @keyframes mu-ring-in { from { opacity: 0; scale: .6; } }
    html[data-ui="modern"] body.admin-layout-shell .ds-page-header h1 { font-size: 1.45rem; font-weight: 650; letter-spacing: -.01em; color: #fff; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page-header p.ds-page-header__desc { color: #e2e7ee; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page-header__eyebrow { font-family: var(--mu-mono); color: var(--mu-teal); letter-spacing: .06em; text-transform: lowercase; }

    {{-- Sections are flat panels on the window glass; nested ones a shade darker. No glass on glass, no floating tiles. --}}
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-card, .ds-hero, .ds-stat),
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(.bg-white, [class*="bg-white/"]) {
        background: rgba(255, 255, 255, .055) !important; border: 1px solid rgba(255, 255, 255, .14) !important; border-top-color: rgba(255, 255, 255, .26) !important; box-shadow: 0 8px 24px rgba(0, 0, 0, .16), inset 0 1px 0 rgba(255, 255, 255, .14) !important;
        backdrop-filter: none !important; -webkit-backdrop-filter: none !important; border-radius: 14px !important;
    }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-card, .ds-hero, .ds-stat, .bg-white) :is(.ds-card, .ds-stat, .bg-white, [class*="bg-white/"]) { background: rgba(255, 255, 255, .05) !important; border-color: rgba(255, 255, 255, .08) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-hero { background: rgba(255, 255, 255, .06) !important; }
    {{-- Black-and-white: the tone strip on top of a hero is gray; the state is in its text and status dots. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-hero::before { height: 2px; background: rgba(255, 255, 255, .35) !important; }
    {{-- Liquid glass surface for any element: <div class="mu-lg">. The sheen sits behind the content. --}}
    html[data-ui="modern"] .mu-lg { position: relative; isolation: isolate; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur);
        border: 1px solid var(--lg-border); border-radius: var(--lg-r-lg); box-shadow: var(--lg-edge), var(--lg-shadow); color: var(--lg-text); }
    html[data-ui="modern"] .mu-lg::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] body.admin-layout-shell .ds-card__header { border-bottom-color: rgba(255, 255, 255, .07); padding: 13px 18px 11px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-card__title { color: #fff; font-weight: 600; font-size: 14.5px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-card__desc { color: #d6dde6; }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-card__title, .ds-stat__label) > .ds-icon { background: transparent; padding: 0; color: var(--mu-teal); filter: drop-shadow(0 0 6px rgba(232, 238, 246, .55)); }
    html[data-ui="modern"] body.admin-layout-shell .ds-card__body { padding: 16px 18px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-stat__label { font-family: var(--mu-mono); font-size: 11.5px; letter-spacing: .02em; color: #d6dde6; }
    html[data-ui="modern"] body.admin-layout-shell .ds-stat__value { color: #fff; font-weight: 650; text-shadow: 0 0 18px rgba(232, 238, 246, .22); }
    html[data-ui="modern"] body.admin-layout-shell .ds-stat::after { height: 2px; border-radius: 2px; left: 16px; right: 16px; }
    html[data-ui="modern"] body.admin-layout-shell a.ds-stat:hover { background: rgba(255, 255, 255, .11) !important; border-color: rgba(255, 255, 255, .34) !important; transform: translateY(-1px); }
    {{-- A section holding an open menu sits above the next one. --}}
    {{-- Raise a card while it is in use. position is set with zero specificity (:where) so a sticky or fixed bar keeps its own
         position: overriding it made sticky action bars jump away on mousedown and the click landed elsewhere. --}}
    :where(html[data-ui="modern"] body.admin-layout-shell .ds-page :is(.ds-card, .ds-hero, .bg-white):is(:focus-within, :has(details[open]))) { position: relative; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(.ds-card, .ds-hero, .bg-white):is(:focus-within, :has(details[open])) { z-index: 7; }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-table th, .ds-page th) { font-family: var(--mu-mono); font-size: 11px; font-weight: 600; text-transform: lowercase; letter-spacing: .04em; }

    {{-- ---- Tables, inputs, buttons, menus ------------------------------------------------------------------------------ --}}
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-table th, .ds-page thead, .ds-page thead th) { background: rgba(255, 255, 255, .05) !important; color: #e2e8f0; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page tbody tr { transition: background-color .12s ease; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page tbody tr:hover > td { background: rgba(232, 238, 246, .07) !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-input, .ds-textarea, .ds-select),
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(input:not([type="checkbox"]):not([type="radio"]):not([type="range"]):not([type="color"]):not([type="file"]), select, textarea) {
        background-color: rgba(255, 255, 255, calc(.05 + var(--mu-frost) * .08)) !important; border-color: rgba(255, 255, 255, .22) !important; color: #f1f5f9 !important; border-radius: 12px;
        transition: border-color .15s ease, box-shadow .15s ease;
    }
    html[data-ui="modern"] body.admin-layout-shell :is(input, select, textarea):focus { border-color: var(--mu-teal) !important; box-shadow: 0 0 0 3px rgba(232, 238, 246, .20) !important; outline: none; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(input, textarea)::placeholder { color: rgba(226, 232, 240, .55) !important; }
    html[data-ui="modern"] body.admin-layout-shell select option { background: #16161c; color: #f1f5f9; }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-btn--secondary, .ds-btn--ghost:hover, .ds-icon-btn, .ds-chip-btn, .ds-search-btn) {
        background: rgba(255, 255, 255, .08); border-color: rgba(255, 255, 255, .20); border-top-color: rgba(255, 255, 255, .34); color: #eef2f6; border-radius: 12px; box-shadow: inset 0 1px 0 rgba(255, 255, 255, .16);
    }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-btn, .ds-icon-btn, .ds-chip-btn, .ds-search-btn) { transition: background-color .15s ease, border-color .15s ease, box-shadow .15s ease, transform .15s var(--mu-ease); }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-btn--secondary, .ds-icon-btn, .ds-chip-btn, .ds-search-btn):hover { background: var(--mu-teal-soft); border-color: var(--mu-teal-line); color: #fff; }
    html[data-ui="modern"] body.admin-layout-shell .ds-btn--primary { border-radius: 12px; }
        html[data-ui="modern"] body.admin-layout-shell :is(.ds-btn, .ds-chip-btn, .ds-icon-btn):active { transform: scale(.97); }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-menu, .ds-help__panel, .ds-drawer, #cmdk-dialog, [role="dialog"], [role="menu"], [role="listbox"], dialog) {
        background-color: var(--mu-menu, var(--mu-solid)) !important; backdrop-filter: blur(22px); -webkit-backdrop-filter: blur(22px); border-color: rgba(255, 255, 255, .14) !important; border-radius: 16px;
    }
    {{-- The Glass slider in the account menu (components/admin-layout): see-through on the left, frosted on the right. --}}
    html[data-ui="modern"] .mu-glass-pref { padding: .6rem .75rem .5rem; border-bottom: 1px solid rgba(255, 255, 255, .12); }
    html[data-ui="modern"] .mu-glass-pref__row { display: flex; align-items: center; gap: .75rem; font-size: .8rem; font-weight: 600; color: #eef2f6; }
    html[data-ui="modern"] .mu-glass-pref__row input { flex: 1; min-width: 0; accent-color: var(--mu-teal); }
    html[data-ui="modern"] .mu-glass-pref__ends { display: flex; justify-content: space-between; margin: .15rem 0 0 3rem; font-size: .7rem; color: rgba(238, 242, 246, .7); }
    {{-- Panels inside overlays (modals built from a fixed layer and a white box) stay almost solid so they read over anything. --}}
    html[data-ui="modern"] body.admin-layout-shell .fixed :is(.bg-white, [class*="bg-white/"]) { background: var(--mu-solid) !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-tabs .ds-tab[aria-selected="true"], .ds-tabs .is-active) { border-color: var(--mu-teal); color: #ffffff; }
    html[data-ui="modern"] body.admin-layout-shell .ds-progress { background: rgba(255, 255, 255, .10); }
    html[data-ui="modern"] body.admin-layout-shell .ds-progress > * { background: linear-gradient(90deg, #eef2f8, #e6edf5); box-shadow: 0 0 8px rgba(232, 238, 246, .5); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(pre, code.block) { background: rgba(0, 0, 0, .2) !important; }
    html[data-ui="modern"] body.admin-layout-shell .mu-toggle[aria-pressed="true"] { background: var(--mu-teal-soft); border-color: var(--mu-teal-line); color: #ffffff; }
    html[data-ui="modern"] body.admin-layout-shell :focus-visible { outline: 2px solid var(--mu-teal); outline-offset: 2px; }

    {{-- ---- Content shared by every page (merged from the per-area reviews) --------------------------------------------- --}}
    {{-- Text sitting straight on the wallpaper gets the same soft shadow as text on a window. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page { text-shadow: 0 1px 3px rgba(0, 0, 0, .55); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(input, select, textarea, option) { text-shadow: none; }
    {{-- Tab strips: a dark glass bar so labels read on any picture. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(.ds-tabs, .ds-subtabs) {
        background: var(--mu-panel-fill); border: 1px solid rgba(255, 255, 255, .16); border-radius: 16px; padding-left: 8px; padding-right: 8px;
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(.ds-tabs .ds-tab, .ds-subtabs a) { color: #dbe3ec; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(.ds-tabs .ds-tab, .ds-subtabs a):hover { color: #fff; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page .ds-subtabs :is(.is-active, [aria-current="page"], [aria-selected="true"]) { color: #ffffff; }
    {{-- Tinted callouts (warning, success, danger, info): the tint is laid over smoky glass so a bright wallpaper never washes it out. --}}
    html[data-ui="modern"] body.admin-layout-shell :is(.bg-amber-50, .bg-amber-100, .bg-yellow-50, .bg-yellow-100, .bg-orange-50, .bg-orange-100, [class*="bg-amber-50/"], [class*="bg-amber-100/"], [class*="bg-yellow-50/"], [class*="bg-orange-50/"], .ds-alert[data-tone="warning"]) { --mu-tint: var(--ds-warning-bg); --mu-tint-bd: var(--ds-warning-bd); --mu-tint-fg: var(--ds-warning-fg); --mu-tint-dot: var(--ds-warning-dot); }
    html[data-ui="modern"] body.admin-layout-shell :is(.bg-emerald-50, .bg-emerald-100, .bg-green-50, .bg-green-100, .bg-teal-50, .bg-teal-100, [class*="bg-emerald-50/"], [class*="bg-emerald-100/"], [class*="bg-green-50/"], [class*="bg-green-100/"], [class*="bg-teal-50/"], .ds-alert[data-tone="success"]) { --mu-tint: var(--ds-success-bg); --mu-tint-bd: var(--ds-success-bd); --mu-tint-fg: var(--ds-success-fg); --mu-tint-dot: var(--ds-success-dot); }
    html[data-ui="modern"] body.admin-layout-shell :is(.bg-rose-50, .bg-rose-100, .bg-red-50, .bg-red-100, [class*="bg-rose-50/"], [class*="bg-rose-100/"], [class*="bg-red-50/"], [class*="bg-red-100/"], .ds-alert[data-tone="danger"]) { --mu-tint: var(--ds-danger-bg); --mu-tint-bd: var(--ds-danger-bd); --mu-tint-fg: var(--ds-danger-fg); --mu-tint-dot: var(--ds-danger-dot); }
    html[data-ui="modern"] body.admin-layout-shell :is(.bg-sky-50, .bg-sky-100, .bg-blue-50, .bg-blue-100, .bg-indigo-50, .bg-indigo-100, .bg-cyan-50, .bg-cyan-100, [class*="bg-sky-50/"], [class*="bg-blue-50/"], [class*="bg-indigo-50/"], [class*="bg-cyan-50/"], .ds-alert[data-tone="info"], .ds-alert:not([data-tone])) { --mu-tint: var(--ds-info-bg); --mu-tint-bd: var(--ds-info-bd); --mu-tint-fg: var(--ds-info-fg); --mu-tint-dot: var(--ds-info-dot); }
    html[data-ui="modern"] body.admin-layout-shell :is(
        .bg-amber-50, .bg-amber-100, .bg-yellow-50, .bg-yellow-100, .bg-orange-50, .bg-orange-100, [class*="bg-amber-50/"], [class*="bg-amber-100/"], [class*="bg-yellow-50/"], [class*="bg-orange-50/"],
        .bg-emerald-50, .bg-emerald-100, .bg-green-50, .bg-green-100, .bg-teal-50, .bg-teal-100, [class*="bg-emerald-50/"], [class*="bg-emerald-100/"], [class*="bg-green-50/"], [class*="bg-green-100/"], [class*="bg-teal-50/"],
        .bg-rose-50, .bg-rose-100, .bg-red-50, .bg-red-100, [class*="bg-rose-50/"], [class*="bg-rose-100/"], [class*="bg-red-50/"], [class*="bg-red-100/"],
        .bg-sky-50, .bg-sky-100, .bg-blue-50, .bg-blue-100, .bg-indigo-50, .bg-indigo-100, .bg-cyan-50, .bg-cyan-100, [class*="bg-sky-50/"], [class*="bg-blue-50/"], [class*="bg-indigo-50/"], [class*="bg-cyan-50/"],
        .ds-alert
    ):not(.ds-card, .ds-btn, button, input, select, textarea) {
        background-color: transparent !important; background-image: linear-gradient(var(--mu-tint), var(--mu-tint)), linear-gradient(var(--mu-panel-fill), var(--mu-panel-fill)) !important;
        border-color: var(--mu-tint-bd) !important; color: #f4f7fb !important; text-shadow: 0 1px 2px rgba(0, 0, 0, .55);
        box-shadow: inset 3px 0 0 var(--mu-tint-dot), inset 0 1px 0 rgba(255, 255, 255, .16) !important; backdrop-filter: blur(14px) saturate(140%); -webkit-backdrop-filter: blur(14px) saturate(140%);
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(.bg-slate-50, .bg-slate-100, .bg-gray-50):not(.rounded-full) { background-color: rgba(255, 255, 255, .05) !important; border-color: rgba(255, 255, 255, .14) !important; }
    html[data-ui="modern"] body.admin-layout-shell #runtime-alert-popup { border-radius: var(--mu-r); box-shadow: var(--mu-glass-shadow); backdrop-filter: var(--mu-glass-blur); -webkit-backdrop-filter: var(--mu-glass-blur); }
    {{-- Console blocks (logs, payloads, command output): the Command Center console. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(pre, code.block, div.bg-slate-950, div.bg-slate-900) {
        background: rgba(4, 6, 10, .82) !important; border: 1px solid rgba(255, 255, 255, .12); border-radius: 12px; color: #d7e3ee; text-shadow: none;
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :not(pre) > code { background: rgba(255, 255, 255, .10); color: #e4e4e7; border-radius: 6px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(textarea.font-mono, .ds-textarea[class*="mono"]) { background-color: rgba(0, 0, 0, .2) !important; }
    {{-- Form details: teal checks, glass file picker, visibly dim disabled fields. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(input[type="checkbox"], input[type="radio"], input[type="range"]) { accent-color: #eef2f8; color-scheme: dark; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page input[type="file"] { color: #cfd8e2; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page input[type="file"]::file-selector-button { background: rgba(255, 255, 255, .09); color: #eef2f6; border: 1px solid rgba(255, 255, 255, .2); border-radius: 8px; padding: 4px 10px; margin-right: 10px; cursor: pointer; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page input[type="color"] { border: 1px solid rgba(255, 255, 255, .3) !important; border-radius: 8px; background: rgba(0, 0, 0, .36); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(input, select, textarea):disabled { background-color: rgba(255, 255, 255, .04) !important; color: rgba(226, 232, 240, .6) !important; border-style: dashed !important; cursor: not-allowed; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page select[multiple] option { background: transparent; }
    {{-- Tables: quieter header labels, soft dividers. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(th, .ds-table th) { color: #cfd8e2; letter-spacing: .04em; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(tbody tr, .divide-y > *) { border-color: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(.bg-slate-200, .bg-slate-100).rounded-full { background-color: rgba(255, 255, 255, .12) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page kbd { background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .18); color: #eef2f6; border-radius: 6px; }
    {{-- Muted and accent text: lighter grays, Command Center teal instead of brand blue. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(.text-slate-400, .text-slate-500, .text-gray-500) { color: #c3ccd8 !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(.text-slate-600, .text-slate-700) { color: #d3dbe6 !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(.text-skyline, .text-sky-500, .text-sky-600, .text-sky-700, .text-blue-500, .text-blue-600, .text-blue-700):not(.bg-skyline, [class*="bg-sky-"], [class*="bg-blue-"]) { color: var(--mu-teal) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(.text-indigo-500, .text-indigo-600, .text-indigo-700, .text-violet-600) { color: #eef2f8 !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page a:not([class]) { color: var(--mu-teal); }
    {{-- Monochrome: the organization brand color never tints the modern view; classic view, sign-in and e-mails keep it. --}}
    html[data-ui="modern"] body.admin-layout-shell, html[data-ui="modern"] body.admin-layout-shell .ds-page {
        --brand-primary: #e4e4e7; --brand-primary-strong: #f4f4f5; --brand-primary-soft: rgba(255, 255, 255, .12); --brand-primary-border: rgba(255, 255, 255, .32);
        --brand-primary-on-strong: #0b0b0f; --brand-primary-on-dark: #f4f4f5; --brand-primary-on-on-dark: #0b0b0f;
        --brand-accent: #d4d4d8; --brand-accent-soft: rgba(255, 255, 255, .10); --brand-accent-soft-2: rgba(255, 255, 255, .06); --brand-accent-border: rgba(255, 255, 255, .28);
    }
    {{-- Monochrome: decorative Tailwind accent utilities (sky, blue, indigo, violet, purple, fuchsia, pink, cyan, teal, lime) become gray on the glass. Status colors (emerald, green, amber, yellow, orange, red, rose) are left alone. --}}
    html[data-ui="modern"] body.admin-layout-shell :is(.text-sky-50, .text-sky-100, .text-sky-200, .text-blue-50, .text-blue-100, .text-blue-200, .text-indigo-50, .text-indigo-100, .text-indigo-200, .text-violet-50, .text-violet-100, .text-violet-200, .text-purple-50, .text-purple-100, .text-purple-200, .text-fuchsia-50, .text-fuchsia-100, .text-fuchsia-200, .text-pink-50, .text-pink-100, .text-pink-200, .text-cyan-50, .text-cyan-100, .text-cyan-200, .text-teal-50, .text-teal-100, .text-teal-200, .text-lime-50, .text-lime-100, .text-lime-200) { color: #f4f4f5 !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.text-sky-300, .text-sky-400, .text-sky-500, .text-blue-300, .text-blue-400, .text-blue-500, .text-indigo-300, .text-indigo-400, .text-indigo-500, .text-violet-300, .text-violet-400, .text-violet-500, .text-purple-300, .text-purple-400, .text-purple-500, .text-fuchsia-300, .text-fuchsia-400, .text-fuchsia-500, .text-pink-300, .text-pink-400, .text-pink-500, .text-cyan-300, .text-cyan-400, .text-cyan-500, .text-teal-300, .text-teal-400, .text-teal-500, .text-lime-300, .text-lime-400, .text-lime-500) { color: #d4d4d8 !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.text-sky-600, .text-sky-700, .text-sky-800, .text-sky-900, .text-sky-950, .text-blue-600, .text-blue-700, .text-blue-800, .text-blue-900, .text-blue-950, .text-indigo-600, .text-indigo-700, .text-indigo-800, .text-indigo-900, .text-indigo-950, .text-violet-600, .text-violet-700, .text-violet-800, .text-violet-900, .text-violet-950, .text-purple-600, .text-purple-700, .text-purple-800, .text-purple-900, .text-purple-950, .text-fuchsia-600, .text-fuchsia-700, .text-fuchsia-800, .text-fuchsia-900, .text-fuchsia-950, .text-pink-600, .text-pink-700, .text-pink-800, .text-pink-900, .text-pink-950, .text-cyan-600, .text-cyan-700, .text-cyan-800, .text-cyan-900, .text-cyan-950, .text-teal-600, .text-teal-700, .text-teal-800, .text-teal-900, .text-teal-950, .text-lime-600, .text-lime-700, .text-lime-800, .text-lime-900, .text-lime-950) { color: #e4e4e7 !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.bg-sky-50, [class*="bg-sky-50/"], .bg-sky-100, [class*="bg-sky-100/"], .bg-sky-200, [class*="bg-sky-200/"], .bg-blue-50, [class*="bg-blue-50/"], .bg-blue-100, [class*="bg-blue-100/"], .bg-blue-200, [class*="bg-blue-200/"], .bg-indigo-50, [class*="bg-indigo-50/"], .bg-indigo-100, [class*="bg-indigo-100/"], .bg-indigo-200, [class*="bg-indigo-200/"], .bg-violet-50, [class*="bg-violet-50/"], .bg-violet-100, [class*="bg-violet-100/"], .bg-violet-200, [class*="bg-violet-200/"], .bg-purple-50, [class*="bg-purple-50/"], .bg-purple-100, [class*="bg-purple-100/"], .bg-purple-200, [class*="bg-purple-200/"], .bg-fuchsia-50, [class*="bg-fuchsia-50/"], .bg-fuchsia-100, [class*="bg-fuchsia-100/"], .bg-fuchsia-200, [class*="bg-fuchsia-200/"], .bg-pink-50, [class*="bg-pink-50/"], .bg-pink-100, [class*="bg-pink-100/"], .bg-pink-200, [class*="bg-pink-200/"], .bg-cyan-50, [class*="bg-cyan-50/"], .bg-cyan-100, [class*="bg-cyan-100/"], .bg-cyan-200, [class*="bg-cyan-200/"], .bg-teal-50, [class*="bg-teal-50/"], .bg-teal-100, [class*="bg-teal-100/"], .bg-teal-200, [class*="bg-teal-200/"], .bg-lime-50, [class*="bg-lime-50/"], .bg-lime-100, [class*="bg-lime-100/"], .bg-lime-200, [class*="bg-lime-200/"]) { background-color: rgba(255, 255, 255, .08) !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.bg-sky-300, [class*="bg-sky-300/"], .bg-sky-400, [class*="bg-sky-400/"], .bg-sky-500, [class*="bg-sky-500/"], .bg-blue-300, [class*="bg-blue-300/"], .bg-blue-400, [class*="bg-blue-400/"], .bg-blue-500, [class*="bg-blue-500/"], .bg-indigo-300, [class*="bg-indigo-300/"], .bg-indigo-400, [class*="bg-indigo-400/"], .bg-indigo-500, [class*="bg-indigo-500/"], .bg-violet-300, [class*="bg-violet-300/"], .bg-violet-400, [class*="bg-violet-400/"], .bg-violet-500, [class*="bg-violet-500/"], .bg-purple-300, [class*="bg-purple-300/"], .bg-purple-400, [class*="bg-purple-400/"], .bg-purple-500, [class*="bg-purple-500/"], .bg-fuchsia-300, [class*="bg-fuchsia-300/"], .bg-fuchsia-400, [class*="bg-fuchsia-400/"], .bg-fuchsia-500, [class*="bg-fuchsia-500/"], .bg-pink-300, [class*="bg-pink-300/"], .bg-pink-400, [class*="bg-pink-400/"], .bg-pink-500, [class*="bg-pink-500/"], .bg-cyan-300, [class*="bg-cyan-300/"], .bg-cyan-400, [class*="bg-cyan-400/"], .bg-cyan-500, [class*="bg-cyan-500/"], .bg-teal-300, [class*="bg-teal-300/"], .bg-teal-400, [class*="bg-teal-400/"], .bg-teal-500, [class*="bg-teal-500/"], .bg-lime-300, [class*="bg-lime-300/"], .bg-lime-400, [class*="bg-lime-400/"], .bg-lime-500, [class*="bg-lime-500/"]) { background-color: rgba(255, 255, 255, .18) !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.bg-sky-600, [class*="bg-sky-600/"], .bg-sky-700, [class*="bg-sky-700/"], .bg-sky-800, [class*="bg-sky-800/"], .bg-sky-900, [class*="bg-sky-900/"], .bg-sky-950, [class*="bg-sky-950/"], .bg-blue-600, [class*="bg-blue-600/"], .bg-blue-700, [class*="bg-blue-700/"], .bg-blue-800, [class*="bg-blue-800/"], .bg-blue-900, [class*="bg-blue-900/"], .bg-blue-950, [class*="bg-blue-950/"], .bg-indigo-600, [class*="bg-indigo-600/"], .bg-indigo-700, [class*="bg-indigo-700/"], .bg-indigo-800, [class*="bg-indigo-800/"], .bg-indigo-900, [class*="bg-indigo-900/"], .bg-indigo-950, [class*="bg-indigo-950/"], .bg-violet-600, [class*="bg-violet-600/"], .bg-violet-700, [class*="bg-violet-700/"], .bg-violet-800, [class*="bg-violet-800/"], .bg-violet-900, [class*="bg-violet-900/"], .bg-violet-950, [class*="bg-violet-950/"], .bg-purple-600, [class*="bg-purple-600/"], .bg-purple-700, [class*="bg-purple-700/"], .bg-purple-800, [class*="bg-purple-800/"], .bg-purple-900, [class*="bg-purple-900/"], .bg-purple-950, [class*="bg-purple-950/"], .bg-fuchsia-600, [class*="bg-fuchsia-600/"], .bg-fuchsia-700, [class*="bg-fuchsia-700/"], .bg-fuchsia-800, [class*="bg-fuchsia-800/"], .bg-fuchsia-900, [class*="bg-fuchsia-900/"], .bg-fuchsia-950, [class*="bg-fuchsia-950/"], .bg-pink-600, [class*="bg-pink-600/"], .bg-pink-700, [class*="bg-pink-700/"], .bg-pink-800, [class*="bg-pink-800/"], .bg-pink-900, [class*="bg-pink-900/"], .bg-pink-950, [class*="bg-pink-950/"], .bg-cyan-600, [class*="bg-cyan-600/"], .bg-cyan-700, [class*="bg-cyan-700/"], .bg-cyan-800, [class*="bg-cyan-800/"], .bg-cyan-900, [class*="bg-cyan-900/"], .bg-cyan-950, [class*="bg-cyan-950/"], .bg-teal-600, [class*="bg-teal-600/"], .bg-teal-700, [class*="bg-teal-700/"], .bg-teal-800, [class*="bg-teal-800/"], .bg-teal-900, [class*="bg-teal-900/"], .bg-teal-950, [class*="bg-teal-950/"], .bg-lime-600, [class*="bg-lime-600/"], .bg-lime-700, [class*="bg-lime-700/"], .bg-lime-800, [class*="bg-lime-800/"], .bg-lime-900, [class*="bg-lime-900/"], .bg-lime-950, [class*="bg-lime-950/"]) { background-color: #52525b !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.border-sky-50, [class*="border-sky-50/"], .border-sky-100, [class*="border-sky-100/"], .border-sky-200, [class*="border-sky-200/"], .border-blue-50, [class*="border-blue-50/"], .border-blue-100, [class*="border-blue-100/"], .border-blue-200, [class*="border-blue-200/"], .border-indigo-50, [class*="border-indigo-50/"], .border-indigo-100, [class*="border-indigo-100/"], .border-indigo-200, [class*="border-indigo-200/"], .border-violet-50, [class*="border-violet-50/"], .border-violet-100, [class*="border-violet-100/"], .border-violet-200, [class*="border-violet-200/"], .border-purple-50, [class*="border-purple-50/"], .border-purple-100, [class*="border-purple-100/"], .border-purple-200, [class*="border-purple-200/"], .border-fuchsia-50, [class*="border-fuchsia-50/"], .border-fuchsia-100, [class*="border-fuchsia-100/"], .border-fuchsia-200, [class*="border-fuchsia-200/"], .border-pink-50, [class*="border-pink-50/"], .border-pink-100, [class*="border-pink-100/"], .border-pink-200, [class*="border-pink-200/"], .border-cyan-50, [class*="border-cyan-50/"], .border-cyan-100, [class*="border-cyan-100/"], .border-cyan-200, [class*="border-cyan-200/"], .border-teal-50, [class*="border-teal-50/"], .border-teal-100, [class*="border-teal-100/"], .border-teal-200, [class*="border-teal-200/"], .border-lime-50, [class*="border-lime-50/"], .border-lime-100, [class*="border-lime-100/"], .border-lime-200, [class*="border-lime-200/"]) { border-color: rgba(255, 255, 255, .18) !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.border-sky-300, [class*="border-sky-300/"], .border-sky-400, [class*="border-sky-400/"], .border-sky-500, [class*="border-sky-500/"], .border-sky-600, [class*="border-sky-600/"], .border-sky-700, [class*="border-sky-700/"], .border-sky-800, [class*="border-sky-800/"], .border-sky-900, [class*="border-sky-900/"], .border-sky-950, [class*="border-sky-950/"], .border-blue-300, [class*="border-blue-300/"], .border-blue-400, [class*="border-blue-400/"], .border-blue-500, [class*="border-blue-500/"], .border-blue-600, [class*="border-blue-600/"], .border-blue-700, [class*="border-blue-700/"], .border-blue-800, [class*="border-blue-800/"], .border-blue-900, [class*="border-blue-900/"], .border-blue-950, [class*="border-blue-950/"], .border-indigo-300, [class*="border-indigo-300/"], .border-indigo-400, [class*="border-indigo-400/"], .border-indigo-500, [class*="border-indigo-500/"], .border-indigo-600, [class*="border-indigo-600/"], .border-indigo-700, [class*="border-indigo-700/"], .border-indigo-800, [class*="border-indigo-800/"], .border-indigo-900, [class*="border-indigo-900/"], .border-indigo-950, [class*="border-indigo-950/"], .border-violet-300, [class*="border-violet-300/"], .border-violet-400, [class*="border-violet-400/"], .border-violet-500, [class*="border-violet-500/"], .border-violet-600, [class*="border-violet-600/"], .border-violet-700, [class*="border-violet-700/"], .border-violet-800, [class*="border-violet-800/"], .border-violet-900, [class*="border-violet-900/"], .border-violet-950, [class*="border-violet-950/"], .border-purple-300, [class*="border-purple-300/"], .border-purple-400, [class*="border-purple-400/"], .border-purple-500, [class*="border-purple-500/"], .border-purple-600, [class*="border-purple-600/"], .border-purple-700, [class*="border-purple-700/"], .border-purple-800, [class*="border-purple-800/"], .border-purple-900, [class*="border-purple-900/"], .border-purple-950, [class*="border-purple-950/"], .border-fuchsia-300, [class*="border-fuchsia-300/"], .border-fuchsia-400, [class*="border-fuchsia-400/"], .border-fuchsia-500, [class*="border-fuchsia-500/"], .border-fuchsia-600, [class*="border-fuchsia-600/"], .border-fuchsia-700, [class*="border-fuchsia-700/"], .border-fuchsia-800, [class*="border-fuchsia-800/"], .border-fuchsia-900, [class*="border-fuchsia-900/"], .border-fuchsia-950, [class*="border-fuchsia-950/"], .border-pink-300, [class*="border-pink-300/"], .border-pink-400, [class*="border-pink-400/"], .border-pink-500, [class*="border-pink-500/"], .border-pink-600, [class*="border-pink-600/"], .border-pink-700, [class*="border-pink-700/"], .border-pink-800, [class*="border-pink-800/"], .border-pink-900, [class*="border-pink-900/"], .border-pink-950, [class*="border-pink-950/"], .border-cyan-300, [class*="border-cyan-300/"], .border-cyan-400, [class*="border-cyan-400/"], .border-cyan-500, [class*="border-cyan-500/"], .border-cyan-600, [class*="border-cyan-600/"], .border-cyan-700, [class*="border-cyan-700/"], .border-cyan-800, [class*="border-cyan-800/"], .border-cyan-900, [class*="border-cyan-900/"], .border-cyan-950, [class*="border-cyan-950/"], .border-teal-300, [class*="border-teal-300/"], .border-teal-400, [class*="border-teal-400/"], .border-teal-500, [class*="border-teal-500/"], .border-teal-600, [class*="border-teal-600/"], .border-teal-700, [class*="border-teal-700/"], .border-teal-800, [class*="border-teal-800/"], .border-teal-900, [class*="border-teal-900/"], .border-teal-950, [class*="border-teal-950/"], .border-lime-300, [class*="border-lime-300/"], .border-lime-400, [class*="border-lime-400/"], .border-lime-500, [class*="border-lime-500/"], .border-lime-600, [class*="border-lime-600/"], .border-lime-700, [class*="border-lime-700/"], .border-lime-800, [class*="border-lime-800/"], .border-lime-900, [class*="border-lime-900/"], .border-lime-950, [class*="border-lime-950/"]) { border-color: rgba(255, 255, 255, .32) !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.ring-sky-50, [class*="ring-sky-50/"], .ring-sky-100, [class*="ring-sky-100/"], .ring-sky-200, [class*="ring-sky-200/"], .ring-blue-50, [class*="ring-blue-50/"], .ring-blue-100, [class*="ring-blue-100/"], .ring-blue-200, [class*="ring-blue-200/"], .ring-indigo-50, [class*="ring-indigo-50/"], .ring-indigo-100, [class*="ring-indigo-100/"], .ring-indigo-200, [class*="ring-indigo-200/"], .ring-violet-50, [class*="ring-violet-50/"], .ring-violet-100, [class*="ring-violet-100/"], .ring-violet-200, [class*="ring-violet-200/"], .ring-purple-50, [class*="ring-purple-50/"], .ring-purple-100, [class*="ring-purple-100/"], .ring-purple-200, [class*="ring-purple-200/"], .ring-fuchsia-50, [class*="ring-fuchsia-50/"], .ring-fuchsia-100, [class*="ring-fuchsia-100/"], .ring-fuchsia-200, [class*="ring-fuchsia-200/"], .ring-pink-50, [class*="ring-pink-50/"], .ring-pink-100, [class*="ring-pink-100/"], .ring-pink-200, [class*="ring-pink-200/"], .ring-cyan-50, [class*="ring-cyan-50/"], .ring-cyan-100, [class*="ring-cyan-100/"], .ring-cyan-200, [class*="ring-cyan-200/"], .ring-teal-50, [class*="ring-teal-50/"], .ring-teal-100, [class*="ring-teal-100/"], .ring-teal-200, [class*="ring-teal-200/"], .ring-lime-50, [class*="ring-lime-50/"], .ring-lime-100, [class*="ring-lime-100/"], .ring-lime-200, [class*="ring-lime-200/"]) { --tw-ring-color: rgba(255, 255, 255, .18) !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.ring-sky-300, [class*="ring-sky-300/"], .ring-sky-400, [class*="ring-sky-400/"], .ring-sky-500, [class*="ring-sky-500/"], .ring-sky-600, [class*="ring-sky-600/"], .ring-sky-700, [class*="ring-sky-700/"], .ring-sky-800, [class*="ring-sky-800/"], .ring-sky-900, [class*="ring-sky-900/"], .ring-sky-950, [class*="ring-sky-950/"], .ring-blue-300, [class*="ring-blue-300/"], .ring-blue-400, [class*="ring-blue-400/"], .ring-blue-500, [class*="ring-blue-500/"], .ring-blue-600, [class*="ring-blue-600/"], .ring-blue-700, [class*="ring-blue-700/"], .ring-blue-800, [class*="ring-blue-800/"], .ring-blue-900, [class*="ring-blue-900/"], .ring-blue-950, [class*="ring-blue-950/"], .ring-indigo-300, [class*="ring-indigo-300/"], .ring-indigo-400, [class*="ring-indigo-400/"], .ring-indigo-500, [class*="ring-indigo-500/"], .ring-indigo-600, [class*="ring-indigo-600/"], .ring-indigo-700, [class*="ring-indigo-700/"], .ring-indigo-800, [class*="ring-indigo-800/"], .ring-indigo-900, [class*="ring-indigo-900/"], .ring-indigo-950, [class*="ring-indigo-950/"], .ring-violet-300, [class*="ring-violet-300/"], .ring-violet-400, [class*="ring-violet-400/"], .ring-violet-500, [class*="ring-violet-500/"], .ring-violet-600, [class*="ring-violet-600/"], .ring-violet-700, [class*="ring-violet-700/"], .ring-violet-800, [class*="ring-violet-800/"], .ring-violet-900, [class*="ring-violet-900/"], .ring-violet-950, [class*="ring-violet-950/"], .ring-purple-300, [class*="ring-purple-300/"], .ring-purple-400, [class*="ring-purple-400/"], .ring-purple-500, [class*="ring-purple-500/"], .ring-purple-600, [class*="ring-purple-600/"], .ring-purple-700, [class*="ring-purple-700/"], .ring-purple-800, [class*="ring-purple-800/"], .ring-purple-900, [class*="ring-purple-900/"], .ring-purple-950, [class*="ring-purple-950/"], .ring-fuchsia-300, [class*="ring-fuchsia-300/"], .ring-fuchsia-400, [class*="ring-fuchsia-400/"], .ring-fuchsia-500, [class*="ring-fuchsia-500/"], .ring-fuchsia-600, [class*="ring-fuchsia-600/"], .ring-fuchsia-700, [class*="ring-fuchsia-700/"], .ring-fuchsia-800, [class*="ring-fuchsia-800/"], .ring-fuchsia-900, [class*="ring-fuchsia-900/"], .ring-fuchsia-950, [class*="ring-fuchsia-950/"], .ring-pink-300, [class*="ring-pink-300/"], .ring-pink-400, [class*="ring-pink-400/"], .ring-pink-500, [class*="ring-pink-500/"], .ring-pink-600, [class*="ring-pink-600/"], .ring-pink-700, [class*="ring-pink-700/"], .ring-pink-800, [class*="ring-pink-800/"], .ring-pink-900, [class*="ring-pink-900/"], .ring-pink-950, [class*="ring-pink-950/"], .ring-cyan-300, [class*="ring-cyan-300/"], .ring-cyan-400, [class*="ring-cyan-400/"], .ring-cyan-500, [class*="ring-cyan-500/"], .ring-cyan-600, [class*="ring-cyan-600/"], .ring-cyan-700, [class*="ring-cyan-700/"], .ring-cyan-800, [class*="ring-cyan-800/"], .ring-cyan-900, [class*="ring-cyan-900/"], .ring-cyan-950, [class*="ring-cyan-950/"], .ring-teal-300, [class*="ring-teal-300/"], .ring-teal-400, [class*="ring-teal-400/"], .ring-teal-500, [class*="ring-teal-500/"], .ring-teal-600, [class*="ring-teal-600/"], .ring-teal-700, [class*="ring-teal-700/"], .ring-teal-800, [class*="ring-teal-800/"], .ring-teal-900, [class*="ring-teal-900/"], .ring-teal-950, [class*="ring-teal-950/"], .ring-lime-300, [class*="ring-lime-300/"], .ring-lime-400, [class*="ring-lime-400/"], .ring-lime-500, [class*="ring-lime-500/"], .ring-lime-600, [class*="ring-lime-600/"], .ring-lime-700, [class*="ring-lime-700/"], .ring-lime-800, [class*="ring-lime-800/"], .ring-lime-900, [class*="ring-lime-900/"], .ring-lime-950, [class*="ring-lime-950/"]) { --tw-ring-color: rgba(255, 255, 255, .32) !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.fill-sky-50, .fill-sky-100, .fill-sky-200, .fill-blue-50, .fill-blue-100, .fill-blue-200, .fill-indigo-50, .fill-indigo-100, .fill-indigo-200, .fill-violet-50, .fill-violet-100, .fill-violet-200, .fill-purple-50, .fill-purple-100, .fill-purple-200, .fill-fuchsia-50, .fill-fuchsia-100, .fill-fuchsia-200, .fill-pink-50, .fill-pink-100, .fill-pink-200, .fill-cyan-50, .fill-cyan-100, .fill-cyan-200, .fill-teal-50, .fill-teal-100, .fill-teal-200, .fill-lime-50, .fill-lime-100, .fill-lime-200) { fill: #f4f4f5 !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.fill-sky-300, .fill-sky-400, .fill-sky-500, .fill-sky-600, .fill-sky-700, .fill-sky-800, .fill-sky-900, .fill-sky-950, .fill-blue-300, .fill-blue-400, .fill-blue-500, .fill-blue-600, .fill-blue-700, .fill-blue-800, .fill-blue-900, .fill-blue-950, .fill-indigo-300, .fill-indigo-400, .fill-indigo-500, .fill-indigo-600, .fill-indigo-700, .fill-indigo-800, .fill-indigo-900, .fill-indigo-950, .fill-violet-300, .fill-violet-400, .fill-violet-500, .fill-violet-600, .fill-violet-700, .fill-violet-800, .fill-violet-900, .fill-violet-950, .fill-purple-300, .fill-purple-400, .fill-purple-500, .fill-purple-600, .fill-purple-700, .fill-purple-800, .fill-purple-900, .fill-purple-950, .fill-fuchsia-300, .fill-fuchsia-400, .fill-fuchsia-500, .fill-fuchsia-600, .fill-fuchsia-700, .fill-fuchsia-800, .fill-fuchsia-900, .fill-fuchsia-950, .fill-pink-300, .fill-pink-400, .fill-pink-500, .fill-pink-600, .fill-pink-700, .fill-pink-800, .fill-pink-900, .fill-pink-950, .fill-cyan-300, .fill-cyan-400, .fill-cyan-500, .fill-cyan-600, .fill-cyan-700, .fill-cyan-800, .fill-cyan-900, .fill-cyan-950, .fill-teal-300, .fill-teal-400, .fill-teal-500, .fill-teal-600, .fill-teal-700, .fill-teal-800, .fill-teal-900, .fill-teal-950, .fill-lime-300, .fill-lime-400, .fill-lime-500, .fill-lime-600, .fill-lime-700, .fill-lime-800, .fill-lime-900, .fill-lime-950) { fill: #d4d4d8 !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.stroke-sky-50, .stroke-sky-100, .stroke-sky-200, .stroke-blue-50, .stroke-blue-100, .stroke-blue-200, .stroke-indigo-50, .stroke-indigo-100, .stroke-indigo-200, .stroke-violet-50, .stroke-violet-100, .stroke-violet-200, .stroke-purple-50, .stroke-purple-100, .stroke-purple-200, .stroke-fuchsia-50, .stroke-fuchsia-100, .stroke-fuchsia-200, .stroke-pink-50, .stroke-pink-100, .stroke-pink-200, .stroke-cyan-50, .stroke-cyan-100, .stroke-cyan-200, .stroke-teal-50, .stroke-teal-100, .stroke-teal-200, .stroke-lime-50, .stroke-lime-100, .stroke-lime-200) { stroke: #f4f4f5 !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.stroke-sky-300, .stroke-sky-400, .stroke-sky-500, .stroke-sky-600, .stroke-sky-700, .stroke-sky-800, .stroke-sky-900, .stroke-sky-950, .stroke-blue-300, .stroke-blue-400, .stroke-blue-500, .stroke-blue-600, .stroke-blue-700, .stroke-blue-800, .stroke-blue-900, .stroke-blue-950, .stroke-indigo-300, .stroke-indigo-400, .stroke-indigo-500, .stroke-indigo-600, .stroke-indigo-700, .stroke-indigo-800, .stroke-indigo-900, .stroke-indigo-950, .stroke-violet-300, .stroke-violet-400, .stroke-violet-500, .stroke-violet-600, .stroke-violet-700, .stroke-violet-800, .stroke-violet-900, .stroke-violet-950, .stroke-purple-300, .stroke-purple-400, .stroke-purple-500, .stroke-purple-600, .stroke-purple-700, .stroke-purple-800, .stroke-purple-900, .stroke-purple-950, .stroke-fuchsia-300, .stroke-fuchsia-400, .stroke-fuchsia-500, .stroke-fuchsia-600, .stroke-fuchsia-700, .stroke-fuchsia-800, .stroke-fuchsia-900, .stroke-fuchsia-950, .stroke-pink-300, .stroke-pink-400, .stroke-pink-500, .stroke-pink-600, .stroke-pink-700, .stroke-pink-800, .stroke-pink-900, .stroke-pink-950, .stroke-cyan-300, .stroke-cyan-400, .stroke-cyan-500, .stroke-cyan-600, .stroke-cyan-700, .stroke-cyan-800, .stroke-cyan-900, .stroke-cyan-950, .stroke-teal-300, .stroke-teal-400, .stroke-teal-500, .stroke-teal-600, .stroke-teal-700, .stroke-teal-800, .stroke-teal-900, .stroke-teal-950, .stroke-lime-300, .stroke-lime-400, .stroke-lime-500, .stroke-lime-600, .stroke-lime-700, .stroke-lime-800, .stroke-lime-900, .stroke-lime-950) { stroke: #d4d4d8 !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.from-sky-50, .from-sky-100, .from-sky-200, .from-blue-50, .from-blue-100, .from-blue-200, .from-indigo-50, .from-indigo-100, .from-indigo-200, .from-violet-50, .from-violet-100, .from-violet-200, .from-purple-50, .from-purple-100, .from-purple-200, .from-fuchsia-50, .from-fuchsia-100, .from-fuchsia-200, .from-pink-50, .from-pink-100, .from-pink-200, .from-cyan-50, .from-cyan-100, .from-cyan-200, .from-teal-50, .from-teal-100, .from-teal-200, .from-lime-50, .from-lime-100, .from-lime-200) { --tw-gradient-from: #f4f4f5 !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.from-sky-300, .from-sky-400, .from-sky-500, .from-blue-300, .from-blue-400, .from-blue-500, .from-indigo-300, .from-indigo-400, .from-indigo-500, .from-violet-300, .from-violet-400, .from-violet-500, .from-purple-300, .from-purple-400, .from-purple-500, .from-fuchsia-300, .from-fuchsia-400, .from-fuchsia-500, .from-pink-300, .from-pink-400, .from-pink-500, .from-cyan-300, .from-cyan-400, .from-cyan-500, .from-teal-300, .from-teal-400, .from-teal-500, .from-lime-300, .from-lime-400, .from-lime-500) { --tw-gradient-from: #a1a1aa !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.from-sky-600, .from-sky-700, .from-sky-800, .from-sky-900, .from-sky-950, .from-blue-600, .from-blue-700, .from-blue-800, .from-blue-900, .from-blue-950, .from-indigo-600, .from-indigo-700, .from-indigo-800, .from-indigo-900, .from-indigo-950, .from-violet-600, .from-violet-700, .from-violet-800, .from-violet-900, .from-violet-950, .from-purple-600, .from-purple-700, .from-purple-800, .from-purple-900, .from-purple-950, .from-fuchsia-600, .from-fuchsia-700, .from-fuchsia-800, .from-fuchsia-900, .from-fuchsia-950, .from-pink-600, .from-pink-700, .from-pink-800, .from-pink-900, .from-pink-950, .from-cyan-600, .from-cyan-700, .from-cyan-800, .from-cyan-900, .from-cyan-950, .from-teal-600, .from-teal-700, .from-teal-800, .from-teal-900, .from-teal-950, .from-lime-600, .from-lime-700, .from-lime-800, .from-lime-900, .from-lime-950) { --tw-gradient-from: #52525b !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.to-sky-50, .to-sky-100, .to-sky-200, .to-blue-50, .to-blue-100, .to-blue-200, .to-indigo-50, .to-indigo-100, .to-indigo-200, .to-violet-50, .to-violet-100, .to-violet-200, .to-purple-50, .to-purple-100, .to-purple-200, .to-fuchsia-50, .to-fuchsia-100, .to-fuchsia-200, .to-pink-50, .to-pink-100, .to-pink-200, .to-cyan-50, .to-cyan-100, .to-cyan-200, .to-teal-50, .to-teal-100, .to-teal-200, .to-lime-50, .to-lime-100, .to-lime-200) { --tw-gradient-to: #f4f4f5 !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.to-sky-300, .to-sky-400, .to-sky-500, .to-blue-300, .to-blue-400, .to-blue-500, .to-indigo-300, .to-indigo-400, .to-indigo-500, .to-violet-300, .to-violet-400, .to-violet-500, .to-purple-300, .to-purple-400, .to-purple-500, .to-fuchsia-300, .to-fuchsia-400, .to-fuchsia-500, .to-pink-300, .to-pink-400, .to-pink-500, .to-cyan-300, .to-cyan-400, .to-cyan-500, .to-teal-300, .to-teal-400, .to-teal-500, .to-lime-300, .to-lime-400, .to-lime-500) { --tw-gradient-to: #a1a1aa !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.to-sky-600, .to-sky-700, .to-sky-800, .to-sky-900, .to-sky-950, .to-blue-600, .to-blue-700, .to-blue-800, .to-blue-900, .to-blue-950, .to-indigo-600, .to-indigo-700, .to-indigo-800, .to-indigo-900, .to-indigo-950, .to-violet-600, .to-violet-700, .to-violet-800, .to-violet-900, .to-violet-950, .to-purple-600, .to-purple-700, .to-purple-800, .to-purple-900, .to-purple-950, .to-fuchsia-600, .to-fuchsia-700, .to-fuchsia-800, .to-fuchsia-900, .to-fuchsia-950, .to-pink-600, .to-pink-700, .to-pink-800, .to-pink-900, .to-pink-950, .to-cyan-600, .to-cyan-700, .to-cyan-800, .to-cyan-900, .to-cyan-950, .to-teal-600, .to-teal-700, .to-teal-800, .to-teal-900, .to-teal-950, .to-lime-600, .to-lime-700, .to-lime-800, .to-lime-900, .to-lime-950) { --tw-gradient-to: #52525b !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.via-sky-50, .via-sky-100, .via-sky-200, .via-blue-50, .via-blue-100, .via-blue-200, .via-indigo-50, .via-indigo-100, .via-indigo-200, .via-violet-50, .via-violet-100, .via-violet-200, .via-purple-50, .via-purple-100, .via-purple-200, .via-fuchsia-50, .via-fuchsia-100, .via-fuchsia-200, .via-pink-50, .via-pink-100, .via-pink-200, .via-cyan-50, .via-cyan-100, .via-cyan-200, .via-teal-50, .via-teal-100, .via-teal-200, .via-lime-50, .via-lime-100, .via-lime-200) { --tw-gradient-stops: var(--tw-gradient-from), #e4e4e7, var(--tw-gradient-to) !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.via-sky-300, .via-sky-400, .via-sky-500, .via-blue-300, .via-blue-400, .via-blue-500, .via-indigo-300, .via-indigo-400, .via-indigo-500, .via-violet-300, .via-violet-400, .via-violet-500, .via-purple-300, .via-purple-400, .via-purple-500, .via-fuchsia-300, .via-fuchsia-400, .via-fuchsia-500, .via-pink-300, .via-pink-400, .via-pink-500, .via-cyan-300, .via-cyan-400, .via-cyan-500, .via-teal-300, .via-teal-400, .via-teal-500, .via-lime-300, .via-lime-400, .via-lime-500) { --tw-gradient-stops: var(--tw-gradient-from), #a1a1aa, var(--tw-gradient-to) !important; }
    html[data-ui="modern"] body.admin-layout-shell :is(.via-sky-600, .via-sky-700, .via-sky-800, .via-sky-900, .via-sky-950, .via-blue-600, .via-blue-700, .via-blue-800, .via-blue-900, .via-blue-950, .via-indigo-600, .via-indigo-700, .via-indigo-800, .via-indigo-900, .via-indigo-950, .via-violet-600, .via-violet-700, .via-violet-800, .via-violet-900, .via-violet-950, .via-purple-600, .via-purple-700, .via-purple-800, .via-purple-900, .via-purple-950, .via-fuchsia-600, .via-fuchsia-700, .via-fuchsia-800, .via-fuchsia-900, .via-fuchsia-950, .via-pink-600, .via-pink-700, .via-pink-800, .via-pink-900, .via-pink-950, .via-cyan-600, .via-cyan-700, .via-cyan-800, .via-cyan-900, .via-cyan-950, .via-teal-600, .via-teal-700, .via-teal-800, .via-teal-900, .via-teal-950, .via-lime-600, .via-lime-700, .via-lime-800, .via-lime-900, .via-lime-950) { --tw-gradient-stops: var(--tw-gradient-from), #52525b, var(--tw-gradient-to) !important; }

    {{-- ---- Each page is an app: its section menu becomes a sidebar inside the window (moved there by the layout script) - --}}
    html[data-ui="modern"] body.admin-layout-shell .mu-appbody { display: grid; grid-template-columns: 228px minmax(0, 1fr); flex: 1; min-height: 0; }
    html[data-ui="modern"] body.admin-layout-shell .mu-appnav {
        position: sticky; top: 80px; align-self: start; max-height: calc(100vh - 110px); overflow-y: auto; scrollbar-width: none;
        padding: 18px 10px 18px 12px; border-right: 1px solid rgba(255, 255, 255, .08); view-transition-name: mu-appnav;
    }
    html[data-ui="modern"] body.admin-layout-shell .mu-appnav__title { margin: 2px 10px 10px; font: 600 11px var(--mu-mono); letter-spacing: .08em; text-transform: lowercase; color: #94a3b8; }
    html[data-ui="modern"] body.admin-layout-shell .mu-appnav .ds-module-menu { margin: 0; }
    html[data-ui="modern"] body.admin-layout-shell .mu-appnav .ds-tabs {
        flex-direction: column; gap: 2px; overflow: visible; padding: 0 !important; margin: 0; background: none !important; border: 0 !important; box-shadow: none; -webkit-mask-image: none; mask-image: none;
    }
    html[data-ui="modern"] body.admin-layout-shell .mu-appnav .ds-tab {
        display: flex; align-items: center; gap: 10px; width: 100%; padding: 8px 10px; margin: 0; border: 1px solid transparent; border-radius: 10px;
        font-size: 13.5px; font-weight: 500; color: #cfd8e2; white-space: normal; text-shadow: none;
        transition: background-color .14s ease, color .14s ease;
    }
    html[data-ui="modern"] body.admin-layout-shell .mu-appnav .ds-tab .ds-icon { color: #94a3b8; flex: none; }
    html[data-ui="modern"] body.admin-layout-shell .mu-appnav .ds-tab:hover { background: rgba(255, 255, 255, .08); color: #fff; }
    html[data-ui="modern"] body.admin-layout-shell .mu-appnav .ds-tab.is-active {
        background: rgba(232, 238, 246, .14); border-color: rgba(232, 238, 246, .38); color: #ffffff; font-weight: 600; view-transition-name: mu-app-active;
    }
    html[data-ui="modern"] body.admin-layout-shell .mu-appnav .ds-tab.is-active .ds-icon { color: var(--mu-teal); }
    html[data-ui="modern"] body.admin-layout-shell .mu-appbody > .ds-page { min-width: 0; }

    {{-- Number tiles become one quiet status strip (an app's status line), not a row of dashboard boxes. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page .ds-stats {
        gap: 0; border: 1px solid rgba(255, 255, 255, .09); border-radius: 14px; background: rgba(0, 0, 0, .18); overflow: hidden;
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-page .ds-stats > .ds-stat {
        border: 0 !important; border-left: 1px solid rgba(255, 255, 255, .08) !important; border-radius: 0 !important; background: transparent !important; padding: 12px 16px;
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-page .ds-stats > .ds-stat:first-child { border-left: 0 !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page .ds-stats .ds-stat__value { font-size: 1.35rem; margin-top: 4px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page .ds-stats .ds-stat::after { left: 0; right: auto; top: 12px; bottom: 12px; width: 2px; height: auto; }

    {{-- One app, not separate pages: what stays the same between pages stays still, and what changes glides to its new place. --}}
    html[data-ui="modern"] body.admin-layout-shell .mu-titlebar__title > span:last-child { view-transition-name: mu-wtitle; }
    html[data-ui="modern"] body.admin-layout-shell .ds-sidebar :is(.ds-nav-group.has-active > .ds-nav-summary, .ds-nav > ul > li > .ds-nav-link.is-active, .mu-home[aria-current="page"]) { view-transition-name: mu-dock-active; }

    {{-- ---- Motion: page changes ------------------------------------------------------------------------------------------- --}}
    {{-- Page changes: the rail, top bar and wallpaper stay still; only the page moves (browsers with view transitions). --}}
    ::view-transition-group(mu-sidebar), ::view-transition-group(mu-topbar), ::view-transition-group(mu-wall) { animation: none; }
    ::view-transition-old(mu-sidebar), ::view-transition-new(mu-sidebar), ::view-transition-old(mu-topbar), ::view-transition-new(mu-topbar), ::view-transition-old(mu-wall), ::view-transition-new(mu-wall) { animation: none; mix-blend-mode: normal; }
    {{-- The wallpaper keeps the old (already decoded) picture during a page change; the new one may not be painted yet. --}}
    ::view-transition-new(mu-wall) { opacity: 0; }
    {{-- The dock highlight, the app's selected item and the window title move in step with the content. --}}
    ::view-transition-group(mu-dock-active), ::view-transition-group(mu-app-active), ::view-transition-group(mu-wtitle), ::view-transition-group(mu-appnav) { animation-duration: .32s; animation-timing-function: cubic-bezier(.2, .8, .2, 1); }
    ::view-transition-old(mu-wtitle) { animation: mu-title-out .16s ease-in both; }
    ::view-transition-new(mu-wtitle) { animation: mu-title-in .3s cubic-bezier(.2, .8, .2, 1) both; }
    @keyframes mu-title-out { to { opacity: 0; transform: translateY(-6px); filter: blur(2px); } }
    @keyframes mu-title-in { from { opacity: 0; transform: translateY(6px); filter: blur(2px); } }
    ::view-transition-old(root), ::view-transition-new(root) { animation-duration: .2s; }
    {{-- Page changes, panels opening, clicks, folds and counters: partials/modern-ui/motion. --}}
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] body.admin-layout-shell .ds-page > *,
        html[data-ui="modern"] body.admin-layout-shell .ds-main,
        html[data-ui="modern"] body.admin-layout-shell .ds-page-header__icon::after,
        html[data-ui="modern"] body.admin-layout-shell .mu-clock__dot { animation: none; }
        html[data-ui="modern"] body.admin-layout-shell :is(.ds-sidebar, .ds-main) { transition: none; }
        ::view-transition-group(*), ::view-transition-old(*), ::view-transition-new(*) { animation: none !important; }
    }

    {{-- ---- Phones and tablets: the drawer menu instead of the dock, the window almost full screen --------------------- --}}
    @media (max-width: 1023px) {
        html[data-ui="modern"] body.admin-layout-shell .ds-main,
        html[data-ui="modern"][data-mu-wide="1"] body.admin-layout-shell .ds-main { margin: 48px 6px 6px; }
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar { padding: 0 6px; }
        html[data-ui="modern"] body.admin-layout-shell :is(.mu-clock, .mu-menubar-brand > span:last-child, .mu-titlebar__tools, .mu-titlebar__app) { display: none !important; }
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-search-btn { min-width: 0; }
        html[data-ui="modern"] body.admin-layout-shell .ds-page { padding: 16px 14px 18px; }
    }
    @media print {
        html[data-ui="modern"] :is(.mu-wall, .mu-wall-cap, .mu-titlebar) { display: none !important; }
        html[data-ui="modern"] body.admin-layout-shell .ds-main { margin: 0; }
        html[data-ui="modern"] body.admin-layout-shell .ds-main::before { display: none; }
    }
</style>
@foreach (['overview-people', 'devices-directory', 'intelligence-imaging', 'software-protection', 'settings-security', 'apps', 'motion', 'glass-icons', 'topbar-pills', 'flow', 'clear-panels', 'menu-modes', 'liquid-kit'] as $muArea)
    @include('partials.modern-ui.'.$muArea)
@endforeach
