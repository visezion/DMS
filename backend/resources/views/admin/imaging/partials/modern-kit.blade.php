{{--
    Modern view, Imaging: shared pieces of the Imaging pages that have their own layout (image show, deploy, boot environments, driver packs,
    group images, USB kits, sealed agent). Glass "sheets" (a titled section), fields that are labelled capsules, check rows, the dock for the main
    action, cartridge cards and meters. Built on the liquid glass tokens (--lg-*); black and white, color only on small status marks.
    The classic markup of each page stays inside [data-img-classic] (hidden here). Reuses .mi-btn, .mi-chip, .mi-dot, .mi-empty of modern-style.
    Entrance animations use the "backwards" fill (a "both" fill leaves a composited layer that shows as a dark band over the window blur).
--}}
@once
<style>
@keyframes mx-rise { from { opacity: 0; transform: translateY(12px) scale(.985); } }
@keyframes mx-grow { from { transform: scaleX(0); } }
@keyframes mx-drop { from { transform: scaleY(0); } }
@keyframes mx-spin { to { transform: rotate(360deg); } }

html[data-ui="modern"] .mx { display: grid; gap: 16px; font-family: var(--lg-font); color: var(--lg-text); min-width: 0; }
html[data-ui="modern"] .mx.mu-only { display: grid !important; }
html[data-ui="modern"] .mx > * { animation: mx-rise .6s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 60ms + .05s); min-width: 0; }
html[data-ui="modern"] .mx-cap { margin: 16px 4px -6px; font: 600 11.5px/1.2 var(--lg-font); letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-2); }
html[data-ui="modern"] .mx-back { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; text-decoration: none; color: var(--lg-text-2) !important; padding: 4px 6px; }
html[data-ui="modern"] .mx-back:hover { color: var(--lg-text) !important; }
html[data-ui="modern"] .mx-note { margin: 0 6px; font: 400 12.5px/1.45 var(--lg-font); color: var(--lg-text-3); }
html[data-ui="modern"] .mx a:not(.mi-btn) { color: var(--lg-text); }
html[data-ui="modern"] .mx code { font: 500 12.5px/1.4 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; padding: 1px 6px; border-radius: 6px; background: rgba(0, 0, 0, .28); overflow-wrap: anywhere; }
html[data-ui="modern"] .mx .sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }

/* ---- a glass sheet: a titled section ---- */
html[data-ui="modern"] .mx-sheet { border-radius: var(--lg-r-xl); padding: 20px 22px; min-width: 0; }
html[data-ui="modern"] .mx-sheet__head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
html[data-ui="modern"] .mx-sheet__title { margin: 0; font: 700 19px/1.2 var(--lg-font); letter-spacing: -.02em; }
html[data-ui="modern"] .mx-sheet__sub { margin: 4px 0 0; max-width: 72ch; font: 400 13.5px/1.5 var(--lg-font); color: var(--lg-text-2); }
html[data-ui="modern"] details.mx-sheet > summary { list-style: none; cursor: pointer; display: flex; align-items: center; justify-content: space-between; gap: 12px; }
html[data-ui="modern"] details.mx-sheet > summary::-webkit-details-marker { display: none; }
html[data-ui="modern"] details.mx-sheet > summary::after { content: ""; flex: none; width: 10px; height: 10px; border-right: 2px solid var(--lg-text-2); border-bottom: 2px solid var(--lg-text-2); transform: rotate(45deg); transition: transform .35s var(--lg-spring); }
html[data-ui="modern"] details.mx-sheet[open] > summary::after { transform: rotate(225deg); }
html[data-ui="modern"] details.mx-sheet > summary:focus-visible { outline: 2px solid #f4f4f5; outline-offset: 4px; border-radius: 12px; }
html[data-ui="modern"] details.mx-sheet[open] > summary { margin-bottom: 14px; }
html[data-ui="modern"] details.mx-sheet > summary .mx-sheet__head { margin: 0; flex: 1; }

/* ---- a notice plate (warnings, info), no colored block ---- */
html[data-ui="modern"] .mx-plate { display: flex; gap: 14px; align-items: flex-start; padding: 16px 20px; border-radius: var(--lg-r-lg); font: 400 13.5px/1.55 var(--lg-font); color: var(--lg-text-2); }
html[data-ui="modern"] .mx-plate strong { color: var(--lg-text); }
html[data-ui="modern"] .mx-plate .mi-dot { margin-top: 6px; }
html[data-ui="modern"] .mx-plate--warn { box-shadow: inset 3px 0 0 var(--lg-warn); }
html[data-ui="modern"] .mx-plate--bad { box-shadow: inset 3px 0 0 var(--lg-bad); }

/* ---- fields ---- */
html[data-ui="modern"] .mx-form { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 14px 16px; margin: 0; }
html[data-ui="modern"] .mx-form--2 { grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); }
html[data-ui="modern"] .mx-form > .mx-wide { grid-column: 1 / -1; }
html[data-ui="modern"] .mx-f { display: block; min-width: 0; }
html[data-ui="modern"] .mx-lbl { display: block; margin: 0 0 6px 4px; font: 600 12px/1.2 var(--lg-font); color: var(--lg-text-2); }
html[data-ui="modern"] .mx-help { display: block; margin: 6px 4px 0; font: 400 12px/1.45 var(--lg-font); color: var(--lg-text-3); }
html[data-ui="modern"] .mx-in { display: block; width: 100%; box-sizing: border-box; min-height: 42px; padding: 9px 15px; border-radius: 15px; border: 1px solid var(--lg-border); background: rgba(0, 0, 0, .22); color: var(--lg-text);
    font: 500 14px/1.3 var(--lg-font); transition: border-color .2s, background-color .2s, box-shadow .25s var(--lg-spring); }
