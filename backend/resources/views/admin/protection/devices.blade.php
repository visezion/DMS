@php
    use App\Services\Protection\ProtectionStatus;
    use App\Services\Protection\Queries\ProtectionDeviceQuery;
    use App\Support\Protection\ProtectionFormat;

    $activeStatus = $filters['status'] ?? [];
    $totalAll = array_sum($statusCounts);
    $query = request()->query();
    unset($query['page']);
    $tabUrl = fn (?string $status) => route('admin.protection.devices', array_filter(array_merge($query, ['status' => $status]), fn ($v) => $v !== null && $v !== ''));
    $boolOptions = ['' => 'any', '1' => 'yes', '0' => 'no'];
    $boolValue = fn (string $key) => array_key_exists($key, $filters) ? ($filters[$key] ? '1' : '0') : '';
    $attentionList = \App\Support\Protection\PlainStatus::GROUPS[\App\Support\Protection\PlainStatus::GROUP_ATTENTION];
    $attentionCount = array_sum(array_map(fn ($k) => $statusCounts[$k] ?? 0, $attentionList));
    // Arriving from an Overview task button: preselect that action, so the page only asks "which PCs?".
    $task = (string) request()->query('task', '');
    $taskHints = [
        'restart' => 'Tick the PCs to restart, then press Continue. You review the list before anything is sent.',
        'maintenance_now' => 'Tick the PCs to put into maintenance, then press Continue. They restart to enter maintenance.',
        'freeze_now' => 'Tick the PCs to refreeze, then press Continue. Each one restarts, and what was changed during maintenance is kept as the new clean state.',
        'install' => 'Open the PC you want to protect (click its name). It shows "Check this PC" first, then the install button.',
    ];
    $preselect = array_key_exists($task, $taskHints) && $task !== 'install' && \App\Support\Protection\PlainStatus::available($ops ?? [], $task) ? $task : null;
    $moreActive = collect(['engine_version', 'overlay_status', 'requested_mode', 'engine_installed', 'restart_required', 'has_recovery_key', 'capable'])->contains(fn ($k) => array_key_exists($k, $filters));
