@php
    use App\Support\Protection\ProtectionFormat;

    // $nativeFleet: ProtectionOverviewQuery::nativeFleet(). Counts come from reports; "protected" uses the effective display status.
    $driverMax = max(1, collect($nativeFleet['driver_versions'])->max('count') ?? 1);
@endphp
<article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-native-fleet>
    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Providers</p>
            <h3 class="mt-1 text-lg font-semibold text-slate-900">DMS Kernel Protection (research) and Microsoft UWF</h3>
        </div>
        <a href="{{ route('admin.protection.devices', ['provider' => 'native']) }}" class="pr-btn pr-btn-secondary pr-btn-sm">Kernel Protection devices</a>
    </div>
    <dl class="mt-4 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Protected via native</dt><dd class="text-xl font-semibold" data-native-protected>{{ number_format($nativeFleet['native_protected']) }}</dd><dd class="text-[11px] text-slate-500">of {{ number_format($nativeFleet['native_devices']) }} on native</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Protected via UWF</dt><dd class="text-xl font-semibold" data-uwf-protected>{{ number_format($nativeFleet['uwf_protected']) }}</dd><dd class="text-[11px] text-slate-500">of {{ number_format($nativeFleet['uwf_devices']) }} on UWF</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Protection failed</dt><dd class="text-xl font-semibold {{ $nativeFleet['failed_devices'] > 0 ? 'text-rose-700' : '' }}" data-native-failed>{{ number_format($nativeFleet['failed_devices']) }}</dd><dd class="text-[11px] text-slate-500">devices with a failed volume</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Test signing off</dt><dd class="text-xl font-semibold {{ $nativeFleet['test_signing_off_devices'] > 0 ? 'text-amber-700' : '' }}">{{ number_format($nativeFleet['test_signing_off_devices']) }}</dd><dd class="text-[11px] text-slate-500">driver cannot load</dd></div>
    </dl>
    <dl class="mt-3 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4" data-native-system-fleet>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">System volume protected</dt><dd class="text-xl font-semibold" data-system-protected>{{ number_format($nativeFleet['system_protected_devices'] ?? 0) }}</dd><dd class="text-[11px] text-slate-500">C: frozen via native</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">System volume not ready</dt><dd class="text-xl font-semibold {{ ($nativeFleet['system_not_ready_devices'] ?? 0) > 0 ? 'text-amber-700' : '' }}" data-system-not-ready>{{ number_format($nativeFleet['system_not_ready_devices'] ?? 0) }}</dd><dd class="text-[11px] text-slate-500">readiness checklist open</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Layout moved</dt><dd class="text-xl font-semibold {{ ($nativeFleet['layout_moved_devices'] ?? 0) > 0 ? 'text-rose-700' : '' }}" data-layout-moved>{{ number_format($nativeFleet['layout_moved_devices'] ?? 0) }}</dd><dd class="text-[11px] text-slate-500">volume layout no longer matches</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">State space unavailable</dt><dd class="text-xl font-semibold {{ ($nativeFleet['state_space_unavailable_devices'] ?? 0) > 0 ? 'text-rose-700' : '' }}" data-state-space-unavailable>{{ number_format($nativeFleet['state_space_unavailable_devices'] ?? 0) }}</dd><dd class="text-[11px] text-slate-500">state VHDX did not attach</dd></div>
    </dl>
    <h4 class="mt-4 text-sm font-semibold text-slate-800">Driver versions in the fleet</h4>
    @if (empty($nativeFleet['driver_versions']))
        <p class="mt-2 text-sm text-slate-500">No device reports a native driver version.</p>
    @else
        <ul class="mt-2 space-y-2" data-driver-versions>
            @foreach ($nativeFleet['driver_versions'] as $row)
                <li>
                    <div class="flex items-center justify-between text-sm"><span class="pr-mono text-xs">{{ $row['version'] }}</span><span class="font-semibold">{{ number_format($row['count']) }}</span></div>
                    <x-protection.bar :percent="$row['count'] / $driverMax * 100" tone="sky" />
                </li>
            @endforeach
        </ul>
    @endif
</article>
