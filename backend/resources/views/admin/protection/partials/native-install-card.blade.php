{{--
    DMS Native Protection (experimental) on Device Detail: install on a PC without the layout, manage a PC that has it.
    Inputs: $native (NativeInstallFacts::forDevice), $device (identity array with id, hostname), $can (ProtectionAccess flags).
    Every button posts to protection.actions.start (review, approval and audit as for every other action); nothing runs from here directly.
--}}
@php
    use App\Services\Protection\NativeInstallFacts;
    use App\Support\Protection\ProtectionFormat;

    $pre = $native['preflight'];
    $install = $native['install'];
    $layout = $native['layout_present'];
    $engineMissing = $native['engine_installed'] === false;
    $checkLabels = [
        'edition' => 'Windows edition', 'uefi' => 'UEFI boot', 'secure_boot' => 'Secure Boot', 'tpm' => 'TPM', 'bitlocker' => 'BitLocker',
        'ntfs' => 'NTFS system drive', 'host_volume' => 'System drive', 'free_space' => 'Free disk space', 'existing_layout' => 'Existing DMS layout',
        'native_boot' => 'Booted from a virtual disk', 'pending_reboot' => 'Pending restart', 'disk_health' => 'Disk health', 'dynamic_disk' => 'Dynamic disk',
        'domain' => 'Domain membership', 'fast_startup' => 'Fast Startup / hibernation',
        // Ids the engine's `vhdx preflight` sends (engine 0.5.0).
        'elevated' => 'Running with administrator rights', 'firmware' => 'UEFI boot', 'booted_from_vhd' => 'Booted from a virtual disk', 'domain_join' => 'Domain membership',
    ];
    $checkTone = ['pass' => 'emerald', 'warn' => 'amber', 'fail' => 'rose'];
    $checkWord = ['pass' => 'Pass', 'warn' => 'Warning', 'fail' => 'Fail'];
    $stateTone = ['awaiting_approval' => 'amber', 'queued' => 'sky', 'running' => 'sky', 'succeeded' => 'emerald', 'failed' => 'rose', 'expired' => 'amber', 'cancelled' => 'slate', 'rejected' => 'rose'];
    $stateText = [
        'awaiting_approval' => 'Waiting for approval',
        'queued' => 'Approved, waiting for the PC to pick it up',
        'running' => 'Running on the PC',
        'succeeded' => 'Finished',
        'failed' => 'Failed',
        'expired' => 'Expired before the PC picked it up',
        'cancelled' => 'Canceled',
        'rejected' => 'Rejected',
    ];
    $hidden = function (string $op, array $extra = []) use ($device) {
        $html = '<input type="hidden" name="_token" value="'.e(csrf_token()).'">'
            .'<input type="hidden" name="return_to" value="'.e(url()->full()).'#native-protection">'
            .'<input type="hidden" name="device_ids[]" value="'.e($device['id']).'">'
            .'<input type="hidden" name="op" value="'.e($op).'">';
        foreach ($extra as $k => $v) {
            $html .= '<input type="hidden" name="'.e($k).'" value="'.e($v).'">';
        }

        return new \Illuminate\Support\HtmlString($html);
    };
    $poll = $native['active'] || $pre['checking'];
