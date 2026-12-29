{{--
    Device rows as returned by ProtectionDeviceQuery (ProtectionPresenter::deviceRow). Sits inside the page's bulk form.
    Inputs: $devices (paginator), $selectable (bool), $sort, $direction.
--}}
@php
    $selectable = $selectable ?? false;
    $sort = $sort ?? 'hostname';
    $direction = $direction ?? 'asc';
    $sortLink = function (string $column) use ($sort, $direction) {
        $next = $sort === $column && $direction === 'asc' ? 'desc' : 'asc';

        return request()->fullUrlWithQuery(['sort' => $column, 'direction' => $next, 'page' => null]);
    };
    $arrow = fn (string $column) => $sort === $column ? ($direction === 'asc' ? ' ▲' : ' ▼') : '';
@endphp
<label class="mb-2 flex items-center gap-2 text-xs text-slate-600"><input type="checkbox" class="rounded border-slate-300" data-pr-tech-toggle> Show technical columns (mode, protection type, overlay, last report)</label>
<div class="overflow-x-auto pr-device-table" data-pr-device-table>
    <table class="pr-table min-w-[30rem]">
        <thead>
            <tr>
                @if ($selectable)
                    <th class="w-8"><input type="checkbox" data-pr-select-all aria-label="Select all devices on this page" class="rounded border-slate-300"></th>
                @endif
                <th><a href="{{ $sortLink('hostname') }}" class="pr-sort">Device{{ $arrow('hostname') }}</a></th>
                <th><a href="{{ $sortLink('display_status') }}" class="pr-sort">Status{{ $arrow('display_status') }}</a></th>
                <th class="pr-tech-col">Requested mode</th>
                <th class="pr-tech-col"><a href="{{ $sortLink('engine_version') }}" class="pr-sort">Protection type and engine{{ $arrow('engine_version') }}</a></th>
                <th class="pr-tech-col"><a href="{{ $sortLink('overlay_used_percent') }}" class="pr-sort">Overlay{{ $arrow('overlay_used_percent') }}</a></th>
                <th><a href="{{ $sortLink('last_seen_at') }}" class="pr-sort">Last seen{{ $arrow('last_seen_at') }}</a></th>
                <th class="pr-tech-col"><a href="{{ $sortLink('reported_at') }}" class="pr-sort">Last report{{ $arrow('reported_at') }}</a></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($devices as $row)
                @php
                    $engine = $row['engine'];
                    $overlay = $row['overlay'];
                    $overlayTone = match ($overlay['status'] ?? null) {
                        'critical', 'exhausted' => 'rose',
                        'warning' => 'amber',
                        default => 'sky',
                    };
                @endphp
                <tr data-device-row="{{ $row['device_id'] }}">
                    @if ($selectable)
                        <td><input type="checkbox" name="device_ids[]" value="{{ $row['device_id'] }}" data-uwf="{{ ($row['uwf_edition'] ?? false) ? '1' : '0' }}" aria-label="{{ \App\Support\Admin\UiText::t('Select') }} {{ $row['hostname'] }}" class="rounded border-slate-300"></td>
                    @endif
                    <td>
                        <a href="{{ route('admin.protection.devices.show', ['deviceId' => $row['device_id']]) }}" class="font-semibold text-slate-900 hover:underline">{{ $row['hostname'] }}</a>
                        <p class="text-[11px] text-slate-500">{{ trim(($row['os_name'] ?? '').' '.($row['os_version'] ?? '')) ?: 'OS not reported' }}@if ($row['agent_version']) · Agent {{ $row['agent_version'] }}@endif</p>
                    </td>
                    <td>
                        <x-protection.status :status="$row['display_status']" />
                        @if ($row['maintenance_phase'])
                            <p class="mt-1 text-[11px] text-slate-500">phase: {{ $row['maintenance_phase'] }}</p>
                        @endif
                    </td>
                    <td class="pr-tech-col">
                        <span class="text-slate-800">{{ \App\Support\Protection\ProtectionFormat::modeLabel($row['requested_mode'], $row['thaw_restarts_remaining']) }}</span>
                        @if ($row['restart_required'] && $row['display_status'] !== 'offline')
                            <p class="text-[11px] text-amber-700">restart needed to apply</p>
                        @endif
                    </td>
                    <td class="pr-tech-col">
                        @if (! empty($row['provider_summary']))
                            @php $ps = $row['provider_summary']; @endphp
                            <span class="text-xs font-medium text-slate-800" data-provider-name="{{ $ps['id'] }}">{{ $ps['label'] }}</span>
                            @if ($ps['stability'] && $ps['stability'] !== 'production')<x-protection.badge :tone="$ps['stability_tone']">{{ \App\Support\Protection\ProtectionProviders::stabilityLabel($ps['id'] ?? null) ?? $ps['stability'] }}</x-protection.badge>@endif
                            @if (! empty($ps['summary']))
                                <p class="text-[11px] text-slate-500" data-provider-summary>{{ $ps['summary']['text'] }}</p>
                                @foreach (array_slice($ps['summary']['warnings'], 0, 2) as $warning)
                                    <x-protection.badge :tone="$warning['severity'] === 'critical' ? 'rose' : 'amber'" class="mt-1" data-vhdx-warning="{{ $warning['code'] }}">{{ str_replace('_', ' ', $warning['code']) }}</x-protection.badge>
                                @endforeach
                            @endif
                        @else
                            <span class="pr-mono text-xs">{{ $row['active_provider'] ?? 'no provider' }}</span>
                        @endif
                        @if (! empty($row['native_driver']))
                            @php $nd = $row['native_driver']; @endphp
                            <p class="text-[11px] text-slate-500" data-native-summary>driver {{ $nd['driver_version'] ?? 'version unknown' }}@if ($nd['protocol_version'] !== null) · protocol {{ $nd['protocol_version'] }}@endif @if ($nd['test_signing'] === true)· test signing on @elseif ($nd['test_signing'] === false)· test signing off @endif @if ($nd['control_device'] && $nd['control_device'] !== 'open')· control {{ str_replace('_', ' ', $nd['control_device']) }} @endif @if (($nd['attach_failures'] ?? 0) > 0)· {{ $nd['attach_failures'] }} attach failure(s) @endif</p>
                            @foreach (array_slice($nd['warnings'], 0, 2) as $warning)
                                <x-protection.badge :tone="$warning['severity'] === 'critical' ? 'rose' : 'amber'" class="mt-1" data-native-warning="{{ $warning['code'] }}">{{ str_replace('_', ' ', $warning['code']) }}</x-protection.badge>
                            @endforeach
                        @endif
                        <p class="text-[11px] text-slate-500">
                            @if ($engine['installed'] === true)
                                engine {{ $engine['version'] ?? 'version unknown' }}@if ($engine['reachable'] === false) · not reachable @endif
                            @elseif ($engine['installed'] === false)
                                engine not installed
                            @else
                                engine not reported
                            @endif
                        </p>
                    </td>
                    <td class="pr-tech-col">
                        @if ($overlay['used_percent'] !== null)
                            <x-protection.bar :percent="$overlay['used_percent']" :tone="$overlayTone" :label="\App\Support\Protection\ProtectionFormat::megabytes($overlay['used_mb']).' of '.\App\Support\Protection\ProtectionFormat::megabytes($overlay['max_mb'])" />
                            @if (in_array($overlay['status'], ['warning', 'critical', 'exhausted'], true))
                                <x-protection.badge :tone="$overlayTone" class="mt-1">{{ $overlay['status'] }}</x-protection.badge>
                            @endif
                        @else
                            <span class="text-slate-400">{{ \App\Support\Protection\ProtectionFormat::EMPTY }}</span>
                        @endif
                    </td>
                    <td><x-protection.time :value="$row['last_seen_at']" /></td>
                    <td class="pr-tech-col"><x-protection.time :value="$row['reported_at']" /></td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
<style>
    .protection-shell .pr-device-table:not(.show-tech) .pr-tech-col { display: none; }
    .protection-shell .pr-device-table.show-tech table { min-width: 58rem; }
</style>
<script>
    (function () {
        var box = document.currentScript.parentNode.querySelector('[data-pr-tech-toggle]');
        var wrap = document.currentScript.parentNode.querySelector('[data-pr-device-table]');
        if (box && wrap) { box.addEventListener('change', function () { wrap.classList.toggle('show-tech', box.checked); }); }
    })();
</script>
