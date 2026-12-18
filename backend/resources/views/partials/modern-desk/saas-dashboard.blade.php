{{--
    Modern view, SaaS dashboard: "Tenant skyline". Every tenant is a building under a night sky: taller means more devices, lit windows are devices
    that are online, a rose beacon on the roof means failed jobs, a hazard tape means an inactive tenant, a beam and a flag mark the active context.
    The totals are the horizon line under the city. Click a building to read that tenant in the panel below it, with the same Switch Context form
    and Manage link as the classic fleet table. Included by admin/saas-dashboard.blade.php, so it reads that view's $tenants, $summary and
    $activeTenantId. Shown only in the modern view (.mu-only); there it replaces the classic number cards and the fleet table (data-sk-classic).
    Only real numbers: users, devices, online devices, jobs and the last audit time per tenant. No ids beyond what the classic table shows.
--}}
@php
    $skTenants = collect($tenants ?? [])->values();
    $skMaxDevices = max(1, (int) $skTenants->max('devices_count'));
    $skSelected = $activeTenantId ? $skTenants->search(fn ($t) => (string) $t->id === (string) $activeTenantId) : false;
    $skSelected = $skSelected === false ? 0 : (int) $skSelected;
    $skFailed = (int) ($summary['jobs_failed'] ?? 0);
@endphp

