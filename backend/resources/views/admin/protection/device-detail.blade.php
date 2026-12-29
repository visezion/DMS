@php
    use App\Services\Protection\ProtectionActionCatalog;
    use App\Support\Protection\PlainStatus;
    use App\Support\Protection\ProtectionFormat;

    $device = $detail['device'];
    $p = $detail['protection'];
    $reported = (bool) ($p['reported'] ?? false);
    $status = $p['display_status'];
    $nativeReady = $reported && $status === 'unsupported' && PlainStatus::nativeReady($p['engine']['installed'] ?? null, $p['providers'] ?? [], $p['active_provider'] ?? null, $p['boot'] ?? null);
    $engineHealth = $reported && $status !== 'offline' ? ($p['engine_health'] ?? null) : null;
    // Nothing protects the PC yet, but its edition has Microsoft UWF (on, or only the Windows feature still off).
    $uwfReady = $reported && $status !== 'offline' && PlainStatus::uwfReady($p['providers'] ?? [], $p['active_provider'] ?? null);
    // No protection type is active at all: Refreeze, maintenance and discard have nothing to act on.
    $noProvider = $reported && empty($p['active_provider']);
    $yesNo = fn ($value) => $value === null ? ProtectionFormat::EMPTY : ($value ? 'Yes' : 'No');
    $onOff = fn ($value) => $value === null ? 'Unknown' : ($value ? 'On' : 'Off');
    $permissionFlags = [
        'protection.operate' => $can['operate'], 'protection.manage' => $can['manage'],
        'protection.recovery' => $can['recovery'], 'protection.releases' => $can['releases'],
    ];
    $canCancel = fn (string $action) => $permissionFlags[ProtectionActionCatalog::permissionMap()[$action] ?? ''] ?? false;
    $why = match ($status) {
        'offline' => 'The device has not checked in within the offline threshold, so the server makes no claim about its protection. The values below are what its last report said.',
        'unknown' => $reported ? 'The engine report does not allow a conclusion about the current session.' : 'No protection report has ever been received from this device. Install the engine, or wait for the agent to report.',
        'unsupported' => $nativeReady
            ? 'Windows Unified Write Filter is not available on this edition, but the engine on this PC can install DMS Native Protection (experimental). It is not installed yet, so the PC is not protected.'
            : 'No provider can protect this device (for example an edition the Windows Unified Write Filter does not support, and no native driver that can load there).',
        'error' => 'The engine or provider reported a failure, or a critical error. See the errors below.',
        'maintenance' => 'A maintenance session is running and the engine confirms the current session is thawed.',
        'pending_restart' => 'The current session differs from what is configured for the next one. A restart is needed to apply the change.',
        'protected' => 'The engine read back and confirmed that every volume configured for protection is protected in the current session.',
        'unprotected' => 'The engine confirmed that protection is not active in the current session.',
        default => '',
    };
    $volumes = $p['volumes'] ?? [];
    $overlay = $p['overlay'] ?? null;
    $overlayPercent = is_array($overlay) && ($overlay['max_size_mb'] ?? 0) > 0 && isset($overlay['used_mb']) ? round($overlay['used_mb'] / $overlay['max_size_mb'] * 100, 1) : null;
    $overlayTone = match ($overlay['status'] ?? null) { 'critical', 'exhausted' => 'rose', 'warning' => 'amber', default => 'sky' };
    $maintenance = $p['maintenance'] ?? null;
    $recovery = $p['recovery_key'] ?? ['available' => false];
    $desired = $p['desired_config'] ?? null;
    $group = PlainStatus::group($status);
    $native = $detail['native'] ?? null;
    $hasLayout = ! empty($native) && ! empty($native['layout_present']);
    $nativeBusy = ! empty($native) && (! empty($native['active']) || ! empty($native['preflight']['checking']));
    $hasPendingCommand = collect($commandHistory->items())->contains(fn ($c) => in_array($c['status'], ['pending_approval', 'queued', 'sent'], true));
    $usesUwf = ($p['active_provider'] ?? null) === 'uwf';
