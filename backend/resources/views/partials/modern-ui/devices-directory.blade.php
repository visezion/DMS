{{-- Modern view fixes for the devices-directory pages. Rules only; every selector starts with html[data-ui="modern"] body.admin-layout-shell. --}}
<style>
    {{-- Device detail: page-level color tokens become glass so the panels match the Command Center windows. --}}
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell {
        --dd-border: rgba(255, 255, 255, .13);
        --dd-border-strong: rgba(255, 255, 255, .24);
        --dd-panel-bg: rgba(8, 8, 12, .62);
        --dd-panel-muted: rgba(255, 255, 255, .05);
        --dd-panel-hero-start: rgba(94, 234, 212, .10);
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
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell .device-detail-code { color: #a7f3d0 !important; }

    {{-- Devices list: status colors match the Command Center (online teal, offline gray, waiting amber, quarantined rose). --}}
    html[data-ui="modern"] body.admin-layout-shell .dc-card { border-radius: 18px; background: rgba(255, 255, 255, .04); border-color: rgba(255, 255, 255, .13); }
    html[data-ui="modern"] body.admin-layout-shell .dc-host a,
    html[data-ui="modern"] body.admin-layout-shell .dv-table .dv-host a { color: #f8fafc !important; }
    html[data-ui="modern"] body.admin-layout-shell .dc-host a:hover,
    html[data-ui="modern"] body.admin-layout-shell .dv-table .dv-host a:hover { color: #5eead4 !important; }
    html[data-ui="modern"] body.admin-layout-shell .dc-os { fill: #fb7185; }
    html[data-ui="modern"] body.admin-layout-shell .dc-dot { background: #8a93a6; }
    html[data-ui="modern"] body.admin-layout-shell .dc-dot[data-tone="success"] { background: #5eead4; box-shadow: 0 0 8px rgba(94, 234, 212, .7); }
    html[data-ui="modern"] body.admin-layout-shell .dc-dot[data-tone="danger"] { background: #fb7185; box-shadow: 0 0 8px rgba(251, 113, 133, .6); }
    html[data-ui="modern"] body.admin-layout-shell .dc-dot[data-tone="info"] { background: #fbbf24; box-shadow: 0 0 8px rgba(251, 191, 36, .6); }
    html[data-ui="modern"] body.admin-layout-shell .dc-pill { background: rgba(138, 147, 166, .16); color: #c3cad6; border: 1px solid rgba(138, 147, 166, .35); }
    html[data-ui="modern"] body.admin-layout-shell .dc-pill[data-tone="success"] { background: rgba(94, 234, 212, .14); color: #5eead4; border-color: rgba(94, 234, 212, .4); }
    html[data-ui="modern"] body.admin-layout-shell .dc-pill[data-tone="danger"] { background: rgba(251, 113, 133, .14); color: #fda4af; border-color: rgba(251, 113, 133, .45); }
    html[data-ui="modern"] body.admin-layout-shell .dc-pill[data-tone="info"] { background: rgba(251, 191, 36, .14); color: #fbbf24; border-color: rgba(251, 191, 36, .42); }
    html[data-ui="modern"] body.admin-layout-shell .dc-btn { background: rgba(255, 255, 255, .07); border: 1px solid rgba(255, 255, 255, .18); color: #eef2f6; }
    html[data-ui="modern"] body.admin-layout-shell .dc-btn--reenroll { background: rgba(251, 191, 36, .14); border-color: rgba(251, 191, 36, .45); color: #fcd34d; }
    html[data-ui="modern"] body.admin-layout-shell .dc-btn--delete { background: rgba(251, 113, 133, .2); border-color: rgba(251, 113, 133, .6); color: #ffd1d8; }
    html[data-ui="modern"] body.admin-layout-shell .dc-btn--force { background: rgba(244, 63, 94, .26); border-color: rgba(251, 113, 133, .6); color: #ffe4e6; }
    html[data-ui="modern"] body.admin-layout-shell .dc-edit { background: rgba(0, 0, 0, .18); border-color: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] body.admin-layout-shell .dv-menu__list { background: var(--mu-solid); border-color: rgba(255, 255, 255, .16); }

    {{-- Live status chip in the device header (a script swaps its classes): online teal, offline gray, waiting amber. --}}
    html[data-ui="modern"] body.admin-layout-shell #device-status { border: 1px solid rgba(138, 147, 166, .4); background-color: rgba(138, 147, 166, .16) !important; color: #c3cad6 !important; }
    html[data-ui="modern"] body.admin-layout-shell #device-status.text-green-700 { background-color: rgba(94, 234, 212, .14) !important; color: #5eead4 !important; border-color: rgba(94, 234, 212, .4); }
    html[data-ui="modern"] body.admin-layout-shell #device-status.text-amber-700 { background-color: rgba(251, 191, 36, .14) !important; color: #fbbf24 !important; border-color: rgba(251, 191, 36, .42); }
    html[data-ui="modern"] body.admin-layout-shell #device-status[data-tone="danger"] { background-color: rgba(251, 113, 133, .14) !important; color: #fda4af !important; border-color: rgba(251, 113, 133, .45); }

    {{-- Accent colors: the brand blue/indigo icons and links become the Command Center teal so they read on glass. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page .win-section-title svg { color: #5eead4; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page a.underline:not([class*="ds-btn"]) { text-underline-offset: 3px; }
    html[data-ui="modern"] body.admin-layout-shell :is(.dk-content, .device-detail-shell) { --ds-accent-text: #5eead4; --ds-accent-soft: rgba(94, 234, 212, .14); }
    html[data-ui="modern"] body.admin-layout-shell .dk-content a:not(.dk-start-card) { color: #5eead4; }
    {{-- Docs table of contents sits straight on the wallpaper: give it a glass backing so the links stay readable. --}}
    html[data-ui="modern"] body.admin-layout-shell nav.dk-nav { background: rgba(8, 8, 12, .5); border: 1px solid rgba(255, 255, 255, .13); border-radius: 18px; padding: 10px; }
    html[data-ui="modern"] body.admin-layout-shell .dk-content .ds-alert { border-radius: 16px; }
</style>
