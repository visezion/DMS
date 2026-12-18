{{--
    Modern view, Device detail: one PC as an object, like a "Get Info" sheet of a phone OS. Included by admin/device-detail.blade.php inside
    .device-detail-shell, so it reads that view's $device, $effective_policies, $device_packages, $job_runs, $protection_card,
    $device_groups and $endpointIntelligenceEnabled. Parts: a hero with the live state (status capsule, check-in, rings for memory,
    storage and policies, facts), a dock with the actions of the classic Danger Zone and the health links (same forms, routes, fields
    and password confirmation), and a segmented control that shows one section of the page at a time. The sections themselves are the
    existing panels of the page (marked data-dd-sec), so nothing is lost; without scripting they all stay visible.
    Shown only in the modern view (.mu-only). The classic header, hero and Danger Zone stay in the page, untouched, and are hidden there.
--}}
@php
    $ddPresence = $device->presence();
    $ddOs = trim(($device->os_name ?? '').' '.($device->os_version ?? ''));
    $ddWin = stripos((string) $device->os_name, 'windows') !== false || $device->os_name === null || $device->os_name === '';
    $ddTags = is_array($device->tags) ? $device->tags : [];
    $ddBuild = $ddTags['agent_build'] ?? 'unknown';
    $ddGroups = isset($device_groups) && is_array($device_groups) ? $device_groups : [];
    $ddCanGroups = (bool) auth()->user()?->hasPermission('groups.read');
    $ddPolicies = collect($effective_policies ?? []);
    $ddPolOk = $ddPolicies->filter(fn ($p) => strtolower((string) ($p->last_run_status ?? '')) === 'success')->count();
    $ddPolN = $ddPolicies->count();
    $ddPkgN = collect($device_packages ?? [])->groupBy(fn ($pkg) => ($pkg->package_slug ?? 'unknown').'||'.($pkg->package_name ?? ''))->count();
    $ddRunsN = collect($job_runs ?? [])->count();
    $ddFailed = collect($job_runs ?? [])->where('status', 'failed')->count();
    $ddIntel = ! empty($endpointIntelligenceEnabled);
    $ddCanDecom = (bool) auth()->user()?->hasPermission('devices.decommission');
    $ddTabs = [
        'overview' => ['Overview', null],
        'software' => ['Software', $ddPkgN],
        'policies' => ['Policies', $ddPolN],
        'activity' => ['Activity', $ddRunsN],
        'protection' => ['Protection', null],
        'remote' => ['Remote and power', null],
    ];
@endphp

