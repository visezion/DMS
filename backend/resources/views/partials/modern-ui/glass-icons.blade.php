{{-- Modern view: icons as plain light glyphs on clear glass (visionOS style). No colored icon squares, accent gradients or colored glows behind icons.
     Status dots, charts, gauges, risk colors, the primary button and warning banners keep their color. Included last, so these rules win. --}}
<style>
    html[data-ui="modern"] body.admin-layout-shell {
        --mu-gi-fill: linear-gradient(160deg, rgba(255, 255, 255, .15), rgba(255, 255, 255, .05));
        --mu-gi-fill-on: linear-gradient(160deg, rgba(255, 255, 255, .30), rgba(255, 255, 255, .12));
        --mu-gi-edge: inset 0 1px 0 rgba(255, 255, 255, .42), inset 0 0 0 1px rgba(255, 255, 255, .16), 0 6px 18px rgba(0, 0, 0, .22);
        --mu-gi-edge-on: inset 0 1px 0 rgba(255, 255, 255, .7), inset 0 0 0 1px rgba(255, 255, 255, .34), 0 0 22px rgba(255, 255, 255, .22), 0 8px 22px rgba(0, 0, 0, .25);
    }

    {{-- Dock: clear frosted capsule, white glyphs. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-sidebar { text-shadow: 0 1px 3px rgba(0, 0, 0, .55); }
    html[data-ui="modern"] body.admin-layout-shell .ds-sidebar :is(.ds-nav-link, .ds-nav-summary, .mu-home) > .ds-icon:first-child { color: rgba(255, 255, 255, .92); }
    html[data-ui="modern"] body.admin-layout-shell .ds-sidebar :is(.ds-nav-link, .ds-nav-summary, .mu-home):hover { background: rgba(255, 255, 255, .16); border-color: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] body.admin-layout-shell .ds-sidebar :is(.ds-nav-link.is-active, .ds-nav-link[aria-current="page"], .ds-nav-group.has-active > .ds-nav-summary) { background: var(--mu-gi-fill-on); border-color: rgba(255, 255, 255, .4); border-top-color: rgba(255, 255, 255, .8); color: #fff; box-shadow: var(--mu-gi-edge-on); }
    html[data-ui="modern"] body.admin-layout-shell .ds-sidebar :is(.ds-nav-link.is-active, .ds-nav-group.has-active > .ds-nav-summary) > .ds-icon:first-child { color: #fff; filter: drop-shadow(0 0 5px rgba(255, 255, 255, .55)); }
    html[data-ui="modern"] body.admin-layout-shell .ds-sidebar .mu-home { background: rgba(255, 255, 255, .10); border-color: rgba(255, 255, 255, .22) !important; }
    html[data-ui="modern"] .mu-dock-tip { box-shadow: 0 10px 30px rgba(0, 0, 0, .45), 0 0 14px rgba(255, 255, 255, .10); background: rgba(40, 44, 54, .6); backdrop-filter: blur(20px); -webkit-backdrop-filter: blur(20px); }

    {{-- Window title bar app icon and page header icon: a clear glass disc with a white glyph. --}}
    html[data-ui="modern"] body.admin-layout-shell .mu-appicon { background: var(--mu-gi-fill); color: #fff; box-shadow: var(--mu-gi-edge); }
    html[data-ui="modern"] body.admin-layout-shell .mu-titlebar__title .ds-icon { color: rgba(255, 255, 255, .9); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page-header__icon,
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .ds-page-header__icon { background: var(--mu-gi-fill); color: #fff; box-shadow: var(--mu-gi-edge); backdrop-filter: blur(14px); -webkit-backdrop-filter: blur(14px); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page-header__icon .ds-icon { filter: none; color: #fff; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page-header__icon::after { border-color: rgba(255, 255, 255, .28); background: radial-gradient(circle at 50% 2px, rgba(255, 255, 255, .9) 0 2.2px, rgba(255, 255, 255, 0) 3px); }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-card__title, .ds-stat__label) > .ds-icon { color: rgba(255, 255, 255, .85); filter: none; }

    {{-- App section menu (tabs): white icons on the active glass tab. --}}
    html[data-ui="modern"] body.admin-layout-shell .mu-appnav .ds-tab.is-active .ds-icon { color: #fff; }
    html[data-ui="modern"] body.admin-layout-shell .mu-appnav .ds-tab.is-active { background: rgba(255, 255, 255, .16); border-color: rgba(255, 255, 255, .34); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="software"] .mu-appnav .ds-tab.is-active { background: rgba(255, 255, 255, .16); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="devices"] .mu-appnav .ds-tab.is-active { background: none; border-bottom-color: rgba(255, 255, 255, .85); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="rooms"] .mu-appnav .ds-tab { background: linear-gradient(150deg, rgba(255, 255, 255, .10), rgba(255, 255, 255, .03)); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="rooms"] .mu-appnav .ds-tab.is-active { background: var(--mu-gi-fill-on); border-color: rgba(255, 255, 255, .45); box-shadow: var(--mu-gi-edge-on); }

    {{-- Settings: the colored icon squares become clear glass squares. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .mu-appnav .ds-tab .ds-icon,
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .mu-appnav .ds-tab:is(:nth-child(7n+1), :nth-child(7n+2), :nth-child(7n+3), :nth-child(7n+4), :nth-child(7n+5), :nth-child(7n+6), :nth-child(7n+7)) .ds-icon { background: var(--mu-gi-fill); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .4), inset 0 0 0 1px rgba(255, 255, 255, .15); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .mu-appnav .ds-tab.is-active { background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] body.admin-layout-shell .mu-settings-icon { background: var(--mu-gi-fill-on); color: #fff; box-shadow: var(--mu-gi-edge-on); backdrop-filter: blur(12px); -webkit-backdrop-filter: blur(12px); }

    {{-- Desk home screens: head icons and glyphs. --}}
    html[data-ui="modern"] body.admin-layout-shell :is(.mu-devices-head__icon, .mu-rooms-head__icon, .mu-desk__hello-icon) { color: #fff; background: var(--mu-gi-fill); box-shadow: var(--mu-gi-edge); }
    html[data-ui="modern"] body.admin-layout-shell :is(.mu-protection-core, .mu-protection-panel h2, .mu-automation-stat, .mu-automation-node, .mu-automation-lane__t, .mu-software-search, .mu-rooms-empty__text) > .ds-icon,
    html[data-ui="modern"] body.admin-layout-shell :is(.mu-protection-panel h2, .mu-automation-stat) .ds-icon { color: rgba(255, 255, 255, .88); }
    html[data-ui="modern"] body.admin-layout-shell .mu-protection-core .ds-icon { color: #fff; filter: drop-shadow(0 0 6px rgba(255, 255, 255, .5)); }
    html[data-ui="modern"] body.admin-layout-shell .mu-automation-node:not(.is-approval):not(.is-live) .ds-icon,
    html[data-ui="modern"] body.admin-layout-shell .mu-automation-lane__t .ds-icon { color: rgba(255, 255, 255, .88); }
    html[data-ui="modern"] body.admin-layout-shell .mu-records-empty .ds-icon { color: rgba(255, 255, 255, .8); }
</style>