html[data-ui="modern"] textarea.mx-in { border-radius: 18px; line-height: 1.5; resize: vertical; }
html[data-ui="modern"] select.mx-in { appearance: none; -webkit-appearance: none; padding-right: 38px; background-image: url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'><path d='M1 1.5l5 5 5-5' fill='none' stroke='%23d4d4d8' stroke-width='1.8' stroke-linecap='round' stroke-linejoin='round'/></svg>"); background-repeat: no-repeat; background-position: right 14px center; }
html[data-ui="modern"] select.mx-in[multiple] { padding: 8px; background-image: none; border-radius: 18px; }
html[data-ui="modern"] select.mx-in option { color: #0b0b0f; }
html[data-ui="modern"] .mx-in:focus { outline: none; background: rgba(0, 0, 0, .32); border-color: rgba(255, 255, 255, .6); box-shadow: 0 0 0 4px rgba(255, 255, 255, .12); }
html[data-ui="modern"] .mx-in::placeholder { color: var(--lg-text-3); }
html[data-ui="modern"] .mx-in:disabled { opacity: .5; }
html[data-ui="modern"] .mx-in--confirm { font: 700 18px/1.2 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; letter-spacing: .22em; text-transform: uppercase; text-align: center; }
html[data-ui="modern"] .mx-in--confirm::placeholder { letter-spacing: .22em; }

/* ---- check rows (a real checkbox) ---- */
html[data-ui="modern"] .mx-check { display: flex; gap: 12px; align-items: flex-start; padding: 12px 14px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); font: 400 13.5px/1.5 var(--lg-font); color: var(--lg-text-2); cursor: pointer; transition: background .2s; }
html[data-ui="modern"] .mx-check:hover { background: rgba(255, 255, 255, .1); }
html[data-ui="modern"] .mx-check input { appearance: none; -webkit-appearance: none; flex: none; width: 24px; height: 24px; margin: 0; border-radius: 8px; border: 1.5px solid rgba(255, 255, 255, .45); background: rgba(0, 0, 0, .22); display: grid; place-items: center; cursor: pointer; transition: background .25s var(--lg-spring), transform .25s var(--lg-spring); }
html[data-ui="modern"] .mx-check input::after { content: ""; width: 6px; height: 11px; margin-top: -2px; border-right: 2.5px solid #0b0b0f; border-bottom: 2.5px solid #0b0b0f; transform: rotate(45deg) scale(0); transition: transform .3s var(--lg-spring); }
html[data-ui="modern"] .mx-check input:checked { background: #f5f5f7; border-color: transparent; }
html[data-ui="modern"] .mx-check input:checked::after { transform: rotate(45deg) scale(1); }
html[data-ui="modern"] .mx-check input:focus-visible { outline: 2px solid #f4f4f5; outline-offset: 2px; }
html[data-ui="modern"] .mx-check b { color: var(--lg-text); font-weight: 600; }

/* ---- capsule buttons: .mi-btn from modern-style, plus the dock ---- */
html[data-ui="modern"] .mx .mi-btn { white-space: normal; text-align: center; }
html[data-ui="modern"] .mx .mi-btn:disabled, html[data-ui="modern"] .mx .mi-btn[aria-disabled="true"] { opacity: .45; pointer-events: none; }
html[data-ui="modern"] .mx-dock { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
html[data-ui="modern"] .mx-dock form { margin: 0; }
html[data-ui="modern"] .mx-dock--end { justify-content: flex-end; }

/* ---- cards (cartridges) ---- */
html[data-ui="modern"] .mx-cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 14px; }
html[data-ui="modern"] .mx-card { display: flex; flex-direction: column; gap: 12px; padding: 18px; border-radius: var(--lg-r-lg); min-width: 0; animation: mx-rise .55s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 55ms + .15s); transition: transform .35s var(--lg-spring); }
html[data-ui="modern"] .mx-card:hover { transform: translateY(-2px); }
html[data-ui="modern"] .mx-card[data-lit="1"] { box-shadow: 0 0 0 1.5px rgba(255, 255, 255, .55), var(--lg-shadow); }
html[data-ui="modern"] .mx-card__top { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; }
html[data-ui="modern"] .mx-card__name { margin: 0; font: 650 16.5px/1.25 var(--lg-font); letter-spacing: -.015em; overflow-wrap: anywhere; }
html[data-ui="modern"] .mx-card__sub { margin: 3px 0 0; font: 400 12.5px/1.4 var(--lg-font); color: var(--lg-text-2); overflow-wrap: anywhere; }
html[data-ui="modern"] .mx-card__foot { margin-top: auto; padding-top: 12px; border-top: 1px solid var(--lg-sep); display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
html[data-ui="modern"] .mx-card__foot form { margin: 0; }
html[data-ui="modern"] .mx-facts { display: grid; gap: 8px; margin: 0; }
html[data-ui="modern"] .mx-facts > div { display: flex; justify-content: space-between; gap: 14px; font: 400 13px/1.4 var(--lg-font); }
html[data-ui="modern"] .mx-facts dt { color: var(--lg-text-3); flex: none; }
html[data-ui="modern"] .mx-facts dd { margin: 0; text-align: right; color: var(--lg-text); overflow-wrap: anywhere; min-width: 0; }

/* ---- a meter (a slim bar that grows) ---- */
html[data-ui="modern"] .mx-meter { height: 6px; border-radius: 6px; background: rgba(255, 255, 255, .14); overflow: hidden; }
html[data-ui="modern"] .mx-meter i { display: block; height: 100%; width: var(--p, 0%); border-radius: inherit; background: #f4f4f5; transform-origin: left; animation: mx-grow .9s .25s var(--lg-spring) backwards; }
html[data-ui="modern"] .mx-meter[data-ok="1"] i { background: var(--lg-ok, #34d399); }
html[data-ui="modern"] .mx-meter-label { display: flex; justify-content: space-between; gap: 10px; margin-bottom: 6px; font: 400 12.5px/1.2 var(--lg-font); color: var(--lg-text-2); }
html[data-ui="modern"] .mx-meter-label b { color: var(--lg-text); font-weight: 600; }

/* ---- the disc mark ---- */
html[data-ui="modern"] .mx-disc { position: relative; flex: none; width: 64px; height: 64px; border-radius: 50%; background: conic-gradient(from 10deg, #f4f4f5, #a1a1aa 20%, #e4e4e7 40%, #71717a 62%, #d4d4d8 80%, #f4f4f5); box-shadow: 0 8px 20px rgba(0, 0, 0, .4), inset 0 1px 0 rgba(255, 255, 255, .8); }
html[data-ui="modern"] .mx-disc::after { content: ""; position: absolute; inset: 38%; border-radius: 50%; background: rgba(14, 14, 18, .9); box-shadow: inset 0 1px 2px rgba(0, 0, 0, .7); }
html[data-ui="modern"] .mx-disc--sm { width: 40px; height: 40px; }
html[data-ui="modern"] .mx-disc--off { background: conic-gradient(from 10deg, rgba(255, 255, 255, .22), rgba(255, 255, 255, .06) 50%, rgba(255, 255, 255, .22)); box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .2); }
html[data-ui="modern"] .mx-disc--spin { animation: mx-spin 14s linear infinite; }

/* ---- an inset list (rows) ---- */
html[data-ui="modern"] .mx-list { list-style: none; margin: 0; padding: 4px 0; border-radius: var(--lg-r-xl); overflow: hidden; }
html[data-ui="modern"] .mx-li { display: flex; align-items: center; gap: 14px; padding: 13px 20px; position: relative; min-width: 0; }
html[data-ui="modern"] .mx-li + .mx-li::before { content: ""; position: absolute; top: 0; left: 20px; right: 0; height: 1px; background: var(--lg-sep); }
html[data-ui="modern"] .mx-li__text { flex: 1; min-width: 0; }
html[data-ui="modern"] .mx-li__title { display: block; font: 600 15px/1.3 var(--lg-font); overflow-wrap: anywhere; }
html[data-ui="modern"] .mx-li__sub { display: block; margin-top: 2px; font: 400 12.5px/1.45 var(--lg-font); color: var(--lg-text-2); overflow-wrap: anywhere; }
html[data-ui="modern"] .mx-li__end { flex: none; text-align: right; font: 400 13px/1.3 var(--lg-font); color: var(--lg-text-2); }

/* ---- the classic cards that stay (uploaders): glass without the white card ---- */
html[data-ui="modern"] [data-img-keep] { border-radius: var(--lg-r-xl); }

@media (max-width: 560px) {
    html[data-ui="modern"] .mx-sheet { padding: 16px; }
    html[data-ui="modern"] .mx-form, html[data-ui="modern"] .mx-form--2 { grid-template-columns: 1fr; }
    html[data-ui="modern"] .mx-cards { grid-template-columns: 1fr; }
    html[data-ui="modern"] .mx-li { padding: 12px 16px; flex-wrap: wrap; }
}
@media (prefers-reduced-motion: reduce) {
    html[data-ui="modern"] .mx > *, html[data-ui="modern"] .mx-card, html[data-ui="modern"] .mx-meter i, html[data-ui="modern"] .mx-disc--spin { animation: none !important; }
    html[data-ui="modern"] .mx-card, html[data-ui="modern"] .mx-check, html[data-ui="modern"] .mx-check input, html[data-ui="modern"] .mx-in { transition: none; }
}
</style>
@endonce
