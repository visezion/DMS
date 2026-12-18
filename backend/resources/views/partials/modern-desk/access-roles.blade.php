{{--
    Modern view, Settings > Access Control > Roles: "Keycards". Every role is a keycard: magnetic stripe, a gold chip, the role name embossed, how many
    people hold it, and its permissions as chips grouped by area. The card in the master (super-admin) role is black and gold. Hovering sweeps a
    sheen over the card; the card slides in as if swiped through a reader. Included by admin/access/roles.blade.php, so it reads that view's counters
    ($roleCollection, $customRoleCount, $protectedRoleCount, $totalAssignments). Shown only in the modern view (.mu-only). The classic cards stay and are
    restyled below with the data-kc markers, so the real permission checkboxes, the delete confirmation and the create form are the classic ones; only the
    classic hero and the tab captions are hidden (the Gallery and Create Role buttons stay, as a glass switch).
--}}
<section class="mu-only mu-desk-kc" data-mu-desk="access-roles" aria-label="Keycards">
    <header class="mu-kch">
        <svg class="mu-kch__art" viewBox="0 0 150 110" aria-hidden="true" focusable="false">
            <rect class="mu-kch__reader" x="6" y="52" width="46" height="54" rx="9" />
            <circle class="mu-kch__led" cx="29" cy="66" r="4" />
            <rect class="mu-kch__slot" x="16" y="80" width="26" height="4" rx="2" />
            <g class="mu-kch__card">
                <rect class="mu-kch__body" x="58" y="26" width="84" height="54" rx="8" />
                <rect class="mu-kch__stripe" x="58" y="34" width="84" height="10" />
                <rect class="mu-kch__chip" x="66" y="52" width="16" height="12" rx="3" />
                <rect class="mu-kch__line" x="90" y="54" width="42" height="4" rx="2" />
                <rect class="mu-kch__line" x="90" y="62" width="28" height="3" rx="1.5" />
            </g>
        </svg>
        <div class="mu-kch__title">
            <h2>Keycards</h2>
            <p>Every role is a keycard. See what it opens and who holds it, or flip one open to change what it allows.</p>
        </div>
        <div class="mu-kch__actions">
            <a class="mu-kch__ghost" href="{{ route('admin.access.users') }}"><x-icon name="users" :size="16" /> <span>Open Users</span></a>
        </div>
        <ul class="mu-kch__chips">
            <li><x-icon name="shield-check" :size="15" /> <strong translate="no">{{ $roleCollection->count() }}</strong> <span>Total Roles</span></li>
            <li><x-icon name="key-round" :size="15" /> <strong translate="no">{{ $customRoleCount }}</strong> <span>Custom Roles</span></li>
            <li><x-icon name="lock" :size="15" /> <strong translate="no">{{ $protectedRoleCount }}</strong> <span>Protected Roles</span></li>
            <li><x-icon name="users" :size="15" /> <strong translate="no">{{ $totalAssignments }}</strong> <span>Role Assignments</span></li>
        </ul>
    </header>
</section>