@endphp
<x-protection.page :title="$device['hostname']" description="State and actions for this PC" help="What state this PC is in, and what you can do about it.">
    <x-slot:actions>
        @if ($can['devices_read'])
            <a href="{{ route('admin.devices.show', ['deviceId' => $device['id']]) }}" class="pr-btn pr-btn-secondary">Device page</a>
        @endif
        <a href="{{ route('admin.protection.devices') }}" class="pr-btn pr-btn-secondary">All computers</a>
    </x-slot:actions>

    {{-- Modern view only: the machine bay hero (partials/modern-desk/protection-pc-device); it replaces the title row of the status card below. --}}
    @include('partials.modern-desk.protection-pc-device')

    <section class="pr-status-card" data-tone="{{ $group }}" data-device-status-card data-status-group="{{ $group }}">
        <div class="flex flex-wrap items-start justify-between gap-3" data-pd-classic>
            <div class="min-w-0">
                <p class="flex flex-wrap items-center gap-2"><x-protection.status :status="$status" />
                    <span class="text-xs text-slate-500"><span>{{ $device['online'] ? 'online' : 'offline' }}</span> · last seen <span>{{ ProtectionFormat::ago($device['last_seen_at']) ?? 'never' }}</span></span></p>
                @if ($status === 'offline' && ! empty($detail['recovery_boot_at']))
                    <h3 class="mt-2 text-xl font-semibold text-slate-900" data-status-headline data-recovery-boot-silent>{{ PlainStatus::RECOVERY_BOOT_HEADLINE }}</h3>
                    <p class="mt-1 max-w-3xl text-sm text-slate-600">{{ PlainStatus::RECOVERY_BOOT_NEXT_STEP }}</p>
                @else
                    <h3 class="mt-2 text-xl font-semibold text-slate-900" data-status-headline>{{ PlainStatus::headline($status, $p['requested_mode'] ?? null, $nativeReady, $engineHealth['code'] ?? null) }}</h3>
                    <p class="mt-1 max-w-3xl text-sm text-slate-600">{{ PlainStatus::nextStep($status, $p['requested_mode'] ?? null, $nativeReady, $engineHealth['code'] ?? null, $uwfReady) }}</p>
                @endif
                @if ($status === 'offline' && $reported)
                    <p class="mt-1 text-xs text-slate-500">The last report from this PC said: <span>{{ ProtectionFormat::statusLabel($p['last_reported_display_status'] ?? null) }}</span>. That is not confirmed now.</p>
                @endif
                @if ($why !== '')
                    <details class="mt-2 text-xs text-slate-500"><summary class="cursor-pointer underline">Why does it say this?</summary><p class="mt-1 max-w-3xl">{{ $why }}</p></details>
                @endif
            </div>
            <p class="flex flex-wrap gap-1 text-sm text-slate-600">
                @forelse ($detail['groups'] as $deviceGroup)
                    <a href="{{ route('admin.protection.groups.show', ['groupId' => $deviceGroup['id']]) }}"><x-protection.badge wrap>{{ $deviceGroup['name'] }}</x-protection.badge></a>
                @empty
                    <span class="text-xs text-slate-400">not in any group</span>
                @endforelse
            </p>
        </div>

        @php
            $latestCommand = $commandHistory->currentPage() === 1 ? collect($commandHistory->items())->first() : null;
            $latestDeferral = $latestCommand && ($latestCommand['status'] ?? null) === 'succeeded' ? ProtectionFormat::restartDeferral($latestCommand['result_summary'] ?? null) : null;
            // Engine 0.5.3 reports the pending restart itself; that is current, so it wins over what an older command said.
            $reportWaiting = $reported ? PlainStatus::pendingRestart($p) : null;
            $waitingNote = $reportWaiting ?? $latestDeferral;
        @endphp
        @if ($waitingNote)
            <div class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950" data-status-waiting="{{ $waitingNote['reason'] }}" role="status">
                <p class="font-semibold">{{ $waitingNote['title'] }}</p>
                <p class="mt-0.5"><span>{{ $waitingNote['text'] }}</span> The change applies at the next restart.@if ($reportWaiting === null && $latestCommand) <span>{{ ProtectionFormat::actionLabel($latestCommand['action']) }}</span> is recorded as sent, but the PC is not in its new state yet.@elseif (! empty($reportWaiting['what'])) It is waiting to finish: <span translate="no">{{ str_replace('_', ' ', $reportWaiting['what']) }}</span>.@endif</p>
                @if ($status !== 'offline' && (! empty($p['restart_required']) || $reportWaiting !== null) && ! empty($ops))
                    @include('admin.protection.partials.quick-action', ['op' => 'restart', 'label' => 'Restart now (override)', 'deviceId' => $device['id'], 'class' => 'pr-btn pr-btn-secondary mt-2', 'force' => true])
                @endif
            </div>
        @endif

        @if ($engineHealth)
            <div class="mt-3 rounded-lg border border-rose-300 bg-rose-50 p-3 text-sm text-rose-900" data-engine-health="{{ $engineHealth['code'] }}" role="alert">
                <p class="font-semibold">{{ $engineHealth['message'] }}</p>
                <p class="mt-0.5">{{ $engineHealth['fix'] }}</p>
                @if ($engineHealth['code'] !== 'child_reused')
                <p class="mt-1 text-xs text-rose-800">The PC may still say Protected for the current session. That only means the session is clean now; without the engine the clean disk for the next restart is not prepared.</p>
                @endif
            </div>
        @endif
        @if (! empty($p['engine_service_start']) && $status !== 'offline')
            <div class="mt-3 rounded-lg border p-3 text-sm {{ $p['engine_service_start']['started'] ? 'border-amber-300 bg-amber-50 text-amber-950' : 'border-rose-300 bg-rose-50 text-rose-900' }}" data-engine-service-start="{{ $p['engine_service_start']['started'] ? 'started' : 'failed' }}" role="status">
                <p class="font-semibold">{{ $p['engine_service_start']['message'] }}</p>
                @if ($p['engine_service_start']['detail'])<p class="mt-0.5 text-xs" translate="no">{{ $p['engine_service_start']['detail'] }}</p>@endif
            </div>
        @endif

        @if (! $reported)
            <p class="mt-3 text-sm text-slate-600">No protection report yet. The agent has not sent a protection report. The status stays Unknown until it does.</p>
        @endif

        @if (! empty($ops))
            @php
                $primary = match ($status) {
                    'protected' => ['maintenance_now', 'Start maintenance'],
                    'maintenance' => ['freeze_now', 'Refreeze (restarts the PC)'],
                    'unprotected' => $noProvider ? ['status', 'Refresh status'] : ['freeze_now', 'Refreeze (restarts the PC)'],
                    'pending_restart' => ['restart', 'Restart the PC'],
                    default => ['status', 'Refresh status'],
                };
                $secondary = match ($status) {
                    'protected' => [['restart', 'Restart'], ['status', 'Refresh status']],
                    'maintenance' => [['maintenance_cancel', 'Cancel maintenance'], ['discard_maintenance', 'Discard maintenance changes'], ['restart', 'Restart']],
                    'unprotected' => $noProvider ? [['diagnostics', 'Collect diagnostics']] : [['maintenance_now', 'Start maintenance'], ['discard_maintenance', 'Discard changes'], ['restart', 'Restart']],
                    'pending_restart' => [['status', 'Refresh status']],
                    'offline' => [['wake_on_lan', 'Wake up']],
                    default => [['diagnostics', 'Collect diagnostics']],
                };
            @endphp
            <div class="mt-4 flex flex-wrap items-center gap-2" data-quick-actions>
                @include('admin.protection.partials.quick-action', ['op' => $primary[0], 'label' => $primary[1], 'deviceId' => $device['id'], 'class' => 'pr-btn pr-btn-primary'])
                @foreach ($secondary as $action)
                    @include('admin.protection.partials.quick-action', ['op' => $action[0], 'label' => $action[1], 'deviceId' => $device['id'], 'class' => 'pr-btn pr-btn-secondary'])
                @endforeach
                @if ($can['recovery'])
                    <a href="#recovery" class="pr-btn pr-btn-secondary" onclick="var d=document.getElementById('recovery'); if (d) { d.open = true; }">Give a recovery code</a>
                @endif
                @if (! $hasLayout && ! empty($native) && ! $usesUwf)
                    <a href="#native-protection" class="pr-btn pr-btn-secondary" onclick="var d=document.getElementById('native-wrap'); if (d) { d.open = true; }">Install protection</a>
                @endif
                <a href="#more-actions" class="text-sm text-slate-600 underline" onclick="var d=document.getElementById('more-actions'); if (d) { d.open = true; }">More actions</a>
            </div>
        @endif
    </section>

    @if (! empty($p['errors']))
        <section class="rounded-2xl border border-rose-200 bg-rose-50 p-5 shadow-sm" data-report-errors>
            <h3 class="font-semibold text-rose-900">What the PC reported as wrong</h3>
            <ul class="mt-2 space-y-1 text-sm text-rose-900">
                @foreach ($p['errors'] as $error)
                    <li><x-protection.badge tone="rose" class="pr-mono">{{ $error['code'] ?? 'error' }}</x-protection.badge> <span class="text-xs uppercase text-rose-700">{{ $error['severity'] ?? '' }}</span> {{ $error['message'] ?? '' }}@if (ProtectionFormat::errorHint($error['code'] ?? null))<span class="block text-xs text-rose-700">{{ ProtectionFormat::errorHint($error['code'] ?? null) }}</span>@endif</li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($uwfReady)
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-uwf-ready>
            <h3 class="font-semibold text-slate-900">Protect this PC with Microsoft UWF</h3>
            <p class="mt-1 text-sm text-slate-600"><span>This PC's Windows edition includes the Unified Write Filter, so it can be frozen without DMS Native Protection and without the extra disk space that needs.</span> <span>Assign the policy "Microsoft UWF: Freeze C:" to this PC or to its group.</span> <span>If the UWF feature is not turned on yet, the policy turns it on first and the PC restarts.</span> <span>To do it once, without a policy, use "Set up UWF now"; the actions list also has UWF freeze and unfreeze.</span></p>
            <div class="mt-3 flex flex-wrap items-center gap-2">
                @include('admin.protection.partials.quick-action', ['op' => 'uwf_setup', 'label' => 'Set up UWF now', 'deviceId' => $device['id'], 'class' => 'pr-btn pr-btn-primary'])
                <a href="{{ route('admin.protection.policies') }}" class="pr-btn pr-btn-secondary">Open protection policies</a>
            </div>
        </section>
    @endif

    @if ($reported && ! empty($p['vhdx']) && ($p['vhdx']['active'] || ($p['vhdx']['present'] && ! $usesUwf)))
        @include('admin.protection.partials.vhdx-card', ['vhdx' => $p['vhdx']])
    @endif

    @if (! empty($native))
        <details class="pr-tech rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" id="native-wrap" @if ((! $hasLayout && ! $usesUwf && ! $uwfReady) || $nativeBusy) open @endif>
            <summary class="font-semibold text-slate-900">{{ $hasLayout ? 'Manage DMS Native Protection on this PC' : 'Install DMS Native Protection on this PC' }}</summary>
            <div class="mt-3">
                @include('admin.protection.partials.native-install-card', ['native' => $native])
            </div>
        </details>
    @endif

    @if (! empty($ops))
        <details class="pr-tech rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" id="more-actions" data-more-actions>
            <summary class="font-semibold text-slate-900">More actions for this PC</summary>
            <p class="mt-3 text-sm text-slate-600">Everything else you can do, including actions that turn protection off, uninstall software or need your password. Each one shows a review page first.</p>
            <form method="POST" action="{{ route('admin.protection.actions.start') }}" id="device-actions" class="mt-3">
                @include('admin.protection.partials.action-bar', ['formId' => 'device-actions', 'fixedDevice' => $device['id'],
                    'hideGroups' => \App\Support\Protection\UwfBaseline::editionSupports($p['active_provider'] ?? null, $p['providers'] ?? null) ? [] : ['uwf']])
            </form>
        </details>
    @endif
    @if ($can['recovery'])
        <details class="pr-tech rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" id="recovery" data-recovery-card>
            <summary class="font-semibold text-slate-900">Give a recovery code to someone at this PC</summary>
            <p class="mt-1 text-sm text-slate-600">The person at the PC reads you the 9-digit number shown on its screen; you give them back the 10-digit code. A code works once.</p>
            @if ($recovery['available'])
                <form method="POST" action="{{ route('admin.protection.recovery.respond') }}" class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-[1fr,1.4fr,2fr,auto]" autocomplete="off" onsubmit="return confirm('Get a recovery response for 1 device? The 10-digit response is shown once and cannot be shown again.');">
                    @csrf
                    <input type="hidden" name="device_id" value="{{ $device['id'] }}">
                    <div>
                        <label for="rc-challenge" class="pr-label">9-digit number from the PC screen</label>
                        <input id="rc-challenge" name="challenge" type="text" inputmode="numeric" autocomplete="off" maxlength="16" placeholder="123-456-789" class="pr-field pr-mono" required>
                    </div>
                    <div>
                        <label for="rc-purpose" class="pr-label">What is it for?</label>
                        <select id="rc-purpose" name="purpose" class="pr-field">
                            @foreach (\App\Http\Controllers\Web\Protection\ProtectionRecoveryController::PURPOSE_LABELS as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="rc-reason" class="pr-label">Reason (required, saved in the audit log)</label>
                        <input id="rc-reason" name="reason" type="text" maxlength="500" minlength="5" class="pr-field" required>
                    </div>
                    <div class="flex items-end"><button type="submit" class="pr-btn pr-btn-primary">Get the code</button></div>
                </form>
                @if ($refusedRecoveryKeyId)
                <details class="mt-4 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950" data-forget-recovery-key @if ($errors->forgetKey->any()) open @endif>
                    <summary class="cursor-pointer font-medium">The device offered a different recovery key <span class="pr-mono text-xs" translate="no">({{ $refusedRecoveryKeyId }})</span>, which the server refused because the request was not signed</summary>
                    <p class="mt-2">This happens after the engine was reinstalled with its data removed on a device that does not sign its requests, but a forged check-in looks the same. Forget the stored key <span class="pr-mono text-xs">{{ $recovery['key_id'] }}</span> only when you know the reinstall was yours. The next key the device delivers is then stored; until it arrives no code can be produced.</p>
                    <form method="POST" action="{{ route('admin.protection.devices.recovery-key.forget', $device['id']) }}" class="mt-3 flex flex-wrap items-end gap-3" onsubmit="return confirm('Forget the stored recovery key of this device? No code can be produced until the engine delivers its next key.');">
                        @csrf
                        <div class="min-w-[16rem] flex-1">
                            <label for="fk-reason" class="pr-label">Reason (required, kept in the audit log)</label>
                            <input id="fk-reason" name="reason" type="text" maxlength="500" minlength="5" class="pr-field" required>
                            @error('reason', 'forgetKey')<p class="pr-error">{{ $message }}</p>@enderror
                        </div>
                        <button type="submit" class="pr-btn pr-btn-danger">Forget stored key</button>
                    </form>
                </details>
                @endif
            @else
                <p class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">No recovery key is stored for this device, so no code can be produced. The engine delivers its key with its first protection report after it is installed.</p>
            @endif
        </details>
    @endif

    <h3 class="pt-2 text-sm font-semibold uppercase tracking-[0.18em] text-slate-500">Technical details</h3>
    <p class="-mt-3 text-xs text-slate-500">For IT staff. Nothing here is needed for everyday use.</p>

    @if ($reported)
        <details class="pr-tech rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-tech="status">
            <summary class="font-semibold text-slate-900">Status details from the last report</summary>
            <div class="mt-3">
            <dl class="mt-5 grid gap-3 text-sm sm:grid-cols-2 xl:grid-cols-4">
                <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Requested mode</dt><dd class="font-medium">{{ ProtectionFormat::modeLabel($p['requested_mode'], $p['thaw_restarts_remaining']) }}</dd></div>
                <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Engine state in last report</dt><dd class="font-medium"><code class="pr-mono text-xs">{{ $p['effective_state'] ?? 'not reported' }}</code></dd></div>
                <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Restart needed</dt><dd class="font-medium">{{ $yesNo($p['restart_required']) }}</dd></div>
                <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Pending for next boot</dt><dd class="font-medium">@if (! empty($p['pending'])){{ ProtectionFormat::modeLabel($p['pending']['mode'] ?? null) }}@if (! empty($p['pending']['reason'])) <span class="text-xs font-normal text-slate-500">({{ $p['pending']['reason'] }})</span>@endif @else {{ ProtectionFormat::EMPTY }} @endif</dd></div>
                <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Provider</dt><dd class="font-medium text-xs">{{ ($p['active_provider'] ?? null) ? $p['provider_label'] : 'none active' }}@if (! empty($p['provider_stability']) && $p['provider_stability'] !== 'production') <x-protection.badge :tone="\App\Support\Protection\ProtectionProviders::stabilityTone($p['active_provider'])">{{ $p['provider_stability'] }}</x-protection.badge>@endif<span class="block pr-mono text-[11px] font-normal text-slate-500">{{ $p['active_provider'] ?? '' }}</span></dd></div>
                <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Can be protected</dt><dd class="font-medium">{{ $yesNo($p['protection_capable']) }}</dd></div>
                <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Source</dt><dd class="font-medium">{{ $p['source'] ?? ProtectionFormat::EMPTY }}@if ($p['last_report_channel']) <span class="text-xs font-normal text-slate-500">via <span translate="no">{{ $p['last_report_channel'] }}</span></span>@endif</dd></div>
                <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Report revision</dt><dd class="font-medium">{{ $p['state_revision'] ?? ProtectionFormat::EMPTY }}</dd></div>
                <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Collected on the device</dt><dd><x-protection.time :value="$p['collected_at']" /></dd></div>
                <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Received by the server</dt><dd><x-protection.time :value="$p['reported_at']" /></dd></div>
            </dl>
            </div>
        </details>
    @endif

    <details class="pr-tech rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-tech="engine">
        <summary class="font-semibold text-slate-900">Protection engine and types</summary>
        <div class="mt-3">
            @if (! $reported)
                <x-protection.empty title="Nothing reported" class="mt-3" />
            @else
                @php $engine = $p['engine']; @endphp
                <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
                    <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Installed</dt><dd class="font-medium">{{ $yesNo($engine['installed']) }}</dd></div>
                    <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Reachable</dt><dd class="font-medium">{{ $yesNo($engine['reachable']) }}</dd></div>
                    <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Version</dt><dd class="font-medium pr-mono text-xs">{{ $engine['version'] ?? ProtectionFormat::EMPTY }}</dd></div>
                    <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Mode of operation</dt><dd class="font-medium">{{ $engine['operating_mode'] ?? ProtectionFormat::EMPTY }}</dd></div>
                </dl>
                <div class="mt-4 overflow-x-auto">
                    <table class="pr-table min-w-[26rem]">
                        <thead><tr><th>Provider</th><th>Available</th><th>Reason</th></tr></thead>
                        <tbody>
                            @forelse (collect($p['providers'])->filter(fn ($provider) => ($provider['id'] ?? null) !== 'uwf' || $usesUwf)->all() as $provider)
                                <tr>
                                    <td class="pr-mono text-xs">{{ $provider['id'] ?? '?' }}@if (($provider['id'] ?? null) === $p['active_provider']) <x-protection.badge tone="sky">active</x-protection.badge>@endif</td>
                                    <td>{{ $yesNo($provider['available'] ?? null) }}</td>
                                    <td>{{ $provider['reason'] ?? ProtectionFormat::EMPTY }}
                                        @if (! empty($provider['details']))
                                            <details class="mt-1"><summary class="pr-summary text-[11px] text-slate-500 underline">details</summary><pre class="pr-code mt-1">{{ ProtectionFormat::json($provider['details']) }}</pre></details>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="text-slate-400">No providers reported.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </details>
    <details class="pr-tech rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <summary class="font-semibold text-slate-900">Windows compatibility</summary>
        <div class="mt-3">
            @php $compat = $p['compatibility'] ?? null; @endphp
            @if (empty($compat))
                <x-protection.empty title="No compatibility data reported" class="mt-3" />
            @else
                <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
                    @foreach ($compat as $key => $value)
                        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">{{ str_replace('_', ' ', $key) }}</dt>
                            <dd class="font-medium">@if (is_bool($value)){{ $value ? 'Yes' : 'No' }}@elseif (is_array($value))<span class="pr-mono text-xs">{{ json_encode($value, JSON_UNESCAPED_SLASHES) }}</span>@else{{ $value ?? ProtectionFormat::EMPTY }}@endif</dd></div>
                    @endforeach
                </dl>
            @endif
        </div>
    </details>
    <details class="pr-tech rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <summary class="font-semibold text-slate-900">Drives and overlay</summary>
        <div class="mt-3">
            <p class="mt-1 text-xs text-slate-500">Restore-on-restart as the engine last reported it, for the current session and for the next restart.@if ($status === 'offline') This device is offline, so these are the values of its last report and are not confirmed now.@endif</p>
            @if (empty($volumes))
                <x-protection.empty title="No volumes reported" class="mt-3" />
            @else
                <div class="mt-3 overflow-x-auto">
                    <table class="pr-table min-w-[34rem]">
                        <thead><tr><th>Volume</th><th>Now</th><th>Next restart</th><th>File system</th><th>Size</th><th>Free</th></tr></thead>
                        <tbody>
                            @foreach ($volumes as $volume)
                                <tr>
                                    <td class="pr-mono text-xs font-semibold">{{ $volume['volume'] ?? '?' }}</td>
                                    <td>{{ $onOff($volume['protected_current'] ?? null) }}</td>
                                    <td>{{ $onOff($volume['protected_next'] ?? null) }}@if (isset($volume['protected_current'], $volume['protected_next']) && $volume['protected_current'] !== $volume['protected_next']) <x-protection.badge tone="amber">changes at restart</x-protection.badge>@endif</td>
                                    <td>{{ $volume['filesystem'] ?? ProtectionFormat::EMPTY }}</td>
                                    <td>{{ ProtectionFormat::bytes($volume['size_bytes'] ?? null) }}</td>
                                    <td>{{ ProtectionFormat::bytes($volume['free_bytes'] ?? null) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <h4 class="mt-5 text-sm font-semibold text-slate-900">Overlay</h4>
            @if (empty($overlay))
                <x-protection.empty title="No overlay reported" class="mt-3" />
            @else
                <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
                    <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Type</dt><dd class="font-medium">{{ $overlay['type'] ?? ProtectionFormat::EMPTY }}</dd></div>
                    <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">State</dt><dd><x-protection.badge :tone="$overlayTone">{{ $overlay['status'] ?? 'unknown' }}</x-protection.badge></dd></div>
                    <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Warning at</dt><dd class="font-medium">{{ ProtectionFormat::megabytes($overlay['warning_threshold_mb'] ?? null) }}</dd></div>
                    <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Critical at</dt><dd class="font-medium">{{ ProtectionFormat::megabytes($overlay['critical_threshold_mb'] ?? null) }}</dd></div>
                </dl>
                <x-protection.bar class="mt-3" :percent="$overlayPercent" :tone="$overlayTone" :label="ProtectionFormat::megabytes($overlay['used_mb'] ?? null).' used of '.ProtectionFormat::megabytes($overlay['max_size_mb'] ?? null)" />
            @endif
        </div>
    </details>
    <details class="pr-tech rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <summary class="font-semibold text-slate-900">Exclusions, configuration and recovery key</summary>
        <div class="mt-3">
            @php
                $files = $p['exclusions']['files'] ?? [];
                $registry = $p['exclusions']['registry'] ?? [];
                $spaces = $p['persistent_spaces'] ?? [];
            @endphp
            <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-3">
                <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">File exclusions</dt><dd class="font-medium">{{ count($files) }}</dd></div>
                <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Registry exclusions</dt><dd class="font-medium">{{ count($registry) }}</dd></div>
                <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Persistent spaces</dt><dd class="font-medium">{{ count($spaces) }}</dd></div>
            </dl>
            @if ($files !== [] || $registry !== [])
                <details class="mt-3"><summary class="pr-summary text-xs text-slate-500 underline">Show exclusions</summary>
                    <pre class="pr-code mt-2">{{ implode("\n", array_merge($files, $registry)) }}</pre></details>
            @endif
            @foreach ($spaces as $space)
                <p class="mt-2 text-sm">{{ $space['label'] ?? 'Space' }} <span class="pr-mono text-xs">{{ $space['drive_letter'] ?? '' }}</span> <x-protection.badge>{{ $space['status'] ?? 'unknown' }}</x-protection.badge></p>
            @endforeach
            <hr class="my-4 border-slate-200">
            <dl class="mt-3 space-y-3 text-sm">
                <div>
                    <dt class="text-[11px] uppercase tracking-wide text-slate-500">Last applied protection policy</dt>
                    <dd>
                        @if (! empty($desired))
                            @if ($appliedPolicy)
                                @if ($can['policies_read'])<a href="{{ route('admin.policies.show', ['policyId' => $appliedPolicy['policy_id']]) }}" class="font-medium underline">{{ $appliedPolicy['policy_name'] }}</a>@else<span class="font-medium">{{ $appliedPolicy['policy_name'] }}</span>@endif
                                <span class="text-xs text-slate-500">version {{ $appliedPolicy['version_number'] }}</span>
                            @else
                                <span class="pr-mono text-xs">{{ $desired['policy_version_id'] ?? 'unknown version' }}</span>
                            @endif
                            <x-protection.badge :tone="($desired['status'] ?? null) === 'success' ? 'emerald' : 'amber'">{{ $desired['status'] ?? 'unknown' }}</x-protection.badge>
                            <p class="text-xs text-slate-500">applied <x-protection.time :value="$desired['applied_at'] ?? null" :relative="false" class="inline" />@if (! empty($desired['config_sha256'])) · config <span translate="no">{{ ProtectionFormat::shortHash($desired['config_sha256']) }}</span>@endif</p>
                        @else
                            <span class="text-slate-400">No protection policy has been applied to this device.</span>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-[11px] uppercase tracking-wide text-slate-500">Recovery key</dt>
                    <dd>
                        @if ($recovery['available'])
                            Stored. Key id <span class="pr-mono text-xs">{{ $recovery['key_id'] }}</span>, received <x-protection.time :value="$recovery['received_at'] ?? null" :relative="false" class="inline" />.
                        @else
                            <span class="text-amber-700">Not stored.</span> Recovery codes cannot be produced for this device.
                        @endif
                    </dd>
                </div>
            </dl>
        </div>
    </details>
    @if ($reported && ! empty($p['native_driver']) && ($p['native_driver']['present'] || $p['native_driver']['active']))
        <details class="pr-tech rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <summary class="font-semibold text-slate-900">Kernel driver (research)</summary>
            <div class="mt-3">
                @include('admin.protection.partials.native-driver', ['native' => $p['native_driver']])
            </div>
        </details>
    @endif

    @if (! empty($maintenance) || ! empty($detail['maintenance_executions']))
    <details class="pr-tech rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <summary class="font-semibold text-slate-900">Maintenance sessions</summary>
        <div class="mt-3">
            @if (! empty($maintenance))
                <div class="mt-3 rounded-xl border border-sky-200 bg-sky-50 p-3 text-sm text-sky-950" data-active-maintenance>
                    <p class="font-semibold">A maintenance session is reported: phase <span class="pr-mono">{{ $maintenance['phase'] ?? 'unknown' }}</span></p>
                    <p class="text-xs">started <x-protection.time :value="$maintenance['started_at'] ?? null" :relative="false" class="inline" /> · deadline <x-protection.time :value="$maintenance['deadline_at'] ?? null" :relative="false" class="inline" /> · tasks {{ $maintenance['tasks_completed'] ?? 0 }}/{{ $maintenance['tasks_total'] ?? 0 }}@if (! empty($maintenance['last_error'])) · last error <span translate="no">{{ $maintenance['last_error'] }}</span>@endif</p>
                    <p class="mt-1 text-xs">The engine owns the deadline: when it passes, the previous mode is re-requested for the next boot even if this server is unreachable.</p>
                </div>
            @endif
            @if (! empty($detail['maintenance_executions']))
                <div class="mt-3 overflow-x-auto">
                    <table class="pr-table min-w-[36rem]">
                        <thead><tr><th>Window</th><th>Schedule</th><th>Status</th><th>Outcome</th></tr></thead>
                        <tbody>
                            @foreach ($detail['maintenance_executions'] as $execution)
                                <tr>
                                    <td><x-protection.time :value="$execution['window_start']" :relative="false" /></td>
                                    <td>@if ($execution['schedule_id'])<a href="{{ route('admin.protection.schedules.show', ['scheduleId' => $execution['schedule_id']]) }}" class="hover:underline">{{ $execution['schedule_name'] ?? 'Schedule' }}</a>@else <span class="text-slate-500">started by an operator</span>@endif</td>
                                    <td><x-protection.badge :tone="ProtectionFormat::executionTone($execution['status'])">{{ $execution['status'] }}</x-protection.badge>@if ($execution['phase'])<span class="ml-1 text-[11px] text-slate-500">{{ $execution['phase'] }}</span>@endif</td>
                                    <td class="text-xs text-slate-600">{{ ProtectionFormat::maintenanceOutcome($execution['outcome']) ?? ($execution['outcome'] ?? ProtectionFormat::EMPTY) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </details>
    @endif
    <details class="pr-tech rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <summary class="font-semibold text-slate-900">Recent events</summary>
        <div class="mt-3">
            <a href="{{ route('admin.protection.events', ['device_id' => $device['id']]) }}" class="pr-btn pr-btn-secondary pr-btn-sm">All events for this device</a>
        </div>
        @if (empty($detail['events']))
            <x-protection.empty title="No events for this device yet" class="mt-3" />
        @else
            <div class="mt-3 overflow-x-auto">
                <table class="pr-table min-w-[40rem]">
                    <thead><tr><th>When</th><th>Severity</th><th>Event</th><th>Source</th></tr></thead>
                    <tbody>
                        @foreach ($detail['events'] as $event)
                            <tr>
                                <td><x-protection.time :value="$event['occurred_at']" /></td>
                                <td><x-protection.severity :severity="$event['severity']" /></td>
                                <td><span class="text-xs font-medium" title="{{ $event['type'] }}">{{ ProtectionFormat::eventTypeLabel($event['type']) }}</span>@if ($event['message'])<p class="text-xs text-slate-600">{{ $event['message'] }}</p>@endif
                                    @if (! empty($event['details']))<details class="mt-1"><summary class="pr-summary text-[11px] text-slate-500 underline">details</summary><pre class="pr-code mt-1">{{ ProtectionFormat::json($event['details']) }}</pre></details>@endif</td>
                                <td class="text-xs text-slate-500">{{ $event['source'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        </div>
    </details>
    <details class="pr-tech rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" id="commands" @if ($hasPendingCommand) open @endif>
        <summary class="font-semibold text-slate-900">Command history</summary>
        <div class="mt-3">
        @if ($commandHistory->total() === 0)
            <x-protection.empty title="No commands have been sent to this device" class="mt-3" />
        @else
            <div class="mt-3 overflow-x-auto">
                <table class="pr-table min-w-[48rem]">
                    <thead><tr><th>Created</th><th>Command</th><th>Status</th><th>Requested by</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($commandHistory as $command)
                            @php
                                $message = data_get($command['result_summary'], 'message');
                                $cancellable = in_array($command['status'], ['pending_approval', 'queued', 'sent'], true) && $canCancel($command['action']);
                            @endphp
                            <tr data-command-row="{{ $command['id'] }}">
                                <td><x-protection.time :value="$command['created_at']" /></td>
                                <td>{{ ProtectionFormat::actionLabel($command['action']) }}<p class="text-[11px] text-slate-500">{{ ProtectionFormat::paramSummary($command['action'], $command['params']) }}</p>@if ($command['reason'])<p class="text-[11px] italic text-slate-500">"{{ $command['reason'] }}"</p>@endif</td>
                                <td>
                                    <x-protection.command-badge :command="$command" />
                                    @if ($command['error_code'])<p class="mt-1 text-[11px] text-slate-600"><span class="pr-mono">{{ $command['error_code'] }}</span> {{ ProtectionFormat::errorHint($command['error_code']) }}</p>@endif
                                    @if (data_get($command['result_summary'], 'reason'))<p class="text-[11px] text-slate-600"><span class="pr-mono">{{ data_get($command['result_summary'], 'reason') }}</span> {{ ProtectionFormat::reasonHint(data_get($command['result_summary'], 'reason')) }}</p>@endif
                                    @if ($message)<p class="text-[11px] text-slate-500">{{ $message }}</p>@endif
                                    @include('admin.protection.partials.restart-notice', ['summary' => $command['result_summary'], 'offerRestart' => $loop->first && $commandHistory->currentPage() === 1 && ! empty($p['restart_required']), 'deviceId' => $device['id']])
                                    @if ($command['finished_at'])<p class="text-[11px] text-slate-400">finished <span translate="no">{{ ProtectionFormat::dateTime($command['finished_at']) }}</span></p>@endif
                                </td>
                                <td class="text-xs text-slate-600">{{ $command['requested_by'] ? ($users[$command['requested_by']] ?? 'User '.$command['requested_by']) : ucfirst($command['origin']) }}<p class="text-[11px] text-slate-400">{{ $command['origin'] }}@if ($command['batch_id']) · <a href="{{ route('admin.protection.batches.show', ['batchId' => $command['batch_id']]) }}" class="underline">batch</a>@endif</p></td>
                                <td>
                                    @if ($cancellable)
                                        <form method="POST" action="{{ route('admin.protection.commands.cancel', ['commandId' => $command['id']]) }}" onsubmit="return confirm('Cancel this command? A command the device already received may still run.');">
                                            @csrf
                                            <button class="pr-btn pr-btn-secondary pr-btn-sm">Cancel</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-4">{{ $commandHistory->links('admin.protection.partials.pagination') }}</div>
        @endif
        </div>
    </details>
</x-protection.page>
