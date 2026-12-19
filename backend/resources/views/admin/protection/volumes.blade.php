@php
    use App\Services\Protection\ProtectionStatus;
    use App\Support\Protection\ProtectionFormat;

    $onOff = fn ($value) => $value === null ? 'Unknown' : ($value ? 'On' : 'Off');
    $flagOptions = ['' => 'any', '1' => 'on', '0' => 'off'];
    $flagValue = fn (string $key) => match ($filters[$key] ?? null) { '1', 'true' => '1', '0', 'false' => '0', default => '' };
    $bulkFilters = collect($filters)->only(['status', 'group_id', 'search'])->all();
@endphp
@include('partials.modern-desk.protection-volumes')
<x-protection.page title="Protected drives" description="Restore status per drive" help="Whether each drive is restored at restart, as each PC last reported, now and for the next restart.">
    @include('partials.modern-desk.protection-admin-strip', ['stats' => [
        ['label' => 'Volumes reported', 'value' => number_format($totals['volumes']), 'hint' => 'on '.number_format($totals['devices']).' devices'],
        ['label' => 'On in this session', 'value' => number_format($totals['protected_current']), 'tone' => 'ok', 'hint' => 'Engine confirmed, last report'],
        ['label' => 'Off in this session', 'value' => number_format($totals['unprotected_current']), 'tone' => $totals['unprotected_current'] > 0 ? 'warn' : null, 'hint' => 'Engine confirmed, last report'],
        ['label' => 'Change at next restart', 'value' => number_format($totals['convergence_pending']), 'tone' => $totals['convergence_pending'] > 0 ? 'warn' : null, 'hint' => 'Now and next restart differ'],
        $driverFailed > 0 ? ['label' => 'Driver: protection failed', 'value' => number_format($driverFailed), 'tone' => 'bad', 'hint' => 'Native driver could not protect', 'href' => route('admin.protection.volumes', ['driver_state' => 'protection_failed'])] : null,
    ]])
    <section class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5" aria-label="Volume totals" data-x-classic-rp>
        <x-protection.metric label="Volumes reported" :value="number_format($totals['volumes'])" :hint="'on '.number_format($totals['devices']).' devices'" />
        <x-protection.metric label="On in this session" :value="number_format($totals['protected_current'])" hint="Engine confirmed, last report" tone="emerald" />
        <x-protection.metric label="Off in this session" :value="number_format($totals['unprotected_current'])" hint="Engine confirmed, last report" tone="orange" />
        <x-protection.metric label="Change at next restart" :value="number_format($totals['convergence_pending'])" hint="Now and next restart differ" :tone="$totals['convergence_pending'] > 0 ? 'amber' : 'slate'" />
        <x-protection.metric label="Devices" :value="number_format($totals['devices'])" hint="With volume data" />
        @if ($driverFailed > 0)
            <x-protection.metric label="Driver: protection failed" :value="number_format($driverFailed)" hint="Native driver could not protect" tone="rose" :href="route('admin.protection.volumes', ['driver_state' => 'protection_failed'])" />
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm vol-filter" data-vol-filter>
        <form method="GET" action="{{ route('admin.protection.volumes') }}" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <div>
                <label for="v-search" class="pr-label">Search device</label>
                <input id="v-search" type="text" name="search" value="{{ $filters['search'] ?? '' }}" maxlength="100" placeholder="hostname, serial number or OS" class="pr-field">
            </div>
            <div>
                <label for="v-volume" class="pr-label">Volume</label>
                <input id="v-volume" type="text" name="volume" value="{{ $filters['volume'] ?? '' }}" maxlength="2" placeholder="C:" class="pr-field pr-mono">
            </div>
            <div>
                <label for="v-status" class="pr-label">Device status</label>
                <select id="v-status" name="status" class="pr-field">
                    <option value="">Any status</option>
                    @foreach (ProtectionStatus::DISPLAY_LABELS as $key => $label)
                        <option value="{{ $key }}" @selected(($filters['status'] ?? null) === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="v-group" class="pr-label">Group</label>
                <select id="v-group" name="group_id" class="pr-field">
                    <option value="">Any group</option>
                    @foreach ($groups as $group)
                        <option value="{{ $group->id }}" @selected(($filters['group_id'] ?? null) === $group->id)>{{ $group->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="v-now" class="pr-label">On in this session</label>
                <select id="v-now" name="protected_current" class="pr-field">@foreach ($flagOptions as $value => $text)<option value="{{ $value }}" @selected($flagValue('protected_current') === (string) $value)>{{ $text }}</option>@endforeach</select>
            </div>
            <div>
                <label for="v-next" class="pr-label">On at next restart</label>
                <select id="v-next" name="protected_next" class="pr-field">@foreach ($flagOptions as $value => $text)<option value="{{ $value }}" @selected($flagValue('protected_next') === (string) $value)>{{ $text }}</option>@endforeach</select>
            </div>
            <div>
                <label for="v-overlay" class="pr-label">Overlay</label>
                <select id="v-overlay" name="overlay_status" class="pr-field">
                    <option value="">Any overlay state</option>
                    @foreach (ProtectionStatus::OVERLAY_STATUSES as $overlayStatus)
                        <option value="{{ $overlayStatus }}" @selected(($filters['overlay_status'] ?? null) === $overlayStatus)>{{ \App\Support\Protection\ProtectionFormat::humanize($overlayStatus) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="v-driver" class="pr-label">Native driver state</label>
                <select id="v-driver" name="driver_state" class="pr-field">
                    <option value="">Any driver state</option>
                    @foreach (ProtectionStatus::DRIVER_STATES as $driverState)
                        <option value="{{ $driverState }}" @selected(($filters['driver_state'] ?? null) === $driverState)>{{ str_replace('_', ' ', $driverState) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex items-end gap-2">
                <button type="submit" class="pr-btn pr-btn-primary">Apply filters</button>
                <a href="{{ route('admin.protection.volumes') }}" class="pr-btn pr-btn-secondary">Clear</a>
            </div>
        </form>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm vol-bay" data-vol-bay>
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <x-ui.section title="Volumes" icon="hard-drive" />
            <p class="text-xs text-slate-500">@if ($volumes->total() > 0)Showing {{ $volumes->firstItem() }}-{{ $volumes->lastItem() }} of {{ number_format($volumes->total()) }}@else No volumes to show @endif</p>
        </div>

        @if ($volumes->total() === 0)
            <x-protection.empty title="{{ $filters === [] ? 'No device has reported volumes yet' : 'No volume matches these filters' }}">
                @if ($filters === [])Volumes appear once a device's engine has sent a protection report.@else Clear the filters to see every reported volume.@endif
            </x-protection.empty>
        @else
            <form method="POST" action="{{ route('admin.protection.actions.start') }}" id="volume-changes" class="space-y-4">
                @csrf
                <input type="hidden" name="return_to" value="{{ url()->full() }}">
                @foreach ($bulkFilters as $key => $value)<input type="hidden" name="filters[{{ $key }}]" value="{{ $value }}">@endforeach

                @if ($can['manage'])
                    <input type="hidden" name="op" value="configure_volume">
                    <div class="rounded-xl border border-slate-200 bg-slate-50 p-3 vol-bulk" data-vol-bulk>
                        <p class="text-sm font-semibold text-slate-800">Change a volume on the selected devices</p>
                        <p class="mt-1 text-xs text-slate-500">Sends a configuration command that lists only the setting below. You review the exact devices before anything is sent. A device refuses an overlay change while its filter is active in the current session.</p>
                        <div class="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            <div>
                                <label for="cv-provider" class="pr-label">Provider</label>
                                <select id="cv-provider" name="provider" class="pr-field">
                                    @foreach (\App\Support\Protection\ProtectionProviders::options() as $option)
                                        <option value="{{ $option['value'] }}" @selected(old('provider', 'auto') === $option['value']) @disabled($option['disabled'])>{{ $option['label'] }}@if ($option['value'] === 'native') - C: needs a capable driver @endif @if ($option['hint']) ({{ $option['hint'] }}) @endif</option>
                                    @endforeach
                                </select>
                                @error('provider')<p class="pr-error">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label for="cv-volume" class="pr-label">Volume</label>
                                <input id="cv-volume" type="text" name="volume" value="{{ old('volume', 'C:') }}" maxlength="2" pattern="[A-Za-z]:" list="cv-volume-list" class="pr-field pr-mono" required>
                                <datalist id="cv-volume-list">
                                    <option value="C:">
                                    @foreach ($secondaryVolumes as $letter => $count)<option value="{{ $letter }}">{{ $count }} {{ \Illuminate\Support\Str::plural('device', $count) }}</option>@endforeach
                                </datalist>
                            </div>
                            <div>
                                <label for="cv-protect" class="pr-label">Restore-on-restart</label>
                                <select id="cv-protect" name="protect" class="pr-field"><option value="1">Turn on</option><option value="0">Turn off</option></select>
                            </div>
                            <div>
                                <label for="cv-type" class="pr-label">Overlay type (optional)</label>
                                <select id="cv-type" name="overlay_type" class="pr-field"><option value="">unchanged</option><option value="disk" data-disk-option>disk</option><option value="ram">ram</option></select>
                            </div>
                            <div>
                                <label for="cv-max" class="pr-label">Overlay size, MB (native: shared budget; C: default 4096)</label>
                                <input id="cv-max" type="number" name="overlay_max_mb" min="128" max="1048576" class="pr-field" placeholder="unchanged" data-system-default="4096">
                            </div>
                            <div>
                                <label for="cv-warn" class="pr-label">Warning at, MB</label>
                                <input id="cv-warn" type="number" name="overlay_warning_mb" min="64" max="1048576" class="pr-field" placeholder="unchanged">
                            </div>
                            <div>
                                <label for="cv-crit" class="pr-label">Critical at, MB</label>
                                <input id="cv-crit" type="number" name="overlay_critical_mb" min="64" max="1048576" class="pr-field" placeholder="unchanged">
                            </div>
                        </div>
                        <div class="mt-3">@include('admin.protection.partials.provider-notice')</div>
                        <div class="mt-3 hidden rounded-lg border border-sky-200 bg-sky-50 p-3 text-xs text-sky-950" data-native-notice>
                            <p class="font-semibold">DMS Kernel Protection (research): what it can and cannot do</p>
                            <ul class="mt-1 list-disc space-y-0.5 pl-5">
                                <li>Secondary volumes (D:, E:, ...) always. The system volume C: only when the device's driver can protect the system volume and the system is ready; the engine prepares C: (paging file, hibernation, Fast Startup, System Restore, dump file, defragmentation) and a restart is required.</li>
                                <li>RAM or disk overlay (disk needs a driver that supports a disk overlay; 4096 MiB is the default for C:). One overlay budget (the size above) is split evenly across the protected volumes, 16 MiB to 16 GiB each; a RAM overlay is also capped at a quarter of the RAM.</li>
                                <li>No file or registry exclusions, no commit and no servicing mode: those stay available with UWF only. Persistent spaces work with the native driver but need the host volume thawed (see Persistent Storage).</li>
                                <li>Changes take effect at the next restart. The driver is test-signed and loads only on devices with Windows test signing turned on (lab use).</li>
                            </ul>
                            @if (! empty($secondaryVolumes))
                                <p class="mt-2">Secondary volumes the fleet reports:
                                    @foreach ($secondaryVolumes as $letter => $count)<button type="button" class="pr-btn pr-btn-secondary pr-btn-sm pr-mono" data-pick-volume="{{ $letter }}">{{ $letter }} ({{ $count }})</button>@endforeach
                                </p>
                            @else
                                <p class="mt-2">No device has reported a secondary volume yet.</p>
                            @endif
                            <p class="mt-2 hidden font-semibold text-amber-900" data-native-system-warning>C: is the system volume. The native driver freezes it only with a driver that can protect the system volume and a ready system; see the device counts below. A restart is required after the engine prepares C:.</p>
                        </div>
                        <div class="mt-3">@include('admin.protection.partials.native-advice', ['advice' => $nativeAdvice, 'scope' => 'volume'])</div>
                        <div class="mt-3 flex flex-wrap items-center gap-4">
                            <button type="submit" class="pr-btn pr-btn-caution" data-pr-submit>Review change</button>
                            <span class="text-xs text-slate-500" data-pr-count aria-live="polite">0 selected</span>
                            <label class="flex items-center gap-2 text-xs text-slate-600"><input type="checkbox" name="all_matching" value="1" class="rounded border-slate-300"> Apply to every device matching the status, group and search filters ({{ number_format($totals['devices']) }} devices have volume data in total)</label>
                        </div>
                    </div>
                @endif

                <div class="overflow-x-auto vol-wrap">
                    <table class="pr-table min-w-[66rem] vol-table">
                        <thead>
                            <tr>
                                @if ($can['manage'])<th class="w-8 vol-th-pick"><input type="checkbox" data-pr-select-all aria-label="Select all rows" class="rounded border-slate-300"><span class="mu-only vol-k">Select all rows</span></th>@endif
                                <th>Device</th><th>Device status</th><th>Volume</th><th>Now</th><th>Next restart</th><th>Driver</th><th>File system</th><th>Free space</th><th>Overlay</th><th>Last report</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($volumes as $row)
                                <tr data-volume-row="{{ $row['device_id'] }}:{{ $row['volume'] }}" data-state="{{ $row['display_status'] }}">
                                    @if ($can['manage'])<td class="vol-c-pick"><input type="checkbox" name="device_ids[]" value="{{ $row['device_id'] }}" aria-label="Select {{ $row['hostname'] }}" class="rounded border-slate-300"></td>@endif
                                    <td class="vol-c-dev"><a href="{{ route('admin.protection.devices.show', ['deviceId' => $row['device_id']]) }}" class="font-semibold text-slate-900 hover:underline">{{ $row['hostname'] }}</a></td>
                                    <td class="vol-c-status"><x-protection.status :status="$row['display_status']" /></td>
                                    <td class="pr-mono text-xs font-semibold vol-c-letter">{{ $row['volume'] ?? '?' }}</td>
                                    @php $stale = in_array($row['display_status'], ['offline', 'unknown'], true); @endphp
                                    <td class="vol-c-now" data-flag="{{ $row['protected_current'] === null ? '' : ($row['protected_current'] ? 'on' : 'off') }}"><span class="mu-only vol-k">Now</span>{{ $onOff($row['protected_current']) }}@if ($stale)<p class="text-[11px] text-slate-500">last report</p>@endif</td>
                                    <td class="vol-c-next" data-flag="{{ $row['protected_next'] === null ? '' : ($row['protected_next'] ? 'on' : 'off') }}"><span class="mu-only vol-k">Next restart</span>{{ $onOff($row['protected_next']) }}@if ($stale)<p class="text-[11px] text-slate-500">last report</p>@endif @if ($row['convergence_pending']) <x-protection.badge tone="amber">changes at restart</x-protection.badge>@endif</td>
                                    <td class="vol-c-driver">
                                        <span class="mu-only vol-k">Driver</span>
                                        @if ($row['driver_state'])
                                            <x-protection.badge :tone="match ($row['driver_state']) { 'protected' => 'emerald', 'protection_failed' => 'rose', 'not_attached' => 'amber', default => 'slate' }" data-driver-state="{{ $row['driver_state'] }}">{{ str_replace('_', ' ', $row['driver_state']) }}</x-protection.badge>
                                            @if ($row['writes_failed'])<p class="text-[11px] text-rose-700">{{ number_format($row['writes_failed']) }} writes failed</p>@endif
                                            @if ($row['last_error'])<p class="pr-mono text-[11px] text-rose-700">{{ $row['last_error'] }}</p>@endif
                                        @else
                                            <span class="text-slate-400">{{ ProtectionFormat::EMPTY }}</span>
                                        @endif
                                    </td>
                                    <td class="vol-c-fs"><span class="mu-only vol-k">File system</span>{{ $row['filesystem'] ?? ProtectionFormat::EMPTY }}</td>
                                    <td class="vol-c-free">
                                        <span class="mu-only vol-k">Free space</span>
                                        @if ($row['free_percent'] !== null)
                                            <x-protection.bar :percent="100 - $row['free_percent']" :tone="$row['free_percent'] < 10 ? 'rose' : 'sky'" :label="ProtectionFormat::bytes($row['free_bytes']).' free of '.ProtectionFormat::bytes($row['size_bytes'])" />
                                        @else
                                            <span class="text-slate-400">{{ ProtectionFormat::EMPTY }}</span>
                                        @endif
                                    </td>
                                    <td class="vol-c-overlay"><span class="mu-only vol-k">Overlay</span>@if ($row['overlay_used_percent'] !== null)<x-protection.bar :percent="$row['overlay_used_percent']" :tone="match ($row['overlay_status']) { 'critical', 'exhausted' => 'rose', 'warning' => 'amber', default => 'sky' }" :label="ProtectionFormat::megabytes($row['overlay_used_mb']).' of '.ProtectionFormat::megabytes($row['overlay_max_mb'])" />@endif @if ($row['overlay_status'])<x-protection.badge :tone="match ($row['overlay_status']) { 'critical', 'exhausted' => 'rose', 'warning' => 'amber', default => 'slate' }">{{ $row['overlay_status'] }}</x-protection.badge>@else<span class="text-slate-400">{{ ProtectionFormat::EMPTY }}</span>@endif</td>
                                    <td class="vol-c-seen"><span class="mu-only vol-k">Last report</span><x-protection.time :value="$row['reported_at']" /></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </form>
            <div class="mt-4">{{ $volumes->links('admin.protection.partials.pagination') }}</div>

            @if ($can['manage'])
                <script>
                    (function () {
                        var form = document.getElementById('volume-changes');
                        if (!form) { return; }
                        var master = form.querySelector('[data-pr-select-all]');
                        var counter = form.querySelector('[data-pr-count]');
                        var all = form.querySelector('input[name="all_matching"]');
                        var submit = form.querySelector('[data-pr-submit]');
                        function boxes() { return form.querySelectorAll('input[name="device_ids[]"]'); }
                        function refresh() {
                            var seen = {}; var n = 0;
                            boxes().forEach(function (b) { if (b.checked && !seen[b.value]) { seen[b.value] = true; n++; } });
                            if (counter) { counter.textContent = n + ' devices selected'; }
                            if (submit) { submit.disabled = !(n > 0 || (all && all.checked)); }
                        }
                        var provider = form.querySelector('#cv-provider');
                        var volume = form.querySelector('#cv-volume');
                        var type = form.querySelector('#cv-type');
                        var notice = form.querySelector('[data-native-notice]');
                        var systemWarning = form.querySelector('[data-native-system-warning]');
                        var diskOption = form.querySelector('[data-disk-option]');
                        function applyProvider() {
                            if (!provider) { return; }
                            var native = provider.value === 'native';
                            if (notice) { notice.classList.toggle('hidden', !native); }
                            if (diskOption) { diskOption.disabled = false; diskOption.textContent = native ? 'disk (needs a driver that supports a disk overlay)' : 'disk'; }
                            var isSystem = volume && /^c:$/i.test(volume.value.trim());
                            if (systemWarning) { systemWarning.classList.toggle('hidden', !(native && isSystem)); }
                            var max = form.querySelector('#cv-max');
                            if (max) { max.placeholder = native && isSystem ? '4096 (default for C:)' : 'unchanged'; }
                        }
                        if (provider) { provider.addEventListener('change', applyProvider); }
                        if (volume) { volume.addEventListener('input', applyProvider); }
                        form.querySelectorAll('[data-pick-volume]').forEach(function (b) { b.addEventListener('click', function () { if (volume) { volume.value = b.getAttribute('data-pick-volume'); applyProvider(); } }); });
                        applyProvider();
                        if (master) { master.addEventListener('change', function () { boxes().forEach(function (b) { b.checked = master.checked; }); refresh(); }); }
                        form.addEventListener('change', refresh);
                        refresh();
                    })();
                </script>
            @endif
        @endif
    </section>
</x-protection.page>
