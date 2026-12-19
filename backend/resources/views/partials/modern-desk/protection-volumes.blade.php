{{--
    Modern view, Workstation Protection > Settings > Protected drives: the "drive bay". The table of volumes is drawn as a bay of drive cards (a big drive
    letter, the device and its state, "Now" and "Next restart" as two lit flags, the driver, free space and the overlay as bars) and the "Change a volume
    on the selected devices" form is a glass sheet above it. It is the same table and the same form (same fields, same select-all and counter script),
    only laid out differently; the numbers sit in the status strip above (partials/modern-desk/protection-admin-strip). Modern view only: the captions
    are .mu-only spans inside the cells; every rule starts with html[data-ui="modern"].
    Included by admin/protection/volumes.blade.php.
--}}
@once
<style>
    html[data-ui="modern"] .vol-filter, html[data-ui="modern"] .vol-bay { border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .vol-filter .pr-label { font-size: 12px; font-weight: 650; color: var(--lg-text-2); letter-spacing: .01em; }
    html[data-ui="modern"] .vol-bulk { border-radius: var(--lg-r-lg); background: rgba(0, 0, 0, .22) !important; border: 1px solid var(--lg-sep) !important; padding: 18px !important; }
    html[data-ui="modern"] .vol-bulk [data-native-notice] { background: rgba(255, 255, 255, .08) !important; border-color: var(--lg-border) !important; color: var(--lg-text) !important; border-radius: var(--lg-r-md); }
    html[data-ui="modern"] .vol-bulk [data-native-notice] * { color: inherit !important; }

    html[data-ui="modern"] .vol-bulk .pr-btn-caution { background: #f5f5f7 !important; color: var(--lg-on-light) !important; border-color: #fff !important; }
    html[data-ui="modern"] .vol-bulk .pr-btn-caution:disabled { opacity: .45; }
    html[data-ui="modern"] .vol-wrap { overflow: visible; }
    html[data-ui="modern"] .vol-table { display: block; min-width: 0; width: 100%; border: 0; background: none; }
    html[data-ui="modern"] .vol-table thead { display: block; margin-bottom: 10px; }
    html[data-ui="modern"] .vol-table thead tr { display: flex; align-items: center; gap: 10px; border: 0; background: none; }
    html[data-ui="modern"] .vol-table thead th { display: none; padding: 0; border: 0; background: none; }
    html[data-ui="modern"] .vol-table thead th.vol-th-pick { display: flex; align-items: center; gap: 10px; width: auto; }
    html[data-ui="modern"] .vol-table thead .vol-k { font-size: 13px; font-weight: 600; color: var(--lg-text-2); }
    html[data-ui="modern"] .vol-table tbody { display: grid; grid-template-columns: repeat(auto-fill, minmax(310px, 1fr)); gap: 12px; }
    html[data-ui="modern"] .vol-table tbody tr { position: relative; isolation: isolate; display: grid; grid-template-columns: auto minmax(0, 1fr) minmax(0, 1fr) auto; grid-template-areas: "pick dev dev letter" "pick status status letter" "now now next next" "driver driver driver driver" "free free free free" "overlay overlay overlay overlay" "fs fs seen seen"; gap: 10px 12px; align-items: start; padding: 16px 18px; border-radius: var(--lg-r-lg); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); transition: transform .35s var(--lg-spring); animation: vol-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"] .vol-table tbody tr::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .vol-table tbody tr:hover { transform: translateY(-2px); }
    html[data-ui="modern"] .vol-table tbody tr:has(input:checked) { border-color: #fff; box-shadow: 0 0 0 1px #fff, var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"] .vol-table tbody tr:nth-child(2) { animation-delay: .04s; }
    html[data-ui="modern"] .vol-table tbody tr:nth-child(3) { animation-delay: .08s; }
    html[data-ui="modern"] .vol-table tbody tr:nth-child(4) { animation-delay: .12s; }
    html[data-ui="modern"] .vol-table tbody tr:nth-child(n+5) { animation-delay: .16s; }
    html[data-ui="modern"] .vol-table td { display: block; min-width: 0; padding: 0; border: 0 !important; box-shadow: none !important; background: none; font-size: 13.5px; color: var(--lg-text); }
    html[data-ui="modern"] .vol-table :is(td, th)::after { content: none !important; display: none !important; }
    html[data-ui="modern"] .vol-c-pick { grid-area: pick; padding-top: 3px !important; }
    html[data-ui="modern"] .vol-c-dev { grid-area: dev; font-size: 16px !important; overflow-wrap: anywhere; }
    html[data-ui="modern"] .vol-c-dev a { font-weight: 650; letter-spacing: -.015em; color: var(--lg-text); }
    html[data-ui="modern"] .vol-c-status { grid-area: status; }
    html[data-ui="modern"] .vol-c-letter { grid-area: letter; display: grid !important; place-items: center; width: 54px; height: 54px; border-radius: 16px; background: var(--lg-control); border: 1px solid var(--lg-border); font-size: 19px !important; font-weight: 700 !important; letter-spacing: -.02em; }
    html[data-ui="modern"] .vol-c-now, html[data-ui="modern"] .vol-c-next { padding: 9px 12px !important; border-radius: 14px; background: rgba(0, 0, 0, .2); font-weight: 650; position: relative; padding-left: 28px !important; }
    html[data-ui="modern"] .vol-c-now { grid-area: now; }
    html[data-ui="modern"] .vol-c-next { grid-area: next; }
    html[data-ui="modern"] .vol-c-now::before, html[data-ui="modern"] .vol-c-next::before { content: ""; position: absolute; left: 11px; top: 21px; width: 8px; height: 8px; border-radius: 50%; background: var(--lg-text-3); }
    html[data-ui="modern"] .vol-c-now[data-flag="on"]::before, html[data-ui="modern"] .vol-c-next[data-flag="on"]::before { background: var(--lg-ok); }
    html[data-ui="modern"] .vol-c-now[data-flag="off"]::before, html[data-ui="modern"] .vol-c-next[data-flag="off"]::before { background: var(--lg-warn); }
    html[data-ui="modern"] .vol-c-driver { grid-area: driver; }
    html[data-ui="modern"] .vol-c-free { grid-area: free; }
    html[data-ui="modern"] .vol-c-overlay { grid-area: overlay; }
    html[data-ui="modern"] .vol-c-fs { grid-area: fs; }
    html[data-ui="modern"] .vol-c-seen { grid-area: seen; }
    html[data-ui="modern"] .vol-c-fs, html[data-ui="modern"] .vol-c-seen { color: var(--lg-text-2) !important; }
    html[data-ui="modern"] .mu-only.vol-k { display: block !important; }
    html[data-ui="modern"] .vol-k { display: block; margin-bottom: 3px; font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .vol-table tbody tr[data-state="offline"] .vol-c-dev a, html[data-ui="modern"] .vol-table tbody tr[data-state="unknown"] .vol-c-dev a { opacity: .75; }
    @keyframes vol-rise { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: none; } }
    @media (max-width: 640px) {
        html[data-ui="modern"] .vol-table tbody { grid-template-columns: minmax(0, 1fr); }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .vol-table tbody tr { animation: none !important; transition: none !important; }
    }
</style>
@endonce
