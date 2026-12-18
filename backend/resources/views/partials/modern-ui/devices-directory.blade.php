{{-- Modern view fixes for the devices-directory pages. Rules only; every selector starts with html[data-ui="modern"] body.admin-layout-shell. --}}
<style>
    {{-- Device detail: page-level color tokens become glass so the panels match the Command Center windows. --}}
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell {
        --dd-border: rgba(255, 255, 255, .13);
        --dd-border-strong: rgba(255, 255, 255, .24);
        --dd-panel-bg: rgba(8, 8, 12, .62);
        --dd-panel-muted: rgba(255, 255, 255, .05);
        --dd-panel-hero-start: rgba(255, 255, 255, .08);
        --dd-panel-hero-mid: rgba(8, 8, 12, .62);
        --dd-panel-hero-end: rgba(8, 8, 12, .66);
        --dd-chip-bg: rgba(255, 255, 255, .07);
        --dd-chip-text: #e6edf5;
        --dd-subtle-text: #b8c2ce;
        --dd-code-bg: rgba(0, 0, 0, .55);
        --dd-shadow: var(--ds-shadow);
    }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell .device-detail-panel {
        border-radius: 22px; text-shadow: 0 1px 2px rgba(0, 0, 0, .45);
        backdrop-filter: var(--mu-glass-blur); -webkit-backdrop-filter: var(--mu-glass-blur);
    }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(.device-detail-subpanel, .device-detail-runtime-card, .device-detail-list-card) {
        border-radius: 16px; backdrop-filter: none;
    }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell .device-detail-code { color: #e6edf5 !important; }

    {{-- Devices list: status colors match the Command Center (online teal, offline gray, waiting amber, quarantined rose). --}}
    html[data-ui="modern"] body.admin-layout-shell .dc-card { border-radius: 18px; background: rgba(255, 255, 255, .04); border-color: rgba(255, 255, 255, .13); }
    html[data-ui="modern"] body.admin-layout-shell .dc-host a,
    html[data-ui="modern"] body.admin-layout-shell .dv-table .dv-host a { color: #f8fafc !important; }
    html[data-ui="modern"] body.admin-layout-shell .dc-host a:hover,
    html[data-ui="modern"] body.admin-layout-shell .dv-table .dv-host a:hover { color: #eef2f8 !important; }
    html[data-ui="modern"] body.admin-layout-shell .dc-os { fill: #fb7185; }
    html[data-ui="modern"] body.admin-layout-shell .dc-dot { background: #8a93a6; }
    html[data-ui="modern"] body.admin-layout-shell .dc-dot[data-tone="success"] { background: #5eead4; box-shadow: 0 0 8px rgba(94, 234, 212, .7); }
    html[data-ui="modern"] body.admin-layout-shell .dc-dot[data-tone="danger"] { background: #fb7185; box-shadow: 0 0 8px rgba(251, 113, 133, .6); }
    html[data-ui="modern"] body.admin-layout-shell .dc-dot[data-tone="info"] { background: #fbbf24; box-shadow: 0 0 8px rgba(251, 191, 36, .6); }
    html[data-ui="modern"] body.admin-layout-shell .dc-pill { background: rgba(255, 255, 255, .08); color: #d5dce6; border: 1px solid rgba(255, 255, 255, .2); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .14); }
    html[data-ui="modern"] body.admin-layout-shell .dc-pill[data-tone="success"] { background: rgba(255, 255, 255, .08); color: #b9f3d8; border-color: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] body.admin-layout-shell .dc-pill[data-tone="danger"] { background: rgba(255, 255, 255, .08); color: #ffc9d2; border-color: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] body.admin-layout-shell .dc-pill[data-tone="info"] { background: rgba(255, 255, 255, .08); color: #fde9a8; border-color: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] body.admin-layout-shell .dc-btn { background: rgba(255, 255, 255, .07); border: 1px solid rgba(255, 255, 255, .18); color: #eef2f6; }
    html[data-ui="modern"] body.admin-layout-shell .dc-btn--reenroll { background: rgba(255, 255, 255, .08); border-color: rgba(255, 255, 255, .22); color: #e4e4e7; }
    html[data-ui="modern"] body.admin-layout-shell .dc-btn--delete { background: rgba(255, 255, 255, .08); border-color: rgba(255, 255, 255, .22); color: #ffc9d2; }
    html[data-ui="modern"] body.admin-layout-shell .dc-btn--force { background: rgba(255, 255, 255, .12); border-color: rgba(255, 255, 255, .3); color: #e4e4e7; }
    html[data-ui="modern"] body.admin-layout-shell .dc-edit { background: rgba(0, 0, 0, .18); border-color: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] body.admin-layout-shell .dv-menu__list { background: var(--mu-solid); border-color: rgba(255, 255, 255, .16); }

    {{-- Live status chip in the device header (a script swaps its classes): online teal, offline gray, waiting amber. --}}
    html[data-ui="modern"] body.admin-layout-shell #device-status { border: 1px solid rgba(255, 255, 255, .2); background-color: rgba(255, 255, 255, .08) !important; color: #d5dce6 !important; }
    html[data-ui="modern"] body.admin-layout-shell #device-status.text-green-700 { background-color: rgba(255, 255, 255, .08) !important; color: #b9f3d8 !important; border-color: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] body.admin-layout-shell #device-status.text-amber-700 { background-color: rgba(255, 255, 255, .08) !important; color: #fde9a8 !important; border-color: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] body.admin-layout-shell #device-status[data-tone="danger"] { background-color: rgba(255, 255, 255, .08) !important; color: #ffc9d2 !important; border-color: rgba(255, 255, 255, .22); }

    {{-- Accent colors: the brand blue/indigo icons and links become the Command Center teal so they read on glass. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page .win-section-title svg { color: #eef2f8; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page a.underline:not([class*="ds-btn"]) { text-underline-offset: 3px; }
    html[data-ui="modern"] body.admin-layout-shell :is(.dk-content, .device-detail-shell) { --ds-accent-text: #eef2f8; --ds-accent-soft: rgba(232, 238, 246, .14); }
    html[data-ui="modern"] body.admin-layout-shell .dk-content a:not(.dk-start-card) { color: #eef2f8; }
    {{-- Docs table of contents sits straight on the wallpaper: give it a glass backing so the links stay readable. --}}
    html[data-ui="modern"] body.admin-layout-shell nav.dk-nav { background: var(--mu-panel-fill); border: 1px solid rgba(255, 255, 255, .13); border-radius: 18px; padding: 10px; }
    html[data-ui="modern"] body.admin-layout-shell .dk-content .ds-alert { border-radius: 16px; }
</style>
