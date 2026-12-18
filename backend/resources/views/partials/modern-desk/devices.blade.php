{{--
    Modern view, Devices: the "Fleet wall", a mission-control wall. Included by admin/devices.blade.php, so it reads that view's
    $devices (the current page), $fleetTotal, $statusFilter. Real data only: every tile is a device of this page, colored by
    Device::presence(). The capsules link to the page's own status filter (?status=), the tiles to the device page.
    Shown only in the modern view (.mu-only). The wall is the whole page there: its head is the page title (with the help and the one
    Enroll button), it holds the search form (same GET parameters as the classic one), the page summary and the pagination, and every
    tile has an action menu (Details, Re-enroll, Delete, Force Delete, Quick Edit, same routes and confirmations as the classic cards).
    So the classic page header, number row and Device List card are hidden in the modern view; they stay untouched for the classic one.
--}}
@php
    $muPage = $devices->getCollection();
    $muTones = ['online' => 'online', 'offline' => 'offline', 'pending' => 'pending', 'quarantined' => 'quarantined'];
    $muCounts = ['online' => 0, 'offline' => 0, 'pending' => 0, 'quarantined' => 0];
    foreach ($muPage as $muD) {
        $muS = $muD->presence();
        $muCounts[$muS] = ($muCounts[$muS] ?? 0) + 1;
    }
    $muHelp = \App\Support\PageHelp::forCurrentRoute();
    $muPageN = $muPage->count();
    // The chips and the ring count every device that matches the search (the controller's statusTotals), not only this page.
    $muAllN = $muPageN;
    if (isset($statusTotals) && is_array($statusTotals)) {
        $muCounts = array_intersect_key($statusTotals, $muCounts) + $muCounts;
        $muAllN = (int) ($statusTotals['all'] ?? $muPageN);
    }
    $muPct = $muAllN > 0 ? (int) round($muCounts['online'] * 100 / $muAllN) : 0;
    $muKeep = array_filter(request()->only(['q', 'sort', 'dir']), fn ($v) => is_string($v) && $v !== '');
    $muActive = (string) ($statusFilter ?? '');
    $muSegs = [];
    $muStart = 0.0;
    foreach ($muCounts as $muKey => $muN) {
        if ($muN > 0 && $muAllN > 0) {
            $muLen = $muN * 100 / $muAllN;
            $muSegs[] = ['tone' => $muKey, 'len' => round(max(0.5, $muLen - ($muAllN > $muN ? 1.4 : 0)), 2), 'start' => round($muStart, 2)];
            $muStart += $muLen;
        }
    }
@endphp