<section class="mu-only mu-desk-sk" data-mu-desk="saas-dashboard" aria-label="Tenant skyline">
    <header class="mu-skh">
        <div class="mu-skh__title">
            <h2>Tenant skyline</h2>
            <p>Every tenant is a building. Taller means more devices, a lit window is a device that is online.</p>
        </div>
        <ul class="mu-skh__legend">
            <li><i class="mu-sk-key mu-sk-key--lit" aria-hidden="true"></i> <span>Device online</span></li>
            <li><i class="mu-sk-key mu-sk-key--beacon" aria-hidden="true"></i> <span>Failed jobs</span></li>
            <li><i class="mu-sk-key mu-sk-key--tape" aria-hidden="true"></i> <span>Inactive tenant</span></li>
            <li><i class="mu-sk-key mu-sk-key--ctx" aria-hidden="true"></i> <span>Active context</span></li>
        </ul>
    </header>

    <div class="mu-sk-sky">
        <span class="mu-sk-stars" aria-hidden="true"></span>
        <span class="mu-sk-moon" aria-hidden="true"></span>
        <span class="mu-sk-far" aria-hidden="true"></span>

        @if ($skTenants->isEmpty())
            <div class="mu-sk-empty">
                <x-icon name="building-2" :size="30" />
                <h3>No tenants found.</h3>
                <p>Create the first tenant to separate one organization from another.</p>
                <a class="mu-skh__cta" href="{{ route('admin.saas.tenants') }}"><x-icon name="plus" :size="16" /> <span>Open Tenant Management</span></a>
            </div>
        @else
            <ol class="mu-sk-row" aria-label="Tenants">
                @foreach ($skTenants as $skI => $skT)
                    @php
                        $skDevices = (int) $skT->devices_count;
                        $skOnline = (int) $skT->online_devices_count;
                        $skActive = $skT->status === 'active';
                        $skHeight = (int) round(78 + 200 * sqrt($skDevices / $skMaxDevices));
                        $skWidth = 74 + min((int) $skT->users_count, 8) * 5;
                        $skWindows = $skDevices === 0 ? 8 : min($skDevices, 60);
                        $skLit = ($skActive && $skDevices > 0) ? (int) min($skWindows, max($skOnline > 0 ? 1 : 0, round($skOnline / $skDevices * $skWindows))) : 0;
                        $skOrder = collect(range(0, $skWindows - 1))->sortBy(fn ($n) => md5($skT->id.$n))->values()->flip();
                        $skFailedJobs = (int) $skT->jobs_failed_count;
                    @endphp
                    <li class="mu-sk-b" style="--h: {{ $skHeight }}px; --w: {{ $skWidth }}px; --i: {{ min($skI, 20) }}; --hue: {{ crc32((string) $skT->id) % 360 }}" data-state="{{ $skActive ? 'active' : 'paused' }}" data-ctx="{{ $activeTenantId === $skT->id ? 1 : 0 }}" data-fail="{{ $skFailedJobs > 0 ? 1 : 0 }}" data-sel="{{ $skI === $skSelected ? 1 : 0 }}">
                        <button type="button" class="mu-sk-bld" data-sk-pick="{{ $skI }}" aria-pressed="{{ $skI === $skSelected ? 'true' : 'false' }}">
                            <span class="mu-sk-ant" aria-hidden="true"><i></i></span>
                            <span class="mu-sk-count" translate="no">{{ $skDevices }}</span>
                            <span class="mu-sk-body" aria-hidden="true">
                                @for ($skW = 0; $skW < $skWindows; $skW++)<i{!! $skOrder[$skW] < $skLit ? ' class="is-lit"' : '' !!}></i>@endfor
                            </span>
                            <span class="sr-only" translate="no">{{ $skT->name }}</span>
                        </button>
                        <span class="mu-sk-name" translate="no">{{ $skT->name }}</span>
                    </li>
                @endforeach
            </ol>
        @endif

        {{-- The horizon: the totals across all tenants --}}
        <div class="mu-sk-ground">
            <ul class="mu-sk-ticks">
                <li><span class="mu-sk-ticks__k">Tenants</span><strong translate="no">{{ (int) ($summary['tenants_total'] ?? 0) }}</strong><span class="mu-sk-ticks__h"><span>Active</span> <b translate="no">{{ (int) ($summary['tenants_active'] ?? 0) }}</b> <span>Inactive</span> <b translate="no">{{ (int) ($summary['tenants_inactive'] ?? 0) }}</b></span></li>
                <li><span class="mu-sk-ticks__k">Users</span><strong translate="no">{{ (int) ($summary['users_total'] ?? 0) }}</strong><span class="mu-sk-ticks__h"><span>Platform accounts</span> <b translate="no">{{ (int) ($summary['platform_users'] ?? 0) }}</b></span></li>
                <li><span class="mu-sk-ticks__k">Devices</span><strong translate="no">{{ (int) ($summary['devices_total'] ?? 0) }}</strong><span class="mu-sk-ticks__h"><span>Online now</span> <b translate="no">{{ (int) ($summary['devices_online'] ?? 0) }}</b></span></li>
                <li><span class="mu-sk-ticks__k">Jobs</span><strong translate="no">{{ (int) ($summary['jobs_total'] ?? 0) }}</strong><span class="mu-sk-ticks__h"><span>Queue active</span> <b translate="no">{{ (int) ($summary['jobs_active'] ?? 0) }}</b></span></li>
                <li data-bad="{{ $skFailed > 0 ? 1 : 0 }}"><span class="mu-sk-ticks__k">Failed Jobs</span><strong translate="no">{{ $skFailed }}</strong><span class="mu-sk-ticks__h"><span>Review retries and delivery posture.</span></span></li>
            </ul>
        </div>
    </div>

    {{-- The picked tenant: the same facts, Switch Context form and Manage link as the classic fleet table row. --}}
    @if ($skTenants->isNotEmpty())
        <div class="mu-sk-insp" aria-live="polite">
            @foreach ($skTenants as $skI => $skT)
                @php
                    $skLastAudit = $skT->last_audit_at ? \Illuminate\Support\Carbon::parse($skT->last_audit_at) : null;
                @endphp
                <article class="mu-sk-panel" data-sk-panel="{{ $skI }}" style="--hue: {{ crc32((string) $skT->id) % 360 }}" @if ($skI !== $skSelected) hidden @endif>
                    <div class="mu-sk-panel__who">
                        <h3 translate="no">{{ $skT->name }}</h3>
                        <p class="mu-sk-panel__slug" translate="no">{{ $skT->slug }}</p>
                        <p class="mu-sk-panel__id" translate="no">{{ $skT->id }}</p>
                        <x-ui.badge :tone="$skT->status === 'active' ? 'success' : 'warning'" :icon="$skT->status === 'active' ? 'circle-check' : 'pause'">{{ $skT->status }}</x-ui.badge>
                    </div>
                    <dl class="mu-sk-panel__stats">
                        <div><dt>Users</dt><dd translate="no">{{ (int) $skT->users_count }}</dd></div>
                        <div><dt>Devices</dt><dd translate="no">{{ (int) $skT->devices_count }}</dd></div>
                        <div data-on="{{ (int) $skT->online_devices_count > 0 ? 1 : 0 }}"><dt>Online</dt><dd translate="no">{{ (int) $skT->online_devices_count }}</dd></div>
                        <div><dt>Jobs</dt><dd translate="no">{{ (int) $skT->jobs_total_count }}</dd></div>
                        <div><dt>Active</dt><dd translate="no">{{ (int) $skT->jobs_active_count }}</dd></div>
                        <div data-bad="{{ (int) $skT->jobs_failed_count > 0 ? 1 : 0 }}"><dt>Failed</dt><dd translate="no">{{ (int) $skT->jobs_failed_count }}</dd></div>
                    </dl>
                    <div class="mu-sk-panel__audit">
                        <p class="mu-sk-panel__k">Last Audit Event</p>
                        @if ($skLastAudit)
                            <p class="mu-sk-panel__v" translate="no">{{ $skLastAudit->locale(app()->getLocale())->diffForHumans() }}</p>
                            <p class="mu-sk-panel__s" translate="no">{{ $skLastAudit->format('Y-m-d H:i:s') }}</p>
                        @else
                            <p class="mu-sk-panel__s">No events</p>
                        @endif
                    </div>
                    <div class="mu-sk-panel__acts">
                        @if ($activeTenantId === $skT->id)
                            <x-ui.badge tone="info" icon="circle-check">active context</x-ui.badge>
                        @elseif ($skT->status !== 'active')
                            <x-ui.badge tone="neutral" icon="pause">inactive tenant</x-ui.badge>
                        @else
                            <form method="POST" action="{{ route('admin.saas.tenants.switch', $skT->id) }}">
                                @csrf
                                <x-ui.button type="submit" variant="secondary" size="sm">Switch Context</x-ui.button>
                            </form>
                        @endif
                        <x-ui.button variant="ghost" size="sm" :href="route('admin.saas.tenants').'#tenant-'.$skT->id">Manage</x-ui.button>
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</section>

