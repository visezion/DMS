{{--
    Modern view, Devices: "Fleet", a liquid-glass roster of every PC. Included by admin/devices.blade.php, so it reads that view's
    $devices (the current page), $fleetTotal, $statusTotals, $statusFilter, $deviceGroupNames. Real data only: every card is a device of
    this page and shows its state (Device::presence()), OS, last check-in with a recency meter, group and agent version at a glance.
    Hovering or focusing a card slides up its quick actions (Open, Re-enroll, Delete, Force Delete, Quick Edit status): the same routes,
    fields and confirmations as the classic cards. The Cards/List switch is a layout of the same markup (kept in this browser).
    The search form uses the classic GET parameters (q, status, sort, dir). Shown only in the modern view (.mu-only); the classic
    header, number row and Device List card stay in the page, untouched, and are hidden in the modern view.
--}}
@php
    $muPage = $devices->getCollection();
    $muCounts = ['online' => 0, 'offline' => 0, 'pending' => 0, 'quarantined' => 0];
    foreach ($muPage as $muD) {
        $muS = $muD->presence();
        $muCounts[$muS] = ($muCounts[$muS] ?? 0) + 1;
    }
    $muHelp = \App\Support\PageHelp::forCurrentRoute();
    $muPageN = $muPage->count();
    // The segments count every device that matches the search (the controller's statusTotals), not only this page.
    $muAllN = $muPageN;
    if (isset($statusTotals) && is_array($statusTotals)) {
        $muCounts = array_intersect_key($statusTotals, $muCounts) + $muCounts;
        $muAllN = (int) ($statusTotals['all'] ?? $muPageN);
    }
    $muPct = $muAllN > 0 ? (int) round($muCounts['online'] * 100 / $muAllN) : 0;
    $muKeep = array_filter(request()->only(['q', 'sort', 'dir']), fn ($v) => is_string($v) && $v !== '');
    $muActive = (string) ($statusFilter ?? '');
    $muStatuses = ['online' => 'Online', 'offline' => 'Offline', 'pending' => 'Pending', 'quarantined' => 'Quarantined'];
    $muGroups = isset($deviceGroupNames) && is_array($deviceGroupNames) ? $deviceGroupNames : [];
@endphp