<section class="mu-only mu-desk-devices" data-mu-desk="devices" aria-label="Fleet wall">
    <header class="mu-devices-head">
        <span class="mu-devices-head__icon"><x-icon name="activity" :size="22" /></span>
        <div class="mu-devices-head__text">
            <h1>Devices</h1>
            <div class="mu-devices-head__row">
                <p>Every enrolled device. Hover a screen for details, click to open it.</p>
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
        <span class="mu-devices-live"><span class="mu-devices-live__dot"></span> <span>Live</span></span>
        <a class="mu-devices-enroll" href="{{ route('admin.enroll-devices') }}"><x-icon name="plus" :size="15" /> <span>Enroll New Device</span></a>
    </header>

    <aside class="mu-devices-side">
        <div class="mu-devices-ring" role="img" aria-label="Status ring">
            <svg viewBox="0 0 120 120" aria-hidden="true" focusable="false">
                <circle class="mu-devices-ring__track" cx="60" cy="60" r="48" pathLength="100" />
                @foreach ($muSegs as $seg)
                    <circle class="mu-devices-ring__seg" data-tone="{{ $seg['tone'] }}" cx="60" cy="60" r="48" pathLength="100" stroke-dasharray="{{ $seg['len'] }} 100" stroke-dashoffset="-{{ $seg['start'] }}" style="--mu-d: {{ $loop->index }}" />
                @endforeach
            </svg>
            <span class="mu-devices-ring__mid"><strong translate="no">{{ $muPct }}%</strong><span>Online</span></span>
        </div>
        <ul class="mu-devices-total">
            <li><span>On this page</span> <strong translate="no">{{ $muPageN }}</strong></li>
            <li><span>Total Fleet</span> <strong translate="no">{{ $fleetTotal ?? $devices->total() }}</strong></li>
        </ul>
    </aside>

    <div class="mu-devices-main">
        @foreach (['device_delete', 'device_force_delete'] as $muErrKey)
            @error($muErrKey)
                <div class="mu-devices-error" role="alert">{{ $message }}</div>
            @enderror
        @endforeach

        {{-- The same search as the classic list: a GET form with the same parameter names. --}}
        <form method="GET" action="{{ route('admin.devices') }}" class="mu-devices-filter" role="search">
            <input type="text" name="q" value="{{ $searchQuery ?? '' }}" placeholder="Search hostname, mesh ID, OS, device ID..." aria-label="Search hostname, mesh ID, OS, device ID..." />
            <select name="status" aria-label="Status">
                <option value="">All statuses</option>
                @foreach (['online' => 'Online', 'offline' => 'Offline', 'pending' => 'Pending', 'quarantined' => 'Quarantined'] as $muStatusValue => $muStatusLabel)
                    <option value="{{ $muStatusValue }}" @selected(($statusFilter ?? '') === $muStatusValue)>{{ $muStatusLabel }}</option>
                @endforeach
            </select>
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
            <button type="submit" class="mu-devices-filter__go"><x-icon name="search" :size="15" /> <span>Search</span></button>
            @if (! empty($searchQuery))
                <a class="mu-devices-filter__clear" href="{{ route('admin.devices') }}"><x-icon name="x" :size="15" /> <span>Clear</span></a>
            @endif
        </form>

        <nav class="mu-devices-caps" aria-label="Status filters">
            <a class="mu-devices-cap" data-tone="all" href="{{ route('admin.devices', $muKeep) }}" @if ($muActive === '') aria-current="true" @endif><span class="mu-devices-cap__dot"></span> <span>All statuses</span> <strong translate="no">{{ $muAllN }}</strong></a>
            @foreach (['online' => 'Online', 'offline' => 'Offline', 'pending' => 'Pending', 'quarantined' => 'Quarantined'] as $capKey => $capLabel)
                <a class="mu-devices-cap" data-tone="{{ $capKey }}" href="{{ route('admin.devices', $muKeep + ['status' => $capKey]) }}" @if ($muActive === $capKey) aria-current="true" @endif><span class="mu-devices-cap__dot"></span> <span>{{ $capLabel }}</span> <strong translate="no">{{ $muCounts[$capKey] }}</strong></a>
            @endforeach
            <span class="mu-devices-sum">Page {{ $devices->currentPage() }} of {{ $devices->lastPage() }} | Showing {{ $devices->count() }} / {{ $devices->total() }}</span>
        </nav>

        <div class="mu-devices-wall" data-mu-devices-wall @if ($muPageN > 60) data-dense @endif>
            <span class="mu-devices-wall__bg" aria-hidden="true"><span class="mu-devices-wall__sweep"></span></span>
            @forelse ($muPage as $muDev)
                @php
                    $muSt = $muDev->presence();
                    $muOs = trim($muDev->os_name.' '.$muDev->os_version);
                @endphp
                <div class="mu-devices-tile" data-tone="{{ $muSt }}" style="--i: {{ $loop->index }}">
                    <a class="mu-devices-tile__link" href="{{ route('admin.devices.show', $muDev->id) }}">
                        <span class="mu-devices-tile__screen"><x-icon name="monitor" :size="22" /></span>
                        <span class="mu-devices-tile__stand" aria-hidden="true"></span>
                        <strong class="mu-devices-tile__name" translate="no">{{ $muDev->hostname }}</strong>
                        <span class="mu-devices-tip" role="tooltip">
                            <strong translate="no">{{ $muDev->hostname }}</strong>
                            <span class="mu-devices-tip__row"><span class="mu-devices-cap__dot" data-tone="{{ $muSt }}"></span> <span>{{ \App\Support\Admin\JobTypeLabel::statusLabel($muSt) }}</span></span>
                            @if ($muOs !== '')<span class="mu-devices-tip__row" translate="no">{{ $muOs }}</span>@endif
                            <span class="mu-devices-tip__row"><span>Last Check-in</span>: <span>{{ $muDev->last_seen_at ? $muDev->last_seen_at->diffForHumans() : 'never' }}</span></span>
                        </span>
                    </a>
                    {{-- Every action of the classic list and cards, posting to the same routes with the same confirmations. --}}
                    <details class="mu-devices-menu" data-device-menu>
                        <summary><x-icon name="ellipsis-vertical" :size="14" /><span class="sr-only">More actions</span></summary>
                        <div class="mu-devices-menu__list">
                            <a class="mu-devices-menu__item" href="{{ route('admin.devices.show', $muDev->id) }}"><x-icon name="arrow-right" :size="15" /><span>Details</span></a>
                            <form method="POST" action="{{ route('admin.devices.reenroll', $muDev->id) }}" onsubmit="return confirm('Re-enroll this device? Its identity is revoked and DMS stops managing this PC. It does not come back by itself: you must run the agent install command on the PC again, as administrator, before it reappears in DMS.');">
                                @csrf
                                <button type="submit" class="mu-devices-menu__item"><x-icon name="refresh-cw" :size="15" /><span>Re-enroll</span></button>
                            </form>
                            <form method="POST" action="{{ route('admin.devices.delete', $muDev->id) }}" class="device-delete-form" data-delete-mode="delete" onsubmit="return handleDeviceDeleteSubmit(event);">
                                @csrf
                                @method('DELETE')
                                <input type="hidden" name="admin_password" value="">
                                <button type="submit" class="mu-devices-menu__item is-danger"><x-icon name="trash-2" :size="15" /><span>Delete</span></button>
                            </form>
                            <form method="POST" action="{{ route('admin.devices.force-delete', $muDev->id) }}" class="device-delete-form" data-delete-mode="force" onsubmit="return handleDeviceDeleteSubmit(event);">
                                @csrf
                                <input type="hidden" name="admin_password" value="">
                                <button type="submit" class="mu-devices-menu__item is-danger"><x-icon name="shield-alert" :size="15" /><span>Force Delete</span></button>
                            </form>
                            <form method="POST" action="{{ route('admin.devices.update', $muDev->id) }}" class="mu-devices-menu__edit">
                                @csrf
                                @method('PATCH')
                                <span class="mu-devices-menu__label">Quick Edit</span>
                                <select name="status" aria-label="Status">
                                    @foreach (['pending', 'online', 'offline', 'quarantined'] as $muEditStatus)
                                        <option value="{{ $muEditStatus }}" @selected($muDev->status === $muEditStatus)>{{ \App\Support\Admin\JobTypeLabel::statusLabel($muEditStatus) }}</option>
                                    @endforeach
                                </select>
                                <button type="submit"><span>Save</span></button>
                            </form>
                        </div>
                    </details>
                </div>
            @empty
                <p class="mu-devices-wall__empty"><x-icon name="activity" :size="20" />
                    @if (($searchQuery ?? '') !== '' || ($statusFilter ?? '') !== '')
                        <span>No device matches your search</span> <span class="mu-devices-wall__hint">Change the search text or the status filter, or press Clear to see every device.</span>
                    @else
                        <span>No devices found</span> <span class="mu-devices-wall__hint">Use Enroll Devices to onboard your first endpoint.</span>
                    @endif
                </p>
            @endforelse
        </div>

        @if ($devices->hasPages())
            <div class="mu-devices-pages">{{ $devices->links() }}</div>
        @endif
    </div>
