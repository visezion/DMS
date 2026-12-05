@php
    // $advice: NativeTargetAdvisor::assess() for the targeted devices (review step) or the whole fleet (Volume Management).
    // $scope: 'volume' (provider/volume/overlay form) or 'persistent' (persistent space form).
    // Lines are shown for what the form asks; a script hides the ones the chosen provider/volume/overlay does not touch.
    $total = $advice['total'];
    $noun = fn (int $n) => $n === 1 ? 'device reports' : 'devices report';
@endphp
<div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs text-amber-950" data-native-advice data-advice-scope="{{ $scope }}" role="note">
    <p class="font-semibold">What the targeted devices report</p>
    <ul class="mt-1 list-disc space-y-0.5 pl-5">
        @if ($scope === 'volume')
            <li data-advice-kind="system" @if ($advice['no_system_volume'] === 0 && $advice['system_not_ready'] === 0) class="text-emerald-900" @endif>
                Protecting C: with the native driver needs the <span class="pr-mono">system_volume</span> capability and a ready system.
                <strong data-advice-no-system>{{ number_format($advice['no_system_volume']) }}</strong> of {{ number_format($total) }} {{ $noun($advice['no_system_volume']) }} no <span class="pr-mono">system_volume</span> capability (the engine refuses C: there with <span class="pr-mono">driver_lacks_capability</span>),
                <strong data-advice-not-ready>{{ number_format($advice['system_not_ready']) }}</strong> {{ $advice['system_not_ready'] === 1 ? 'reports' : 'report' }} readiness problems (paging file, hibernation, Fast Startup, System Restore, dump file or defragmentation; <span class="pr-mono">system_volume_not_ready</span>).
                A restart is required after the engine prepares C:.
            </li>
            <li data-advice-kind="disk">
                A disk overlay needs the <span class="pr-mono">disk_overlay</span> capability: <strong data-advice-no-disk>{{ number_format($advice['no_disk_overlay']) }}</strong> of {{ number_format($total) }} {{ $noun($advice['no_disk_overlay']) }} none.
            </li>
        @else
            <li data-advice-kind="persistent">
                Creating or deleting a persistent space changes the volume layout, so the host volume must be thawed (<span class="pr-mono">persistent_space_requires_thawed</span>).
                <strong data-advice-frozen>{{ number_format($advice['frozen_hosts']) }}</strong> of {{ number_format($total) }} {{ $advice['frozen_hosts'] === 1 ? 'device has' : 'devices have' }} a frozen volume right now; thaw {{ $advice['frozen_hosts'] === 1 ? 'it' : 'them' }} first.
            </li>
        @endif
    </ul>
    <p class="mt-1 opacity-80">The server still sends the request: the engine on each device decides and reports the refusal reason.</p>
</div>
@if ($scope === 'volume')
    <script>
        (function () {
            var box = document.querySelector('[data-native-advice][data-advice-scope="volume"]');
            if (!box) { return; }
            var provider = document.getElementById('cv-provider');
            var volume = document.getElementById('cv-volume');
            var type = document.getElementById('cv-type');
            var system = box.querySelector('[data-advice-kind="system"]');
            var disk = box.querySelector('[data-advice-kind="disk"]');
            function refresh() {
                var native = provider && provider.value === 'native';
                var c = volume && /^c:$/i.test(volume.value.trim());
                var isDisk = type && type.value === 'disk';
                if (system) { system.classList.toggle('hidden', !(native && c)); }
                if (disk) { disk.classList.toggle('hidden', !(native && isDisk)); }
                box.classList.toggle('hidden', !native || !(c || isDisk));
            }
            [provider, volume, type].forEach(function (el) { if (el) { el.addEventListener('input', refresh); el.addEventListener('change', refresh); } });
            refresh();
        })();
    </script>
@endif
