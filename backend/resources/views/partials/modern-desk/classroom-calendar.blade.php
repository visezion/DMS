{{--
    Modern view, Rooms calendar: "The week board", restyled in place (the week grid, the list of the week, the room status cards and the booking form are the
    classic markup, so every link, field name, CSRF token and old() value is unchanged). Style only. Included by admin/classroom/calendar.blade.php.
      - Rooms right now: glass tiles with a status mark (green running, amber strict) instead of tinted boxes.
      - The week: hairline hours on glass; a session is a light glass block, a strict session a dashed one, the running one carries a green rim.
      - Booking: the kind (strict session or session) is a segmented control (the radios stay real radios); the other fields are labelled rows.
--}}
<style>
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-room-status] ul li { border-radius: var(--lg-r-md) !important; background: rgba(255, 255, 255, .07) !important; border: 1px solid var(--lg-sep) !important; color: var(--lg-text) !important; position: relative; padding-left: 30px !important; animation: cr-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-room-status] ul li::before { content: ""; position: absolute; left: 12px; top: 18px; width: 9px; height: 9px; border-radius: 50%; background: #71717a; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-room-status] ul li.border-emerald-200::before { background: var(--lg-ok); animation: cr-pulse 1.8s ease-in-out infinite; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-room-status] ul li.border-amber-300::before { background: var(--lg-warn); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-room-status] ul li :is(p, strong, span) { color: var(--lg-text) !important; }

    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-calendar] { border-radius: var(--lg-r-xl) !important; padding: 22px !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-calendar] :is(h3, h4, h5) { color: var(--lg-text) !important; letter-spacing: -.02em; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-calendar] h3 { font-size: 24px; font-weight: 750; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-calendar] :is(.text-slate-500, .text-slate-600, .text-slate-700, .text-slate-900) { color: var(--lg-text-2) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-calendar] .pr-btn { border-radius: 999px; min-height: 38px; padding-inline: 18px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-calendar] .pr-btn-primary { background: var(--lg-control-on) !important; color: var(--lg-on-light) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-week-grid] { border-radius: var(--lg-r-lg); background: rgba(255, 255, 255, .04); border: 1px solid var(--lg-sep); padding: 12px 10px 8px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-week-grid] :is(.border-slate-200, .border-slate-100) { border-color: var(--lg-sep) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-day-head] { color: var(--lg-text-2) !important; padding-bottom: 8px !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-day-head].font-bold { color: var(--lg-on-light) !important; background: var(--lg-control-on); border-radius: 999px; border-bottom: 0 !important; padding: 4px 6px !important; margin-bottom: 4px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-day] a:hover, html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-day] a:focus { background: rgba(255, 255, 255, .1) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-day] > div.absolute.rounded-md { border-radius: 12px !important; background: rgba(245, 245, 247, .92) !important; color: var(--lg-on-light) !important; border: 0 !important; border-left: 4px solid #52525b !important; box-shadow: 0 6px 16px rgba(0, 0, 0, .3); padding: 4px 8px !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-day] > div.absolute.rounded-md.border-dashed { background: rgba(245, 245, 247, .72) !important; border-left-style: dashed !important; border-left-color: var(--lg-warn) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-day] > div.absolute.rounded-md.ring-2 { box-shadow: 0 0 0 2px var(--lg-ok), 0 6px 16px rgba(0, 0, 0, .3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-day] > div.absolute.rounded-md * { color: var(--lg-on-light) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-week-list] li { border-color: var(--lg-sep) !important; color: var(--lg-text) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-week-list] .divide-y > * + * { border-color: var(--lg-sep) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-ics] a:not(.pr-btn) { color: var(--lg-text) !important; }

    {{-- Booking sheet --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app #book { border-radius: var(--lg-r-xl) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app #book form > label:not(.inline-flex) { display: grid; gap: 6px; font-size: 12.5px; font-weight: 650; color: var(--lg-text-3) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app #book fieldset { display: inline-flex !important; width: fit-content; padding: 4px; gap: 2px !important; border-radius: 999px; background: rgba(255, 255, 255, .1); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app #book fieldset legend { display: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app #book fieldset label { position: relative; padding: 9px 20px; border-radius: 999px; font-size: 14px; font-weight: 650; color: var(--lg-text-2); cursor: pointer; transition: background-color .25s var(--lg-spring), color .2s ease; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app #book fieldset input[type="radio"] { position: absolute; opacity: 0; inset: 0; margin: 0; cursor: pointer; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app #book fieldset label:has(input:checked) { background: var(--lg-control-on); color: var(--lg-on-light); box-shadow: 0 4px 12px rgba(0, 0, 0, .3); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app #book fieldset label:has(input:focus-visible) { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app #book [data-no-exam-profile] { border-radius: var(--lg-r-md) !important; background: rgba(251, 191, 36, .08) !important; border-color: rgba(251, 191, 36, .5) !important; color: var(--lg-text) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app #book button[type="submit"] { border-radius: 999px; min-height: 46px; padding-inline: 30px; font-weight: 650; }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-room-status] ul li { animation: none !important; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-room-status] ul li::before { animation: none !important; }
    }
</style>