<section class="mu-only mu-desk-dd" data-mu-desk="device-detail" aria-label="Device">
    <nav class="dd-crumb" aria-label="Breadcrumb">
        <a class="dd-back" href="{{ route('admin.devices') }}"><x-icon name="arrow-left" :size="15" /> <span>Back to Devices</span></a>
    </nav>

    @foreach (['device_reboot', 'agent_uninstall'] as $ddErr)
        @error($ddErr)
            <div class="dd-error" role="alert">{{ $message }}</div>
        @enderror
    @endforeach

    <div class="dd-hero mu-lg" data-tone="{{ $ddPresence }}" id="dd-hero">
        <div class="dd-hero__top">
            <span class="dd-glyph" data-tone="{{ $ddPresence }}" aria-hidden="true">
                @if ($ddWin)
                    <svg viewBox="0 0 1917 1932" focusable="false"><path d="M0 272 783 165v756L0 925z"/><path d="M877 151 1917 0v911l-1040 8z"/><path d="M0 975l783 5v812L0 1681z"/><path d="m876 986 1041 5v941l-1040-129z"/></svg>
                @else
                    <x-icon name="monitor" :size="40" />
                @endif
                <i class="dd-glyph__ping"></i>
            </span>
            <div class="dd-id">
                <p class="dd-eyebrow">Windows Device Overview</p>
                <h1 translate="no">{{ $device->hostname }}</h1>
                <p class="dd-sub"><span translate="no">{{ $ddOs !== '' ? $ddOs : '-' }}</span> <span class="dd-sep">|</span> <span>Agent</span> <span translate="no" id="dd-agent">{{ $device->agent_version ?: '-' }}</span> <span class="dd-sep">|</span> <span>Build:</span> <span id="dd-build" @if ($ddBuild !== 'unknown') translate="no" @endif>{{ $ddBuild }}</span></p>
                <div class="dd-chips">
                    <span class="dd-state" id="dd-state" data-tone="{{ $ddPresence }}"><span class="dd-state__dot"></span> <span id="dd-state-text">{{ \App\Support\Admin\JobTypeLabel::statusLabel($ddPresence) }}</span></span>
                    <span class="dd-chip" id="dd-seen"><x-icon name="clock" :size="13" /> <span>Last check-in:</span> <strong id="dd-seen-text">{{ $device->last_seen_at ? $device->last_seen_at->diffForHumans() : 'never' }}</strong></span>
                    @foreach ($ddGroups as $ddG)
                        @if ($ddCanGroups)
                            <a class="dd-chip" href="{{ route('admin.groups.show', $ddG['id']) }}"><x-icon name="layers" :size="13" /> <span translate="no">{{ $ddG['name'] }}</span></a>
                        @else
                            <span class="dd-chip"><x-icon name="layers" :size="13" /> <span translate="no">{{ $ddG['name'] }}</span></span>
                        @endif
                    @endforeach
                    @if (count($ddGroups) === 0)
                        <span class="dd-chip is-empty"><x-icon name="layers" :size="13" /> <span>No group</span></span>
                    @endif
                </div>
            </div>
            <div class="dd-rings" aria-label="Health rings">
                <div class="dd-ring" id="dd-ring-mem" data-pct="">
                    <svg viewBox="0 0 80 80" aria-hidden="true" focusable="false"><circle class="dd-ring__track" cx="40" cy="40" r="32" /><circle class="dd-ring__bar" cx="40" cy="40" r="32" pathLength="100" stroke-dasharray="0 100" /></svg>
                    <strong id="dd-ring-mem-v">-</strong><span>Memory</span>
                </div>
                <div class="dd-ring" id="dd-ring-disk" data-pct="">
                    <svg viewBox="0 0 80 80" aria-hidden="true" focusable="false"><circle class="dd-ring__track" cx="40" cy="40" r="32" /><circle class="dd-ring__bar" cx="40" cy="40" r="32" pathLength="100" stroke-dasharray="0 100" /></svg>
                    <strong id="dd-ring-disk-v">-</strong><span>Storage</span>
                </div>
                <div class="dd-ring" id="dd-ring-pol" data-pct="{{ $ddPolN > 0 ? (int) round($ddPolOk * 100 / $ddPolN) : '' }}" @if ($ddPolN > 0 && $ddPolOk === 0) data-zero="1" @endif>
                    <svg viewBox="0 0 80 80" aria-hidden="true" focusable="false"><circle class="dd-ring__track" cx="40" cy="40" r="32" /><circle class="dd-ring__bar" cx="40" cy="40" r="32" pathLength="100" stroke-dasharray="{{ $ddPolN > 0 ? round($ddPolOk * 100 / $ddPolN) : 0 }} 100" /></svg>
                    <strong translate="no">{{ $ddPolN > 0 ? $ddPolOk.'/'.$ddPolN : '-' }}</strong><span>Policies</span>
                </div>
            </div>
        </div>

        <dl class="dd-facts">
            <div class="dd-fact"><dt>Device ID</dt><dd><code translate="no" id="dd-id-text">{{ $device->id }}</code><button type="button" class="dd-copy" data-dd-copy="{{ $device->id }}" title="Copy" aria-label="Copy"><x-icon name="copy" :size="13" /></button></dd></div>
            <div class="dd-fact"><dt>Operating System</dt><dd translate="no">{{ $device->os_name ?: 'Unknown' }} <span class="dd-dim">{{ $device->os_version }}</span></dd></div>
            <div class="dd-fact"><dt>Network</dt><dd id="dd-net" translate="no">-</dd></div>
            <div class="dd-fact"><dt>Processor</dt><dd id="dd-cpu" translate="no">-</dd></div>
        </dl>

        <div class="dd-dock" role="toolbar" aria-label="Actions">
            <form method="POST" action="{{ route('admin.devices.reboot', $device->id) }}" class="js-sensitive-action" data-action-label="reboot" data-action-title="Reboot Device" data-action-description="Restart this device now? Unsaved work on target device may be lost." data-action-confirm="Confirm Reboot">
                @csrf
                <input type="hidden" name="admin_password" value="">
                <input type="hidden" name="priority" value="95">
                <button type="submit" class="dd-act"><span class="dd-act__ic"><x-icon name="refresh-cw" :size="20" /></span><span class="dd-act__lb">Reboot Device</span></button>
            </form>
            @if (! empty($protection_card))
                <a class="dd-act" href="{{ route('admin.protection.devices.show', $device->id) }}"><span class="dd-act__ic"><x-icon name="shield-check" :size="20" /></span><span class="dd-act__lb">Workstation Protection</span></a>
            @endif
            @if ($ddIntel)
                <a class="dd-act" href="{{ route('admin.intelligence.health.device', $device->id) }}"><span class="dd-act__ic"><x-icon name="heart-pulse" :size="20" /></span><span class="dd-act__lb">Device Health</span></a>
                <a class="dd-act" href="{{ route('admin.intelligence.executive', $device->id) }}"><span class="dd-act__ic"><x-icon name="file-text" :size="20" /></span><span class="dd-act__lb">Executive Summary</span></a>
                <a class="dd-act" href="{{ route('admin.intelligence.telemetry.device', $device->id) }}"><span class="dd-act__ic"><x-icon name="activity" :size="20" /></span><span class="dd-act__lb">Telemetry Detail</span></a>
            @endif
            <span class="dd-dock__gap" aria-hidden="true"></span>
            <form method="POST" action="{{ route('admin.devices.agent.uninstall', $device->id) }}" class="js-sensitive-action" data-action-label="uninstall" data-action-title="Uninstall Agent" data-action-description="Uninstall the DMS agent from this device? It removes the agent service, its program folder and its data, so DMS can no longer manage the PC. Software installed through DMS, applied settings and the DMS Freeze engine stay. A protected PC refuses: thaw it first." data-action-confirm="Confirm Uninstall">
                @csrf
                <input type="hidden" name="admin_password" value="">
                <input type="hidden" name="priority" value="90">
                <button type="submit" class="dd-act is-danger"><span class="dd-act__ic"><x-icon name="trash-2" :size="20" /></span><span class="dd-act__lb">Uninstall Agent</span></button>
            </form>
            @if ($ddCanDecom)
                <a class="dd-act is-danger" href="{{ route('admin.devices.decommission.review', $device->id) }}" data-decommission-link><span class="dd-act__ic"><x-icon name="log-out" :size="20" /></span><span class="dd-act__lb">Remove from DMS and the domain</span></a>
            @endif
        </div>
    </div>

    <div class="dd-tabs" role="tablist" aria-label="Sections" data-dd-tabs>
        @foreach ($ddTabs as $ddKey => [$ddLabel, $ddCount])
            <button type="button" role="tab" class="dd-tab" data-dd-tab="{{ $ddKey }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}"><span>{{ $ddLabel }}</span>@if ($ddCount !== null && $ddCount > 0) <em translate="no">{{ $ddCount }}</em>@endif</button>
        @endforeach
    </div>
