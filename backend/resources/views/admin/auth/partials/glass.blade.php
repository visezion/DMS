{{-- Sign-in pages (login, MFA, sign-up): a light frosted "widget" card with a glossy glass logo, floating over the Thomas Cole painting
     (public domain, shipped with DMS: nothing loads from outside). All rules start with .ag so they never touch other pages. --}}
<style>
    body.ag { background: #2b2319 !important; margin: 0; min-height: 100vh; min-height: 100dvh; color: #1b2130 !important; position: relative; overflow-x: hidden; -webkit-font-smoothing: antialiased; }
    body.ag *, body.ag *::before, body.ag *::after { box-sizing: border-box; }

    {{-- The painting: 2560 px for ordinary screens, the 3840 px copy for high-DPI and very wide screens. Plus a light vignette. --}}
    .ag-wall { position: fixed; inset: 0; z-index: 0; pointer-events: none; overflow: hidden; background: #3a2f22; }
    .ag-wall::before { content: ""; position: absolute; inset: -2%; background: url('{{ asset('images/wallpapers/painting-cole-consummation.jpg') }}') center / cover no-repeat, #3a2f22; animation: ag-drift 48s ease-in-out infinite alternate; }
    @media (min-resolution: 1.5dppx), (min-width: 2600px) {
        .ag-wall::before { background-image: url('{{ asset('images/wallpapers/painting-cole-consummation-4k.jpg') }}'); }
    }
    .ag-wall::after { content: ""; position: absolute; inset: 0; background:
        radial-gradient(ellipse at 50% 45%, rgba(0, 0, 0, 0) 35%, rgba(0, 0, 0, .38) 100%),
        linear-gradient(180deg, rgba(0, 0, 0, .22), rgba(0, 0, 0, 0) 35%); }

    .ag-stage { position: relative; z-index: 1; min-height: 100vh; min-height: 100dvh; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 1.4em; padding: 1.5rem 1rem;
        font-size: min(max(1rem, 100vw / 120), 1.75rem); line-height: 1.45; font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }

    {{-- Lock-screen clock (white, over the painting) --}}
    .ag-clock { text-align: center; color: #fff; text-shadow: 0 2px 24px rgba(0, 0, 0, .55); user-select: none; }
    .ag-clock-time { display: block; font-size: 4em; font-weight: 200; letter-spacing: -.02em; line-height: 1; font-variant-numeric: tabular-nums; }
    .ag-clock-date { display: block; margin-top: .35em; font-size: 1em; font-weight: 500; letter-spacing: .02em; opacity: .95; }

    {{-- The frosted widget card --}}
    .ag-panel { position: relative; overflow: hidden; width: 100%; max-width: 25em; padding: 2.2em 2.2em 1.8em; border-radius: 1.75em; color: #1b2130; text-align: center;
        background: linear-gradient(160deg, rgba(248, 249, 252, .90), rgba(226, 229, 240, .82));
        border: 1px solid rgba(255, 255, 255, .75);
        -webkit-backdrop-filter: blur(30px) saturate(160%); backdrop-filter: blur(30px) saturate(160%);
        box-shadow: 0 34px 90px rgba(10, 14, 30, .45), 0 10px 28px rgba(10, 14, 30, .22), inset 0 0 0 1px rgba(255, 255, 255, .45), inset 0 1px 0 rgba(255, 255, 255, .95);
        animation: ag-pop 1s cubic-bezier(.2, .95, .25, 1.1) both; }
    .ag-panel--wide { max-width: 38em; }
    .ag-panel::after { content: ""; position: absolute; top: -20%; bottom: -20%; left: 0; width: 45%; pointer-events: none; background: linear-gradient(100deg, transparent, rgba(255, 255, 255, .6), transparent); transform: translateX(-130%) skewX(-18deg); animation: ag-sheen 1.5s ease-out .5s both; }

    .ag-in { animation: ag-fade .7s cubic-bezier(.2, .8, .2, 1) both; animation-delay: calc(.3s + var(--i, 0) * 75ms); }

    {{-- Head: glossy glass logo on top, gradient heading, quiet subtitle --}}
    .ag-head { display: flex; flex-direction: column; align-items: center; gap: 1em; }
    .ag-brand { display: flex; flex-direction: column; align-items: center; gap: 1.1em; min-width: 0; perspective: 700px; }
    .ag-logo, .ag-logo-img { transform-style: preserve-3d; transform: rotateX(var(--ag-rx, 0deg)) rotateY(var(--ag-ry, 0deg)); transition: transform .25s ease-out; animation: ag-float 6s ease-in-out infinite; }
    .ag-logo { position: relative; flex: none; display: inline-flex; align-items: center; justify-content: center; width: 5.2em; height: 5.2em; border-radius: 1.5em; color: #fff;
        background: radial-gradient(120% 90% at 28% 12%, rgba(255, 255, 255, .95), rgba(255, 255, 255, 0) 48%), linear-gradient(150deg, #f5f7ff 0%, #c9cfee 48%, #9ea6d8 100%);
        border: 1px solid rgba(255, 255, 255, .9);
        box-shadow: 0 1.1em 1.6em -.5em rgba(40, 48, 110, .45), 0 .3em .6em rgba(40, 48, 110, .22), inset 0 -.55em .8em rgba(70, 80, 160, .30), inset 0 .25em .35em rgba(255, 255, 255, .95); }
    .ag-logo::before { content: ""; position: absolute; left: 9%; right: 9%; top: 5%; height: 42%; border-radius: 1.2em 1.2em 60% 60% / 1.2em 1.2em 35% 35%; background: linear-gradient(180deg, rgba(255, 255, 255, .85), rgba(255, 255, 255, 0)); pointer-events: none; }
    .ag-logo svg { position: relative; width: 2.7em; height: 2.7em; color: #4b4fcf; filter: drop-shadow(0 .12em .1em rgba(255, 255, 255, .9)) drop-shadow(0 .3em .35em rgba(50, 56, 140, .45)); transform: translateZ(1.2em); }
    .ag-logo-img { flex: none; height: 4.6em; width: auto; max-width: 11em; object-fit: contain; padding: .6em .9em; border-radius: 1.4em; background: linear-gradient(150deg, rgba(255, 255, 255, .95), rgba(214, 218, 240, .85)); border: 1px solid #fff; box-shadow: 0 1em 1.5em -.5em rgba(40, 48, 110, .4), inset 0 -.4em .7em rgba(70, 80, 160, .18), inset 0 .2em .3em #fff; }
    .ag-eyebrow { margin: 0; font-size: .7em; font-weight: 600; letter-spacing: .18em; text-transform: uppercase; color: #5b6272; }
    .ag-title { margin: .25em 0 0; font-size: 1.85em; font-weight: 650; line-height: 1.15; letter-spacing: -.015em; overflow-wrap: anywhere; color: #3f46c8; background: linear-gradient(90deg, #3f46c8, #7a5ae0); -webkit-background-clip: text; background-clip: text; -webkit-text-fill-color: transparent; }
    h1.ag-eyebrow { font-size: .8em; }
    .ag-sub { margin: .5em 0 0; font-size: .88em; color: #5b6272; }

    {{-- Theme toggle: kept, as a small round icon in the card corner --}}
    .ag-panel .theme-select-shell { position: absolute; top: .9em; right: .9em; z-index: 2; }
    .ag-panel .theme-toggle-btn { min-width: 0 !important; display: inline-flex; align-items: center; justify-content: center; width: 2.2em; height: 2.2em; padding: 0; border-radius: 50%; color: #3b4254 !important; background: rgba(255, 255, 255, .6) !important; border: 1px solid rgba(255, 255, 255, .9) !important; box-shadow: 0 1px 3px rgba(30, 36, 70, .15); transition: background .2s, transform .15s; }
    .ag-panel .theme-toggle-btn:hover { background: #fff !important; }
    .ag-panel .theme-toggle-btn:active { transform: scale(.9); }

    {{-- Language switch: small pill links at the foot --}}
    .ag-lang { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: .45em; margin-top: 1.3em; font-size: .68em; font-weight: 600; letter-spacing: .14em; text-transform: uppercase; color: #5b6272; }
    .ag-lang button { cursor: pointer; font: inherit; letter-spacing: inherit; text-transform: none; padding: .4em 1em; border-radius: 999px; color: #1b2130; background: rgba(255, 255, 255, .65); border: 1px solid rgba(255, 255, 255, .95); transition: background .2s, transform .15s; }
    .ag-lang button:hover { background: #fff; }
    .ag-lang button:active { transform: scale(.94); }
    .ag-lang button[aria-current="true"] { background: #1b2130; color: #fff; border-color: #1b2130; }

    {{-- Status and error messages (the only colors besides the indigo accent) --}}
    .ag-alert { display: flex; align-items: flex-start; gap: .6em; margin-top: 1.2em; padding: .7em .95em; border-radius: 1.1em; font-size: .86em; font-weight: 500; text-align: left; border: 1px solid; }
    .ag-alert svg { flex: none; margin-top: .1em; }
    .ag-alert--error { color: #8f1330; background: #ffe9ed; border-color: #f5a3b3; animation: ag-shake .55s cubic-bezier(.36, .07, .19, .97) both, ag-flash 1.4s ease-out both; }
    .ag-alert--ok { color: #0d6139; background: #e2f8ea; border-color: #8fdcae; animation: ag-fade .6s ease both; }

    {{-- Fields: soft pale pills --}}
    .ag-form { margin-top: 1.5em; display: grid; gap: 1.05em; text-align: left; }
    .ag-label { display: block; margin: 0 0 .4em .5em; font-size: .68em; font-weight: 600; letter-spacing: .14em; text-transform: uppercase; color: #4a5164; }
    .ag-wrap { position: relative; border-radius: 999px; }
    .ag-icon { position: absolute; left: 1.05em; top: 50%; transform: translateY(-50%); display: inline-flex; color: #6b7285; pointer-events: none; transition: color .2s; }
    .ag-icon svg { width: 1.1em; height: 1.1em; }
    .ag-input { display: block; width: 100%; height: 3.1em; padding: 0 1.2em 0 2.9em; font: inherit; font-size: .95em; color: #1b2130; caret-color: #3f46c8;
        background: rgba(255, 255, 255, .72); border: 1px solid rgba(255, 255, 255, .95); border-radius: 999px; outline: none;
        box-shadow: inset 0 2px 5px rgba(40, 48, 90, .12), 0 1px 0 rgba(255, 255, 255, .6); transition: background .25s, border-color .25s, box-shadow .25s; }
    .ag-input--plain { padding-left: 1.2em; }
    .ag-input--end { padding-right: 3em; }
    .ag-input--code { text-align: center; padding: 0 1em; height: 2.1em; font-size: 1.5em; font-weight: 600; letter-spacing: .25em; }
    .ag-input::placeholder { color: #7b8294; letter-spacing: normal; }
    .ag-input:hover { background: rgba(255, 255, 255, .88); }
    .ag-input:focus { background: #fff; border-color: #8f96ea; box-shadow: 0 0 0 4px rgba(91, 98, 220, .22), inset 0 1px 3px rgba(40, 48, 90, .10); }
    .ag-wrap:focus-within .ag-icon { color: #3f46c8; }
    .ag-input[aria-invalid="true"] { border-color: #e0536f; }
    .ag-input:-webkit-autofill, .ag-input:-webkit-autofill:hover, .ag-input:-webkit-autofill:focus { -webkit-text-fill-color: #1b2130; caret-color: #1b2130; -webkit-box-shadow: 0 0 0 100px #eef0f8 inset; transition: background-color 9999s ease-out; }
    /* The card is light in both themes: beat the site-wide dark-theme input colors (app.css) so fields stay pale. */
    html[data-theme] body input.ag-input.ag-input:not([type="checkbox"]):not([type="radio"]) { background: rgba(255, 255, 255, .72) !important; border-color: rgba(255, 255, 255, .95) !important; color: #1b2130 !important; }
    html[data-theme] body input.ag-input.ag-input:not([type="checkbox"]):not([type="radio"]):hover { background: rgba(255, 255, 255, .88) !important; }
    html[data-theme] body input.ag-input.ag-input:not([type="checkbox"]):not([type="radio"]):focus { background: #fff !important; border-color: #8f96ea !important; }
    html[data-theme] body input.ag-input.ag-input:not([type="checkbox"]):not([type="radio"])[aria-invalid="true"] { border-color: #e0536f !important; }
    html[data-theme] body input.ag-input.ag-input::placeholder { color: #7b8294 !important; }
    .ag-hint { margin: .5em 0 0 .5em; font-size: .76em; color: #5b6272; }
    .ag-toggle { position: absolute; right: .45em; top: 50%; transform: translateY(-50%); display: inline-flex; align-items: center; justify-content: center; width: 2.3em; height: 2.3em; padding: 0; border-radius: 50%; cursor: pointer; color: #4a5164; background: transparent; border: 0; transition: background .2s, transform .15s; }
    .ag-toggle:hover { background: rgba(60, 70, 140, .12); color: #1b2130; }
    .ag-toggle:active { transform: translateY(-50%) scale(.88); }
    .ag-toggle svg { width: 1.1em; height: 1.1em; }

    {{-- Buttons: the main one a dark navy pill, the others pale pills; small spaced uppercase labels --}}
    .ag-btn { position: relative; overflow: hidden; display: flex; align-items: center; justify-content: center; gap: .5em; width: 100%; max-width: 300px; margin-inline: auto; height: 3em; padding: 0 1.4em; font: inherit; font-size: .76em; font-weight: 650; letter-spacing: .14em; text-transform: uppercase; text-align: center; text-decoration: none; cursor: pointer; color: #1b2130;
        background: rgba(255, 255, 255, .65); border: 1px solid rgba(255, 255, 255, .95); border-radius: 999px;
        box-shadow: 0 6px 16px rgba(30, 36, 70, .12), inset 0 1px 0 rgba(255, 255, 255, .9); transition: background .2s, transform .15s cubic-bezier(.3, 1.6, .5, 1), box-shadow .2s; }
    .ag-btn--main { color: #fff; background: #1b2130; border-color: #1b2130; box-shadow: 0 10px 22px rgba(20, 26, 48, .38), inset 0 1px 0 rgba(255, 255, 255, .16); }
    .ag-btn::after { content: ""; position: absolute; inset: 0; background: linear-gradient(105deg, transparent 30%, rgba(255, 255, 255, .4) 50%, transparent 70%); transform: translateX(-120%); pointer-events: none; }
    .ag-btn:hover { background: #fff; transform: translateY(-1px); box-shadow: 0 12px 26px rgba(30, 36, 70, .2), inset 0 1px 0 #fff; }
    .ag-btn--main:hover { background: #262e44; box-shadow: 0 14px 28px rgba(20, 26, 48, .45), inset 0 1px 0 rgba(255, 255, 255, .2); }
    .ag-btn:hover::after { transform: translateX(120%); transition: transform .8s ease; }
    .ag-btn:active { transform: translateY(1px) scale(.97); box-shadow: 0 3px 8px rgba(20, 26, 48, .25), inset 0 2px 5px rgba(0, 0, 0, .14); }
    .ag-btn[disabled] { opacity: .65; cursor: not-allowed; transform: none; }
    .ag-btn--sm { width: auto; max-width: none; margin-inline: 0; height: 2.3em; padding: 0 1.1em; font-size: .7em; }
    .ag-btn--ghost { background: rgba(255, 255, 255, .5); box-shadow: none; }
    .ag-or { margin: 0; text-align: center; font-size: .66em; font-weight: 600; letter-spacing: .2em; text-transform: uppercase; color: #6b7285; }
    .ag-stack { display: grid; gap: .65em; }
    .ag-sep { margin-top: 1.1em; padding-top: 1.1em; border-top: 1px solid rgba(60, 70, 120, .14); }
    .ag-text { margin: 0; text-align: center; font-size: .68em; font-weight: 600; letter-spacing: .14em; text-transform: uppercase; color: #5b6272; }
    .ag-link { color: #3f46c8; font-weight: 700; text-decoration: underline; text-decoration-color: rgba(63, 70, 200, .35); text-underline-offset: .25em; transition: text-decoration-color .2s; }
    .ag-link:hover { text-decoration-color: #3f46c8; }
    .ag-note { display: flex; align-items: center; justify-content: center; gap: .45em; margin: 0; text-align: center; font-size: .64em; letter-spacing: .1em; text-transform: uppercase; color: #5b6272; }
    .ag-note svg { flex: none; }
    .ag-msg { margin: .6em 0 0; font-size: .8em; font-weight: 500; color: #b4173a; text-align: center; }

    .ag-captcha { padding: .6em; border-radius: 1.2em; background: rgba(40, 48, 100, .06); border: 1px solid rgba(60, 70, 120, .14); box-shadow: inset 0 2px 5px rgba(40, 48, 90, .08); }
    .ag-captcha-row { display: flex; align-items: center; justify-content: space-between; gap: .6em; flex-wrap: wrap; }
    .ag-captcha img { max-width: 100%; height: auto; border-radius: .7em; background: #fff; object-fit: contain; }

    .ag-box { padding: 1.1em; border-radius: 1.4em; background: rgba(255, 255, 255, .35); border: 1px solid rgba(255, 255, 255, .8); }
    .ag-box-title { display: flex; align-items: center; gap: .5em; margin: 0; font-size: .9em; font-weight: 650; color: #2b3350; }
    .ag-grid { display: grid; gap: .9em; margin-top: .9em; }
    @media (min-width: 640px) { .ag-grid--2 { grid-template-columns: 1fr 1fr; } }
    .ag-mfa-info { display: flex; align-items: flex-start; gap: .8em; margin-top: 1.1em; padding: .85em 1em; border-radius: 1.2em; background: rgba(255, 255, 255, .5); border: 1px solid rgba(255, 255, 255, .9); font-size: .86em; color: #3b4254; text-align: left; }
    .ag-mfa-info > span:first-child { flex: none; display: inline-flex; align-items: center; justify-content: center; width: 2.4em; height: 2.4em; border-radius: 50%; background: rgba(91, 98, 220, .14); color: #3f46c8; }
    .ag-mfa-info p { margin: 0; }
    .ag-footer { display: grid; justify-items: center; gap: 1em; }
    .ag-footer .ag-btn { order: -1; }
    .ag-head > .ag-head-actions { display: flex; align-items: center; justify-content: center; gap: .6em; flex-wrap: wrap; margin-top: -.2em; }

    {{-- Signing-in overlay --}}
    .ag-modal { position: fixed; inset: 0; z-index: 50; display: flex; align-items: center; justify-content: center; padding: 1.5rem; background: rgba(10, 12, 24, .5); -webkit-backdrop-filter: blur(8px); backdrop-filter: blur(8px); }
    .ag-modal.hidden { display: none; }
    .ag-modal-card { display: flex; align-items: flex-start; gap: .9em; width: 100%; max-width: 22em; padding: 1.2em 1.4em; border-radius: 1.5em; color: #1b2130; background: linear-gradient(160deg, rgba(248, 249, 252, .94), rgba(226, 229, 240, .88)); border: 1px solid rgba(255, 255, 255, .8); box-shadow: 0 30px 80px rgba(0, 0, 0, .45); animation: ag-pop .5s cubic-bezier(.2, .95, .25, 1.12) both; }
    .ag-modal-card p { margin: 0; }
    .ag-spinner { flex: none; width: 1.4em; height: 1.4em; margin-top: .1em; border-radius: 50%; border: 2px solid rgba(63, 70, 200, .25); border-top-color: #3f46c8; animation: ag-spin .8s linear infinite; }

    body.ag .hidden { display: none !important; }
    body.ag a:focus-visible, body.ag button:focus-visible { outline: 2px solid #3f46c8; outline-offset: 3px; }
    body.ag .ag-btn--main:focus-visible { outline-color: #fff; box-shadow: 0 0 0 5px #3f46c8; }
    body.ag .ag-input:focus-visible { outline: none; }
    body.ag .sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }

    @keyframes ag-pop { from { opacity: 0; transform: scale(.94) translateY(1.2em); filter: blur(14px); } 60% { filter: blur(0); } to { opacity: 1; transform: none; filter: blur(0); } }
    @keyframes ag-sheen { to { transform: translateX(330%) skewX(-18deg); } }
    @keyframes ag-fade { from { opacity: 0; transform: translateY(.9em); } to { opacity: 1; transform: none; } }
    @keyframes ag-float { 0%, 100% { translate: 0 0; } 50% { translate: 0 -.35em; } }
    @keyframes ag-drift { from { transform: scale(1.02) translate3d(0, 0, 0); } to { transform: scale(1.07) translate3d(-1%, -.6%, 0); } }
    @keyframes ag-spin { to { transform: rotate(360deg); } }
    @keyframes ag-shake { 10%, 90% { transform: translateX(-1px); } 20%, 80% { transform: translateX(3px); } 30%, 50%, 70% { transform: translateX(-6px); } 40%, 60% { transform: translateX(6px); } }
    @keyframes ag-flash { 0% { box-shadow: 0 0 0 0 rgba(224, 83, 111, .6); } 100% { box-shadow: 0 0 0 1em rgba(224, 83, 111, 0); } }

    @media (max-width: 480px) {
        .ag-stage { gap: 1.1em; padding: 1rem .75rem; }
        .ag-clock-time { font-size: 3.2em; }
        .ag-panel { padding: 1.9em 1.25em 1.5em; border-radius: 1.6em; }
        .ag-title { font-size: 1.6em; }
    }
    @media (max-height: 760px) { .ag-clock { display: none; } }
    @media (prefers-reduced-motion: reduce) {
        .ag-wall::before, .ag-panel, .ag-panel::after, .ag-in, .ag-modal-card, .ag-alert--ok, .ag-logo, .ag-logo-img { animation: none !important; }
        .ag-panel::after { display: none; }
        .ag-logo, .ag-logo-img { transform: none !important; transition: none !important; }
        .ag-alert--error { animation: none !important; box-shadow: 0 0 0 2px #e0536f; }
        .ag-btn, .ag-btn::after, .ag-input, .ag-lang button { transition: none !important; }
        .ag-spinner { animation-duration: 2.4s; }
    }
    @media (prefers-reduced-transparency: reduce) { .ag-panel, .ag-modal-card { background: #eceef6; -webkit-backdrop-filter: none; backdrop-filter: none; } }
</style>
<script>
    {{-- The glass logo leans a little toward the pointer (desktop only; skipped when the person prefers less motion). --}}
    (function () {
        if (!window.matchMedia || !window.matchMedia('(hover: hover) and (pointer: fine)').matches || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        document.addEventListener('pointermove', function (e) {
            const logo = document.querySelector('.ag-logo, .ag-logo-img');
            if (!logo) return;
            const r = logo.getBoundingClientRect();
            const dx = (e.clientX - (r.left + r.width / 2)) / window.innerWidth;
            const dy = (e.clientY - (r.top + r.height / 2)) / window.innerHeight;
            const clamp = function (v) { return Math.max(-18, Math.min(18, v)); };
            logo.style.setProperty('--ag-ry', clamp(dx * 40) + 'deg');
            logo.style.setProperty('--ag-rx', clamp(-dy * 40) + 'deg');
        }, { passive: true });
    })();
</script>
