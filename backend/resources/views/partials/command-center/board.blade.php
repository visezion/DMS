{{--
    The Overview board (once the Command Center page): what needs attention, server resources, the greeting, the control graph
    with the orbit of PCs, the fleet map, the Jobs / Health / Fleet console and the activity stream. Shown in the modern view as
    the Overview home screen (partials/modern-desk/overview).
    It reads the Overview data of DashboardController::dashboard: $metrics, $charts, $ops, $securityScore,
    $systemHealth, $power, $groupOptions, $latestRuns, $recentActivity, $serverResources, $fleetDots, $protectionErrors, $branding.
    Every number is live; nothing is invented. Links show only for people who may open the page behind them.
--}}
@php
    $user = auth()->user();
    $can = fn (string $slug): bool => (bool) $user?->hasPermission($slug);
    $brand = $branding ?? ['name' => 'DMS', 'logo_url' => ''];
    $m = $metrics;
    $total = (int) $m['devices_total'];
    $online = (int) $m['devices_online'];
    $offline = (int) $m['devices_offline'];
    $pending = (int) $m['devices_pending'];
    $quarantined = (int) $m['devices_quarantined'];
    $running = (int) $m['jobs_running'];
    $activeJobs = (int) $m['jobs_active'];
    $failed7 = (int) $m['jobs_failed_7d'];
    $nonCompliant = (int) $m['compliance_non_compliant'];
    $complianceRate = $m['compliance_rate'];
    $score = (int) ($securityScore ?? 0);
    $trend = collect($charts['job_trend'] ?? []);
    $trendOk = (int) $trend->sum('success');
    $trendFailed = (int) $trend->sum('failed');
    $successRate = ($trendOk + $trendFailed) > 0 ? (int) round($trendOk / ($trendOk + $trendFailed) * 100) : null;
    $killSwitch = (bool) ($ops['kill_switch'] ?? false);
    $health = $healthCheck ?? null;
    $healthRows = collect($systemHealth['rows'] ?? []);
    $healthPass = $healthRows->where('status', 'pass')->count();
    $healthCounted = $healthRows->whereIn('status', ['pass', 'warn', 'fail'])->count();
    $healthFail = $healthRows->where('status', 'fail')->count();
    $healthWarn = $healthRows->where('status', 'warn')->count();
    $pct = fn (?int $v): string => $v === null ? '–' : (app()->getLocale() === 'tr' ? '%'.$v : $v.'%');
    $share = fn (int $part, int $whole): ?int => $whole > 0 ? (int) round($part / $whole * 100) : null;
    $bytes = function (int $b): string {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $v = (float) $b;
        while ($v >= 1024 && $i < 4) {
            $v /= 1024;
            $i++;
        }

        return number_format($v, $i >= 3 ? 1 : 0).' '.$units[$i];
    };
    $time = fn ($d) => $d ? (\Illuminate\Support\Carbon::parse($d)->isToday() ? \Illuminate\Support\Carbon::parse($d)->isoFormat('HH:mm') : \Illuminate\Support\Carbon::parse($d)->locale(app()->getLocale())->isoFormat('MMM D')) : '';
    $day = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->locale(app()->getLocale())->isoFormat('MMM D') : '';

    // What needs attention: the same items as the Overview's attention strip. A link only for people who may open its page.
    $attention = [];
    if ($killSwitch) { $attention[] = ['The job kill switch is on: no new jobs are sent.', $can('settings.manage') ? route('admin.settings') : null]; }
    if ($failed7 > 0) { $attention[] = [$failed7.' job run(s) failed in the last 7 days.', $can('jobs.read') ? route('admin.jobs') : null]; }
    if ($nonCompliant > 0) { $attention[] = [$nonCompliant.' policy result(s) are not compliant.', $can('policies.read') ? route('admin.policies') : null]; }
    if (($protectionErrors ?? 0) > 0) { $attention[] = [$protectionErrors.' PC(s) report a protection error.', $can('protection.view') ? route('admin.protection.devices') : null]; }
    if ($quarantined > 0) { $attention[] = [$quarantined.' device(s) are quarantined.', $can('devices.read') ? route('admin.devices', ['status' => 'quarantined']) : null]; }
    if ($healthFail > 0) { $attention[] = [$healthFail.' health check(s) failed.', $can('settings.manage') ? route('admin.health-check') : null]; }
    $unsigned = (int) (($deviceAuthWarning ?? [])['unsigned_count'] ?? 0);
    if ($unsigned > 0) { $attention[] = [$unsigned.' device(s) have no request-signing key.', '#cc-device-auth']; }
    if ((int) ($m['retrying_runs'] ?? 0) > 0) { $attention[] = [(int) $m['retrying_runs'].' job run(s) are waiting for a retry.', $can('jobs.read') ? route('admin.jobs') : null]; }
    $hour = (int) now()->format('G');
    $greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
    $firstName = trim(explode(' ', trim((string) ($user?->name ?? '')))[0] ?? '');

    // The control graph: DMS in the middle, one node per area, each with a real number.
    $nodes = [
        ['key' => 'devices', 'icon' => 'monitor', 'title' => 'Devices', 'url' => $can('devices.read') ? route('admin.devices') : null,
            'percent' => $share($online, $total), 'line' => $total > 0 ? $online.' of '.$total.' online' : 'No devices enrolled yet',
            'tone' => $total === 0 ? 'idle' : ($quarantined > 0 ? 'warn' : 'ok')],
        ['key' => 'jobs', 'icon' => 'zap', 'title' => 'Jobs', 'url' => $can('jobs.read') ? route('admin.jobs') : null,
            'percent' => $successRate, 'line' => $running.' running, '.$activeJobs.' active',
            'tone' => $killSwitch ? 'bad' : ($failed7 > 0 ? 'warn' : ($activeJobs > 0 ? 'ok' : 'idle'))],
        ['key' => 'policies', 'icon' => 'shield-check', 'title' => 'Policies', 'url' => $can('policies.read') ? route('admin.policies') : null,
            'percent' => $complianceRate === null ? null : (int) round($complianceRate), 'line' => (int) $m['compliance_total'] === 0 ? 'No compliance results yet' : (int) $m['compliance_compliant'].' of '.(int) $m['compliance_total'].' results compliant',
            'tone' => (int) $m['compliance_total'] === 0 ? 'idle' : ($nonCompliant > 0 ? 'warn' : 'ok')],
        ['key' => 'security', 'icon' => 'lock-keyhole', 'title' => 'Security', 'url' => $can('settings.manage') ? route('admin.settings') : null,
            'percent' => $score, 'line' => 'Security score', 'tone' => $score >= 85 ? 'ok' : ($score >= 65 ? 'warn' : 'bad')],
        ['key' => 'power', 'icon' => 'power', 'title' => 'Power', 'url' => $power !== null ? route('admin.power.index') : null,
            'percent' => $power !== null ? $share((int) $power['pcs'], $total) : null,
            'line' => $power === null ? 'Not available for your role' : ((int) $power['active'] > 0 ? (int) $power['active'].((int) $power['active'] === 1 ? ' schedule on, ' : ' schedules on, ').(int) $power['pcs'].((int) $power['pcs'] === 1 ? ' PC' : ' PCs') : 'No schedule is on'),
            'tone' => $power !== null && (int) $power['active'] > 0 ? 'ok' : 'idle'],
        ['key' => 'health', 'icon' => 'heart-pulse', 'title' => 'Server health', 'url' => $can('settings.manage') ? route('admin.health-check') : null,
            'percent' => $share($healthPass, $healthCounted),
            'line' => $systemHealth === null ? 'Not available for your role' : ($healthCounted === 0 ? 'No health check yet' : $healthPass.' of '.$healthCounted.' checks passed'),
            'tone' => $healthCounted === 0 ? 'idle' : ($healthFail > 0 ? 'bad' : ($healthWarn > 0 ? 'warn' : 'ok'))],
    ];
    $toneWord = ['ok' => 'Healthy', 'warn' => 'Attention', 'bad' => 'Problem', 'idle' => 'Idle'];
    $statusWord = ['success' => 'done', 'failed' => 'failed', 'pending' => 'waiting', 'acked' => 'received', 'running' => 'running', 'cancelled' => 'cancelled'];
    $dots = $fleetDots ?? [];
    // Orbit: one dot per device on rings around the core, grouped by device group, a short gap between groups.
    $orbit = [];
    $orbitGroups = [];
    if ($dots !== []) {
        $sorted = $dots;
        usort($sorted, fn ($a, $b) => [($a['group'] ?? null) === null ? 1 : 0, mb_strtolower((string) ($a['group'] ?? '')), mb_strtolower($a['name'])]
            <=> [($b['group'] ?? null) === null ? 1 : 0, mb_strtolower((string) ($b['group'] ?? '')), mb_strtolower($b['name'])]);
        $rings = [[122, 0], [136, 0], [150, 0]];
        $spacing = 9.0;
        $capacity = fn (float $sp) => array_sum(array_map(fn ($r) => (int) floor(2 * M_PI * $r[0] / $sp), $rings));
        $groupsCount = count(array_unique(array_map(fn ($d) => $d['group'] ?? '', $sorted)));
        $slots = count($sorted) + ($groupsCount > 1 ? $groupsCount : 0);
        while ($spacing > 3.2 && $capacity($spacing) < $slots) { $spacing -= .4; }
        $positions = [];
        foreach ($rings as [$r]) {
            $n = (int) floor(2 * M_PI * $r / $spacing);
            for ($i = 0; $i < $n; $i++) { $positions[] = [$r, $i / $n]; }
        }
        // Inner ring first, clockwise from the top.
        $k = 0;
        $last = false;
        foreach ($sorted as $d) {
            $g = $d['group'] ?? null;
            if ($last !== false && $g !== $last && $groupsCount > 1) { $k++; }
            if (! isset($positions[$k])) { break; }
            [$r, $f] = $positions[$k];
            $a = $f * 2 * M_PI - M_PI / 2;
            $orbit[] = $d + ['x' => round(170 + $r * cos($a), 1), 'y' => round(170 + $r * sin($a), 1)];
            if ($g !== $last) { $orbitGroups[(string) ($g ?? '')] = 0; }
            $orbitGroups[(string) ($g ?? '')]++;
            $last = $g;
            $k++;
        }
    }
    // Fleet health (scoped by group, like the classic card): every device counted once.
    $dh = $deviceHealth ?? ['total' => 0, 'online_compliant' => 0, 'online_noncompliant' => 0, 'offline' => 0, 'pending' => 0, 'quarantined' => 0];
    $scoped = ($scopeGroup ?? null) !== null;
    // The scope list filters the fleet map too: only the members of the chosen group (a PC can be in several groups).
    $mapDots = $dots;
    if ($scoped && $dots !== []) {
        $inScope = array_flip(\Illuminate\Support\Facades\DB::table('device_group_memberships')->where('device_group_id', $scopeGroup->id)->pluck('device_id')->map(fn ($v) => (string) $v)->all());
        $mapDots = array_values(array_filter($dots, fn ($d) => isset($inScope[(string) $d['id']])));
    }
    $dhTotal = (int) $dh['total'];
    $dhRows = [
        ['key' => 'online', 'label' => 'Online (compliant)', 'count' => (int) $dh['online_compliant'], 'status' => 'online'],
        ['key' => 'noncompliant', 'label' => 'Online (non-compliant)', 'count' => (int) $dh['online_noncompliant'], 'status' => 'online'],
        ['key' => 'offline', 'label' => 'Offline', 'count' => (int) $dh['offline'], 'status' => 'offline'],
        ['key' => 'pending', 'label' => 'Waiting to enroll', 'count' => (int) $dh['pending'], 'status' => 'pending'],
        ['key' => 'quarantined', 'label' => 'Quarantined', 'count' => (int) $dh['quarantined'], 'status' => 'quarantined'],
    ];
    $ringR = 52; $ringC = 2 * M_PI * $ringR; $ringAt = 0.0; $ringSegments = [];
    $nonZero = count(array_filter($dhRows, fn ($r) => $r['count'] > 0));
    foreach ($dhRows as $r) {
        if ($r['count'] <= 0 || $dhTotal <= 0) { continue; }
        $len = $r['count'] / $dhTotal * $ringC;
        $ringSegments[] = ['key' => $r['key'], 'len' => max(.5, $nonZero > 1 ? $len - 2 : $len), 'offset' => $ringAt];
        $ringAt += $len;
    }
    // Job runs of the last 7 days as stacked columns.
    $jobMax = max(1, (int) $trend->max(fn ($p) => (int) $p['success'] + (int) $p['failed']));
    $trendActive = (int) $trend->sum('active');
    $trendStep = 420 / max(1, $trend->count());
    $trendRange = $trend->isNotEmpty() ? $trend->first()['label'].' – '.$trend->last()['label'] : '';
    $canDevices = $can('devices.read');
    $recentDevices = $canDevices ? collect($recent_devices ?? [])->take(8) : null;
    $dayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
    $quick = array_values(array_filter([
        ['Enroll devices', 'plus', route('admin.enroll-devices'), $can('devices.write')],
        ['Create group', 'folder-plus', route('admin.groups.create-page'), $can('groups.write')],
        ['Workstation Protection', 'shield-check', route('admin.protection.overview'), $can('protection.view')],
        ['Helpdesk', 'life-buoy', route('admin.helpdesk.index'), $can('helpdesk.view')],
        ['Agent delivery', 'download', route('admin.agent'), $can('jobs.write')],
    ], fn (array $q): bool => $q[3]));
    $dotR = count($orbit) > 160 ? 2.4 : (count($orbit) > 60 ? 3 : 3.8);
    // The console panel is one block of fixed-width text, which the page translator cannot match: its words are translated here.
    $tr = fn (string $s): string => app(\App\Support\UiTextLocalizer::class)->translatePlain($s, app()->getLocale())['text'];
    $pad = fn (string $s, int $n): string => $s.str_repeat(' ', max(1, $n - mb_strlen($s)));
    $cut = fn (string $s, int $n): string => mb_strlen($s) > $n ? mb_substr($s, 0, $n - 1).'…' : $s;
