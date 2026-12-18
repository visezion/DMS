{{--
    Modern view, Helpdesk forms: three guided sheets, restyled in place (no second copy of any form, so every route, field name, CSRF token and
    old() value is the classic one). Style only. Included by admin/helpdesk/create, settings, kb-form and kb-show.
      - data-ticket-form  "New message": a centered sheet of inset grouped rows, the subject as a big title field.
      - data-hd-settings  "Settings": one grouped section per topic, iOS switches, the SLA table as an inset list.
      - data-kb-form      "Editor": a title across the top, the metadata on the left and a tall writing surface on the right.
      - data-kb-reader    "Reader": a calm reading column.
--}}
<style>
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app :is([data-ticket-form], [data-hd-settings], [data-kb-form]) { max-width: 880px; margin-inline: auto; width: 100%; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-hd-settings] { display: grid; gap: 22px; }

    {{-- A card becomes a grouped section: its title sits above, small and quiet; the body is the inset list. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app :is([data-ticket-form], [data-hd-settings], [data-kb-form]) .ds-card,
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-hd-settings] > .ds-card {
        background: transparent !important; border: 0 !important; box-shadow: none !important; -webkit-backdrop-filter: none !important; backdrop-filter: none !important; padding: 0;
        animation: hd-sheet-in .55s var(--lg-spring) backwards;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app :is([data-ticket-form], [data-kb-form]) .ds-card:nth-of-type(2) { animation-delay: .07s; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-hd-settings] > .ds-card:nth-of-type(2) { animation-delay: .06s; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-hd-settings] > .ds-card:nth-of-type(3) { animation-delay: .12s; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app :is([data-ticket-form], [data-hd-settings], [data-kb-form]) .ds-card__header { padding: 0 8px 8px; border: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app :is([data-ticket-form], [data-hd-settings], [data-kb-form]) .ds-card__title { font-size: 13px; font-weight: 650; letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app :is([data-ticket-form], [data-hd-settings], [data-kb-form]) .ds-card__body {
        padding: 0; border-radius: var(--lg-r-lg); overflow: hidden; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur);
        border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-hd-settings] .ds-card__body > p { margin: 0; padding: 14px 20px 4px; font-size: 14px; line-height: 1.5; color: var(--lg-text-2) !important; }

    {{-- Rows: the label on the left, the control on the right, an inset separator between rows. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-ticket-form] .ds-card__body > .grid { display: block; gap: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-ticket-form] .ds-card__body > .grid > label { display: grid; grid-template-columns: minmax(110px, 34%) minmax(0, 1fr); align-items: center; gap: 4px 14px; padding: 8px 20px; margin: 0;
        font-size: 14px; font-weight: 600; color: var(--lg-text-2) !important; border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-ticket-form] .ds-card:first-of-type .ds-card__body > .grid > label:first-child { border-top: 0; grid-template-columns: 1fr; padding-top: 16px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-ticket-form] .ds-card:first-of-type .ds-card__body > .grid > label:first-child input { font-size: 24px; font-weight: 700; letter-spacing: -.02em; min-height: 54px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-ticket-form] .ds-card__body > .grid > label > :is(input, select, textarea).pr-field { background: transparent !important; border-color: transparent !important; box-shadow: none !important; padding-inline: 8px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-ticket-form] .ds-card__body > .grid > label > :is(input, select, textarea).pr-field:focus { background: rgba(255, 255, 255, .1) !important; border-color: rgba(255, 255, 255, .5) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-ticket-form] .ds-card__body > .grid > label > textarea.pr-field { grid-column: 1 / -1; min-height: 160px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-ticket-form] [data-field-error] { grid-column: 2; color: var(--lg-bad) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-ticket-form] .ds-card__body > .grid > label:has(textarea) { grid-template-columns: 1fr; }

    {{-- Settings --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-hd-settings] form { padding: 6px 20px 18px; display: grid; gap: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-hd-settings] form > label { padding: 14px 0; margin: 0; border-top: 1px solid var(--lg-sep); font-size: 15px; font-weight: 500; color: var(--lg-text) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-hd-settings] form > label:first-of-type { border-top: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-hd-settings] form > label:not(:has(input[type="checkbox"])) { display: grid; gap: 8px; font-size: 13px; font-weight: 600; color: var(--lg-text-2) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-hd-settings] form > p { padding: 10px 0; margin: 0; border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-hd-settings] form > .pr-btn, html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-hd-settings] form > button { justify-self: start; margin-top: 12px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-sla-settings] .ds-table-wrap { border: 0; background: transparent; margin: 0 -20px; overflow-x: auto; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-sla-settings] table { width: 100%; max-width: none; min-width: 460px; border-collapse: collapse; background: transparent; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-sla-settings] :is(th, td) { padding: 12px 20px; border-bottom: 1px solid var(--lg-sep); background: transparent; text-align: left; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-sla-settings] th { font-size: 12px; letter-spacing: .05em; text-transform: uppercase; color: var(--lg-text-3); font-weight: 650; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-sla-settings] td:first-child { font-weight: 650; font-size: 16px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-sla-settings] tbody tr:last-child td { border-bottom: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-sla-settings] td input.pr-field { text-align: center; font-variant-numeric: tabular-nums; max-width: 150px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-hd-settings] [data-new-link] { border-radius: var(--lg-r-md); margin: 12px 20px 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-hd-settings] code { background: rgba(255, 255, 255, .12); padding: 2px 8px; border-radius: 8px; color: var(--lg-text); }

    {{-- Editor --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-form] { max-width: 1100px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-form] .ds-card__body > .grid { display: grid; grid-template-columns: 1fr; gap: 0; padding: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-form] .ds-card__body > .grid > label { display: grid; gap: 6px; margin: 0; padding: 14px 20px; font-size: 12.5px; font-weight: 650; letter-spacing: .04em; text-transform: uppercase; color: var(--lg-text-3) !important; border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-form] .ds-card__body > .grid > label:first-child { border-top: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-form] .ds-card__body > .grid > label:first-child input { font-size: 26px; font-weight: 700; letter-spacing: -.02em; background: transparent; border-color: transparent; min-height: 56px; padding-inline: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-form] textarea.pr-field { min-height: 420px; font-size: 14.5px; line-height: 1.65; text-transform: none; letter-spacing: 0; }
    @media (min-width: 900px) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-form] .ds-card__body > .grid { grid-template-columns: 300px minmax(0, 1fr); grid-template-rows: auto auto 1fr; align-items: start; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-form] .ds-card__body > .grid > label:first-child { grid-column: 1 / -1; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-form] .ds-card__body > .grid > label:nth-child(2), html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-form] .ds-card__body > .grid > label:nth-child(3) { grid-column: 1; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-form] .ds-card__body > .grid > label:nth-child(4) { grid-column: 2; grid-row: 2 / span 2; align-self: stretch; border-left: 1px solid var(--lg-sep); }
    }

    {{-- Buttons at the foot of a sheet: capsules --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app :is([data-ticket-form], [data-kb-form]) > .flex { justify-content: flex-end; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app :is([data-ticket-form], [data-hd-settings], [data-kb-form]) :is(.pr-btn, .ds-btn, button[type="submit"]) { border-radius: 999px; min-height: 44px; padding-inline: 24px; font-weight: 650; transition: transform .25s var(--lg-spring); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app :is([data-ticket-form], [data-hd-settings], [data-kb-form]) :is(.pr-btn, .ds-btn, button[type="submit"]):active { transform: scale(.97); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-ticket-form] > .ds-alert { border-radius: var(--lg-r-md); }

    {{-- Reader --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-reader] { max-width: 760px; margin-inline: auto; width: 100%; animation: hd-sheet-in .6s var(--lg-spring) backwards; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-reader] .ds-card__body { padding: 38px clamp(20px, 5vw, 56px); border-radius: var(--lg-r-xl); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur);
        border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-reader] { background: transparent !important; border: 0 !important; box-shadow: none !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-body] { font-size: 17px !important; line-height: 1.75; color: var(--lg-text) !important; overflow-wrap: anywhere; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-body] :is(h1, h2, h3) { color: var(--lg-text); letter-spacing: -.02em; margin-top: 1.4em; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-body] h1 { font-size: 30px !important; font-weight: 750; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-body] :is(code, pre) { background: rgba(255, 255, 255, .12) !important; color: var(--lg-text) !important; border-radius: 10px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-body] pre { padding: 14px 16px !important; border: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-body] a { color: var(--lg-text); text-underline-offset: 3px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-reader] .ds-card__body > div.mt-4 { margin-top: 32px; padding-top: 18px; border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-kb-reader] .pr-btn { border-radius: 999px; min-height: 42px; padding-inline: 22px; }

    @keyframes hd-sheet-in { from { opacity: 0; transform: translateY(18px); } to { opacity: 1; transform: none; } }
    @media (max-width: 640px) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-ticket-form] .ds-card__body > .grid > label { grid-template-columns: 1fr; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app [data-ticket-form] [data-field-error] { grid-column: 1; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .hd-app :is(.ds-card, [data-kb-reader]) { animation: none !important; }
    }
</style>
