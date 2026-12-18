{{--
    Modern view, Assets and Software usage apps: the shared pieces of the liquid-glass pages (rise-in animation, capsule buttons, segmented
    control, glass fields, inset grouped lists, status dots). Each page partial (assets-register, assets-asset, assets-licences,
    software-usage-*, ...) brings its own layout on top. Include it once per page, before the page partial. Markup-free: only CSS, and
    every selector starts with html[data-ui="modern"] so the classic view is untouched.
--}}
<style>
    html[data-ui="modern"] .mu-ak { display: grid !important; gap: 16px; margin-bottom: 18px; font-family: var(--lg-font); color: var(--lg-text); letter-spacing: -.01em; }
    html[data-ui="modern"] .mu-ak > * { min-width: 0; animation: mu-ak-rise .6s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 70ms); }
    @keyframes mu-ak-fill { from { transform: scaleX(0); } }
    @keyframes mu-ak-rise { from { opacity: 0; transform: translateY(18px) scale(.985); } }
    html[data-ui="modern"] .mu-ak :is(h1, h2, h3, h4, p, ul, ol, dl, dd, dt, figure) { margin: 0; padding: 0; }
    html[data-ui="modern"] .mu-ak :is(ul, ol) { list-style: none; }
    html[data-ui="modern"] .mu-ak a:is(:link, :visited) { color: inherit; text-decoration: none; }
    html[data-ui="modern"] .mu-ak :is(a, button, input, select, summary):focus-visible { outline: 2px solid #f5f5f7; outline-offset: 2px; }
    html[data-ui="modern"] [data-su-period-classic] { display: none !important; }
    html[data-ui="modern"] .mu-ak > header:not(.mu-lg) { background: none; border: 0; box-shadow: none; -webkit-backdrop-filter: none; backdrop-filter: none; padding: 0; }
    html[data-ui="modern"] .mu-ak-title { font-size: clamp(1.7rem, 3.4vw, 2.5rem); font-weight: 700; letter-spacing: -.035em; line-height: 1.08; color: var(--lg-text); }
    html[data-ui="modern"] .mu-ak-eyebrow { font-size: 12px; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    {{-- List pages keep the shell page header (title, description, help button); the app's own head then only adds its name as a
         section title and its actions, so the page does not show two titles. --}}
    html[data-ui="modern"] .ds-page:has([data-page-header]) .mu-ak:is([data-mu-desk="assets-register"], [data-mu-desk="assets-licences"], [data-mu-desk="assets-hardware"], [data-mu-desk="assets-clients"], [data-mu-desk="assets-software"], [data-mu-desk="assets-planning"]) > header:first-of-type :is(.mu-ak-eyebrow, .mu-ak-sub) { display: none; }
    html[data-ui="modern"] .ds-page:has([data-page-header]) .mu-ak:is([data-mu-desk="assets-register"], [data-mu-desk="assets-licences"], [data-mu-desk="assets-hardware"], [data-mu-desk="assets-clients"], [data-mu-desk="assets-software"], [data-mu-desk="assets-planning"]) > header:first-of-type .mu-ak-title { font-size: 1.35rem; letter-spacing: -.02em; }
    html[data-ui="modern"] .mu-ak-sub { font-size: 14px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-ak-glass { border-radius: var(--lg-r-lg); padding: 18px 20px; }

    html[data-ui="modern"] .mu-ak-btn { display: inline-flex; align-items: center; justify-content: center; gap: 7px; min-height: 38px; padding: 0 16px; border-radius: 99px; border: 1px solid var(--lg-border);
        background: var(--lg-control); color: var(--lg-text); font: 600 13.5px/1 var(--lg-font); cursor: pointer; -webkit-backdrop-filter: blur(12px); backdrop-filter: blur(12px);
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, .28); transition: transform .35s var(--lg-spring), background .2s, box-shadow .2s; white-space: nowrap; }
    html[data-ui="modern"] .mu-ak-btn:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .mu-ak-btn:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-ak-btn--primary { background: var(--lg-control-on); color: var(--lg-on-light) !important; border-color: transparent; box-shadow: 0 6px 18px rgba(0, 0, 0, .28); }
    html[data-ui="modern"] .mu-ak-btn--primary:hover { background: #fff; }
    html[data-ui="modern"] .mu-ak a.mu-ak-btn--primary:is(:link, :visited) { color: var(--lg-on-light); }
    html[data-ui="modern"] .mu-ak-btn--sm { min-height: 32px; padding: 0 13px; font-size: 12.5px; }

    html[data-ui="modern"] .mu-ak-seg { display: inline-flex; flex-wrap: wrap; gap: 2px; padding: 3px; border-radius: 99px; background: rgba(0, 0, 0, .28); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-ak-seg > :is(a, button) { padding: 7px 14px; border-radius: 99px; font: 600 12.5px/1 var(--lg-font); color: var(--lg-text-2); border: 0; background: none; cursor: pointer; transition: background .3s var(--lg-spring), color .2s, transform .3s var(--lg-spring); }
    html[data-ui="modern"] .mu-ak-seg > :is(a, button):active { transform: scale(.96); }
    html[data-ui="modern"] .mu-ak-seg > [aria-current="true"] { background: var(--lg-control-on) !important; background-image: none !important; color: var(--lg-on-light) !important; box-shadow: 0 2px 8px rgba(0, 0, 0, .3); }

    html[data-ui="modern"] .mu-ak-field { display: grid; gap: 5px; font-size: 12px; font-weight: 600; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-ak-field > :is(input, select, textarea) { width: 100%; min-height: 40px; padding: 0 14px; border-radius: 14px; border: 1px solid var(--lg-border); background: rgba(0, 0, 0, .3); color: var(--lg-text);
        font: 500 14px/1.2 var(--lg-font); box-shadow: inset 0 1px 2px rgba(0, 0, 0, .3); transition: border-color .2s, background .2s; }
    html[data-ui="modern"] .mu-ak-field > textarea { padding: 10px 14px; min-height: 90px; }
    html[data-ui="modern"] .mu-ak-field > :is(input, select, textarea):focus { border-color: rgba(255, 255, 255, .6); background: rgba(0, 0, 0, .42); outline: none; }
    html[data-ui="modern"] .mu-ak-field > select option { color: #0b0b0f; }
    html[data-ui="modern"] .mu-ak-field small { font-weight: 500; color: var(--lg-text-3); }

    html[data-ui="modern"] .mu-ak-group { border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .22); border: 1px solid var(--lg-sep); overflow: hidden; }
    html[data-ui="modern"] .mu-ak-group > li, html[data-ui="modern"] .mu-ak-group > div { display: flex; align-items: center; justify-content: space-between; gap: 14px; padding: 12px 16px; font-size: 14px; position: relative; }
    html[data-ui="modern"] .mu-ak-group > * + *::before { content: ""; position: absolute; top: 0; left: 16px; right: 0; height: 1px; background: var(--lg-sep); }
    html[data-ui="modern"] .mu-ak-group dt, html[data-ui="modern"] .mu-ak-group .k { color: var(--lg-text-2); font-size: 13px; flex: none; }
    html[data-ui="modern"] .mu-ak-group dd, html[data-ui="modern"] .mu-ak-group .v { text-align: right; font-weight: 600; overflow-wrap: anywhere; min-width: 0; }

    html[data-ui="modern"] .mu-ak-dot { display: inline-block; width: 9px; height: 9px; border-radius: 50%; background: var(--lg-text-3); flex: none; }
    html[data-ui="modern"] .mu-ak-dot[data-s="ok"] { background: var(--lg-ok); box-shadow: 0 0 0 3px rgba(52, 211, 153, .18); }
    html[data-ui="modern"] .mu-ak-dot[data-s="warn"] { background: var(--lg-warn); box-shadow: 0 0 0 3px rgba(251, 191, 36, .18); }
    html[data-ui="modern"] .mu-ak-dot[data-s="bad"] { background: var(--lg-bad); box-shadow: 0 0 0 3px rgba(251, 113, 133, .18); }
    html[data-ui="modern"] .mu-ak-pill { display: inline-flex; align-items: center; gap: 7px; padding: 5px 11px; border-radius: 99px; font-size: 12px; font-weight: 600; background: rgba(0, 0, 0, .3); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-ak-empty { display: grid; justify-items: center; gap: 8px; padding: 34px 16px; text-align: center; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-ak-empty strong { font-size: 17px; color: var(--lg-text); }
    html[data-ui="modern"] .mu-ak-pager nav { display: flex; justify-content: center; }
    html[data-ui="modern"] .mu-ak-pager :is(a, span) { border-radius: 99px; }

    @media (max-width: 720px) { html[data-ui="modern"] .mu-ak-glass { padding: 16px; } html[data-ui="modern"] .mu-ak-group > li, html[data-ui="modern"] .mu-ak-group > div { flex-wrap: wrap; } }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mu-ak *, html[data-ui="modern"] .mu-ak > * { animation: none !important; transition: none !important; } }
</style>