@endphp
    <main class="cc-main cc-view" data-cc-view="overview" data-cc-refresh>
        <aside class="cc-side">
            <section class="cc-panel cc-glass" aria-labelledby="cc-areas">
                <h2 class="cc-h" id="cc-areas"><x-icon name="layers" :size="18" /> <span>Areas</span></h2>
                <ul class="cc-nav">
                    @if ($can('devices.read'))<li><a href="{{ route('admin.devices') }}"><x-icon name="monitor" :size="18" /> <span>Devices</span></a></li>@endif
                    @if ($can('groups.read'))<li><a href="{{ route('admin.groups') }}"><x-icon name="boxes" :size="18" /> <span>Groups</span> <span class="cc-count" translate="no">{{ count($groupOptions ?? []) }}</span></a></li>@endif
                    @if ($can('jobs.read'))<li><a href="{{ route('admin.jobs') }}"><x-icon name="zap" :size="18" /> <span>Jobs</span></a></li>@endif
                    @if ($can('policies.read'))<li><a href="{{ route('admin.policies') }}"><x-icon name="shield-check" :size="18" /> <span>Policies</span> <span class="cc-count" translate="no">{{ (int) $m['policies_total'] }}</span></a></li>@endif
                    @if ($can('packages.read'))<li><a href="{{ route('admin.packages') }}"><x-icon name="package" :size="18" /> <span>Software</span> <span class="cc-count" translate="no">{{ (int) $m['packages_total'] }}</span></a></li>@endif
                    @if ($power !== null)<li><a href="{{ route('admin.power.index') }}"><x-icon name="power" :size="18" /> <span>Power schedules</span></a></li>@endif
                </ul>
            </section>

            @if ($quick !== [])
                <section class="cc-panel cc-glass" aria-labelledby="cc-quick">
                    <h2 class="cc-h" id="cc-quick"><x-icon name="zap" :size="18" /> <span>Quick actions</span></h2>
                    <div class="cc-quick">
                        @foreach ($quick as [$label, $icon, $url])
                            <a href="{{ $url }}"><x-icon :name="$icon" :size="18" /> <span>{{ $label }}</span></a>
                        @endforeach
                    </div>
                </section>
            @endif

            <section class="cc-panel cc-glass" aria-labelledby="cc-server">
                <h2 class="cc-h" id="cc-server"><x-icon name="activity" :size="18" /> <span>Server resources</span></h2>
                @if ($serverResources === null)
                    <p class="cc-na">Shown to people who manage settings.</p>
                @else
                    @foreach ([['cpu', 'Processor load'], ['memory', 'Memory'], ['disk', 'Disk']] as [$key, $label])
                        @php $r = $serverResources[$key]; $tone = $r === null ? '' : ($r['percent'] >= 90 ? 'cc-bar--bad' : ($r['percent'] >= 75 ? 'cc-bar--warn' : '')); @endphp
                        <div class="cc-meter" data-cc-resource="{{ $key }}">
                            <div class="cc-meter-top"><span>{{ $label }}</span>
                                @if ($r === null)<span class="cc-na">Not available on this server</span>
                                @elseif ($key === 'cpu')<span translate="no">{{ $pct($r['percent']) }}</span>
                                @else<span translate="no">{{ $bytes($r['used']) }} / {{ $bytes($r['total']) }}</span>@endif
                            </div>
                            <div class="cc-bar {{ $tone }}"><i style="width: {{ $r['percent'] ?? 0 }}%"></i></div>
                        </div>
                    @endforeach
                @endif
            </section>

            @if ($attention !== [])
                <section class="cc-panel cc-glass" aria-labelledby="cc-attn">
                    <h2 class="cc-h" id="cc-attn"><x-icon name="triangle-alert" :size="18" /> <span>Needs attention</span></h2>
                    <ul class="cc-attn">
                        @foreach ($attention as [$text, $url])
                            <li>@if ($url)<a href="{{ $url }}"><x-icon name="arrow-right" :size="16" /> <span>{{ $text }}</span></a>@else<a><x-icon name="triangle-alert" :size="16" /> <span>{{ $text }}</span></a>@endif</li>
                        @endforeach
                    </ul>
                </section>
            @endif

            {{-- The device authentication notice of the classic page, shown once, here. --}}
            @if (! empty($deviceAuthWarning))
                <section class="cc-panel cc-glass" id="cc-device-auth" aria-labelledby="cc-auth-h">
                    <h2 class="cc-h" id="cc-auth-h"><x-icon name="key-round" :size="18" /> <span>{{ $unsigned === 0 ? 'Every device signs its requests.' : 'Device authentication' }}</span></h2>
                    @if ($unsigned === 0)
                        <p class="cc-note">Device sign-in is still in grace (compat) mode{{ $deviceAuthWarning['compat_until'] ? ' until '.$deviceAuthWarning['compat_until'] : '' }}, which no device needs. Switch to strict mode with <span class="cc-mono" translate="no">php artisan dms:device-auth required</span>.</p>
                    @else
                        <p class="cc-note"><span>Device authentication: {{ $unsigned }} device(s) have no request-signing key.</span></p>
                        <p class="cc-note">
                            @if ($deviceAuthWarning['legacy_allowed'])
                                <span>Compat mode accepts their unsigned requests{{ $deviceAuthWarning['compat_until'] ? ' until '.$deviceAuthWarning['compat_until'] : '' }}; after that they are rejected.</span>
                            @else
                                <span>Their requests are rejected. Re-enrol them with a new enrollment token.</span>
                            @endif
                            <span>Full list:</span> <span class="cc-mono" translate="no">php artisan dms:device-auth status</span>
                        </p>
                        @if ($canDevices && ! empty($deviceAuthWarning['unsigned']))
                            <ul class="cc-unsigned" translate="no">
                                @foreach ($deviceAuthWarning['unsigned'] as $unsignedDevice)
                                    <li>{{ $unsignedDevice['hostname'] ?? $unsignedDevice['id'] }} <span class="cc-mono">{{ $unsignedDevice['id'] }}</span></li>
                                @endforeach
                            </ul>
                        @endif
                    @endif
                </section>
            @endif
        </aside>

        <section class="cc-hero cc-glass" aria-label="Status">
            <span class="cc-hero-icon"><x-icon name="shield" :size="28" /></span>
            <div>
                <h1><span>{{ $greeting }}</span>@if ($firstName !== '')<span>,</span> <span translate="no">{{ $firstName }}</span>@endif</h1>
                <p>@if ($attention === [])DMS is operational and ready.@else{{ count($attention) }} item(s) need attention.@endif</p>
            </div>
            <div class="cc-hero-stats">
                <div class="cc-stat"><span class="cc-dot {{ $attention === [] ? '' : 'cc-dot--warn' }}"></span><div><b>{{ $attention === [] ? 'Operational' : 'Needs attention' }}</b><span>Refreshes every minute</span></div></div>
            </div>
            {{-- The Fleet orbit of the Groups page and the report the classic header offers. --}}
            <div class="cc-hero-actions">
                @if ($can('groups.read'))<a class="cc-btn" href="{{ route('admin.groups') }}#fleet-orbit"><x-icon name="circle-dashed" :size="16" /> <span>Fleet orbit</span></a>@endif
                <a class="cc-btn" href="{{ route('admin.dashboard.export') }}"><x-icon name="download" :size="16" /> <span>Export report</span></a>
            </div>
        </section>

        <div class="cc-center">
            <section class="cc-panel cc-glass" aria-labelledby="cc-graph-h">
                <h2 class="cc-h" id="cc-graph-h"><x-icon name="network" :size="18" /> <span>Control graph</span> <span class="cc-live"><span class="cc-dot"></span> <span>Live</span></span></h2>
                <p class="cc-sub">Every area DMS runs, with its live state. Select an area to open it.</p>
                <div class="cc-graph-wrap">
                    <svg class="cc-wires" data-cc-wires aria-hidden="true"></svg>
                    <div class="cc-graph" data-cc-graph>
                        @foreach ($nodes as $node)
                            @php $tag = $node['url'] ? 'a' : 'div'; $barTone = ['warn' => 'cc-bar--warn', 'bad' => 'cc-bar--bad'][$node['tone']] ?? ''; @endphp
                            <{{ $tag }} class="cc-node cc-n-{{ $node['key'] }}" data-cc-node @if ($node['url']) href="{{ $node['url'] }}" @endif>
                                <div class="cc-node-top">
                                    <x-icon :name="$node['icon']" :size="24" />
                                    <div><div class="cc-node-title">{{ $node['title'] }}</div>
                                        <div class="cc-node-state"><span class="cc-dot cc-dot--{{ $node['tone'] }}"></span> <span>{{ $toneWord[$node['tone']] }}</span></div></div>
                                </div>
                                <p class="cc-node-line">{{ $node['line'] }}</p>
                                <div class="cc-node-bar"><div class="cc-bar {{ $barTone }}"><i style="width: {{ $node['percent'] ?? 0 }}%"></i></div> <b translate="no">{{ $pct($node['percent']) }}</b></div>
                            </{{ $tag }}>
                        @endforeach
                        <div class="cc-core" data-cc-core>
                            @if ($orbit !== [])
                                <svg class="cc-orbit" viewBox="0 0 340 340" aria-label="Devices around the core" role="img">
                                    <circle cx="170" cy="170" r="108" class="cc-orbit-ring" />
                                    <circle cx="170" cy="170" r="158" class="cc-orbit-ring cc-orbit-ring--dash" />
                                    <g class="cc-orbit-spin">
                                        @foreach ($orbit as $o)
                                            <a href="{{ route('admin.devices.show', ['deviceId' => $o['id']]) }}"><circle cx="{{ $o['x'] }}" cy="{{ $o['y'] }}" r="{{ $dotR }}" class="cc-od cc-od--{{ $o['state'] }}"><title translate="no">{{ $o['name'] }}{{ $o['group'] ? ' · '.$o['group'] : '' }}</title></circle></a>
                                        @endforeach
                                    </g>
                                </svg>
                            @endif
                            <div>
                                <x-icon name="shield" :size="34" />
                                <b translate="no">{{ $brand['name'] }}</b>
                                <span>Core</span><br />
                                <em><span class="cc-dot {{ $attention === [] ? '' : 'cc-dot--warn' }}"></span> <span>{{ $attention === [] ? 'Active' : 'Attention' }}</span></em>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="cc-panel cc-glass" aria-labelledby="cc-fleet-h">
                <h2 class="cc-h" id="cc-fleet-h"><x-icon name="layout-grid" :size="18" /> <span>Fleet map</span></h2>
                <p class="cc-sub">One square per device. Select a square to open the device.</p>
                <div class="cc-fleet">
                    <div>
                        <div class="cc-dots" role="list" aria-label="Devices">
                            @if ($fleetDots === null)
                                <span class="cc-empty">Shown to people who may read devices.</span>
                            @endif
                            @forelse ($mapDots as $dot)
                                <a role="listitem" class="{{ $dot['state'] }}" href="{{ route('admin.devices.show', ['deviceId' => $dot['id']]) }}" title="{{ $dot['name'] }}" translate="no"><span class="cc-sr">{{ $dot['name'] }}</span></a>
                            @empty
                                @if ($fleetDots !== null)<span class="cc-empty">{{ $scoped ? 'No devices in this group' : 'No devices enrolled yet.' }}</span>@endif
                            @endforelse
                        </div>
                        @if ($total > count($dots))<p class="cc-note">{{ count($dots) }} of {{ $total }} devices shown</p>@endif
                        <p class="cc-note"><x-icon name="refresh-cw" :size="14" /> <span>Check-in window</span> <b translate="no">{{ (int) $m['online_window_minutes'] }} min</b></p>
                    </div>
                    {{-- Fleet health: every device counted once; its colors are the colors of the squares. --}}
                    <div class="cc-health" data-health-card>
                        <form method="get" action="{{ route('admin.dashboard') }}" class="cc-scope">
                            <select name="scope" aria-label="Device scope" title="Device scope" onchange="this.form.submit()">
                                <option value="" @selected(! $scoped)>All devices</option>
                                @foreach (($groupOptions ?? []) as $g)
                                    <option value="{{ $g['id'] }}" translate="no" @selected($scoped && (string) $scopeGroup->id === $g['id'])>{{ $g['name'] }}</option>
                                @endforeach
                            </select>
                            <noscript><button type="submit" class="cc-btn">Apply</button></noscript>
                        </form>
                        @if ($dhTotal === 0)
                            <p class="cc-empty">{{ $scoped ? 'No devices in this group' : 'No devices yet' }}</p>
                        @else
                            <div class="cc-ring">
                                <svg viewBox="0 0 140 140" aria-hidden="true" focusable="false">
                                    <circle class="cc-ring-track" cx="70" cy="70" r="{{ $ringR }}" />
                                    @foreach ($ringSegments as $seg)
                                        <circle class="cc-seg cc-seg--{{ $seg['key'] }}" cx="70" cy="70" r="{{ $ringR }}" stroke-dasharray="{{ round($seg['len'], 2) }} {{ round($ringC - $seg['len'], 2) }}" stroke-dashoffset="{{ round(-$seg['offset'], 2) }}" />
                                    @endforeach
                                </svg>
                                <div><b translate="no">{{ $dhTotal }}</b><span>{{ $dhTotal === 1 ? 'device' : 'devices' }}</span></div>
                            </div>
                            <ul class="cc-lg" aria-label="Device states" data-health-legend>
                                @foreach ($dhRows as $r)
                                    @if ($r['count'] > 0 || in_array($r['key'], ['online', 'offline'], true))
                                        <li>
                                            @php $tag = (! $scoped && $canDevices && $r['count'] > 0) ? 'a' : 'span'; @endphp
                                            <{{ $tag }} @if ($tag === 'a') href="{{ route('admin.devices', ['status' => $r['status']]) }}" @endif data-legend="{{ $r['key'] }}">
                                                <i class="cc-sw cc-sw--{{ $r['key'] }}"></i> <span class="cc-lg-n">{{ $r['label'] }}</span> <b translate="no">{{ $r['count'] }}</b> <em translate="no">{{ $pct($share($r['count'], $dhTotal)) }}</em>
                                            </{{ $tag }}>
                                        </li>
                                    @endif
                                @endforeach
                            </ul>
                            @if ($scoped)<p class="cc-note"><span>Showing the members of the group</span> <b translate="no">{{ $scopeGroup->name }}</b></p>@endif
                        @endif
                    </div>
                </div>
            </section>

            {{-- Security posture and scheduled power: the two areas whose numbers are not shown anywhere else on the board. --}}
            <div class="cc-duo">
                <section class="cc-panel cc-glass" aria-labelledby="cc-sec-h" data-security-card>
                    <h2 class="cc-h" id="cc-sec-h"><x-icon name="lock-keyhole" :size="18" /> <span>Security posture</span>@if (! empty(\App\Support\Navigation\NavContext::forRequest()->flags()['super'])) <a class="cc-open" href="{{ route('admin.security-hardening') }}"><span>Open</span> <x-icon name="arrow-right" :size="14" /></a>@endif</h2>
                    <div class="cc-gauge" data-security-gauge>
                        <svg viewBox="0 0 220 124" aria-hidden="true" focusable="false">
                            <path class="cc-gauge-track" d="M20 112 A90 90 0 0 1 200 112" pathLength="100" />
                            @if ($score > 0)<path class="cc-gauge-val cc-gauge-val--{{ $score >= 85 ? 'ok' : ($score >= 65 ? 'warn' : 'bad') }}" d="M20 112 A90 90 0 0 1 200 112" pathLength="100" stroke-dasharray="{{ max(0, min(100, $score)) }} 100" />@endif
                        </svg>
                        <div><b translate="no">{{ $pct($score) }}</b><span class="cc-pill cc-pill--{{ $score >= 85 ? 'ok' : ($score >= 65 ? 'warn' : 'bad') }}">{{ $score >= 85 ? 'Good' : 'Needs attention' }}</span></div>
                    </div>
                    <ul class="cc-facts">
                        <li><x-icon name="key-round" :size="16" /> <div><b>Command signing</b><span>@if ($m['last_key_rotation'])<span>Latest key:</span> <span translate="no">{{ \Illuminate\Support\Carbon::parse($m['last_key_rotation'])->locale(app()->getLocale())->isoFormat('ll') }}</span>@else<span>No key recorded</span>@endif</span></div></li>
                        <li><x-icon name="shield-check" :size="16" /> <div><b><span translate="no">{{ (int) ($m['replay_rejects'] ?? 0) }}</span> <span>replay attempts rejected</span></b></div></li>
                    </ul>
                </section>

                @if ($power !== null)
                    <section class="cc-panel cc-glass" aria-labelledby="cc-pow-h" data-power-card>
                        <h2 class="cc-h" id="cc-pow-h"><x-icon name="power" :size="18" /> <span>Scheduled power</span> <a class="cc-open" href="{{ route('admin.power.index') }}"><span>View all schedules</span> <x-icon name="arrow-right" :size="14" /></a></h2>
                        @if ($power['total'] === 0)
                            <p class="cc-empty">No power schedules yet. Create a schedule to wake PCs before people arrive and shut them down when the day ends.</p>
                            @if ($can('power.manage'))<a class="cc-btn" href="{{ route('admin.power.create') }}"><span>Create schedule</span></a>@endif
                        @else
                            <div class="cc-pstats">
                                <div><span>Active schedules</span><b translate="no">{{ $power['active'] }}</b></div>
                                <div><span>Targeted PCs</span><b translate="no">{{ $power['pcs'] }}</b></div>
                                <div><span>Next action</span>
                                    @if ($power['next'])<b class="cc-sm"><span>{{ $power['next']['action'] === 'wake' ? 'Wake' : 'Shut down' }}</span> <span>{{ $dayNames[$power['next']['day']] }}</span> <span translate="no">{{ $power['next']['time'] }}</span></b>
                                    @else<b class="cc-sm">None planned</b>@endif
                                </div>
                            </div>
                            <ul class="cc-sched" data-power-list>
                                @foreach ($power['list'] as $s)
                                    <li>
                                        <div>
                                            <a href="{{ route('admin.power.show', ['scheduleId' => $s['id']]) }}" translate="no">{{ $s['name'] }}</a>
                                            <span>@if (count($s['days']) === 7)<span>Every day</span>@else @foreach ($s['days'] as $d)<span>{{ $dayNames[$d] ?? '' }}</span>@if (! $loop->last), @endif @endforeach @endif
                                                @if ($s['wake'])· <span>Wake</span> <span translate="no">{{ $s['wake'] }}</span>@endif
                                                @if ($s['shutdown'])· <span>Shut down</span> <span translate="no">{{ $s['shutdown'] }}</span>@endif</span>
                                        </div>
                                        <em class="cc-pill cc-pill--{{ $s['enabled'] ? 'ok' : 'idle' }}">{{ $s['enabled'] ? 'On' : 'Off' }}</em>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </section>
                @endif
            </div>
        </div>

        <div class="cc-right">
            <section class="cc-panel cc-glass" aria-label="Console">
                <div class="cc-tabs" role="tablist">
                    <button type="button" role="tab" aria-selected="true" aria-controls="cc-t-jobs" id="cc-tab-jobs" data-cc-tab><x-icon name="zap" :size="16" /> <span>Jobs</span></button>
                    <button type="button" role="tab" aria-selected="false" aria-controls="cc-t-health" id="cc-tab-health" data-cc-tab tabindex="-1"><x-icon name="heart-pulse" :size="16" /> <span>Health</span></button>
                    <button type="button" role="tab" aria-selected="false" aria-controls="cc-t-devices" id="cc-tab-devices" data-cc-tab tabindex="-1"><x-icon name="monitor" :size="16" /> <span>Devices</span></button>
                </div>
                <div class="cc-term" role="tabpanel" id="cc-t-jobs" aria-labelledby="cc-tab-jobs" translate="no"><span class="p">dms$</span> jobs --latest
