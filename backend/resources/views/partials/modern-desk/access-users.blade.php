{{--
    Modern view, Settings > Access Control > Users: "Badge wall". Every user is an ID badge on a lanyard: a big avatar (initial), name, email, role chips,
    a lit LED for active and one for MFA, a barcode drawn from a hash of the account id, a hologram seal. The badge tilts toward the pointer; the back
    of the badge (Edit User) opens the real edit form. Included by admin/access/users.blade.php, so it reads that view's counters. Shown only in the
    modern view (.mu-only). The classic cards stay and are restyled below with the data-ub markers, so every form, field name, validation error,
    old() value and confirmation dialog is the classic one; only the classic hero, the Gallery/Table tools and the table view are hidden.
--}}
<section class="mu-only mu-desk-ub" data-mu-desk="access-users" aria-label="Badge wall">
    <header class="mu-ubh">
        <svg class="mu-ubh__art" viewBox="0 0 120 150" aria-hidden="true" focusable="false">
            <g class="mu-ubh__swing">
                <path class="mu-ubh__strap" d="M44 0 L60 54 L76 0 L86 0 L66 58 L54 58 L34 0 Z" />
                <rect class="mu-ubh__clip" x="52" y="54" width="16" height="9" rx="2" />
                <rect class="mu-ubh__card" x="22" y="62" width="76" height="78" rx="11" />
                <rect class="mu-ubh__slot" x="48" y="68" width="24" height="4" rx="2" />
                <circle class="mu-ubh__face" cx="60" cy="96" r="14" />
                <rect class="mu-ubh__line" x="36" y="118" width="48" height="4" rx="2" />
                <rect class="mu-ubh__line" x="44" y="126" width="32" height="3" rx="1.5" />
                <circle class="mu-ubh__led" cx="88" cy="74" r="3" />
            </g>
        </svg>
        <div class="mu-ubh__title">
            <h2>Badge wall</h2>
            <p>Everyone who can sign in wears a badge. Tilt one, then flip it open to edit the account.</p>
        </div>
        <div class="mu-ubh__actions">
            <button type="button" class="mu-ubh__cta" data-open-access-user-modal><x-icon name="plus" :size="16" /> <span>Add User</span></button>
            <a class="mu-ubh__ghost" href="{{ route('admin.access.roles') }}"><x-icon name="shield-check" :size="16" /> <span>Open Roles</span></a>
        </div>
        <ul class="mu-ubh__chips">
            <li><x-icon name="users" :size="15" /> <strong translate="no">{{ $userCollection->count() }}</strong> <span>Total Users</span></li>
            <li data-lit="{{ $activeUsers > 0 ? 1 : 0 }}"><i aria-hidden="true"></i> <strong translate="no">{{ $activeUsers }}</strong> <span>Active</span></li>
            <li data-warn="{{ $inactiveUsers > 0 ? 1 : 0 }}"><x-icon name="user-x" :size="15" /> <strong translate="no">{{ $inactiveUsers }}</strong> <span>Inactive</span></li>
            <li><x-icon name="shield-check" :size="15" /> <strong translate="no">{{ $superAdminUsers }}</strong> <span>Super Admins</span></li>
            @if($tenantScopedMode)
                <li><x-icon name="layers" :size="15" /> <strong translate="no">{{ $platformUsers }}</strong> <span>Platform Users</span></li>
            @else
                <li data-warn="{{ $usersWithoutRole > 0 ? 1 : 0 }}"><x-icon name="user-x" :size="15" /> <strong translate="no">{{ $usersWithoutRole }}</strong> <span>Users without a role</span></li>
            @endif
        </ul>
    </header>
</section>

