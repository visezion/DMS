{{--
    Modern view, Printing: shared pieces of the Print Room pages that have their own layout (settings, servers, PaperCut client, shared printers, the
    printer form and the print profile form). Inset glass groups, switch rows, capsule buttons, the dock that holds the main action, the LED marks.
    Built on the liquid glass tokens (--lg-*) of partials/modern-ui.blade.php; black and white, color only on the status LEDs.
    The classic markup of each page stays in the page inside [data-pk-classic] and is hidden here. Included once per page (@once).
--}}
@once
<style>
html[data-ui="modern"] [data-pk-classic] { display: none !important; }
/* A "backwards" fill leaves no composited layer behind (a "both" fill shows as a dark band over the window blur). */
html[data-ui="modern"] [data-printing-page] > * { animation-fill-mode: backwards; }
@keyframes pk-rise { from { opacity: 0; transform: translateY(12px) scale(.985); } }
@keyframes pk-led { 0% { box-shadow: 0 0 0 0 rgba(255, 255, 255, .45); } 100% { box-shadow: 0 0 0 8px rgba(255, 255, 255, 0); } }
@keyframes pk-led-ok { 0% { box-shadow: 0 0 0 0 rgba(52, 211, 153, .55); } 100% { box-shadow: 0 0 0 9px rgba(52, 211, 153, 0); } }
@keyframes pk-draw { from { transform: scaleY(0); } }

html[data-ui="modern"] .pk { display: grid; gap: 16px; font-family: var(--lg-font); color: var(--lg-text); }
html[data-ui="modern"] .pk > * { animation: pk-rise .6s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 60ms + .05s); }
html[data-ui="modern"] .pk > form.pk { margin-bottom: 14px; }
html[data-ui="modern"] .pk-cap { margin: 8px 4px -6px; font: 600 11.5px/1.2 var(--lg-font); letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-2); }
html[data-ui="modern"] .pk-note { margin: 0 6px; font: 400 12.5px/1.45 var(--lg-font); color: var(--lg-text-3); }
html[data-ui="modern"] .pk-note a, html[data-ui="modern"] .pk-sub a { color: var(--lg-text); }

/* ---- inset grouped list ---- */
html[data-ui="modern"] .pk-group { list-style: none; margin: 0; padding: 4px 0; border-radius: var(--lg-r-xl); overflow: hidden; }
html[data-ui="modern"] .pk-row { display: flex; align-items: center; gap: 14px; padding: 14px 18px; position: relative; min-width: 0; }
html[data-ui="modern"] .pk-row + .pk-row::before { content: ""; position: absolute; top: 0; left: 18px; right: 0; height: 1px; background: var(--lg-sep); }
html[data-ui="modern"] .pk-row__text { flex: 1; min-width: 0; }
html[data-ui="modern"] .pk-row__title { display: block; font: 600 15px/1.3 var(--lg-font); letter-spacing: -.01em; color: var(--lg-text); overflow-wrap: anywhere; }
html[data-ui="modern"] .pk-row__sub { display: block; margin-top: 2px; font: 400 12.5px/1.45 var(--lg-font); color: var(--lg-text-2); overflow-wrap: anywhere; }
html[data-ui="modern"] .pk-row__sub a { color: var(--lg-text); }
html[data-ui="modern"] .pk-row--stack { flex-direction: column; align-items: stretch; gap: 8px; }
html[data-ui="modern"] .pk-row .pk-field { flex: 0 1 340px; min-width: 0; }
html[data-ui="modern"] .pk-row--stack .pk-field { flex: none; }

html[data-ui="modern"] .pk .sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }

