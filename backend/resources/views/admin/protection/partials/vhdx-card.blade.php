@php
    use App\Support\Protection\ProtectionFormat;
    use App\Support\Protection\ProtectionProviders;
    use App\Services\Protection\VhdxProviderFacts;

    // $vhdx: VhdxProviderFacts::summarize() of the stored report. Shown only when the device uses or reports DMS Native Protection (experimental).
    $yesNoUnknown = fn ($value) => $value === null ? 'Not reported' : ($value ? 'Yes' : 'No');
    $hostTone = match ($vhdx['host_status']) { 'critical' => 'rose', 'warning' => 'amber', 'normal' => 'emerald', default => 'slate' };
    $hostBar = match ($vhdx['host_status']) { 'critical' => 'rose', 'warning' => 'amber', 'normal' => 'emerald', default => 'slate' };
    $sessionTone = match ($vhdx['session']) { 'frozen' => 'sky', 'thawed' => 'amber', default => 'slate' };
    $entries = $vhdx['boot_entries'];
    $integrity = $vhdx['integrity'];
    $rotation = $vhdx['rotation'];
    $baseline = $vhdx['baseline'];
    // Position of the warning and critical marks on the meter (the meter spans twice the warning level).
    $scale = max(1, $vhdx['warning_free_mb'] * 2);
    $warnMark = round(min(100, $vhdx['warning_free_mb'] / $scale * 100), 1);
    $critMark = round(min(100, $vhdx['critical_free_mb'] / $scale * 100), 1);
