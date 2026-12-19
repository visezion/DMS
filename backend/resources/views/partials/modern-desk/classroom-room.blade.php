{{--
    Modern view, Rooms live view: "The seating plan". The room is a plan of its seats seen from the front: every PC is a small monitor tile that is
    lit while the PC is online, frosted with a padlock while its screen is locked, dark while it is offline, and names the person signed in. A glass
    ribbon on top says which session is running and counts PCs online, screens locked and people signed in (updated by the live refresh of the page).
    The teacher controls (lock, unlock, message, sign out, restart, shut down, end session) are the classic buttons of the classic form, kept with
    their own confirmations and permission check ($controls) and docked at the bottom as one glass bar, so no action is copied or moved.
    Included by admin/classroom/room.blade.php, so it reads that view's $run, $devs, $onlineN, $lockedN, $signedN. This screen never shows the content
    of a student screen. Shown only in the modern view (.mu-only); it replaces the classic header and number cards (data-room-header, data-room-summary).
--}}
<section class="mu-only cr-rm" data-mu-desk="classroom-room" aria-label="Live room" data-state="{{ $run ? ($run->exam_mode ? 'strict' : 'running') : 'idle' }}">
    <div class="cr-rm__now">
        <span class="cr-rm__live" aria-hidden="true"><i></i></span>
        <div class="cr-rm__title">
            @if ($run)
                <strong translate="no">{{ $run->title }}</strong>
                <span><span>until</span> <span translate="no">{{ $run->ends_at->timezone(config('app.timezone'))->format('H:i') }}</span></span>
                @if ($run->exam_mode)<em class="cr-rm__strict"><i aria-hidden="true"></i><span>strict mode</span></em>@endif
            @else
                <strong>No session is running in this room.</strong>
            @endif
        </div>
    </div>
    <dl class="cr-rm__counts">
        <div><dd translate="no"><b data-mu-room-count="online">{{ $onlineN }}</b> / <b data-mu-room-count="total">{{ $devs->count() }}</b></dd><dt>PCs online</dt></div>
        <div><dd translate="no"><b data-mu-room-count="locked">{{ $lockedN }}</b></dd><dt>Screens locked</dt></div>
        <div><dd translate="no"><b data-mu-room-count="signed">{{ $signedN }}</b></dd><dt>Users signed in</dt></div>
    </dl>
</section>

