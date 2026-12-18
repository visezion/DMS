{{--
    Modern view motion: every page of the desktop opens, closes and answers clicks with animation.
    - Page changes (cross-document view transitions): the old page sinks back and blurs, the new one flies in.
    - Opening a page: its panels rise one after another; grid tiles pop in; counters count up.
    - Clicks: a ring burst with sparks in the app's color where you clicked, and a springy press on the control.
    - Opening and closing: folds (details) unfold and fold back; dialogs and the quick search pop in.
    Everything is off with "reduce motion" and nothing here runs in the classic view.
--}}
<style>
    {{-- Page changes --}}
    ::view-transition-group(mu-page) { animation-duration: .62s; animation-timing-function: cubic-bezier(.16, 1, .3, 1); }
    ::view-transition-old(mu-page) { animation: mu-page-out .26s cubic-bezier(.5, 0, .75, 0) both; }
    ::view-transition-new(mu-page) { animation: mu-page-in .62s cubic-bezier(.16, 1, .3, 1) .05s both; }
    @keyframes mu-page-out { to { opacity: 0; transform: perspective(1600px) translateX(-40px) translateZ(-160px) rotateY(6deg); filter: blur(12px) brightness(1.3); } }
    @keyframes mu-page-in {
        0% { opacity: 0; transform: perspective(1600px) translateX(70px) translateZ(140px) rotateY(-9deg); filter: blur(16px) saturate(1.8) brightness(1.5); }
        60% { filter: blur(0) saturate(1.15) brightness(1.08); }
        100% { opacity: 1; transform: none; filter: none; }
    }

    {{-- Opening a page: panels rise one after another, tiles inside grids pop in. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page > * { animation: mu-rise .7s cubic-bezier(.16, 1, .3, 1) backwards; }
    @for ($i = 2; $i <= 10; $i++)
    html[data-ui="modern"] body.admin-layout-shell .ds-page > :nth-child({{ $i }}) { animation-delay: {{ ($i - 1) * 60 }}ms; }
    @endfor
    @keyframes mu-rise { 0% { opacity: 0; transform: perspective(1200px) translateY(34px) rotateX(9deg) scale(.96); filter: blur(10px); } 65% { filter: blur(0); } }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(.ds-stats, .ov-row, .mu-desk__center, .mu-desk__right, .mu-desk__tiles, [class*="grid-cols"]) > * { animation: mu-pop .6s cubic-bezier(.34, 1.56, .64, 1) backwards; }
    @for ($i = 1; $i <= 12; $i++)
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(.ds-stats, .ov-row, .mu-desk__center, .mu-desk__right, .mu-desk__tiles, [class*="grid-cols"]) > :nth-child({{ $i }}) { animation-delay: {{ 120 + $i * 55 }}ms; }
    @endfor
    @keyframes mu-pop { 0% { opacity: 0; transform: translateY(18px) scale(.9); } }

    {{-- Clicks: a ring burst with sparks where you clicked (drawn in a layer above the page that never takes clicks). --}}
    html[data-ui="modern"] .mu-fx { position: fixed; inset: 0; z-index: 2147483000; pointer-events: none; overflow: hidden; }
    html[data-ui="modern"] .mu-burst { position: absolute; width: 0; height: 0; }
    html[data-ui="modern"] .mu-burst__ring {
        position: absolute; left: -44px; top: -44px; width: 88px; height: 88px; border-radius: 50%; border: 2px solid rgba(var(--acc, 232, 238, 246), .95);
        box-shadow: 0 0 22px rgba(var(--acc, 232, 238, 246), .85), inset 0 0 14px rgba(var(--acc, 232, 238, 246), .55); animation: mu-ring-burst .62s cubic-bezier(.16, 1, .3, 1) forwards;
    }
    html[data-ui="modern"] .mu-burst__ring--2 { border-width: 1px; animation-delay: .08s; opacity: 0; animation-name: mu-ring-burst-2; }
    html[data-ui="modern"] .mu-burst__flash { position: absolute; left: -22px; top: -22px; width: 44px; height: 44px; border-radius: 50%; background: radial-gradient(circle, rgba(255, 255, 255, .9), rgba(var(--acc, 232, 238, 246), .5) 40%, transparent 70%); animation: mu-flash .36s ease-out forwards; }
    html[data-ui="modern"] .mu-burst__spark {
        position: absolute; left: -3px; top: -3px; width: 6px; height: 6px; border-radius: 50%; background: rgb(var(--acc, 232, 238, 246));
        box-shadow: 0 0 10px rgb(var(--acc, 232, 238, 246)), 0 0 3px #fff; transform: rotate(var(--a)) translateX(4px); animation: mu-spark .6s cubic-bezier(.16, 1, .3, 1) forwards;
    }
    @keyframes mu-ring-burst { from { transform: scale(.1); opacity: 1; } to { transform: scale(1.5); opacity: 0; } }
    @keyframes mu-ring-burst-2 { from { transform: scale(.2); opacity: .8; } to { transform: scale(2.1); opacity: 0; } }
    @keyframes mu-flash { from { transform: scale(.3); opacity: 1; } to { transform: scale(1.6); opacity: 0; } }
    {{-- The burst changes with the control: buttons a ring, list rows a soft ripple, primary buttons sparkles, icon buttons a small pulse. --}}
    html[data-ui="modern"] .mu-burst--ring .mu-burst__spark, html[data-ui="modern"] .mu-burst--ripple .mu-burst__spark, html[data-ui="modern"] .mu-burst--tiny .mu-burst__spark { display: none; }
    html[data-ui="modern"] .mu-burst--ripple :is(.mu-burst__ring, .mu-burst__flash) { display: none; }
    html[data-ui="modern"] .mu-burst--ripple::after { content: ""; position: absolute; left: -70px; top: -70px; width: 140px; height: 140px; border-radius: 50%; background: radial-gradient(circle, rgba(255, 255, 255, .34), rgba(255, 255, 255, .12) 45%, transparent 70%); animation: mu-ripple .55s cubic-bezier(.2, .8, .2, 1) forwards; }
    html[data-ui="modern"] .mu-burst--tiny .mu-burst__ring { left: -22px; top: -22px; width: 44px; height: 44px; }
    html[data-ui="modern"] .mu-burst--tiny .mu-burst__ring--2 { display: none; }
    html[data-ui="modern"] .mu-burst--sparkle .mu-burst__spark { width: 4px; height: 8px; border-radius: 2px; }
    @keyframes mu-ripple { from { transform: scale(.1); opacity: 1; } to { transform: scale(1.6); opacity: 0; } }
    @keyframes mu-spark { to { transform: rotate(var(--a)) translateX(var(--d)) scale(.2); opacity: 0; } }

    {{-- The pressed control squashes and springs back. --}}
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-btn, .ds-tab, .ds-nav-link, .ds-nav-summary, .mu-tile, .mu-topo__node, .mu-chipbtn, .mu-segs button, .mu-commandbar):active { transform: scale(.95); transition: transform .06s; }
    html[data-ui="modern"] body.admin-layout-shell .mu-pressed { animation: mu-jelly .5s cubic-bezier(.2, .8, .2, 1); }
    @keyframes mu-jelly { 0% { transform: scale(.93); } 35% { transform: scale(1.05); } 65% { transform: scale(.985); } 100% { transform: none; } }

    {{-- Things you can open lift towards you. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(a.ds-card, a.ds-stat, a.ov-kpi, .ds-btn) { transition: transform .22s cubic-bezier(.2, .8, .2, 1), box-shadow .22s, border-color .22s, background .22s; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(a.ds-card, a.ds-stat, a.ov-kpi):hover { transform: translateY(-4px); box-shadow: 0 18px 40px rgba(0, 0, 0, .4), 0 0 20px rgba(var(--acc), .2); }
    {{-- Each kind of control answers in its own way. Primary: a glass shine sweeps across and it lifts a little. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-btn--primary { position: relative; overflow: hidden; isolation: isolate; }
    html[data-ui="modern"] body.admin-layout-shell .ds-btn--primary::after { content: ""; position: absolute; inset: -1px; z-index: 1; pointer-events: none; background: linear-gradient(105deg, transparent 32%, rgba(255, 255, 255, .62) 50%, transparent 68%); transform: translateX(-130%); }
    html[data-ui="modern"] body.admin-layout-shell .ds-btn.ds-btn--primary:hover { transform: translateY(-1px); filter: brightness(1.07) saturate(1.1); box-shadow: 0 8px 22px rgba(0, 0, 0, .3), 0 0 22px rgba(255, 255, 255, .3), inset 0 1px 0 rgba(255, 255, 255, .5); }
    html[data-ui="modern"] body.admin-layout-shell .ds-btn--primary:hover::after { transform: translateX(130%); transition: transform .6s cubic-bezier(.2, .8, .2, 1); }
    html[data-ui="modern"] body.admin-layout-shell .ds-btn.ds-btn--primary:active { transform: scale(.97); filter: brightness(.96); transition-duration: .1s; }
    {{-- Secondary: lifts and the glass brightens. Ghost: a soft wash grows from the left, no lift. Danger: warms up and presses hard. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-btn.ds-btn--secondary:hover { transform: translateY(-2px); background-color: rgba(255, 255, 255, .22); box-shadow: 0 10px 24px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .55); }
    html[data-ui="modern"] body.admin-layout-shell .ds-btn.ds-btn--ghost { background-image: linear-gradient(rgba(255, 255, 255, .13), rgba(255, 255, 255, .13)); background-repeat: no-repeat; background-size: 0 100%; transition: background-size .28s cubic-bezier(.2, .8, .2, 1), color .15s, transform .22s cubic-bezier(.2, .8, .2, 1); }
    html[data-ui="modern"] body.admin-layout-shell .ds-btn.ds-btn--ghost:hover { background-size: 100% 100%; transform: none; box-shadow: none; }
    html[data-ui="modern"] body.admin-layout-shell .ds-btn.ds-btn--danger:hover { transform: translateY(-1px); filter: brightness(1.12) saturate(1.15); box-shadow: 0 8px 20px rgba(180, 35, 24, .45); }
    html[data-ui="modern"] body.admin-layout-shell .mu-shake { animation: mu-shake .42s cubic-bezier(.36, .07, .19, .97), mu-danger-pulse .6s ease-out; }
    @keyframes mu-shake { 10%, 90% { transform: translateX(-1px); } 20%, 80% { transform: translateX(3px); } 30%, 50%, 70% { transform: translateX(-5px); } 40%, 60% { transform: translateX(5px); } }
    @keyframes mu-danger-pulse { 0% { box-shadow: 0 0 0 0 rgba(239, 68, 68, .7); } 100% { box-shadow: 0 0 0 16px rgba(239, 68, 68, 0); } }
    {{-- Icons inside buttons: a quick tilt on hover; icon buttons spin and spring. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-btn .ds-icon { transition: transform .3s cubic-bezier(.34, 1.56, .64, 1); }
    html[data-ui="modern"] body.admin-layout-shell .ds-btn:hover .ds-icon { transform: scale(1.14) rotate(-8deg); }
    html[data-ui="modern"] body.admin-layout-shell .ds-icon-btn .ds-icon { transition: transform .4s cubic-bezier(.34, 1.56, .64, 1); }
    html[data-ui="modern"] body.admin-layout-shell .ds-icon-btn:hover .ds-icon { transform: rotate(90deg) scale(1.18); }
    html[data-ui="modern"] body.admin-layout-shell .ds-icon-btn:active .ds-icon { transform: rotate(-30deg) scale(.82); transition-duration: .1s; }
    {{-- Tabs: the selected tab washes in from the left (and glides between pages, see flow); segmented switches pop. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-tab:not(.is-active):hover { transform: translateY(-1px); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page .ds-tab.is-active { animation: mu-tab-wash .5s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] body.admin-layout-shell .mu-segs :is(.is-active, [aria-pressed="true"], [aria-selected="true"]) { animation: mu-seg-pop .38s cubic-bezier(.34, 1.56, .64, 1); }
    @keyframes mu-tab-wash { from { clip-path: inset(0 100% 0 0); opacity: .4; } to { clip-path: inset(0); } }
    @keyframes mu-seg-pop { 0% { transform: scale(.88); } 60% { transform: scale(1.06); } 100% { transform: none; } }
    {{-- Checkboxes, radios and switches squash on press and spring back with a bounce. --}}
    html[data-ui="modern"] body.admin-layout-shell :is(input[type="checkbox"], input[type="radio"], [role="switch"]) { transition: transform .38s cubic-bezier(.34, 1.9, .64, 1); }
    html[data-ui="modern"] body.admin-layout-shell :is(input[type="checkbox"], input[type="radio"], [role="switch"]):active { transform: scale(.78); transition-duration: .08s; }
    html[data-ui="modern"] body.admin-layout-shell :is(.ds-switch, .ds-toggle, [role="switch"]) > :is(span, i):active { transform: scaleX(1.2); }
    {{-- Links: the underline draws itself from the left. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page a:not([class]) { text-decoration: none; background: linear-gradient(currentColor, currentColor) no-repeat 0 100% / 0 1px; transition: background-size .32s cubic-bezier(.2, .8, .2, 1); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page a:not([class]):hover { background-size: 100% 1px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-crumb a { background: linear-gradient(currentColor, currentColor) no-repeat 0 100% / 0 1px; transition: background-size .32s cubic-bezier(.2, .8, .2, 1); }
    html[data-ui="modern"] body.admin-layout-shell .ds-crumb a:hover { background-size: 100% 1px; }
    {{-- The dock icon under the pointer grows like a magnifier. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-sidebar :is(.ds-nav-link, .ds-nav-summary) .ds-icon { transition: transform .25s cubic-bezier(.34, 1.56, .64, 1); }
    html[data-ui="modern"] body.admin-layout-shell .ds-sidebar :is(.ds-nav-link, .ds-nav-summary):hover .ds-icon { transform: scale(1.28); }

    {{-- Folds unfold and fold back; dialogs and the quick search pop in. --}}
    html[data-ui="modern"] body.admin-layout-shell details[open] > :not(summary) { animation: mu-unfold .45s cubic-bezier(.16, 1, .3, 1) backwards; transform-origin: top center; }
    html[data-ui="modern"] body.admin-layout-shell details[data-mu-closing] > :not(summary) { animation: mu-fold .2s cubic-bezier(.5, 0, .75, 0) forwards; transform-origin: top center; }
    @keyframes mu-unfold { from { opacity: 0; transform: translateY(-10px) scaleY(.9); filter: blur(6px); } }
    @keyframes mu-fold { to { opacity: 0; transform: translateY(-8px) scaleY(.92); filter: blur(4px); } }
    html[data-ui="modern"] .cmdk:not([hidden]) .cmdk__panel { animation: mu-cmdk-in .42s cubic-bezier(.16, 1, .3, 1) backwards; transform-origin: 50% 0; }
    html[data-ui="modern"] .cmdk:not([hidden]) .cmdk__backdrop { animation: mu-fade-in .3s ease backwards; }
    html[data-ui="modern"] body.admin-layout-shell [role="dialog"]:not([hidden]):not(.cmdk):not(.cmdk__panel) { animation: mu-pop-in .5s cubic-bezier(.16, 1, .3, 1) backwards; }
    @keyframes mu-cmdk-in { 0% { opacity: 0; transform: translateY(-18px) scale(.95); filter: blur(10px); } 60% { filter: blur(0); } }
    @keyframes mu-cmdk-out { to { opacity: 0; transform: translateY(-12px) scale(.96); filter: blur(6px); } }
    @keyframes mu-pop-out { to { opacity: 0; transform: translateY(14px) scale(.94); filter: blur(8px); } }
    @keyframes mu-fade-out { to { opacity: 0; } }
    {{-- Menus that drop from a button (details menus in the bars) open from their corner with a spring; they close quickly. --}}
    html[data-ui="modern"] body.admin-layout-shell details:is([class*="menu"], [class*="dropdown"], [class*="user"], [class*="pill"]):not(.ds-nav-group)[open] > :not(summary) { animation: mu-menu-in .34s cubic-bezier(.34, 1.4, .64, 1) backwards; transform-origin: 100% 0; }
    html[data-ui="modern"] body.admin-layout-shell details:is([class*="menu"], [class*="dropdown"], [class*="user"], [class*="pill"]):not(.ds-nav-group)[data-mu-closing] > :not(summary) { animation: mu-menu-out .15s cubic-bezier(.5, 0, .75, 0) forwards; transform-origin: 100% 0; }
    @keyframes mu-menu-in { from { opacity: 0; transform: translateY(-8px) scale(.9); filter: blur(5px); } }
    @keyframes mu-menu-out { to { opacity: 0; transform: translateY(-6px) scale(.94); } }
    html[data-ui="modern"] body.admin-layout-shell [role="alert"], html[data-ui="modern"] body.admin-layout-shell .ds-alert { animation: mu-slide-in .6s cubic-bezier(.34, 1.56, .64, 1) backwards; }
    @keyframes mu-pop-in { 0% { opacity: 0; transform: translateY(22px) scale(.9); filter: blur(12px); } 60% { filter: blur(0); transform: translateY(-2px) scale(1.01); } }
    @keyframes mu-fade-in { from { opacity: 0; } }
    @keyframes mu-slide-in { from { opacity: 0; transform: translateX(28px) scale(.97); } }

    {{-- The app menu: the selected item glows when it arrives. --}}
    html[data-ui="modern"] body.admin-layout-shell .mu-appnav .ds-tab.is-active { animation: mu-glow-in .9s ease-out; }
    @keyframes mu-glow-in { 0% { box-shadow: 0 0 0 rgba(var(--acc), 0); } 40% { box-shadow: 0 0 26px rgba(var(--acc), .55); } }

    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] body.admin-layout-shell *, html[data-ui="modern"] .mu-fx * { animation: none !important; transition: none !important; }
    }
</style>
<script>
    (function () {
        if (window.__muMotion) return;
        window.__muMotion = true;
        var root = document.documentElement;
        var on = function () { return root.getAttribute('data-ui') === 'modern' && !(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches); };
        var layer = null;
        var fx = function () {
            if (!layer || !layer.isConnected) {
                layer = document.createElement('div');
                layer.className = 'mu-fx';
                layer.setAttribute('aria-hidden', 'true');
                document.body.appendChild(layer);
            }
            return layer;
        };

        // Clicks: a burst where the pointer went down, and a springy press on the control itself.
        document.addEventListener('pointerdown', function (e) {
            if (!on() || e.button !== 0 || !e.target.closest) return;
            var control = e.target.closest('a[href], button, [role="tab"], [role="button"], summary, label, select, input[type="checkbox"], input[type="radio"], input[type="submit"]');
            if (!control || control.disabled) return;
            var kind = 'ring';
            if (control.matches('.ds-btn--primary, input[type="submit"], button[type="submit"].ds-btn')) kind = 'sparkle';
            else if (control.matches('.ds-icon-btn, [class*="icon-btn"], .mu-chipbtn')) kind = 'tiny';
            else if (control.matches('.mu-groupmenu a, .ds-nav-link, .ds-nav-summary, .ds-tab, summary, label, tr a, li > a')) kind = 'ripple';
            if (control.matches('.ds-btn--danger, [class*="danger"]')) {
                control.classList.remove('mu-shake');
                void control.offsetWidth;
                control.classList.add('mu-shake');
                window.setTimeout(function () { control.classList.remove('mu-shake'); }, 650);
            }
            var burst = document.createElement('span');
            burst.className = 'mu-burst mu-burst--' + kind;
            burst.style.left = e.clientX + 'px';
            burst.style.top = e.clientY + 'px';
            var html = '<i class="mu-burst__flash"></i><i class="mu-burst__ring"></i><i class="mu-burst__ring mu-burst__ring--2"></i>';
            for (var i = 0; i < 12; i++) {
                html += '<i class="mu-burst__spark" style="--a:' + Math.round(i * 30 + Math.random() * 20) + 'deg;--d:' + Math.round(30 + Math.random() * 34) + 'px"></i>';
            }
            burst.innerHTML = html;
            fx().appendChild(burst);
            window.setTimeout(function () { burst.remove(); }, 800);
            if (control.matches('a[href], button, [role="tab"], summary, input[type="submit"]')) {
                control.classList.remove('mu-pressed');
                void control.offsetWidth;
                control.classList.add('mu-pressed');
                window.setTimeout(function () { control.classList.remove('mu-pressed'); }, 520);
            }
        }, { passive: true });

        // Folds: closing one plays the fold animation first.
        document.addEventListener('click', function (e) {
            if (!on() || !e.target.closest) return;
            var summary = e.target.closest('summary');
            var details = summary && summary.parentElement;
            if (!details || details.tagName !== 'DETAILS' || !details.open || details.hasAttribute('data-mu-closing')) return;
            e.preventDefault();
            details.setAttribute('data-mu-closing', '');
            window.setTimeout(function () { details.open = false; details.removeAttribute('data-mu-closing'); }, 190);
        });

        // Dialogs and the quick search close at once: delaying their "hidden" would race the page's own open/close code
        // (a dialog reopened during the delay would be hidden again). They keep their opening motion.

        // Counters: whole numbers in the stat tiles and the home screen count up when the page opens.
        var count = function () {
            if (!on()) return;
            document.querySelectorAll('.ds-stat__value, .ov-kpi__value, .mu-desk__hello-stats strong, .mu-desk__fleet span[translate="no"], .mu-facts strong').forEach(function (el) {
                var text = el.textContent.trim();
                if (!/^\d{1,6}$/.test(text) || el.children.length) return;
                var target = parseInt(text, 10);
                if (target < 2) return;
                var start = null;
                var step = function (t) {
                    if (start === null) start = t;
                    var k = Math.min(1, (t - start) / 900);
                    el.textContent = String(Math.round(target * (1 - Math.pow(1 - k, 3))));
                    if (k < 1) window.requestAnimationFrame(step); else el.textContent = text;
                };
                window.requestAnimationFrame(step);
            });
        };
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', count); else count();
    })();
</script>