<style>
    {{-- Hidden in the modern view: the classic hero, the Gallery/Table tools and the table view (the badges are the gallery; edit and delete live on them). --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-classic], html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-bar], html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-table] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-ub { display: block !important; margin: 4px 0 6px; color: #f4f4f5; }
    html[data-ui="modern"] .mu-desk-ub h2 { margin: 0; color: #fff; letter-spacing: -.02em; text-shadow: 0 2px 14px rgba(0, 0, 0, .45); }
    html[data-ui="modern"] .mu-desk-ub a:is(:link, :visited) { text-decoration: none; }

    {{-- Head --}}
    html[data-ui="modern"] .mu-ubh { position: relative; display: grid; grid-template-columns: 96px minmax(0, 1fr) auto; gap: 8px 22px; align-items: center; padding: 4px 4px 0; animation: mu-ub-rise .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] .mu-ubh__art { width: 96px; height: 120px; overflow: visible; }
    html[data-ui="modern"] .mu-ubh__swing { transform-box: view-box; transform-origin: 60px 0; animation: mu-ub-pendulum 5.5s ease-in-out infinite; }
    html[data-ui="modern"] .mu-ubh__strap { fill: #d4d4d8; opacity: .9; }
    html[data-ui="modern"] .mu-ubh__clip { fill: #d4d4d8; }
    html[data-ui="modern"] .mu-ubh__card { fill: rgba(255, 255, 255, .12); stroke: rgba(255, 255, 255, .55); stroke-width: 1.5; }
    html[data-ui="modern"] .mu-ubh__slot { fill: rgba(0, 0, 0, .55); }
    html[data-ui="modern"] .mu-ubh__face { fill: rgba(255, 255, 255, .35); stroke: rgba(255, 255, 255, .7); stroke-width: 1.5; }
    html[data-ui="modern"] .mu-ubh__line { fill: rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .mu-ubh__led { fill: #f4f4f5; filter: drop-shadow(0 0 4px #f4f4f5); animation: mu-ub-blink 2.6s ease-in-out infinite; }
    @keyframes mu-ub-pendulum { 0%, 100% { transform: rotate(-5deg); } 50% { transform: rotate(5deg); } }
    @keyframes mu-ub-blink { 50% { opacity: .35; } }
    @keyframes mu-ub-rise { from { opacity: 0; transform: translateY(14px); } }
    html[data-ui="modern"] .mu-ubh__title h2 { font-size: clamp(2rem, 3.2vw, 2.8rem); font-weight: 700; line-height: 1.05; }
    html[data-ui="modern"] .mu-ubh__title p { margin: 8px 0 0; font-size: 14.5px; color: rgba(255, 255, 255, .74); max-width: 52ch; }
    html[data-ui="modern"] .mu-ubh__actions { display: flex; flex-wrap: wrap; gap: 8px; justify-content: flex-end; }
    html[data-ui="modern"] :is(.mu-ubh__cta, .mu-ubh__ghost) { display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: 99px; font-size: 14px; font-weight: 600; cursor: pointer; color: #fff !important; border: 1px solid rgba(255, 255, 255, .34); border-top-color: rgba(255, 255, 255, .65); background: rgba(255, 255, 255, .12); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .3), 0 10px 26px rgba(0, 0, 0, .25); transition: transform .2s cubic-bezier(.3, 1.4, .5, 1), background .2s; }
    html[data-ui="modern"] .mu-ubh__cta { background: linear-gradient(135deg, rgba(255, 255, 255, .55), rgba(255, 255, 255, .35)); border-color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] :is(.mu-ubh__cta, .mu-ubh__ghost):hover { transform: translateY(-2px) scale(1.03); background: rgba(255, 255, 255, .26); }
    html[data-ui="modern"] .mu-ubh__chips { grid-column: 1 / -1; list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-ubh__chips li { display: inline-flex; align-items: center; gap: 7px; padding: 6px 13px; border-radius: 99px; font-size: 13px; color: rgba(255, 255, 255, .86); border: 1px solid rgba(255, 255, 255, .15); border-top-color: rgba(255, 255, 255, .3); background: var(--mu-panel-fill); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); }
    html[data-ui="modern"] .mu-ubh__chips strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-ubh__chips li[data-warn="1"] { color: #fde68a; border-color: rgba(251, 191, 36, .45); }
    html[data-ui="modern"] .mu-ubh__chips i { width: 8px; height: 8px; border-radius: 50%; background: rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .mu-ubh__chips li[data-lit="1"] i { background: #34d399; box-shadow: 0 0 10px rgba(52, 211, 153, .85); animation: mu-ub-blink 2.6s ease-in-out infinite; }

    {{-- The wall --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-wall][data-ub-wall] { background: none !important; background-color: transparent !important; border: 0 !important; box-shadow: none !important; padding: 0 !important; margin-top: 6px !important; -webkit-backdrop-filter: none !important; backdrop-filter: none !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-grid] { display: grid !important; grid-template-columns: repeat(auto-fill, minmax(250px, 286px)); gap: 78px 26px; padding: 70px 8px 14px; justify-content: start; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-grid] > .ds-empty { grid-column: 1 / -1; }

    {{-- The badge: the classic card, restyled. The lanyard is its ::before, the slot its ::after. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub] {
        position: relative; display: grid; grid-template-columns: 1fr 1fr; gap: 12px 10px; align-content: start; padding: 30px 18px 18px; border-radius: 26px !important; color: #fff;
        border: 1px solid rgba(255, 255, 255, .2); border-top-color: rgba(255, 255, 255, .45);
        background: linear-gradient(180deg, hsla(var(--ub-h), 0%, 62%, .26), transparent 150px), linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30))) !important;
        -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px));
        box-shadow: 0 22px 46px rgba(0, 0, 0, .38), inset 0 1px 0 rgba(255, 255, 255, .22);
        transform-origin: 50% -70px; transform: perspective(900px) rotateX(var(--ub-rx, 0deg)) rotateY(var(--ub-ry, 0deg));
        transition: transform .55s cubic-bezier(.2, .8, .2, 1), box-shadow .3s, rotate .5s;
        animation: mu-ub-swing 7s ease-in-out infinite, mu-ub-drop .8s cubic-bezier(.2, 1.2, .3, 1) backwards;
        animation-delay: calc(var(--ub-h) * -.03s), calc(var(--ub-h) * .0015s);
    }
    @keyframes mu-ub-swing { 0%, 100% { rotate: -.8deg; } 50% { rotate: .8deg; } }
    @keyframes mu-ub-drop { from { opacity: 0; translate: 0 -40px; } }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub]:hover { animation: mu-ub-drop .01s backwards; rotate: 0deg; transition-duration: .12s, .3s, .5s; box-shadow: 0 34px 60px rgba(0, 0, 0, .5), 0 0 0 1px rgba(255, 255, 255, .25), inset 0 1px 0 rgba(255, 255, 255, .3); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub] > :not(.mu-ub-glare, .mu-ub-holo, .mu-ub-mfa, svg) { margin: 0 !important; }

    {{-- Lanyard: a ring, the strap in the user's own color (gray when the account is inactive), and a metal clip --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub]::before {
        content: ""; position: absolute; left: 0; right: 0; top: -72px; height: 90px; pointer-events: none; z-index: -1;
        background:
            linear-gradient(#f4f4f5, #a1a1aa) 50% 68px / 22px 13px no-repeat,
            repeating-linear-gradient(135deg, rgba(255, 255, 255, .16) 0 5px, transparent 5px 10px) 50% 14px / 18px 56px no-repeat,
            linear-gradient(90deg, hsl(var(--ub-h), 0%, 34%), hsl(var(--ub-h), 0%, 54%) 50%, hsl(var(--ub-h), 0%, 34%)) 50% 14px / 18px 56px no-repeat,
            radial-gradient(circle, transparent 4px, #d4d4d8 5px 7px, transparent 8px) 50% 0 / 18px 18px no-repeat;
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub][data-ub-on="0"]::before { filter: grayscale(1) brightness(.75); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub]::after { content: ""; position: absolute; left: 50%; top: 13px; width: 54px; height: 8px; margin-left: -27px; border-radius: 99px; background: rgba(0, 0, 0, .6); box-shadow: inset 0 1px 2px rgba(0, 0, 0, .8), 0 1px 0 rgba(255, 255, 255, .25); pointer-events: none; }

    {{-- Glare and hologram seal --}}
    html[data-ui="modern"] .mu-only.mu-ub-glare { position: absolute; inset: 0; display: block !important; border-radius: inherit; pointer-events: none; opacity: 0; transition: opacity .3s; background: radial-gradient(circle at var(--ub-gx, 50%) var(--ub-gy, 0%), rgba(255, 255, 255, .24), transparent 55%); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub]:hover .mu-ub-glare { opacity: 1; }
    html[data-ui="modern"] .mu-only.mu-ub-holo { position: absolute; right: 16px; bottom: 16px; width: 28px; height: 28px; display: block !important; border-radius: 50%; pointer-events: none; opacity: .75; background: conic-gradient(from 0deg, #f4f4f5, #a1a1aa, #a1a1aa, #fafafa, #f4f4f5); box-shadow: inset 0 0 0 3px rgba(255, 255, 255, .35), 0 0 12px rgba(255, 255, 255, .4); transition: transform .8s; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub]:hover .mu-ub-holo { transform: rotate(180deg) scale(1.12); }

    {{-- Corner lights: active on the right, MFA on the left --}}
    html[data-ui="modern"] .mu-only.mu-ub-mfa { position: absolute; left: 16px; top: 30px; display: inline-flex !important; align-items: center; gap: 6px; font-size: 10.5px; letter-spacing: .08em; text-transform: uppercase; color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .mu-ub-mfa i { width: 8px; height: 8px; border-radius: 50%; background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .mu-ub-mfa[data-on="1"] { color: #d4d4d8; }
    html[data-ui="modern"] .mu-ub-mfa[data-on="1"] i { background: #34d399; box-shadow: 0 0 9px #34d399; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-status] { position: absolute; right: 14px; top: 26px; padding: 0 !important; gap: 6px; background: none !important; border: 0 !important; box-shadow: none !important; font-size: 10.5px; letter-spacing: .08em; text-transform: uppercase; color: rgba(255, 255, 255, .6) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-status] > svg, html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-status] > .ds-icon { display: none; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-status]::before { content: ""; order: -1; width: 8px; height: 8px; border-radius: 50%; background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub][data-ub-on="1"] [data-ub-status] { color: #d4d4d8 !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub][data-ub-on="1"] [data-ub-status]::before { background: #34d399; box-shadow: 0 0 9px #34d399; animation: mu-ub-blink 2.6s ease-in-out infinite; }

    {{-- Identity --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-id] { grid-column: 1 / -1; display: flex !important; flex-direction: column; align-items: center; text-align: center; gap: 10px; padding-top: 22px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-id] > div, html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-id] > div > div { display: flex; flex-direction: column; align-items: center; gap: 12px; min-width: 0; max-width: 100%; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-avatar] {
        width: 88px !important; height: 88px !important; border-radius: 50% !important; font-size: 38px !important; font-weight: 700; color: #fff !important; text-shadow: 0 2px 8px rgba(0, 0, 0, .4);
        background: radial-gradient(circle at 30% 24%, hsl(var(--ub-h), 0%, 72%), hsl(var(--ub-h), 0%, 42%) 58%, hsl(var(--ub-h), 0%, 22%)) !important; border: 3px solid rgba(255, 255, 255, .85);
        box-shadow: 0 0 0 6px rgba(255, 255, 255, .08), 0 12px 26px rgba(0, 0, 0, .45);
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub][data-ub-on="1"] [data-ub-avatar] { box-shadow: 0 0 0 6px rgba(255, 255, 255, .18), 0 0 26px rgba(255, 255, 255, .3), 0 12px 26px rgba(0, 0, 0, .45); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub][data-ub-on="0"] [data-ub-avatar] { filter: grayscale(.85); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-who] { gap: 3px !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-who] h4 { font-size: 19px; font-weight: 700; color: #fff !important; max-width: 100%; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-who] p { font-size: 12px; font-family: var(--mu-mono); color: rgba(255, 255, 255, .7) !important; max-width: 100%; }

    {{-- Fact strip, roles --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-facts] { grid-column: 1 / -1; display: grid !important; grid-template-columns: 1fr 1fr; gap: 0 !important; border-top: 1px dashed rgba(255, 255, 255, .25); border-bottom: 1px dashed rgba(255, 255, 255, .25); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-facts] > div { background: none !important; border: 0 !important; border-radius: 0 !important; padding: 8px 4px !important; text-align: center; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-facts] > div + div { border-left: 1px dashed rgba(255, 255, 255, .25) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-facts] p:first-child { font-size: 10px; letter-spacing: .12em; text-transform: uppercase; color: rgba(255, 255, 255, .55) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-facts] p + p { font-size: 14px; font-weight: 600; color: #fff !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-roles] { grid-column: 1 / -1; display: flex; flex-wrap: wrap !important; justify-content: center; gap: 6px !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-roles] > span:not(.ds-badge) { padding: 3px 11px !important; border-radius: 99px; font-size: 12px !important; color: #d4d4d8 !important; background: rgba(255, 255, 255, .14) !important; border: 1px solid rgba(255, 255, 255, .4) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-roles] > .ds-badge[data-tone="danger"] { background: rgba(251, 113, 133, .16); box-shadow: 0 0 14px rgba(251, 113, 133, .25); }

    {{-- The badge menu: Edit User flips the badge open, Delete User stays a separate, confirmed form --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-foot] { display: contents !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-foot] > p { grid-column: 1 / -1; order: 9; text-align: center; font-size: 11px !important; color: rgba(255, 255, 255, .5) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-foot] > form { order: 6; display: block; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-foot] > form .ds-btn { width: 100%; justify-content: center; border-radius: 99px; color: #fecdd3 !important; background: rgba(251, 113, 133, .12) !important; border: 1px solid rgba(251, 113, 133, .4) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-foot] > form .ds-btn:hover { background: rgba(251, 113, 133, .26) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-edit] { order: 5; border-radius: 16px !important; background: rgba(255, 255, 255, .06) !important; border: 1px solid rgba(255, 255, 255, .18) !important; min-width: 0; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub][data-ub-self] [data-ub-edit], html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-edit][open] { grid-column: 1 / -1; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-edit] > summary { text-align: center; padding: 8px 10px !important; font-size: 13px !important; font-weight: 600; color: #fff !important; list-style: none; border-radius: 99px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-edit] > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-edit] > summary:hover { background: rgba(255, 255, 255, .12); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub]:has([data-ub-edit][open]) { grid-column: 1 / -1; transform: none; animation: none; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-edit] > form { border-top-color: rgba(255, 255, 255, .15) !important; padding: 14px !important; max-width: 780px; width: 100%; margin: 0 auto; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-edit] :is(input[type="text"], input[type="email"], input[type="password"]) { color: #fff !important; background: rgba(255, 255, 255, .08) !important; border: 1px solid rgba(255, 255, 255, .22) !important; border-radius: 12px !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-edit] :is(input[type="text"], input[type="email"], input[type="password"])::placeholder { color: rgba(255, 255, 255, .45); }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-edit] label { color: rgba(255, 255, 255, .8) !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-edit] label:has(input[type="checkbox"]) { background: rgba(255, 255, 255, .06) !important; border-color: rgba(255, 255, 255, .16) !important; border-radius: 12px !important; }

    {{-- Barcode --}}
    html[data-ui="modern"] svg.mu-only.mu-ub-code { grid-column: 1 / -1; order: 10; display: block !important; width: calc(100% - 44px); height: 22px; fill: rgba(255, 255, 255, .55); opacity: .75; margin-top: 4px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub]:has([data-ub-edit][open]) svg.mu-ub-code { max-width: 220px; }

    {{-- Create User popup: a dim overlay and a solid dark panel, so the swinging badges behind never show through the fields. --}}
    html[data-ui="modern"] body.admin-layout-shell #access-user-modal { background: rgba(4, 6, 10, .66) !important; -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); }
    html[data-ui="modern"] body.admin-layout-shell #access-user-modal > .relative { background: linear-gradient(160deg, rgb(20, 24, 32), rgb(8, 10, 14)) !important; -webkit-backdrop-filter: none !important; backdrop-filter: none !important; border-color: rgba(255, 255, 255, .22) !important; border-radius: 28px !important; box-shadow: 0 40px 90px rgba(0, 0, 0, .65), inset 0 1px 0 rgba(255, 255, 255, .18) !important; }

    @media (max-width: 760px) {
        html[data-ui="modern"] .mu-ubh { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-ubh__art { display: none; }
        html[data-ui="modern"] .mu-ubh__actions { justify-content: flex-start; }
        html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-grid] { grid-template-columns: minmax(0, 1fr); }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub], html[data-ui="modern"] .mu-ubh, html[data-ui="modern"] .mu-ubh__swing, html[data-ui="modern"] .mu-ubh__led, html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub-status]::before, html[data-ui="modern"] .mu-ub-mfa i { animation: none !important; }
        html[data-ui="modern"] body.admin-layout-shell .ds-page [data-ub] { transition: none; }
    }
</style>

<script>
    (function () {
        if (window.__muUbTilt) { return; }
        window.__muUbTilt = true;
        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) { return; }
        document.addEventListener('pointermove', function (e) {
            var badge = e.target.closest ? e.target.closest('[data-ub]') : null;
            if (!badge || badge.querySelector('details[open]')) { return; }
            var r = badge.getBoundingClientRect();
            var x = (e.clientX - r.left) / r.width;
            var y = (e.clientY - r.top) / r.height;
            badge.style.setProperty('--ub-ry', ((x - .5) * 16).toFixed(2) + 'deg');
            badge.style.setProperty('--ub-rx', ((.5 - y) * 12).toFixed(2) + 'deg');
            badge.style.setProperty('--ub-gx', (x * 100).toFixed(1) + '%');
            badge.style.setProperty('--ub-gy', (y * 100).toFixed(1) + '%');
        });
        document.addEventListener('pointerout', function (e) {
            var badge = e.target.closest ? e.target.closest('[data-ub]') : null;
            if (!badge || (e.relatedTarget && badge.contains(e.relatedTarget))) { return; }
            badge.style.removeProperty('--ub-rx');
            badge.style.removeProperty('--ub-ry');
        });
    })();
</script>