<span class="dim">{{ $pad($tr('TIME'), 7) }}{{ $pad($tr('STATUS'), 11) }}{{ $pad($tr('JOB'), 27) }}{{ $tr('PC') }}</span>
@forelse ($latestRuns as $run)
@php $cls = ['success' => 'ok', 'failed' => 'bad', 'running' => 'p', 'pending' => 'warn', 'acked' => 'warn'][$run['status']] ?? 'dim'; $job = $cut(trim($tr($run['title']).($run['detail'] ? ': '.$run['detail'] : '')), 26); @endphp
{{ $pad($time($run['at']), 7) }}<span class="{{ $cls }}">{{ $pad($tr($statusWord[$run['status']] ?? $run['status']), 11) }}</span>{{ $pad($job, 27) }}{{ $cut((string) ($run['device'] ?? '–'), 18) }}
@empty
<span class="dim">{{ $tr('no job runs yet') }}</span>
@endforelse
<span class="p">dms$</span> <span class="cc-caret"></span></div>
                <div class="cc-term" role="tabpanel" id="cc-t-health" aria-labelledby="cc-tab-health" hidden translate="no"><span class="p">dms$</span> health --last
@if ($systemHealth === null)
<span class="dim">{{ $tr('shown to people who manage settings') }}</span>
@elseif ($healthRows->isEmpty())
<span class="dim">{{ $tr('no health check has run yet') }}</span>
@else
@foreach ($healthRows as $row)
@php $cls = ['pass' => 'ok', 'warn' => 'warn', 'fail' => 'bad'][$row['status']] ?? 'dim'; @endphp
<span class="{{ $cls }}">{{ $pad($tr(strtoupper($row['status'])), 7) }}</span>{{ $cut($tr($row['label']), 46) }}
@if ($row['status'] !== 'pass' && ! empty($row['detail']))
<span class="dim">{{ str_repeat(' ', 7) }}{{ $cut((string) $row['detail'], 46) }}</span>
@endif
@endforeach
<span class="dim">{{ $tr('checked') }} {{ $systemHealth['at'] ? $day($systemHealth['at']).' '.$time($systemHealth['at']) : '' }}</span>
@endif
<span class="p">dms$</span> <span class="cc-caret"></span></div>
                <div class="cc-term" role="tabpanel" id="cc-t-devices" aria-labelledby="cc-tab-devices" hidden translate="no" data-recent-devices><span class="p">dms$</span> devices --recent
