{{--
    Modern view, Rooms and PCs, Room profiles: the two management pages, restyled in place (no second copy of any form, so every route, field name,
    CSRF token, old() value and delete confirmation is the classic one). Style only; the small seat strip of a room is the one modern-only block
    (partials/modern-desk/classroom-roomseats, included by rooms.blade.php). Included by admin/classroom/rooms and profiles.
      - Rooms: every room is a "bay" sheet that opens with its seat strip (one dot per seat, lit for a PC placed in the room); the PCs of the room
        are a grid of pill-shaped choices with a seat field; the delete row sits at the foot as a quiet red-marked row.
      - Profiles: every profile is a sheet of labelled rows; the on/off options are iOS switches (data-switches).
--}}
<style>
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app :is([data-room-row], [data-profile-row], [data-new-room], [data-new-profile]) { border-radius: var(--lg-r-xl) !important; animation: cr-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app :is([data-room-row], [data-profile-row]) .ds-card__title { font-size: 22px; font-weight: 700; letter-spacing: -.025em; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app :is([data-room-form], [data-profile-form]) { gap: 0 16px !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app :is([data-room-form], [data-profile-form]) > label { display: grid; gap: 6px; align-content: start; padding: 10px 0; font-size: 12.5px; font-weight: 650; letter-spacing: .03em; color: var(--lg-text-3) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app :is([data-room-form], [data-profile-form]) textarea.pr-field { min-height: 84px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app :is([data-room-form], [data-profile-form]) > :is(div:last-child) { padding-top: 12px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app :is([data-room-form], [data-profile-form]) button[type="submit"] { border-radius: 999px; min-height: 46px; padding-inline: 28px; font-weight: 650; transition: transform .25s var(--lg-spring); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app :is([data-room-form], [data-profile-form]) button[type="submit"]:active { transform: scale(.97); }

    {{-- Rooms: the PC choices as pills --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-room-form] fieldset { border-radius: var(--lg-r-md); border: 1px solid var(--lg-sep); background: rgba(255, 255, 255, .05); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-room-form] fieldset legend { color: var(--lg-text-2) !important; font-size: 12.5px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-room-form] fieldset .grid { gap: 8px !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-room-form] fieldset label { padding: 6px 12px; border-radius: 999px; background: rgba(255, 255, 255, .07); border: 1px solid var(--lg-sep); color: var(--lg-text) !important; font-size: 13.5px; transition: background-color .2s ease, border-color .2s ease; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-room-form] fieldset label:has(input[type="checkbox"]:checked) { background: rgba(255, 255, 255, .2); border-color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-room-form] fieldset label.text-slate-400 { opacity: .5; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-room-form] fieldset .pr-field { min-height: 32px !important; padding: 4px 10px !important; font-size: 13px !important; margin-left: auto; }

    {{-- Seat strip --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rs.mu-only { display: flex !important; flex-wrap: wrap; align-items: center; gap: 12px 18px; margin: 4px 0 6px; padding: 12px 16px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); border: 1px solid var(--lg-sep); color: var(--lg-text); font-family: var(--lg-font); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rs__dots { display: flex; flex-wrap: wrap; gap: 6px; flex: 1 1 220px; min-width: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rs__dots i { width: 14px; height: 14px; border-radius: 5px; background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .14); animation: cr-lamp .45s var(--lg-spring) backwards; animation-delay: calc(var(--k, 0) * 14ms); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rs__dots i[data-on] { background: #f4f4f5; border-color: #fff; box-shadow: 0 0 10px rgba(255, 255, 255, .35); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rs__txt { display: grid; font-size: 13.5px; color: var(--lg-text-2); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rs__txt b { font-size: 20px; font-weight: 750; letter-spacing: -.03em; color: var(--lg-text); font-variant-numeric: tabular-nums; }

    {{-- Delete row: quiet, red-marked --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app :is([data-room-row], [data-profile-row]) .rounded-xl.border-rose-300 { border: 1px solid rgba(251, 113, 133, .45) !important; background: rgba(251, 113, 133, .07); border-radius: var(--lg-r-md) !important; color: var(--lg-text); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app :is([data-room-row], [data-profile-row]) .rounded-xl.border-rose-300 .pr-btn { border-radius: 999px; color: var(--lg-bad) !important; border-color: rgba(251, 113, 133, .55) !important; }

    {{-- Profiles: the option group as switches, the note as a sheet --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-profile-form] [data-switches] { display: grid; gap: 0; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); border: 1px solid var(--lg-sep); margin-block: 10px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-profile-form] [data-switches] > label { padding: 14px 18px; font-size: 15px; color: var(--lg-text) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-profile-form] [data-switches] > label + label { border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app [data-limits-note] { border-radius: var(--lg-r-lg); border: 1px solid rgba(251, 191, 36, .5) !important; background: var(--lg-fill), var(--lg-tint) !important; }

    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-app :is([data-room-row], [data-profile-row], [data-new-room], [data-new-profile], .cr-rs__dots i) { animation: none !important; }
    }
</style>