/* ---- fields ---- */
html[data-ui="modern"] .pk-field { display: block; width: 100%; box-sizing: border-box; min-height: 40px; padding: 9px 14px; border-radius: 14px; border: 1px solid var(--lg-border); background: rgba(0, 0, 0, .22); color: var(--lg-text); font: 500 14px/1.3 var(--lg-font); }
html[data-ui="modern"] select.pk-field { appearance: none; -webkit-appearance: none; padding-right: 36px; background-image: url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'><path d='M1 1.5l5 5 5-5' fill='none' stroke='%23d4d4d8' stroke-width='1.8' stroke-linecap='round' stroke-linejoin='round'/></svg>"); background-repeat: no-repeat; background-position: right 14px center; }
html[data-ui="modern"] .pk-field:focus-visible { outline: 2px solid #f4f4f5; outline-offset: 1px; }
html[data-ui="modern"] .pk-field[aria-invalid="true"], html[data-ui="modern"] .pk-field.is-bad { border-color: var(--lg-bad); }
html[data-ui="modern"] .pk-field:disabled { opacity: .5; }
html[data-ui="modern"] .pk-lbl { display: block; margin: 0 0 6px 4px; font: 600 12px/1.2 var(--lg-font); color: var(--lg-text-2); }
html[data-ui="modern"] .pk-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; padding: 4px 18px 16px; }
html[data-ui="modern"] .pk-err { margin: 5px 4px 0; font: 500 12px/1.3 var(--lg-font); color: var(--lg-bad); }

/* ---- switch (a real checkbox) ---- */
html[data-ui="modern"] .pk-switch { appearance: none; -webkit-appearance: none; flex: none; width: 52px; height: 32px; margin: 0; border-radius: 999px; background: rgba(255, 255, 255, .16); border: 1px solid var(--lg-border); position: relative; cursor: pointer; transition: background .3s var(--lg-spring); }
html[data-ui="modern"] .pk-switch::after { content: ""; position: absolute; top: 2px; left: 2px; width: 26px; height: 26px; border-radius: 50%; background: #f5f5f7; box-shadow: 0 2px 6px rgba(0, 0, 0, .4); transition: transform .35s var(--lg-spring); }
html[data-ui="modern"] .pk-switch:checked { background: var(--lg-control-on); border-color: transparent; }
html[data-ui="modern"] .pk-switch:checked::after { background: var(--lg-on-light, #0b0b0f); }
html[data-ui="modern"] .pk-switch:checked::after { transform: translateX(20px); }
html[data-ui="modern"] .pk-switch:focus-visible { outline: 2px solid #f4f4f5; outline-offset: 2px; }
html[data-ui="modern"] .pk-switch:disabled { opacity: .5; cursor: not-allowed; }

/* ---- capsule buttons, the dock ---- */
html[data-ui="modern"] .pk-btn { display: inline-flex; align-items: center; justify-content: center; gap: 7px; min-height: 38px; padding: 0 18px; border-radius: 999px; border: 1px solid var(--lg-border); background: var(--lg-control); color: var(--lg-text); font: 600 13.5px/1 var(--lg-font); text-decoration: none; cursor: pointer; transition: transform .25s var(--lg-spring), background .2s; }
html[data-ui="modern"] .pk-btn:hover { background: rgba(255, 255, 255, .2); }
html[data-ui="modern"] .pk-btn:active { transform: scale(.97); }
html[data-ui="modern"] .pk-btn:focus-visible { outline: 2px solid #f4f4f5; outline-offset: 2px; }
html[data-ui="modern"] .pk-btn { white-space: normal; text-align: center; padding-top: 6px; padding-bottom: 6px; }
html[data-ui="modern"] .pk-btn--primary { background: #f5f5f7; color: #0b0b0f; border-color: transparent; }
html[data-ui="modern"] .pk-btn--primary:hover { background: #fff; }
html[data-ui="modern"] .pk-btn--danger { color: var(--lg-bad); }
html[data-ui="modern"] .pk-btn--sm { min-height: 32px; padding: 0 14px; font-size: 12.5px; }
html[data-ui="modern"] .pk-btn:disabled, html[data-ui="modern"] .pk-btn[aria-disabled="true"] { opacity: .45; pointer-events: none; }
html[data-ui="modern"] .pk-dock { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; position: sticky; bottom: 12px; background: rgba(20, 20, 26, .9) !important; z-index: 5; padding: 10px 12px; border-radius: 999px; width: fit-content; max-width: 100%; }

/* ---- LED and chips ---- */
html[data-ui="modern"] .pk-led { flex: none; width: 10px; height: 10px; border-radius: 50%; background: #71717a; }
html[data-ui="modern"] .pk-led--ok { background: var(--lg-ok); animation: pk-led-ok 2.4s ease-out infinite; }
html[data-ui="modern"] .pk-led--warn { background: var(--lg-warn); }
html[data-ui="modern"] .pk-led--bad { background: var(--lg-bad); }
html[data-ui="modern"] .pk-chip { display: inline-flex; align-items: center; gap: 6px; padding: 5px 11px; border-radius: 999px; background: rgba(255, 255, 255, .1); font: 600 12px/1 var(--lg-font); color: var(--lg-text); }
html[data-ui="modern"] .pk-empty { padding: 34px 22px; text-align: center; border-radius: var(--lg-r-xl); }
html[data-ui="modern"] .pk-empty h3 { margin: 10px 0 4px; font: 700 20px/1.2 var(--lg-font); letter-spacing: -.02em; }
html[data-ui="modern"] .pk-empty p { margin: 0 auto 14px; max-width: 48ch; font: 400 14px/1.45 var(--lg-font); color: var(--lg-text-2); }

/* ---- radio tiles (two or three big choices) ---- */
html[data-ui="modern"] .pk-tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 10px; padding: 14px 18px 16px; border: 0; margin: 0; min-width: 0; }
html[data-ui="modern"] .pk-tile { position: relative; display: block; cursor: pointer; }
html[data-ui="modern"] .pk-tile input { position: absolute; opacity: 0; inset: 0; margin: 0; cursor: pointer; }
html[data-ui="modern"] .pk-tile > span { display: block; height: 100%; padding: 14px 16px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); border: 1px solid transparent; transition: background .3s var(--lg-spring), border-color .2s, transform .25s var(--lg-spring); }
html[data-ui="modern"] .pk-tile b { display: block; font: 650 15px/1.3 var(--lg-font); }
html[data-ui="modern"] .pk-tile em { display: block; margin-top: 4px; font: 400 12.5px/1.4 var(--lg-font); font-style: normal; color: var(--lg-text-2); }
html[data-ui="modern"] .pk-tile input:checked + span { background: #f5f5f7; color: #0b0b0f; box-shadow: 0 6px 18px rgba(0, 0, 0, .3); }
html[data-ui="modern"] .pk-tile input:checked + span em { color: #3f3f46; }
html[data-ui="modern"] .pk-tile input:focus-visible + span { outline: 2px solid #f4f4f5; outline-offset: 2px; }
html[data-ui="modern"] .pk-tile input:disabled + span { opacity: .55; }
html[data-ui="modern"] .pk-tile:active > span { transform: scale(.98); }

@media (max-width: 640px) {
    html[data-ui="modern"] .pk-row { flex-wrap: wrap; padding: 12px 14px; }
    html[data-ui="modern"] .pk-row .pk-field { flex-basis: 100%; }
    html[data-ui="modern"] .pk-grid, html[data-ui="modern"] .pk-tiles { padding-left: 14px; padding-right: 14px; }
    html[data-ui="modern"] .pk-dock { border-radius: var(--lg-r-lg); width: auto; }
}
@media (prefers-reduced-motion: reduce) {
    html[data-ui="modern"] .pk > *, html[data-ui="modern"] .pk-led--ok { animation: none !important; }
    html[data-ui="modern"] .pk-btn, html[data-ui="modern"] .pk-switch, html[data-ui="modern"] .pk-switch::after, html[data-ui="modern"] .pk-tile > span { transition: none; }
}
</style>
@endonce
