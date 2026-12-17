{{--
    Modern view: every menu group is its own app on the desktop. Each app has its own color, its own window tint, its own
    header and its own menu place (the page's section menu, moved into .mu-appnav by the layout script):

      home        Overview          centered greeting, no app menu
      devices     Devices           toolbar tabs across the top of the window
      protection  Protection        a segmented switch centered at the top
      software    Software          an icon rail with labels on the left and a large centered title (app store)
      security    Security          the menu on the right, console style headings
      automation  Automation        a floating tab bar at the bottom of the window
      people      People/support    a mail-app sidebar with roomy rows
      rooms       Rooms/network     a sidebar of tiles
      records     Records/help      a library: serif headings, warm paper tint
      settings    Settings          system settings: colored icon squares, neutral glass

    Pages, forms and permissions are the same in every app; only the drawing differs. Rules only; every selector starts with
    html[data-ui="modern"] body.admin-layout-shell.
--}}
<style>
    {{-- ---- The app's color, shared by its window, its menu and the dock highlight ------------------------------------- --}}
    html[data-ui="modern"] body.admin-layout-shell { --acc: 94, 234, 212; --acc-on: #04201c; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="devices"] { --acc: 56, 189, 248; --acc-on: #04161f; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="protection"] { --acc: 52, 211, 153; --acc-on: #03190f; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="software"] { --acc: 167, 139, 250; --acc-on: #ffffff; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="security"] { --acc: 251, 113, 133; --acc-on: #2a0710; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="automation"] { --acc: 251, 191, 36; --acc-on: #261a02; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="people"] { --acc: 125, 211, 252; --acc-on: #04161f; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="rooms"] { --acc: 129, 140, 248; --acc-on: #ffffff; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="records"] { --acc: 232, 196, 140; --acc-on: #2a1d08; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] { --acc: 148, 180, 214; --acc-on: #0b1624; }
    html[data-ui="modern"] body.admin-layout-shell {
        --mu-teal: rgb(var(--acc)); --mu-teal-soft: rgba(var(--acc), .14); --mu-teal-line: rgba(var(--acc), .42);
        --ds-accent: rgb(var(--acc)); --ds-accent-strong: rgb(var(--acc)); --ds-accent-text: rgb(var(--acc)); --ds-accent-soft: rgba(var(--acc), .14);
        --ds-focus: rgb(var(--acc)); --ds-on-accent: var(--acc-on);
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-btn--primary { background: rgb(var(--acc)); border-color: rgb(var(--acc)); color: var(--acc-on); box-shadow: 0 0 24px rgba(var(--acc), .28), inset 0 1px 0 rgba(255, 255, 255, .3); }
    html[data-ui="modern"] body.admin-layout-shell .ds-btn--primary:hover { box-shadow: 0 0 32px rgba(var(--acc), .42), inset 0 1px 0 rgba(255, 255, 255, .3); }
    {{-- The window carries a faint wash of its app's color. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-main::before { background: linear-gradient(160deg, rgba(var(--acc), .10), rgba(var(--acc), 0) 42%), var(--mu-glass-fill); }
    html[data-ui="modern"] body.admin-layout-shell .mu-appicon {
        display: inline-grid; place-items: center; width: 22px; height: 22px; border-radius: 7px; flex: none;
        background: linear-gradient(145deg, rgba(var(--acc), .95), rgba(var(--acc), .55)); color: var(--acc-on); box-shadow: 0 0 12px rgba(var(--acc), .35);
    }
    html[data-ui="modern"] body.admin-layout-shell .mu-appicon .ds-icon { color: inherit !important; }
    html[data-ui="modern"] body.admin-layout-shell .mu-titlebar__appname { font-weight: 700; color: #fff; }
    html[data-ui="modern"] body.admin-layout-shell .mu-titlebar__appname::after { content: "\203A"; margin: 0 8px; color: #64748b; font-weight: 400; }
    html[data-ui="modern"] body.admin-layout-shell .mu-titlebar__title > span:last-child { color: #cbd5e1; }
    {{-- Highlights follow the app color: dock, app menu, header ring, section icons. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-sidebar :is(.ds-nav-link.is-active, .ds-nav-link[aria-current="page"], .ds-nav-group.has-active > .ds-nav-summary) { background: rgba(var(--acc), .16); border-color: rgba(var(--acc), .45); color: #fff; box-shadow: 0 0 18px rgba(var(--acc), .2); }
    html[data-ui="modern"] body.admin-layout-shell .ds-sidebar :is(.ds-nav-link.is-active, .ds-nav-group.has-active > .ds-nav-summary) > .ds-icon:first-child { color: rgb(var(--acc)); filter: drop-shadow(0 0 6px rgba(var(--acc), .7)); }
    html[data-ui="modern"] body.admin-layout-shell .mu-appnav .ds-tab.is-active { background: rgba(var(--acc), .15); border-color: rgba(var(--acc), .42); color: #fff; }
    html[data-ui="modern"] body.admin-layout-shell .mu-appnav .ds-tab.is-active .ds-icon { color: rgb(var(--acc)); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page-header__icon { background: radial-gradient(circle at 50% 35%, rgba(var(--acc), .32), rgba(0, 0, 0, .5) 70%); color: rgb(var(--acc)); box-shadow: 0 0 22px rgba(var(--acc), .3), inset 0 0 0 1px rgba(var(--acc), .55); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page-header__icon .ds-icon { filter: drop-shadow(0 0 6px rgba(var(--acc), .8)); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page-header__icon::after { border-color: rgba(var(--acc), .5); background: radial-gradient(circle at 50% 2px, rgb(var(--acc)) 0 2.2px, rgba(var(--acc), 0) 3px); }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-card__title, .ds-stat__label) > .ds-icon { color: rgb(var(--acc)); filter: drop-shadow(0 0 6px rgba(var(--acc), .5)); }
    html[data-ui="modern"] body.admin-layout-shell .ds-stat__value { text-shadow: 0 0 18px rgba(var(--acc), .22); }
    html[data-ui="modern"] body.admin-layout-shell :is(input, select, textarea):focus { border-color: rgb(var(--acc)) !important; box-shadow: 0 0 0 3px rgba(var(--acc), .2) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page tbody tr:hover > td { background: rgba(var(--acc), .07) !important; }

    {{-- ---- Header styles ---------------------------------------------------------------------------------------------- --}}
    {{-- Centered: Home, Protection and Software open with a large title in the middle, like a launcher. --}}
    html[data-ui="modern"] body.admin-layout-shell:is([data-mu-app="home"], [data-mu-app="protection"], [data-mu-app="software"]) .ds-page-header {
        flex-direction: column; align-items: center; text-align: center; padding: 22px 0 22px; gap: 14px;
    }
    html[data-ui="modern"] body.admin-layout-shell:is([data-mu-app="home"], [data-mu-app="protection"], [data-mu-app="software"]) .ds-page-header__main { flex-direction: column; flex: none; gap: 14px; }
    html[data-ui="modern"] body.admin-layout-shell:is([data-mu-app="home"], [data-mu-app="protection"], [data-mu-app="software"]) .ds-page-header__descrow { justify-content: center; }
    html[data-ui="modern"] body.admin-layout-shell:is([data-mu-app="home"], [data-mu-app="protection"], [data-mu-app="software"]) .ds-page-header__actions { justify-content: center; }
    html[data-ui="modern"] body.admin-layout-shell:is([data-mu-app="home"], [data-mu-app="protection"], [data-mu-app="software"]) .ds-page-header h1 { font-size: 2.3rem; font-weight: 650; letter-spacing: -.02em; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="software"] .ds-page-header h1 { font-size: 2.7rem; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="software"] .ds-page-header__icon { display: none; }
    {{-- Security: a console. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="security"] .ds-page-header h1 { font-family: var(--mu-mono); font-size: 1.3rem; font-weight: 600; letter-spacing: 0; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="security"] .ds-page-header h1::before { content: "\203A "; color: rgb(var(--acc)); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="security"] :is(.ds-card__title, .ds-page h2) { font-family: var(--mu-mono); font-size: 13.5px; letter-spacing: .02em; }
    {{-- Records: a library. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="records"] :is(.ds-page-header h1, .ds-card__title, .ds-page h2) { font-family: Georgia, "Times New Roman", "Noto Serif", serif; letter-spacing: 0; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="records"] .ds-page-header h1 { font-size: 2rem; font-weight: 500; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="records"] .ds-page-header__desc { font-style: italic; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="records"] .ds-main::before { background: linear-gradient(170deg, rgba(120, 84, 40, .20), rgba(40, 28, 14, .10) 50%), var(--mu-glass-fill); }
    {{-- Settings: quiet system settings, no orbit, neutral glass. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .ds-page-header__icon { border-radius: 12px; background: linear-gradient(145deg, #8a9bb0, #4b5b70); color: #fff; box-shadow: 0 6px 16px rgba(0, 0, 0, .35); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .ds-page-header__icon::after { display: none; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .ds-page-header h1 { font-size: 1.35rem; }
    {{-- Automation: a bold header with a large number feel. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="automation"] .ds-page-header h1 { font-size: 1.8rem; font-weight: 800; letter-spacing: -.02em; }

    {{-- ---- Menu places (wide screens; the layout script builds .mu-appbody > .mu-appnav + .ds-page) --------------------- --}}
    {{-- Devices: toolbar tabs across the top of the window. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="devices"] .mu-appbody,
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="protection"] .mu-appbody,
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="automation"] .mu-appbody { display: flex; flex-direction: column; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="devices"] .mu-appnav {
        position: sticky; top: 80px; z-index: 20; max-height: none; overflow: visible; padding: 0 18px; border-right: 0; border-bottom: 1px solid rgba(255, 255, 255, .09);
        background: rgba(12, 12, 16, .55); backdrop-filter: blur(16px); -webkit-backdrop-filter: blur(16px);
    }
    html[data-ui="modern"] body.admin-layout-shell:is([data-mu-app="devices"], [data-mu-app="protection"]) .mu-appnav { align-self: stretch; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="devices"] .mu-appnav__title { display: none; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="devices"] .mu-appnav .ds-tabs { flex-direction: row; gap: 4px; padding: 0 !important; background: none !important; border: 0 !important; box-shadow: none !important; overflow-x: auto; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="devices"] .mu-appnav .ds-tab { width: auto; padding: 12px 12px 10px; border-radius: 0; border: 0; border-bottom: 2px solid transparent; background: none; white-space: nowrap; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="devices"] .mu-appnav .ds-tab.is-active { background: none; border-bottom-color: rgb(var(--acc)); }

    {{-- Protection: a segmented switch centered at the top. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="protection"] .mu-appnav { position: static; max-height: none; overflow: visible; padding: 18px 18px 0; border-right: 0; display: flex; flex-direction: column; align-items: center; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="protection"] .mu-appnav__title { display: none; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="protection"] .mu-appnav .ds-tabs { flex-direction: row; gap: 2px; padding: 4px !important; border-radius: 999px; background: rgba(0, 0, 0, .38) !important; border: 1px solid rgba(255, 255, 255, .12) !important; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="protection"] .mu-appnav .ds-tab { width: auto; padding: 7px 16px; border-radius: 999px; white-space: nowrap; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="protection"] .mu-appnav .ds-tab.is-active { background: rgb(var(--acc)); border-color: rgb(var(--acc)); color: var(--acc-on); box-shadow: 0 0 18px rgba(var(--acc), .35); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="protection"] .mu-appnav .ds-tab.is-active .ds-icon { color: inherit; }

    {{-- Software: an icon rail with labels, like an app store. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="software"] .mu-appbody { grid-template-columns: 96px minmax(0, 1fr); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="software"] .mu-appnav { padding: 18px 8px; background: rgba(0, 0, 0, .16); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="software"] .mu-appnav__title { display: none; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="software"] .mu-appnav .ds-tabs { gap: 8px; align-items: center; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="software"] .mu-appnav .ds-tab { flex-direction: column; gap: 6px; width: 80px; padding: 10px 4px; font-size: 11px; text-align: center; line-height: 1.2; border-radius: 14px; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="software"] .mu-appnav .ds-tab .ds-icon { width: 22px; height: 22px; color: #cbd5e1; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="software"] .mu-appnav .ds-tab.is-active { background: rgba(var(--acc), .16); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="software"] :is(.ds-card, .ds-page .bg-white) { border-radius: 18px !important; }

    {{-- Security: the menu on the right. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="security"] .mu-appbody { grid-template-columns: minmax(0, 1fr) 220px; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="security"] .mu-appnav { order: 2; border-right: 0; border-left: 1px solid rgba(255, 255, 255, .08); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="security"] .mu-appbody > .ds-page { order: 1; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="security"] .mu-appnav .ds-tab { font-family: var(--mu-mono); font-size: 12.5px; border-radius: 6px; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="security"] .mu-appnav .ds-tab.is-active { box-shadow: inset 3px 0 0 rgb(var(--acc)); }

    {{-- Automation: a floating tab bar at the bottom of the window, above the search bar. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="automation"] .mu-appnav {
        order: 2; position: sticky; bottom: 72px; z-index: 23; align-self: center; max-height: none; overflow: visible; padding: 0; margin: 4px 0 6px; border-right: 0;
    }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="automation"] .mu-appbody > .ds-page { order: 1; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="automation"] .mu-appnav__title { display: none; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="automation"] .mu-appnav .ds-tabs {
        flex-direction: row; gap: 4px; padding: 6px !important; border-radius: 18px; background: rgba(14, 14, 18, .86) !important; border: 1px solid rgba(255, 255, 255, .16) !important;
        box-shadow: 0 16px 40px rgba(0, 0, 0, .5); backdrop-filter: blur(18px); -webkit-backdrop-filter: blur(18px);
    }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="automation"] .mu-appnav .ds-tab { width: auto; padding: 8px 14px; border-radius: 12px; white-space: nowrap; font-size: 13px; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="automation"] .mu-appnav .ds-tab.is-active { background: rgb(var(--acc)); color: var(--acc-on); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="automation"] .mu-appnav .ds-tab.is-active .ds-icon { color: inherit; }

    {{-- People and support: a mail-app sidebar with roomy rows. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="people"] .mu-appbody { grid-template-columns: 250px minmax(0, 1fr); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="people"] .mu-appnav { background: rgba(0, 0, 0, .18); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="people"] .mu-appnav .ds-tab { padding: 11px 12px; font-size: 14px; border-radius: 12px; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="people"] .mu-appnav .ds-tab .ds-icon { width: 18px; height: 18px; }

    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="people"] .mu-appnav .ds-tab::before { content: ""; flex: none; width: 8px; height: 8px; border-radius: 50%; background: rgba(var(--acc), .35); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="people"] .mu-appnav .ds-tab.is-active::before { background: rgb(var(--acc)); box-shadow: 0 0 10px rgba(var(--acc), .8); }

    {{-- Rooms and network: a row of big room-picker tiles across the top of the window. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="rooms"] .mu-appbody { display: flex; flex-direction: column; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="rooms"] .mu-appnav { position: static; align-self: stretch; max-height: none; overflow: visible; padding: 18px 26px 0; border-right: 0; background: none; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="rooms"] .mu-appnav__title { display: none; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="rooms"] .mu-appnav .ds-tabs { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="rooms"] .mu-appnav .ds-tab {
        width: auto; min-height: 64px; padding: 12px 16px; align-items: flex-end; border-radius: 16px; font-size: 14px; font-weight: 600;
        background: linear-gradient(150deg, rgba(var(--acc), .10), rgba(255, 255, 255, .03)); border: 1px solid rgba(255, 255, 255, .09);
    }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="rooms"] .mu-appnav .ds-tab.is-active { background: linear-gradient(150deg, rgba(var(--acc), .55), rgba(var(--acc), .18)); border-color: rgba(var(--acc), .7); color: #fff; box-shadow: 0 10px 28px rgba(var(--acc), .25); }

    {{-- Records and help: a library sidebar. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="records"] .mu-appnav .ds-tab { font-family: Georgia, "Times New Roman", "Noto Serif", serif; font-size: 14.5px; border-radius: 4px; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="records"] .mu-appnav .ds-tab.is-active { background: none; border-color: transparent; box-shadow: inset 2px 0 0 rgb(var(--acc)); color: rgb(var(--acc)); }

    {{-- Settings: system settings with colored icon squares. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .ds-main::before { background: linear-gradient(160deg, rgba(160, 170, 190, .08), rgba(0, 0, 0, 0) 40%), var(--mu-glass-fill); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .mu-appnav { background: rgba(0, 0, 0, .14); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .mu-appnav .ds-tab { padding: 6px 8px; border-radius: 8px; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .mu-appnav .ds-tab .ds-icon { box-sizing: content-box; padding: 4px; border-radius: 7px; color: #fff !important; background: #64748b; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .mu-appnav .ds-tab:nth-child(7n+1) .ds-icon { background: #3b82f6; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .mu-appnav .ds-tab:nth-child(7n+2) .ds-icon { background: #64748b; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .mu-appnav .ds-tab:nth-child(7n+3) .ds-icon { background: #10b981; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .mu-appnav .ds-tab:nth-child(7n+4) .ds-icon { background: #ec4899; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .mu-appnav .ds-tab:nth-child(7n+5) .ds-icon { background: #8b5cf6; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .mu-appnav .ds-tab:nth-child(7n+6) .ds-icon { background: #f59e0b; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .mu-appnav .ds-tab:nth-child(7n+7) .ds-icon { background: #ef4444; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .mu-appnav .ds-tab.is-active { background: rgba(var(--acc), .22); border-color: transparent; }
</style>
