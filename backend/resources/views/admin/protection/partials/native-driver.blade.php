@php
    use App\Support\Protection\ProtectionFormat;

    // $native: NativeDriverFacts::summarize() of the stored report. Shown only when the device uses or reports the native provider.
    $yesNoUnknown = fn ($value) => $value === null ? 'Not reported' : ($value ? 'Yes' : 'No');
    $stateTone = fn (?string $state) => match ($state) {
        'protected' => 'emerald', 'protection_failed' => 'rose', 'pass_through' => 'slate', 'not_attached' => 'amber', default => 'slate',
    };
    $overlayTone = fn (?string $status) => match ($status) { 'critical', 'exhausted' => 'rose', 'warning' => 'amber', 'normal' => 'sky', default => 'slate' };
    $modeLabel = fn (?string $mode, ?int $restarts = null) => match ($mode) {
        'frozen' => 'Frozen', 'thawed' => 'Thawed', 'thawed_restarts' => 'Thawed'.($restarts !== null ? ' for '.$restarts.' more restart'.($restarts === 1 ? '' : 's') : ' (counting restarts)'), default => null,
    };
    $controlStatusTone = fn (?string $status) => match ($status) { 'ok' => 'emerald', 'fail_safe_default', 'read_error' => 'amber', default => 'slate' };
    $controlStatusText = fn (?string $status) => match ($status) {
        'ok' => 'ok', 'fail_safe_default' => 'fail-safe default', 'read_error' => 'read error', 'no_layout' => 'no layout yet', default => 'not reported',
    };
    $readiness = $native['system_volume_readiness'] ?? null;
    $spaceTone = fn (?string $status) => match ($status) { 'attached' => 'emerald', 'detached' => 'amber', 'missing', 'error' => 'rose', default => 'slate' };
    $controlTone = match ($native['control_device'] ?? null) { 'open' => 'emerald', 'absent', 'access_denied', 'error' => 'rose', default => 'slate' };
