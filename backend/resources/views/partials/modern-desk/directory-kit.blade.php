{{--
    Modern view, Directory and Windows sign-in: the shared liquid-glass primitives of the "Contacts" app. Include it ONCE per page, right
    before the page's own .mu-only partial. Every selector starts with html[data-ui="modern"] so the classic view is untouched. The
    classes are prefixed mud- (modern directory): they are building blocks only; each page has its own layout in its own partial.
    Classic page-header blocks marked [data-dir-classic] are hidden here because every modern page draws its own large title; the section
    tabs are moved into the window sidebar by the shell, so the modern pages carry no second menu.
--}}
<style>
    html[data-ui="modern"] [data-dir-classic] { display: none !important; }
    html[data-ui="modern"] .mu-only.mud { display: block !important; color: var(--lg-text); font-family: var(--lg-font); margin-bottom: 18px; }
    html[data-ui="modern"] .mud *, html[data-ui="modern"] .mud *::before, html[data-ui="modern"] .mud *::after { box-sizing: border-box; }
    html[data-ui="modern"] .mud a:is(:link, :visited) { color: inherit; text-decoration: none; }
    html[data-ui="modern"] .mud :is(h1, h2, h3, p) { margin: 0; }
    html[data-ui="modern"] .mud :is(header, footer) { background: none !important; border: 0 !important; box-shadow: none !important; -webkit-backdrop-filter: none !important; backdrop-filter: none !important; }

    /* Large title */
    html[data-ui="modern"] .mud-title { font-size: clamp(30px, 4.2vw, 44px); line-height: 1.04; font-weight: 750; letter-spacing: -.035em; color: var(--lg-text); }
    html[data-ui="modern"] .mud-sub { margin-top: 6px; font-size: 15px; line-height: 1.45; color: var(--lg-text-2); max-width: 62ch; }
    html[data-ui="modern"] .mud-eyebrow { font-size: 12px; font-weight: 650; letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page header.mud-head { background: none !important; border-color: transparent !important; box-shadow: none !important; }
    html[data-ui="modern"] .mud-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 14px; margin-bottom: 18px; }

    /* Glass surfaces: .mu-lg plus a radius */
    html[data-ui="modern"] .mud-glass { padding: 18px; border-radius: var(--lg-r-lg); }
    html[data-ui="modern"] .mud-glass--xl { padding: 24px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .mud-glass--flush { padding: 0; overflow: hidden; }

    /* Staggered rise */
    html[data-ui="modern"] .mud-rise { animation: mud-rise .6s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 55ms); }
    @keyframes mud-rise { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: none; } }
    @keyframes mud-pulse { 0%, 100% { opacity: 1; transform: scale(1); } 50% { opacity: .45; transform: scale(.8); } }
    @keyframes mud-draw { to { stroke-dashoffset: 0; } }

    /* Capsule buttons */
    html[data-ui="modern"] .mud-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 40px; padding: 0 18px; border-radius: 999px; border: 1px solid var(--lg-border); background: var(--lg-control); color: var(--lg-text); font: 600 14px/1 var(--lg-font); cursor: pointer; text-decoration: none; transition: transform .25s var(--lg-spring), background-color .2s, box-shadow .2s; -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); }
    html[data-ui="modern"] .mud-btn:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .mud-btn:active { transform: scale(.97); }
    html[data-ui="modern"] .mud-btn:focus-visible, html[data-ui="modern"] .mud a:focus-visible, html[data-ui="modern"] .mud button:focus-visible, html[data-ui="modern"] .mud summary:focus-visible { outline: 2px solid #f5f5f7; outline-offset: 2px; }
    html[data-ui="modern"] .mud-btn--primary { background: var(--lg-control-on); color: var(--lg-on-light) !important; border-color: transparent; }
    html[data-ui="modern"] .mud-btn--primary:hover { background: #fff; }
    html[data-ui="modern"] .mud-btn--danger { color: var(--lg-bad); }
    html[data-ui="modern"] .mud-btn--sm { min-height: 32px; padding: 0 13px; font-size: 13px; }
    html[data-ui="modern"] .mud-btn[disabled] { opacity: .5; pointer-events: none; }
    html[data-ui="modern"] .mud-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }

    /* Segmented control (links or radios) */
    html[data-ui="modern"] .mud-seg { display: inline-flex; flex-wrap: wrap; gap: 2px; padding: 3px; border-radius: 999px; background: rgba(0, 0, 0, .28); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mud-seg > :is(a, button) { padding: 7px 15px; border-radius: 999px; font: 600 13px/1.1 var(--lg-font); color: var(--lg-text-2); background: none; border: 0; cursor: pointer; transition: background-color .25s var(--lg-spring), color .2s; }
    html[data-ui="modern"] .mud-seg > .is-on { background: var(--lg-control-on); color: var(--lg-on-light) !important; }

    /* Inset grouped list */
    html[data-ui="modern"] .mud-group { margin: 0; padding: 0; list-style: none; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .07); border: 1px solid var(--lg-sep); overflow: hidden; }
    html[data-ui="modern"] .mud-group > li, html[data-ui="modern"] .mud-group > .mud-row { position: relative; display: flex; align-items: center; gap: 12px; padding: 12px 16px; min-height: 52px; }
    html[data-ui="modern"] .mud-group > li + li::before, html[data-ui="modern"] .mud-group > .mud-row + .mud-row::before { content: ""; position: absolute; top: 0; left: 16px; right: 0; height: 1px; background: var(--lg-sep); }
    html[data-ui="modern"] .mud-row__main { min-width: 0; flex: 1 1 auto; display: grid; gap: 2px; }
    html[data-ui="modern"] .mud-row__main strong { font-weight: 600; font-size: 15px; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mud-row__main small { font-size: 13px; color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mud-group a.mud-row:hover, html[data-ui="modern"] .mud-group > li > a:hover { background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mud .mud-group-label { margin: 18px 0 8px 6px; font-size: 12px; font-weight: 650; letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); }

    /* Fields (guided form): label above, big inset input */
    html[data-ui="modern"] .mud-form { display: grid; gap: 12px; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); }
    html[data-ui="modern"] .mud-form .mud-wide { grid-column: 1 / -1; }
    html[data-ui="modern"] .mud-field { display: grid; gap: 6px; font-size: 12.5px; font-weight: 600; color: var(--lg-text-2); }
    html[data-ui="modern"] .mud-field :is(input:not([type="checkbox"]):not([type="radio"]), select, textarea) { width: 100%; min-height: 44px; padding: 10px 14px; border-radius: 14px; font: 500 15px/1.3 var(--lg-font); }
    html[data-ui="modern"] .mud-field textarea { min-height: 96px; }
    html[data-ui="modern"] .mud-err { font-size: 12.5px; color: var(--lg-bad); font-weight: 500; }
    html[data-ui="modern"] .mud-hint { font-size: 13px; line-height: 1.45; color: var(--lg-text-3); }

    /* Chips with a status dot (color only on the dot) */
    html[data-ui="modern"] .mud-chip { display: inline-flex; align-items: center; gap: 7px; padding: 4px 11px; border-radius: 999px; background: rgba(255, 255, 255, .1); border: 1px solid var(--lg-sep); font-size: 12.5px; font-weight: 600; color: var(--lg-text); white-space: nowrap; }
    html[data-ui="modern"] .mud-chip[data-tone]::before { content: ""; width: 8px; height: 8px; border-radius: 50%; background: #a1a1aa; }
    html[data-ui="modern"] .mud-chip[data-tone="success"]::before { background: var(--lg-ok); }
    html[data-ui="modern"] .mud-chip[data-tone="warning"]::before { background: var(--lg-warn); animation: mud-pulse 2s ease-in-out infinite; }
    html[data-ui="modern"] .mud-chip[data-tone="danger"]::before { background: var(--lg-bad); }

    /* Avatar (black and white, initials) */
    html[data-ui="modern"] .mud-av { flex: none; display: grid; place-items: center; width: 44px; height: 44px; border-radius: 50%; background: linear-gradient(145deg, #e4e4e7, #71717a); color: #0b0b0f; font: 700 15px/1 var(--lg-font); letter-spacing: -.02em; box-shadow: inset 0 1px 0 rgba(255, 255, 255, .6), 0 4px 12px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .mud-av--lg { width: 84px; height: 84px; font-size: 30px; }

    /* Sheet: a <details> that opens as a glass panel (add forms live here) */
    html[data-ui="modern"] .mud-sheet > summary { list-style: none; cursor: pointer; }
    html[data-ui="modern"] .mud-sheet > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] .mud-sheet[open] > .mud-sheet__body { animation: mud-rise .45s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mud-sheet__body { margin-top: 12px; }
    html[data-ui="modern"] .mud-sheet__body.mud-glass { background: rgba(20, 20, 26, .94); }

    /* iOS switch */
    html[data-ui="modern"] .mud-switch { position: relative; flex: none; width: 51px; height: 31px; }
    html[data-ui="modern"] .mud-switch input { position: absolute; inset: 0; opacity: 0; margin: 0; cursor: pointer; z-index: 2; }
    html[data-ui="modern"] .mud-switch i { position: absolute; inset: 0; border-radius: 999px; background: rgba(255, 255, 255, .22); transition: background-color .25s; }
    html[data-ui="modern"] .mud-switch i::after { content: ""; position: absolute; top: 2px; left: 2px; width: 27px; height: 27px; border-radius: 50%; background: #fff; box-shadow: 0 2px 6px rgba(0, 0, 0, .35); transition: transform .3s var(--lg-spring); }
    html[data-ui="modern"] .mud-switch input:checked + i { background: var(--lg-control-on); }
    html[data-ui="modern"] .mud-switch input:checked + i::after { background: var(--lg-on-light, #0b0b0f); }
    html[data-ui="modern"] .mud-switch input:checked + i::after { transform: translateX(20px); }
    html[data-ui="modern"] .mud-switch input:focus-visible + i { outline: 2px solid #f5f5f7; outline-offset: 2px; }

    /* Empty state */
    html[data-ui="modern"] .mud-empty { display: grid; justify-items: center; gap: 8px; padding: 34px 20px; text-align: center; color: var(--lg-text-2); }
    html[data-ui="modern"] .mud-empty h3 { font-size: 18px; font-weight: 650; color: var(--lg-text); }
    html[data-ui="modern"] .mud-empty p { max-width: 46ch; font-size: 14px; line-height: 1.5; }
    html[data-ui="modern"] .mud-pager { margin-top: 14px; }

    @media (max-width: 760px) {
        html[data-ui="modern"] .mud-glass--xl { padding: 18px; }
        html[data-ui="modern"] .mud-group > li, html[data-ui="modern"] .mud-group > .mud-row { flex-wrap: wrap; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mud-rise, html[data-ui="modern"] .mud-sheet[open] > .mud-sheet__body { animation: none !important; }
        html[data-ui="modern"] .mud-chip::before { animation: none !important; }
        html[data-ui="modern"] .mud-btn, html[data-ui="modern"] .mud-switch i, html[data-ui="modern"] .mud-switch i::after { transition: none !important; }
    }
</style>
<script>
    (function () {
        if (window.__mudInvalidOpen) return;
        window.__mudInvalidOpen = true;
        // A required field inside a closed sheet cannot be focused: open the sheet and focus the field instead.
        document.addEventListener('invalid', function (e) {
            var d = e.target.closest && e.target.closest('details:not([open])');
            if (!d) return;
            d.open = true;
            setTimeout(function () { try { e.target.focus(); } catch (x) {} }, 0);
        }, true);
    })();
</script>
