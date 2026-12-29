{{--
    Modern view, Workstation Protection > one PC: the "Machine bay" hero. Included at the top of admin/protection/device-detail.blade.php,
    which hides its classic title row (the same status, headline, next step, online state and groups are in the hero). The status card below
    keeps the notices and the action buttons (same forms, same safety flow), and the detail sections are re-skinned as glass rows.
    Uses the page's $detail, $p, $device, $status, $reported, $nativeReady, $engineHealth, $volumes, $overlay, $recovery, $can.
--}}
@php
    use App\Support\Protection\PlainStatus;
    use App\Support\Protection\ProtectionFormat;

    $pdTone = ['protected' => 'ok', 'maintenance' => 'maint', 'pending_restart' => 'warn', 'unprotected' => 'warn', 'error' => 'bad', 'offline' => 'off', 'unsupported' => 'na', 'unknown' => 'na'];
    $pdIcon = ['protected' => 'shield-check', 'maintenance' => 'wrench', 'pending_restart' => 'refresh-cw', 'unprotected' => 'shield', 'error' => 'triangle-alert', 'offline' => 'power', 'unsupported' => 'shield', 'unknown' => 'monitor'];
    $pdState = $pdTone[$status] ?? 'na';
    $pdVolTotal = count($volumes);
    $pdVolOn = collect($volumes)->filter(fn ($v) => ($v['protected_current'] ?? null) === true)->count();
    $pdRecoveryBoot = $status === 'offline' && ! empty($detail['recovery_boot_at']);
@endphp
@include('partials.modern-desk.protection-pc-base')

<section class="mu-only mu-pd mu-pd-bay" data-mu-pd="device" aria-label="{{ $device['hostname'] }}">
    <div class="mu-pd-hero mu-lg" data-state="{{ $pdState }}">
        <div class="mu-pd-row pd-bay-nav">
            <a href="{{ route('admin.protection.devices') }}" class="mu-pd-btn" data-pd-back><x-icon name="arrow-left" :size="16" /> All computers</a>
            @if ($can['devices_read'])
                <a href="{{ route('admin.devices.show', ['deviceId' => $device['id']]) }}" class="mu-pd-btn" data-pd-device-page>Device page</a>
            @endif
        </div>

        <div class="pd-bay">
            <div class="pd-bay-dial" aria-hidden="true">
                <svg class="pd-ring-svg" viewBox="0 0 120 120"><circle class="pd-ring-track" cx="60" cy="60" r="52" /><circle class="pd-ring" cx="60" cy="60" r="52" pathLength="100" /></svg>
                <span class="pd-bay-icon"><x-icon :name="$pdIcon[$status] ?? 'monitor'" :size="44" /></span>
            </div>
            <div class="pd-bay-text">
                <p class="mu-pd-eyebrow">{{ $device['hostname'] }}</p>
                <p class="pd-bay-status"><span class="mu-pd-dot"></span><span>{{ ProtectionFormat::statusLabel($status) }}</span>
                    <em><span>{{ $device['online'] ? 'online' : 'offline' }}</span> · last seen <span>{{ ProtectionFormat::ago($device['last_seen_at']) ?? 'never' }}</span></em></p>
                @if ($pdRecoveryBoot)
                    <h2 class="mu-pd-title pd-bay-headline">{{ PlainStatus::RECOVERY_BOOT_HEADLINE }}</h2>
                    <p class="mu-pd-sub">{{ PlainStatus::RECOVERY_BOOT_NEXT_STEP }}</p>
                @else
                    <h2 class="mu-pd-title pd-bay-headline">{{ PlainStatus::headline($status, $p['requested_mode'] ?? null, $nativeReady, $engineHealth['code'] ?? null) }}</h2>
                    <p class="mu-pd-sub">{{ PlainStatus::nextStep($status, $p['requested_mode'] ?? null, $nativeReady, $engineHealth['code'] ?? null, $uwfReady) }}</p>
                @endif
                @if ($status === 'offline' && $reported)
                    <p class="pd-bay-note">The last report from this PC said: <span>{{ ProtectionFormat::statusLabel($p['last_reported_display_status'] ?? null) }}</span>. That is not confirmed now.</p>
                @endif
                @if ($why !== '')
                    <details class="pd-bay-why"><summary>Why does it say this?</summary><p>{{ $why }}</p></details>
                @endif
                <p class="pd-bay-groups">
                    @forelse ($detail['groups'] as $deviceGroup)
                        <a href="{{ route('admin.protection.groups.show', ['groupId' => $deviceGroup['id']]) }}" class="mu-pd-btn">{{ $deviceGroup['name'] }}</a>
                    @empty
                        <span>not in any group</span>
                    @endforelse
                </p>
            </div>

            <ul class="mu-pd-list pd-bay-facts" aria-label="{{ $device['hostname'] }}">
                @if ($reported)
                    <li><span>Requested mode</span><span>{{ ProtectionFormat::modeLabel($p['requested_mode'], $p['thaw_restarts_remaining']) }}</span></li>
                    <li><span>Protection type</span><span>{{ ($p['active_provider'] ?? null) ? $p['provider_label'] : 'none active' }}</span></li>
                    <li><span>Engine</span><span>{{ ($p['engine']['installed'] ?? null) === true ? ($p['engine']['version'] ?? 'version unknown') : (($p['engine']['installed'] ?? null) === false ? 'not installed' : 'not reported') }}</span></li>
                    @if ($pdVolTotal > 0)
                        <li><span>Drives protected now</span><span translate="no">{{ $pdVolOn }} / {{ $pdVolTotal }}</span></li>
                    @endif
                    @if ($overlayPercent !== null)
                        <li class="pd-bay-meter" data-state="{{ $overlayTone === 'rose' ? 'bad' : ($overlayTone === 'amber' ? 'warn' : 'maint') }}"><span>Overlay</span><span><span class="mu-pd-meter"><i style="--w: {{ max(2, min(100, $overlayPercent)) }}%"></i></span><small>{{ ProtectionFormat::megabytes($overlay['used_mb'] ?? null) }} of {{ ProtectionFormat::megabytes($overlay['max_size_mb'] ?? null) }}</small></span></li>
                    @endif
                    <li><span>Restart needed</span><span>{{ $yesNo($p['restart_required']) }}</span></li>
                @else
                    <li><span>Status</span><span>No protection report yet</span></li>
                @endif
                <li><span>Recovery key</span><span>{{ $recovery['available'] ? 'Stored' : 'Not stored' }}</span></li>
            </ul>
        </div>
    </div>
