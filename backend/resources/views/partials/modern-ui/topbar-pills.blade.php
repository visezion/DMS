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

    {{-- The shared clear glass: the same tint, blur and bright top edge as the dock. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.mu-menubar-brand, .ds-crumb, .mu-clock, .ds-search-btn, .ds-icon-btn, .ds-chip-btn, .topbar-locale-form) {
        pointer-events: auto; box-sizing: border-box; height: 34px; min-height: 34px; margin: 0; padding: 0 8px; border-radius: 999px;
        display: inline-flex; align-items: center; gap: 8px; color: #fff; font-size: 12.5px; line-height: 1; white-space: nowrap; text-shadow: 0 1px 3px rgba(0, 0, 0, .55);
        background: linear-gradient(180deg, rgba(255, 255, 255, .14), rgba(14, 16, 24, .30)) !important;
        border: 1px solid rgba(255, 255, 255, .22) !important; border-top-color: rgba(255, 255, 255, .55) !important;
        box-shadow: 0 10px 30px rgba(0, 0, 0, .30), inset 0 1px 0 rgba(255, 255, 255, .35) !important;
        backdrop-filter: blur(28px) saturate(170%); -webkit-backdrop-filter: blur(28px) saturate(170%);
        transition: transform .18s cubic-bezier(.2, .8, .2, 1), background .18s, box-shadow .18s;
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.mu-menubar-brand, .ds-search-btn, .ds-icon-btn, .ds-chip-btn, .topbar-locale-form):hover {
        background: linear-gradient(180deg, rgba(255, 255, 255, .22), rgba(14, 16, 24, .26)) !important;
        box-shadow: 0 14px 34px rgba(0, 0, 0, .34), inset 0 1px 0 rgba(255, 255, 255, .5) !important; transform: translateY(-1px);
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

    {{-- Brand, breadcrumb, clock: the first child of each is its icon. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .mu-menubar-brand { padding: 0 4px; font-weight: 700; text-decoration: none; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-crumb { position: relative; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-crumb ol { margin: 0; padding: 0 6px 0 0; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-crumb::before,
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .mu-clock::before {
        content: ""; flex: none; width: 16px; height: 16px; background: #fff; -webkit-mask: var(--tp-glyph) center / contain no-repeat; mask: var(--tp-glyph) center / contain no-repeat;
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-crumb { --tp-glyph: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='black' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Ccircle cx='5' cy='19' r='2'/%3E%3Ccircle cx='19' cy='5' r='2'/%3E%3Cpath d='M7 19h6.5a3.5 3.5 0 0 0 0-7h-3a3.5 3.5 0 0 1 0-7H17'/%3E%3C/svg%3E"); }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .mu-clock { --tp-glyph: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='black' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Ccircle cx='12' cy='12' r='9'/%3E%3Cpath d='M12 7v5l3 2'/%3E%3C/svg%3E"); position: relative; padding: 0 8px; order: 0; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .mu-clock__dot { position: absolute; left: 21px; top: 6px; width: 7px; height: 7px; box-shadow: 0 0 0 1.5px rgba(20, 22, 30, .8), 0 0 8px #34d399; animation: none; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .mu-clock time { margin-right: 6px; }

    {{-- The search button and its Ctrl K hint are one control. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-search-btn { min-width: 0; justify-content: flex-start; flex: none; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-search-btn > span { flex: 1; text-align: left; overflow: hidden; text-overflow: ellipsis; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-search-btn kbd { margin-left: auto; background: rgba(255, 255, 255, .16); border: 0; border-radius: 999px; padding: 3px 7px; color: #fff; text-shadow: none; }

    {{-- Globe, select and chevron are one control: the select blends into the form capsule. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .topbar-locale-form label { margin: 0; flex-wrap: nowrap; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .topbar-locale-form svg { color: #fff !important; flex: none; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .topbar-locale-form .ds-select {
        background-color: transparent !important; border: 0 !important; box-shadow: none !important; color: #fff; height: 30px; min-height: 30px; padding-left: 2px; text-shadow: inherit;
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .topbar-locale-form .ds-select option { color: #111; text-shadow: none; }
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-chip-btn > span { margin-right: 6px; }

    {{-- Wide screens: every piece rests as an icon only and opens on hover or keyboard focus (the text stays in the page). --}}
    @media (min-width: 1024px) {
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.mu-menubar-brand, .ds-crumb, .mu-clock, .ds-chip-btn, .topbar-locale-form) {
            width: auto; max-width: 34px; overflow: hidden; flex: none; justify-content: flex-start;
            transition: max-width .22s ease .1s, transform .18s cubic-bezier(.2, .8, .2, 1), background .18s, box-shadow .18s;
        }
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-search-btn {
            width: 34px; overflow: hidden;
            transition: width .22s ease .1s, transform .18s cubic-bezier(.2, .8, .2, 1), background .18s, box-shadow .18s;
        }
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.mu-menubar-brand, .ds-chip-btn, .ds-search-btn):is(:hover, :focus-visible),
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.ds-crumb, .mu-clock, .topbar-locale-form):is(:hover, :focus-within) { transition-delay: 0s, 0s, 0s, 0s; }
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.mu-menubar-brand, .ds-chip-btn):is(:hover, :focus-visible) { max-width: 260px; transition: max-width .4s cubic-bezier(.34, 1.56, .64, 1), transform .18s cubic-bezier(.2, .8, .2, 1), background .18s, box-shadow .18s; }
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-crumb:is(:hover, :focus-within) { max-width: 460px; transition: max-width .4s cubic-bezier(.34, 1.56, .64, 1), transform .18s, background .18s, box-shadow .18s; }
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar .mu-clock:is(:hover, :focus-within) { max-width: 240px; transition: max-width .4s cubic-bezier(.34, 1.56, .64, 1), transform .18s, background .18s, box-shadow .18s; }
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar .topbar-locale-form:is(:hover, :focus-within) { max-width: 240px; transition: max-width .4s cubic-bezier(.34, 1.56, .64, 1), transform .18s, background .18s, box-shadow .18s; }
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-search-btn:is(:hover, :focus-visible) { width: clamp(230px, 21vw, 400px); transition: width .4s cubic-bezier(.34, 1.56, .64, 1), transform .18s cubic-bezier(.2, .8, .2, 1), background .18s, box-shadow .18s; }
        @media (max-width: 1400px) { html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-search-btn:is(:hover, :focus-visible) { width: clamp(220px, 20vw, 300px); } }

        {{-- Labels: out of sight at rest, slide and fade in when the piece opens. --}}
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.mu-menubar-brand, .ds-chip-btn, .ds-search-btn) > :not(:first-child),
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar .ds-crumb > ol,
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar .mu-clock time,
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar .topbar-locale-form .ds-select { opacity: 0; transform: translateX(-8px); transition: opacity .12s ease, transform .12s ease; }
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.mu-menubar-brand, .ds-chip-btn, .ds-search-btn):is(:hover, :focus-visible) > :not(:first-child),
        html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.ds-crumb, .mu-clock, .topbar-locale-form):is(:hover, :focus-within) :is(ol, time, .ds-select) { opacity: 1; transform: none; transition: opacity .3s ease .1s, transform .4s cubic-bezier(.2, .8, .2, 1) .1s; }
    }

    {{-- Pieces that are not buttons do not lift. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-topbar :is(.ds-crumb, .mu-clock) { box-shadow: 0 10px 30px rgba(0, 0, 0, .30), inset 0 1px 0 rgba(255, 255, 255, .35) !important; }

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
