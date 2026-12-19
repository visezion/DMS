{{--
    Modern view, Helpdesk and Rooms: the shared form language of the two apps (liquid glass, built from the --lg-* tokens). Style only, no markup.
    Included once by components/helpdesk/page.blade.php and components/classroom/page.blade.php. Everything is scoped to .lg-app, a class the two
    page shells carry, and every rule starts with the modern view selector, so the classic view is untouched.
      - .pr-field: a glass capsule input with a bright focus ring.
      - [data-switches] input[type=checkbox]: an iOS switch (the checkbox stays a real checkbox, so keyboard and forms work as before).
      - .lg-group: an inset grouped list (rows with inset separators).
--}}
<style>
    html[data-ui="modern"][data-theme] body.admin-layout-shell .lg-app .pr-field:not([type="file"]):not([type="checkbox"]) {
        min-height: 44px; padding: 10px 16px; border-radius: 16px; color: var(--lg-text); font-family: var(--lg-font); font-size: 15px;
        background: rgba(255, 255, 255, .09); border: 1px solid var(--lg-sep); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .08);
        transition: border-color .2s ease, background-color .2s ease, box-shadow .25s var(--lg-spring);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .lg-app textarea.pr-field { border-radius: 20px; line-height: 1.5; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .lg-app .pr-field:focus { outline: none; background: rgba(255, 255, 255, .14); border-color: rgba(255, 255, 255, .6); box-shadow: 0 0 0 4px rgba(255, 255, 255, .12); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .lg-app .pr-field::placeholder { color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .lg-app input.pr-field[type="file"] { border-radius: 16px; border: 1px dashed rgba(255, 255, 255, .3); padding: 10px 12px; background: rgba(255, 255, 255, .05); color: var(--lg-text-2); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .lg-app label { font-family: var(--lg-font); }

    {{-- iOS switch: the checkbox carries role="switch", which the shared kit styles as a switch. Here the label puts the switch on the right. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .lg-app [data-switches] label:has(> input[type="checkbox"]) { display: flex; align-items: center; justify-content: space-between; flex-direction: row-reverse; gap: 16px; }

    {{-- Inset grouped list --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .lg-app .lg-group { border-radius: var(--lg-r-md); overflow: hidden; background: rgba(255, 255, 255, .07); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .lg-app .lg-group > * { padding: 12px 18px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .lg-app .lg-group > * + * { border-top: 1px solid var(--lg-sep); margin-top: 0; }

    @keyframes cr-rise { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: none; } }
    @keyframes cr-lamp { from { opacity: 0; transform: scale(.4); } to { opacity: 1; transform: none; } }
    @keyframes cr-pulse { 0%, 100% { box-shadow: 0 0 0 3px rgba(52, 211, 153, .22); } 50% { box-shadow: 0 0 0 7px rgba(52, 211, 153, 0); } }

    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .lg-app *, html[data-ui="modern"][data-theme] body.admin-layout-shell .lg-app *::before, html[data-ui="modern"][data-theme] body.admin-layout-shell .lg-app *::after { animation: none !important; transition: none !important; }
    }
</style>
