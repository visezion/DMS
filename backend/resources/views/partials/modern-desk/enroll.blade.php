{{--
    Modern view, Enroll devices: motion only. Included by admin/enroll-devices.blade.php. No markup, no text, no layout change: panels rise in
    one after another, the three steps light up in sequence with a connector line that draws between them, a small "pairing" dot breathes
    beside the installer title, the primary button gets a slow shimmer and a lift, cards and buttons spring on hover, the copy buttons
    flash when they copy. Everything is scoped to the modern view (the classic page is untouched) and switched off for reduced motion.
    Entrance animations use fill-mode "backwards" so nothing keeps a transform afterwards.
--}}
<style>
    {{-- Entrance: each panel rises in, staggered. --}}
    @keyframes mu-enroll-rise { from { opacity: 0; transform: translateY(14px); } }
    @keyframes mu-enroll-fade { from { opacity: 0; transform: translateY(6px); } }
    html[data-ui="modern"] .enroll-shell > [role="note"] { animation: mu-enroll-rise .5s cubic-bezier(.2, .8, .2, 1) .05s backwards; }
    html[data-ui="modern"] .enroll-shell > .enroll-card { animation: mu-enroll-rise .6s cubic-bezier(.2, .8, .2, 1) .12s backwards; }
    html[data-ui="modern"] .enroll-shell > .enroll-table-panel { animation: mu-enroll-rise .6s cubic-bezier(.2, .8, .2, 1) .42s backwards; }
    html[data-ui="modern"] .enroll-card > .px-5 span { animation: mu-enroll-fade .45s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] .enroll-card > .px-5 span:nth-child(1) { animation-delay: .25s; }
    html[data-ui="modern"] .enroll-card > .px-5 span:nth-child(2) { animation-delay: .31s; }
    html[data-ui="modern"] .enroll-card > .px-5 span:nth-child(3) { animation-delay: .37s; }
    html[data-ui="modern"] .enroll-card > .px-5 span:nth-child(4) { animation-delay: .43s; }
    html[data-ui="modern"] .enroll-card > .px-5 span:nth-child(5) { animation-delay: .49s; }
    {{-- Switching the tab shows the other pane again, so it rises in too. --}}
    html[data-ui="modern"] .enroll-pane { animation: mu-enroll-fade .45s cubic-bezier(.2, .8, .2, 1) .3s backwards; }
    html[data-ui="modern"] .enroll-feature-panel { animation: mu-enroll-rise .55s cubic-bezier(.2, .8, .2, 1) .45s backwards; }
    html[data-ui="modern"] .enroll-side-panel { animation: mu-enroll-rise .55s cubic-bezier(.2, .8, .2, 1) .4s backwards; }

    {{-- The three steps: stagger in, then light up one after another, with a line drawing from step to step. --}}
    @keyframes mu-enroll-step-in { from { opacity: 0; transform: translateY(10px) scale(.97); } }
    @keyframes mu-enroll-step-lit {
        0%, 100% { box-shadow: 0 0 0 0 rgba(255, 255, 255, 0); }
        35% { box-shadow: 0 0 0 1px rgba(255, 255, 255, .6), 0 0 18px rgba(255, 255, 255, .22); }
    }
    @keyframes mu-enroll-step-label { 35% { color: #fff; text-shadow: 0 0 8px rgba(255, 255, 255, .5); } }
    @keyframes mu-enroll-line { from { transform: scaleX(0); } to { transform: scaleX(1); } }
    html[data-ui="modern"] .enroll-feature-panel > .grid > div {
        position: relative;
        transition: transform .25s cubic-bezier(.34, 1.56, .64, 1), box-shadow .25s ease;
        animation: mu-enroll-step-in .5s cubic-bezier(.34, 1.4, .64, 1) backwards, mu-enroll-step-lit 1.3s ease-in-out both;
    }
    html[data-ui="modern"] .enroll-feature-panel > .grid > div > p:first-child { animation: mu-enroll-step-label 1.3s ease-in-out; }
    html[data-ui="modern"] .enroll-feature-panel > .grid > div:nth-child(1) { animation-delay: .7s, 1.3s; }
    html[data-ui="modern"] .enroll-feature-panel > .grid > div:nth-child(2) { animation-delay: .8s, 1.9s; }
    html[data-ui="modern"] .enroll-feature-panel > .grid > div:nth-child(3) { animation-delay: .9s, 2.5s; }
    html[data-ui="modern"] .enroll-feature-panel > .grid > div:nth-child(1) > p:first-child { animation-delay: 1.3s; }
    html[data-ui="modern"] .enroll-feature-panel > .grid > div:nth-child(2) > p:first-child { animation-delay: 1.9s; }
    html[data-ui="modern"] .enroll-feature-panel > .grid > div:nth-child(3) > p:first-child { animation-delay: 2.5s; }
    html[data-ui="modern"] .enroll-feature-panel > .grid > div:hover { transform: translateY(-3px); }
    @media (min-width: 640px) {
        html[data-ui="modern"] .enroll-feature-panel > .grid > div:not(:last-child)::after {
            content: ""; position: absolute; top: 50%; left: 100%; width: 12px; height: 2px; margin-top: -1px; border-radius: 2px; pointer-events: none;
            background: linear-gradient(90deg, rgba(255, 255, 255, .6), rgba(255, 255, 255, .2));
            transform-origin: left center; animation: mu-enroll-line .4s ease-out backwards;
        }
        html[data-ui="modern"] .enroll-feature-panel > .grid > div:nth-child(1)::after { animation-delay: 1.65s; }
        html[data-ui="modern"] .enroll-feature-panel > .grid > div:nth-child(2)::after { animation-delay: 2.25s; }
    }

    {{-- A small pairing dot beside the installer title: slow rings spreading out, like a device calling the server. --}}
    @keyframes mu-enroll-ping { 0% { transform: scale(.6); opacity: .7; } 100% { transform: scale(2.6); opacity: 0; } }
    html[data-ui="modern"] .enroll-feature-panel > div:first-child > div:first-child > p:first-child { position: relative; width: fit-content; }
    html[data-ui="modern"] .enroll-feature-panel > div:first-child > div:first-child > p:first-child::before,
    html[data-ui="modern"] .enroll-feature-panel > div:first-child > div:first-child > p:first-child::after {
        content: ""; position: absolute; left: 100%; top: 50%; width: 7px; height: 7px; margin: -3px 0 0 10px; border-radius: 50%;
        background: #f4f4f5; pointer-events: none;
    }
    html[data-ui="modern"] .enroll-feature-panel > div:first-child > div:first-child > p:first-child::before { animation: mu-enroll-ping 3.6s ease-out 1.5s infinite; opacity: 0; }
    html[data-ui="modern"] .enroll-feature-panel > div:first-child > div:first-child > p:first-child::after { box-shadow: 0 0 8px rgba(255, 255, 255, .6); animation: mu-enroll-fade .4s ease-out .9s backwards; }

    {{-- The primary button: a slow shimmer sweeping across, a spring on hover, a press. --}}
    @keyframes mu-enroll-shimmer { 0%, 70% { transform: translateX(-120%); } 100% { transform: translateX(220%); } }
    html[data-ui="modern"] #browser-one-click-install { position: relative; overflow: hidden; transition: transform .25s cubic-bezier(.34, 1.56, .64, 1), box-shadow .25s ease; }
    html[data-ui="modern"] #browser-one-click-install::after {
        content: ""; position: absolute; top: 0; bottom: 0; left: 0; width: 40%; pointer-events: none;
        background: linear-gradient(100deg, transparent, rgba(255, 255, 255, .38), transparent);
        transform: translateX(-120%); animation: mu-enroll-shimmer 5.5s ease-in-out 2.4s infinite;
    }
    html[data-ui="modern"] #browser-one-click-install:hover:not(:disabled) { transform: translateY(-2px); box-shadow: 0 8px 22px rgba(255, 255, 255, .22); }
    html[data-ui="modern"] #browser-one-click-install:active:not(:disabled) { transform: translateY(0) scale(.97); }
    html[data-ui="modern"] #browser-one-click-install:disabled::after { animation: none; opacity: 0; }

    {{-- Hover springs on the other buttons, links styled as buttons and the tabs. --}}
    html[data-ui="modern"] .enroll-shell :is(button, a.rounded-lg, [data-enroll-tab-btn]):not(#browser-one-click-install) { transition: transform .22s cubic-bezier(.34, 1.56, .64, 1), box-shadow .22s ease, background-color .2s ease; }
    html[data-ui="modern"] .enroll-shell :is(button, a.rounded-lg):not(#browser-one-click-install):not(:disabled):hover { transform: translateY(-2px); box-shadow: 0 6px 16px rgba(0, 0, 0, .22); }
    html[data-ui="modern"] .enroll-shell :is(button, a.rounded-lg):not(#browser-one-click-install):not(:disabled):active { transform: scale(.97); }
    html[data-ui="modern"] .enroll-side-panel { transition: box-shadow .3s ease, transform .3s cubic-bezier(.34, 1.56, .64, 1); }
    html[data-ui="modern"] .enroll-side-panel:hover { transform: translateY(-2px); box-shadow: 0 10px 26px rgba(0, 0, 0, .22); }
    html[data-ui="modern"] .enroll-card > .px-5 span svg { transition: transform .3s cubic-bezier(.34, 1.56, .64, 1); }
    html[data-ui="modern"] .enroll-card > .px-5 span:hover svg { transform: scale(1.25) rotate(-6deg); }

    {{-- Copy: the button pops and a ring spreads out when the text was copied (class set by the script below). --}}
    @keyframes mu-enroll-copied { 0% { transform: scale(1); box-shadow: 0 0 0 0 rgba(52, 211, 153, .7); } 40% { transform: scale(1.06); } 100% { transform: scale(1); box-shadow: 0 0 0 12px rgba(52, 211, 153, 0); } }
    html[data-ui="modern"] .enroll-shell [data-copy-target].mu-enroll-copied { animation: mu-enroll-copied .7s ease-out; }
    html[data-ui="modern"] .enroll-shell > .enroll-success-panel { animation-name: mu-enroll-rise, mu-enroll-glow; animation-duration: .6s, 4.5s; animation-delay: .3s, 1.2s; animation-iteration-count: 1, infinite; animation-fill-mode: backwards, none; animation-timing-function: cubic-bezier(.2, .8, .2, 1), ease-in-out; }
    @keyframes mu-enroll-glow { 50% { box-shadow: 0 0 22px rgba(52, 211, 153, .22); } }

    {{-- Recent tokens: rows slide in one by one; an active token breathes softly. --}}
    @keyframes mu-enroll-row { from { opacity: 0; transform: translateX(-10px); } }
    @keyframes mu-enroll-breathe { 50% { box-shadow: 0 0 10px rgba(255, 255, 255, .4); } }
    html[data-ui="modern"] .enroll-table-panel tbody tr { animation: mu-enroll-row .4s ease-out backwards; transition: background-color .2s ease; }
    html[data-ui="modern"] .enroll-table-panel tbody tr:nth-child(1) { animation-delay: .6s; }
    html[data-ui="modern"] .enroll-table-panel tbody tr:nth-child(2) { animation-delay: .68s; }
    html[data-ui="modern"] .enroll-table-panel tbody tr:nth-child(3) { animation-delay: .76s; }
    html[data-ui="modern"] .enroll-table-panel tbody tr:nth-child(4) { animation-delay: .84s; }
    html[data-ui="modern"] .enroll-table-panel tbody tr:nth-child(5) { animation-delay: .92s; }
    html[data-ui="modern"] .enroll-table-panel tbody tr:hover { background-color: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .enroll-table-panel td span.bg-sky-100 { animation: mu-enroll-breathe 4s ease-in-out 1.5s infinite; }

    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .enroll-shell, html[data-ui="modern"] .enroll-shell *, html[data-ui="modern"] .enroll-shell *::before, html[data-ui="modern"] .enroll-shell *::after { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .enroll-feature-panel > .grid > div::after, html[data-ui="modern"] #browser-one-click-install::after { display: none; }
    }
</style>

<script>
    (function () {
        if (document.documentElement.dataset.ui !== 'modern') { return; }
        Array.prototype.forEach.call(document.querySelectorAll('[data-copy-target]'), function (btn) {
            btn.addEventListener('click', function () {
                btn.classList.remove('mu-enroll-copied');
                void btn.offsetWidth;
                btn.classList.add('mu-enroll-copied');
                setTimeout(function () { btn.classList.remove('mu-enroll-copied'); }, 800);
            });
        });
    })();
</script>