<section class="mu-only mu-desk-devices" data-mu-desk="devices" aria-label="Fleet">
    <header class="mu-dv-head">
        <div class="mu-dv-head__text">
            <h1>Devices</h1>
            <div class="mu-dv-head__row">
                <p>Hover or focus a card for quick actions, click its name to open the device.</p>
                <details class="ds-help" data-page-help>
                    <summary class="ds-help__btn" title="What is this page about?" aria-label="What is this page about?">
                        <x-icon name="circle-help" :size="16" />
                    </summary>
                    <div class="ds-help__panel" role="note">
                        <p class="ds-help__title">About Devices</p>
                        @if ($muHelp)
                            <x-ui.page-help-body :entry="$muHelp" />
                        @else
                            <p>See every enrolled device, check its status and open it to manage it.</p>
                        @endif
                    </div>
                </details>
            </div>
        </div>
        <span class="mu-dv-live"><span class="mu-dv-live__dot"></span> <span>Live</span></span>
        <a class="mu-dv-primary" href="{{ route('admin.enroll-devices') }}"><x-icon name="plus" :size="15" /> <span>Enroll New Device</span></a>
    </header>

    @foreach (['device_delete', 'device_force_delete'] as $muErrKey)
        @error($muErrKey)
            <div class="mu-dv-error" role="alert">{{ $message }}</div>
        @enderror
    @endforeach

    <div class="mu-dv-pulse mu-lg">
        <div class="mu-dv-pulse__figure">
            <strong translate="no">{{ $muCounts['online'] }}</strong>
            <span>Online</span>
        </div>
        <div class="mu-dv-pulse__main">
            <div class="mu-dv-bar" role="img" aria-label="Fleet health">
                @forelse ($muStatuses as $muKey => $muLabel)
                    @if ($muCounts[$muKey] > 0)
                        <span class="mu-dv-bar__seg" data-tone="{{ $muKey }}" style="flex: {{ $muCounts[$muKey] }} 1 0; --d: {{ $loop->index }}" title="{{ $muLabel }}: {{ $muCounts[$muKey] }}"></span>
                    @endif
                @empty
                @endforelse
                @if ($muAllN === 0)<span class="mu-dv-bar__seg" data-tone="offline" style="flex: 1 1 0; opacity: .25"></span>@endif
            </div>
            <nav class="mu-dv-seg" aria-label="Status filters">
                <a class="mu-dv-seg__opt" data-tone="all" href="{{ route('admin.devices', $muKeep) }}" @if ($muActive === '') aria-current="true" @endif><span>All statuses</span> <strong translate="no">{{ $muAllN }}</strong></a>
                @foreach ($muStatuses as $muKey => $muLabel)
                    <a class="mu-dv-seg__opt" data-tone="{{ $muKey }}" href="{{ route('admin.devices', $muKeep + ['status' => $muKey]) }}" @if ($muActive === $muKey) aria-current="true" @endif><span class="mu-dv-dot" data-tone="{{ $muKey }}"></span> <span>{{ $muLabel }}</span> <strong translate="no">{{ $muCounts[$muKey] }}</strong></a>
                @endforeach
            </nav>
        </div>
        <div class="mu-dv-pulse__side">
            <span><span>Total Fleet</span> <strong translate="no">{{ $fleetTotal ?? $devices->total() }}</strong></span>
            <span><span>On this page</span> <strong translate="no">{{ $muPageN }}</strong></span>
        </div>
    </div>

    {{-- The same search as the classic list: a GET form with the same parameter names. The status chosen above travels with it. --}}
    <form method="GET" action="{{ route('admin.devices') }}" class="mu-dv-filter" role="search">
        <label class="mu-dv-search">
            <x-icon name="search" :size="16" />
            <input type="text" name="q" value="{{ $searchQuery ?? '' }}" placeholder="Search hostname, mesh ID, OS, device ID..." aria-label="Search hostname, mesh ID, OS, device ID..." />
        </label>
        @if ($muActive !== '')<input type="hidden" name="status" value="{{ $muActive }}" />@endif
        <select name="sort" aria-label="Sort by">
            <option value="">Recently updated</option>
            <option value="hostname" @selected(($sortKey ?? '') === 'hostname')>Hostname</option>
            <option value="last_seen" @selected(($sortKey ?? '') === 'last_seen')>Last Check-in</option>
        </select>
        <select name="dir" aria-label="Order">
            <option value="" @selected(! in_array(request()->query('dir'), ['asc', 'desc'], true))>Automatic order</option>
            <option value="asc" @selected(request()->query('dir') === 'asc')>Ascending</option>
            <option value="desc" @selected(request()->query('dir') === 'desc')>Descending</option>
        </select>
        <button type="submit" class="mu-dv-primary mu-dv-primary--sm"><x-icon name="search" :size="15" /> <span>Search</span></button>
        @if (! empty($searchQuery))
            <a class="mu-dv-ghost" href="{{ route('admin.devices', array_filter(['status' => $muActive])) }}"><x-icon name="x" :size="15" /> <span>Clear</span></a>
        @endif
        <span class="mu-dv-sum">Page {{ $devices->currentPage() }} of {{ $devices->lastPage() }} | Showing {{ $devices->count() }} / {{ $devices->total() }}</span>
        <span class="mu-dv-view" role="group" aria-label="{{ \App\Support\Admin\UiText::t('View') }}">
            <button type="button" aria-pressed="true" data-mu-dv-view="cards"><x-icon name="layout-grid" :size="16" /><span class="sr-only">Cards</span></button>
            <button type="button" aria-pressed="false" data-mu-dv-view="list"><x-icon name="menu" :size="16" /><span class="sr-only">List</span></button>
        </span>
    </form>

    <div class="mu-dv-grid" data-mu-dv-grid data-view="cards">
        @forelse ($muPage as $muDev)
            @php
                $muSt = $muDev->presence();
                $muOs = trim($muDev->os_name.' '.$muDev->os_version);
                $muWin = stripos((string) $muDev->os_name, 'windows') !== false;
                $muSeen = $muDev->last_seen_at;
                $muMins = $muSeen ? (int) abs($muSeen->diffInMinutes(now())) : null;
                $muLit = $muMins === null ? 0 : ($muSt === 'online' ? 5 : ($muMins < 60 ? 4 : ($muMins < 1440 ? 3 : ($muMins < 10080 ? 2 : 1))));
                $muGrp = $muGroups[(string) $muDev->id] ?? [];
                $muFailed = (int) ($muDev->failed_runs ?? 0);
            @endphp
            <article class="mu-dv-card mu-lg" data-mu-dv-card data-tone="{{ $muSt }}" style="--i: {{ $loop->index }}">
                <div class="mu-dv-card__top">
                    <span class="mu-dv-orb" data-tone="{{ $muSt }}" aria-hidden="true"><span></span></span>
                    <span class="mu-dv-state" data-tone="{{ $muSt }}">{{ \App\Support\Admin\JobTypeLabel::statusLabel($muSt) }}</span>
                    <span class="mu-dv-os" aria-hidden="true">
                        @if ($muWin)
                            <svg viewBox="0 0 16 16" focusable="false"><rect x="1" y="1" width="6.5" height="6.5" rx="1"/><rect x="8.5" y="1" width="6.5" height="6.5" rx="1"/><rect x="1" y="8.5" width="6.5" height="6.5" rx="1"/><rect x="8.5" y="8.5" width="6.5" height="6.5" rx="1"/></svg>
                        @else
                            <x-icon name="monitor" :size="16" />
                        @endif
                    </span>
                </div>
                <div class="mu-dv-card__id">
                    <h3 class="mu-dv-name"><a class="mu-dv-name__link" href="{{ route('admin.devices.show', $muDev->id) }}" translate="no">{{ $muDev->hostname }}</a></h3>
                    <p class="mu-dv-os-line" translate="no" title="{{ $muOs }}">{{ $muOs !== '' ? $muOs : '-' }}</p>
                </div>
                <div class="mu-dv-seen">
                    <span class="mu-dv-meter" data-lit="{{ $muLit }}" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i></span>
                    <span class="mu-dv-seen__text"><span>Last Check-in</span> <strong>{{ $muSeen ? $muSeen->diffForHumans() : 'never' }}</strong></span>
                </div>
                <div class="mu-dv-meta">
                    @if (count($muGrp) > 0)
                        <span class="mu-dv-chip" title="{{ collect($muGrp)->pluck('name')->implode(', ') }}"><x-icon name="layers" :size="12" /> <span translate="no">{{ $muGrp[0]['name'] }}</span>@if (count($muGrp) > 1) <em translate="no">+{{ count($muGrp) - 1 }}</em>@endif</span>
                    @else
                        <span class="mu-dv-chip is-empty"><x-icon name="layers" :size="12" /> <span>No group</span></span>
                    @endif
                    @if ($muDev->agent_version)<span class="mu-dv-chip" translate="no">v{{ $muDev->agent_version }}</span>@endif
                    @if ($muFailed > 0)<span class="mu-dv-chip is-bad" title="Failed jobs"><x-icon name="triangle-alert" :size="12" /> <strong translate="no">{{ $muFailed }}</strong></span>@endif
                </div>

                {{-- Quick actions: every action of the classic cards, posting to the same routes with the same confirmations. --}}
                <div class="mu-dv-tray">
                    <a class="mu-dv-btn is-main" href="{{ route('admin.devices.show', $muDev->id) }}" title="Details"><x-icon name="arrow-right" :size="14" /><span>Details</span></a>
                    <form method="POST" action="{{ route('admin.devices.reenroll', $muDev->id) }}" onsubmit="return confirm('Re-enroll this device? Its identity is revoked and DMS stops managing this PC. It does not come back by itself: you must run the agent install command on the PC again, as administrator, before it reappears in DMS.');">
                        @csrf
                        <button type="submit" class="mu-dv-btn" title="Re-enroll"><x-icon name="refresh-cw" :size="14" /><span>Re-enroll</span></button>
                    </form>
                    <form method="POST" action="{{ route('admin.devices.delete', $muDev->id) }}" class="device-delete-form" data-delete-mode="delete" onsubmit="return handleDeviceDeleteSubmit(event);">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="admin_password" value="">
                        <button type="submit" class="mu-dv-btn is-danger" title="Delete"><x-icon name="trash-2" :size="14" /><span>Delete</span></button>
                    </form>
                    <form method="POST" action="{{ route('admin.devices.force-delete', $muDev->id) }}" class="device-delete-form" data-delete-mode="force" onsubmit="return handleDeviceDeleteSubmit(event);">
                        @csrf
                        <input type="hidden" name="admin_password" value="">
                        <button type="submit" class="mu-dv-btn is-danger" title="Force Delete"><x-icon name="shield-alert" :size="14" /><span>Force Delete</span></button>
                    </form>
                    <form method="POST" action="{{ route('admin.devices.update', $muDev->id) }}" class="mu-dv-edit">
                        @csrf
                        @method('PATCH')
                        <span class="mu-dv-edit__label">Quick Edit</span>
                        <select name="status" aria-label="Status">
                            @foreach (['pending', 'online', 'offline', 'quarantined'] as $muEditStatus)
                                <option value="{{ $muEditStatus }}" @selected($muDev->status === $muEditStatus)>{{ \App\Support\Admin\JobTypeLabel::statusLabel($muEditStatus) }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="mu-dv-btn"><span>Save</span></button>
                    </form>
                </div>
            </article>
        @empty
            <p class="mu-dv-empty mu-lg"><x-icon name="monitor" :size="24" />
                @if (($searchQuery ?? '') !== '' || ($statusFilter ?? '') !== '')
                    <strong>No device matches your search</strong> <span>Change the search text or the status filter, or press Clear to see every device.</span>
                @else
                    <strong>No devices found</strong> <span>Use Enroll Devices to onboard your first endpoint.</span>
                @endif
            </p>
        @endforelse
    </div>

    @if ($devices->hasPages())
        <div class="mu-dv-pages">{{ $devices->links() }}</div>
    @endif
</section>

<script>
    (function () {
        // Cards or list: the same cards in another layout; the choice is kept in this browser (the classic page uses the same key).
        document.querySelectorAll('[data-mu-dv-grid]').forEach(function (grid) {
            if (grid.dataset.muReady) return;
            grid.dataset.muReady = '1';
            var buttons = document.querySelectorAll('[data-mu-dv-view]');
            function setView(view) {
                grid.setAttribute('data-view', view === 'list' ? 'list' : 'cards');
                buttons.forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-mu-dv-view') === view ? 'true' : 'false'); });
                try { localStorage.setItem('dms.devices.view', view === 'list' ? 'list' : 'cards'); } catch (e) {}
            }
            buttons.forEach(function (b) { b.addEventListener('click', function () { setView(b.getAttribute('data-mu-dv-view')); }); });
            try { if (localStorage.getItem('dms.devices.view') === 'list') { setView('list'); } } catch (e) {}
        });
        // Sort and order apply as soon as they change.
        document.querySelectorAll('.mu-dv-filter select').forEach(function (s) {
            s.addEventListener('change', function () { if (s.form && s.form.requestSubmit) { s.form.requestSubmit(); } else if (s.form) { s.form.submit(); } });
        });
    })();
</script>

<style>
    {{-- The segments and cards show the number row of the classic page, so only that row is hidden. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="devices"] .ds-stats { display: none !important; }
    html[data-ui="modern"] .mu-desk-devices ~ :is(.ds-page-header, .devices-classic-card, .ds-stats) { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-devices { display: grid !important; gap: 14px; margin-bottom: 20px; color: var(--lg-text); font-family: var(--lg-font); position: relative; z-index: 6; }
    html[data-ui="modern"] .mu-desk-devices :where(a:is(:link, :visited)) { color: inherit; text-decoration: none; }

    {{-- Head --}}
    html[data-ui="modern"] .mu-dv-head { display: flex; align-items: flex-end; gap: 12px; flex-wrap: wrap; animation: mu-dv-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mu-dv-head__text { flex: 1 1 18rem; min-width: 0; }
    html[data-ui="modern"] .mu-desk-devices h1 { margin: 0; font-size: clamp(2rem, 4vw, 2.75rem); font-weight: 800; letter-spacing: -.035em; line-height: 1.05; color: var(--lg-text); }
    html[data-ui="modern"] .mu-dv-head__row { display: flex; align-items: center; gap: 6px; margin-top: 6px; min-width: 0; }
    html[data-ui="modern"] .mu-dv-head__row > p { margin: 0; font-size: 14px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-dv-head .ds-help__btn { color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-dv-head .ds-help__btn:hover, html[data-ui="modern"] .mu-dv-head .ds-help[open] .ds-help__btn { color: var(--lg-text); background: var(--lg-control); }
    html[data-ui="modern"] .mu-dv-live { display: inline-flex; align-items: center; gap: 8px; padding: 7px 14px; border-radius: 99px; font-size: 13px; color: var(--lg-text-2); background: var(--lg-control); border: 1px solid var(--lg-border); }
    html[data-ui="modern"] .mu-dv-live__dot { width: 8px; height: 8px; border-radius: 50%; background: var(--lg-ok); animation: mu-dv-blink 1.6s ease-in-out infinite; }
    @keyframes mu-dv-blink { 50% { opacity: .35; transform: scale(.7); } }
    html[data-ui="modern"] .mu-dv-primary { display: inline-flex; align-items: center; justify-content: center; gap: 7px; min-height: 38px; padding: 0 18px; border: 0; border-radius: 99px; font-size: 14px; font-weight: 650; cursor: pointer; color: var(--lg-on-light) !important; background: var(--lg-control-on); box-shadow: 0 6px 18px rgba(0, 0, 0, .25), inset 0 1px 0 rgba(255, 255, 255, .8); transition: transform .35s var(--lg-spring), box-shadow .35s var(--lg-spring); }
    html[data-ui="modern"] .mu-dv-primary:hover { transform: translateY(-2px); box-shadow: 0 10px 24px rgba(0, 0, 0, .3), inset 0 1px 0 #fff; }
    html[data-ui="modern"] .mu-dv-primary:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-dv-primary--sm { min-height: 36px; padding: 0 16px; font-size: 13.5px; }
    html[data-ui="modern"] .mu-dv-ghost { display: inline-flex; align-items: center; gap: 6px; min-height: 36px; padding: 0 14px; border-radius: 99px; font-size: 13.5px; font-weight: 600; color: var(--lg-text) !important; background: var(--lg-control); border: 1px solid var(--lg-border); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mu-dv-ghost:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-dv-error { padding: 10px 16px; border-radius: var(--lg-r-md); font-size: 13.5px; color: var(--lg-text); background: var(--lg-control); border: 1px solid var(--lg-bad); }

    {{-- Fleet pulse: one lens with the live count, the proportion bar and the segmented status filter --}}
    html[data-ui="modern"] .mu-dv-pulse { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: 12px 28px; padding: 20px 26px; border-radius: var(--lg-r-xl); animation: mu-dv-rise .6s var(--lg-spring) .06s backwards; }
    html[data-ui="modern"] .mu-dv-pulse__figure { display: grid; justify-items: start; gap: 2px; }
    html[data-ui="modern"] .mu-dv-pulse__figure strong { font-size: clamp(2.6rem, 5vw, 3.6rem); line-height: 1; font-weight: 800; letter-spacing: -.04em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-dv-pulse__figure span { font-size: 13px; color: var(--lg-text-2); display: inline-flex; align-items: center; gap: 7px; }
    html[data-ui="modern"] .mu-dv-pulse__figure span::before { content: ""; width: 8px; height: 8px; border-radius: 50%; background: var(--lg-ok); animation: mu-dv-blink 1.6s ease-in-out infinite; }
    html[data-ui="modern"] .mu-dv-pulse__main { display: grid; gap: 14px; min-width: 0; }
    html[data-ui="modern"] .mu-dv-bar { display: flex; gap: 4px; height: 12px; }
    html[data-ui="modern"] .mu-dv-bar__seg { min-width: 10px; border-radius: 99px; background: #a1a1aa; transform-origin: left center; animation: mu-dv-grow 1s var(--lg-spring) backwards; animation-delay: calc(.25s + var(--d, 0) * .12s); }
    html[data-ui="modern"] .mu-dv-bar__seg[data-tone="online"] { background: var(--lg-ok); }
    html[data-ui="modern"] .mu-dv-bar__seg[data-tone="pending"] { background: var(--lg-warn); }
    html[data-ui="modern"] .mu-dv-bar__seg[data-tone="quarantined"] { background: var(--lg-bad); }
    html[data-ui="modern"] .mu-dv-bar__seg[data-tone="offline"] { background: rgba(255, 255, 255, .28); }
    @keyframes mu-dv-grow { from { transform: scaleX(0); opacity: 0; } }
    html[data-ui="modern"] .mu-dv-pulse__side { display: grid; gap: 6px; justify-items: end; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-dv-pulse__side strong { margin-left: 6px; color: var(--lg-text); font-variant-numeric: tabular-nums; }

    {{-- Segmented control --}}
    html[data-ui="modern"] .mu-dv-seg { display: flex; gap: 2px; padding: 3px; border-radius: 99px; background: rgba(0, 0, 0, .28); border: 1px solid var(--lg-sep); overflow-x: auto; scrollbar-width: none; max-width: 100%; width: fit-content; }
    html[data-ui="modern"] .mu-dv-seg::-webkit-scrollbar { display: none; }
    html[data-ui="modern"] .mu-dv-seg__opt { display: inline-flex; align-items: center; gap: 7px; flex: none; min-height: 32px; padding: 0 14px; border-radius: 99px; font-size: 13.5px; font-weight: 550; color: var(--lg-text-2) !important; transition: background .35s var(--lg-spring), color .25s, transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mu-dv-seg__opt strong { font-variant-numeric: tabular-nums; color: var(--lg-text); font-weight: 650; }
    html[data-ui="modern"] .mu-dv-seg__opt:hover { background: var(--lg-control); }
    html[data-ui="modern"] .mu-dv-seg__opt:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-dv-seg__opt[aria-current="true"] { background: var(--lg-control-on); color: var(--lg-on-light) !important; box-shadow: 0 3px 10px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .mu-dv-seg__opt[aria-current="true"] strong { color: var(--lg-on-light); }
    html[data-ui="modern"] .mu-dv-seg__opt:focus-visible { outline: 2px solid var(--lg-text); outline-offset: 2px; }
    html[data-ui="modern"] .mu-dv-dot { width: 8px; height: 8px; flex: none; border-radius: 50%; background: #a1a1aa; }
    html[data-ui="modern"] .mu-dv-dot[data-tone="online"] { background: var(--lg-ok); }
    html[data-ui="modern"] .mu-dv-dot[data-tone="pending"] { background: var(--lg-warn); }
    html[data-ui="modern"] .mu-dv-dot[data-tone="quarantined"] { background: var(--lg-bad); }

    {{-- Search and sort --}}
    html[data-ui="modern"] .mu-dv-filter { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; min-width: 0; animation: mu-dv-rise .6s var(--lg-spring) .12s backwards; }
    html[data-ui="modern"] .mu-dv-search { flex: 1 1 16rem; min-width: 0; display: flex; align-items: center; gap: 9px; min-height: 40px; padding: 0 16px; border-radius: 99px; color: var(--lg-text-2); background: var(--lg-control); border: 1px solid var(--lg-border); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .14); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); transition: border-color .3s, background .3s; }
    html[data-ui="modern"] .mu-dv-search:focus-within { border-color: rgba(255, 255, 255, .6); background: rgba(255, 255, 255, .2); }
    html[data-ui="modern"] .mu-dv-search input { flex: 1; min-width: 0; border: 0; outline: none; background: transparent; color: var(--lg-text); font-size: 14px; box-shadow: none; padding: 0; }
    html[data-ui="modern"] .mu-dv-search input::placeholder { color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-dv-filter select { min-height: 40px; max-width: 100%; padding: 0 14px; border-radius: 99px; font-size: 13.5px; color: var(--lg-text); background: var(--lg-control); border: 1px solid var(--lg-border); color-scheme: dark; }
    html[data-ui="modern"] .mu-dv-filter select option { background: #1f1f24; color: #f5f5f7; }
    html[data-ui="modern"] .mu-dv-filter :is(select, button, a, input):focus-visible { outline: 2px solid var(--lg-text); outline-offset: 2px; }
    html[data-ui="modern"] .mu-dv-sum { font-size: 13px; color: var(--lg-text-2); font-variant-numeric: tabular-nums; margin-left: auto; }
    html[data-ui="modern"] .mu-dv-view { display: inline-flex; gap: 2px; padding: 3px; border-radius: 99px; background: rgba(0, 0, 0, .28); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-dv-view button { display: grid; place-items: center; width: 34px; height: 32px; border: 0; border-radius: 99px; cursor: pointer; color: var(--lg-text-2); background: transparent; transition: background .35s var(--lg-spring), color .25s, transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mu-dv-view button[aria-pressed="true"] { background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .mu-dv-view button:active { transform: scale(.94); }

    {{-- Cards --}}
    html[data-ui="modern"] .mu-dv-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(248px, 1fr)); gap: 14px; }
    html[data-ui="modern"] .mu-dv-card { --t: 161, 161, 170; position: relative; display: grid; grid-template-rows: auto auto auto auto; gap: 12px; align-content: start; min-height: 214px; padding: 16px 18px 16px; border-radius: var(--lg-r-lg); overflow: hidden;
        animation: mu-dv-rise .6s var(--lg-spring) backwards; animation-delay: calc(.18s + min(var(--i, 0) * 35ms, .7s)); transition: transform .45s var(--lg-spring), box-shadow .45s var(--lg-spring), border-color .3s; }
    html[data-ui="modern"] .mu-dv-card[data-tone="online"] { --t: 52, 211, 153; }
    html[data-ui="modern"] .mu-dv-card[data-tone="pending"] { --t: 251, 191, 36; }
    html[data-ui="modern"] .mu-dv-card[data-tone="quarantined"] { --t: 251, 113, 133; }
    html[data-ui="modern"] .mu-dv-card[data-tone="offline"] { background: var(--lg-fill), rgba(14, 14, 18, calc(.34 + var(--mu-frost, .3) * .3)); }
    html[data-ui="modern"] .mu-dv-card[data-tone="offline"] :is(.mu-dv-name, .mu-dv-os-line) { opacity: .72; }
    html[data-ui="modern"] .mu-dv-card:is(:hover, :focus-within) { transform: translateY(-5px); border-color: rgba(255, 255, 255, .42); box-shadow: var(--lg-edge), 0 26px 56px rgba(0, 0, 0, .42), 0 2px 8px rgba(0, 0, 0, .2); }
    html[data-ui="modern"] .mu-dv-card__top { display: flex; align-items: center; gap: 10px; }
    html[data-ui="modern"] .mu-dv-orb { position: relative; display: grid; place-items: center; width: 22px; height: 22px; flex: none; }
    html[data-ui="modern"] .mu-dv-orb span { width: 10px; height: 10px; border-radius: 50%; background: rgb(var(--t)); }
    html[data-ui="modern"] .mu-dv-orb::before { content: ""; position: absolute; inset: 1px; border-radius: 50%; border: 1.5px solid rgb(var(--t)); opacity: 0; }
    html[data-ui="modern"] .mu-dv-card[data-tone="online"] .mu-dv-orb::before { animation: mu-dv-ping 2.4s ease-out infinite; animation-delay: calc(var(--i, 0) * -180ms); }
    html[data-ui="modern"] .mu-dv-card[data-tone="quarantined"] .mu-dv-orb span { animation: mu-dv-blink 1s ease-in-out infinite; }
    html[data-ui="modern"] .mu-dv-card[data-tone="pending"] .mu-dv-orb span { animation: mu-dv-blink 1.8s ease-in-out infinite; }
    @keyframes mu-dv-ping { 0% { transform: scale(.5); opacity: .9; } 100% { transform: scale(1.6); opacity: 0; } }
    html[data-ui="modern"] .mu-dv-state { font-size: 12px; font-weight: 650; letter-spacing: .02em; color: rgb(var(--t)); }
    html[data-ui="modern"] .mu-dv-card[data-tone="offline"] .mu-dv-state { color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-dv-os { margin-left: auto; display: grid; place-items: center; width: 30px; height: 30px; border-radius: 10px; color: var(--lg-text-2); background: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .mu-dv-os svg { width: 15px; height: 15px; fill: currentColor; }
    html[data-ui="modern"] .mu-dv-card__id { min-width: 0; }
    html[data-ui="modern"] .mu-dv-name { margin: 0; font-size: 1.3rem; font-weight: 750; letter-spacing: -.025em; line-height: 1.15; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-dv-name__link { color: var(--lg-text) !important; }
    html[data-ui="modern"] .mu-dv-name__link::after { content: ""; position: absolute; inset: 0; z-index: 1; border-radius: inherit; }
    html[data-ui="modern"] .mu-dv-name__link:focus-visible { outline: none; }
    html[data-ui="modern"] .mu-dv-card:has(.mu-dv-name__link:focus-visible) { box-shadow: var(--lg-edge), var(--lg-shadow), 0 0 0 2px var(--lg-text); }
    html[data-ui="modern"] .mu-dv-os-line { margin: 3px 0 0; font-size: 13px; color: var(--lg-text-2); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-dv-seen { display: flex; align-items: center; gap: 10px; }
    html[data-ui="modern"] .mu-dv-seen__text { display: grid; font-size: 11.5px; color: var(--lg-text-3); line-height: 1.3; }
    html[data-ui="modern"] .mu-dv-seen__text strong { font-size: 13px; font-weight: 600; color: var(--lg-text); }
    html[data-ui="modern"] .mu-dv-meter { display: inline-flex; align-items: flex-end; gap: 2px; height: 20px; flex: none; }
    html[data-ui="modern"] .mu-dv-meter i { width: 4px; border-radius: 2px; background: rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mu-dv-meter i:nth-child(1) { height: 6px; } html[data-ui="modern"] .mu-dv-meter i:nth-child(2) { height: 9px; } html[data-ui="modern"] .mu-dv-meter i:nth-child(3) { height: 12px; } html[data-ui="modern"] .mu-dv-meter i:nth-child(4) { height: 16px; } html[data-ui="modern"] .mu-dv-meter i:nth-child(5) { height: 20px; }
    html[data-ui="modern"] .mu-dv-meter[data-lit="1"] i:nth-child(-n+1), html[data-ui="modern"] .mu-dv-meter[data-lit="2"] i:nth-child(-n+2), html[data-ui="modern"] .mu-dv-meter[data-lit="3"] i:nth-child(-n+3), html[data-ui="modern"] .mu-dv-meter[data-lit="4"] i:nth-child(-n+4), html[data-ui="modern"] .mu-dv-meter[data-lit="5"] i { background: rgb(var(--t)); }
    html[data-ui="modern"] .mu-dv-card[data-tone="offline"] .mu-dv-meter i { background: rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mu-dv-card[data-tone="offline"] .mu-dv-meter[data-lit="1"] i:nth-child(-n+1), html[data-ui="modern"] .mu-dv-card[data-tone="offline"] .mu-dv-meter[data-lit="2"] i:nth-child(-n+2), html[data-ui="modern"] .mu-dv-card[data-tone="offline"] .mu-dv-meter[data-lit="3"] i:nth-child(-n+3), html[data-ui="modern"] .mu-dv-card[data-tone="offline"] .mu-dv-meter[data-lit="4"] i:nth-child(-n+4) { background: rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .mu-dv-meta { display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .mu-dv-chip { display: inline-flex; align-items: center; gap: 5px; max-width: 100%; padding: 3px 10px; border-radius: 99px; font-size: 11.5px; font-weight: 550; color: var(--lg-text-2); background: rgba(255, 255, 255, .09); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-dv-chip > span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 11ch; }
    html[data-ui="modern"] .mu-dv-chip em { font-style: normal; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-dv-chip.is-empty { opacity: .6; }
    html[data-ui="modern"] .mu-dv-chip.is-bad { color: var(--lg-bad); border-color: rgba(251, 113, 133, .45); }

    {{-- Quick actions slide up over the lower part of the card --}}
    html[data-ui="modern"] .mu-dv-tray { position: absolute; left: 8px; right: 8px; bottom: 8px; z-index: 2; display: flex; flex-wrap: wrap; gap: 6px; padding: 10px; border-radius: var(--lg-r-md); border: 1px solid var(--lg-border);
        background: rgba(16, 16, 21, .94); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); box-shadow: 0 10px 26px rgba(0, 0, 0, .4);
        opacity: 0; transform: translateY(40%) scale(.97); pointer-events: none; transition: opacity .3s var(--lg-spring), transform .45s var(--lg-spring); }
    html[data-ui="modern"] .mu-dv-card:is(:hover, :focus-within) .mu-dv-tray { opacity: 1; transform: none; pointer-events: auto; }
    html[data-ui="modern"] .mu-dv-tray form { margin: 0; }
    html[data-ui="modern"] .mu-dv-btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-height: 30px; padding: 0 12px; border-radius: 99px; font-size: 12.5px; font-weight: 600; cursor: pointer; white-space: nowrap; color: var(--lg-text) !important; background: var(--lg-control); border: 1px solid var(--lg-border); transition: transform .3s var(--lg-spring), background .25s; }
    html[data-ui="modern"] .mu-dv-btn:hover { background: rgba(255, 255, 255, .26); }
    html[data-ui="modern"] .mu-dv-btn:active { transform: scale(.96); }
    html[data-ui="modern"] .mu-dv-btn:focus-visible { outline: 2px solid var(--lg-text); outline-offset: 2px; }
    html[data-ui="modern"] .mu-dv-btn.is-main { background: var(--lg-control-on); color: var(--lg-on-light) !important; border-color: transparent; }
    html[data-ui="modern"] .mu-dv-btn.is-danger svg { color: var(--lg-bad); }
    html[data-ui="modern"] .mu-dv-edit { flex: 1 1 100%; display: flex; align-items: center; gap: 6px; }
    html[data-ui="modern"] .mu-dv-edit__label { font-size: 11.5px; color: var(--lg-text-3); margin-right: 2px; }
    html[data-ui="modern"] .mu-dv-edit select { flex: 1; min-width: 0; min-height: 30px; padding: 0 10px; border-radius: 99px; font-size: 12.5px; color: var(--lg-text); background: var(--lg-control); border: 1px solid var(--lg-border); color-scheme: dark; }
    html[data-ui="modern"] .mu-dv-edit select option { background: #1f1f24; color: #f5f5f7; }
    {{-- With a mouse the tray floats over the card: Re-enroll, Delete and Force Delete are round icon buttons (their names stay as
         tooltips and accessible names) so the tray is two rows and the PC name above it stays visible. --}}
    @media (hover: hover) {
        html[data-ui="modern"] .mu-dv-grid:not([data-view="list"]) .mu-dv-tray .mu-dv-btn:not(.is-main):not(.mu-dv-edit .mu-dv-btn) { width: 32px; padding: 0; }
        html[data-ui="modern"] .mu-dv-grid:not([data-view="list"]) .mu-dv-tray .mu-dv-btn:not(.is-main):not(.mu-dv-edit .mu-dv-btn) span { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
        html[data-ui="modern"] .mu-dv-grid:not([data-view="list"]) .mu-dv-tray .mu-dv-edit { flex-basis: 100%; }
    }
    @media (hover: none) {
        html[data-ui="modern"] .mu-dv-card { min-height: 0; }
        html[data-ui="modern"] .mu-dv-tray { position: static; opacity: 1; transform: none; pointer-events: auto; padding: 4px 0 0; background: none; -webkit-backdrop-filter: none; backdrop-filter: none; border: 0; border-top: 1px solid var(--lg-sep); border-radius: 0; box-shadow: none; padding-top: 12px; }
    }

    {{-- List layout: the same cards as inset rows --}}
    html[data-ui="modern"] .mu-dv-grid[data-view="list"] { grid-template-columns: minmax(0, 1fr); gap: 8px; }
    html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-card { grid-template-rows: none; grid-template-columns: minmax(130px, 1.2fr) 118px minmax(150px, .8fr) minmax(0, 1fr) auto; grid-template-areas: "id top seen meta tray"; align-items: center; min-height: 0; padding: 10px 18px; border-radius: var(--lg-r-lg); gap: 14px; }
    html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-card__id { grid-area: id; }
    html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-card__top { grid-area: top; }
    html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-os { margin-left: 0; order: -1; }
    html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-seen { grid-area: seen; }
    html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-meta { grid-area: meta; }
    html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-name { font-size: 1.05rem; }
    html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-card:is(:hover, :focus-within) { transform: translateY(-2px); }
    html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-tray { grid-area: tray; position: static; z-index: 2; opacity: 1; transform: none; pointer-events: auto; padding: 0; background: none; border: 0; box-shadow: none; -webkit-backdrop-filter: none; backdrop-filter: none; flex-wrap: nowrap; justify-content: flex-end; }
    html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-tray .mu-dv-btn:not(.is-main) span { display: none; }
    html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-tray .mu-dv-btn:not(.is-main) { width: 32px; padding: 0; }
    html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-edit { display: none; }
    html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-card:is(:hover, :focus-within) .mu-dv-edit { display: flex; position: absolute; right: 18px; top: calc(100% - 4px); z-index: 4; padding: 8px; border-radius: 14px; background: rgba(10, 10, 14, .96); border: 1px solid var(--lg-border); }

    html[data-ui="modern"] .mu-dv-empty { grid-column: 1 / -1; display: grid; justify-items: center; gap: 6px; padding: 38px 20px; margin: 0; text-align: center; border-radius: var(--lg-r-xl); color: var(--lg-text-2); font-size: 14px; }
    html[data-ui="modern"] .mu-dv-empty strong { font-size: 1.2rem; color: var(--lg-text); letter-spacing: -.02em; }

    {{-- Pagination --}}
    html[data-ui="modern"] .mu-dv-pages { display: flex; justify-content: center; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-dv-pages nav { width: 100%; }
    html[data-ui="modern"] .mu-dv-pages nav > div:first-child { display: none; }
    html[data-ui="modern"] .mu-dv-pages nav > div:last-child { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 10px; }
    html[data-ui="modern"] .mu-dv-pages p { color: var(--lg-text-2) !important; font-size: 13px; margin: 0; }
    html[data-ui="modern"] .mu-dv-pages span.relative, html[data-ui="modern"] .mu-dv-pages .inline-flex { display: inline-flex; flex-wrap: wrap; gap: 4px; box-shadow: none !important; }
    html[data-ui="modern"] .mu-dv-pages :is(a, span[aria-current] > span, span[aria-disabled] > span, span.cursor-default) { min-width: 36px; min-height: 36px; display: inline-flex; align-items: center; justify-content: center; padding: 0 12px; margin: 0 !important; border-radius: 99px !important; font-size: 13px; color: var(--lg-text) !important; background: var(--lg-control) !important; border: 1px solid var(--lg-border) !important; transition: transform .3s var(--lg-spring); }
    html[data-ui="modern"] .mu-dv-pages a:hover { background: rgba(255, 255, 255, .26) !important; }
    html[data-ui="modern"] .mu-dv-pages a:active { transform: scale(.95); }
    html[data-ui="modern"] .mu-dv-pages span[aria-current] > span { background: var(--lg-control-on) !important; color: var(--lg-on-light) !important; font-weight: 700; }
    html[data-ui="modern"] .mu-dv-pages span[aria-disabled] > span { opacity: .45; }
    html[data-ui="modern"] .mu-dv-pages svg { width: 16px; height: 16px; }

    {{-- The password sheet of Delete and Force Delete (a script of the page opens it) --}}
    html[data-ui="modern"] #delete-device-modal { background: rgba(0, 0, 0, .5); -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); }
    html[data-ui="modern"] #delete-device-modal > div > div { border-radius: var(--lg-r-xl); border: 1px solid var(--lg-border); color: var(--lg-text); background: var(--lg-fill), rgba(20, 20, 26, .9); box-shadow: var(--lg-edge), 0 30px 80px rgba(0, 0, 0, .55); }
    html[data-ui="modern"] #delete-device-modal :is(.border-b, .border-t) { border-color: var(--lg-sep); }
    html[data-ui="modern"] #delete-device-modal :is(h3, label) { color: var(--lg-text); }
    html[data-ui="modern"] #delete-device-modal :is(p, #delete-device-modal-subtitle) { color: var(--lg-text-2); }
    html[data-ui="modern"] #delete-device-modal-warning { border-radius: var(--lg-r-sm); border-color: rgba(251, 113, 133, .5) !important; background: rgba(251, 113, 133, .12) !important; color: #ffd5db !important; }
    html[data-ui="modern"] #delete-device-modal input[type="password"] { border-radius: 99px; color: var(--lg-text); background: var(--lg-control); border: 1px solid var(--lg-border); }
    html[data-ui="modern"] #delete-device-modal-error { background: rgba(251, 113, 133, .14) !important; border-color: rgba(251, 113, 133, .5) !important; color: #ffd5db !important; }
    html[data-ui="modern"] #delete-device-cancel { border-radius: 99px; color: var(--lg-text); background: var(--lg-control); border: 1px solid var(--lg-border); padding: 8px 16px; }
    html[data-ui="modern"] #delete-device-confirm { border-radius: 99px; color: var(--lg-on-light) !important; background: var(--lg-control-on) !important; padding: 8px 16px; }

    @keyframes mu-dv-rise { from { opacity: 0; transform: translateY(18px) scale(.98); } to { opacity: 1; transform: none; } }

    @media (max-width: 1100px) {
        html[data-ui="modern"] .mu-dv-pulse { grid-template-columns: auto minmax(0, 1fr); }
        html[data-ui="modern"] .mu-dv-pulse__side { grid-column: 1 / -1; grid-auto-flow: column; justify-content: start; gap: 18px; justify-items: start; }
        html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-card { grid-template-columns: minmax(0, 1fr) auto; grid-template-areas: "id top" "seen seen" "meta meta" "tray tray"; gap: 10px 14px; padding: 14px 18px; }
        html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-tray { justify-content: flex-start; }
        html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-tray .mu-dv-btn:not(.is-main) { width: auto; padding: 0 12px; }
        html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-tray .mu-dv-btn:not(.is-main) span { display: inline; }
        html[data-ui="modern"] .mu-dv-grid[data-view="list"] .mu-dv-edit { display: flex; position: static; padding: 0; background: none; border: 0; }
    }
    @media (max-width: 560px) {
        html[data-ui="modern"] .mu-dv-pulse { padding: 16px 18px; grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-dv-grid { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-dv-sum { margin-left: 0; flex-basis: 100%; order: 9; }
        html[data-ui="modern"] .mu-dv-head .mu-dv-primary { width: 100%; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-devices, html[data-ui="modern"] .mu-desk-devices * { animation: none !important; transition: none !important; }
    }
</style>