</section>

<style>
    html[data-ui="modern"] .pd-bay-nav { margin-bottom: 18px; }
    html[data-ui="modern"] .pd-bay { display: grid; grid-template-columns: 150px minmax(0, 1fr) minmax(260px, 340px); gap: 26px; align-items: center; }
    html[data-ui="modern"] .pd-bay-dial { position: relative; width: 150px; height: 150px; }
    html[data-ui="modern"] .pd-bay-dial .pd-ring-svg { position: absolute; inset: 0; width: 100%; height: 100%; transform: rotate(-90deg); overflow: visible; }
    html[data-ui="modern"] .pd-ring-track { fill: none; stroke: rgba(255, 255, 255, .12); stroke-width: 6; }
    html[data-ui="modern"] .pd-ring { fill: none; stroke: var(--pd-c); stroke-width: 6; stroke-linecap: round; stroke-dasharray: 100 100; animation: pd-ring-in 1.2s var(--lg-spring) both .15s; filter: drop-shadow(0 0 5px color-mix(in srgb, var(--pd-c) 60%, transparent)); }
    html[data-ui="modern"] .mu-pd-bay [data-state="off"] .pd-ring, html[data-ui="modern"] .mu-pd-bay [data-state="na"] .pd-ring { stroke-dasharray: 3 5; stroke-dashoffset: 0; animation: none; filter: none; }
    html[data-ui="modern"] .mu-pd-bay [data-state="maint"] .pd-bay-dial .pd-ring-svg, html[data-ui="modern"] .mu-pd-bay [data-state="warn"] .pd-bay-dial .pd-ring-svg { animation: pd-spin 14s linear infinite; }
    html[data-ui="modern"] .pd-bay-icon { position: absolute; inset: 22px; display: grid; place-items: center; border-radius: 50%; color: var(--lg-text); background: radial-gradient(circle at 35% 25%, rgba(255, 255, 255, .28), rgba(255, 255, 255, .04) 70%); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge); }
    html[data-ui="modern"] .pd-bay-status { display: flex; flex-wrap: wrap; align-items: center; gap: 9px; margin: 2px 0 10px; font-size: 15px; font-weight: 650; }
    html[data-ui="modern"] .pd-bay-status em { font-style: normal; font-weight: 500; font-size: 13px; color: var(--lg-text-3); }
    html[data-ui="modern"] .pd-bay-headline { font-size: clamp(1.5rem, 3vw, 2.2rem); }
    html[data-ui="modern"] .pd-bay-note { margin: 8px 0 0; font-size: 13px; color: var(--lg-text-3); }
    html[data-ui="modern"] .pd-bay-why { margin-top: 10px; font-size: 13px; color: var(--lg-text-3); }
    html[data-ui="modern"] .pd-bay-why summary { cursor: pointer; display: inline-block; padding: 5px 12px; border-radius: 999px; background: rgba(0, 0, 0, .25); border: 1px solid var(--lg-sep); color: var(--lg-text-2); font-weight: 600; }
    html[data-ui="modern"] .pd-bay-why p { margin: 8px 0 0; max-width: 62ch; line-height: 1.5; }
    html[data-ui="modern"] .pd-bay-groups { display: flex; flex-wrap: wrap; gap: 8px; margin: 14px 0 0; font-size: 13px; color: var(--lg-text-3); }
    html[data-ui="modern"] .pd-bay-groups .mu-pd-btn { min-height: 30px; padding: 0 14px; font-size: 13px; }
    html[data-ui="modern"] .pd-bay-facts small { display: block; margin-top: 4px; font-weight: 500; font-size: 11.5px; color: var(--lg-text-3); }
    html[data-ui="modern"] .pd-bay-meter > span:last-child { display: block; width: 55%; }
    html[data-ui="modern"] .pd-bay-meter .mu-pd-meter { display: block; }
    html[data-ui="modern"] .mu-pd-bay .mu-pd-hero { animation-name: mu-pd-rise; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-bay) .pr-status-card { padding: 18px 22px !important; border-left-width: 1px !important; border-left-color: var(--lg-border) !important; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-bay) [data-quick-actions] { margin-top: 0 !important; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-bay) [data-quick-actions] .pr-btn-primary { min-height: 42px; padding: 0 22px; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-bay) .pr-status-card > :first-child:not([data-quick-actions]):not([data-pd-classic]) { margin-top: 0 !important; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-bay) > details.pr-tech { padding: 16px 20px !important; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-bay) > details.pr-tech[open] > summary { margin-bottom: 4px; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-bay) > h3 { margin: 10px 4px 0; font-size: 12px; font-weight: 650; letter-spacing: .08em; color: var(--lg-text-3) !important; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-bay) > p.text-xs { color: var(--lg-text-3) !important; margin-left: 4px; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-bay) dl > div { padding: 8px 12px; border-radius: var(--lg-r-sm); background: rgba(0, 0, 0, .2); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-bay) dt { color: var(--lg-text-3) !important; }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-bay) :is(.pr-code, pre, code) { background: rgba(0, 0, 0, .35); color: var(--lg-text); border-radius: var(--lg-r-sm); }
    @keyframes pd-ring-in { from { stroke-dasharray: 0 100; } }
    @keyframes pd-spin { to { transform: rotate(270deg); } }
    @media (max-width: 1100px) {
        html[data-ui="modern"] .pd-bay { grid-template-columns: 120px minmax(0, 1fr); }
        html[data-ui="modern"] .pd-bay-dial { width: 120px; height: 120px; }
        html[data-ui="modern"] .pd-bay-icon { inset: 18px; }
        html[data-ui="modern"] .pd-bay-facts { grid-column: 1 / -1; }
    }
    @media (max-width: 560px) {
        html[data-ui="modern"] .pd-bay { grid-template-columns: minmax(0, 1fr); justify-items: start; gap: 18px; }
        html[data-ui="modern"] .pd-bay-dial { width: 96px; height: 96px; }
        html[data-ui="modern"] .pd-bay-icon { inset: 14px; }
        html[data-ui="modern"] .pd-bay-icon .ds-icon { width: 30px; height: 30px; }
        html[data-ui="modern"] .pd-bay-facts { width: 100%; }
    }
</style>
