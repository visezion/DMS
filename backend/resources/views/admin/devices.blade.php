<x-admin-layout title="Devices" heading="Device Fleet">
    @php
        $pageDevices = $devices->getCollection();
        $effectiveStatus = fn ($device) => $device->presence();
        $onlineCount = $pageDevices->filter(fn ($d) => $effectiveStatus($d) === 'online')->count();
        $offlineCount = $pageDevices->filter(fn ($d) => $effectiveStatus($d) === 'offline')->count();
        $quarantinedCount = $pageDevices->where('status', 'quarantined')->count();
        $pendingCount = $pageDevices->where('status', 'pending')->count();
    @endphp

    {{-- Modern view only: the device roster is the page title, the filters, the device tiles (each with its action menu) and the pagination. The header and the Device List below stay for the classic view and are hidden in the modern one. --}}
    @include('partials.modern-desk.devices')

    <x-ui.page-header title="Devices" description="Every enrolled device" help="See every enrolled device, check its status and open it to manage it." icon="monitor">
        <x-ui.button variant="primary" icon="plus" :href="route('admin.enroll-devices')">Enroll New Device</x-ui.button>
    </x-ui.page-header>

    <section class="ds-stats" aria-label="Fleet summary">
        <x-ui.stat label="Total Fleet" :value="$fleetTotal ?? $devices->total()" icon="monitor" />
        <x-ui.stat label="Online on this page" :value="$onlineCount" icon="circle-check" />
        <x-ui.stat label="Offline on this page" :value="$offlineCount" icon="circle-dashed" />
        <x-ui.stat label="Pending on this page" :value="$pendingCount" icon="clock" :tone="$pendingCount > 0 ? 'warning' : null" />
        <x-ui.stat label="Quarantined on this page" :value="$quarantinedCount" icon="triangle-alert" :tone="$quarantinedCount > 0 ? 'danger' : null" />
    </section>

    <section class="ds-card mt-5 devices-classic-card" style="padding:1rem">
        @error('device_delete')
            <div class="mb-3 rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-xs text-red-700">{{ $message }}</div>
        @enderror
        @error('device_force_delete')
            <div class="mb-3 rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-xs text-red-700">{{ $message }}</div>
        @enderror
        <style>
            /* The search form wraps on a narrow screen instead of pushing the page sideways. */
            .device-toolbar-form { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; width: 100%; min-width: 0; }
            .device-toolbar-form > input[type="text"] { flex: 1 1 14rem; min-width: 0; width: auto; }
            .device-toolbar-form > select { flex: 0 1 auto; max-width: 100%; }
            .device-toolbar-wrap { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; min-width: 0; }
            .device-toolbar-wrap > form { flex: 1 1 18rem; }
            /* Cards or list: the choice is kept in this browser. */
            .dv-view { display: inline-flex; gap: .35rem; }
            .dv-view button { display: flex; align-items: center; justify-content: center; width: 2.5rem; height: 2.5rem; border-radius: .6rem; border: 1px solid var(--ds-border); background: var(--ds-surface); color: var(--ds-text-2); }
            .dv-view button[aria-pressed="true"] { border-color: var(--ds-accent); background: var(--ds-accent-soft); color: var(--ds-accent-text); }
            .dv-table td { vertical-align: middle; }
            .dv-table .dv-host { font-weight: 600; color: var(--ds-text); }
            .dv-actions { display: flex; align-items: center; justify-content: flex-end; gap: .4rem; }
            .dv-menu { position: relative; }
            .dv-menu > summary { list-style: none; display: flex; align-items: center; justify-content: center; width: 2.2rem; height: 2.2rem; border: 1px solid var(--ds-border); border-radius: .6rem; cursor: pointer; color: var(--ds-text-2); background: var(--ds-surface); }
            .dv-menu > summary::-webkit-details-marker { display: none; }
            .dv-menu > summary:hover, .dv-menu[open] > summary { background: var(--ds-hover); color: var(--ds-text); }
            .dv-menu__list { position: absolute; right: 0; top: calc(100% + .25rem); z-index: 30; min-width: 11rem; padding: .3rem; border: 1px solid var(--ds-border); border-radius: var(--ds-radius); background: var(--ds-surface); box-shadow: var(--ds-shadow-hover); }
            .dv-menu__list button { display: flex; width: 100%; align-items: center; gap: .5rem; padding: .45rem .6rem; border-radius: .4rem; font-size: .875rem; color: var(--ds-text); text-align: left; }
            .dv-menu__list button:hover { background: var(--ds-hover); }
            .dv-menu__list .is-danger { color: var(--ds-danger-fg); }
            /* Device cards. */
            .dc-card { display: grid; gap: .75rem; align-content: start; min-width: 0; padding: 1rem; border: 1px solid var(--ds-border); border-radius: 1rem; background: var(--ds-surface); }
            .dc-head { display: flex; align-items: center; justify-content: space-between; gap: .5rem; min-width: 0; }
            .dc-title { display: flex; align-items: center; gap: .5rem; min-width: 0; }
            .dc-os { width: 1rem; height: 1rem; flex: none; fill: #9f1239; }
            .dc-dot { width: .6rem; height: .6rem; flex: none; border-radius: 999px; background: #cbd5e1; }
            .dc-dot[data-tone="success"] { background: #16a34a; }
            .dc-dot[data-tone="danger"] { background: #dc2626; }
            .dc-dot[data-tone="info"] { background: #2563eb; }
            .dc-host { min-width: 0; margin: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 1rem; font-weight: 700; color: var(--ds-text); }
            .dc-host a { color: inherit; }
            .dc-pill { flex: none; padding: .2rem .6rem; border-radius: .5rem; font-size: .75rem; font-weight: 600; background: var(--ds-surface-2); color: var(--ds-text-2); }
            .dc-pill[data-tone="success"] { background: var(--ds-success-bg); color: var(--ds-success-fg); }
            .dc-pill[data-tone="danger"] { background: var(--ds-danger-bg); color: var(--ds-danger-fg); }
            .dc-pill[data-tone="info"] { background: var(--ds-accent-soft); color: var(--ds-accent-text); }
            .dc-os-line { margin: -.4rem 0 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: .8rem; color: var(--ds-text-2); }
            .dc-seen { display: grid; gap: .15rem; padding: .55rem .7rem; border: 1px solid var(--ds-border); border-radius: .6rem; }
            .dc-seen__label { font-size: .75rem; color: var(--ds-text-2); }
            .dc-seen__value { font-size: .875rem; font-weight: 500; color: var(--ds-text); }
            .dc-actions { display: flex; flex-wrap: wrap; gap: .3rem; }
            .dc-btn { display: inline-flex; align-items: center; min-height: 2rem; padding: .3rem .55rem; border-radius: .55rem; font-size: .78rem; font-weight: 600; white-space: nowrap; color: #fff; text-decoration: none; }
            .dc-btn:hover { filter: brightness(1.12); }
            .dc-btn:focus-visible { outline: 2px solid var(--ds-accent); outline-offset: 2px; }
            .dc-btn--details { background: #1e293b; }
            html[data-theme="dark"] .dc-btn--details { background: #475569; }
            .dc-btn--reenroll { background: #b45309; }
            .dc-btn--delete { background: #e11d48; }
            .dc-btn--force { background: #991b1b; }
            .dc-edit { border: 1px solid var(--ds-border); border-radius: .6rem; }
            .dc-edit > summary { cursor: pointer; padding: .5rem .7rem; font-size: .8rem; font-weight: 500; color: var(--ds-text); }
            .dc-edit__form { display: grid; gap: .4rem; padding: .6rem .7rem; border-top: 1px solid var(--ds-border); }
            [data-devices-cards][hidden], [data-devices-list][hidden] { display: none !important; }
            /* The list does not scroll sideways, so the actions menu is never cut off; on a phone the cards are used. */
            .dv-list { overflow: visible; }
            @media (max-width: 767px) { .dv-view, .dv-list { display: none !important; } [data-devices-cards][hidden] { display: grid !important; } }
        </style>
        <div class="mb-3 grid gap-2 lg:grid-cols-[auto,1fr,auto] lg:items-center" style="min-width:0">
            <h2 class="ds-card__title"><x-icon name="list-checks" :size="16" /><span>Device List</span></h2>
            <div class="device-toolbar-wrap">
                <form method="GET" action="{{ route('admin.devices') }}" class="device-toolbar-form">
                    <input
                        type="text"
                        name="q"
                        value="{{ $searchQuery ?? '' }}"
                        placeholder="Search hostname, mesh ID, OS, device ID..."
                        class="ds-input w-full"
                    />
                    <select name="status" aria-label="Status" class="ds-select">
                        <option value="">All statuses</option>
                        @foreach(['online' => 'Online', 'offline' => 'Offline', 'pending' => 'Pending', 'quarantined' => 'Quarantined'] as $statusValue => $statusLabel)
                            <option value="{{ $statusValue }}" @selected(($statusFilter ?? '') === $statusValue)>{{ $statusLabel }}</option>
                        @endforeach
                    </select>
                    <select name="sort" aria-label="Sort by" class="ds-select">
                        <option value="">Recently updated</option>
                        <option value="hostname" @selected(($sortKey ?? '') === 'hostname')>Hostname</option>
                        <option value="last_seen" @selected(($sortKey ?? '') === 'last_seen')>Last Check-in</option>
                    </select>
                    <select name="dir" aria-label="Order" class="ds-select">
                        <option value="" @selected(! in_array(request()->query('dir'), ['asc', 'desc'], true))>Automatic order</option>
                        <option value="asc" @selected(request()->query('dir') === 'asc')>Ascending</option>
                        <option value="desc" @selected(request()->query('dir') === 'desc')>Descending</option>
                    </select>
                    <x-ui.button type="submit" variant="primary" icon="search">Search</x-ui.button>
                </form>
                @if(!empty($searchQuery))
                    <x-ui.button variant="secondary" icon="x" :href="route('admin.devices')">Clear</x-ui.button>
                @endif
                <div class="dv-view" role="group" aria-label="{{ \App\Support\Admin\UiText::t('View') }}">
                    <button type="button" aria-pressed="true" data-devices-view="cards"><x-icon name="layout-grid" :size="18" /><span class="sr-only">Cards</span></button>
                    <button type="button" aria-pressed="false" data-devices-view="list"><x-icon name="menu" :size="18" /><span class="sr-only">List</span></button>
                </div>
            </div>
            <p class="ds-help lg:text-right">Page {{ $devices->currentPage() }} of {{ $devices->lastPage() }} | Showing {{ $devices->count() }} / {{ $devices->total() }}</p>
        </div>

        @if($devices->count() > 0)
            <div class="dv-list" data-devices-list hidden>
                <table class="ds-table dv-table">
                    <thead>
                        <tr>
                            <th scope="col">Device</th>
                            <th scope="col">Status</th>
                            <th scope="col">Agent</th>
                            <th scope="col">Last Check-in</th>
                            <th scope="col"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($devices as $device)
                            @php
                                $currentStatus = $effectiveStatus($device);
                                $badgeTone = ['online' => 'success', 'quarantined' => 'danger', 'pending' => 'info'][$currentStatus] ?? 'neutral';
                                $badgeIcon = ['online' => 'circle-check', 'quarantined' => 'triangle-alert', 'pending' => 'clock'][$currentStatus] ?? 'circle-dashed';
                            @endphp
                            <tr data-device-row>
                                <td>
                                    <a class="dv-host" href="{{ route('admin.devices.show', $device->id) }}" translate="no">{{ $device->hostname }}</a>
                                    <div class="ds-help" translate="no">{{ trim($device->os_name.' '.$device->os_version) }}</div>
                                </td>
                                <td><x-ui.badge :tone="$badgeTone" :icon="$badgeIcon" :label="\App\Support\Admin\JobTypeLabel::statusLabel($currentStatus)" /></td>
                                <td><span translate="no">{{ $device->agent_version ?: '-' }}</span></td>
                                <td>{{ $device->last_seen_at ? $device->last_seen_at->diffForHumans() : 'never' }}</td>
                                <td>
                                    <div class="dv-actions">
                                        <x-ui.button variant="secondary" size="sm" icon="arrow-right" :href="route('admin.devices.show', $device->id)">Details</x-ui.button>
                                        <details class="dv-menu" data-device-menu>
                                            <summary><x-icon name="ellipsis-vertical" :size="16" /><span class="sr-only">More actions</span></summary>
                                            <div class="dv-menu__list">
                                                <form method="POST" action="{{ route('admin.devices.reenroll', $device->id) }}" onsubmit="return confirm('Re-enroll this device? Its identity is revoked and DMS stops managing this PC. It does not come back by itself: you must run the agent install command on the PC again, as administrator, before it reappears in DMS.');">
                                                    @csrf
                                                    <button type="submit"><x-icon name="refresh-cw" :size="16" /><span>Re-enroll</span></button>
                                                </form>
                                                <form method="POST" action="{{ route('admin.devices.delete', $device->id) }}" class="device-delete-form" data-delete-mode="delete" onsubmit="return handleDeviceDeleteSubmit(event);">
                                                    @csrf
                                                    @method('DELETE')
                                                    <input type="hidden" name="admin_password" value="">
                                                    <button type="submit" class="is-danger"><x-icon name="trash-2" :size="16" /><span>Delete</span></button>
                                                </form>
                                                <form method="POST" action="{{ route('admin.devices.force-delete', $device->id) }}" class="device-delete-form" data-delete-mode="force" onsubmit="return handleDeviceDeleteSubmit(event);">
                                                    @csrf
                                                    <input type="hidden" name="admin_password" value="">
                                                    <button type="submit" class="is-danger"><x-icon name="shield-alert" :size="16" /><span>Force Delete</span></button>
                                                </form>
                                            </div>
                                        </details>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4" data-devices-cards>
            @forelse($devices as $device)
                @php
                    $currentStatus = $effectiveStatus($device);
                    $badgeTone = ['online' => 'success', 'quarantined' => 'danger', 'pending' => 'info'][$currentStatus] ?? 'neutral';
                    $badgeIcon = ['online' => 'circle-check', 'quarantined' => 'triangle-alert', 'pending' => 'clock'][$currentStatus] ?? 'circle-dashed';
                @endphp
                <article class="dc-card" data-device-card>
                    <div class="dc-head">
                        <div class="dc-title">
                            @if(stripos((string) $device->os_name, 'windows') !== false)
                                <svg class="dc-os" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><rect x="1" y="1" width="6.5" height="6.5" rx="0.6"/><rect x="8.5" y="1" width="6.5" height="6.5" rx="0.6"/><rect x="1" y="8.5" width="6.5" height="6.5" rx="0.6"/><rect x="8.5" y="8.5" width="6.5" height="6.5" rx="0.6"/></svg>
                            @else
                                <x-icon name="monitor" :size="16" />
                            @endif
                            <span class="dc-dot" data-tone="{{ $badgeTone }}" aria-hidden="true"></span>
                            <h4 class="dc-host" translate="no"><a href="{{ route('admin.devices.show', $device->id) }}">{{ $device->hostname }}</a></h4>
                        </div>
                        <span class="dc-pill" data-tone="{{ $badgeTone }}">{{ \App\Support\Admin\JobTypeLabel::statusLabel($currentStatus) }}</span>
                    </div>
                    <p class="dc-os-line" translate="no" title="{{ trim($device->os_name.' '.$device->os_version) }}">{{ trim($device->os_name.' '.$device->os_version) }}</p>

                    <div class="dc-seen">
                        <span class="dc-seen__label">Last Check-in</span>
                        <span class="dc-seen__value">{{ $device->last_seen_at ? $device->last_seen_at->diffForHumans() : 'never' }}</span>
                    </div>

                    <div class="dc-actions">
                        <a class="dc-btn dc-btn--details" href="{{ route('admin.devices.show', $device->id) }}">Details</a>
                        <form method="POST" action="{{ route('admin.devices.reenroll', $device->id) }}" onsubmit="return confirm('Re-enroll this device? Its identity is revoked and DMS stops managing this PC. It does not come back by itself: you must run the agent install command on the PC again, as administrator, before it reappears in DMS.');">
                            @csrf
                            <button type="submit" class="dc-btn dc-btn--reenroll">Re-enroll</button>
                        </form>
                        <form method="POST" action="{{ route('admin.devices.delete', $device->id) }}" class="device-delete-form" data-delete-mode="delete" onsubmit="return handleDeviceDeleteSubmit(event);">
                            @csrf
                            @method('DELETE')
                            <input type="hidden" name="admin_password" value="">
                            <button type="submit" class="dc-btn dc-btn--delete">Delete</button>
                        </form>
                        <form method="POST" action="{{ route('admin.devices.force-delete', $device->id) }}" class="device-delete-form" data-delete-mode="force" onsubmit="return handleDeviceDeleteSubmit(event);">
                            @csrf
                            <input type="hidden" name="admin_password" value="">
                            <button type="submit" class="dc-btn dc-btn--force">Force Delete</button>
                        </form>
                    </div>

                    <details class="dc-edit">
                        <summary>Quick Edit</summary>
                        <form method="POST" action="{{ route('admin.devices.update', $device->id) }}" class="dc-edit__form">
                            @csrf
                            @method('PATCH')
                            <select name="status" class="ds-select w-full" aria-label="Status">
                                @foreach(['pending','online','offline','quarantined'] as $status)
                                    <option value="{{ $status }}" @selected($device->status === $status)>{{ \App\Support\Admin\JobTypeLabel::statusLabel($status) }}</option>
                                @endforeach
                            </select>
                            <x-ui.button type="submit" variant="secondary" size="sm" icon="save">Save</x-ui.button>
                        </form>
                    </details>
                </article>
            @empty
                @if(($searchQuery ?? '') !== '' || ($statusFilter ?? '') !== '')
                    <x-ui.empty class="col-span-full" icon="monitor" title="No device matches your search" text="Change the search text or the status filter, or press Clear to see every device." />
                @else
                    <x-ui.empty class="col-span-full" icon="monitor" title="No devices found" text="Use Enroll Devices to onboard your first endpoint." />
                @endif
            @endforelse
        </div>

        <div class="mt-5">{{ $devices->links() }}</div>
    </section>

    <div id="delete-device-modal" class="hidden fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-[1px] px-4">
        <div class="flex min-h-full items-center justify-center">
            <div class="w-full max-w-md rounded-2xl border border-slate-200 bg-white shadow-2xl">
                <div class="border-b border-slate-200 px-5 py-4">
                    <h3 id="delete-device-modal-title" class="text-base font-semibold text-slate-900">Delete Device</h3>
                    <p id="delete-device-modal-subtitle" class="mt-1 text-xs text-slate-600">This action is protected and requires admin password confirmation.</p>
                </div>
                <div class="space-y-3 px-5 py-4">
                    <div id="delete-device-modal-warning" class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800">
                        Delete this device? Agent uninstall will be queued first, then the record is auto-removed after success.
                    </div>
                    <div>
                        <label for="delete-device-password" class="mb-1 block text-xs font-medium text-slate-600">Enter your admin password to confirm device delete:</label>
                        <input id="delete-device-password" type="password" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" autocomplete="current-password" />
                    </div>
                    <p id="delete-device-modal-error" class="hidden rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-xs text-red-700">Password is required.</p>
                </div>
                <div class="flex items-center justify-end gap-2 border-t border-slate-200 px-5 py-4">
                    <button id="delete-device-cancel" type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs text-slate-700">Cancel</button>
                    <button id="delete-device-confirm" type="button" class="rounded-lg bg-rose-600 px-3 py-2 text-xs font-medium text-white hover:bg-rose-700">Confirm Delete</button>
                </div>
            </div>
        </div>
    </div>

    <script>
        (function () {
            // Cards or list. Without devices there is no list: the empty message stays visible.
            var list = document.querySelector('[data-devices-list]');
            var cards = document.querySelector('[data-devices-cards]');
            var buttons = document.querySelectorAll('[data-devices-view]');
            function setView(view) {
                if (!list || !cards) { return; }
                var asList = view === 'list';
                list.hidden = !asList;
                cards.hidden = asList;
                buttons.forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-devices-view') === view ? 'true' : 'false'); });
                try { localStorage.setItem('dms.devices.view', asList ? 'list' : 'cards'); } catch (e) {}
            }
            buttons.forEach(function (b) { b.addEventListener('click', function () { setView(b.getAttribute('data-devices-view')); }); });
            try { if (localStorage.getItem('dms.devices.view') === 'list') { setView('list'); } } catch (e) {}
            document.addEventListener('click', function (e) {
                document.querySelectorAll('[data-device-menu][open]').forEach(function (m) { if (!m.contains(e.target)) { m.removeAttribute('open'); } });
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') { document.querySelectorAll('[data-device-menu][open]').forEach(function (m) { m.removeAttribute('open'); }); }
            });
        })();

        (function () {
            const modal = document.getElementById('delete-device-modal');
            const passwordInput = document.getElementById('delete-device-password');
            const errorNode = document.getElementById('delete-device-modal-error');
            const cancelBtn = document.getElementById('delete-device-cancel');
            const confirmBtn = document.getElementById('delete-device-confirm');
            const modalTitle = document.getElementById('delete-device-modal-title');
            const modalSubtitle = document.getElementById('delete-device-modal-subtitle');
            const modalWarning = document.getElementById('delete-device-modal-warning');
            let activeForm = null;

            function closeModal() {
                if (!modal) return;
                modal.classList.add('hidden');
                if (passwordInput) passwordInput.value = '';
                if (errorNode) errorNode.classList.add('hidden');
                activeForm = null;
            }

            function openModal(form) {
                activeForm = form;
                const mode = (form?.dataset?.deleteMode || 'delete').toLowerCase();
                if (!modal) return;
                modal.classList.remove('hidden');
                if (modalTitle) {
                    modalTitle.textContent = mode === 'force' ? 'Force Delete Device' : 'Delete Device';
                }
                if (modalSubtitle) {
                    modalSubtitle.textContent = mode === 'force'
                        ? 'Force delete removes this device and related records from server data immediately.'
                        : 'This action is protected and requires admin password confirmation.';
                }
                if (modalWarning) {
                    if (mode === 'force') {
                        modalWarning.className = 'rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-xs text-red-800';
                        modalWarning.textContent = 'Force delete this device now? This bypasses uninstall queue and purges server-side device data immediately.';
                    } else {
                        modalWarning.className = 'rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800';
                        modalWarning.textContent = 'Delete this device? Agent uninstall will be queued first, then the record is auto-removed after success.';
                    }
                }
                if (confirmBtn) {
                    confirmBtn.textContent = mode === 'force' ? 'Confirm Force Delete' : 'Confirm Delete';
                    confirmBtn.className = mode === 'force'
                        ? 'rounded-lg bg-red-700 px-3 py-2 text-xs font-medium text-white hover:bg-red-800'
                        : 'rounded-lg bg-rose-600 px-3 py-2 text-xs font-medium text-white hover:bg-rose-700';
                }
                if (passwordInput) {
                    passwordInput.value = '';
                    passwordInput.focus();
                }
                if (errorNode) errorNode.classList.add('hidden');
            }

            window.handleDeviceDeleteSubmit = function (event) {
                event.preventDefault();
                const form = event.target;
                if (!form || form.dataset.confirmedDelete === '1') {
                    return true;
                }
                openModal(form);
                return false;
            };

            cancelBtn?.addEventListener('click', closeModal);
            modal?.addEventListener('click', function (e) {
                if (e.target === modal) {
                    closeModal();
                }
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && modal && !modal.classList.contains('hidden')) {
                    closeModal();
                }
            });

            confirmBtn?.addEventListener('click', function () {
                if (!activeForm) return;
                const password = (passwordInput?.value || '').trim();
                if (password === '') {
                    errorNode?.classList.remove('hidden');
                    return;
                }

                const passwordField = activeForm.querySelector('input[name="admin_password"]');
                if (!passwordField) {
                    closeModal();
                    return;
                }

                passwordField.value = password;
                const formToSubmit = activeForm;
                formToSubmit.dataset.confirmedDelete = '1';
                closeModal();
                formToSubmit.submit();
            });
        })();
    </script>
</x-admin-layout>
