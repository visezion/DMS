@php
    use App\Support\Protection\ProtectionFormat;

    // $native: NativeDriverFacts::summarize() of the stored report. Shown only when the device uses or reports the native provider.
    $yesNoUnknown = fn ($value) => $value === null ? 'Not reported' : ($value ? 'Yes' : 'No');
    $stateTone = fn (?string $state) => match ($state) {
        'protected' => 'emerald', 'protection_failed' => 'rose', 'pass_through' => 'slate', 'not_attached' => 'amber', default => 'slate',
    };
    $overlayTone = fn (?string $status) => match ($status) { 'critical', 'exhausted' => 'rose', 'warning' => 'amber', 'normal' => 'sky', default => 'slate' };
    $controlTone = match ($native['control_device'] ?? null) { 'open' => 'emerald', 'absent', 'access_denied', 'error' => 'rose', default => 'slate' };
@endphp
<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-native-driver-card>
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Native kernel driver</p>
            <h3 class="mt-1 text-lg font-semibold text-slate-900">Driver protection of secondary volumes</h3>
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
                <x-protection.badge tone="slate">system volume: not supported</x-protection.badge>
            </dd>
        </div>
    </dl>

    <h4 class="mt-5 text-sm font-semibold text-slate-900">Protected volumes</h4>
    @if (empty($native['volumes']))
        <p class="mt-2 text-sm text-slate-500">The driver has not reported any volume.</p>
    @else
        <div class="mt-2 overflow-x-auto">
            <table class="pr-table min-w-[44rem]">
                <thead><tr><th>Volume</th><th>Driver state</th><th>Overlay</th><th>Writes redirected</th><th>Writes failed</th><th>Reads served</th><th>Last error</th></tr></thead>
                <tbody>
                    @foreach ($native['volumes'] as $row)
                        <tr data-native-volume="{{ $row['volume'] }}">
                            <td class="pr-mono text-xs font-semibold">{{ $row['volume'] ?? '?' }}@if ($row['instance_id'])<p class="text-[10px] font-normal text-slate-500" title="{{ $row['instance_id'] }}">{{ \Illuminate\Support\Str::limit($row['instance_id'], 24) }}</p>@endif</td>
                            <td><x-protection.badge :tone="$stateTone($row['driver_state'])">{{ $row['driver_state'] ? str_replace('_', ' ', $row['driver_state']) : 'not reported' }}</x-protection.badge></td>
                            <td>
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
    <p class="pr-hint">Secondary volumes only, RAM overlay only: one overlay budget is split evenly across the protected volumes, and the contents of the overlay are lost at restart. A driver state of "protected" is the driver's own report; the device status above is what counts.</p>
</section>