<style>
    {{-- Hidden in the modern view: the classic hero and the tab captions (the two tab buttons stay). --}}
    html[data-ui="modern"] [data-kc-classic], html[data-ui="modern"] [data-kc-caption] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-kc { display: block !important; margin: 4px 0 6px; color: #f4f4f5; }
    html[data-ui="modern"] .mu-desk-kc h2 { margin: 0; color: #fff; letter-spacing: -.02em; text-shadow: 0 2px 14px rgba(0, 0, 0, .45); }
    html[data-ui="modern"] .mu-desk-kc a:is(:link, :visited) { text-decoration: none; }

    {{-- Head --}}
    html[data-ui="modern"] .mu-kch { display: grid; grid-template-columns: 150px minmax(0, 1fr) auto; gap: 8px 22px; align-items: center; padding: 4px 4px 0; animation: mu-kc-rise .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    @keyframes mu-kc-rise { from { opacity: 0; transform: translateY(14px); } }
    html[data-ui="modern"] .mu-kch__art { width: 150px; height: 110px; overflow: visible; }
    html[data-ui="modern"] .mu-kch__reader { fill: rgba(255, 255, 255, .1); stroke: rgba(255, 255, 255, .5); stroke-width: 1.5; }
    html[data-ui="modern"] .mu-kch__led { fill: #f4f4f5; filter: drop-shadow(0 0 4px #f4f4f5); animation: mu-kc-blink 2.4s ease-in-out infinite; }
    html[data-ui="modern"] .mu-kch__slot { fill: rgba(0, 0, 0, .55); }
    html[data-ui="modern"] .mu-kch__card { animation: mu-kc-swipe-art 4.6s cubic-bezier(.5, 0, .3, 1) infinite; }
    html[data-ui="modern"] .mu-kch__body { fill: rgba(255, 255, 255, .22); stroke: rgba(255, 255, 255, .6); stroke-width: 1.5; }
    html[data-ui="modern"] .mu-kch__stripe { fill: rgba(0, 0, 0, .7); }
    html[data-ui="modern"] .mu-kch__chip { fill: #d4d4d8; opacity: .9; }
    html[data-ui="modern"] .mu-kch__line { fill: rgba(255, 255, 255, .45); }
    @keyframes mu-kc-swipe-art { 0%, 100% { transform: translateX(0); } 40%, 55% { transform: translateX(-30px); } }
    @keyframes mu-kc-blink { 50% { opacity: .3; } }
    html[data-ui="modern"] .mu-kch__title h2 { font-size: clamp(2rem, 3.2vw, 2.8rem); font-weight: 700; line-height: 1.05; }
    html[data-ui="modern"] .mu-kch__title p { margin: 8px 0 0; font-size: 14.5px; color: rgba(255, 255, 255, .74); max-width: 56ch; }
    html[data-ui="modern"] .mu-kch__actions { display: flex; gap: 8px; justify-content: flex-end; }
    html[data-ui="modern"] .mu-kch__ghost { display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: 99px; font-size: 14px; font-weight: 600; color: #fff !important; border: 1px solid rgba(255, 255, 255, .34); border-top-color: rgba(255, 255, 255, .65); background: rgba(255, 255, 255, .12); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .3), 0 10px 26px rgba(0, 0, 0, .25); transition: transform .2s cubic-bezier(.3, 1.4, .5, 1), background .2s; }
    html[data-ui="modern"] .mu-kch__ghost:hover { transform: translateY(-2px) scale(1.03); background: rgba(255, 255, 255, .26); }
    html[data-ui="modern"] .mu-kch__chips { grid-column: 1 / -1; list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-kch__chips li { display: inline-flex; align-items: center; gap: 7px; padding: 6px 13px; border-radius: 99px; font-size: 13px; color: rgba(255, 255, 255, .86); border: 1px solid rgba(255, 255, 255, .15); border-top-color: rgba(255, 255, 255, .3); background: var(--mu-panel-fill); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); }
    html[data-ui="modern"] .mu-kch__chips strong { color: #fff; font-variant-numeric: tabular-nums; }

    {{-- The wall and the switch between Gallery and Create Role (the classic buttons, restyled by their pressed state) --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-kc-wall][data-kc-wall] { background: none !important; background-color: transparent !important; border: 0 !important; box-shadow: none !important; padding: 0 !important; margin-top: 10px !important; -webkit-backdrop-filter: none !important; backdrop-filter: none !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-kc-tools] { display: flex !important; justify-content: flex-start; margin: 0 0 18px !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-kc-tools] > div { display: inline-flex; gap: 4px; padding: 4px; border-radius: 99px; border: 1px solid rgba(255, 255, 255, .16); background: var(--mu-panel-fill); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-kc-tools] button { padding: 7px 16px !important; border-radius: 99px !important; font-size: 13px !important; font-weight: 600; color: rgba(255, 255, 255, .78) !important; background: transparent !important; border: 0 !important; box-shadow: none !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-kc-tools] button[aria-pressed="true"] { color: #fff !important; background: rgba(255, 255, 255, .26) !important; box-shadow: inset 0 1px 0 rgba(255, 255, 255, .35), 0 0 16px rgba(255, 255, 255, .22) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-kc-tools] button:hover { background: rgba(255, 255, 255, .12) !important; }
    html[data-ui="modern"] [data-kc-grid] { display: grid !important; grid-template-columns: repeat(auto-fill, minmax(min(100%, 340px), 400px)); gap: 26px; justify-content: start; align-items: start; padding: 4px 2px 14px; }
    html[data-ui="modern"] [data-kc-grid] > .ds-empty { grid-column: 1 / -1; }
    html[data-ui="modern"] [data-kc-grid].hidden { display: none !important; }

    {{-- The keycard: the classic card, restyled. Magnetic stripe is its ::before, the contactless mark its ::after. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-kc] {
        position: relative; display: grid; grid-template-columns: 1fr 1fr; gap: 12px 10px; align-content: start; overflow: hidden; padding: 74px 20px 18px; border-radius: 24px !important; color: #fff;
        border: 1px solid rgba(255, 255, 255, .22); border-top-color: rgba(255, 255, 255, .5);
        background: linear-gradient(135deg, hsla(var(--kc-h), 0%, 50%, .68), hsla(calc(var(--kc-h) + 55), 0%, 28%, .6) 60%, rgba(0, 0, 0, .35)), linear-gradient(160deg, rgba(8, 8, 12, calc(.66 + var(--mu-frost, 0) * .26)), rgba(0, 0, 0, calc(.76 + var(--mu-frost, 0) * .2))) !important;
        -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px));
        box-shadow: 0 22px 46px rgba(0, 0, 0, .38), inset 0 1px 0 rgba(255, 255, 255, .25);
        transition: transform .4s cubic-bezier(.3, 1.3, .5, 1), box-shadow .3s;
        animation: mu-kc-swipe .8s cubic-bezier(.2, .9, .3, 1) backwards; animation-delay: calc(var(--kc-i, 0) * 70ms);
    }
    @keyframes mu-kc-swipe { from { opacity: 0; transform: translateX(70px) rotate(3deg); } }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-kc]:hover { transform: translateY(-6px) rotate(-.4deg); box-shadow: 0 34px 60px rgba(0, 0, 0, .5), 0 0 0 1px rgba(255, 255, 255, .22), inset 0 1px 0 rgba(255, 255, 255, .32); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-kc][data-kc-master] { background: linear-gradient(135deg, rgba(255, 255, 255, .55), rgba(60, 60, 66, .45) 55%, rgba(0, 0, 0, .5)), linear-gradient(160deg, rgba(8, 8, 12, calc(.8 + var(--mu-frost, 0) * .15)), rgba(0, 0, 0, calc(.86 + var(--mu-frost, 0) * .1))) !important; border-color: rgba(255, 255, 255, .55) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-kc] > :not(.mu-kc-chip, .mu-kc-sheen) { margin: 0 !important; position: relative; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-kc]::before { content: ""; position: absolute; left: 0; right: 0; top: 18px; height: 38px; pointer-events: none; background: repeating-linear-gradient(90deg, rgba(255, 255, 255, .05) 0 2px, transparent 2px 5px), linear-gradient(180deg, #1a1a1f, #050507 60%, #121216); box-shadow: 0 1px 0 rgba(255, 255, 255, .18), inset 0 -1px 0 rgba(255, 255, 255, .08); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-kc]::after { content: ""; position: absolute; right: 20px; top: 70px; width: 22px; height: 30px; pointer-events: none; opacity: .7; background: repeating-radial-gradient(circle at 0 50%, transparent 0 4px, rgba(255, 255, 255, .85) 4px 5.5px); }

    {{-- Gold chip and the sheen sweep --}}
    html[data-ui="modern"] .mu-only.mu-kc-chip { position: absolute; left: 20px; top: 72px; display: block !important; width: 46px; height: 36px; border-radius: 8px; pointer-events: none; background: linear-gradient(90deg, transparent 31%, rgba(255, 255, 255, .55) 31% 34%, transparent 34% 65%, rgba(255, 255, 255, .55) 65% 68%, transparent 68%), linear-gradient(0deg, transparent 44%, rgba(255, 255, 255, .55) 44% 48%, transparent 48% 56%, rgba(255, 255, 255, .55) 56% 60%, transparent 60%), linear-gradient(135deg, #e4e4e7, #a1a1aa 55%, #e4e4e7); box-shadow: inset 0 0 0 1px rgba(90, 90, 96, .6), 0 2px 6px rgba(0, 0, 0, .35); }
    html[data-ui="modern"] .mu-only.mu-kc-sheen { position: absolute; inset: 0; display: block !important; pointer-events: none; transform: translateX(-130%); background: linear-gradient(105deg, transparent 38%, rgba(255, 255, 255, .24) 50%, transparent 62%); }
    html[data-ui="modern"] [data-kc]:hover .mu-kc-sheen { transform: translateX(130%); transition: transform 1s ease; }

    {{-- Name and badges, to the right of the chip --}}
    html[data-ui="modern"] [data-kc-head] { order: 1; grid-column: 1 / -1; display: grid !important; gap: 6px; padding-left: 62px; min-height: 40px; align-content: center; }
    html[data-ui="modern"] [data-kc-head] > div { min-width: 0; }
    html[data-ui="modern"] [data-kc-icon] { display: none !important; }
    html[data-ui="modern"] [data-kc-head] h4 { font-size: 20px; font-weight: 700; letter-spacing: .02em; color: #fff !important; text-shadow: 0 1px 0 rgba(255, 255, 255, .25), 0 -1px 1px rgba(0, 0, 0, .5); }
    html[data-ui="modern"] [data-kc-head] p { font-family: var(--mu-mono); font-size: 12px; color: rgba(255, 255, 255, .7) !important; }
    html[data-ui="modern"] [data-kc-head] > div:last-child { justify-content: flex-start !important; padding-right: 36px; }
    html[data-ui="modern"] [data-kc-head] .ds-badge { font-size: 11px; padding: 2px 9px; }
    html[data-ui="modern"] [data-kc-master] [data-kc-head] h4 { color: #f4f4f5 !important; }

    {{-- Permission chips grouped by area --}}
    html[data-ui="modern"] .mu-only.mu-kc-areas { order: 2; grid-column: 1 / -1; display: flex !important; flex-direction: column; gap: 7px; padding: 10px 0; border-top: 1px dashed rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .mu-kc-area { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 5px; }
    html[data-ui="modern"] .mu-kc-area__name { flex: 0 0 100%; font-size: 10px; letter-spacing: .13em; text-transform: uppercase; color: rgba(255, 255, 255, .55); }
    html[data-ui="modern"] .mu-kc-pill { padding: 2px 9px; border-radius: 99px; font-size: 11.5px; color: #d4d4d8; background: rgba(0, 0, 0, .28); border: 1px solid rgba(255, 255, 255, .38); line-height: 1.5; }
    html[data-ui="modern"] .mu-kc-pill--more { color: rgba(255, 255, 255, .8); border-color: rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .mu-kc-none { font-size: 12.5px; font-style: italic; color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .mu-kc-morearea { font-size: 11.5px; color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .mu-kc-all { display: inline-flex; align-items: center; gap: 8px; font-size: 13.5px; font-weight: 600; color: #f4f4f5; }

    {{-- Holders and permission counts, description --}}
    html[data-ui="modern"] [data-kc-facts] { order: 4; grid-column: 1 / -1; display: grid !important; grid-template-columns: 1fr 1fr; gap: 0 !important; border-top: 1px dashed rgba(255, 255, 255, .25); border-bottom: 1px dashed rgba(255, 255, 255, .25); }
    html[data-ui="modern"] [data-kc-facts] > * { background: none !important; border: 0 !important; border-radius: 0 !important; padding: 8px 4px !important; text-align: center; box-shadow: none !important; }
    html[data-ui="modern"] [data-kc-facts] > * + * { border-left: 1px dashed rgba(255, 255, 255, .25) !important; }
    html[data-ui="modern"] [data-kc-facts] a:hover { background: rgba(255, 255, 255, .08) !important; }
    html[data-ui="modern"] [data-kc-facts] p:first-child { font-size: 10px; letter-spacing: .12em; text-transform: uppercase; color: rgba(255, 255, 255, .55) !important; }
    html[data-ui="modern"] [data-kc-facts] p + p { font-size: 15px; font-weight: 700; color: #fff !important; }
    html[data-ui="modern"] [data-kc-desc] { order: 3; grid-column: 1 / -1; font-size: 12.5px !important; font-style: italic; color: rgba(255, 255, 255, .72) !important; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }

    {{-- Actions: Edit Permissions flips the card open, Delete Role stays its own confirmed form --}}
    html[data-ui="modern"] [data-kc-del] { display: contents !important; }
    html[data-ui="modern"] [data-kc-del] > form { order: 6; display: block; }
    html[data-ui="modern"] [data-kc-del] > form .ds-btn { width: 100%; justify-content: center; border-radius: 99px; color: #fecdd3 !important; background: rgba(251, 113, 133, .12) !important; border: 1px solid rgba(251, 113, 133, .4) !important; }
    html[data-ui="modern"] [data-kc-del] > form .ds-btn:hover { background: rgba(251, 113, 133, .26) !important; }
    html[data-ui="modern"] [data-kc-note] { order: 5; grid-column: 1 / -1; font-size: 12.5px; }
    html[data-ui="modern"] [data-kc-edit] { order: 5; min-width: 0; border-radius: 16px !important; background: rgba(255, 255, 255, .06) !important; border: 1px solid rgba(255, 255, 255, .2) !important; }
    html[data-ui="modern"] [data-kc-edit][open] { grid-column: 1 / -1; }
    html[data-ui="modern"] [data-kc-edit] > summary { text-align: center; padding: 8px 10px !important; font-size: 13px !important; font-weight: 600; color: #fff !important; list-style: none; border-radius: 99px; }
    html[data-ui="modern"] [data-kc-edit] > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] [data-kc-edit] > summary:hover { background: rgba(255, 255, 255, .12); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-kc]:has([data-kc-edit][open]) { grid-column: 1 / -1; transform: none; animation: none; }
    html[data-ui="modern"] [data-kc-edit] > form { padding: 14px !important; border-top-color: rgba(255, 255, 255, .15) !important; grid-template-columns: repeat(auto-fill, minmax(min(100%, 300px), 1fr)); gap: 10px !important; align-items: start; }
    html[data-ui="modern"] [data-kc-edit] > form > div:last-child { grid-column: 1 / -1; }
    html[data-ui="modern"] [data-kc-edit] label:has(input[type="checkbox"]) { background: rgba(255, 255, 255, .06) !important; border-color: rgba(255, 255, 255, .16) !important; border-radius: 12px !important; }
    html[data-ui="modern"] [data-kc-edit] label { color: rgba(255, 255, 255, .85) !important; }

    {{-- The Create Role tab: the form card gets a stripe too --}}
    html[data-ui="modern"] #access-roles-create-view > div > article:first-child { position: relative; overflow: hidden; border-radius: 24px !important; padding-top: 56px !important; }
    html[data-ui="modern"] #access-roles-create-view > div > article:first-child::before { content: ""; position: absolute; left: 0; right: 0; top: 14px; height: 28px; background: repeating-linear-gradient(90deg, rgba(255, 255, 255, .05) 0 2px, transparent 2px 5px), linear-gradient(180deg, #1a1a1f, #050507 60%, #121216); pointer-events: none; }
    html[data-ui="modern"] #access-roles-create-view > div > article:last-child { border-radius: 24px !important; }

    @media (max-width: 760px) {
        html[data-ui="modern"] .mu-kch { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-kch__art { display: none; }
        html[data-ui="modern"] .mu-kch__actions { justify-content: flex-start; }
        html[data-ui="modern"] [data-kc-grid] { grid-template-columns: minmax(0, 1fr); }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-kch, html[data-ui="modern"] .mu-kch__card, html[data-ui="modern"] .mu-kch__led { animation: none !important; }
        html[data-ui="modern"] body.admin-layout-shell .ds-page [data-kc] { animation: none !important; transition: none; }
        html[data-ui="modern"] [data-kc]:hover .mu-kc-sheen { transition: none; }
    }
</style>
