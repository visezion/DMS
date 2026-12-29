{{--
    Modern view, Workstation Protection > Computers: one glass tile per PC, inside the page's bulk form (#bulk-devices). The checkboxes carry
    the same name (device_ids[]) as the classic table; the script keeps exactly one set enabled so a PC is never sent twice.
    Needs $devices (rows from ProtectionDeviceQuery) and $selectable.
--}}
@php
    use App\Support\Protection\ProtectionFormat;

    $pdTone = ['protected' => 'ok', 'maintenance' => 'maint', 'pending_restart' => 'warn', 'unprotected' => 'warn', 'error' => 'bad', 'offline' => 'off', 'unsupported' => 'na', 'unknown' => 'na'];
@endphp
<div class="mu-only mu-pd mu-pd-tiles" data-pd-tiles>
    @if ($selectable)
        <label class="pd-selectall"><input type="checkbox" data-pr-select-all aria-label="Select all devices on this page" disabled><span class="pd-pick__mark" aria-hidden="true"></span><span>Select all devices on this page</span></label>
    @endif
    @foreach ($devices as $row)
        @php
            $tone = $pdTone[$row['display_status']] ?? 'na';
            $overlay = $row['overlay'];
            $engine = $row['engine'];
            $ps = $row['provider_summary'] ?? null;
            $warnings = array_merge(array_slice((array) ($ps['summary']['warnings'] ?? []), 0, 1), array_slice((array) ($row['native_driver']['warnings'] ?? []), 0, 1));
            $ovTone = in_array($overlay['status'] ?? null, ['critical', 'exhausted'], true) ? 'bad' : (($overlay['status'] ?? null) === 'warning' ? 'warn' : 'maint');
        @endphp
        <article class="pd-tile mu-lg" data-state="{{ $tone }}" data-pd-tile="{{ $row['device_id'] }}" style="--i: {{ min($loop->index, 14) }}">
            @if ($selectable)
                <label class="pd-pick"><input type="checkbox" name="device_ids[]" value="{{ $row['device_id'] }}" data-uwf="{{ ($row['uwf_edition'] ?? false) ? '1' : '0' }}" aria-label="{{ \App\Support\Admin\UiText::t('Select') }} {{ $row['hostname'] }}" disabled><span class="pd-pick__mark" aria-hidden="true"></span></label>
            @endif
            <a class="pd-tile__head" href="{{ route('admin.protection.devices.show', ['deviceId' => $row['device_id']]) }}">
                <span class="pd-screen" aria-hidden="true"><i class="mu-pd-dot"></i></span>
                <span class="pd-tile__name"><b translate="no">{{ $row['hostname'] }}</b><small>{{ trim(($row['os_name'] ?? '').' '.($row['os_version'] ?? '')) ?: 'OS not reported' }}@if ($row['agent_version']) · Agent {{ $row['agent_version'] }}@endif</small></span>
            </a>
            <p class="pd-tile__status">
                <span class="mu-pd-dot"></span>
                <span data-status="{{ in_array($row['display_status'], \App\Services\Protection\ProtectionStatus::DISPLAY_STATUSES, true) ? $row['display_status'] : 'unknown' }}">{{ ProtectionFormat::statusLabel($row['display_status']) }}</span>
                @if ($row['maintenance_phase'])<em>phase: <span translate="no">{{ $row['maintenance_phase'] }}</span></em>@endif
            </p>
            @if ($overlay['used_percent'] !== null)
                <div class="pd-tile__meter" data-state="{{ $ovTone }}" title="{{ ProtectionFormat::megabytes($overlay['used_mb']) }} of {{ ProtectionFormat::megabytes($overlay['max_mb']) }}">
                    <div class="mu-pd-meter"><i style="--w: {{ max(2, min(100, (float) $overlay['used_percent'])) }}%"></i></div>
                    <small>{{ ProtectionFormat::megabytes($overlay['used_mb']) }} of {{ ProtectionFormat::megabytes($overlay['max_mb']) }}</small>
                </div>
            @endif
            <dl class="pd-tile__facts">
                <div><dt>Requested mode</dt><dd>{{ ProtectionFormat::modeLabel($row['requested_mode'], $row['thaw_restarts_remaining']) }}</dd></div>
                <div><dt>Last seen</dt><dd><time title="{{ ProtectionFormat::dateTime($row['last_seen_at']) }}">{{ ProtectionFormat::ago($row['last_seen_at']) ?? 'never' }}</time></dd></div>
                <div><dt>Protection type and engine</dt><dd>{{ ! empty($ps) ? $ps['label'] : ($row['active_provider'] ?? 'no provider') }} · @if ($engine['installed'] === true)engine {{ $engine['version'] ?? 'version unknown' }}@if ($engine['reachable'] === false) · not reachable @endif @elseif ($engine['installed'] === false)engine not installed @else engine not reported @endif</dd></div>
            </dl>
            @if (($row['restart_required'] && $row['display_status'] !== 'offline') || $warnings !== [])
                <p class="pd-tile__flags">
                    @if ($row['restart_required'] && $row['display_status'] !== 'offline')<span data-state="warn"><i class="mu-pd-dot"></i>restart needed to apply</span>@endif
                    @foreach ($warnings as $warning)<span data-state="{{ ($warning['severity'] ?? '') === 'critical' ? 'bad' : 'warn' }}"><i class="mu-pd-dot"></i>{{ str_replace('_', ' ', $warning['code']) }}</span>@endforeach
                </p>
            @endif
        </article>
    @endforeach
