{{--
    Modern view: the page stands straight on the wallpaper. No window frame (the dark glass box around the page), no title bar
    (with its text size and full-width buttons), no command bar at the foot (the quick search stays in the top bar), and no empty
    space under the content: the page is as tall as what it shows. The cards keep their own glass; headings and text that sit
    directly on the wallpaper get a soft shadow so they read on bright pictures. Loaded last, so it overrides the window rules.
--}}
<style>
    html[data-ui="modern"] body.admin-layout-shell .mu-only.mu-titlebar,
    html[data-ui="modern"] body.admin-layout-shell .mu-only.mu-commandbar { display: none !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-main::before,
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app] .ds-main::before { display: none !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-main { min-height: 0; margin-top: 50px; margin-right: 22px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page { zoom: 1; padding: 6px 2px 28px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page-header { border-bottom-color: transparent; }
    {{-- Without the window, every block of the page floats as its own piece of dark glass (the darkness the window gave). --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page > :not(script):not(style):not(template):not(input[type="hidden"]):not(.ds-alert):not(.mu-same-as-card) {
        background-color: rgba(14, 16, 22, .68) !important; border-radius: 18px;
        box-shadow: 0 18px 50px rgba(0, 0, 0, .32), inset 0 1px 0 rgba(255, 255, 255, .10);
        backdrop-filter: blur(26px) saturate(150%); -webkit-backdrop-filter: blur(26px) saturate(150%);
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-page > .ds-page-header { padding: 14px 18px; }
    {{-- Each app's home screen (the desks) gets the same darkness. --}}
    html[data-ui="modern"] body.admin-layout-shell .mu-only[class*="mu-desk"] { background-color: rgba(14, 16, 22, .68) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page > :is(.ds-page-header, h1, h2, h3, p),
    html[data-ui="modern"] body.admin-layout-shell .ds-page > div > :is(h1, h2, h3, p) { text-shadow: 0 1px 3px rgba(0, 0, 0, .7), 0 0 22px rgba(0, 0, 0, .45); }
    @media (max-width: 1023px) {
        html[data-ui="modern"] body.admin-layout-shell .ds-main { margin: 48px 6px 6px; }
        html[data-ui="modern"] body.admin-layout-shell .ds-page { padding: 4px 4px 18px; }
    }
</style>
