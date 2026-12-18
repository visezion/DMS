{{--
    The Command Center board: what needs attention, server resources, the greeting, the control graph with the orbit of PCs,
    the fleet map, the Jobs / Health / Fleet console and the activity stream. Shown on the Command Center (admin/command-center)
    and, in the modern view, as the Overview home screen (partials/modern-desk/overview), so both stay the same.
    It reads the Overview data of DashboardController (dashboard and commandCenter): $metrics, $charts, $ops, $securityScore,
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
            'line' => $power === null ? 'Not available for your role' : ((int) $power['active'] > 0 ? (int) $power['active'].' schedule(s) on, '.(int) $power['pcs'].' PC(s)' : 'No schedule is on'),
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
                    @if ($can('devices.read'))<li><a href="{{ route('admin.devices') }}"><x-icon name="monitor" :size="18" /> <span>Devices</span> <span class="cc-count" translate="no">{{ $total }}</span></a></li>@endif
                    @if ($can('groups.read') || $can('devices.read'))<li><a href="{{ route('admin.groups') }}"><x-icon name="boxes" :size="18" /> <span>Groups</span> <span class="cc-count" translate="no">{{ count($groupOptions ?? []) }}</span></a></li>@endif
                    @if ($can('jobs.read'))<li><a href="{{ route('admin.jobs') }}"><x-icon name="zap" :size="18" /> <span>Jobs</span> <span class="cc-count" translate="no">{{ $activeJobs }}</span></a></li>@endif
                    @if ($can('policies.read'))<li><a href="{{ route('admin.policies') }}"><x-icon name="shield-check" :size="18" /> <span>Policies</span> <span class="cc-count" translate="no">{{ (int) $m['policies_total'] }}</span></a></li>@endif
                    @if ($can('packages.read'))<li><a href="{{ route('admin.packages') }}"><x-icon name="package" :size="18" /> <span>Software</span> <span class="cc-count" translate="no">{{ (int) $m['packages_total'] }}</span></a></li>@endif
                    @if ($power !== null)<li><a href="{{ route('admin.power.index') }}"><x-icon name="power" :size="18" /> <span>Power schedules</span> <span class="cc-count" translate="no">{{ (int) $power['total'] }}</span></a></li>@endif
                </ul>
            </section>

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
        </aside>

        <section class="cc-hero cc-glass" aria-label="Status">
            <span class="cc-hero-icon"><x-icon name="shield" :size="28" /></span>
            <div>
                <h1><span>{{ $greeting }}</span>@if ($firstName !== '')<span>,</span> <span translate="no">{{ $firstName }}</span>@endif</h1>
                <p>@if ($attention === [])DMS is operational and ready.@else{{ count($attention) }} item(s) need attention.@endif</p>
            </div>
            <div class="cc-hero-stats">
                <div class="cc-stat"><span class="cc-dot {{ $attention === [] ? '' : 'cc-dot--warn' }}"></span><div><b>{{ $attention === [] ? 'Operational' : 'Needs attention' }}</b><span>{{ $healthCounted > 0 ? $healthPass.' of '.$healthCounted.' checks passed' : 'No health check yet' }}</span></div></div>
                <div class="cc-stat"><x-icon name="monitor-check" :size="22" /><div><b>{{ $online }} online</b><span>{{ $total }} managed devices</span></div></div>
                <div class="cc-stat"><x-icon name="zap" :size="22" /><div><b>{{ $activeJobs }} active jobs</b><span>{{ $running }} running right now</span></div></div>
            </div>
            @if (! empty($ccBoardActions))
                {{-- On the modern Overview: the way to the full-screen Command Center and the report the classic header offers. --}}
                <div class="cc-hero-actions">
                    <a class="cc-btn" href="{{ route('admin.command-center') }}"><x-icon name="layout-grid" :size="16" /> <span>Command Center</span></a>
                    <a class="cc-btn" href="{{ route('admin.dashboard.export') }}"><x-icon name="download" :size="16" /> <span>Export report</span></a>
                </div>
            @endif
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
                            @forelse ($dots as $dot)
                                <a role="listitem" class="{{ $dot['state'] }}" href="{{ route('admin.devices.show', ['deviceId' => $dot['id']]) }}" title="{{ $dot['name'] }}" translate="no"><span class="cc-sr">{{ $dot['name'] }}</span></a>
                            @empty
                                @if ($fleetDots !== null)<span class="cc-empty">No devices enrolled yet.</span>@endif
                            @endforelse
                        </div>
                        <div class="cc-legend">
                            <span><i class="cc-sw" style="background:var(--cc-cyan)"></i> <span>Online</span></span>
                            <span><i class="cc-sw" style="background:var(--cc-idle);opacity:.6"></i> <span>Offline</span></span>
                            <span><i class="cc-sw" style="background:var(--cc-warn)"></i> <span>Waiting to enroll</span></span>
                            <span><i class="cc-sw" style="background:var(--cc-bad)"></i> <span>Quarantined</span></span>
                            @if ($total > count($dots))<span>{{ count($dots) }} of {{ $total }} devices shown</span>@endif
                        </div>
                    </div>
                    <ul class="cc-kv">
                        <li><span class="cc-dot"></span> <span>Fleet</span> <b>{{ $total === 0 ? 'Empty' : ($quarantined > 0 ? 'Attention' : 'Healthy') }}</b></li>
                        <li><x-icon name="monitor-check" :size="16" /> <span>Online</span> <b translate="no">{{ $online }}</b></li>
                        <li><x-icon name="monitor" :size="16" /> <span>Offline</span> <b translate="no">{{ $offline }}</b></li>
                        <li><x-icon name="clock" :size="16" /> <span>Waiting to enroll</span> <b translate="no">{{ $pending }}</b></li>
                        <li><x-icon name="zap" :size="16" /> <span>Job success, 7 days</span> <b translate="no">{{ $pct($successRate) }}</b></li>
                        <li><x-icon name="refresh-cw" :size="16" /> <span>Check-in window</span> <b>{{ (int) $m['online_window_minutes'] }} min</b></li>
                    </ul>
                </div>
            </section>
        </div>

        <div class="cc-right">
            <section class="cc-panel cc-glass" aria-label="Console">
                <div class="cc-tabs" role="tablist">
                    <button type="button" role="tab" aria-selected="true" aria-controls="cc-t-jobs" id="cc-tab-jobs" data-cc-tab><x-icon name="zap" :size="16" /> <span>Jobs</span></button>
                    <button type="button" role="tab" aria-selected="false" aria-controls="cc-t-health" id="cc-tab-health" data-cc-tab tabindex="-1"><x-icon name="heart-pulse" :size="16" /> <span>Health</span></button>
                    <button type="button" role="tab" aria-selected="false" aria-controls="cc-t-fleet" id="cc-tab-fleet" data-cc-tab tabindex="-1"><x-icon name="monitor" :size="16" /> <span>Fleet</span></button>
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
@endforeach
<span class="dim">{{ $tr('checked') }} {{ $systemHealth['at'] ? $day($systemHealth['at']).' '.$time($systemHealth['at']) : '' }}</span>
@endif
<span class="p">dms$</span> <span class="cc-caret"></span></div>
                <div class="cc-term" role="tabpanel" id="cc-t-fleet" aria-labelledby="cc-tab-fleet" hidden translate="no"><span class="p">dms$</span> fleet --summary
{{ $pad($tr('managed'), 15) }}{{ $total }}
{{ $pad($tr('online'), 15) }}<span class="ok">{{ $online }}</span>
{{ $pad($tr('offline'), 15) }}<span class="dim">{{ $offline }}</span>
{{ $pad($tr('enrolling'), 15) }}<span class="warn">{{ $pending }}</span>
{{ $pad($tr('quarantined'), 15) }}<span class="{{ $quarantined > 0 ? 'bad' : 'dim' }}">{{ $quarantined }}</span>
{{ $pad($tr('compliance'), 15) }}{{ $complianceRate === null ? '–' : round($complianceRate).'%' }}
{{ $pad($tr('security'), 15) }}{{ $score }}%
{{ $pad($tr('policies'), 15) }}{{ (int) $m['policies_total'] }}
{{ $pad($tr('packages'), 15) }}{{ (int) $m['packages_total'] }}
<span class="p">dms$</span> <span class="cc-caret"></span></div>
                @if ($can('jobs.read'))<a class="cc-more" href="{{ route('admin.jobs') }}"><span>Open jobs</span> <x-icon name="arrow-right" :size="14" /></a>@endif
            </section>

            <section class="cc-panel cc-glass" aria-labelledby="cc-stream-h">
                <h2 class="cc-h" id="cc-stream-h"><x-icon name="activity" :size="18" /> <span>Activity stream</span> <span class="cc-live"><span class="cc-dot"></span> <span>Live</span></span></h2>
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