</div>
<script>
    (function () {
        var root = document.currentScript.previousElementSibling;
        var form = root && root.closest('form');
        if (!form) { return; }
        function sync() {
            var modern = document.documentElement.getAttribute('data-ui') === 'modern';
            form.querySelectorAll('[data-pr-device-table] input[type="checkbox"]').forEach(function (b) { b.disabled = modern; });
            root.querySelectorAll('input[type="checkbox"]').forEach(function (b) { b.disabled = !modern; });
            form.dispatchEvent(new Event('change'));
        }
        sync();
        new MutationObserver(sync).observe(document.documentElement, { attributes: true, attributeFilter: ['data-ui'] });
        document.addEventListener('DOMContentLoaded', sync);
    })();
</script>
<style>
    html[data-ui="modern"] .mu-pd-tiles { grid-template-columns: repeat(auto-fill, minmax(min(100%, 280px), 1fr)); gap: 12px; align-items: start; }
    html[data-ui="modern"] .pd-tile { position: relative; display: grid; gap: 12px; padding: 16px; border-radius: var(--lg-r-lg); animation: mu-pd-rise .55s var(--lg-spring) both; animation-delay: calc(var(--i, 0) * 45ms); transition: transform .35s var(--lg-spring), box-shadow .3s; min-width: 0; }
    html[data-ui="modern"] .pd-tile:hover { transform: translateY(-3px); }
    html[data-ui="modern"] .pd-tile:has(input:checked) { box-shadow: var(--lg-edge), var(--lg-shadow), 0 0 0 2px #f5f5f7; }
    html[data-ui="modern"] .pd-tile__head { display: flex; align-items: center; gap: 12px; min-width: 0; text-decoration: none; color: var(--lg-text) !important; padding-right: 34px; }
    html[data-ui="modern"] .pd-screen { position: relative; flex: none; width: 46px; height: 34px; border-radius: 9px; border: 1.5px solid rgba(255, 255, 255, .55); background: linear-gradient(160deg, rgba(255, 255, 255, .22), rgba(0, 0, 0, .35)); display: grid; place-items: center; box-shadow: inset 0 1px 0 rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .pd-screen::after { content: ""; position: absolute; left: 50%; bottom: -7px; width: 16px; height: 3px; margin-left: -8px; border-radius: 3px; background: rgba(255, 255, 255, .45); }
    html[data-ui="modern"] .pd-screen .mu-pd-dot { width: 12px; height: 12px; }
    html[data-ui="modern"] .pd-tile__name { display: grid; min-width: 0; }
    html[data-ui="modern"] .pd-tile__name b { font-size: 17px; font-weight: 700; letter-spacing: -.02em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .pd-tile__name small { font-size: 12px; color: var(--lg-text-3); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .pd-tile__head:hover b { text-decoration: underline; text-underline-offset: 3px; }
    html[data-ui="modern"] .pd-tile__status { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; margin: 0; font-size: 14px; font-weight: 650; }
    html[data-ui="modern"] .pd-tile__status [data-status] { background: transparent !important; border: 0 !important; padding: 0 !important; color: var(--lg-text) !important; font-size: 14px; }
    html[data-ui="modern"] .pd-tile__status em { font-style: normal; font-size: 12px; font-weight: 500; color: var(--lg-text-3); }
    html[data-ui="modern"] .pd-tile__meter { display: grid; gap: 5px; }
    html[data-ui="modern"] .pd-tile__meter small { font-size: 11.5px; color: var(--lg-text-3); }
    html[data-ui="modern"] .pd-tile__facts { margin: 0; display: grid; gap: 0; border-radius: var(--lg-r-sm); background: rgba(0, 0, 0, .22); border: 1px solid var(--lg-sep); overflow: hidden; }
    html[data-ui="modern"] .pd-tile__facts > div { display: flex; justify-content: space-between; gap: 12px; padding: 8px 12px; font-size: 12.5px; position: relative; }
    html[data-ui="modern"] .pd-tile__facts > div + div::before { content: ""; position: absolute; top: 0; left: 12px; right: 0; height: 1px; background: var(--lg-sep); }
    html[data-ui="modern"] .pd-tile__facts > div:last-child { flex-direction: column; gap: 2px; }
    html[data-ui="modern"] .pd-tile__facts > div:last-child dt { max-width: none; }
    html[data-ui="modern"] .pd-tile__facts > div:last-child dd { text-align: left; }
    html[data-ui="modern"] .pd-tile__facts dt { color: var(--lg-text-3); flex: none; max-width: 42%; }
    html[data-ui="modern"] .pd-tile__facts dd { margin: 0; text-align: right; font-weight: 600; min-width: 0; overflow-wrap: anywhere; }
    html[data-ui="modern"] .pd-tile__facts dd time { display: inline; }
    html[data-ui="modern"] .pd-tile__flags { display: flex; flex-wrap: wrap; gap: 6px; margin: 0; }
    html[data-ui="modern"] .pd-tile__flags > span { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 600; background: rgba(0, 0, 0, .25); border: 1px solid color-mix(in srgb, var(--pd-c) 45%, transparent); color: var(--lg-text); }
    html[data-ui="modern"] .pd-tile__flags .mu-pd-dot { width: 7px; height: 7px; box-shadow: none; }
    html[data-ui="modern"] .pd-selectall { grid-column: 1 / -1; position: relative; display: inline-flex; align-items: center; gap: 10px; justify-self: start; cursor: pointer; font-size: 13px; font-weight: 600; color: var(--lg-text-2); }
    html[data-ui="modern"] .pd-selectall input { position: absolute; inset: 0; opacity: 0; cursor: pointer; margin: 0; }
    html[data-ui="modern"] .pd-selectall input:checked + .pd-pick__mark { background: #f5f5f7; }
    html[data-ui="modern"] .pd-selectall input:checked + .pd-pick__mark::after { transform: rotate(45deg) scale(1); }
    html[data-ui="modern"] .pd-pick { position: absolute; top: 14px; right: 14px; display: grid; place-items: center; width: 30px; height: 30px; cursor: pointer; z-index: 2; }
    html[data-ui="modern"] .pd-pick input { position: absolute; inset: 0; opacity: 0; cursor: pointer; margin: 0; }
    html[data-ui="modern"] .pd-pick__mark { width: 22px; height: 22px; border-radius: 50%; border: 1.5px solid rgba(255, 255, 255, .6); background: rgba(0, 0, 0, .25); display: grid; place-items: center; transition: background .2s, transform .25s var(--lg-spring); }
    html[data-ui="modern"] .pd-pick__mark::after { content: ""; width: 5px; height: 10px; margin-top: -2px; border-right: 2px solid var(--lg-on-light); border-bottom: 2px solid var(--lg-on-light); transform: rotate(45deg) scale(0); transition: transform .25s var(--lg-spring); }
    html[data-ui="modern"] .pd-pick input:checked + .pd-pick__mark { background: #f5f5f7; transform: scale(1.08); }
    html[data-ui="modern"] .pd-pick input:checked + .pd-pick__mark::after { transform: rotate(45deg) scale(1); }
    html[data-ui="modern"] .pd-pick input:focus-visible + .pd-pick__mark { outline: 2px solid #f5f5f7; outline-offset: 3px; }
</style>
