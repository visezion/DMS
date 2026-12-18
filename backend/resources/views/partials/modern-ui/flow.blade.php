{{--
    Modern view flow: every app opens with its own entrance, and moving around feels like one connected place.
    - The new page's app picks the entrance (devices power on, protection opens like a vault, software fans out, ...).
    - Moving inside one app slides the page sideways in menu order; going to another app comes from below (further down the
      dock) or from above (further up the dock).
    - The dock highlight, the menu card's selected row, the selected tab and the window title glide between pages.
    The script below only chooses the style (data-mu-vt, --mu-vx, --mu-vy on the root); browsers without cross-page view
    transitions simply keep the shared page change in partials/modern-ui/motion. Everything is off with "reduce motion".
--}}
<style>
    {{-- Shared elements that glide: the menu card's selected row and the selected tab (the dock and window title are named in modern-ui). --}}
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__list > li > a.mu-groupmenu__item.is-active { view-transition-name: mu-card-active; }
    html[data-ui="modern"] body.admin-layout-shell [data-mu-vtn="tab"] { view-transition-name: mu-tab-active; }
    ::view-transition-group(mu-card-active), ::view-transition-group(mu-tab-active) { animation-duration: .4s; animation-timing-function: cubic-bezier(.34, 1.3, .5, 1); }
    ::view-transition-group(mu-dock-active) { animation-duration: .42s; animation-timing-function: cubic-bezier(.34, 1.3, .5, 1); }
    ::view-transition-group(mu-page) { animation: none; }

    {{-- The old page leaves: upwards or downwards when the app changes, sideways inside one app. --}}
    html[data-ui="modern"][data-mu-vt]::view-transition-old(mu-page) { animation: mu-vt-out-app .24s cubic-bezier(.5, 0, .75, 0) both; }
    html[data-ui="modern"][data-mu-vt="page"]::view-transition-old(mu-page) { animation: mu-vt-out-side .22s cubic-bezier(.5, 0, .75, 0) both; }
    @keyframes mu-vt-out-app { to { opacity: 0; transform: translateY(calc(var(--mu-vy, 1) * -28px)) scale(.97); filter: blur(8px); } }
    @keyframes mu-vt-out-side { to { opacity: 0; transform: translateX(calc(var(--mu-vx, 1) * -64px)) scale(.985); filter: blur(6px); } }

    {{-- Inside one app: the new page slides in from the side the menu says (next page from the right, earlier page from the left). --}}
    html[data-ui="modern"][data-mu-vt="page"]::view-transition-new(mu-page) { animation: mu-vt-in-side .46s cubic-bezier(.16, 1, .3, 1) .04s both; }
    @keyframes mu-vt-in-side { from { opacity: 0; transform: translateX(calc(var(--mu-vx, 1) * 84px)) scale(.985); filter: blur(10px); } 60% { filter: blur(0); } }

    {{-- One entrance per app. --}}
    html[data-ui="modern"][data-mu-vt="home"]::view-transition-new(mu-page) { animation: mu-vt-zoom .6s cubic-bezier(.16, 1, .3, 1) .03s both; }
    html[data-ui="modern"][data-mu-vt="devices"]::view-transition-new(mu-page) { animation: mu-vt-wall .55s cubic-bezier(.22, 1, .36, 1) .03s both; }
    html[data-ui="modern"][data-mu-vt="protection"]::view-transition-new(mu-page) { animation: mu-vt-iris .7s cubic-bezier(.65, 0, .2, 1) .02s both; }
    html[data-ui="modern"][data-mu-vt="software"]::view-transition-new(mu-page) { animation: mu-vt-fan .6s cubic-bezier(.2, 1.1, .3, 1) .03s both; }
    html[data-ui="modern"][data-mu-vt="security"]::view-transition-new(mu-page) { animation: mu-vt-radar .75s linear .02s both; -webkit-mask-image: conic-gradient(from 0deg at 50% 45%, #000 var(--mu-sweep, 360deg), transparent calc(var(--mu-sweep, 360deg) + 1.5deg)); mask-image: conic-gradient(from 0deg at 50% 45%, #000 var(--mu-sweep, 360deg), transparent calc(var(--mu-sweep, 360deg) + 1.5deg)); }
    html[data-ui="modern"][data-mu-vt="automation"]::view-transition-new(mu-page) { animation: mu-vt-pipe .55s cubic-bezier(.25, 1, .3, 1) .02s both; }
    html[data-ui="modern"][data-mu-vt="people"]::view-transition-new(mu-page) { animation: mu-vt-panes .6s cubic-bezier(.16, 1, .3, 1) .03s both; }
    html[data-ui="modern"][data-mu-vt="rooms"]::view-transition-new(mu-page) { animation: mu-vt-drop .65s cubic-bezier(.34, 1.45, .6, 1) .03s both; }
    html[data-ui="modern"][data-mu-vt="records"]::view-transition-new(mu-page) { animation: mu-vt-unroll .65s cubic-bezier(.5, 0, .2, 1) .02s both; }
    html[data-ui="modern"][data-mu-vt="settings"]::view-transition-new(mu-page) { animation: mu-vt-calm .5s ease-out .03s both; }
    @keyframes mu-vt-zoom { from { opacity: 0; transform: scale(1.16); filter: blur(16px) brightness(1.3); } 55% { filter: blur(0) brightness(1.05); } }
    @keyframes mu-vt-wall { from { opacity: .2; clip-path: inset(0 0 0 100%); transform: translateX(calc(var(--mu-vy, 1) * 8px + 70px)); filter: brightness(2.4) saturate(.4); } 70% { filter: brightness(1.15); } to { clip-path: inset(0); } }
    @keyframes mu-vt-iris { from { opacity: .4; clip-path: circle(0% at 50% 45%); transform: scale(.94); filter: brightness(1.6); } 70% { filter: brightness(1.1); } to { clip-path: circle(80% at 50% 45%); } }
    @keyframes mu-vt-fan { from { opacity: 0; transform-origin: 50% 130%; transform: translateY(calc(var(--mu-vy, 1) * 70px)) rotate(calc(var(--mu-vy, 1) * 5deg)) scale(.92); filter: blur(8px); } 55% { filter: blur(0); } }
    @keyframes mu-vt-radar { from { --mu-sweep: 0deg; opacity: .5; filter: brightness(1.5) contrast(1.15); } to { --mu-sweep: 360deg; } }
    @keyframes mu-vt-pipe { from { opacity: .3; clip-path: inset(0 100% 0 0); transform: translateX(-90px) skewX(-7deg); filter: brightness(1.5); } 70% { filter: brightness(1.08); } to { clip-path: inset(0); } }
    @keyframes mu-vt-panes { from { opacity: 0; transform: translateX(110px); filter: blur(10px); } 50% { opacity: 1; } 78% { transform: translateX(-8px); filter: blur(0); } }
    @keyframes mu-vt-drop { from { opacity: 0; transform: translateY(-80px) scale(1.07) rotate(-1.2deg); filter: blur(6px); } 55% { opacity: 1; filter: blur(0); } }
    @keyframes mu-vt-unroll { from { opacity: .3; clip-path: inset(0 0 100% 0); transform: translateY(-26px); filter: sepia(.35) brightness(1.2); } to { clip-path: inset(0); } }
    @keyframes mu-vt-calm { from { opacity: 0; transform: scale(.965); } }

    {{-- Opening a page inside the app: the panels come in the app's own way too (the stagger delays stay from motion). --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="devices"] .ds-page > * { animation-name: mu-in-power; animation-timing-function: cubic-bezier(.22, 1, .36, 1); transform-origin: 50% 50%; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="protection"] .ds-page > * { animation-name: mu-in-iris; animation-duration: .8s; animation-timing-function: cubic-bezier(.65, 0, .2, 1); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="software"] .ds-page > * { animation-name: mu-in-fan; transform-origin: 50% 120%; animation-timing-function: cubic-bezier(.2, 1.1, .3, 1); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="security"] .ds-page > * { animation-name: mu-in-scan; animation-duration: .55s; animation-timing-function: steps(9, end); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="automation"] .ds-page > * { animation-name: mu-in-flow; animation-timing-function: cubic-bezier(.25, 1, .3, 1); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="people"] .ds-page > * { animation-name: mu-in-pane; animation-duration: .65s; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="rooms"] .ds-page > * { animation-name: mu-in-drop; animation-duration: .7s; animation-timing-function: cubic-bezier(.34, 1.45, .6, 1); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="records"] .ds-page > * { animation-name: mu-in-unroll; animation-duration: .75s; animation-timing-function: cubic-bezier(.5, 0, .2, 1); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="settings"] .ds-page > * { animation-name: mu-in-calm; animation-duration: .5s; animation-timing-function: ease-out; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="devices"] .ds-page :is(.ds-stats, .ov-row, .mu-desk__center, .mu-desk__right, .mu-desk__tiles, [class*="grid-cols"]) > * { animation-name: mu-in-power; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="software"] .ds-page :is(.ds-stats, .ov-row, .mu-desk__center, .mu-desk__right, .mu-desk__tiles, [class*="grid-cols"]) > * { animation-name: mu-in-fan; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="rooms"] .ds-page :is(.ds-stats, .ov-row, .mu-desk__center, .mu-desk__right, .mu-desk__tiles, [class*="grid-cols"]) > * { animation-name: mu-in-drop; animation-timing-function: cubic-bezier(.34, 1.45, .6, 1); }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="people"] .ds-page :is(.ds-stats, .ov-row, .mu-desk__center, .mu-desk__right, .mu-desk__tiles, [class*="grid-cols"]) > * { animation-name: mu-in-pane; }
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="automation"] .ds-page :is(.ds-stats, .ov-row, .mu-desk__center, .mu-desk__right, .mu-desk__tiles, [class*="grid-cols"]) > * { animation-name: mu-in-flow; }
    @keyframes mu-in-power { 0% { opacity: 0; transform: scaleY(.04) scaleX(.9); filter: brightness(3.2); } 45% { opacity: 1; transform: scaleY(1.02); filter: brightness(1.6); } 100% { transform: none; filter: none; } }
    @keyframes mu-in-iris { 0% { opacity: 0; clip-path: circle(0% at 50% 50%); transform: scale(.94); } 100% { opacity: 1; clip-path: circle(100% at 50% 50%); } }
    @keyframes mu-in-fan { 0% { opacity: 0; transform: translateY(46px) rotate(-4deg) scale(.92); filter: blur(6px); } 100% { opacity: 1; transform: none; filter: none; } }
    @keyframes mu-in-scan { 0% { opacity: 0; filter: brightness(2.2); } 30% { opacity: .85; } 55% { opacity: .3; } 100% { opacity: 1; filter: none; } }
    @keyframes mu-in-flow { 0% { opacity: 0; transform: translateX(-70px) skewX(-6deg); clip-path: inset(0 100% 0 0); } 100% { opacity: 1; transform: none; clip-path: inset(0 0 0 0); } }
    @keyframes mu-in-pane { 0% { opacity: 0; transform: translateX(60px); filter: blur(8px); } 100% { opacity: 1; transform: none; filter: none; } }
    @keyframes mu-in-drop { 0% { opacity: 0; transform: translateY(-54px) scale(1.07) rotate(-1deg); } 100% { opacity: 1; transform: none; } }
    @keyframes mu-in-unroll { 0% { opacity: .2; clip-path: inset(0 0 100% 0); transform: translateY(-16px); } 100% { opacity: 1; clip-path: inset(0 0 0 0); transform: none; } }
    @keyframes mu-in-calm { 0% { opacity: 0; transform: scale(.985); } 100% { opacity: 1; transform: none; } }

    @media (prefers-reduced-motion: reduce) {
        ::view-transition-group(*), ::view-transition-old(*), ::view-transition-new(*) { animation: none !important; }
    }
</style>
<script>
    (function () {
        if (window.__muFlow) return;
        window.__muFlow = true;
        var root = document.documentElement;
        var ORDER = ['home', 'devices', 'protection', 'software', 'security', 'automation', 'people', 'rooms', 'records', 'settings'];
        var STATE = 'mu.flow', TO = 'mu.flowTo';
        var reduced = function () { return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches; };
        var on = function () { return root.getAttribute('data-ui') === 'modern' && !reduced(); };
        var read = function (key) { try { return JSON.parse(sessionStorage.getItem(key) || 'null'); } catch (e) { return null; } };
        var write = function (key, value) { try { sessionStorage.setItem(key, JSON.stringify(value)); } catch (e) { /* storage may be off */ } };
        // The sweep angle of the security radar is a real angle so it can be animated (not available everywhere).
        var radar = false;
        try { if (window.CSS && CSS.registerProperty) { CSS.registerProperty({ name: '--mu-sweep', syntax: '<angle>', inherits: true, initialValue: '360deg' }); radar = true; } } catch (e) { radar = !!(window.CSS && CSS.supports && CSS.supports('syntax', '<angle>')); }

        var cardIndex = function () {
            var items = document.querySelectorAll('.mu-groupmenu a.mu-groupmenu__item');
            for (var i = 0; i < items.length; i++) { if (items[i].classList.contains('is-active')) return i; }
            return null;
        };
        var here = function () {
            var body = document.body;
            return { app: body ? body.getAttribute('data-mu-app') : null, idx: cardIndex(), path: location.pathname };
        };

        // Choose the style for the page that is opening, from where we came from.
        var decided = false;
        var decide = function () {
            decided = true;
            var now = here();
            var prev = read(STATE);
            var to = read(TO);
            if (now.idx === null && to && to.path === now.path) now.idx = to.idx;
            var style = now.app || 'settings';
            var vx = 1, vy = 1;
            if (prev && prev.app && now.app && prev.app === now.app && prev.path !== now.path) {
                style = 'page';
                if (prev.idx !== null && now.idx !== null && prev.idx !== undefined) vx = now.idx >= prev.idx ? 1 : -1;
            } else if (prev && prev.app && now.app && prev.app !== now.app) {
                vy = ORDER.indexOf(now.app) >= ORDER.indexOf(prev.app) ? 1 : -1;
                vx = vy;
            } else if (prev && prev.path === now.path) {
                style = 'settings';
            }
            if (style === 'security' && !radar) style = 'protection';
            if (ORDER.indexOf(style) < 0 && style !== 'page') style = 'settings';
            if (on()) {
                root.setAttribute('data-mu-vt', style);
                root.style.setProperty('--mu-vx', String(vx));
                root.style.setProperty('--mu-vy', String(vy));
                tagTab();
            }
            write(STATE, now);
        };

        // Exactly one selected tab carries the shared name, so it glides to its place on the next page.
        var tagTab = function () {
            var old = document.querySelector('[data-mu-vtn="tab"]');
            if (old) old.removeAttribute('data-mu-vtn');
            var tabs = document.querySelectorAll('.ds-page a.ds-tab.is-active');
            for (var i = 0; i < tabs.length; i++) {
                if (tabs[i].closest('.ds-card, [role="dialog"], dialog, details, .mu-appnav')) continue;
                tabs[i].setAttribute('data-mu-vtn', 'tab');
                return;
            }
        };

        window.addEventListener('pagereveal', function () { if (!decided) decide(); });
        window.addEventListener('pageswap', function () { if (on()) tagTab(); });
        // Where the click is going, for browsers or moments where the new page's menu is not read yet.
        document.addEventListener('click', function (e) {
            var link = e.target && e.target.closest ? e.target.closest('.mu-groupmenu a.mu-groupmenu__item[href]') : null;
            if (!link) return;
            var items = document.querySelectorAll('.mu-groupmenu a.mu-groupmenu__item');
            write(TO, { path: link.pathname, idx: Array.prototype.indexOf.call(items, link) });
        }, true);
        // Remember this page for the next move (also when the browser has no page reveal event).
        var remember = function () { if (!decided) decide(); write(STATE, here()); };
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', remember); else remember();
    })();
</script>
