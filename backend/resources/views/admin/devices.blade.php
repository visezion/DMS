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

    <section class="mt-5 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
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
            <h2 class="font-semibold">Device List</h2>
            <div class="device-toolbar-wrap">
                <form method="GET" action="{{ route('admin.devices') }}" class="device-toolbar-form">
                    <input
                        type="text"
                        name="q"
                        value="{{ $searchQuery ?? '' }}"
                        placeholder="Search hostname, mesh ID, OS, device ID..."
                        class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                    />
                    <select name="status" aria-label="Status" class="rounded-lg border border-slate-300 px-2 py-1.5 text-xs">
                        <option value="">All statuses</option>
                        @foreach(['online' => 'Online', 'offline' => 'Offline', 'pending' => 'Pending', 'quarantined' => 'Quarantined'] as $statusValue => $statusLabel)
                            <option value="{{ $statusValue }}" @selected(($statusFilter ?? '') === $statusValue)>{{ $statusLabel }}</option>
                        @endforeach
                    </select>
                    <select name="sort" aria-label="Sort by" class="rounded-lg border border-slate-300 px-2 py-1.5 text-xs">
                        <option value="">Recently updated</option>
                        <option value="hostname" @selected(($sortKey ?? '') === 'hostname')>Hostname</option>
                        <option value="last_seen" @selected(($sortKey ?? '') === 'last_seen')>Last Check-in</option>
                    </select>
                    <select name="dir" aria-label="Order" class="rounded-lg border border-slate-300 px-2 py-1.5 text-xs">
                        <option value="" @selected(! in_array(request()->query('dir'), ['asc', 'desc'], true))>Automatic order</option>
                        <option value="asc" @selected(request()->query('dir') === 'asc')>Ascending</option>
                        <option value="desc" @selected(request()->query('dir') === 'desc')>Descending</option>
                    </select>
                    <button class="rounded-lg bg-ink px-3 py-1.5 text-xs font-medium text-white">Search</button>
                </form>
                @if(!empty($searchQuery))
                    <a href="{{ route('admin.devices') }}" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs text-slate-700">Clear</a>
                @endif
            </div>
            <p class="text-xs text-slate-500 lg:text-right">Page {{ $devices->currentPage() }} of {{ $devices->lastPage() }} | Showing {{ $devices->count() }} / {{ $devices->total() }}</p>
        </div>

        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
            @forelse($devices as $device)
                @php
                    $currentStatus = $effectiveStatus($device);
                    $statusClass = match($currentStatus) {
                        'online' => 'bg-emerald-100 text-emerald-700',
                        'quarantined' => 'bg-rose-100 text-rose-700',
                        'pending' => 'bg-amber-100 text-amber-700',
                        default => 'bg-slate-100 text-slate-700',
                    };
                    $presenceClass = $currentStatus === 'online' ? 'text-emerald-600' : 'text-slate-400';
                @endphp
                <article class="rounded-xl border border-slate-200 bg-slate-50/50 p-3">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5">
                                <span class="inline-flex h-4 w-4 items-center justify-center rounded bg-sky-50 text-sky-600">
                                    <svg viewBox="0 0 24 24" class="h-3 w-3" fill="currentColor" aria-hidden="true">
                                        <path d="M2 4.5 11 3v8H2v-6.5Zm10 6.5V2.9l10-1.4V11H12ZM2 13h9v8l-9-1.3V13Zm10 0h10v10.5L12 22v-9Z"/>
                                    </svg>
                                </span>
                                <span class="h-2 w-2 rounded-full {{ $presenceClass === 'text-emerald-600' ? 'bg-emerald-500' : 'bg-slate-300' }}"></span>
                                <h4 class="truncate text-sm font-semibold text-slate-900" translate="no">{{ $device->hostname }}</h4>
                            </div>
                            <p class="mt-0.5 truncate text-[11px] text-slate-500">{{ $device->os_name }} {{ $device->os_version }}</p>
                        </div>
                        <span class="rounded-full px-2 py-0.5 text-[11px] font-medium {{ $statusClass }}">{{ \App\Support\Admin\JobTypeLabel::statusLabel($currentStatus) }}</span>
                    </div>

                    <div class="mt-2 grid grid-cols-1 gap-1.5 text-[11px]">
                        <div class="rounded-md border border-slate-200 bg-white px-2 py-1">
                            <p class="text-slate-500">Last Check-in</p>
                            <p class="font-medium text-slate-700">{{ $device->last_seen_at ? $device->last_seen_at->diffForHumans() : 'never' }}</p>
                        </div>
                    </div>

                    <div class="mt-2 flex flex-wrap gap-1.5">
                        <a href="{{ route('admin.devices.show', $device->id) }}" class="rounded-md bg-slate-800 px-2.5 py-1 text-[11px] font-medium text-white">Details</a>
                        <form method="POST" action="{{ route('admin.devices.reenroll', $device->id) }}" onsubmit="return confirm('Re-enroll this device? Existing identity will be revoked.');">
                            @csrf
                            <button class="rounded-md bg-amber-600 px-2.5 py-1 text-[11px] font-medium text-white">Re-enroll</button>
                        </form>
                        <form method="POST" action="{{ route('admin.devices.delete', $device->id) }}" class="device-delete-form" data-delete-mode="delete" onsubmit="return handleDeviceDeleteSubmit(event);">
                            @csrf
                            @method('DELETE')
                            <input type="hidden" name="admin_password" value="">
                            <button class="rounded-md bg-rose-600 px-2.5 py-1 text-[11px] font-medium text-white">Delete</button>
                        </form>
                        <form method="POST" action="{{ route('admin.devices.force-delete', $device->id) }}" class="device-delete-form" data-delete-mode="force" onsubmit="return handleDeviceDeleteSubmit(event);">
                            @csrf
                            <input type="hidden" name="admin_password" value="">
                            <button class="rounded-md bg-red-800 px-2.5 py-1 text-[11px] font-medium text-white">Force Delete</button>
                        </form>
                    </div>

                    <details class="mt-2 rounded-md border border-slate-200 bg-white">
                        <summary class="cursor-pointer px-2 py-1.5 text-[11px] font-medium text-slate-600">Quick Edit</summary>
                        <form method="POST" action="{{ route('admin.devices.update', $device->id) }}" class="grid gap-1.5 border-t border-slate-200 px-2 py-2">
                            @csrf
                            @method('PATCH')
                            <select name="status" class="w-full rounded-md border border-slate-300 px-2 py-1 text-[11px]">
                                @foreach(['pending','online','offline','quarantined'] as $status)
                                    <option value="{{ $status }}" @selected($device->status === $status)>{{ \App\Support\Admin\JobTypeLabel::statusLabel($status) }}</option>
                                @endforeach
                            </select>
                            <button class="rounded-md bg-ink px-2.5 py-1 text-[11px] font-medium text-white">Save</button>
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