@endphp
<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" id="native-protection" data-native-card data-native-layout="{{ $layout ? '1' : '0' }}"
    @if ($poll) data-native-poll="{{ route('admin.protection.devices.native', ['deviceId' => $device['id']]) }}" @endif>
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">DMS Native Protection</p>
        </div>
        <x-protection.badge tone="amber">experimental</x-protection.badge>
    </div>

    <p class="mt-2 text-xs text-slate-600" data-native-experimental role="note">
        <span class="font-semibold">Experimental: test on a spare lab PC with a full disk backup first.</span>
        Not production-ready. BitLocker must be off. The original Windows stays as the recovery system.
    </p>

    @if (! $layout)
        {{-- Step 1: the read-only check --}}
        <div class="mt-5" data-native-step="check">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h4 class="text-sm font-semibold text-slate-900">Step 1: Check this PC</h4>
                @if ($pre['state'] === 'passed')<x-protection.badge tone="emerald" data-native-preflight-state="passed">ready to install</x-protection.badge>
                @elseif ($pre['state'] === 'stale')<x-protection.badge tone="amber" data-native-preflight-state="stale">check is out of date</x-protection.badge>
                @elseif ($pre['state'] === 'failed')<x-protection.badge tone="rose" data-native-preflight-state="failed">not ready</x-protection.badge>
                @else<x-protection.badge data-native-preflight-state="none">not checked yet</x-protection.badge>@endif
            </div>
            <p class="mt-1 text-sm text-slate-600">A read-only check on the PC: nothing is changed. It looks at the Windows edition, UEFI and Secure Boot, BitLocker, free disk space, disk health and more.</p>

            @if ($engineMissing)
                <p class="mt-3 rounded-lg border border-slate-300 bg-slate-50 p-3 text-sm text-slate-700" data-native-engine-missing>The protection engine is not installed on this PC. Deploy the engine first (Engine &amp; Driver Releases), then check the PC.</p>
            @elseif ($can['operate'])
                <form method="POST" action="{{ route('admin.protection.actions.start') }}" class="mt-3 flex flex-wrap items-center gap-3">
                    {{ $hidden('native_preflight') }}
                    <button type="submit" class="pr-btn pr-btn-primary" data-native-check @disabled($pre['checking'])>{{ $pre['checking'] ? 'Checking...' : ($pre['state'] === 'none' ? 'Check this PC' : 'Check again') }}</button>
                    @if ($pre['checked_at'])<span class="text-xs text-slate-500">last checked <x-protection.time :value="$pre['checked_at']" /></span>@endif
                </form>
            @else
                <p class="mt-3 text-xs text-slate-500">You need the protection.operate permission to run the check.</p>
            @endif
            @if ($pre['checking'])<p class="mt-2 text-sm text-sky-800" data-native-checking aria-live="polite">The check is running on the PC. This page updates by itself.</p>@endif

            @if (! empty($pre['message']) && $pre['state'] !== 'passed')
                <p class="mt-3 rounded-lg border border-rose-300 bg-rose-50 p-3 text-sm text-rose-900" data-native-preflight-message role="alert">{{ $pre['message'] }}</p>
            @endif

            @if (! empty($pre['checks']))
                <div class="mt-3 overflow-x-auto">
                    <table class="pr-table" data-native-checks>
                        <thead><tr><th>Check</th><th>Result</th><th>What it means</th></tr></thead>
                        <tbody>
                            @foreach ($pre['checks'] as $check)
                                <tr data-native-check-row="{{ $check['id'] }}" data-check-status="{{ $check['status'] }}">
                                    <td class="font-medium">{{ $checkLabels[$check['id']] ?? ProtectionFormat::humanize($check['id']) }}</td>
                                    <td><x-protection.badge :tone="$checkTone[$check['status']]">{{ $checkWord[$check['status']] }}</x-protection.badge></td>
                                    <td class="text-sm text-slate-700">{{ $check['detail'] !== '' ? $check['detail'] : '-' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-xs text-slate-500" data-native-estimate>
                    {{ $pre['counts']['pass'] }} passed, {{ $pre['counts']['warn'] }} warning(s), {{ $pre['counts']['fail'] }} failed.
                    @if (! empty($pre['estimate']))
                        Estimate:
                        @if (isset($pre['estimate']['minutes']))about {{ $pre['estimate']['minutes'] }} minutes @endif
                        @if (isset($pre['estimate']['temp_mb']))and <span translate="no">{{ ProtectionFormat::megabytes($pre['estimate']['temp_mb']) }}</span> of temporary disk space @endif
                    @endif
                </p>
            @endif
        </div>

        {{-- Step 2: install --}}
        <div class="mt-6" data-native-step="install">
            <h4 class="text-sm font-semibold text-slate-900">Step 2: Install</h4>
            @if (! empty($native['vpn']))
                <div class="mt-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950" data-native-vpn-warning role="alert">
                    <p class="font-semibold">This PC reaches DMS through a VPN.</p>
                    <p class="mt-0.5">The network adapter that carries the traffic between this PC and DMS looks like a VPN. After each protected restart the PC stays offline in DMS until someone signs in and connects the VPN. DMS cannot manage it while it is offline. Prefer a PC on the lab network, or a VPN that connects before sign-in.</p>
                    <p class="mt-1 text-xs"><span>Adapter:</span> <span class="font-medium" translate="no">{{ $native['vpn']['description'] !== '' ? $native['vpn']['description'] : $native['vpn']['name'] }}</span></p>
                </div>
            @endif
            @if ($can['manage'])
                <div class="mt-2 flex flex-wrap items-start gap-3">
                    <form method="POST" action="{{ route('admin.protection.actions.start') }}">
                        {{ $hidden('native_install', ['mode' => 'convert']) }}
                        <button type="submit" class="pr-btn pr-btn-danger" data-native-install="convert" @disabled(! $native['can_install'])>Install (convert this PC)</button>
                    </form>
                    <form method="POST" action="{{ route('admin.protection.actions.start') }}">
                        {{ $hidden('native_install', ['mode' => 'image']) }}
                        <button type="submit" class="pr-btn pr-btn-secondary" data-native-install="image" @disabled(! $native['can_install'])>Install from image</button>
                    </form>
                </div>
                <p class="mt-2 text-xs text-slate-500" data-native-install-notes>Convert needs free disk space of about 1.7 times the space Windows uses now, because the original Windows is kept as the recovery system: Windows is stored twice. Install from image has not been tested on real hardware yet. Installing can take an hour or more; you can watch the progress here.</p>
                @if (! $native['can_install'] && $native['install_block'] && ! $native['active'])
                    <p class="mt-2 text-sm text-slate-600" data-native-install-block data-block-code="{{ $native['install_block']['code'] }}">{{ $native['install_block']['message'] }}</p>
                @elseif ($native['can_install'])
                    <p class="mt-2 text-xs text-slate-500">You review exactly what happens on the next page. You confirm an install with your own password; it is sent as soon as you confirm.</p>
                @endif
            @else
                <p class="mt-2 text-sm text-slate-600">Installing needs the protection.manage permission and your password.</p>
            @endif
        </div>
    @else
        <div class="mt-5" data-native-step="manage">
            <p class="text-sm text-slate-700">This PC reports a DMS Native Protection layout. The original Windows is kept as the recovery system.</p>
            <div class="mt-3 flex flex-wrap items-start gap-3">
                @if ($can['operate'])
                    <form method="POST" action="{{ route('admin.protection.actions.start') }}">
                        {{ $hidden('native_boot_once') }}
                        <button type="submit" class="pr-btn pr-btn-caution" data-native-boot-once>Recovery boot (once)</button>
                    </form>
                @endif
                @if ($can['manage'])
                    <form method="POST" action="{{ route('admin.protection.actions.start') }}">
                        {{ $hidden('native_uninstall') }}
                        <button type="submit" class="pr-btn pr-btn-danger" data-native-uninstall>Uninstall DMS Native Protection</button>
                    </form>
                @endif
            </div>
            <p class="mt-2 text-xs text-slate-500">Recovery boot starts the original Windows on the next boot only. Uninstall needs a reason and your password; the PC then restarts into the recovery system, which removes the protected disk and returns the PC to its original Windows.</p>
            @foreach (['boot_once' => 'Recovery boot', 'uninstall' => 'Uninstall'] as $key => $label)
                @if ($native[$key])
                    <p class="mt-2 text-sm text-slate-700" data-native-last="{{ $key }}">{{ $label }}: <x-protection.badge :tone="$stateTone[$native[$key]['state']] ?? 'slate'">{{ $stateText[$native[$key]['state']] ?? $native[$key]['state'] }}</x-protection.badge>
                        @if ($native[$key]['error_code']) <span class="pr-mono text-xs">{{ $native[$key]['error_code'] }}</span> {{ ProtectionFormat::errorHint($native[$key]['error_code']) }}@endif
                        @if ($native[$key]['batch_id']) <a href="{{ route('admin.protection.batches.show', ['batchId' => $native[$key]['batch_id']]) }}" class="text-xs underline">details</a>@endif</p>
                @endif
            @endforeach
        </div>
    @endif

    {{-- Install progress and outcome (also shown after the PC became protected, as the record of the install) --}}
    @if ($install)
        @php($tone = $stateTone[$install['state']] ?? 'slate')
        <div class="mt-6 rounded-xl border border-slate-200 bg-slate-50 p-4" data-native-progress data-native-state="{{ $install['state'] }}" data-native-phase-id="{{ $install['phase'] }}" data-native-quiet-flag="{{ ! empty($install['progress_stale']) ? '1' : '0' }}">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h4 class="text-sm font-semibold text-slate-900">Install <span>{{ $install['mode'] === 'image' ? 'from image' : '(convert this PC)' }}</span></h4>
                <x-protection.badge :tone="$tone" data-native-install-state>{{ $stateText[$install['state']] ?? $install['state'] }}</x-protection.badge>
            </div>
            @if ($install['state'] === 'awaiting_approval')
                <p class="mt-2 text-sm text-slate-700">Nothing has been sent to the PC. An admin with the protection.manage permission has to confirm this with their password on the Recovery &amp; Approvals page.
                    @if ($can['recovery'] || $can['manage'])<a href="{{ route('admin.protection.recovery') }}" class="underline">Open approvals</a>@endif</p>
            @endif
            @if (in_array($install['state'], ['running', 'queued', 'succeeded'], true))
                <p class="mt-3 text-sm font-medium text-slate-800" data-native-phase aria-live="polite">{{ $install['state'] === 'queued' ? 'Waiting for the PC to pick the job up' : $install['phase_label'] }}@if ($install['percent'] !== null) <span class="font-normal text-slate-500">{{ $install['percent'] }}%</span>@endif</p>
                <x-protection.bar :percent="$install['percent']" :tone="$install['state'] === 'succeeded' ? 'emerald' : 'sky'" class="mt-2" />
                @if (! empty($install['progress_message']))<p class="mt-1 text-xs text-slate-600" data-native-progress-message>{{ $install['progress_message'] }}</p>@endif
            @endif
            @if ($install['state'] === 'running')
                <div class="mt-2 flex flex-wrap items-start gap-x-6 gap-y-1 text-xs text-slate-600" data-native-timing>
                    <div>@if ($install['progress_at'])<span>Last progress report:</span> <x-protection.time :value="$install['progress_at']" class="inline" />@else<span>No progress report has arrived yet</span>@endif</div>
                    @if ($install['running_for'])<div><span>Running for</span> <span class="font-medium" data-native-running-for>{{ $install['running_for'] }}</span></div>@endif
                </div>
                @if ($install['progress_stale'])
                    <p class="mt-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950" data-native-stale role="alert">
                        No progress has arrived for more than {{ \App\Services\Protection\NativeInstallFacts::PROGRESS_STALE_MINUTES }} minutes. The PC may be busy with a long step, switched off, or offline. Check that it is on and shows as online; if it stays quiet, collect diagnostics with Diagnose this PC.
                    </p>
                @endif
            @endif
            @if ($install['state'] === 'succeeded')
                <p class="mt-3 text-sm text-slate-700" data-native-outcome>The install finished on the PC. @if ($install['restart_scheduled'] === true)The PC is restarting into the protected disk.@elseif ($install['restart_scheduled'] === false)No restart was scheduled: restart the PC to start from the protected disk.@else A restart starts the PC from the protected disk.@endif
                    This page shows the PC as protected after it checks in from the protected Windows.</p>
            @endif
            @if (in_array($install['state'], ['failed', 'expired', 'rejected'], true))
                <p class="mt-3 rounded-lg border border-rose-300 bg-rose-50 p-3 text-sm text-rose-900" data-native-outcome role="alert">
                    <span class="font-semibold">{{ $install['state'] === 'failed' ? 'The install did not finish.' : ucfirst($install['state']).'.' }}</span>
                    @if ($install['error_code']) <span class="pr-mono text-xs">{{ $install['error_code'] }}</span> {{ ProtectionFormat::errorHint($install['error_code']) }}@endif
                    @if ($install['message']) {{ $install['message'] }}@endif
                    @if ($install['state'] === 'failed') Any failure before the protected layout was set up leaves the PC exactly as it was.@endif
                </p>
            @endif
            <p class="mt-2 text-[11px] text-slate-500">
                @if ($install['batch_id'])<a href="{{ route('admin.protection.batches.show', ['batchId' => $install['batch_id']]) }}" class="underline">command details</a> · @endif
                requested <x-protection.time :value="$install['created_at']" class="inline" />@if ($install['finished_at']) · finished <x-protection.time :value="$install['finished_at']" class="inline" />@endif
            </p>
        </div>
    @endif

    @if ($poll)
        <script>
            (function () {
                var card = document.querySelector('[data-native-card]');
                var url = card && card.getAttribute('data-native-poll');
                if (!url || !window.fetch) { return; }
                var wasActive = true;
                var timer = setInterval(function () {
                    fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                        .then(function (r) { return r.ok ? r.json() : null; })
                        .then(function (d) {
                            if (!d) { return; }
                            var active = !!d.active || !!(d.preflight && d.preflight.checking);
                            var phase = card.querySelector('[data-native-phase]');
                            if (phase && d.install && d.install.state === 'running') {
                                phase.firstChild.textContent = d.install.phase_label || '';
                            }
                            var bar = card.querySelector('[data-native-progress] [role=progressbar] > div');
                            if (bar && d.install && d.install.percent !== null && d.install.percent !== undefined) { bar.style.width = d.install.percent + '%'; }
                            var current = card.querySelector('[data-native-progress]');
                            var shown = current ? current.getAttribute('data-native-state') : null;
                            // A changed state (approved, running, finished) or a finished check needs the whole section: reload it.
                            // A new phase or a quiet PC also changes the timing lines and notes: reload the section for those too.
                            var phaseChanged = !!(current && d.install && d.install.state === 'running' && (d.install.phase || '') !== (current.getAttribute('data-native-phase-id') || ''));
                            var staleChanged = !!(current && d.install && d.install.state === 'running' && (d.install.progress_stale ? '1' : '0') !== current.getAttribute('data-native-quiet-flag'));
                            if ((d.install && shown && d.install.state !== shown) || (wasActive && !active) || phaseChanged || staleChanged) {
                                clearInterval(timer);
                                window.location.reload();
                            }
                        })
                        .catch(function () {});
                }, 5000);
            })();
        </script>
    @endif
</section>