<style>
    {{-- Hidden in the modern view: the classic number cards and the fleet table. The Platform Context bar stays, as a slim strip. --}}
    html[data-ui="modern"] [data-sk-classic] { display: none !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-sk-context] { padding: 0 !important; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page [data-sk-context] .ds-hero__grid { padding: 10px 16px; }

    html[data-ui="modern"] .mu-only.mu-desk-sk { display: grid !important; gap: 18px; margin-bottom: 8px; color: #f4f4f5; }
    html[data-ui="modern"] .mu-desk-sk :is(h2, h3) { margin: 0; color: #fff; letter-spacing: -.02em; }
    html[data-ui="modern"] .mu-desk-sk a:is(:link, :visited) { text-decoration: none; }

    {{-- Head --}}
    html[data-ui="modern"] .mu-skh { display: grid; grid-template-columns: minmax(0, 1fr); gap: 10px 20px; align-items: end; padding: 4px 4px 0; animation: mu-sk-rise .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    @keyframes mu-sk-rise { from { opacity: 0; transform: translateY(14px); } }
    html[data-ui="modern"] .mu-skh__title h2 { font-size: clamp(2rem, 3.2vw, 2.8rem); font-weight: 700; line-height: 1.05; text-shadow: 0 2px 14px rgba(0, 0, 0, .45); }
    html[data-ui="modern"] .mu-skh__title p { margin: 8px 0 0; font-size: 14.5px; color: rgba(255, 255, 255, .74); max-width: 60ch; }
    html[data-ui="modern"] .mu-skh__cta { display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: 99px; font-size: 14px; font-weight: 600; color: #0b0b0f !important; border: 1px solid rgba(255, 255, 255, .6); background: linear-gradient(135deg, #ffffff, #d4d4d8); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .3), 0 10px 26px rgba(0, 0, 0, .25); transition: transform .2s cubic-bezier(.3, 1.4, .5, 1); }
    html[data-ui="modern"] .mu-skh__cta:hover { transform: translateY(-2px) scale(1.03); }
    html[data-ui="modern"] .mu-skh__legend { grid-column: 1 / -1; list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-skh__legend li { display: inline-flex; align-items: center; gap: 8px; padding: 5px 13px; border-radius: 99px; font-size: 12.5px; color: rgba(255, 255, 255, .84); border: 1px solid rgba(255, 255, 255, .15); background: var(--mu-panel-fill); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); }
    html[data-ui="modern"] .mu-sk-key { display: inline-block; width: 10px; height: 12px; border-radius: 2px; }
    html[data-ui="modern"] .mu-sk-key--lit { background: #34d399; box-shadow: 0 0 8px #34d399; }
    html[data-ui="modern"] .mu-sk-key--beacon { width: 10px; height: 10px; border-radius: 50%; background: #fb7185; box-shadow: 0 0 8px #fb7185; }
    html[data-ui="modern"] .mu-sk-key--tape { background: repeating-linear-gradient(45deg, #fbbf24 0 3px, #111 3px 6px); }
    html[data-ui="modern"] .mu-sk-key--ctx { width: 10px; height: 12px; background: linear-gradient(to top, rgba(255, 255, 255, .8), rgba(255, 255, 255, .1)); clip-path: polygon(35% 100%, 65% 100%, 100% 0, 0 0); }

    {{-- The sky --}}
    html[data-ui="modern"] .mu-sk-sky { --mu-sk-g: 128px; --mu-sk-n: 30px; position: relative; height: 490px; overflow: hidden; border-radius: 30px; border: 1px solid rgba(255, 255, 255, .18); border-top-color: rgba(255, 255, 255, .38);
        background: linear-gradient(180deg, rgba(6, 6, 8, .9), rgba(20, 20, 24, .82) 62%, rgba(44, 44, 50, .78)), linear-gradient(160deg, rgba(8, 8, 12, calc(.2 + var(--mu-frost, 0) * .3)), rgba(0, 0, 0, calc(.2 + var(--mu-frost, 0) * .3)));
        -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); box-shadow: 0 24px 56px rgba(0, 0, 0, .4), inset 0 1px 0 rgba(255, 255, 255, .18); animation: mu-sk-rise .7s cubic-bezier(.2, .8, .2, 1) backwards .1s; }
    html[data-ui="modern"] .mu-sk-stars { position: absolute; inset: 0 0 40% 0; pointer-events: none; opacity: .9;
        background: radial-gradient(1.4px 1.4px at 8% 22%, #fff, transparent), radial-gradient(1px 1px at 17% 60%, #fff, transparent), radial-gradient(1.6px 1.6px at 29% 14%, #fff, transparent), radial-gradient(1px 1px at 38% 48%, #fff, transparent), radial-gradient(1.4px 1.4px at 47% 26%, #fff, transparent), radial-gradient(1px 1px at 56% 62%, #fff, transparent), radial-gradient(1.6px 1.6px at 66% 12%, #fff, transparent), radial-gradient(1px 1px at 74% 40%, #fff, transparent), radial-gradient(1.4px 1.4px at 83% 70%, #fff, transparent), radial-gradient(1px 1px at 91% 30%, #fff, transparent), radial-gradient(1.2px 1.2px at 96% 56%, #fff, transparent);
        animation: mu-sk-twinkle 5s ease-in-out infinite; }
    @keyframes mu-sk-twinkle { 50% { opacity: .45; } }
    html[data-ui="modern"] .mu-sk-moon { position: absolute; top: 28px; right: 7%; width: 52px; height: 52px; border-radius: 50%; pointer-events: none; background: radial-gradient(circle at 35% 35%, #fafafa, #d4d4d8 55%, #a1a1aa); box-shadow: 0 0 30px rgba(255, 255, 255, .45), 0 0 90px rgba(255, 255, 255, .18); animation: mu-sk-moonrise 1.6s cubic-bezier(.2, .8, .2, 1) backwards .3s; }
    @keyframes mu-sk-moonrise { from { transform: translateY(60px); opacity: 0; } }
    html[data-ui="modern"] .mu-sk-far { position: absolute; left: 0; right: 0; bottom: var(--mu-sk-g); height: 150px; pointer-events: none; opacity: .5; background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='520' height='150' viewBox='0 0 520 150'%3E%3Cg fill='rgb(48,48,54)'%3E%3Crect x='0' y='70' width='40' height='80'/%3E%3Crect x='46' y='40' width='34' height='110'/%3E%3Crect x='86' y='88' width='50' height='62'/%3E%3Crect x='142' y='20' width='30' height='130'/%3E%3Crect x='178' y='64' width='44' height='86'/%3E%3Crect x='228' y='96' width='38' height='54'/%3E%3Crect x='272' y='34' width='36' height='116'/%3E%3Crect x='314' y='78' width='52' height='72'/%3E%3Crect x='372' y='50' width='32' height='100'/%3E%3Crect x='410' y='90' width='46' height='60'/%3E%3Crect x='462' y='26' width='34' height='124'/%3E%3C/g%3E%3C/svg%3E") repeat-x bottom left / 520px 150px; animation: mu-sk-drift 120s linear infinite; }
    @keyframes mu-sk-drift { to { background-position: -520px 100%; } }

    {{-- The city: one building per tenant, standing on the horizon --}}
    html[data-ui="modern"] .mu-sk-row { position: absolute; left: 0; right: 0; top: 0; bottom: calc(var(--mu-sk-g) - var(--mu-sk-n)); z-index: 2; margin: 0; padding: 0 34px; list-style: none; display: flex; align-items: flex-end; gap: 16px; overflow-x: auto; overflow-y: hidden; scrollbar-width: thin; }
    html[data-ui="modern"] .mu-sk-b { position: relative; flex: 0 0 auto; width: var(--w); animation: mu-sk-build .9s cubic-bezier(.2, 1, .3, 1) backwards; animation-delay: calc(.25s + var(--i) * 90ms); }
    @keyframes mu-sk-build { from { transform: scaleY(0); opacity: 0; } }
    html[data-ui="modern"] .mu-sk-b { transform-origin: bottom; }
    html[data-ui="modern"] .mu-sk-bld { position: relative; display: block; width: 100%; height: var(--h); padding: 0; border: 1px solid rgba(255, 255, 255, .22); border-bottom: 0; border-radius: 6px 6px 0 0; cursor: pointer; color: #fff;
        background: linear-gradient(180deg, hsl(0, 0%, calc(24% + var(--hue) * .03%)), hsl(0, 0%, calc(12% + var(--hue) * .02%))); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .22), inset -8px 0 14px rgba(0, 0, 0, .28), 0 0 0 0 rgba(255, 255, 255, 0); transition: filter .25s, box-shadow .3s, transform .25s; }
    html[data-ui="modern"] .mu-sk-bld:hover { filter: brightness(1.25); transform: translateY(-4px); }
    html[data-ui="modern"] .mu-sk-bld:focus-visible { outline: 2px solid #f4f4f5; outline-offset: 3px; }
    html[data-ui="modern"] .mu-sk-b[data-sel="1"] .mu-sk-bld { box-shadow: inset 0 1px 0 rgba(255, 255, 255, .3), inset -8px 0 14px rgba(0, 0, 0, .28), 0 0 0 2px rgba(255, 255, 255, .8), 0 0 22px rgba(255, 255, 255, .2); }
    html[data-ui="modern"] .mu-sk-body { position: absolute; inset: 22px 0 0 0; display: grid; grid-template-columns: repeat(auto-fill, 11px); justify-content: center; align-content: start; gap: 7px 6px; padding: 4px 8px; overflow: hidden; }
    html[data-ui="modern"] .mu-sk-body i { width: 11px; height: 14px; border-radius: 2px; background: rgba(255, 255, 255, .07); box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .05); }
    html[data-ui="modern"] .mu-sk-body i.is-lit { background: #fafafa; box-shadow: 0 0 8px rgba(255, 255, 255, .5); animation: mu-sk-flicker 4.6s ease-in-out infinite; }
    html[data-ui="modern"] .mu-sk-body i.is-lit:nth-child(3n) { animation-delay: -1.4s; }
    html[data-ui="modern"] .mu-sk-body i.is-lit:nth-child(5n) { animation-delay: -3.1s; animation-duration: 6.3s; }
    @keyframes mu-sk-flicker { 0%, 90%, 100% { opacity: 1; } 94% { opacity: .55; } }
    html[data-ui="modern"] .mu-sk-count { position: absolute; left: 0; right: 0; top: 4px; text-align: center; font-size: 12px; font-weight: 700; color: rgba(255, 255, 255, .9); font-variant-numeric: tabular-nums; text-shadow: 0 1px 3px rgba(0, 0, 0, .6); }
    html[data-ui="modern"] .mu-sk-ant { position: absolute; left: 50%; bottom: 100%; width: 2px; height: 24px; margin-left: -1px; background: rgba(255, 255, 255, .45); }
    html[data-ui="modern"] .mu-sk-ant i { position: absolute; left: -3px; top: -4px; width: 8px; height: 8px; border-radius: 50%; background: rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .mu-sk-b[data-fail="1"] .mu-sk-ant i { background: #fb7185; box-shadow: 0 0 10px #fb7185, 0 0 24px rgba(251, 113, 133, .6); animation: mu-sk-beacon 1.3s ease-in-out infinite; }
    @keyframes mu-sk-beacon { 50% { opacity: .25; box-shadow: 0 0 2px #fb7185; } }
    html[data-ui="modern"] .mu-sk-name { display: block; height: var(--mu-sk-n); line-height: var(--mu-sk-n); margin: 0 -10px; text-align: center; font-size: 12.5px; font-weight: 600; color: rgba(255, 255, 255, .88); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; text-shadow: 0 1px 3px rgba(0, 0, 0, .7); }
    html[data-ui="modern"] .mu-sk-b[data-sel="1"] .mu-sk-name { color: #fff; }

    {{-- Inactive tenant: dark, with hazard tape across it --}}
    html[data-ui="modern"] .mu-sk-b[data-state="paused"] .mu-sk-bld { filter: grayscale(.85) brightness(.8); }
    html[data-ui="modern"] .mu-sk-b[data-state="paused"] .mu-sk-bld::after { content: ""; position: absolute; left: -3px; right: -3px; top: 46%; height: 11px; transform: rotate(-6deg); background: repeating-linear-gradient(45deg, #fbbf24 0 8px, #111 8px 16px); box-shadow: 0 2px 6px rgba(0, 0, 0, .5); }
    html[data-ui="modern"] .mu-sk-b[data-state="paused"] .mu-sk-name { color: rgba(255, 255, 255, .5); }

    {{-- Active context: a beam from the roof and a flag on the mast --}}
    html[data-ui="modern"] .mu-sk-b[data-ctx="1"]::before { content: ""; position: absolute; left: 50%; bottom: calc(var(--h) + var(--mu-sk-n) + 24px); width: 150px; height: 190px; margin-left: -75px; pointer-events: none; background: linear-gradient(to top, rgba(255, 255, 255, .22), rgba(255, 255, 255, 0)); clip-path: polygon(46% 100%, 54% 100%, 100% 0, 0 0); transform-origin: 50% 100%; animation: mu-sk-beam 7s ease-in-out infinite; }
    @keyframes mu-sk-beam { 0%, 100% { transform: rotate(-6deg); } 50% { transform: rotate(6deg); } }
    html[data-ui="modern"] .mu-sk-b[data-ctx="1"] .mu-sk-ant::after { content: ""; position: absolute; left: 2px; top: 0; width: 16px; height: 10px; background: #f4f4f5; clip-path: polygon(0 0, 100% 50%, 0 100%); }

    {{-- Ground, horizon line and the totals --}}
    html[data-ui="modern"] .mu-sk-ground { position: absolute; left: 0; right: 0; bottom: 0; height: var(--mu-sk-g); z-index: 1; padding: 42px 26px 0; background: linear-gradient(180deg, rgba(10, 10, 12, .88), rgba(4, 4, 6, .95)); border-top: 1px solid rgba(255, 255, 255, .4); box-shadow: 0 -1px 18px rgba(255, 255, 255, .15); }
    html[data-ui="modern"] .mu-sk-ticks { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 14px; }
    html[data-ui="modern"] .mu-sk-ticks li { position: relative; display: grid; gap: 1px; padding-top: 12px; }
    html[data-ui="modern"] .mu-sk-ticks li::before { content: ""; position: absolute; left: 0; top: -6px; width: 2px; height: 14px; background: rgba(255, 255, 255, .8); box-shadow: 0 0 6px rgba(255, 255, 255, .35); }
    html[data-ui="modern"] .mu-sk-ticks li[data-bad="1"]::before { background: #fb7185; box-shadow: 0 0 8px #fb7185; }
    html[data-ui="modern"] .mu-sk-ticks__k { font-size: 10.5px; letter-spacing: .14em; text-transform: uppercase; color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .mu-sk-ticks strong { font-size: 24px; line-height: 1.1; font-weight: 700; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-sk-ticks li[data-bad="1"] strong { color: #fda4af; }
    html[data-ui="modern"] .mu-sk-ticks__h { font-size: 11.5px; color: rgba(255, 255, 255, .6); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-sk-ticks__h b { color: #fff; font-weight: 600; margin-right: 6px; }

    {{-- Empty --}}
    html[data-ui="modern"] .mu-sk-empty { position: absolute; left: 0; right: 0; bottom: var(--mu-sk-g); top: 40px; z-index: 2; display: grid; place-content: center; justify-items: center; gap: 10px; text-align: center; }
    html[data-ui="modern"] .mu-sk-empty p { margin: 0 0 6px; color: rgba(255, 255, 255, .7); }

    {{-- The picked tenant --}}
    html[data-ui="modern"] .mu-sk-insp { animation: mu-sk-rise .7s cubic-bezier(.2, .8, .2, 1) backwards .25s; }
    html[data-ui="modern"] .mu-sk-panel { display: grid; grid-template-columns: minmax(180px, 1.1fr) minmax(0, 2fr) minmax(150px, 1fr) auto; gap: 20px; align-items: center; padding: 18px 22px; border-radius: 24px; border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(255, 255, 255, .34); border-left: 4px solid hsl(0, 0%, calc(55% + var(--hue) * .04%));
        background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30))); -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); box-shadow: 0 18px 44px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .14); animation: mu-sk-rise .45s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] .mu-sk-panel[hidden] { display: none; }
    html[data-ui="modern"] .mu-sk-panel__who { display: grid; gap: 4px; justify-items: start; min-width: 0; }
    html[data-ui="modern"] .mu-sk-panel__who h3 { font-size: 1.45rem; font-weight: 700; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-sk-panel__slug { margin: 0; font-family: var(--mu-mono); font-size: 13px; color: rgba(255, 255, 255, .78); }
    html[data-ui="modern"] .mu-sk-panel__id { margin: 0 0 6px; font-family: var(--mu-mono); font-size: 11px; color: rgba(255, 255, 255, .45); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-sk-panel__stats { margin: 0; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px 12px; }
    html[data-ui="modern"] .mu-sk-panel__stats > div { padding: 8px 12px; border-radius: 14px; background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .mu-sk-panel__stats dt { font-size: 10.5px; letter-spacing: .12em; text-transform: uppercase; color: rgba(255, 255, 255, .55); }
    html[data-ui="modern"] .mu-sk-panel__stats dd { margin: 2px 0 0; font-size: 20px; font-weight: 700; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-sk-panel__stats > div[data-on="1"] dd { color: #fff; }
    html[data-ui="modern"] .mu-sk-panel__stats > div[data-bad="1"] { border-color: rgba(251, 113, 133, .5); background: rgba(251, 113, 133, .12); }
    html[data-ui="modern"] .mu-sk-panel__stats > div[data-bad="1"] dd { color: #fda4af; }
    html[data-ui="modern"] .mu-sk-panel__audit p { margin: 0; }
    html[data-ui="modern"] .mu-sk-panel__k { font-size: 10.5px; letter-spacing: .12em; text-transform: uppercase; color: rgba(255, 255, 255, .55); margin-bottom: 4px !important; }
    html[data-ui="modern"] .mu-sk-panel__v { font-size: 15px; font-weight: 600; color: #fff; }
    html[data-ui="modern"] .mu-sk-panel__s { font-size: 12.5px; color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .mu-sk-panel__acts { display: flex; flex-wrap: wrap; gap: 8px; justify-content: flex-end; align-items: center; }

    @media (max-width: 980px) {
        html[data-ui="modern"] .mu-sk-panel { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-sk-panel__acts { justify-content: flex-start; }
        html[data-ui="modern"] .mu-sk-ticks { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        html[data-ui="modern"] .mu-sk-sky { --mu-sk-g: 180px; height: 540px; }
        html[data-ui="modern"] .mu-sk-ground { padding-top: 28px; }
    }
    @media (max-width: 640px) {
        html[data-ui="modern"] .mu-skh { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-sk-panel__stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] :is(.mu-skh, .mu-sk-sky, .mu-sk-stars, .mu-sk-moon, .mu-sk-far, .mu-sk-b, .mu-sk-insp, .mu-sk-panel, .mu-sk-body i, .mu-sk-ant i) { animation: none !important; }
        html[data-ui="modern"] .mu-sk-b[data-ctx="1"]::before { animation: none !important; }
        html[data-ui="modern"] .mu-sk-bld { transition: none; }
    }
</style>

<script>
    (function () {
        document.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('[data-sk-pick]') : null;
            if (!btn) { return; }
            var root = btn.closest('[data-mu-desk="saas-dashboard"]');
            if (!root) { return; }
            var n = btn.getAttribute('data-sk-pick');
            root.querySelectorAll('[data-sk-pick]').forEach(function (b) {
                var on = b === btn;
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
                if (b.parentNode) { b.parentNode.setAttribute('data-sel', on ? '1' : '0'); }
            });
            root.querySelectorAll('[data-sk-panel]').forEach(function (p) {
                p.hidden = p.getAttribute('data-sk-panel') !== n;
            });
        });
    })();
</script>