@endphp
<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-native-driver-card>
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Native kernel driver</p>
            <h3 class="mt-1 text-lg font-semibold text-slate-900">Driver protection of volumes, including the system volume C:</h3>
        </div>
        <p class="flex flex-wrap gap-1">
            @if ($native['active'])<x-protection.badge tone="sky">active provider</x-protection.badge>@else<x-protection.badge>not the active provider</x-protection.badge>@endif
            @if (($native['test_signing'] ?? null) === true)<x-protection.badge tone="amber" data-test-signed>test-signed: lab only</x-protection.badge>@endif
        </p>
    </div>

    @foreach ($native['warnings'] as $warning)
        <p class="mt-3 rounded-lg border p-3 text-sm {{ $warning['severity'] === 'critical' ? 'border-rose-300 bg-rose-50 text-rose-900' : 'border-amber-300 bg-amber-50 text-amber-950' }}" data-native-warning="{{ $warning['code'] }}" role="alert">
            <span class="font-semibold">{{ $warning['severity'] === 'critical' ? 'Needs attention.' : 'Warning.' }}</span> {{ $warning['message'] }}
        </p>
    @endforeach

    <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2 xl:grid-cols-4">
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Driver version</dt><dd class="font-medium pr-mono text-xs">{{ $native['driver_version'] ?? ProtectionFormat::EMPTY }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Protocol</dt><dd class="font-medium">{{ $native['protocol_version'] ?? ProtectionFormat::EMPTY }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Test signing on the device</dt><dd class="font-medium">{{ $yesNoUnknown($native['test_signing']) }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Control device</dt><dd>@if ($native['control_device'])<x-protection.badge :tone="$controlTone">{{ str_replace('_', ' ', $native['control_device']) }}</x-protection.badge>@else<span class="text-slate-400">{{ ProtectionFormat::EMPTY }}</span>@endif</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Driver installed</dt><dd class="font-medium">{{ $yesNoUnknown($native['driver_service_present']) }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Bundled in engine package</dt><dd class="font-medium">{{ $yesNoUnknown($native['driver_package_bundled']) }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Volumes attached</dt><dd class="font-medium">{{ $native['attached_volumes'] ?? ProtectionFormat::EMPTY }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Attach failures</dt><dd class="font-medium {{ ($native['attach_failures'] ?? 0) > 0 ? 'text-rose-700' : '' }}">{{ $native['attach_failures'] ?? ProtectionFormat::EMPTY }}</dd></div>
        <div class="sm:col-span-2 xl:col-span-4"><dt class="text-[11px] uppercase tracking-wide text-slate-500">Capabilities</dt>
            <dd class="flex flex-wrap gap-1">
                @forelse ($native['capabilities'] as $capability)<x-protection.badge class="pr-mono">{{ $capability }}</x-protection.badge>@empty<span class="text-slate-400">{{ ProtectionFormat::EMPTY }}</span>@endforelse
                @if ($native['has_system_volume_capability'])<x-protection.badge tone="emerald" data-system-capable>system volume: supported</x-protection.badge>@else<x-protection.badge tone="slate" data-system-capable>system volume: not supported by this driver</x-protection.badge>@endif
                @if ($native['has_disk_overlay_capability'])<x-protection.badge tone="emerald">disk overlay: supported</x-protection.badge>@endif
                @if (($native['boot_start'] ?? null) === true)<x-protection.badge tone="sky">boot-start driver</x-protection.badge>@endif
            </dd>
        </div>
    </dl>

    <h4 class="mt-5 text-sm font-semibold text-slate-900">Protected volumes</h4>
    @if (empty($native['volumes']))
        <p class="mt-2 text-sm text-slate-500">The driver has not reported any volume.</p>
    @else
        <div class="mt-2 overflow-x-auto">
            <table class="pr-table min-w-[62rem]">
                <thead><tr><th>Volume</th><th>Driver state</th><th>Mode: this session / next boot</th><th>Control block</th><th>Overlay</th><th>Writes redirected</th><th>Writes failed</th><th>Reads served</th><th>Last error</th></tr></thead>
                <tbody>
                    @foreach ($native['volumes'] as $row)
                        <tr data-native-volume="{{ $row['volume'] }}">
                            <td class="pr-mono text-xs font-semibold">{{ $row['volume'] ?? '?' }}@if ($row['is_system'])<x-protection.badge tone="sky" class="ml-1" data-system-badge>system volume</x-protection.badge>@endif @if ($row['instance_id'])<p class="text-[10px] font-normal text-slate-500" title="{{ $row['instance_id'] }}">{{ \Illuminate\Support\Str::limit($row['instance_id'], 24) }}</p>@endif</td>
                            <td><x-protection.badge :tone="$stateTone($row['driver_state'])">{{ $row['driver_state'] ? str_replace('_', ' ', $row['driver_state']) : 'not reported' }}</x-protection.badge></td>
                            <td data-native-modes>
                                @php $session = $modeLabel($row['session_mode']); $next = $modeLabel($row['next_mode'], $row['thaw_restarts_remaining']); @endphp
                                @if ($session || $next)
                                    <p class="text-xs"><span class="text-slate-500">Now:</span> <span class="font-medium">{{ $session ?? ProtectionFormat::EMPTY }}</span></p>
                                    <p class="text-xs"><span class="text-slate-500">Next boot:</span> <span class="font-medium">{{ $next ?? ProtectionFormat::EMPTY }}</span></p>
                                    @if ($row['thaw_restarts_remaining'] !== null && $row['next_mode'] === 'thawed_restarts')<p class="text-[11px] text-slate-500">Thaw restarts remaining: {{ $row['thaw_restarts_remaining'] }}</p>@endif
                                @else<span class="text-slate-400">{{ ProtectionFormat::EMPTY }}</span>@endif
                            </td>
                            <td data-native-control>
                                @if ($row['control_status'])<x-protection.badge :tone="$controlStatusTone($row['control_status'])">{{ $controlStatusText($row['control_status']) }}</x-protection.badge>@else<span class="text-slate-400">{{ ProtectionFormat::EMPTY }}</span>@endif
                                @if (in_array($row['control_status'], ['fail_safe_default', 'read_error'], true))<p class="mt-1 text-[11px] text-amber-800">The next-boot mode may not be what was set.</p>@endif
                                @if ($row['layout_valid'] === false)<p class="mt-1 text-[11px] font-semibold text-rose-700">Layout invalid</p>@endif
                                @if ($row['pass_through_mb'] !== null)<p class="mt-1 text-[11px] text-slate-500" title="Space the driver passes through to the disk (the persistent area)">Pass-through <span translate="no">{{ ProtectionFormat::megabytes($row['pass_through_mb']) }}</span></p>@endif
                            </td>
                            <td>
                                @if ($row['overlay_type'] || $row['overlay_encrypted'] !== null)
                                    <p class="mb-1 flex flex-wrap gap-1">
                                        @if ($row['overlay_type'])<x-protection.badge><span translate="no">{{ strtoupper($row['overlay_type']) }}</span> overlay</x-protection.badge>@endif
                                        @if ($row['overlay_encrypted'] === true)<x-protection.badge tone="emerald" data-overlay-encrypted>encrypted</x-protection.badge>@endif
                                    </p>
                                @endif
                                @if ($row['overlay_max_mb'] !== null)
                                    <x-protection.bar :percent="$row['overlay_used_percent']" :tone="$overlayTone($row['overlay_status']) === 'slate' ? 'sky' : $overlayTone($row['overlay_status'])" :label="ProtectionFormat::megabytes($row['overlay_used_mb']).' of '.ProtectionFormat::megabytes($row['overlay_max_mb'])" />
                                @endif
                                @if ($row['overlay_status'])<x-protection.badge :tone="$overlayTone($row['overlay_status'])" class="mt-1">{{ $row['overlay_status'] }}</x-protection.badge>@elseif ($row['overlay_max_mb'] === null)<span class="text-slate-400">{{ ProtectionFormat::EMPTY }}</span>@endif
                            </td>
                            <td>{{ $row['writes_redirected'] !== null ? number_format($row['writes_redirected']) : ProtectionFormat::EMPTY }}</td>
                            <td class="{{ ($row['writes_failed'] ?? 0) > 0 ? 'font-semibold text-rose-700' : '' }}">{{ $row['writes_failed'] !== null ? number_format($row['writes_failed']) : ProtectionFormat::EMPTY }}</td>
                            <td>{{ $row['reads_served'] !== null ? number_format($row['reads_served']) : ProtectionFormat::EMPTY }}</td>
                            <td>@if ($row['last_error'])<span class="pr-mono text-xs text-rose-700">{{ $row['last_error'] }}</span>@else<span class="text-slate-400">{{ ProtectionFormat::EMPTY }}</span>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @if ($native['system_volume_wanted'] || $readiness !== null)
        <h4 class="mt-5 text-sm font-semibold text-slate-900">System volume readiness (C:)</h4>
        @if ($readiness === null)
            <p class="mt-2 text-sm text-slate-500">The engine has not reported a readiness checklist.</p>
        @else
            <p class="mt-1 text-xs text-slate-600">The engine refuses to freeze C: while any item below is still in effect in the current session. It changes these itself in a thawed session; a restart is required before they count.</p>
            <ul class="mt-2 space-y-1 text-sm" data-system-readiness>
                @foreach (\App\Services\Protection\ProtectionStatus::READINESS_KEYS as $key)
                    @php $value = $readiness[$key] ?? null; @endphp
                    <li class="flex flex-wrap items-center gap-2" data-readiness="{{ $key }}">
                        <x-protection.badge :tone="$value === false ? 'emerald' : ($value === true ? 'amber' : 'slate')">{{ $value === false ? 'ready' : ($value === true ? 'engine will change' : 'unknown') }}</x-protection.badge>
                        <span>{{ ucfirst(\App\Services\Protection\NativeDriverFacts::readinessLabel($key)) }}@if ($value === true) (still in effect).@elseif ($value === false) : not in effect.@endif</span>
                        @if ($value === true)<span class="text-xs text-slate-500">{{ \App\Services\Protection\NativeDriverFacts::readinessAction($key) }}</span>@endif
                    </li>
                @endforeach
            </ul>
            @if ($native['readiness_problems'] !== [])<p class="mt-2 rounded-lg border border-amber-300 bg-amber-50 p-2 text-xs text-amber-950" data-restart-required>Restart required: after the engine applies these changes, restart the PC (thawed) before freezing C:.</p>@else<p class="mt-2 text-xs text-emerald-800">Every item is ready: C: can be frozen.</p>@endif
        @endif
    @endif

    @if ($native['state_space'] !== null)
        <h4 class="mt-5 text-sm font-semibold text-slate-900">State space</h4>
        <p class="mt-1 text-sm" data-state-space>
            <x-protection.badge :tone="$spaceTone($native['state_space']['status'] ?? null)">{{ $native['state_space']['status'] ?? 'not reported' }}</x-protection.badge>
            @if (($native['state_space']['size_mb'] ?? null) !== null)<span class="ml-1">{{ ProtectionFormat::megabytes($native['state_space']['size_mb']) }}</span>@endif
            <span class="text-xs text-slate-500">The small virtual disk that keeps the engine and agent state while the system volume is frozen.</span>
        </p>
    @endif

    @if ($native['persistent_spaces'] !== [])
        <h4 class="mt-5 text-sm font-semibold text-slate-900">Persistent spaces</h4>
        <div class="mt-2 overflow-x-auto">
            <table class="pr-table min-w-[34rem]" data-native-spaces>
                <thead><tr><th>Label</th><th>Letter</th><th>Host volume</th><th>Size</th><th>Status</th></tr></thead>
                <tbody>
                    @foreach ($native['persistent_spaces'] as $space)
                        <tr>
                            <td>{{ $space['label'] ?? $space['id'] }}@if (($space['kind'] ?? null) === 'state')<x-protection.badge class="ml-1">state</x-protection.badge>@endif</td>
                            <td class="pr-mono text-xs">{{ ! empty($space['drive_letter']) ? $space['drive_letter'] : (($space['hidden'] ?? null) === true ? 'hidden' : ProtectionFormat::EMPTY) }}</td>
                            <td class="pr-mono text-xs">{{ $space['host_volume'] ?? ProtectionFormat::EMPTY }}</td>
                            <td>{{ isset($space['size_mb']) ? ProtectionFormat::megabytes($space['size_mb']) : ProtectionFormat::EMPTY }}</td>
                            <td><x-protection.badge :tone="$spaceTone($space['status'] ?? null)">{{ $space['status'] ?? 'not reported' }}</x-protection.badge></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <p class="pr-hint">One overlay budget is split evenly across the protected volumes, and the contents of the overlay (RAM or disk) are discarded at restart. Creating or deleting a persistent space needs the host volume thawed. A driver state of "protected" is the driver's own report; the device status above is what counts.</p>
</section>
