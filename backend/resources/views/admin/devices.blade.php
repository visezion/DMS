<x-admin-layout title="Devices" heading="Device Fleet">
    @php
        $pageDevices = $devices->getCollection();
        $effectiveStatus = fn ($device) => $device->presence();
        $onlineCount = $pageDevices->filter(fn ($d) => $effectiveStatus($d) === 'online')->count();
        $offlineCount = $pageDevices->filter(fn ($d) => $effectiveStatus($d) === 'offline')->count();
        $quarantinedCount = $pageDevices->where('status', 'quarantined')->count();
        $pendingCount = $pageDevices->where('status', 'pending')->count();
    @endphp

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

    <section class="ds-card mt-5" style="padding:1rem">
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
            </div>
            <p class="ds-help lg:text-right">Page {{ $devices->currentPage() }} of {{ $devices->lastPage() }} | Showing {{ $devices->count() }} / {{ $devices->total() }}</p>
        </div>

        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
            @forelse($devices as $device)
                @php
                    $currentStatus = $effectiveStatus($device);
                    $badgeTone = ['online' => 'success', 'quarantined' => 'danger', 'pending' => 'info'][$currentStatus] ?? 'neutral';
                    $badgeIcon = ['online' => 'circle-check', 'quarantined' => 'triangle-alert', 'pending' => 'clock'][$currentStatus] ?? 'circle-dashed';
                @endphp
                <article class="ds-card" data-device-card>
                    <div class="ds-card__body" style="display:grid;gap:0.75rem">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <h4 class="truncate text-sm font-semibold" style="color:var(--ds-text)" translate="no"><a href="{{ route('admin.devices.show', $device->id) }}" style="color:inherit">{{ $device->hostname }}</a></h4>
                                <p class="ds-help truncate"><span translate="no">{{ trim($device->os_name.' '.$device->os_version) }}</span></p>
                            </div>
                            <x-ui.badge :tone="$badgeTone" :icon="$badgeIcon" :label="\App\Support\Admin\JobTypeLabel::statusLabel($currentStatus)" />
                        </div>

                        <p class="ds-help"><span>Last Check-in</span>: <strong style="color:var(--ds-text)">{{ $device->last_seen_at ? $device->last_seen_at->diffForHumans() : 'never' }}</strong></p>

                        <div class="flex flex-wrap gap-1.5">
                            <x-ui.button variant="primary" size="sm" icon="arrow-right" :href="route('admin.devices.show', $device->id)">Details</x-ui.button>
                            <form method="POST" action="{{ route('admin.devices.reenroll', $device->id) }}" onsubmit="return confirm('Re-enroll this device? Existing identity will be revoked.');">
                                @csrf
                                <x-ui.button type="submit" variant="secondary" size="sm" icon="refresh-cw">Re-enroll</x-ui.button>
                            </form>
                            <form method="POST" action="{{ route('admin.devices.delete', $device->id) }}" class="device-delete-form" data-delete-mode="delete" onsubmit="return handleDeviceDeleteSubmit(event);">
                                @csrf
                                @method('DELETE')
                                <input type="hidden" name="admin_password" value="">
                                <x-ui.button type="submit" variant="danger" size="sm" icon="trash-2">Delete</x-ui.button>
                            </form>
                            <form method="POST" action="{{ route('admin.devices.force-delete', $device->id) }}" class="device-delete-form" data-delete-mode="force" onsubmit="return handleDeviceDeleteSubmit(event);">
                                @csrf
                                <input type="hidden" name="admin_password" value="">
                                <x-ui.button type="submit" variant="danger" size="sm" icon="shield-alert">Force Delete</x-ui.button>
                            </form>
                        </div>

                        <details class="rounded-md border" style="border-color:var(--ds-border)">
                            <summary class="cursor-pointer px-2 py-1.5 text-xs font-medium" style="color:var(--ds-text-2)">Quick Edit</summary>
                            <form method="POST" action="{{ route('admin.devices.update', $device->id) }}" class="grid gap-1.5 border-t px-2 py-2" style="border-color:var(--ds-border)">
                                @csrf
                                @method('PATCH')
                                <select name="status" class="ds-select w-full">
                                    @foreach(['pending','online','offline','quarantined'] as $status)
                                        <option value="{{ $status }}" @selected($device->status === $status)>{{ \App\Support\Admin\JobTypeLabel::statusLabel($status) }}</option>
                                    @endforeach
                                </select>
                                <x-ui.button type="submit" variant="secondary" size="sm" icon="save">Save</x-ui.button>
                            </form>
                        </details>
                    </div>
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
