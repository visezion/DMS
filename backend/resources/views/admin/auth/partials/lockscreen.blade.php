{{-- Sign-in page (admin/auth/login): a lock screen. The wallpaper of Settings > Branding fills the screen (admin/auth/partials/wallpaper)
     with the greeting, time and date on the left, and a dark glass sign-in sheet on the right. All rules start with .ls (or .ag-wall)
     so they never touch other pages. --}}
@include('admin.auth.partials.wallpaper')
<style>
    body.ls { margin: 0; min-height: 100vh; min-height: 100dvh; background: #1d1813 !important; color: #f4f6fa !important; overflow-x: hidden; -webkit-font-smoothing: antialiased;
        font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
    body.ls *, body.ls *::before, body.ls *::after { box-sizing: border-box; }
    body.ls [hidden] { display: none !important; }
    body.ls .sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }

    {{-- A soft darkening toward the sheet so the glass reads on any picture. --}}
    .ls-shade { position: fixed; inset: 0; z-index: 0; pointer-events: none; background: linear-gradient(90deg, rgba(0, 0, 0, 0) 40%, rgba(0, 0, 0, .35) 100%), linear-gradient(0deg, rgba(0, 0, 0, .45) 0%, rgba(0, 0, 0, 0) 45%); }

    .ls-stage { position: relative; z-index: 1; min-height: 100vh; min-height: 100dvh; display: grid; grid-template-columns: minmax(0, 1fr) clamp(390px, 31vw, 480px); gap: 24px; padding: 18px; }

    {{-- The lock screen: big thin clock low on the left. --}}
    .ls-time { align-self: end; display: grid; justify-items: start; gap: 6px; padding: 0 0 4vh 4vw; color: #fff; text-shadow: 0 2px 30px rgba(0, 0, 0, .55); user-select: none; animation: ls-rise 1.1s cubic-bezier(.2, .8, .2, 1) backwards .1s; }
    .ls-greet { margin: 0; font-size: clamp(18px, 1.5vw, 26px); font-weight: 500; letter-spacing: .01em; opacity: .92; }
    .ls-clock { font-size: clamp(88px, 10vw, 168px); font-weight: 200; line-height: .95; letter-spacing: -.035em; font-variant-numeric: tabular-nums; }
    .ls-date { font-size: clamp(17px, 1.45vw, 24px); font-weight: 500; opacity: .95; }
    .ls-place { display: inline-flex; align-items: center; gap: 10px; margin-top: 18px; padding: 7px 14px 7px 8px; border-radius: 99px; font-size: 14px; font-weight: 600; text-shadow: none;
        background: rgba(255, 255, 255, .12); border: 1px solid rgba(255, 255, 255, .22); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); }
    .ls-place__logo { height: 22px; width: auto; max-width: 90px; object-fit: contain; border-radius: 6px; }
    .ls-place__name::before { content: ""; display: inline-block; width: 8px; height: 8px; margin: 0 8px 1px 6px; border-radius: 50%; background: #6ee7b7; box-shadow: 0 0 10px rgba(110, 231, 183, .9); vertical-align: middle; animation: ls-beat 2.6s ease-in-out infinite; }

    {{-- The sheet: dark smoky glass, full height, content centered. --}}
    .ls-sheet { position: relative; display: flex; flex-direction: column; justify-content: center; gap: 20px; min-height: calc(100dvh - 36px); padding: 40px clamp(26px, 2.6vw, 44px) 26px; border-radius: 30px; overflow: hidden;
        background: linear-gradient(180deg, rgba(22, 24, 32, .58), rgba(10, 11, 16, .70)); border: 1px solid rgba(255, 255, 255, .14); border-top-color: rgba(255, 255, 255, .3);
        -webkit-backdrop-filter: blur(30px) saturate(140%); backdrop-filter: blur(30px) saturate(140%);
        box-shadow: 0 40px 100px rgba(0, 0, 0, .5), inset 0 1px 0 rgba(255, 255, 255, .12);
        animation: ls-sheet .95s cubic-bezier(.2, .9, .2, 1) backwards; }
    .ls-sheet::before { content: ""; position: absolute; inset: -40% -60% auto auto; width: 120%; height: 70%; pointer-events: none; background: radial-gradient(closest-side, rgba(255, 255, 255, .09), rgba(255, 255, 255, 0)); }
    .ls-sheet > * { position: relative; }
    .ls-in { animation: ls-rise .75s cubic-bezier(.2, .8, .2, 1) backwards; animation-delay: calc(.35s + var(--i, 0) * 70ms); }

    .ls-brand { display: flex; align-items: center; gap: 14px; min-width: 0; }
    .ls-brand__mark { flex: none; display: grid; place-items: center; width: 52px; height: 52px; border-radius: 16px; color: #fff; background: linear-gradient(160deg, rgba(255, 255, 255, .28), rgba(255, 255, 255, .08)); border: 1px solid rgba(255, 255, 255, .3); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .45), 0 10px 24px rgba(0, 0, 0, .3); }
    .ls-brand__mark svg { width: 28px; height: 28px; }
    .ls-brand__img { flex: none; height: 52px; width: auto; max-width: 160px; object-fit: contain; padding: 6px 10px; border-radius: 16px; background: rgba(255, 255, 255, .92); }
    .ls-brand__text { min-width: 0; }
    .ls-brand__name { margin: 0; font-size: 21px; font-weight: 700; letter-spacing: -.01em; color: #fff; overflow-wrap: anywhere; }
    .ls-brand__tag { margin: 2px 0 0; font-size: 13px; color: rgba(255, 255, 255, .66); }

    .ls-intro { margin-top: 8px; }
    .ls-heading { margin: 0; font-size: clamp(30px, 2.4vw, 38px); font-weight: 700; letter-spacing: -.025em; color: #fff; }
    .ls-lead { margin: 6px 0 0; font-size: 14.5px; color: rgba(255, 255, 255, .7); }

    .ls-alert { display: flex; align-items: flex-start; gap: 10px; padding: 11px 14px; border-radius: 14px; font-size: 14px; font-weight: 500; line-height: 1.4; border: 1px solid; }
    .ls-alert svg { flex: none; margin-top: 2px; }
    .ls-alert--error { color: #ffe4e8; background: rgba(225, 29, 72, .22); border-color: rgba(253, 164, 175, .45); animation: ls-shake .5s cubic-bezier(.36, .07, .19, .97) both; }
    .ls-alert--ok { color: #dcfce7; background: rgba(22, 163, 74, .22); border-color: rgba(134, 239, 172, .4); }

    {{-- Fields with labels that float up. --}}
    .ls-form { display: grid; gap: 14px; }
    .ls-field { position: relative; }
    html[data-theme] body.ls input.ls-input.ls-input:not([type="checkbox"]):not([type="radio"]) { display: block; width: 100%; height: 58px; padding: 22px 16px 6px 48px; font: inherit; font-size: 15.5px; color: #fff !important; caret-color: #fff;
        background: rgba(255, 255, 255, .07) !important; border: 1px solid rgba(255, 255, 255, .17) !important; border-radius: 16px; outline: none; box-shadow: none;
        transition: background .25s, border-color .25s, box-shadow .25s; }
    html[data-theme] body.ls input.ls-input.ls-input:not([type="checkbox"]):not([type="radio"]):hover { background: rgba(255, 255, 255, .1) !important; }
    html[data-theme] body.ls input.ls-input.ls-input:not([type="checkbox"]):not([type="radio"]):focus { background: rgba(255, 255, 255, .12) !important; border-color: rgba(255, 255, 255, .6) !important; box-shadow: 0 0 0 4px rgba(255, 255, 255, .12); }
    html[data-theme] body.ls input.ls-input.ls-input:not([type="checkbox"]):not([type="radio"])[aria-invalid="true"] { border-color: rgba(253, 164, 175, .8) !important; }
    body.ls input.ls-input:-webkit-autofill { -webkit-text-fill-color: #fff; -webkit-box-shadow: 0 0 0 100px #2a2c36 inset; transition: background-color 9999s ease-out; }
    html[data-theme] body.ls input.ls-input.ls-input:not([type="checkbox"]):not([type="radio"])--end { padding-right: 52px; }
    html[data-theme] body.ls input.ls-input.ls-input:not([type="checkbox"]):not([type="radio"])--code { letter-spacing: .3em; font-weight: 600; }
    .ls-field > label { position: absolute; left: 48px; top: 50%; transform: translateY(-50%); font-size: 15px; color: rgba(255, 255, 255, .62); pointer-events: none; transform-origin: 0 50%; transition: top .2s, transform .2s, color .2s, letter-spacing .2s; }
    .ls-input:focus + label, .ls-input:not(:placeholder-shown) + label { top: 17px; transform: translateY(-50%) scale(.76); letter-spacing: .04em; color: rgba(255, 255, 255, .85); }
    .ls-field__icon { position: absolute; left: 16px; top: 50%; width: 19px; height: 19px; transform: translateY(-50%); color: rgba(255, 255, 255, .55); pointer-events: none; transition: color .2s; }
    .ls-field:focus-within .ls-field__icon { color: #fff; }
    .ls-eye { position: absolute; right: 8px; top: 50%; transform: translateY(-50%); display: grid; place-items: center; width: 40px; height: 40px; padding: 0; border: 0; border-radius: 12px; cursor: pointer; color: rgba(255, 255, 255, .7); background: transparent; transition: background .2s, color .2s; }
    .ls-eye:hover { background: rgba(255, 255, 255, .1); color: #fff; }
    .ls-eye svg { width: 19px; height: 19px; }
    .ls-eye__shut, .ls-eye[aria-pressed="true"] .ls-eye__open { display: none; }
    .ls-eye[aria-pressed="true"] .ls-eye__shut { display: block; }
    .ls-caps { display: flex; align-items: center; gap: 6px; margin: 7px 0 0 4px; font-size: 12.5px; font-weight: 600; color: #fde68a; animation: ls-rise .3s ease backwards; }

    {{-- Security check --}}
    .ls-check { display: grid; gap: 10px; padding: 14px; border-radius: 18px; background: rgba(255, 255, 255, .05); border: 1px solid rgba(255, 255, 255, .12); }
    .ls-check__title { display: flex; align-items: center; gap: 7px; margin: 0; font-size: 12px; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; color: rgba(255, 255, 255, .72); }
    .ls-check__row { display: flex; align-items: center; gap: 10px; }
    .ls-check__row img { flex: 1; min-width: 0; max-width: 100%; height: auto; border-radius: 12px; background: #fff; object-fit: contain; }
    .ls-round { flex: none; display: grid; place-items: center; width: 44px; height: 44px; padding: 0; border-radius: 50%; cursor: pointer; color: #fff; background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .22); transition: background .2s, transform .2s; }
    .ls-round:hover { background: rgba(255, 255, 255, .2); }
    .ls-round svg { width: 18px; height: 18px; }
    .ls-round.is-turning svg { animation: ls-turn .5s ease; }
    .ls-hint { margin: 0 4px; font-size: 12.5px; line-height: 1.45; color: rgba(255, 255, 255, .6); }
    .ls-trap { position: absolute !important; left: -9999px !important; width: 1px; height: 1px; opacity: 0; }

    {{-- Sign in: a white pill with an arrow that slides; a spinner while the session is created. --}}
    .ls-go { position: relative; overflow: hidden; display: flex; align-items: center; justify-content: center; gap: 10px; width: 100%; height: 56px; margin-top: 4px; padding: 0 22px; border: 0; border-radius: 16px; cursor: pointer;
        font: inherit; font-size: 16px; font-weight: 700; letter-spacing: .01em; color: #0d1016; background: linear-gradient(180deg, #ffffff, #e6e9f0);
        box-shadow: 0 14px 34px rgba(0, 0, 0, .35), inset 0 1px 0 #fff; transition: transform .2s cubic-bezier(.3, 1.5, .5, 1), box-shadow .2s; }
    .ls-go::after { content: ""; position: absolute; inset: 0; background: linear-gradient(105deg, transparent 30%, rgba(255, 255, 255, .8) 50%, transparent 70%); transform: translateX(-120%); pointer-events: none; animation: ls-sheen 6s ease-in-out infinite 2s; }
    .ls-go:hover { transform: translateY(-2px); box-shadow: 0 20px 40px rgba(0, 0, 0, .42), inset 0 1px 0 #fff; }
    .ls-go:active { transform: translateY(1px) scale(.985); }
    .ls-go__arrow { display: grid; place-items: center; width: 30px; height: 30px; border-radius: 50%; color: #fff; background: #0d1016; transition: transform .3s cubic-bezier(.3, 1.5, .5, 1); }
    .ls-go__arrow svg { width: 16px; height: 16px; }
    .ls-go:hover .ls-go__arrow { transform: translateX(4px); }
    .ls-go__spin { display: none; width: 20px; height: 20px; border-radius: 50%; border: 2.5px solid rgba(13, 16, 22, .2); border-top-color: #0d1016; animation: ls-turn .8s linear infinite; }
    .ls-go.is-busy { cursor: progress; transform: none; }
    .ls-go.is-busy .ls-go__arrow { display: none; }
    .ls-go.is-busy .ls-go__spin { display: block; }
    .ls-go.is-busy::after { animation: ls-sheen 1.2s ease-in-out infinite; }
    body.ls-busy .ls-form > :not(:has(.ls-go)) { opacity: .55; transition: opacity .3s; }

    {{-- Single sign-on buttons (admin/directory/partials/sso-buttons uses the shared .ag-* names). --}}
    body.ls .ag-stack { display: grid; gap: 9px; }
    body.ls .ag-or { display: flex; align-items: center; gap: 12px; margin: 2px 0; font-size: 12px; font-weight: 600; letter-spacing: .14em; text-transform: uppercase; color: rgba(255, 255, 255, .55); }
    body.ls .ag-or::before, body.ls .ag-or::after { content: ""; flex: 1; height: 1px; background: rgba(255, 255, 255, .16); }
    body.ls .ag-btn { display: flex; align-items: center; justify-content: center; height: 50px; border-radius: 16px; font-size: 15px; font-weight: 600; color: #fff; text-decoration: none; background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .2); transition: background .2s, transform .2s; }
    body.ls .ag-btn:hover { background: rgba(255, 255, 255, .16); transform: translateY(-1px); }

    .ls-signup { display: flex; flex-wrap: wrap; justify-content: center; gap: 6px; margin: 0; font-size: 14px; color: rgba(255, 255, 255, .72); }
    .ls-signup a { color: #fff; font-weight: 700; text-decoration: underline; text-decoration-color: rgba(255, 255, 255, .4); text-underline-offset: 4px; }

    .ls-foot { display: grid; gap: 14px; margin-top: auto; padding-top: 18px; border-top: 1px solid rgba(255, 255, 255, .1); }
    .ls-note { display: flex; align-items: center; gap: 8px; margin: 0; font-size: 12.5px; line-height: 1.4; color: rgba(255, 255, 255, .6); }
    .ls-note svg { flex: none; }
    .ls-lang { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; color: rgba(255, 255, 255, .6); }
    .ls-lang button { cursor: pointer; padding: 6px 14px; border-radius: 99px; font: inherit; font-size: 13px; font-weight: 600; color: rgba(255, 255, 255, .85); background: transparent; border: 1px solid rgba(255, 255, 255, .18); transition: background .2s; }
    .ls-lang button:hover { background: rgba(255, 255, 255, .12); }
    .ls-lang button[aria-current="true"] { color: #0d1016; background: #fff; border-color: #fff; }

    body.ls a:focus-visible, body.ls button:focus-visible { outline: 2px solid #fff; outline-offset: 3px; }

    @keyframes ls-sheet { from { opacity: 0; transform: translateX(40px) scale(.985); filter: blur(10px); } to { opacity: 1; transform: none; filter: none; } }
    @keyframes ls-rise { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }
    @keyframes ls-shake { 10%, 90% { transform: translateX(-1px); } 20%, 80% { transform: translateX(3px); } 30%, 50%, 70% { transform: translateX(-6px); } 40%, 60% { transform: translateX(6px); } }
    @keyframes ls-turn { to { transform: rotate(360deg); } }
    @keyframes ls-sheen { 0% { transform: translateX(-120%); } 30%, 100% { transform: translateX(120%); } }
    @keyframes ls-beat { 50% { box-shadow: 0 0 2px rgba(110, 231, 183, .4); } }

    {{-- Tablets and phones: the time on top, the sheet below. --}}
    @media (max-width: 960px) {
        .ls-stage { grid-template-columns: minmax(0, 1fr); gap: 14px; padding: 12px; }
        .ls-time { align-self: auto; justify-items: center; padding: 6vh 0 0; text-align: center; }
        .ls-clock { font-size: clamp(64px, 17vw, 110px); }
        .ls-place { margin-top: 10px; }
        .ls-sheet { min-height: 0; justify-content: flex-start; padding: 28px 22px 20px; border-radius: 26px; width: 100%; max-width: 520px; justify-self: center; }
        .ls-shade { background: linear-gradient(0deg, rgba(0, 0, 0, .5) 0%, rgba(0, 0, 0, 0) 60%); }
    }
    @media (max-width: 960px) and (max-height: 760px) { .ls-time { display: none; } .ls-stage { align-content: center; } }
    @media (prefers-reduced-motion: reduce) {
        .ls-time, .ls-sheet, .ls-in, .ls-alert--error, .ls-caps, .ls-go::after, .ls-place__name::before { animation: none !important; }
        .ls-go, .ls-go__arrow, .ls-field > label, .ls-input { transition: none !important; }
        .ls-go__spin { animation-duration: 2.4s !important; }
    }
    @media (prefers-reduced-transparency: reduce) { .ls-sheet { background: #16181f; -webkit-backdrop-filter: none; backdrop-filter: none; } }
</style>