@endphp
<x-protection.page title="Computers" description="Every enrolled PC and its status" help="Every enrolled PC and its status. Tick PCs, choose what to do, and Continue. You always review before anything is sent.">
    {{-- Modern view only: the fleet shelf header (partials/modern-desk/protection-pc-fleet-head); it replaces the classic stat tiles and status tabs below, which carry the same links. --}}
    @include('partials.modern-desk.protection-pc-fleet-head')

    @if (isset($taskHints[$task]))
        <p class="rounded-2xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-950" data-task-hint role="note">{{ $taskHints[$task] }}</p>
    @endif

    @if ($totalAll > 0)
        <section class="ds-stats" aria-label="Computers by state" data-devices-summary data-pd-classic>
            <x-ui.stat label="Computers" :value="number_format($totalAll)" icon="monitor" :href="$tabUrl(null)" />
            <x-ui.stat label="Protected" :value="number_format($statusCounts['protected'] ?? 0)" icon="shield-check" tone="success" :href="$tabUrl('protected')" />
            <x-ui.stat label="Needs attention" :value="number_format($attentionCount)" icon="triangle-alert" :tone="$attentionCount > 0 ? 'warning' : null" :href="$tabUrl(implode(',', $attentionList))" />
            <x-ui.stat label="Offline" :value="number_format($statusCounts['offline'] ?? 0)" icon="power" :href="$tabUrl('offline')" />
        </section>
    @endif

    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm" data-pd-filters>
        <nav class="flex flex-wrap gap-2" aria-label="Filter by status" data-pd-classic>
            <a href="{{ $tabUrl(null) }}" class="pr-tab {{ $activeStatus === [] ? 'is-active' : '' }}">All <span class="text-slate-500">{{ number_format($totalAll) }}</span></a>
            <a href="{{ $tabUrl(implode(',', $attentionList)) }}" class="pr-tab {{ $activeStatus === $attentionList ? 'is-active' : '' }}" data-attention-tab>Needs attention <span class="text-slate-500">{{ number_format($attentionCount) }}</span></a>
            @foreach (ProtectionStatus::DISPLAY_STATUSES as $statusKey)
                <a href="{{ $tabUrl($statusKey) }}" class="pr-tab {{ $activeStatus === [$statusKey] ? 'is-active' : '' }}" data-status-tab="{{ $statusKey }}">{{ ProtectionFormat::statusLabel($statusKey) }} <span class="text-slate-500">{{ number_format($statusCounts[$statusKey] ?? 0) }}</span></a>
            @endforeach
        </nav>

        <form method="GET" action="{{ route('admin.protection.devices') }}" class="mt-4 space-y-3 pd-filter-form">
            @if ($activeStatus !== [])
                <input type="hidden" name="status" value="{{ implode(',', $activeStatus) }}">
            @endif
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <div>
                    <label for="f-search" class="pr-label">Search</label>
                    <input id="f-search" type="text" name="search" value="{{ $filters['search'] ?? '' }}" maxlength="100" placeholder="hostname, serial number, OS or device id" class="pr-field">
                </div>
                <div>
                    <label for="f-group" class="pr-label">Group</label>
                    <select id="f-group" name="group_id" class="pr-field">
                        <option value="">Any group</option>
                        @foreach ($groups as $group)
                            <option value="{{ $group->id }}" @selected(($filters['group_id'] ?? null) === $group->id)>{{ $group->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="f-provider" class="pr-label">Protection type</label>
                    <select id="f-provider" name="provider" class="pr-field">
                        <option value="">Any protection type</option>
                        @foreach (ProtectionDeviceQuery::PROVIDERS as $provider)
                            <option value="{{ $provider }}" @selected(($filters['provider'] ?? null) === $provider)>{{ \App\Support\Protection\ProtectionProviders::label($provider) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="flex items-end gap-2">
                    <button type="submit" class="pr-btn pr-btn-primary">Apply filters</button>
                    <a href="{{ route('admin.protection.devices') }}" class="pr-btn pr-btn-secondary">Clear</a>
                </div>
            </div>
            <details @if ($moreActive) open @endif>
                <summary class="pr-summary text-xs font-medium text-slate-600">More filters</summary>
                <div class="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <div>
                        <label for="f-engine-version" class="pr-label">Engine version</label>
                        <select id="f-engine-version" name="engine_version" class="pr-field">
                            <option value="">Any version</option>
                            @foreach ($engineVersions as $version)
                                <option value="{{ $version }}" @selected(($filters['engine_version'] ?? null) === $version)>{{ $version }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="f-overlay" class="pr-label">Overlay</label>
                        <select id="f-overlay" name="overlay_status" class="pr-field">
                            <option value="">Any overlay state</option>
                            @foreach (ProtectionStatus::OVERLAY_STATUSES as $overlayStatus)
                                <option value="{{ $overlayStatus }}" @selected(($filters['overlay_status'] ?? null) === $overlayStatus)>{{ \App\Support\Protection\ProtectionFormat::humanize($overlayStatus) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="f-mode" class="pr-label">Requested mode</label>
                        <select id="f-mode" name="requested_mode" class="pr-field">
                            <option value="">Any mode</option>
                            @foreach (ProtectionStatus::REQUESTED_MODES as $mode)
                                <option value="{{ $mode }}" @selected(($filters['requested_mode'] ?? null) === $mode)>{{ ProtectionFormat::modeLabel($mode) }}</option>
                            @endforeach
                        </select>
                    </div>
                    @foreach (['engine_installed' => 'Engine installed', 'restart_required' => 'Restart needed', 'has_recovery_key' => 'Recovery key stored', 'capable' => 'Can be protected'] as $key => $label)
                        <div>
                            <label for="f-{{ $key }}" class="pr-label">{{ $label }}</label>
                            <select id="f-{{ $key }}" name="{{ $key }}" class="pr-field">
                                @foreach ($boolOptions as $value => $text)
                                    <option value="{{ $value }}" @selected($boolValue($key) === (string) $value)>{{ $text }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endforeach
                </div>
            </details>
        </form>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm pd-plain">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2" data-pd-classic>
            <h3 class="flex items-center gap-2 font-semibold text-slate-900"><x-icon name="monitor" :size="16" /><span>Devices</span></h3>
            <p class="text-xs text-slate-500">
                @if ($devices->total() > 0)
                    Showing {{ $devices->firstItem() }}-{{ $devices->lastItem() }} of {{ number_format($devices->total()) }}
                @else
                    No devices to show
                @endif
            </p>
        </div>

        @if ($devices->total() === 0)
            <x-protection.empty icon="{{ $filters === [] ? 'monitor' : 'search' }}" title="{{ $filters === [] ? 'No devices are enrolled yet' : 'No device matches these filters' }}">
                @if ($filters === [])
                    Enroll a device and let its agent send a protection report; it will appear here.
                    @if (auth()->user()?->hasPermission('devices.write'))<p class="mt-3"><a href="{{ route('admin.enroll-devices') }}" class="ds-btn ds-btn--primary">Enroll devices</a></p>@endif
                @else
                    Clear the filters or choose another status tab.
                    <p class="mt-3"><a href="{{ route('admin.protection.devices') }}" class="ds-btn ds-btn--secondary">Clear</a></p>
                @endif
            </x-protection.empty>
        @else
            <form method="POST" action="{{ route('admin.protection.actions.start') }}" id="bulk-devices" class="space-y-3 pd-bulk">
                <div class="pd-dock" data-pd-dock>
                    @include('admin.protection.partials.action-bar', ['formId' => 'bulk-devices', 'bulkFilters' => $filters, 'bulkTotal' => $devices->total(), 'bulkLabel' => 'Apply to every device matching the current filters and status tab, not only the selected rows', 'preselect' => $preselect])
                </div>
                <div data-pd-classic>
                    @include('admin.protection.partials.device-table', ['devices' => $devices, 'selectable' => ! empty($ops)])
                </div>
                @include('partials.modern-desk.protection-pc-fleet-tiles', ['devices' => $devices, 'selectable' => ! empty($ops)])
            </form>
            <div class="mt-4">{{ $devices->links('admin.protection.partials.pagination') }}</div>
        @endif
    </section>
</x-protection.page>
