{{--
    Modern view: how the app's menu card (partials/modern-ui/group-menu) shows, as chosen in Settings > Branding
    (html[data-mu-menu], set by partials/theme-init for everyone):
      open  - the card is always open with names, counts and sub-pages (the default; the rules in group-menu);
      icons - a slim column of icons; each icon's name shows in a tip while it is pointed at (the dock's tip script);
      hover - the same slim column, which opens to the full card over the window while it is pointed at or focused.
    Desktop only (the card is hidden below 1024px). The dock's own mode is html[data-mu-dock] (partials/modern-ui).
--}}
<style>
    @media (min-width: 1024px) {
        {{-- Icons only, and hover while closed: a 64 px column. --}}
        html[data-ui="modern"]:is([data-mu-menu="icons"], [data-mu-menu="hover"]) body.admin-layout-shell .mu-only.mu-groupmenu {
            width: 64px; padding: 14px 8px 12px; overflow-x: hidden;
            transition: width .24s cubic-bezier(.4, 0, .2, 1) .1s, box-shadow .25s ease .1s;
        }
        html[data-ui="modern"]:is([data-mu-menu="icons"], [data-mu-menu="hover"]) body.admin-layout-shell:has(.mu-groupmenu) .ds-main { margin-left: 164px; }
        html[data-ui="modern"][data-mu-wide="1"]:is([data-mu-menu="icons"], [data-mu-menu="hover"]) body.admin-layout-shell:has(.mu-groupmenu) .ds-main { margin-left: 160px; }
        html[data-ui="modern"]:is([data-mu-menu="icons"], [data-mu-menu="hover"]) body.admin-layout-shell .mu-groupmenu__head { justify-content: center; margin: 0 0 12px; }
        html[data-ui="modern"]:is([data-mu-menu="icons"], [data-mu-menu="hover"]) body.admin-layout-shell .mu-groupmenu a.mu-groupmenu__item:is(:link, :visited) { justify-content: center; padding: 0; min-height: 44px; gap: 0; }
        html[data-ui="modern"]:is([data-mu-menu="icons"], [data-mu-menu="hover"]) body.admin-layout-shell .mu-groupmenu a.mu-groupmenu__item:is(:link, :visited):hover { transform: none; }
        html[data-ui="modern"]:is([data-mu-menu="icons"], [data-mu-menu="hover"]) body.admin-layout-shell .mu-groupmenu :is(.mu-groupmenu__head > span, .mu-groupmenu__label, .mu-groupmenu__count, .mu-groupmenu__tag, .mu-groupmenu__more > summary > span) {
            width: 0; flex: 0 0 0; opacity: 0; overflow: hidden; white-space: nowrap; transition: opacity .12s ease;
        }
        html[data-ui="modern"]:is([data-mu-menu="icons"], [data-mu-menu="hover"]) body.admin-layout-shell .mu-groupmenu .mu-groupmenu__sub { display: none; }
        html[data-ui="modern"]:is([data-mu-menu="icons"], [data-mu-menu="hover"]) body.admin-layout-shell .mu-groupmenu__more > summary { justify-content: center; padding: 6px 0; }

        {{-- Hover: the column opens to the full card over the window (the window does not move), names fading in one by one. --}}
        html[data-ui="modern"][data-mu-menu="hover"] body.admin-layout-shell .mu-only.mu-groupmenu:is(:hover, :focus-within) {
            width: 232px; padding: 16px 10px 12px; z-index: 46; backdrop-filter: blur(26px) saturate(1.35); -webkit-backdrop-filter: blur(26px) saturate(1.35);
            transition: width .42s cubic-bezier(.34, 1.56, .64, 1), box-shadow .3s ease;
            box-shadow: 0 34px 80px rgba(0, 0, 0, .5), inset 0 1px 0 rgba(255, 255, 255, .45);
        }
        html[data-ui="modern"][data-mu-menu="hover"] body.admin-layout-shell .mu-groupmenu:is(:hover, :focus-within) .mu-groupmenu__head { justify-content: flex-start; margin: 0 8px 12px; }
        html[data-ui="modern"][data-mu-menu="hover"] body.admin-layout-shell .mu-groupmenu:is(:hover, :focus-within) a.mu-groupmenu__item:is(:link, :visited) { justify-content: flex-start; padding: 0 12px; gap: 12px; min-height: 40px; }
        html[data-ui="modern"][data-mu-menu="hover"] body.admin-layout-shell .mu-groupmenu:is(:hover, :focus-within) :is(.mu-groupmenu__head > span, .mu-groupmenu__label, .mu-groupmenu__count, .mu-groupmenu__tag, .mu-groupmenu__more > summary > span) {
            width: auto; opacity: 1; transition: opacity .3s ease .14s;
        }
        html[data-ui="modern"][data-mu-menu="hover"] body.admin-layout-shell .mu-groupmenu:is(:hover, :focus-within) .mu-groupmenu__label { flex: 1 1 auto; }
        html[data-ui="modern"][data-mu-menu="hover"] body.admin-layout-shell .mu-groupmenu:is(:hover, :focus-within) :is(.mu-groupmenu__count, .mu-groupmenu__tag, .mu-groupmenu__head > span) { flex: none; }
        html[data-ui="modern"][data-mu-menu="hover"] body.admin-layout-shell .mu-groupmenu:is(:hover, :focus-within) .mu-groupmenu__sub { display: grid; }
        html[data-ui="modern"][data-mu-menu="hover"] body.admin-layout-shell .mu-groupmenu:is(:hover, :focus-within) .mu-groupmenu__more > summary { justify-content: space-between; padding: 6px 12px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] body.admin-layout-shell .mu-only.mu-groupmenu,
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu * { transition: none !important; }
    }
</style>