</section>

<script>
    (function () {
        var root = document.currentScript ? document.currentScript.closest('.device-detail-shell') : document.querySelector('.device-detail-shell');
        if (!root) return;
        var T = function (p) { return typeof window.tr === 'function' ? window.tr(p) : p; };
        var locTr = @json(app()->getLocale() === 'tr');
        var pct = function (n) { return locTr ? '%' + n : n + '%'; };

        // Rings: a value from 0 to 100, drawn with the bar and colored only when it needs attention.
        function ring(id, value, label) {
            var el = document.getElementById(id); if (!el) return;
            var bar = el.querySelector('.dd-ring__bar'), txt = el.querySelector('strong');
            if (value === null || !isFinite(value)) { bar.setAttribute('stroke-dasharray', '0 100'); txt.textContent = '-'; el.dataset.level = ''; return; }
            value = Math.max(0, Math.min(100, Math.round(value)));
            bar.setAttribute('stroke-dasharray', value + ' 100');
            txt.textContent = label || pct(value);
            el.dataset.level = value >= 90 ? 'bad' : (value >= 75 ? 'warn' : 'ok'); el.dataset.zero = value === 0 ? '1' : '';
        }
        var fmt = function (v) { var n = Number(v); if (!isFinite(n) || n <= 0) return '-'; var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0; while (n >= 1024 && i < 4) { n /= 1024; i++; } return n.toFixed(n >= 10 || i === 0 ? 0 : 1) + ' ' + u[i]; };
        var realIp = function (ip) { var v = String(ip || '').trim().toLowerCase(); return !(v === '' || v.indexOf('fe80:') === 0 || v.indexOf('169.254.') === 0 || v.indexOf('127.') === 0 || v === '::1'); };

        // Called by the page's live poll (every 5 seconds) and once with the first render.
        window.ddHeroUpdate = function (d) {
            if (!d) return;
            var hero = document.getElementById('dd-hero');
            if (d.status) {
                var s = String(d.status).toLowerCase();
                hero.dataset.tone = s;
                ['dd-state'].forEach(function (id) { var e = document.getElementById(id); if (e) e.dataset.tone = s; });
                var g = hero.querySelector('.dd-glyph'); if (g) g.dataset.tone = s;
                var st = document.getElementById('dd-state-text'); if (st) st.textContent = T(s);
            }
            if (d.last_seen_human !== undefined) { var se = document.getElementById('dd-seen-text'); if (se) se.textContent = d.last_seen_human || T('never'); }
            if (d.agent_version !== undefined) { var ag = document.getElementById('dd-agent'); if (ag) ag.textContent = d.agent_version || '-'; }
            if (d.agent_build !== undefined) { var bu = document.getElementById('dd-build'); if (bu) bu.textContent = (d.agent_build && d.agent_build !== 'unknown') ? d.agent_build : T('unknown_value'); }
            var inv = d.inventory;
            if (inv && typeof inv === 'object') {
                var mem = inv.memory || {}, tot = Number(mem.total_bytes || 0), av = Number(mem.available_bytes || 0);
                ring('dd-ring-mem', tot > 0 ? ((tot - av) / tot) * 100 : null);
                var worst = null;
                (Array.isArray(inv.disks) ? inv.disks : []).forEach(function (k) { var t = Number(k.total_bytes || 0), f = Number(k.free_bytes || 0); if (t > 0 && isFinite(f)) { var p = ((t - f) / t) * 100; if (worst === null || p > worst) worst = p; } });
                ring('dd-ring-disk', worst);
                var cpu = inv.cpu || {}, cpuEl = document.getElementById('dd-cpu');
                if (cpuEl) cpuEl.textContent = (cpu.model ? cpu.model : '-') + (cpu.logical_cores ? ' | ' + cpu.logical_cores + ' ' + T('cores') : '') + (tot > 0 ? ' | ' + fmt(tot) : '');
                var net = inv.network || {}, ads = Array.isArray(net.adapters) ? net.adapters : [], ip = '';
                for (var i = 0; i < ads.length && !ip; i++) { var a = ads[i]; if (a && String(a.status || '').toLowerCase() === 'up') { var ips = (a.ips || []).filter(realIp).sort(function (x, y) { return (/^\d+\./.test(y) ? 1 : 0) - (/^\d+\./.test(x) ? 1 : 0); }); if (ips.length) ip = ips[0]; } }
                if (!ip && Array.isArray(net.ip_addresses)) { ip = (net.ip_addresses.filter(realIp)[0]) || ''; }
                var netEl = document.getElementById('dd-net'); if (netEl) netEl.textContent = ip || T('No connected adapter');
            }
        };
        var pr = document.getElementById('dd-ring-pol');
        if (pr && pr.dataset.level === undefined) { var pv = pr.dataset.pct; pr.dataset.level = pv === '' ? '' : (Number(pv) < 50 ? 'bad' : (Number(pv) < 100 ? 'warn' : 'ok')); }

        // Copy the device id.
        root.addEventListener('click', function (e) {
            var b = e.target.closest ? e.target.closest('[data-dd-copy]') : null; if (!b) return;
            var v = b.getAttribute('data-dd-copy');
            var done = function () { b.classList.add('is-done'); setTimeout(function () { b.classList.remove('is-done'); }, 1400); };
            if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(v).then(done, done); } else { done(); }
        });

        // Section tabs: one section of the page at a time; a tab without content is hidden; a link to #diagnose or #wake-readiness opens its tab.
        function init() {
            root.classList.add('dd-js');
            var tabs = Array.prototype.slice.call(root.querySelectorAll('[data-dd-tab]'));
            var secs = Array.prototype.slice.call(root.querySelectorAll('[data-dd-sec]'));
            var hasContent = function (el) { return el.children.length > 0 && (el.textContent || '').trim() !== ''; };
            tabs.forEach(function (t) {
                var key = t.getAttribute('data-dd-tab');
                var any = secs.some(function (s) { return s.getAttribute('data-dd-sec') === key && hasContent(s); });
                if (!any) { t.hidden = true; }
            });
            function show(key, keepHash) {
                tabs.forEach(function (t) { var on = t.getAttribute('data-dd-tab') === key; t.setAttribute('aria-selected', on ? 'true' : 'false'); t.tabIndex = on ? 0 : -1; });
                secs.forEach(function (s) { s.classList.toggle('is-on', s.getAttribute('data-dd-sec') === key); });
                if (!keepHash && history.replaceState) { history.replaceState(null, '', '#tab-' + key); }
            }
            tabs.forEach(function (t) { t.addEventListener('click', function () { show(t.getAttribute('data-dd-tab')); }); });
            root.querySelector('[data-dd-tabs]').addEventListener('keydown', function (e) {
                if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
                var vis = tabs.filter(function (t) { return !t.hidden; }), i = vis.indexOf(document.activeElement);
                if (i < 0) return; var n = vis[(i + (e.key === 'ArrowRight' ? 1 : vis.length - 1)) % vis.length]; n.focus(); show(n.getAttribute('data-dd-tab'));
            });
            var first = (tabs.filter(function (t) { return !t.hidden; })[0] || {}).getAttribute ? tabs.filter(function (t) { return !t.hidden; })[0].getAttribute('data-dd-tab') : 'overview';
            var h = (location.hash || '').replace('#', ''), start = first;
            if (h.indexOf('tab-') === 0 && tabs.some(function (t) { return t.getAttribute('data-dd-tab') === h.slice(4) && !t.hidden; })) { start = h.slice(4); }
            else if (h) { var target = document.getElementById(h); var sec = target && target.closest ? target.closest('[data-dd-sec]') : null; if (sec) { start = sec.getAttribute('data-dd-sec'); } }
            show(start, true);
            if (h && h.indexOf('tab-') !== 0) { var tg = document.getElementById(h); if (tg && tg.scrollIntoView) { setTimeout(function () { tg.scrollIntoView({ block: 'start' }); }, 80); } }
        }
        if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
    })();
