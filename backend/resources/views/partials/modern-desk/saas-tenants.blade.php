{{--
    Modern view, SaaS tenants: "Departures board". The tenant list becomes an airport departures board: a dark board with an amber header, every
    tenant a row whose name and state turn over on split-flap tiles when the page opens, usage as small counters, the Switch Context form as a gate
    button and the Save form as the gate desk. Included by admin/saas-tenants.blade.php, so it reads that view's $tenants and $activeTenantId. This
    partial is the title strip with a live board clock (the browser's local time); the board itself is the classic tenants card, restyled with the
    data-bd markers, so every form, field name, old() value and link is the classic one. The create form and the user assignment stay classic
    forms, restyled.
--}}
@php
    $bdTenants = collect($tenants ?? []);
    $bdActive = $bdTenants->where('status', 'active')->count();
    $bdHold = $bdTenants->count() - $bdActive;
@endphp

<section class="mu-only mu-desk-bd" data-mu-desk="saas-tenants" aria-label="Departures board">
    <header class="mu-bdh">
        <div class="mu-bdh__title">
            <h2>Departures</h2>
            <p>Every tenant is a flight on the board. A tenant on time is active, a tenant on hold is inactive.</p>
        </div>
        <div class="mu-bdh__clock" aria-label="Local time">
            <span class="mu-bdh__clock-k">Local time</span>
            <span class="mu-bdh__clock-v" data-bd-clock translate="no" aria-hidden="true">--:--:--</span>
        </div>
        <ul class="mu-bdh__chips">
            <li><x-icon name="building-2" :size="15" /> <strong translate="no">{{ $bdTenants->count() }}</strong> <span>Tenants</span></li>
            <li data-lit="{{ $bdActive > 0 ? 1 : 0 }}"><i aria-hidden="true"></i> <strong translate="no">{{ $bdActive }}</strong> <span>Active</span></li>
            <li data-warn="{{ $bdHold > 0 ? 1 : 0 }}"><x-icon name="pause" :size="15" /> <strong translate="no">{{ $bdHold }}</strong> <span>Inactive</span></li>
        </ul>
    </header>
</section>

<style>
    html[data-ui="modern"] .mu-only.mu-desk-bd { display: block !important; margin: 4px 0 0; color: #f4f4f5; }
    html[data-ui="modern"] .mu-desk-bd h2 { margin: 0; color: #fff; letter-spacing: -.02em; text-shadow: 0 2px 14px rgba(0, 0, 0, .45); }

    {{-- Title strip with the clock --}}
    html[data-ui="modern"] .mu-bdh { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 10px 22px; align-items: end; padding: 4px 4px 0; animation: mu-bd-rise .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    @keyframes mu-bd-rise { from { opacity: 0; transform: translateY(14px); } }
    html[data-ui="modern"] .mu-bdh__title h2 { font-size: clamp(2rem, 3.2vw, 2.8rem); font-weight: 700; line-height: 1.05; text-transform: uppercase; letter-spacing: .04em; }
    html[data-ui="modern"] .mu-bdh__title p { margin: 8px 0 0; font-size: 14.5px; color: rgba(255, 255, 255, .74); max-width: 60ch; }
    html[data-ui="modern"] .mu-bdh__clock { display: grid; justify-items: end; gap: 4px; }
    html[data-ui="modern"] .mu-bdh__clock-k { font-size: 10.5px; letter-spacing: .16em; text-transform: uppercase; color: #f4f4f5; }
    html[data-ui="modern"] .mu-bdh__clock-v { font-family: var(--mu-mono); font-size: 30px; font-weight: 700; letter-spacing: .08em; color: #f4f4f5; padding: 4px 14px; border-radius: 10px; background: rgba(0, 0, 0, .62); border: 1px solid rgba(255, 255, 255, .35); box-shadow: inset 0 0 18px rgba(255, 255, 255, .12), 0 8px 22px rgba(0, 0, 0, .35); text-shadow: 0 0 10px rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .mu-bdh__chips { grid-column: 1 / -1; list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-bdh__chips li { display: inline-flex; align-items: center; gap: 7px; padding: 6px 13px; border-radius: 99px; font-size: 13px; color: rgba(255, 255, 255, .86); border: 1px solid rgba(255, 255, 255, .15); border-top-color: rgba(255, 255, 255, .3); background: var(--mu-panel-fill); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); }
    html[data-ui="modern"] .mu-bdh__chips strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-bdh__chips li[data-warn="1"] { color: #fbbf24; border-color: rgba(251, 191, 36, .45); }
    html[data-ui="modern"] .mu-bdh__chips i { width: 8px; height: 8px; border-radius: 50%; background: rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .mu-bdh__chips li[data-lit="1"] i { background: #34d399; box-shadow: 0 0 8px rgba(52, 211, 153, .6); }

    {{-- Page order: the board first, then the create and context strip, then the user assignment (only when there are tenants; with none, the create form stays first). --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page > [data-bd-board]:has([data-bd-table]) { order: 1; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page:has([data-bd-table]) > [data-bd-top] { order: 2; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page:has([data-bd-table]) > [data-bd-assign] { order: 3; }

    {{-- The board: a dark panel with an amber header, a frame and screws --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-bd-board][data-bd-board] { container-type: inline-size; position: relative; border-radius: 22px !important; border: 1px solid rgba(255, 255, 255, .3) !important; background: linear-gradient(180deg, rgba(10, 12, 18, .94), rgba(4, 5, 8, .96)) !important; box-shadow: 0 26px 60px rgba(0, 0, 0, .5), inset 0 0 0 5px rgba(255, 255, 255, .03), inset 0 1px 0 rgba(255, 255, 255, .14) !important; -webkit-backdrop-filter: none !important; backdrop-filter: none !important; overflow: hidden; }
    html[data-ui="modern"] [data-bd-board] .ds-card__header { border-bottom: 1px solid rgba(255, 255, 255, .25); }
    html[data-ui="modern"] [data-bd-board] .ds-card__title { color: #f4f4f5 !important; text-transform: uppercase; letter-spacing: .14em; font-size: 13px; }
    html[data-ui="modern"] [data-bd-board] .ds-card__body { padding: 6px 14px 14px !important; }
    html[data-ui="modern"] [data-bd-board] .ds-table-wrap { border: 0 !important; background: none !important; box-shadow: none !important; overflow: visible !important; }
    html[data-ui="modern"] [data-bd-table], html[data-ui="modern"] [data-bd-table] :is(thead, tbody) { display: block; width: 100%; background: none !important; }
    html[data-ui="modern"] [data-bd-table] tr { display: grid; grid-template-columns: minmax(0, 1.55fr) minmax(112px, .65fr) minmax(0, .9fr) minmax(112px, .8fr) minmax(0, 1.6fr); gap: 0 18px; align-items: start; }
    html[data-ui="modern"] [data-bd-table] thead tr { padding: 10px 14px; border-bottom: 2px solid rgba(255, 255, 255, .45); }
    html[data-ui="modern"] [data-bd-table] th { padding: 0 !important; background: none !important; border: 0 !important; color: #f4f4f5 !important; font-family: var(--mu-mono); font-size: 11.5px !important; letter-spacing: .16em; text-transform: uppercase !important; text-align: left; }
    html[data-ui="modern"] [data-bd-table] tbody tr { position: relative; padding: 16px 14px; border-bottom: 1px solid rgba(255, 255, 255, .09); animation: mu-bd-row .5s ease backwards; animation-delay: calc(.12s + var(--bd-r, 0) * 70ms); }
    @keyframes mu-bd-row { from { opacity: 0; } }
    html[data-ui="modern"] [data-bd-table] tbody tr:target { background: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] [data-bd-table] td { padding: 0 !important; border: 0 !important; background: none !important; color: #e7ecf3; min-width: 0; }
    html[data-ui="modern"] [data-bd-plain] { position: absolute !important; width: 1px; height: 1px; margin: -1px !important; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-bd-c="tenant"] p { font-family: var(--mu-mono); font-size: 11.5px; color: rgba(255, 255, 255, .55) !important; margin-top: 6px; overflow-wrap: anywhere; }

    {{-- Split-flap tiles --}}
    html[data-ui="modern"] .mu-only.mu-bd-flap { display: inline-flex !important; flex-wrap: nowrap; gap: 2px; perspective: 600px; max-width: 100%; }
    html[data-ui="modern"] .mu-bd-flap i { position: relative; display: inline-grid; place-items: center; width: 17px; height: 28px; border-radius: 3px; font-style: normal; font-family: var(--mu-mono); font-size: 16px; font-weight: 700; color: #f8fafc; background: linear-gradient(180deg, #2b2f3a 0 49%, #12141b 51% 100%); box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .08), 0 2px 5px rgba(0, 0, 0, .5); transform-origin: 50% 50%; animation: mu-bd-flip .7s cubic-bezier(.3, 1.4, .5, 1) backwards; animation-delay: calc(.3s + var(--bd-r, 0) * 70ms + var(--c, 0) * 38ms); }
    html[data-ui="modern"] .mu-bd-flap i::after { content: ""; position: absolute; left: 0; right: 0; top: 50%; height: 1px; background: rgba(0, 0, 0, .75); box-shadow: 0 1px 0 rgba(255, 255, 255, .08); }
    @keyframes mu-bd-flip { 0% { transform: rotateX(-90deg); opacity: 0; } 55% { transform: rotateX(18deg); opacity: 1; } 100% { transform: rotateX(0); } }
    html[data-ui="modern"] .mu-bd-flap--status i { width: 15px; height: 24px; font-size: 13px; }
    html[data-ui="modern"] [data-bd-state="active"] .mu-bd-flap--status i { color: #34d399; text-shadow: 0 0 6px rgba(52, 211, 153, .4); }
    html[data-ui="modern"] [data-bd-state="hold"] .mu-bd-flap--status i { color: #fbbf24; text-shadow: 0 0 6px rgba(251, 191, 36, .4); }
    html[data-ui="modern"] [data-bd-state="hold"] .mu-bd-flap:not(.mu-bd-flap--status) i { color: rgba(248, 250, 252, .6); }

    {{-- Usage as small counters --}}
    html[data-ui="modern"] [data-bd-c="usage"] { display: grid; gap: 4px; }
    html[data-ui="modern"] [data-bd-c="usage"] p { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin: 0; padding: 3px 0; font-size: 12px; color: rgba(255, 255, 255, .62); border-bottom: 1px dotted rgba(255, 255, 255, .14); }
    html[data-ui="modern"] [data-bd-c="usage"] p span { min-width: 34px; text-align: center; padding: 1px 7px; border-radius: 4px; font-family: var(--mu-mono); font-size: 13px; font-weight: 700 !important; color: #f4f4f5; background: rgba(0, 0, 0, .55); box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .25); }

    {{-- Gate: Switch Context, and the desk where a tenant is edited --}}
    html[data-ui="modern"] [data-bd-c="context"] .ds-btn { border-radius: 8px; font-family: var(--mu-mono); text-transform: uppercase; letter-spacing: .06em; color: #f4f4f5 !important; background: rgba(255, 255, 255, .1) !important; border: 1px solid rgba(255, 255, 255, .5) !important; }
    html[data-ui="modern"] [data-bd-c="context"] .ds-btn:hover { background: rgba(255, 255, 255, .24) !important; }
    html[data-ui="modern"] [data-bd-c="manage"] form { display: grid !important; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 6px 8px !important; }
    html[data-ui="modern"] [data-bd-c="manage"] form > * { margin: 0 !important; }
    html[data-ui="modern"] [data-bd-c="manage"] :is(input, select) { height: 36px; border-radius: 8px !important; font-size: 13px; color: #f8fafc !important; background: rgba(255, 255, 255, .07) !important; border: 1px solid rgba(255, 255, 255, .2) !important; }
    html[data-ui="modern"] [data-bd-c="manage"] input.font-mono { font-family: var(--mu-mono); }
    html[data-ui="modern"] [data-bd-c="manage"] select option { color: #111; }
    html[data-ui="modern"] [data-bd-c="manage"] form > .ds-btn { width: 100%; justify-content: center; }
    html[data-ui="modern"] [data-bd-c="manage"] form > .ds-btn:last-child { align-self: stretch; }

    {{-- Narrow board: each tenant becomes a stacked boarding card --}}
    @container (max-width: 900px) {
        html[data-ui="modern"] [data-bd-table] thead { display: none; }
        html[data-ui="modern"] [data-bd-table] tbody tr { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 14px 18px; }
        html[data-ui="modern"] [data-bd-c="tenant"], html[data-ui="modern"] [data-bd-c="manage"] { grid-column: 1 / -1; }
    }

    {{-- Create Tenant and Platform Context: quieter, dark glass strips --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-bd-context] { padding: 0 !important; }
    html[data-ui="modern"] [data-bd-top] { align-items: start; }
    html[data-ui="modern"] [data-bd-create] .ds-card__title { color: #f4f4f5 !important; text-transform: uppercase; letter-spacing: .12em; font-size: 13px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-bd-create] { border-left: 3px dashed rgba(255, 255, 255, .5) !important; }

    {{-- User to tenant assignment: the same board look, lighter --}}
    html[data-ui="modern"] [data-bd-assign] .ds-table thead th { color: #f4f4f5 !important; font-family: var(--mu-mono); font-size: 11.5px !important; letter-spacing: .14em; text-transform: uppercase; }
    html[data-ui="modern"] [data-bd-assign] .ds-card__title { color: #f4f4f5 !important; text-transform: uppercase; letter-spacing: .12em; font-size: 13px; }

    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-bdh, html[data-ui="modern"] [data-bd-table] tbody tr, html[data-ui="modern"] .mu-bd-flap i { animation: none !important; }
    }
    @media (max-width: 640px) {
        html[data-ui="modern"] .mu-bdh { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-bdh__clock { justify-items: start; }
    }
</style>

<script>
    (function () {
        var clock = document.querySelector('[data-bd-clock]');
        if (!clock) { return; }
        function tick() {
            var d = new Date();
            var p = function (n) { return (n < 10 ? '0' : '') + n; };
            clock.textContent = p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds());
        }
        tick();
        setInterval(tick, 1000);
    })();
</script>