</section>

<script>
    (function () {
        // Tooltips that would run off the wall open towards the inside.
        document.querySelectorAll('[data-mu-devices-wall]').forEach(function (wall) {
            if (wall.dataset.muReady) return;
            wall.dataset.muReady = '1';
            var place = function (e) {
                var tile = e.target.closest ? e.target.closest('.mu-devices-tile') : null;
                if (!tile) return;
                var w = wall.getBoundingClientRect(), t = tile.getBoundingClientRect();
                tile.dataset.edge = t.left - w.left < 110 ? 'left' : (w.right - t.right < 110 ? 'right' : '');
                tile.dataset.vert = t.top - w.top < 120 ? 'down' : '';
            };
            wall.addEventListener('pointerover', place);
            wall.addEventListener('focusin', place);
        });
    })();
</script>

<style>
    {{-- The ring and the capsules show the number row of the classic page, so only that row is hidden. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="devices"] .ds-stats { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-devices {
        --mu-on: 52, 211, 153; --mu-off: 124, 141, 163; --mu-pen: 251, 191, 36; --mu-qua: 251, 113, 133;
        display: grid !important; gap: 14px 18px; margin-bottom: 20px; color: #f1f3f6; position: relative;
        grid-template-columns: 220px minmax(0, 1fr); grid-template-areas: "head head" "side main";
        padding: 18px; border-radius: 20px; border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(255, 255, 255, .38);
        background: var(--mu-panel-fill); -webkit-backdrop-filter: blur(22px) saturate(1.2); backdrop-filter: blur(22px) saturate(1.2);
        box-shadow: 0 24px 60px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .18);
        animation: mu-devices-boot .6s cubic-bezier(.2, .8, .2, 1) backwards;
    }
    @keyframes mu-devices-boot { from { opacity: 0; transform: translateY(16px) scale(.985); clip-path: inset(0 0 100% 0 round 20px); } to { opacity: 1; transform: none; clip-path: inset(-80px -80px -80px -80px round 20px); } }
    html[data-ui="modern"] .mu-desk-devices h1 { margin: 0; font-size: 1.45rem; font-weight: 650; color: #f8fafc; letter-spacing: -.01em; }
    {{-- The wall is the page title, so the classic header and the Device List card (same devices, same actions) are hidden. --}}
    html[data-ui="modern"] .mu-desk-devices ~ :is(.ds-page-header, .devices-classic-card) { display: none !important; }
    html[data-ui="modern"] .mu-only.mu-desk-devices { z-index: 6; }
    html[data-ui="modern"] .mu-desk-devices a:is(:link, :visited) { color: inherit !important; text-decoration: none; }

    {{-- Head --}}
    html[data-ui="modern"] .mu-devices-head { grid-area: head; display: flex; align-items: center; gap: 14px; flex-wrap: wrap; }
    html[data-ui="modern"] .mu-devices-head__icon { display: grid; place-items: center; width: 46px; height: 46px; border-radius: 13px; color: #fff; background: rgba(255, 255, 255, .12); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .4), inset 0 0 0 1px rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mu-devices-head__row { display: flex; align-items: center; gap: 6px; margin-top: 2px; min-width: 0; }
    html[data-ui="modern"] .mu-devices-head__text > .mu-devices-head__row > p { margin: 0; font-size: 13.5px; color: rgba(255, 255, 255, .68); }
    html[data-ui="modern"] .mu-devices-head .ds-help__btn { color: rgba(255, 255, 255, .8); }
    html[data-ui="modern"] .mu-devices-head .ds-help__btn:hover, html[data-ui="modern"] .mu-devices-head .ds-help[open] .ds-help__btn { color: #fff; background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mu-devices-head .ds-help__panel { color: #e9eef4; }
    html[data-ui="modern"] .mu-devices-live { margin-left: auto; display: inline-flex; align-items: center; gap: 8px; padding: 5px 13px; border-radius: 99px; font-size: 13px; color: rgba(255, 255, 255, .88); border: 1px solid rgba(255, 255, 255, .18); background: rgba(255, 255, 255, .07); }
    html[data-ui="modern"] .mu-devices-live__dot { width: 8px; height: 8px; border-radius: 50%; background: rgb(var(--mu-on)); animation: mu-devices-blink 1.4s ease-in-out infinite; }
    @keyframes mu-devices-blink { 50% { opacity: .3; transform: scale(.7); } }
    html[data-ui="modern"] .mu-devices-enroll { display: inline-flex; align-items: center; gap: 7px; padding: 7px 14px; border-radius: 99px; font-size: 13px; font-weight: 600; color: #fff !important; background: rgba(255, 255, 255, .16); border: 1px solid rgba(255, 255, 255, .34); border-top-color: rgba(255, 255, 255, .6); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .3); transition: transform .18s, background .18s; }
    html[data-ui="modern"] .mu-devices-enroll:hover { transform: translateY(-2px); background: rgba(255, 255, 255, .26); }

    {{-- Ring --}}
    html[data-ui="modern"] .mu-devices-side { grid-area: side; display: grid; gap: 16px; align-content: start; justify-items: center; padding: 16px 12px; border-radius: 16px; background: rgba(255, 255, 255, .05); border: 1px solid rgba(255, 255, 255, .12); border-top-color: rgba(255, 255, 255, .24); }
    html[data-ui="modern"] .mu-devices-ring { position: relative; display: grid; place-items: center; width: 170px; height: 170px; }
    html[data-ui="modern"] .mu-devices-ring svg { position: absolute; inset: 0; width: 100%; height: 100%; transform: rotate(-90deg); }
    html[data-ui="modern"] .mu-devices-ring circle { fill: none; stroke-width: 9; stroke-linecap: butt; }
    html[data-ui="modern"] .mu-devices-ring__track { stroke: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .mu-devices-ring__seg { animation: mu-devices-ring-in 1.1s cubic-bezier(.2, .8, .2, 1) both; animation-delay: calc(.2s + var(--mu-d, 0) * .18s); }
    html[data-ui="modern"] .mu-devices-ring__seg[data-tone="online"] { stroke: rgba(255, 255, 255, .95); }
    html[data-ui="modern"] .mu-devices-ring__seg[data-tone="offline"] { stroke: rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .mu-devices-ring__seg[data-tone="pending"] { stroke: rgba(255, 255, 255, .62); }
    html[data-ui="modern"] .mu-devices-ring__seg[data-tone="quarantined"] { stroke: rgba(255, 255, 255, .42); }
    @keyframes mu-devices-ring-in { from { stroke-dasharray: 0 100; } }
    html[data-ui="modern"] .mu-devices-ring__mid { position: relative; display: grid; justify-items: center; }
    html[data-ui="modern"] .mu-devices-ring__mid strong { font-size: 2.1rem; line-height: 1.1; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-devices-ring__mid span { font-size: 13px; color: rgba(255, 255, 255, .68); }
    html[data-ui="modern"] .mu-devices-total { list-style: none; margin: 0; padding: 0; width: 100%; display: grid; gap: 8px; }
    html[data-ui="modern"] .mu-devices-total li { display: flex; justify-content: space-between; font-size: 13.5px; color: rgba(255, 255, 255, .8); padding: 7px 10px; border-radius: 10px; background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mu-devices-total strong { color: #fff; font-variant-numeric: tabular-nums; }

    {{-- Capsules --}}
    html[data-ui="modern"] .mu-devices-main { grid-area: main; display: grid; gap: 12px; min-width: 0; align-content: start; }
    html[data-ui="modern"] .mu-devices-caps { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-devices-cap { display: inline-flex; align-items: center; gap: 8px; padding: 6px 14px; border-radius: 99px; font-size: 13.5px; color: rgba(255, 255, 255, .88); border: 1px solid rgba(255, 255, 255, .16); background: rgba(255, 255, 255, .04); transition: transform .18s, border-color .18s, background .18s, box-shadow .18s; }
    html[data-ui="modern"] .mu-devices-cap strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-devices-cap:hover { transform: translateY(-2px); background: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .mu-devices-cap[aria-current="true"] { color: #fff; border-color: rgba(255, 255, 255, .4); border-top-color: rgba(255, 255, 255, .7); background: rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mu-devices-cap__dot { display: inline-block; flex: none; width: 9px; height: 9px; border-radius: 50%; background: rgba(255, 255, 255, .85); }
    html[data-ui="modern"] .mu-desk-devices [data-tone="online"].mu-devices-cap__dot, html[data-ui="modern"] .mu-devices-cap[data-tone="online"] .mu-devices-cap__dot { background: rgb(var(--mu-on)); }
    html[data-ui="modern"] .mu-desk-devices [data-tone="offline"].mu-devices-cap__dot, html[data-ui="modern"] .mu-devices-cap[data-tone="offline"] .mu-devices-cap__dot { background: rgb(var(--mu-off)); box-shadow: none; }
    html[data-ui="modern"] .mu-desk-devices [data-tone="pending"].mu-devices-cap__dot, html[data-ui="modern"] .mu-devices-cap[data-tone="pending"] .mu-devices-cap__dot { background: rgb(var(--mu-pen)); }
    html[data-ui="modern"] .mu-desk-devices [data-tone="quarantined"].mu-devices-cap__dot, html[data-ui="modern"] .mu-devices-cap[data-tone="quarantined"] .mu-devices-cap__dot { background: rgb(var(--mu-qua)); }

    {{-- Filters --}}
    html[data-ui="modern"] .mu-devices-filter { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; min-width: 0; }
    html[data-ui="modern"] .mu-devices-filter :is(input, select, button, a) { min-height: 36px; border-radius: 99px; font-size: 13.5px; color: #fff; border: 1px solid rgba(255, 255, 255, .18); background: rgba(255, 255, 255, .08); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .12); }
    html[data-ui="modern"] .mu-devices-filter input[type="text"] { flex: 1 1 15rem; min-width: 0; padding: 0 14px; outline: none; }
    html[data-ui="modern"] .mu-devices-filter input::placeholder { color: rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .mu-devices-filter select { flex: 0 1 auto; max-width: 100%; padding: 0 12px; color-scheme: dark; }
    html[data-ui="modern"] .mu-devices-filter select option { background: #1f2430; color: #fff; }
    html[data-ui="modern"] .mu-devices-filter :is(button, a) { display: inline-flex; align-items: center; gap: 7px; padding: 0 16px; font-weight: 600; cursor: pointer; transition: transform .18s, background .18s; }
    html[data-ui="modern"] .mu-devices-filter :is(button, a):hover { transform: translateY(-2px); background: rgba(255, 255, 255, .18); }
    html[data-ui="modern"] .mu-devices-filter__go { background: rgba(255, 255, 255, .16) !important; border-color: rgba(255, 255, 255, .34) !important; }
    html[data-ui="modern"] .mu-devices-filter :is(input, select, button, a):focus-visible { outline: 2px solid rgba(255, 255, 255, .7); outline-offset: 2px; }
    html[data-ui="modern"] .mu-devices-sum { margin-left: auto; align-self: center; font-size: 13px; color: rgba(255, 255, 255, .7); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-devices-error { padding: 9px 14px; border-radius: 12px; font-size: 13.5px; color: #fff; background: rgba(255, 255, 255, .1); border: 1px solid rgba(var(--mu-qua), .6); }

    {{-- Pagination, inside the wall --}}
    html[data-ui="modern"] .mu-devices-pages { display: flex; justify-content: center; color: rgba(255, 255, 255, .85); }
    html[data-ui="modern"] .mu-devices-pages nav { width: 100%; }
    html[data-ui="modern"] .mu-devices-pages nav > div:first-child { display: none; }
    html[data-ui="modern"] .mu-devices-pages nav > div:last-child { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 10px; }
    html[data-ui="modern"] .mu-devices-pages p { color: rgba(255, 255, 255, .7) !important; font-size: 13px; margin: 0; }
    html[data-ui="modern"] .mu-devices-pages span.relative, html[data-ui="modern"] .mu-devices-pages .inline-flex { display: inline-flex; flex-wrap: wrap; gap: 4px; box-shadow: none !important; }
    html[data-ui="modern"] .mu-devices-pages :is(a, span[aria-current] > span, span[aria-disabled] > span, span.cursor-default) { min-width: 34px; min-height: 34px; display: inline-flex; align-items: center; justify-content: center; padding: 0 10px; margin: 0 !important; border-radius: 99px !important; font-size: 13px; color: #fff !important; background: rgba(255, 255, 255, .07) !important; border: 1px solid rgba(255, 255, 255, .16) !important; }
    html[data-ui="modern"] .mu-devices-pages a:hover { background: rgba(255, 255, 255, .18) !important; }
    html[data-ui="modern"] .mu-devices-pages span[aria-current] > span { background: rgba(255, 255, 255, .22) !important; border-color: rgba(255, 255, 255, .5) !important; font-weight: 700; }
    html[data-ui="modern"] .mu-devices-pages span[aria-disabled] > span { opacity: .45; }
    html[data-ui="modern"] .mu-devices-pages svg { width: 16px; height: 16px; }

    {{-- The wall --}}
    html[data-ui="modern"] .mu-devices-wall {
        position: relative; display: grid; grid-template-columns: repeat(auto-fill, minmax(104px, 1fr)); gap: 14px 10px; padding: 18px 14px 20px;
        border-radius: 16px; border: 1px solid rgba(255, 255, 255, .14); border-top-color: rgba(255, 255, 255, .28); background: rgba(255, 255, 255, .05); min-height: 150px;
        animation: mu-devices-wall-in .9s ease backwards .15s;
    }
    @keyframes mu-devices-wall-in { from { clip-path: inset(0 100% 0 0); } to { clip-path: inset(-60px -60px -60px -60px); } }
    html[data-ui="modern"] .mu-devices-wall__bg { position: absolute; inset: 0; border-radius: inherit; overflow: hidden; pointer-events: none;
        background: repeating-linear-gradient(0deg, rgba(255, 255, 255, .05) 0 1px, transparent 1px 34px), repeating-linear-gradient(90deg, rgba(255, 255, 255, .05) 0 1px, transparent 1px 34px); }
    html[data-ui="modern"] .mu-devices-wall__sweep { position: absolute; left: 50%; top: 50%; width: 220%; aspect-ratio: 1; margin: -110% 0 0 -110%; border-radius: 50%;
        background: conic-gradient(from 0deg, rgba(255, 255, 255, 0) 0deg, rgba(255, 255, 255, 0) 300deg, rgba(255, 255, 255, .06) 350deg, rgba(255, 255, 255, .14) 360deg); animation: mu-devices-spin 9s linear infinite; }
    @keyframes mu-devices-spin { to { transform: rotate(360deg); } }
    html[data-ui="modern"] .mu-devices-wall__empty { grid-column: 1 / -1; align-self: center; justify-self: center; display: flex; align-items: center; gap: 10px; margin: 0; color: rgba(255, 255, 255, .68); font-size: 14px; position: relative; }

    html[data-ui="modern"] .mu-devices-wall__empty { flex-wrap: wrap; justify-content: center; text-align: center; max-width: 34rem; }
    html[data-ui="modern"] .mu-devices-wall__hint { flex-basis: 100%; font-size: 13px; color: rgba(255, 255, 255, .55); }

    {{-- A tile is a small screen on a stand --}}
    html[data-ui="modern"] .mu-devices-tile { position: relative; display: grid; justify-items: center; gap: 0; padding: 0; border-radius: 12px; --t: var(--mu-off);
        animation: mu-devices-pop .5s cubic-bezier(.2, 1.3, .3, 1) both; animation-delay: calc(.35s + min(var(--i, 0) * 28ms, 1.2s)); transition: transform .2s; }
    html[data-ui="modern"] .mu-devices-tile__link { display: grid; justify-items: center; gap: 0; width: 100%; padding: 4px 2px; border-radius: 12px; outline: none; }
    html[data-ui="modern"] .mu-devices-tile[data-tone="online"] { --t: var(--mu-on); }
    html[data-ui="modern"] .mu-devices-tile[data-tone="pending"] { --t: var(--mu-pen); }
    html[data-ui="modern"] .mu-devices-tile[data-tone="quarantined"] { --t: var(--mu-qua); }
    @keyframes mu-devices-pop { from { opacity: 0; transform: scale(.4) translateY(8px); filter: brightness(2.2); } 60% { filter: brightness(1.6); } to { opacity: 1; transform: none; filter: none; } }
    html[data-ui="modern"] .mu-devices-tile__screen { display: grid; place-items: center; width: 74px; height: 50px; border-radius: 8px; color: rgba(255, 255, 255, .92); position: relative; overflow: hidden;
        border: 1.5px solid rgba(var(--t), .75); background: rgba(255, 255, 255, .09);
        box-shadow: 0 4px 12px rgba(0, 0, 0, .22), inset 0 1px 0 rgba(255, 255, 255, .25); transition: box-shadow .2s, border-color .2s; }
    html[data-ui="modern"] .mu-devices-tile__screen::after { content: ""; position: absolute; inset: 0; background: repeating-linear-gradient(0deg, rgba(0, 0, 0, .1) 0 1px, transparent 1px 3px); pointer-events: none; }
    html[data-ui="modern"] .mu-devices-tile[data-tone="online"] .mu-devices-tile__screen { animation: mu-devices-breathe 3.4s ease-in-out infinite; animation-delay: calc(var(--i, 0) * -230ms); }
    @keyframes mu-devices-breathe { 50% { box-shadow: 0 4px 12px rgba(0, 0, 0, .22), 0 0 14px rgba(255, 255, 255, .22), inset 0 1px 0 rgba(255, 255, 255, .25); } }
    html[data-ui="modern"] .mu-devices-tile[data-tone="offline"] .mu-devices-tile__screen { opacity: .55; box-shadow: none; }
    html[data-ui="modern"] .mu-devices-tile[data-tone="quarantined"] .mu-devices-tile__screen { animation: mu-devices-alarm 1.2s ease-in-out infinite; }
    html[data-ui="modern"] .mu-devices-tile[data-tone="pending"] .mu-devices-tile__screen { animation: mu-devices-breathe 1.8s ease-in-out infinite; }
    @keyframes mu-devices-alarm { 50% { box-shadow: 0 4px 12px rgba(0, 0, 0, .22), 0 0 12px rgba(255, 255, 255, .25); border-color: rgb(var(--t)); } }
    html[data-ui="modern"] .mu-devices-tile__stand { width: 18px; height: 6px; background: rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .mu-devices-tile__stand::after { content: ""; display: block; width: 34px; height: 3px; margin: 6px 0 0 -8px; border-radius: 3px; background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .mu-devices-tile__name { margin-top: 9px; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 12px; font-weight: 600; color: rgba(255, 255, 255, .88); }
    html[data-ui="modern"] .mu-devices-tile:is(:hover, :focus-within) { transform: translateY(-4px) scale(1.06); z-index: 5; }
    html[data-ui="modern"] .mu-devices-tile:has(.mu-devices-menu[open]) { z-index: 40; }
    html[data-ui="modern"] .mu-devices-tile:is(:hover, :focus-within) .mu-devices-tile__screen { border-color: rgb(var(--t)); box-shadow: 0 8px 20px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .4); background: rgba(255, 255, 255, .16); opacity: 1; }
    html[data-ui="modern"] .mu-devices-tile__link:focus-visible { outline: 2px solid rgb(var(--acc)); outline-offset: 2px; }

    {{-- Action menu of a tile: shown on hover or focus, always on touch screens --}}
    html[data-ui="modern"] .mu-devices-menu { position: static; }
    html[data-ui="modern"] .mu-devices-menu > summary { list-style: none; position: absolute; top: 0; left: calc(50% + 22px); z-index: 6; display: grid; place-items: center; width: 24px; height: 24px; border-radius: 50%; cursor: pointer; color: #fff;
        background: rgba(40, 44, 54, .78); border: 1px solid rgba(255, 255, 255, .3); -webkit-backdrop-filter: blur(8px); backdrop-filter: blur(8px); opacity: 0; transition: opacity .16s, background .16s; }
    html[data-ui="modern"] .mu-devices-menu > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] .mu-devices-tile:is(:hover, :focus-within) .mu-devices-menu > summary, html[data-ui="modern"] .mu-devices-menu[open] > summary { opacity: 1; }
    html[data-ui="modern"] .mu-devices-menu > summary:hover { background: rgba(255, 255, 255, .28); }
    html[data-ui="modern"] .mu-devices-menu > summary:focus-visible { outline: 2px solid rgba(255, 255, 255, .8); outline-offset: 2px; }
    @media (hover: none) { html[data-ui="modern"] .mu-devices-menu > summary { opacity: 1; } }
    html[data-ui="modern"] .mu-devices-menu__list { position: absolute; top: 30px; left: 50%; z-index: 30; display: grid; gap: 2px; width: 190px; padding: 6px; border-radius: 14px; transform: translateX(-50%); text-align: left;
        background: rgba(40, 44, 54, .96); -webkit-backdrop-filter: blur(20px); backdrop-filter: blur(20px); border: 1px solid rgba(255, 255, 255, .2); border-top-color: rgba(255, 255, 255, .4); box-shadow: 0 14px 34px rgba(0, 0, 0, .45); }
    html[data-ui="modern"] .mu-devices-tile[data-edge="left"] .mu-devices-menu__list { left: 0; transform: none; }
    html[data-ui="modern"] .mu-devices-tile[data-edge="right"] .mu-devices-menu__list { left: auto; right: 0; transform: none; }
    html[data-ui="modern"] .mu-devices-menu__item { display: flex; align-items: center; gap: 9px; width: 100%; padding: 7px 10px; border: 0; border-radius: 9px; font-size: 13px; font-weight: 500; text-align: left; cursor: pointer; color: #fff !important; background: transparent; }
    html[data-ui="modern"] .mu-devices-menu__item:is(:hover, :focus-visible) { background: rgba(255, 255, 255, .16); outline: none; }
    html[data-ui="modern"] .mu-devices-menu__item.is-danger svg { color: rgb(var(--mu-qua)); }
    html[data-ui="modern"] .mu-devices-menu form { margin: 0; }
    html[data-ui="modern"] .mu-devices-menu__edit { display: grid; grid-template-columns: 1fr auto; gap: 6px; margin-top: 4px !important; padding: 8px 4px 2px; border-top: 1px solid rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mu-devices-menu__label { grid-column: 1 / -1; font-size: 12px; color: rgba(255, 255, 255, .68); padding-left: 6px; }
    html[data-ui="modern"] .mu-devices-menu__edit :is(select, button) { min-height: 30px; border-radius: 99px; font-size: 12.5px; color: #fff; border: 1px solid rgba(255, 255, 255, .22); background: rgba(255, 255, 255, .1); padding: 0 10px; color-scheme: dark; }
    html[data-ui="modern"] .mu-devices-menu__edit select option { background: #1f2430; color: #fff; }
    html[data-ui="modern"] .mu-devices-menu__edit button { cursor: pointer; font-weight: 600; }
    html[data-ui="modern"] .mu-devices-menu__edit button:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .mu-devices-tile:has(.mu-devices-menu[open]) .mu-devices-tip { opacity: 0 !important; }

    {{-- A large fleet: no per-tile glow animation (hundreds of animated shadows are costly) --}}
    html[data-ui="modern"] .mu-devices-wall[data-dense] .mu-devices-tile .mu-devices-tile__screen { animation: none; }
    html[data-ui="modern"] .mu-devices-wall[data-dense] .mu-devices-wall__sweep { animation: none; }

    {{-- Hover card --}}
    html[data-ui="modern"] .mu-devices-tip { position: absolute; bottom: calc(100% + 6px); left: 50%; z-index: 20; display: grid; gap: 3px; width: 210px; padding: 10px 12px; border-radius: 12px; text-align: left; pointer-events: none;
        background: rgba(40, 44, 54, .72); -webkit-backdrop-filter: blur(20px); backdrop-filter: blur(20px); border: 1px solid rgba(255, 255, 255, .2); border-top-color: rgba(255, 255, 255, .4); box-shadow: 0 14px 34px rgba(0, 0, 0, .4);
        opacity: 0; transform: translate(-50%, 6px) scale(.96); transition: opacity .16s, transform .16s; }
    html[data-ui="modern"] .mu-devices-tip > strong { font-size: 13.5px; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-devices-tip__row { display: flex; align-items: center; gap: 6px; font-size: 12px; color: rgba(255, 255, 255, .72); }
    html[data-ui="modern"] .mu-devices-tile:is(:hover, :focus-within) .mu-devices-tip { opacity: 1; transform: translate(-50%, 0) scale(1); }
    html[data-ui="modern"] .mu-devices-tile[data-edge="left"] .mu-devices-tip { left: 0; transform: translate(0, 6px) scale(.96); }
    html[data-ui="modern"] .mu-devices-tile[data-edge="left"]:is(:hover, :focus-within) .mu-devices-tip { transform: none; }
    html[data-ui="modern"] .mu-devices-tile[data-edge="right"] .mu-devices-tip { left: auto; right: 0; transform: translate(0, 6px) scale(.96); }
    html[data-ui="modern"] .mu-devices-tile[data-edge="right"]:is(:hover, :focus-within) .mu-devices-tip { transform: none; }
    html[data-ui="modern"] .mu-devices-tile[data-vert="down"] .mu-devices-tip { bottom: auto; top: calc(100% + 6px); }

    @media (max-width: 1000px) {
        html[data-ui="modern"] .mu-only.mu-desk-devices { grid-template-columns: minmax(0, 1fr); grid-template-areas: "head" "side" "main"; }
        html[data-ui="modern"] .mu-devices-side { grid-template-columns: auto 1fr; align-items: center; justify-items: stretch; }
        html[data-ui="modern"] .mu-devices-ring { width: 130px; height: 130px; justify-self: center; }
    }
    @media (max-width: 560px) {
        html[data-ui="modern"] .mu-only.mu-desk-devices { padding: 12px; }
        html[data-ui="modern"] .mu-devices-live { margin-left: 0; }
        html[data-ui="modern"] .mu-devices-wall { grid-template-columns: repeat(auto-fill, minmax(86px, 1fr)); padding: 14px 8px; }
        html[data-ui="modern"] .mu-devices-tile__screen { width: 62px; height: 42px; }
        html[data-ui="modern"] .mu-devices-menu > summary { left: calc(50% + 15px); }
        html[data-ui="modern"] .mu-devices-sum { margin-left: 0; }
        html[data-ui="modern"] .mu-devices-tip { width: 180px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-devices, html[data-ui="modern"] .mu-desk-devices * { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .mu-devices-wall { clip-path: none; }
    }
</style>
