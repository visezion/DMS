@php
    // $providerFleet: ProtectionOverviewQuery::providerFleet(). Counts come from reports; "protected" uses the effective display status.
    $vhdxFleet = $providerFleet['vhdx'];
    $fleetMax = max(1, collect($providerFleet['providers'])->max('devices') ?? 1);
@endphp
<article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-provider-fleet>
    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Providers</p>
            <h3 class="mt-1 text-lg font-semibold text-slate-900">Devices per protection provider</h3>
        </div>
        <a href="{{ route('admin.protection.devices', ['provider' => 'vhdx']) }}" class="pr-btn pr-btn-secondary pr-btn-sm">DMS Native Protection devices</a>
    </div>
    <ul class="mt-3 space-y-2" data-provider-fleet-list>
        @foreach ($providerFleet['providers'] as $row)
            <li data-provider-row="{{ $row['id'] }}">
                <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                    <span class="flex flex-wrap items-center gap-1.5">
                        <a href="{{ route('admin.protection.devices', ['provider' => $row['id']]) }}" class="font-medium text-slate-800 hover:underline">{{ $row['label'] }}</a>
                        @if ($row['stability'])<x-protection.badge :tone="$row['stability_tone']">{{ \App\Support\Protection\ProtectionProviders::stabilityLabel($row['id']) }}</x-protection.badge>@endif
                    </span>
                    <span class="text-xs text-slate-500"><span class="text-base font-semibold text-slate-900" data-provider-devices>{{ number_format($row['devices']) }}</span> {{ \Illuminate\Support\Str::plural('device', $row['devices']) }} · {{ number_format($row['protected']) }} protected</span>
                </div>
                <x-protection.bar :percent="$row['devices'] / $fleetMax * 100" :tone="$row['id'] === 'vhdx' ? 'amber' : 'sky'" class="mt-1" />
            </li>
        @endforeach
    </ul>
    <h4 class="mt-5 text-sm font-semibold text-slate-800">DMS Native Protection <span class="font-normal">(experimental)</span></h4>
    <dl class="mt-2 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4" data-vhdx-fleet>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Booted from the DMS disk</dt><dd class="text-xl font-semibold" data-vhdx-native-boot>{{ number_format($vhdxFleet['native_boot_devices']) }}</dd><dd class="text-[11px] text-slate-500">native-boot devices</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Low host space</dt><dd class="text-xl font-semibold {{ $vhdxFleet['low_host_space_devices'] > 0 ? 'text-amber-700' : '' }}" data-vhdx-low-space>{{ number_format($vhdxFleet['low_host_space_devices']) }}</dd><dd class="text-[11px] text-slate-500">{{ number_format($vhdxFleet['critical_host_space_devices']) }} critical</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Tamper alerts</dt><dd class="text-xl font-semibold {{ $vhdxFleet['tamper_alert_devices'] > 0 ? 'text-rose-700' : '' }}" data-vhdx-tamper>{{ number_format($vhdxFleet['tamper_alert_devices']) }}</dd><dd class="text-[11px] text-slate-500">boot configuration or baseline</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Not running protected</dt><dd class="text-xl font-semibold {{ ($vhdxFleet['not_active_devices'] + $vhdxFleet['rotation_problem_devices']) > 0 ? 'text-rose-700' : '' }}" data-vhdx-not-active>{{ number_format($vhdxFleet['not_active_devices']) }}</dd><dd class="text-[11px] text-slate-500">{{ number_format($vhdxFleet['rotation_problem_devices']) }} with a rotation problem</dd></div>
    </dl>
    <p class="mt-3 text-[11px] text-slate-500">From each device's last report. The certificate-free provider is experimental and pending validation; BitLocker is not available with it.</p>
</article>