@if ($recentDevices === null)
<span class="dim">{{ $tr('shown to people who may read devices') }}</span>
@elseif ($recentDevices->isEmpty())
<span class="dim">{{ $tr('no devices enrolled yet') }}</span>
@else
<span class="dim">{{ $pad($tr('SEEN'), 8) }}{{ $pad($tr('STATE'), 13) }}{{ $pad($tr('DEVICE'), 19) }}{{ $tr('OS') }}</span>
@foreach ($recentDevices as $device)
@php $presence = $device->presence(); $cls = ['online' => 'ok', 'quarantined' => 'bad', 'pending' => 'warn'][$presence] ?? 'dim'; $host = $cut((string) $device->hostname, 18); $osName = $cut((string) \Illuminate\Support\Str::of((string) ($device->os_name ?: $device->os_version))->replaceStart('Microsoft ', ''), 18); @endphp
{{ $pad($device->last_seen_at ? $time($device->last_seen_at) : '–', 8) }}<span class="{{ $cls }}">{{ $pad($tr($presence), 13) }}</span><a href="{{ route('admin.devices.show', $device->id) }}">{{ $host }}</a>{{ str_repeat(' ', max(1, 19 - mb_strlen($host))) }}<span class="dim">{{ $osName }}</span>
@endforeach
@endif
<span class="p">dms$</span> <span class="cc-caret"></span></div>
                @if ($can('jobs.read'))<a class="cc-more" id="cc-more-jobs" href="{{ route('admin.jobs') }}"><span>View all job runs</span> <x-icon name="arrow-right" :size="14" /></a>@endif
                @if ($can('settings.manage'))<a class="cc-more" id="cc-more-health" href="{{ route('admin.health-check') }}" hidden><span>@if ($systemHealth && $systemHealth['at']){{ $systemHealth['at']->diffForHumans() }}@else Open health check @endif</span> <x-icon name="arrow-right" :size="14" /></a>@endif
                @if ($canDevices)<a class="cc-more" id="cc-more-devices" href="{{ route('admin.devices') }}" hidden><span>View all devices</span> <x-icon name="arrow-right" :size="14" /></a>@endif
            </section>

            {{-- Job runs of the last 7 days: stacked columns (succeeded under failed) and the success rate. --}}
            <section class="cc-panel cc-glass" aria-labelledby="cc-jobs-h" data-job-activity-card>
                <h2 class="cc-h" id="cc-jobs-h"><x-icon name="chart-no-axes-column" :size="18" /> <span>Job run activity</span> <span class="cc-live" data-job-success-rate><span>Success rate</span> <b translate="no">{{ $pct($successRate) }}</b></span></h2>
                <p class="cc-sub" translate="no">{{ $trendRange }}</p>
                <svg class="cc-chart" viewBox="0 0 420 150" aria-hidden="true" focusable="false" data-job-chart>
                    <line class="cc-chart-base" x1="0" x2="420" y1="112" y2="112" />
                    @foreach ($trend as $i => $point)
                        @php
                            $ok = (int) $point['success']; $bad = (int) $point['failed']; $sum = $ok + $bad;
                            $cx = $trendStep * ($i + .5); $x = $cx - 15;
                            $hOk = $ok > 0 ? max(3, $ok / $jobMax * 86) : 0; $hBad = $bad > 0 ? max(3, $bad / $jobMax * 86) : 0;
                            $yOk = 112 - $hOk; $yBad = $yOk - ($ok > 0 && $bad > 0 ? 2 : 0) - $hBad;
                        @endphp
                        @if ($ok > 0)<rect class="cc-b-ok" x="{{ round($x, 1) }}" y="{{ round($yOk, 1) }}" width="30" height="{{ round($hOk, 1) }}" rx="4" />@endif
                        @if ($bad > 0)<rect class="cc-b-bad" x="{{ round($x, 1) }}" y="{{ round($yBad, 1) }}" width="30" height="{{ round($hBad, 1) }}" rx="4" />@endif
                        <text x="{{ round($cx, 1) }}" y="{{ round(($sum > 0 ? ($bad > 0 ? $yBad : $yOk) : 112) - 6, 1) }}" text-anchor="middle" translate="no">{{ $sum }}</text>
                        <text class="cc-chart-day" x="{{ round($cx, 1) }}" y="132" text-anchor="middle" translate="no">{{ $point['label'] }}</text>
                    @endforeach
                </svg>
                <div class="cc-legend">
                    <span><i class="cc-sw cc-sw--online"></i> <span>Succeeded</span> <b translate="no">{{ $trendOk }}</b></span>
                    <span><i class="cc-sw cc-sw--quarantined"></i> <span>Failed</span> <b translate="no">{{ $trendFailed }}</b></span>
                    @if ($trendActive > 0)<span><span>Still active</span> <b translate="no">{{ $trendActive }}</b></span>@endif
                </div>
            </section>

            <section class="cc-panel cc-glass" aria-labelledby="cc-stream-h">
                <h2 class="cc-h" id="cc-stream-h"><x-icon name="activity" :size="18" /> <span>Activity stream</span> <span class="cc-live"><span class="cc-dot"></span> <span>Live</span></span></h2>
                <p class="cc-audit" data-audit-card><b translate="no">{{ (int) ($m['audit_events'] ?? 0) }}</b> <span>Total audit events</span></p>
                @if ($recentActivity === null)
                    <p class="cc-empty">Shown to people who may read the audit log.</p>
                @elseif ($recentActivity === [])
                    <p class="cc-empty">No activity yet. Changes made in DMS are recorded here.</p>
                @else
                    <ul class="cc-stream">
                        @foreach ($recentActivity as $ev)
                            <li>
                                <time translate="no" datetime="{{ $ev['at']?->toIso8601String() }}">{{ $time($ev['at']) }}</time>
                                <x-icon :name="$ev['icon']" :size="16" />
                                <span>
                                    @if ($ev['label'] !== null)<b>{{ $ev['label'] }}</b>@else<b class="font-mono" translate="no">{{ $ev['action'] }}</b>@endif
                                    @if (($ev['count'] ?? 1) > 1)<span class="cc-who" translate="no"> ×{{ $ev['count'] }}</span>@endif
                                    @if ($ev['actor'] !== null)<br /><span class="cc-who" translate="no">{{ $ev['actor'] }}</span>@endif
                                </span>
                            </li>
                        @endforeach
                    </ul>
                    <a class="cc-more" href="{{ route('admin.audit') }}"><span>View activity history</span> <x-icon name="arrow-right" :size="14" /></a>
                @endif
            </section>
        </div>
    </main>