</script>

<style>
    {{-- The object view replaces the classic header, the classic hero and the Danger Zone (the dock has the same forms). --}}
    html[data-ui="modern"] .ds-page-header:has(~ .device-detail-shell), html[data-ui="modern"] [data-device-hero], html[data-ui="modern"] [data-dd-classic] { display: none !important; }

    {{-- The page becomes a two-column grid: each existing panel is a glass sheet, one section shown at a time. --}}
    html[data-ui="modern"] .device-detail-shell { display: grid !important; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; font-family: var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"] .device-detail-shell > * { grid-column: 1 / -1; margin: 0 !important; min-width: 0; }
    html[data-ui="modern"] .device-detail-shell > [data-dd-main], html[data-ui="modern"] .device-detail-shell > [data-dd-grid] { display: contents; }
    html[data-ui="modern"] .device-detail-shell [data-dd-sec][style*="contents"]:not([data-dd-span]) > * { grid-column: 1 / -1; }
    html[data-ui="modern"] .device-detail-shell [data-dd-sec][data-dd-span="half"][style*="contents"] > * { grid-column: span 1; }
    html[data-ui="modern"] .device-detail-shell [data-dd-sec]:not([style*="contents"]):not([data-dd-span]) { grid-column: 1 / -1; }
    html[data-ui="modern"] .device-detail-shell [data-dd-sec][data-dd-span="half"]:not([style*="contents"]) { grid-column: span 1; }
    html[data-ui="modern"] .device-detail-shell.dd-js [data-dd-sec]:not(.is-on) { display: none !important; }
    html[data-ui="modern"] .device-detail-shell.dd-js [data-dd-sec].is-on { animation: dd-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"] .device-detail-shell.dd-js [data-dd-sec][style*="contents"].is-on { animation: none; }
    html[data-ui="modern"] .device-detail-shell.dd-js [data-dd-sec][style*="contents"].is-on > * { animation: dd-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"] .device-detail-shell [data-dd-pane] { display: block !important; grid-column: 1 / -1; padding: 20px 22px; border-radius: var(--lg-r-lg); background: var(--lg-fill), var(--lg-tint); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); }
    @keyframes dd-rise { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }

    {{-- Glass panels --}}
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(.device-detail-panel, .device-detail-subpanel) { position: relative; border-radius: var(--lg-r-lg); color: var(--lg-text); text-shadow: none;
        background: var(--lg-fill), var(--lg-tint) !important; border: 1px solid var(--lg-border) !important; box-shadow: var(--lg-edge), var(--lg-shadow); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell [data-dd-main] { box-shadow: none; border: 0 !important; background: none !important; backdrop-filter: none; -webkit-backdrop-filter: none; padding: 0 !important; }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell .device-detail-subpanel { box-shadow: var(--lg-edge), 0 8px 24px rgba(0, 0, 0, .22); }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(.device-detail-runtime-card, .device-detail-list-card) { border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06) !important; border: 1px solid var(--lg-sep) !important; color: var(--lg-text); }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell .win-section-title { font-size: 1.1rem; font-weight: 750; letter-spacing: -.02em; color: var(--lg-text); }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(.text-slate-500, .text-slate-600, .text-slate-700, .device-detail-empty) { color: var(--lg-text-2) !important; }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(.text-slate-800, .text-slate-900) { color: var(--lg-text) !important; }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell .device-detail-runtime-card .inline-flex[class*="text-"] { color: var(--lg-text-2) !important; }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell .win-section-title svg { color: var(--lg-text-2); }
    {{-- Status marks keep their meaning (green done, amber attention, red failed) as quiet tints; everything else is gray. --}}
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(.bg-green-100, .bg-emerald-100, .bg-green-50) { background-color: rgba(52, 211, 153, .16) !important; color: #6ee7b7 !important; border-color: rgba(52, 211, 153, .4) !important; }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(.bg-amber-100, .bg-amber-50) { background-color: rgba(251, 191, 36, .15) !important; color: #fcd34d !important; border-color: rgba(251, 191, 36, .4) !important; }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(.bg-red-100, .bg-red-50) { background-color: rgba(251, 113, 133, .15) !important; color: #fda4af !important; border-color: rgba(251, 113, 133, .4) !important; }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell .bg-slate-100 { background-color: rgba(255, 255, 255, .1) !important; color: var(--lg-text-2) !important; }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(.text-green-700, .text-emerald-700) { color: #6ee7b7 !important; }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(.text-amber-700, .text-amber-900) { color: #fcd34d !important; }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(.text-red-700, .text-rose-700, .text-red-800) { color: #fda4af !important; }
    {{-- Buttons inside the sections become capsules --}}
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(button, a)[class*="rounded"]:not(.dd-act):not(.dd-tab):not(.dd-copy) { border-radius: 99px !important; font-weight: 600; transition: transform .3s var(--lg-spring), background .25s; }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(button, a)[class*="rounded"]:not(.dd-act):not(.dd-tab):not(.dd-copy):active { transform: scale(.97); }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell .bg-skyline { background: var(--lg-control-on) !important; color: var(--lg-on-light) !important; }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(.bg-red-600, .bg-blue-600) { background: var(--lg-control) !important; color: var(--lg-text) !important; border: 1px solid var(--lg-border); }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(button.border-red-300, button.border-slate-300, a.border-slate-300, a.border-red-600) { background: var(--lg-control) !important; color: var(--lg-text) !important; border-color: var(--lg-border) !important; }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(input, select, textarea):not([type="checkbox"]):not([type="radio"]) { border-radius: 14px; color: var(--lg-text); background: var(--lg-control); border: 1px solid var(--lg-border); }
    html[data-ui="modern"] body.admin-layout-shell .device-detail-shell :is(button, a, summary, input, select):focus-visible { outline: 2px solid var(--lg-text); outline-offset: 2px; }

    {{-- Hero --}}
    html[data-ui="modern"] .mu-only.mu-desk-dd { display: grid !important; gap: 14px; font-family: var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"] .mu-desk-dd :where(a:is(:link, :visited)) { color: inherit; text-decoration: none; }
    html[data-ui="modern"] .dd-back { display: inline-flex; align-items: center; gap: 6px; min-height: 34px; padding: 0 14px 0 10px; border-radius: 99px; font-size: 13.5px; font-weight: 600; color: var(--lg-text) !important; background: var(--lg-control); border: 1px solid var(--lg-border); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .dd-back:hover { transform: translateX(-3px); }
    html[data-ui="modern"] .dd-error { padding: 10px 16px; border-radius: var(--lg-r-md); font-size: 13.5px; color: var(--lg-text); background: rgba(251, 113, 133, .14); border: 1px solid rgba(251, 113, 133, .5); }
    html[data-ui="modern"] .dd-hero { --t: 161, 161, 170; display: grid; gap: 22px; padding: 26px 28px 20px; border-radius: var(--lg-r-xl); animation: dd-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .dd-hero[data-tone="online"] { --t: 52, 211, 153; }
    html[data-ui="modern"] .dd-hero[data-tone="pending"] { --t: 251, 191, 36; }
    html[data-ui="modern"] .dd-hero[data-tone="quarantined"] { --t: 251, 113, 133; }
    html[data-ui="modern"] .dd-hero__top { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: 24px; }
    html[data-ui="modern"] .dd-glyph { position: relative; display: grid; place-items: center; width: 96px; height: 96px; border-radius: 28px; color: var(--lg-text); background: rgba(255, 255, 255, .1); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), 0 0 0 5px rgba(var(--t), .16); }
    html[data-ui="modern"] .dd-glyph[data-tone="offline"] { opacity: .8; }
    html[data-ui="modern"] .dd-glyph svg { width: 46px; height: 46px; fill: currentColor; }
    html[data-ui="modern"] .dd-glyph__ping { position: absolute; inset: -6px; border-radius: 34px; border: 2px solid rgb(var(--t)); opacity: 0; pointer-events: none; }
    html[data-ui="modern"] .dd-glyph[data-tone="online"] .dd-glyph__ping { animation: dd-ping 2.6s ease-out infinite; }
    html[data-ui="modern"] .dd-glyph[data-tone="quarantined"] .dd-glyph__ping, html[data-ui="modern"] .dd-glyph[data-tone="pending"] .dd-glyph__ping { animation: dd-ping 1.6s ease-out infinite; }
    @keyframes dd-ping { 0% { transform: scale(.94); opacity: .85; } 100% { transform: scale(1.18); opacity: 0; } }
    html[data-ui="modern"] .dd-id { min-width: 0; }
    html[data-ui="modern"] .dd-eyebrow { margin: 0 0 4px; font-size: 12px; font-weight: 650; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .dd-id h1 { margin: 0; font-size: clamp(2rem, 4.4vw, 3rem); font-weight: 800; letter-spacing: -.04em; line-height: 1.05; overflow-wrap: anywhere; }
    html[data-ui="modern"] .dd-sub { margin: 8px 0 0; font-size: 14px; color: var(--lg-text-2); }
    html[data-ui="modern"] .dd-sep { opacity: .4; margin: 0 4px; }
    html[data-ui="modern"] .dd-chips { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px; }
    html[data-ui="modern"] .dd-state { display: inline-flex; align-items: center; gap: 8px; min-height: 30px; padding: 0 14px; border-radius: 99px; font-size: 13px; font-weight: 700; color: rgb(var(--t)); background: rgba(var(--t), .14); border: 1px solid rgba(var(--t), .5); }
    html[data-ui="modern"] .dd-state[data-tone="offline"] { color: var(--lg-text-2); background: rgba(255, 255, 255, .08); border-color: var(--lg-border); }
    html[data-ui="modern"] .dd-state[data-tone="online"] { --t: 52, 211, 153; } html[data-ui="modern"] .dd-state[data-tone="pending"] { --t: 251, 191, 36; } html[data-ui="modern"] .dd-state[data-tone="quarantined"] { --t: 251, 113, 133; } html[data-ui="modern"] .dd-state[data-tone="offline"] { --t: 161, 161, 170; }
    html[data-ui="modern"] .dd-state__dot { width: 8px; height: 8px; border-radius: 50%; background: currentColor; }
    html[data-ui="modern"] .dd-state[data-tone="online"] .dd-state__dot { animation: dd-blink 1.6s ease-in-out infinite; }
    @keyframes dd-blink { 50% { opacity: .35; transform: scale(.7); } }
    html[data-ui="modern"] .dd-chip { display: inline-flex; align-items: center; gap: 6px; min-height: 30px; padding: 0 12px; border-radius: 99px; font-size: 13px; color: var(--lg-text-2); background: rgba(255, 255, 255, .09); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .dd-chip strong { color: var(--lg-text); font-weight: 600; }
    html[data-ui="modern"] a.dd-chip { transition: background .25s, transform .35s var(--lg-spring); }
    html[data-ui="modern"] a.dd-chip:hover { background: var(--lg-control); transform: translateY(-1px); }
    html[data-ui="modern"] .dd-chip.is-empty { opacity: .6; }

    {{-- Rings --}}
    html[data-ui="modern"] .dd-rings { display: flex; gap: 14px; }
    html[data-ui="modern"] .dd-ring { position: relative; display: grid; place-items: center; width: 92px; height: 92px; --rc: 245, 245, 247; }
    html[data-ui="modern"] .dd-ring[data-level="ok"] { --rc: 52, 211, 153; } html[data-ui="modern"] .dd-ring[data-level="warn"] { --rc: 251, 191, 36; } html[data-ui="modern"] .dd-ring[data-level="bad"] { --rc: 251, 113, 133; }
    html[data-ui="modern"] .dd-ring svg { position: absolute; inset: 0; width: 100%; height: 100%; transform: rotate(-90deg); }
    html[data-ui="modern"] .dd-ring circle { fill: none; stroke-width: 7; stroke-linecap: round; }
    html[data-ui="modern"] .dd-ring__track { stroke: rgba(255, 255, 255, .12); }
    html[data-ui="modern"] .dd-ring:is(:not([data-level]), [data-level=""], [data-zero="1"]) .dd-ring__bar { opacity: 0; }
    html[data-ui="modern"] .dd-ring__bar { stroke: rgb(var(--rc)); transition: stroke-dasharray 1.1s var(--lg-spring), stroke .4s; }
    html[data-ui="modern"] .dd-ring strong { font-size: 1.1rem; font-weight: 750; letter-spacing: -.02em; font-variant-numeric: tabular-nums; margin-top: -8px; }
    html[data-ui="modern"] .dd-ring span { position: absolute; bottom: 21px; font-size: 10.5px; color: var(--lg-text-3); }

    {{-- Facts: an inset list in one lens --}}
    html[data-ui="modern"] .dd-facts { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); margin: 0; border-radius: var(--lg-r-lg); background: rgba(0, 0, 0, .22); border: 1px solid var(--lg-sep); overflow: hidden; }
    html[data-ui="modern"] .dd-fact { padding: 12px 18px; min-width: 0; border-left: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .dd-fact:first-child { border-left: 0; }
    html[data-ui="modern"] .dd-fact dt { font-size: 11.5px; color: var(--lg-text-3); margin-bottom: 3px; }
    html[data-ui="modern"] .dd-fact dd { margin: 0; font-size: 13.5px; font-weight: 550; color: var(--lg-text); overflow: hidden; text-overflow: ellipsis; display: flex; align-items: center; gap: 6px; min-width: 0; }
    html[data-ui="modern"] .dd-fact dd code { font-size: 11.5px; font-family: ui-monospace, SFMono-Regular, Consolas, monospace; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }
    html[data-ui="modern"] .dd-dim { color: var(--lg-text-3); font-weight: 450; }
    html[data-ui="modern"] .dd-copy { display: grid; place-items: center; flex: none; width: 26px; height: 26px; border-radius: 50%; border: 0; cursor: pointer; color: var(--lg-text-2); background: var(--lg-control); transition: transform .3s var(--lg-spring), background .25s; }
    html[data-ui="modern"] .dd-copy:hover { background: rgba(255, 255, 255, .26); }
    html[data-ui="modern"] .dd-copy:active { transform: scale(.9); }
    html[data-ui="modern"] .dd-copy.is-done { background: var(--lg-ok); color: var(--lg-on-light); }

    {{-- Dock: round actions, like the buttons of a control center --}}
    html[data-ui="modern"] .dd-dock { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 6px 14px; }
    html[data-ui="modern"] .dd-dock form { display: contents !important; margin: 0; }
    html[data-ui="modern"] .dd-dock__gap { flex: 1 1 0; }
    html[data-ui="modern"] .dd-act { display: grid; justify-items: center; gap: 6px; width: 84px; padding: 0; border: 0; background: none; cursor: pointer; color: var(--lg-text) !important; text-align: center; }
    html[data-ui="modern"] .dd-act__ic { display: grid; place-items: center; width: 54px; height: 54px; border-radius: 50%; background: var(--lg-control); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge); transition: transform .4s var(--lg-spring), background .25s; }
    html[data-ui="modern"] .dd-act:hover .dd-act__ic { background: rgba(255, 255, 255, .26); transform: translateY(-3px) scale(1.04); }
    html[data-ui="modern"] .dd-act:active .dd-act__ic { transform: scale(.94); }
    html[data-ui="modern"] .dd-act:focus-visible { outline: 2px solid var(--lg-text); outline-offset: 4px; border-radius: 18px; }
    html[data-ui="modern"] .dd-act__lb { font-size: 11.5px; line-height: 1.2; font-weight: 550; color: var(--lg-text-2); }
    html[data-ui="modern"] .dd-act.is-danger .dd-act__ic { color: var(--lg-bad); border-color: rgba(251, 113, 133, .4); }

    {{-- Segmented section switch --}}
    html[data-ui="modern"] .dd-tabs { display: flex; gap: 2px; padding: 4px; width: fit-content; max-width: 100%; overflow-x: auto; scrollbar-width: none; border-radius: 99px; background: rgba(0, 0, 0, .3); border: 1px solid var(--lg-sep); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); position: sticky; top: 8px; z-index: 8; }
    html[data-ui="modern"] .dd-tabs::-webkit-scrollbar { display: none; }
    html[data-ui="modern"] .dd-tab { display: inline-flex; align-items: center; gap: 7px; flex: none; min-height: 36px; padding: 0 18px; border: 0; border-radius: 99px; font-size: 14px; font-weight: 600; cursor: pointer; color: var(--lg-text-2); background: transparent; transition: background .4s var(--lg-spring), color .25s, transform .35s var(--lg-spring); }
    html[data-ui="modern"] .dd-tab[hidden] { display: none; }
    html[data-ui="modern"] .dd-tab em { font-style: normal; font-size: 11.5px; min-width: 20px; padding: 1px 6px; border-radius: 99px; text-align: center; font-variant-numeric: tabular-nums; background: rgba(255, 255, 255, .14); color: var(--lg-text); }
    html[data-ui="modern"] .dd-tab:hover { background: var(--lg-control); }
    html[data-ui="modern"] .dd-tab:active { transform: scale(.96); }
    html[data-ui="modern"] .dd-tab[aria-selected="true"] { background: var(--lg-control-on); color: var(--lg-on-light); box-shadow: 0 3px 10px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .dd-tab[aria-selected="true"] em { background: rgba(0, 0, 0, .12); color: var(--lg-on-light); }
    html[data-ui="modern"] .dd-tab:focus-visible { outline: 2px solid var(--lg-text); outline-offset: 2px; }

    {{-- The password sheet of Reboot and Uninstall --}}
    html[data-ui="modern"] #device-action-modal { background: rgba(0, 0, 0, .5); -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); }
    html[data-ui="modern"] #device-action-modal > div > div { border-radius: var(--lg-r-xl); border: 1px solid var(--lg-border); color: var(--lg-text); background: var(--lg-fill), rgba(20, 20, 26, .92) !important; box-shadow: var(--lg-edge), 0 30px 80px rgba(0, 0, 0, .55); }
    html[data-ui="modern"] #device-action-modal :is(.border-b, .border-t) { border-color: var(--lg-sep); }
    html[data-ui="modern"] #device-action-modal :is(h3, label) { color: var(--lg-text); }
    html[data-ui="modern"] #device-action-modal p { color: var(--lg-text-2); }
    html[data-ui="modern"] #device-action-modal-description { border-radius: var(--lg-r-sm); background: rgba(255, 255, 255, .08) !important; border-color: var(--lg-border) !important; color: var(--lg-text) !important; }
    html[data-ui="modern"] #device-action-modal-description.device-detail-modal-danger { background: rgba(251, 113, 133, .12) !important; border-color: rgba(251, 113, 133, .5) !important; color: #ffd5db !important; }
    html[data-ui="modern"] #device-action-modal input[type="password"] { border-radius: 99px; color: var(--lg-text); background: var(--lg-control); border: 1px solid var(--lg-border); }
    html[data-ui="modern"] #device-action-modal-error { background: rgba(251, 113, 133, .14) !important; border-color: rgba(251, 113, 133, .5) !important; color: #ffd5db !important; }
    html[data-ui="modern"] #device-action-cancel { border-radius: 99px; color: var(--lg-text); background: var(--lg-control) !important; border: 1px solid var(--lg-border); padding: 8px 16px; }
    html[data-ui="modern"] #device-action-confirm { border-radius: 99px; color: var(--lg-on-light) !important; background: var(--lg-control-on) !important; padding: 8px 16px; }

    @media (max-width: 1100px) {
        html[data-ui="modern"] .dd-hero__top { grid-template-columns: auto minmax(0, 1fr); }
        html[data-ui="modern"] .dd-rings { grid-column: 1 / -1; justify-content: flex-start; }
        html[data-ui="modern"] .dd-facts { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        html[data-ui="modern"] .dd-fact:nth-child(3) { border-left: 0; }
        html[data-ui="modern"] .dd-fact:nth-child(n+3) { border-top: 1px solid var(--lg-sep); }
        html[data-ui="modern"] .device-detail-shell { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .device-detail-shell [data-dd-sec] > *, html[data-ui="modern"] .device-detail-shell [data-dd-sec][data-dd-span="half"]:not([style*="contents"]) { grid-column: 1 / -1 !important; }
    }
    @media (max-width: 560px) {
        html[data-ui="modern"] .dd-hero { padding: 18px 16px 16px; }
        html[data-ui="modern"] .dd-hero__top { grid-template-columns: minmax(0, 1fr); gap: 14px; }
        html[data-ui="modern"] .dd-glyph { width: 68px; height: 68px; border-radius: 20px; }
        html[data-ui="modern"] .dd-glyph svg { width: 32px; height: 32px; }
        html[data-ui="modern"] .dd-ring { width: 78px; height: 78px; }
        html[data-ui="modern"] .dd-ring span { bottom: 15px; }
        html[data-ui="modern"] .dd-facts { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .dd-fact { border-left: 0; border-top: 1px solid var(--lg-sep); }
        html[data-ui="modern"] .dd-fact:first-child { border-top: 0; }
        html[data-ui="modern"] .dd-dock { gap: 10px 8px; }
        html[data-ui="modern"] .dd-dock__gap { display: none; }
        html[data-ui="modern"] .dd-act { width: 76px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-dd, html[data-ui="modern"] .mu-desk-dd *, html[data-ui="modern"] .device-detail-shell [data-dd-sec], html[data-ui="modern"] .device-detail-shell [data-dd-sec] > * { animation: none !important; transition: none !important; }
    }
</style>
