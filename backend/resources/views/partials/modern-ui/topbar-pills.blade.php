{{-- Modern view: the top bar as separate floating glass pieces instead of one bar. --}}
<style>
    {{-- The bar itself is invisible and lets clicks through to the wallpaper; every piece is its own glass. --}}
    html[data-ui="modern"] body.admin-layout-shell header.ds-topbar {
        background: transparent !important; border: 0 !important; box-shadow: none !important;
        backdrop-filter: none !important; -webkit-backdrop-filter: none !important;
        height: 48px; min-height: 48px; padding: 0 14px; gap: 8px; pointer-events: none; align-items: center;
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar > * { pointer-events: none; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar-left,
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar-right { gap: 8px; align-items: center; }

    {{-- The shared glass look. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.mu-menubar-brand, .ds-crumb, .mu-clock, .ds-search-btn, .ds-icon-btn, .ds-chip-btn, .topbar-locale-form, #admin-theme-select, .theme-select-shell) {
        pointer-events: auto; box-sizing: border-box; height: 34px; min-height: 34px; margin: 0; padding: 0 14px; border-radius: 999px;
        display: inline-flex; align-items: center; gap: 8px; color: #fff; font-size: 12.5px; line-height: 1; white-space: nowrap;
        background: linear-gradient(180deg, rgba(40, 40, 50, .52), rgba(14, 14, 20, .60)) !important;
        border: 1px solid rgba(255, 255, 255, .20) !important; border-top-color: rgba(255, 255, 255, .42) !important;
        box-shadow: 0 6px 18px rgba(0, 0, 0, .32), inset 0 1px 0 rgba(255, 255, 255, .14) !important;
        backdrop-filter: blur(22px) saturate(170%); -webkit-backdrop-filter: blur(22px) saturate(170%);
        transition: transform .18s cubic-bezier(.2, .8, .2, 1), background .18s, box-shadow .18s;
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.mu-menubar-brand, .ds-search-btn, .ds-icon-btn, .ds-chip-btn, .topbar-locale-form):hover {
        background: linear-gradient(180deg, rgba(70, 70, 84, .60), rgba(30, 30, 40, .66)) !important;
        box-shadow: 0 10px 24px rgba(0, 0, 0, .38), inset 0 1px 0 rgba(255, 255, 255, .22) !important; transform: translateY(-1px);
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.mu-menubar-brand, .ds-search-btn, .ds-icon-btn, .ds-chip-btn, .topbar-locale-form):active { transform: scale(.94); transition-duration: .08s; }

    {{-- Single icon buttons are circles. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-icon-btn { width: 34px; padding: 0; justify-content: center; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar #topbar-profile-btn {
        width: 38px !important; height: 38px !important; min-height: 38px; padding: 0;
        border: 2px solid rgba(255, 255, 255, .55) !important; border-top-color: rgba(255, 255, 255, .85) !important;
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar #topbar-profile-btn .ds-avatar { width: 100%; height: 100%; border-radius: 50%; object-fit: cover; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar #topbar-profile-root { pointer-events: none; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar #topbar-profile-menu { pointer-events: auto; }

    {{-- Keep the existing show/hide rules: the icon-only search is for narrow screens, some pieces hide on small ones. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-search-btn--icon { display: none !important; }
    @media (max-width: 1023px) {
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-search-btn { display: none !important; }
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-search-btn--icon { display: inline-flex !important; }
    }
    @media (max-width: 767px) {
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.ds-hide-sm, .mu-clock) { display: none !important; }
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-only-mobile { display: none !important; }
    @media (max-width: 1023px) { html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-only-mobile { display: inline-flex !important; } }

    {{-- Brand, breadcrumb, clock. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .mu-menubar-brand { padding: 0 14px 0 5px; margin: 0; border-right: 1px solid rgba(255, 255, 255, .20) !important; font-weight: 700; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-crumb { padding: 0 14px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-crumb ol { margin: 0; padding: 0; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .mu-clock { padding: 0 14px; }

    {{-- The search button and its Ctrl K hint are one control. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-search-btn { min-width: 0; width: clamp(200px, 21vw, 400px); padding: 0 8px 0 12px; justify-content: flex-start; flex-shrink: 1; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-search-btn > span { flex: 1; text-align: left; overflow: hidden; text-overflow: ellipsis; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-search-btn kbd { margin-left: auto; }
    @media (max-width: 1400px) { html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-search-btn { width: clamp(150px, 13vw, 200px); } }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-search-btn kbd { background: rgba(255, 255, 255, .14); border: 0; border-radius: 999px; padding: 3px 7px; color: #fff; }

    {{-- Globe, select and chevron are one control: the select blends into the form capsule. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .topbar-locale-form { padding: 0 6px 0 12px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .topbar-locale-form label { margin: 0; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .topbar-locale-form svg { color: #fff !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .topbar-locale-form .ds-select {
        background-color: transparent !important; border: 0 !important; box-shadow: none !important; color: #fff; height: 30px; min-height: 30px; padding-left: 2px;
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .topbar-locale-form .ds-select option { color: #111; }

    {{-- Pieces that are not buttons do not lift. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.ds-crumb, .mu-clock) { box-shadow: 0 6px 18px rgba(0, 0, 0, .28), inset 0 1px 0 rgba(255, 255, 255, .12) !important; }

    {{-- Narrower screens: the breadcrumb pill shows only the open page (the window title bar names the app). --}}
    @media (max-width: 1440px) {
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-crumb li:not(:last-child) { display: none; }
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-crumb li:last-child::before { display: none; }
    }

    @media (max-width: 1023.98px) {
        html[data-ui="modern"] body.admin-layout-shell header.ds-topbar {
            background: rgba(10, 10, 14, .55) !important; border-bottom: 1px solid rgba(255, 255, 255, .12) !important;
            backdrop-filter: blur(20px) saturate(150%) !important; -webkit-backdrop-filter: blur(20px) saturate(150%) !important; pointer-events: auto; padding: 0 10px;
        }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar * { transition: none !important; }
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar *:hover, html[data-ui="modern"] body.admin-layout-shell .ds-topbar *:active { transform: none !important; }
    }
</style>