@endphp
<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-vhdx-card>
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">DMS Native Protection (experimental)</p>
            <h3 class="mt-1 text-lg font-semibold text-slate-900">Protection health of this PC</h3>
        </div>
        <p class="flex flex-wrap gap-1">
            <x-protection.badge tone="amber" data-vhdx-stability>experimental</x-protection.badge>
            @if ($vhdx['active'])<x-protection.badge tone="sky">in use</x-protection.badge>@else<x-protection.badge>not in use</x-protection.badge>@endif
        </p>
    </div>

    <p class="mt-2 text-xs text-slate-600" data-vhdx-bitlocker-notice role="note">
        <span class="font-semibold">Experimental, not production-ready.</span> {{ $vhdx['bitlocker_notice'] }}
    </p>

    @foreach ($vhdx['warnings'] as $warning)
        <p class="mt-3 rounded-lg border p-3 text-sm {{ $warning['severity'] === 'critical' ? 'border-rose-300 bg-rose-50 text-rose-900' : 'border-amber-300 bg-amber-50 text-amber-950' }}" data-vhdx-warning="{{ $warning['code'] }}" role="alert">
            <span class="font-semibold">{{ $warning['severity'] === 'critical' ? 'Needs attention.' : 'Warning.' }}</span> {{ $warning['message'] }}
            @if ($hint = ProtectionFormat::errorHint($warning['code']))<span class="mt-1 block text-xs opacity-90">{{ $hint }}</span>@endif
        </p>
    @endforeach

    @if (! $vhdx['has_boot'])
        <p class="mt-4 text-sm text-slate-500" data-vhdx-no-boot>This device has not reported boot facts yet. The facts below appear after the engine's next report.</p>
    @endif

    <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-3" data-vhdx-plain-summary>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Right now</dt><dd class="font-medium">@if ($vhdx['session'] === 'frozen')Protected: changes are erased at restart @elseif ($vhdx['session'] === 'thawed')Unprotected: changes are kept @else Not reported @endif</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Disk space left for protection</dt><dd class="font-medium {{ in_array($vhdx['host_status'], ['warning', 'critical'], true) ? 'text-rose-700' : '' }}">{{ $vhdx['host_free_mb'] !== null ? VhdxProviderFacts::gigabytes($vhdx['host_free_mb']) : ProtectionFormat::EMPTY }}@if ($vhdx['host_status'] === 'critical') (critically low)@elseif ($vhdx['host_status'] === 'warning') (low)@endif</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Next restart starts clean</dt><dd class="font-medium {{ $vhdx['next_child_ready'] === false ? 'text-rose-700' : '' }}">{{ $yesNoUnknown($vhdx['next_child_ready']) }}</dd></div>
    </dl>

    <details class="pr-tech mt-4 rounded-xl border border-slate-200 p-4" data-vhdx-technical>
        <summary class="text-sm font-semibold text-slate-900">Technical details</summary>
    <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2 xl:grid-cols-4">
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Booted from</dt><dd class="font-medium" data-vhdx-booted-from>{{ $vhdx['booted_from'] !== null ? VhdxProviderFacts::locationLabel($vhdx['booted_from']) : ProtectionFormat::EMPTY }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">This session</dt><dd data-vhdx-session>@if ($vhdx['session'])<x-protection.badge :tone="$sessionTone">{{ $vhdx['session'] }}</x-protection.badge>@else<span class="text-slate-400">{{ ProtectionFormat::EMPTY }}</span>@endif</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Next boot</dt><dd class="font-medium" data-vhdx-next-boot>{{ $vhdx['next_boot'] !== null ? VhdxProviderFacts::locationLabel($vhdx['next_boot']) : ProtectionFormat::EMPTY }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Clean child for next boot ready</dt><dd class="font-medium {{ $vhdx['next_child_ready'] === false ? 'text-rose-700' : '' }}" data-vhdx-next-child>{{ $yesNoUnknown($vhdx['next_child_ready']) }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Baseline version</dt><dd class="font-medium" data-vhdx-baseline>@if ($baseline && $baseline['version'] !== null)v{{ $baseline['version'] }}@if ($baseline['size_mb'] !== null) <span class="text-xs font-normal text-slate-500">{{ ProtectionFormat::megabytes($baseline['size_mb']) }}</span>@endif @else {{ ProtectionFormat::EMPTY }} @endif</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Baseline created</dt><dd>@if ($baseline && ! empty($baseline['created_at']))<x-protection.time :value="$baseline['created_at']" />@else<span class="text-slate-400">{{ ProtectionFormat::EMPTY }}</span>@endif</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Child disk used</dt><dd class="font-medium" data-vhdx-child-used>{{ $vhdx['child_used_mb'] !== null ? ProtectionFormat::megabytes($vhdx['child_used_mb']) : ProtectionFormat::EMPTY }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Host volume</dt><dd class="font-medium pr-mono text-xs">{{ $vhdx['host_volume'] ?? ProtectionFormat::EMPTY }}</dd></div>
    </dl>

    <div class="mt-5" data-vhdx-host-space>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h4 class="text-sm font-semibold text-slate-900">Host volume free space</h4>
            <x-protection.badge :tone="$hostTone" data-vhdx-host-status="{{ $vhdx['host_status'] }}">{{ $vhdx['host_status'] === 'unknown' ? 'not reported' : $vhdx['host_status'] }}</x-protection.badge>
        </div>
        <p class="mt-1 text-sm text-slate-700"><span class="font-semibold" data-vhdx-host-free>{{ $vhdx['host_free_mb'] !== null ? VhdxProviderFacts::gigabytes($vhdx['host_free_mb']) : ProtectionFormat::EMPTY }}</span> free
            <span class="text-xs text-slate-500">· warning below <span translate="no">{{ VhdxProviderFacts::gigabytes($vhdx['warning_free_mb']) }}</span> · critical below <span translate="no">{{ VhdxProviderFacts::gigabytes($vhdx['critical_free_mb']) }}</span></span></p>
        <div class="relative mt-2">
            <x-protection.bar :percent="$vhdx['host_free_percent']" :tone="$hostBar" />
            <span class="absolute inset-y-0 w-px bg-amber-600" style="left: {{ $warnMark }}%" title="warning threshold" aria-hidden="true"></span>
            <span class="absolute inset-y-0 w-px bg-rose-600" style="left: {{ $critMark }}%" title="critical threshold" aria-hidden="true"></span>
        </div>
        <p class="mt-1 text-[11px] text-slate-500">When the host volume runs out of space the next restart cannot start from a clean copy. The marks show the warning and critical levels.</p>
    </div>

    <h4 class="mt-5 text-sm font-semibold text-slate-900">Boot entries and integrity</h4>
    <dl class="mt-2 grid gap-3 text-sm sm:grid-cols-2 xl:grid-cols-4">
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Boot entries consistent</dt><dd class="font-medium {{ ($entries['consistent'] ?? null) === false ? 'text-rose-700' : '' }}" data-vhdx-entries-consistent>{{ $yesNoUnknown($entries['consistent'] ?? null) }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Default boot entry</dt><dd class="font-medium">{{ $entries['default'] ?? ProtectionFormat::EMPTY }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Baseline unchanged since freeze</dt><dd class="font-medium {{ ($integrity['baseline_unchanged_since_freeze'] ?? null) === false ? 'text-rose-700' : '' }}" data-vhdx-baseline-unchanged>{{ $yesNoUnknown($integrity['baseline_unchanged_since_freeze'] ?? null) }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Boot configuration as expected</dt><dd class="font-medium {{ ($integrity['boot_configuration_expected'] ?? null) === false ? 'text-rose-700' : '' }}">{{ $yesNoUnknown($integrity['boot_configuration_expected'] ?? null) }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Last child rotation</dt><dd data-vhdx-rotation>@if ($rotation && ! empty($rotation['last_at']))<x-protection.time :value="$rotation['last_at']" />@else<span class="text-slate-400">{{ ProtectionFormat::EMPTY }}</span>@endif</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Rotation took</dt><dd class="font-medium">{{ ($rotation['duration_ms'] ?? null) !== null ? $rotation['duration_ms'].' ms' : ProtectionFormat::EMPTY }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Rotation error</dt><dd class="font-medium pr-mono text-xs {{ ! empty($rotation['error']) ? 'text-rose-700' : '' }}">{{ $rotation['error'] ?? 'none' }}</dd></div>
    </dl>

    <h4 class="mt-5 text-sm font-semibold text-slate-900">Baseline versions kept</h4>
    @if (empty($vhdx['baselines']))
        <p class="mt-2 text-sm text-slate-500">The device has not reported a baseline list.</p>
    @else
        <div class="mt-2 overflow-x-auto">
            <table class="pr-table" data-vhdx-baselines>
                <thead><tr><th>Version</th><th>Created</th><th>Size</th><th></th></tr></thead>
                <tbody>
                    @foreach ($vhdx['baselines'] as $row)
                        <tr>
                            <td class="font-medium">v{{ $row['version'] ?? '?' }}</td>
                            <td>@if (! empty($row['created_at']))<x-protection.time :value="$row['created_at']" />@else<span class="text-slate-400">{{ ProtectionFormat::EMPTY }}</span>@endif</td>
                            <td>{{ $row['size_mb'] !== null ? ProtectionFormat::megabytes($row['size_mb']) : ProtectionFormat::EMPTY }}</td>
                            <td>@if (! empty($row['current']))<x-protection.badge tone="sky">current</x-protection.badge>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    </details>

    <p class="mt-4 text-xs text-slate-500">These are facts from the device's last report. The status of the device stays Protected only while the engine reports its state as protected; nothing on this card changes that. Diagnostics are the first step for any warning above; this page offers no repair action.</p>
</section>