<style>
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm.mu-only { display: flex !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-room-header], html[data-ui="modern"][data-theme] body.admin-layout-shell [data-room-summary] { display: none !important; }

    {{-- Ribbon --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm { position: relative; isolation: isolate; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 18px 28px; padding: 18px 26px; border-radius: var(--lg-r-xl);
        font-family: var(--lg-font); color: var(--lg-text); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); animation: cr-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm__now { display: flex; align-items: center; gap: 16px; min-width: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm__live { flex: none; width: 16px; height: 16px; border-radius: 50%; display: grid; place-items: center; background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm__live i { width: 8px; height: 8px; border-radius: 50%; background: #71717a; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm:is([data-state="running"], [data-state="strict"]) .cr-rm__live i { background: var(--lg-ok); animation: cr-pulse 1.8s ease-in-out infinite; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm__title { display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px 14px; min-width: 0; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm__title strong { font-size: 24px; font-weight: 700; letter-spacing: -.025em; overflow-wrap: anywhere; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm__title > span { color: var(--lg-text-2); font-size: 15px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm__strict { display: inline-flex; align-items: center; gap: 8px; font-style: normal; font-size: 13px; font-weight: 650; padding: 4px 12px; border-radius: 999px; background: var(--lg-control); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm__strict i { width: 8px; height: 8px; border-radius: 50%; background: var(--lg-warn); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm__counts { display: flex; gap: 10px; margin: 0; flex-wrap: wrap; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm__counts > div { display: flex; flex-direction: column-reverse; align-items: center; min-width: 96px; padding: 8px 18px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .08); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm__counts dd { margin: 0; font-size: 26px; font-weight: 700; letter-spacing: -.03em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm__counts dt { font-size: 11.5px; font-weight: 650; letter-spacing: .05em; text-transform: uppercase; color: var(--lg-text-3); }

    {{-- Teacher controls: one docked glass bar. The buttons are the classic ones. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-room-actions] { position: sticky; bottom: 12px; z-index: 6; order: 9; border-radius: 30px; background: rgba(20, 20, 26, .92) !important; -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur);
        border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), 0 24px 60px rgba(0, 0, 0, .45); animation: cr-rise .6s var(--lg-spring) .15s backwards; }
    {{-- The layout lifts a focused card with position: relative; that unstuck this bar on mousedown (focus moves to the button) and the click missed. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page [data-room-actions]:is(:focus-within, :hover) { position: sticky; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-room-actions] > .ds-card__body { padding: 14px 16px; display: grid; gap: 10px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-room-actions] .flex { gap: 8px !important; align-items: center !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-room-actions] > .ds-card__body > div:nth-child(2) { border-top: 0 !important; padding-top: 0 !important; margin-top: 0 !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-room-actions] label { font-size: 12px; font-weight: 600; color: var(--lg-text-3) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-room-actions] [data-room-message] { min-height: 46px !important; font-size: 15px !important; border-radius: 999px !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-room-actions] button[type="submit"] { min-height: 46px !important; padding-inline: 20px !important; font-size: 15px !important; font-weight: 650; border-radius: 999px !important; transition: transform .25s var(--lg-spring), background-color .2s ease; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-room-actions] button[type="submit"]:active { transform: scale(.96); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-room-actions] button[data-action="lock"] { background: var(--lg-control-on) !important; color: var(--lg-on-light) !important; border: 0 !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-room-actions] button[data-action="end"] { color: var(--lg-bad) !important; border-color: rgba(251, 113, 133, .55) !important; background: rgba(251, 113, 133, .1) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-room-actions] > .ds-card__body > p { margin: 0; text-align: center; font-size: 12px; color: var(--lg-text-3) !important; }

    {{-- The plan: monitor tiles --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-room-form] { display: flex; flex-direction: column; gap: 16px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-grid] { order: 1; margin-top: 4px !important; grid-template-columns: repeat(auto-fill, minmax(168px, 1fr)) !important; gap: 14px !important; padding: 22px 18px 26px; border-radius: var(--lg-r-xl);
        background: rgba(255, 255, 255, .04); border: 1px solid var(--lg-sep); box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .03); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card] { position: relative; isolation: isolate; display: grid !important; grid-template-rows: auto auto auto; gap: 4px; padding: 10px 10px 14px !important; cursor: pointer; border-radius: 22px !important; text-align: center;
        background: var(--lg-fill), var(--lg-tint) !important; border: 1px solid var(--lg-border) !important; box-shadow: var(--lg-edge), var(--lg-shadow) !important; transition: transform .35s var(--lg-spring), border-color .2s ease, box-shadow .3s ease;
        animation: cr-tile-in .55s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 28ms); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card]:hover { transform: translateY(-4px); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card]:active { transform: scale(.97); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card]:has(input:checked) { border-color: rgba(255, 255, 255, .9) !important; box-shadow: var(--lg-edge), 0 0 0 3px rgba(255, 255, 255, .28), var(--lg-shadow) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card]:has(input:focus-visible) { outline: 2px solid #fff; outline-offset: 3px; }
    {{-- The screen --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card]::before { content: ""; display: block; height: 64px; border-radius: 12px; border: 2px solid rgba(0, 0, 0, .55); background: #0c0c10; box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .12);
        transition: background .4s ease, box-shadow .4s ease; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card][data-online="1"]::before { background: linear-gradient(150deg, rgba(255, 255, 255, .9), rgba(212, 212, 216, .55) 60%, rgba(161, 161, 170, .45)); box-shadow: 0 0 22px rgba(255, 255, 255, .22), inset 0 0 0 1px rgba(255, 255, 255, .5); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card][data-online="1"][data-locked="1"]::before { background: repeating-linear-gradient(135deg, rgba(255, 255, 255, .22) 0 6px, rgba(255, 255, 255, .08) 6px 12px); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card]::after { content: ""; position: absolute; top: 10px; left: 10px; right: 10px; height: 64px; pointer-events: none; z-index: 1; background: no-repeat center / 26px 26px; opacity: 0; transition: opacity .3s ease; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card][data-online="1"][data-locked="1"]::after { opacity: 1; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%230b0b0f' stroke-width='2.2' stroke-linecap='round' stroke-linejoin='round'%3E%3Crect x='5' y='11' width='14' height='9' rx='2.5'/%3E%3Cpath d='M8 11V8a4 4 0 0 1 8 0v3'/%3E%3C/svg%3E"); }
    {{-- Stand, seat, name --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card] > span:first-child { display: grid !important; justify-items: center; gap: 2px; margin-top: 4px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card] > span:first-child > span:first-child { color: var(--lg-text) !important; font-size: 15px; font-weight: 700; letter-spacing: -.01em; overflow-wrap: anywhere; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card] input[type="checkbox"] { position: absolute !important; top: 16px; right: 16px; width: 22px !important; height: 22px !important; margin: 0 !important; z-index: 2; border-radius: 50% !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card] [data-field="online"] { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 650; color: var(--lg-text-2) !important; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card] [data-field="online"]::before { content: ""; width: 8px; height: 8px; border-radius: 50%; background: var(--lg-bad); flex: none; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card][data-online="1"] [data-field="online"]::before { background: var(--lg-ok); box-shadow: 0 0 0 3px rgba(52, 211, 153, .2); animation: cr-pulse 2.2s ease-in-out infinite; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card] [data-field="users"] { color: var(--lg-text) !important; font-size: 13px; overflow-wrap: anywhere; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card] [data-field="state"] { color: var(--lg-text-3) !important; font-size: 11.5px; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card][data-online="0"] { opacity: .78; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-card] > span:first-child ~ span { display: block; }

    @keyframes cr-rise { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: none; } }
    @keyframes cr-tile-in { from { opacity: 0; transform: translateY(18px) scale(.94); } to { opacity: 1; transform: none; } }
    @keyframes cr-pulse { 0%, 100% { box-shadow: 0 0 0 3px rgba(52, 211, 153, .22); } 50% { box-shadow: 0 0 0 7px rgba(52, 211, 153, 0); } }
    @media (max-width: 640px) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell .cr-rm { padding: 16px; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell [data-device-grid] { grid-template-columns: repeat(2, minmax(0, 1fr)) !important; padding: 12px; gap: 10px !important; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell [data-room-actions] .flex > button { flex: 1 1 calc(50% - 8px); }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.cr-rm, [data-room-actions], [data-device-card]) { animation: none !important; transition: none !important; }
        html[data-ui="modern"][data-theme] body.admin-layout-shell :is(.cr-rm__live i, [data-device-card] [data-field="online"]::before) { animation: none !important; }
    }
</style>
