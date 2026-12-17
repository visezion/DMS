{{--
    Modern view, Overview: the "DMS OS" home screen. Included by admin/dashboard.blade.php, so it reads that view's numbers
    ($total, $online, $offline, $activeJobs, $jobTrend, $securityScore, $complianceRate, $attention, $quick, $recent_devices,
    $latestRuns, $recentActivity ...). Real numbers only, nothing invented. Shown only in the modern view (.mu-only); the classic
    page below it stays the same, and the modern skin hides only the parts this screen already shows.
--}}
@php
    $muHour = (int) now()->format('G');
    $muGreeting = $muHour < 12 ? 'Good morning' : ($muHour < 18 ? 'Good afternoon' : 'Good evening');
    $muFirst = trim((string) \Illuminate\Support\Str::before(trim((string) ($user?->name ?? '')), ' '));

    // Workspaces: the menu groups this person may open (the same gates as the dock), each opening its first page.
    $muNavContext = \App\Support\Navigation\NavContext::forRequest();
    $muWorkspaces = collect(\App\Support\Navigation\AdminNavigation::visible($muNavContext->canClosure(), $muNavContext->flags()))
        ->filter(fn (array $g): bool => empty($g['flat']) && ! empty($g['items']))
        ->map(fn (array $g): array => ['label' => (string) $g['label'], 'icon' => (string) $g['icon'], 'url' => route($g['items'][0]['route']).(! empty($g['items'][0]['fragment']) ? '#'.$g['items'][0]['fragment'] : '')])
        ->take(9)->values();

    // Fleet map: DMS in the middle, the most recently seen PCs around it.
    $muSlots = ['w', 'e', 's', 'n', 'nw', 'ne', 'sw', 'se'];
    $muNodes = collect($recent_devices ?? [])->take(count($muSlots))->values();
    $muLinePoint = ['w' => [100, 150], 'e' => [500, 150], 's' => [300, 250], 'n' => [300, 50], 'nw' => [100, 50], 'ne' => [500, 50], 'sw' => [100, 250], 'se' => [500, 250]];

    // Job activity: finished runs per day as a smooth line over the same 7 days as the classic chart.
    $muPoints = $jobTrend->values()->map(fn ($p): array => ['label' => (string) $p['label'], 'v' => (int) $p['success'] + (int) $p['failed']])->all();
    $muW = 880; $muH = 220; $muL = 40; $muR = 862; $muTop = 26; $muBase = 192;
    $muN = count($muPoints);
    $muXY = [];
    foreach ($muPoints as $i => $p) {
        $x = $muN > 1 ? $muL + ($muR - $muL) * $i / ($muN - 1) : ($muL + $muR) / 2;
        $y = $muBase - ($muBase - $muTop) * ($p['v'] / max(1, $jobNice));
        $muXY[] = [round($x, 2), round($y, 2)];
    }
    $muLine = '';
    foreach ($muXY as $i => [$x, $y]) {
        if ($i === 0) { $muLine = 'M'.$x.' '.$y; continue; }
        [$x0, $y0] = $muXY[$i - 2] ?? $muXY[$i - 1];
        [$x1, $y1] = $muXY[$i - 1];
        [$x3, $y3] = $muXY[$i + 1] ?? [$x, $y];
        $c1x = $x1 + ($x - $x0) / 6; $c1y = max($muTop, min($muBase, $y1 + ($y - $y0) / 6));
        $c2x = $x - ($x3 - $x1) / 6; $c2y = max($muTop, min($muBase, $y - ($y3 - $y1) / 6));
        $muLine .= sprintf(' C%.2f %.2f %.2f %.2f %.2f %.2f', $c1x, $c1y, $c2x, $c2y, $x, $y);
    }
    $muArea = $muXY === [] ? '' : $muLine.' L'.end($muXY)[0].' '.$muBase.' L'.$muXY[0][0].' '.$muBase.' Z';

    $muAttention = array_slice($attention, 0, 4);
    $muTiles = array_slice($quick, 0, 3);
    $muRuns = array_slice($latestRuns ?? [], 0, 5);
    $muLogs = is_array($recentActivity ?? null) ? array_slice($recentActivity, 0, 5) : null;
    $muToneIcon = ['danger' => 'circle-x', 'warning' => 'triangle-alert', 'info' => 'clock', 'neutral' => 'monitor', 'success' => 'circle-check'];
@endphp

<section class="mu-only mu-desk" data-mu-desk="overview" aria-label="Fleet overview">
    {{-- Workspaces: every app of DMS, and the fleet in four numbers. --}}
    <aside class="mu-desk__side mu-glass">
        <p class="mu-desk__side-title"><x-icon name="layers" :size="18" /> <span>Workspaces</span></p>
        <nav class="mu-desk__spaces" aria-label="Workspaces">
            <a class="is-active" href="{{ route('admin.dashboard') }}" aria-current="page"><x-icon name="layout-dashboard" :size="18" /> <span>Fleet overview</span></a>
            @foreach ($muWorkspaces as $space)
                <a href="{{ $space['url'] }}"><x-icon :name="$space['icon']" :size="18" /> <span>{{ $space['label'] }}</span></a>
            @endforeach
        </nav>
        <p class="mu-desk__side-title mu-desk__side-title--rule"><x-icon name="monitor" :size="18" /> <span>Fleet status</span></p>
        <ul class="mu-desk__fleet">
            <li><span class="mu-dot" data-tone="success"></span><span translate="no">{{ $total }}</span> <span>managed</span></li>
            <li><span class="mu-dot" data-tone="success"></span><span translate="no">{{ $online }}</span> <span>online</span></li>
            <li><span class="mu-dot" data-tone="danger"></span><span translate="no">{{ $offline }}</span> <span>offline</span></li>
            <li><span class="mu-dot" data-tone="ring"></span><span translate="no">{{ $activeJobs }}</span> <span>active jobs</span></li>
        </ul>
        <div class="mu-desk__bars">
            <p><span>Policy compliance</span> <span translate="no">{{ $complianceRate !== null ? $pct($complianceRate) : '–' }}</span></p>
            <span class="mu-bar"><span style="width: {{ $complianceRate !== null ? max(0, min(100, (float) $complianceRate)) : 0 }}%"></span></span>
            <p><span>Security score</span> <span translate="no">{{ $pct($securityScore) }}</span></p>
            <span class="mu-bar" data-tone="{{ $securityTone }}"><span style="width: {{ max(0, min(100, $securityScore)) }}%"></span></span>
        </div>
    </aside>

    {{-- Greeting and the three numbers that matter first. --}}
    <header class="mu-desk__hello mu-glass">
        <span class="mu-desk__hello-icon"><x-icon name="monitor" :size="30" /></span>
        <div class="mu-desk__hello-text">
            <h2><span>{{ $muGreeting }}</span>@if ($muFirst !== '')<span>,</span> <span translate="no">{{ $muFirst }}</span>@endif</h2>
            <p>DMS fleet overview</p>
        </div>
        <ul class="mu-desk__hello-stats">
            <li><span class="mu-dot" data-tone="success"></span><x-icon name="monitor" :size="18" /> <span>Online</span> <strong translate="no">{{ $online }}</strong></li>
            <li><x-icon name="triangle-alert" :size="18" class="mu-warn" /> <span>Needs attention</span> <strong translate="no">{{ $attentionCount }}</strong></li>
            <li><x-icon name="layers" :size="18" /> <span>Active jobs</span> <strong translate="no">{{ $activeJobs }}</strong></li>
        </ul>
        <div class="mu-desk__hello-actions">
            <a class="mu-chipbtn" href="{{ route('admin.command-center') }}"><x-icon name="layout-grid" :size="15" /> <span>Command Center</span></a>
            <a class="mu-chipbtn" href="{{ route('admin.dashboard.export') }}"><x-icon name="download" :size="15" /> <span>Export report</span></a>
        </div>
    </header>

    <div class="mu-desk__center">
        {{-- Fleet map: DMS in the middle, the latest PCs around it. --}}
        <section class="mu-desk__map mu-glass" aria-labelledby="mu-desk-map-title">
            <div class="mu-desk__head">
                <x-icon name="network" :size="22" />
                <div>
                    <h3 id="mu-desk-map-title">Fleet Command Center</h3>
                    <p>Devices, policies and operations across your fleet.</p>
                </div>
                <a class="mu-live" href="{{ route('admin.command-center') }}"><span class="mu-dot" data-tone="success"></span> <span>Live</span></a>
            </div>
            <div class="mu-topo" data-count="{{ $muNodes->count() }}">
                <svg class="mu-topo__lines" viewBox="0 0 600 300" preserveAspectRatio="none" aria-hidden="true" focusable="false">
                    @foreach ($muNodes as $i => $node)
                        @php [$lx, $ly] = $muLinePoint[$muSlots[$i]]; @endphp
                        <line x1="300" y1="150" x2="{{ $lx }}" y2="{{ $ly }}" vector-effect="non-scaling-stroke" />
                    @endforeach
                </svg>
                <div class="mu-topo__core">
                    <x-icon name="server" :size="30" />
                    <strong>DMS Core</strong>
                    <span>Device Management</span>
                    <span class="mu-topo__state"><span class="mu-dot" data-tone="success"></span> <span>Online</span></span>
                </div>
                @foreach ($muNodes as $i => $node)
                    @php [$nTone, $nText] = $statusBadge($node->presence()); @endphp
                    @if ($canDevices)
                        <a class="mu-topo__node" data-slot="{{ $muSlots[$i] }}" href="{{ route('admin.devices.show', $node->id) }}">
                    @else
                        <div class="mu-topo__node" data-slot="{{ $muSlots[$i] }}">
                    @endif
                        <x-icon name="monitor" :size="26" />
                        <span class="mu-topo__name"><strong translate="no">{{ $node->hostname }}</strong><span class="mu-topo__state"><span class="mu-dot" data-tone="{{ $nTone }}"></span> <span>{{ $nText }}</span></span></span>
                    @if ($canDevices)</a>@else</div>@endif
                @endforeach
                @if ($muNodes->isEmpty())
                    <p class="mu-topo__empty">No devices yet. Enroll a computer and it appears here.</p>
                @endif
            </div>
        </section>

        {{-- Job activity: finished runs per day. --}}
        <section class="mu-desk__jobs mu-glass" aria-labelledby="mu-desk-jobs-title">
            <div class="mu-desk__head">
                <x-icon name="calendar" :size="22" />
                <div>
                    <h3 id="mu-desk-jobs-title">Job activity</h3>
                    <p>Finished job runs over the last 7 days.</p>
                </div>
                @if ($rate7 !== null)
                    <span class="mu-live"><x-icon name="circle-check" :size="15" class="mu-ok" /> <span translate="no">{{ $pct($rate7) }}</span> <span>job success</span></span>
                @endif
            </div>
            @if ($muN > 0)
                <svg class="mu-linechart" viewBox="0 0 {{ $muW }} {{ $muH }}" aria-hidden="true" focusable="false">
                    <defs>
                        <linearGradient id="mu-area-fill" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0" stop-color="rgb(var(--acc))" stop-opacity=".38" />
                            <stop offset="1" stop-color="rgb(var(--acc))" stop-opacity="0" />
                        </linearGradient>
                    </defs>
                    @for ($t = 0; $t <= $jobNice; $t += $tickStep)
                        @php $ty = round($muBase - ($muBase - $muTop) * ($t / max(1, $jobNice)), 2); @endphp
                        <line class="mu-linechart__grid" x1="{{ $muL }}" x2="{{ $muR }}" y1="{{ $ty }}" y2="{{ $ty }}" />
                        <text class="mu-linechart__axis" x="{{ $muL - 8 }}" y="{{ $ty + 4 }}" text-anchor="end" translate="no">{{ $t }}</text>
                    @endfor
                    <path class="mu-linechart__area" d="{{ $muArea }}" fill="url(#mu-area-fill)" />
                    <path class="mu-linechart__line" d="{{ $muLine }}" />
                    @foreach ($muXY as $i => [$x, $y])
                        <circle class="mu-linechart__pt" cx="{{ $x }}" cy="{{ $y }}" r="5" />
                        <text class="mu-linechart__val" x="{{ $x }}" y="{{ $y - 11 }}" text-anchor="middle" translate="no">{{ $muPoints[$i]['v'] }}</text>
                        <text class="mu-linechart__axis" x="{{ $x }}" y="{{ $muH - 4 }}" text-anchor="middle" translate="no">{{ $muPoints[$i]['label'] }}</text>
                    @endforeach
                </svg>
            @endif
            <table class="sr-only">
                <caption>Finished job runs per day</caption>
                <tbody>
                    @foreach ($muPoints as $p)
                        <tr><th scope="row" translate="no">{{ $p['label'] }}</th><td translate="no">{{ $p['v'] }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    </div>

    <div class="mu-desk__right">
        {{-- Security, jobs and the log, as tabs in one panel. --}}
        <section class="mu-desk__sec mu-glass" data-mu-tabs aria-label="Security, jobs and logs">
            <div class="mu-segs" role="tablist" aria-label="Security, jobs and logs">
                <button type="button" role="tab" id="mu-tab-sec" aria-controls="mu-panel-sec" aria-selected="true"><x-icon name="shield" :size="17" /> <span>Security</span></button>
                <button type="button" role="tab" id="mu-tab-jobs" aria-controls="mu-panel-jobs" aria-selected="false" tabindex="-1"><x-icon name="layers" :size="17" /> <span>Jobs</span></button>
                @if ($muLogs !== null)
                    <button type="button" role="tab" id="mu-tab-logs" aria-controls="mu-panel-logs" aria-selected="false" tabindex="-1"><x-icon name="file-text" :size="17" /> <span>Logs</span></button>
                @endif
            </div>
            <div class="mu-panel" role="tabpanel" id="mu-panel-sec" aria-labelledby="mu-tab-sec">
                <a class="mu-ring" href="{{ route('admin.security-hardening') }}" data-tone="{{ $securityTone }}">
                    <svg viewBox="0 0 120 120" aria-hidden="true" focusable="false">
                        <circle class="mu-ring__track" cx="60" cy="60" r="50" pathLength="100" />
                        <circle class="mu-ring__val" cx="60" cy="60" r="50" pathLength="100" stroke-dasharray="{{ round(max(0, min(100, $securityScore)) * 0.75, 2) }} 100" />
                    </svg>
                    <span class="mu-ring__mid"><strong translate="no">{{ $pct($securityScore) }}</strong><span>Security score</span></span>
                </a>
                <ul class="mu-facts">
                    <li><x-icon name="shield-check" :size="22" /><span><strong translate="no">{{ $complianceRate !== null ? $pct($complianceRate) : '–' }}</strong><span>Policy compliance</span></span></li>
                    <li><x-icon name="key-round" :size="22" /><span><strong>Command signing</strong><span>@if ($metrics['last_key_rotation'] ?? null)<span>Latest key:</span> <span translate="no">{{ \Illuminate\Support\Carbon::parse($metrics['last_key_rotation'])->locale(app()->getLocale())->isoFormat('ll') }}</span>@else<span>No key rotation recorded</span>@endif</span></span></li>
                    <li><x-icon name="refresh-cw" :size="22" /><span><strong translate="no">{{ (int) ($metrics['replay_rejects'] ?? 0) }}</strong><span>replay attempts rejected</span></span></li>
                </ul>
            </div>
            <div class="mu-panel" role="tabpanel" id="mu-panel-jobs" aria-labelledby="mu-tab-jobs" hidden>
                @if ($muRuns === [])
                    <p class="mu-panel__empty">No job runs yet</p>
                @else
                    <ul class="mu-list">
                        @foreach ($muRuns as $run)
                            @php [$rTone, $rText] = $statusBadge($run['status']); @endphp
                            <li>
                                <x-icon :name="$muToneIcon[$rTone] ?? 'circle-dashed'" :size="17" data-tone="{{ $rTone }}" />
                                <span class="mu-list__main">
                                    @if ($can('jobs.read') && $run['job_id'])<a href="{{ route('admin.jobs.show', ['jobId' => $run['job_id']]) }}">{{ $run['title'] }}</a>@else<span>{{ $run['title'] }}</span>@endif
                                    <span class="mu-list__meta"><span translate="no">{{ $run['device'] ?? '–' }}</span> · <span>{{ $rText }}</span></span>
                                </span>
                                <span class="mu-list__meta" translate="no">{{ $fmtDate($run['at']) }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
            @if ($muLogs !== null)
                <div class="mu-panel" role="tabpanel" id="mu-panel-logs" aria-labelledby="mu-tab-logs" hidden>
                    @if ($muLogs === [])
                        <p class="mu-panel__empty">No activity yet</p>
                    @else
                        <ul class="mu-list">
                            @foreach ($muLogs as $ev)
                                <li>
                                    <x-icon :name="$ev['icon']" :size="17" />
                                    <span class="mu-list__main">@if ($ev['label'] !== null)<span>{{ $ev['label'] }}</span>@else<span class="font-mono" translate="no">{{ $ev['action'] }}</span>@endif</span>
                                    <span class="mu-list__meta" translate="no">{{ $fmtDate($ev['at']) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif
        </section>

        {{-- Needs attention: only what is true right now. --}}
        <section class="mu-desk__attn mu-glass" aria-labelledby="mu-desk-attn-title">
            <div class="mu-desk__head">
                <x-icon name="triangle-alert" :size="22" />
                <div><h3 id="mu-desk-attn-title">Needs attention</h3></div>
                @if ($attentionCount > count($muAttention))
                    <a class="mu-live" href="#ov-attention"><span>All</span> <span translate="no">{{ $attentionCount }}</span></a>
                @endif
            </div>
            @if ($muAttention === [])
                <p class="mu-panel__empty"><x-icon name="circle-check" :size="18" class="mu-ok" /> <span>Nothing needs attention right now.</span></p>
            @else
                <ul class="mu-attn">
                    @foreach ($muAttention as $item)
                        <li>
                            @if ($item['show'])<a href="{{ $item['url'] }}">@else<span class="mu-attn__row">@endif
                                <x-icon :name="$item['icon']" :size="20" data-tone="{{ $item['tone'] }}" />
                                <span>{{ $item['short'] }}</span>
                                @if ($item['show'])<x-icon name="chevron-right" :size="18" class="mu-attn__go" />@endif
                            @if ($item['show'])</a>@else</span>@endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        @if ($muTiles !== [])
            <nav class="mu-desk__tiles" aria-label="Quick actions">
                @foreach ($muTiles as $tile)
                    <a class="mu-tile mu-glass" href="{{ $tile['url'] }}"><x-icon :name="$tile['icon']" :size="24" /> <span>{{ $tile['label'] }}</span></a>
                @endforeach
            </nav>
        @endif
    </div>

    <p class="mu-desk__more"><x-icon name="chevron-down" :size="16" /> <span>More details below: fleet health by group, system health, power schedules, devices and activity.</span></p>
</section>

<script>
    (function () {
        // Tabs of the Security panel: arrow keys move between them, the selected one shows its panel.
        document.querySelectorAll('[data-mu-tabs]').forEach(function (box) {
            if (box.dataset.muTabsReady) return;
            box.dataset.muTabsReady = '1';
            var tabs = Array.prototype.slice.call(box.querySelectorAll('[role="tab"]'));
            var pick = function (tab, focus) {
                tabs.forEach(function (t) {
                    var on = t === tab;
                    t.setAttribute('aria-selected', on ? 'true' : 'false');
                    t.tabIndex = on ? 0 : -1;
                    var panel = document.getElementById(t.getAttribute('aria-controls'));
                    if (panel) panel.hidden = !on;
                });
                if (focus) tab.focus();
            };
            tabs.forEach(function (tab, i) {
                tab.addEventListener('click', function () { pick(tab, false); });
                tab.addEventListener('keydown', function (e) {
                    if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
                        e.preventDefault();
                        pick(tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length], true);
                    }
                });
            });
        });
    })();
</script>

<style>
    {{-- The home screen is panels on the wallpaper: the window glass gets thinner so the picture shows like a desktop. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="home"] .ds-main::before { background: linear-gradient(180deg, rgba(4, 8, 14, .28), rgba(4, 8, 14, .45)); -webkit-backdrop-filter: blur(2px); backdrop-filter: blur(2px); }
    {{-- What this screen shows already is not repeated below it; everything else of the classic page stays. --}}
    html[data-ui="modern"] .ov > .ds-page-header,
    html[data-ui="modern"] .ov [data-attention-strip],
    html[data-ui="modern"] .ov [data-overview-kpis],
    html[data-ui="modern"] .ov [data-job-activity-card],
    html[data-ui="modern"] .ov [data-security-card],
    html[data-ui="modern"] .ov [data-quick-actions] { display: none !important; }
    html[data-ui="modern"] .ov .ov-row { grid-template-columns: repeat(auto-fit, minmax(min(100%, 380px), 1fr)) !important; }

    html[data-ui="modern"] .mu-only.mu-desk {
        --mu-desk-line: rgba(var(--acc), .55);
        display: grid !important; gap: 16px; margin-bottom: 22px; color: #e8eef5;
        grid-template-columns: 250px minmax(0, 1.55fr) minmax(320px, 1fr);
        grid-template-areas: "side hello hello" "side center right" "more more more";
        animation: mu-desk-in .5s cubic-bezier(.2, .8, .2, 1) both;
    }
    @keyframes mu-desk-in { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-desk .mu-glass {
        position: relative; border-radius: 18px; border: 1px solid rgba(160, 230, 240, .16);
        background: linear-gradient(160deg, rgba(20, 34, 46, .62), rgba(8, 14, 22, .72));
        -webkit-backdrop-filter: blur(16px) saturate(1.2); backdrop-filter: blur(16px) saturate(1.2);
        box-shadow: 0 18px 44px rgba(0, 0, 0, .35), inset 0 1px 0 rgba(255, 255, 255, .08);
    }
    html[data-ui="modern"] .mu-desk .mu-dot { display: inline-block; flex: none; width: 9px; height: 9px; border-radius: 50%; background: #34d399; box-shadow: 0 0 8px rgba(52, 211, 153, .8); }
    html[data-ui="modern"] .mu-desk .mu-dot[data-tone="danger"] { background: #fb7185; box-shadow: 0 0 8px rgba(251, 113, 133, .8); }
    html[data-ui="modern"] .mu-desk .mu-dot[data-tone="warning"] { background: #fbbf24; box-shadow: 0 0 8px rgba(251, 191, 36, .7); }
    html[data-ui="modern"] .mu-desk .mu-dot:is([data-tone="info"], [data-tone="neutral"]) { background: #94a3b8; box-shadow: none; }
    html[data-ui="modern"] .mu-desk .mu-dot[data-tone="ring"] { background: none; border: 2px solid #cbd5e1; box-shadow: none; }
    html[data-ui="modern"] .mu-desk .mu-warn { color: #fbbf24; }
    html[data-ui="modern"] .mu-desk .mu-ok { color: #34d399; }
    html[data-ui="modern"] .mu-desk [data-tone="danger"].ds-icon { color: #fb7185; }
    html[data-ui="modern"] .mu-desk [data-tone="warning"].ds-icon { color: #fbbf24; }
    html[data-ui="modern"] .mu-desk [data-tone="success"].ds-icon { color: #34d399; }
    html[data-ui="modern"] .mu-desk :is([data-tone="info"], [data-tone="neutral"]).ds-icon { color: #93c5fd; }
    html[data-ui="modern"] .mu-desk a:is(:link, :visited) { color: inherit !important; text-decoration: none; }
    html[data-ui="modern"] .mu-desk h2, html[data-ui="modern"] .mu-desk h3 { margin: 0; color: #f8fafc; letter-spacing: -.01em; }

    {{-- Workspaces --}}
    html[data-ui="modern"] .mu-desk .mu-desk__side { grid-area: side; padding: 16px 12px; display: flex; flex-direction: column; gap: 6px; align-self: start; position: sticky; top: 92px; }
    html[data-ui="modern"] .mu-desk__side-title { display: flex; align-items: center; gap: 10px; margin: 4px 8px 8px; font-size: 15px; font-weight: 600; color: #f1f5f9; }
    html[data-ui="modern"] .mu-desk__side-title--rule { margin-top: 12px; padding-top: 14px; border-top: 1px solid rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .mu-desk__spaces { display: flex; flex-direction: column; gap: 2px; }
    html[data-ui="modern"] .mu-desk__spaces a { display: flex; align-items: center; gap: 12px; padding: 9px 12px; border-radius: 11px; font-size: 14px; color: #dbe4ee; border: 1px solid transparent; transition: background .18s, border-color .18s, transform .18s; }
    html[data-ui="modern"] .mu-desk__spaces a:hover { background: rgba(255, 255, 255, .06); transform: translateX(2px); }
    html[data-ui="modern"] .mu-desk__spaces a.is-active { background: rgba(var(--acc), .14); border-color: rgba(var(--acc), .7); box-shadow: 0 0 18px rgba(var(--acc), .22), inset 0 0 12px rgba(var(--acc), .12); color: #fff; }
    html[data-ui="modern"] .mu-desk__fleet { list-style: none; margin: 0; padding: 0 10px; display: grid; gap: 9px; font-size: 14px; color: #dbe4ee; }
    html[data-ui="modern"] .mu-desk__fleet li { display: flex; align-items: center; gap: 10px; }
    html[data-ui="modern"] .mu-desk__fleet li > span[translate] { min-width: 1.5em; font-weight: 600; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-desk__bars { margin-top: 12px; padding: 14px 10px 4px; border-top: 1px solid rgba(255, 255, 255, .1); display: grid; gap: 8px; }
    html[data-ui="modern"] .mu-desk__bars p { display: flex; justify-content: space-between; margin: 6px 0 0; font-size: 14px; color: #e2e8f0; }
    html[data-ui="modern"] .mu-bar { display: block; height: 7px; border-radius: 99px; background: rgba(255, 255, 255, .12); overflow: hidden; }
    html[data-ui="modern"] .mu-bar > span { display: block; height: 100%; border-radius: inherit; background: linear-gradient(90deg, rgba(var(--acc), .7), rgb(var(--acc))); box-shadow: 0 0 12px rgba(var(--acc), .6); animation: mu-bar-in 1s cubic-bezier(.2, .8, .2, 1) both .2s; transform-origin: left; }
    html[data-ui="modern"] .mu-bar[data-tone="danger"] > span { background: linear-gradient(90deg, #f43f5e, #fb7185); box-shadow: 0 0 12px rgba(251, 113, 133, .5); }
    html[data-ui="modern"] .mu-bar[data-tone="warning"] > span { background: linear-gradient(90deg, #f59e0b, #fbbf24); box-shadow: 0 0 12px rgba(251, 191, 36, .45); }
    @keyframes mu-bar-in { from { transform: scaleX(0); } to { transform: scaleX(1); } }

    {{-- Greeting strip --}}
    html[data-ui="modern"] .mu-desk__hello { grid-area: hello; display: flex; align-items: center; gap: 18px; padding: 16px 22px; flex-wrap: wrap; }
    html[data-ui="modern"] .mu-desk__hello-icon { display: grid; place-items: center; width: 52px; height: 52px; border-radius: 14px; color: rgb(var(--acc)); background: rgba(var(--acc), .1); box-shadow: inset 0 0 0 1px rgba(var(--acc), .3); }
    html[data-ui="modern"] .mu-desk__hello-text h2 { font-size: 1.45rem; font-weight: 650; }
    html[data-ui="modern"] .mu-desk__hello-text p { margin: 2px 0 0; font-size: 14px; color: #a9b8c8; }
    html[data-ui="modern"] .mu-desk__hello-stats { list-style: none; display: flex; flex-wrap: wrap; margin: 0 0 0 auto; padding: 0; }
    html[data-ui="modern"] .mu-desk__hello-stats li { display: flex; align-items: center; gap: 9px; padding: 6px 22px; font-size: 14.5px; color: #dbe4ee; border-left: 1px solid rgba(255, 255, 255, .12); }
    html[data-ui="modern"] .mu-desk__hello-stats strong { font-size: 1.05rem; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-desk__hello-actions { display: flex; gap: 8px; }
    html[data-ui="modern"] .mu-chipbtn { display: inline-flex; align-items: center; gap: 7px; padding: 7px 13px; border-radius: 99px; font-size: 13px; font-weight: 600; border: 1px solid rgba(255, 255, 255, .16); background: rgba(255, 255, 255, .05); transition: background .18s, border-color .18s; }
    html[data-ui="modern"] .mu-chipbtn:hover { background: rgba(var(--acc), .16); border-color: rgba(var(--acc), .6); }

    {{-- Panel heads --}}
    html[data-ui="modern"] .mu-desk__head { display: flex; align-items: flex-start; gap: 14px; }
    html[data-ui="modern"] .mu-desk__head > .ds-icon { margin-top: 3px; color: #e2e8f0; }
    html[data-ui="modern"] .mu-desk__head h3 { font-size: 1.15rem; font-weight: 600; }
    html[data-ui="modern"] .mu-desk__head p { margin: 3px 0 0; font-size: 13.5px; color: #a9b8c8; }
    html[data-ui="modern"] .mu-live { margin-left: auto; display: inline-flex; align-items: center; gap: 7px; padding: 5px 13px; border-radius: 99px; font-size: 13px; color: #e2f6f3; border: 1px solid rgba(255, 255, 255, .16); background: rgba(0, 0, 0, .25); white-space: nowrap; }
    html[data-ui="modern"] a.mu-live:hover { border-color: rgba(var(--acc), .6); }

    {{-- Fleet map --}}
    html[data-ui="modern"] .mu-desk__center { grid-area: center; display: grid; gap: 16px; align-content: start; min-width: 0; }
    html[data-ui="modern"] .mu-desk__map { padding: 18px 22px 22px; }
    html[data-ui="modern"] .mu-topo { position: relative; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); grid-template-rows: repeat(3, minmax(86px, auto)); align-items: center; justify-items: center; gap: 18px 26px; margin-top: 16px; }
    html[data-ui="modern"] .mu-topo__lines { position: absolute; inset: 0; width: 100%; height: 100%; pointer-events: none; }
    html[data-ui="modern"] .mu-topo__lines line { stroke: var(--mu-desk-line); stroke-width: 2; filter: drop-shadow(0 0 4px rgba(var(--acc), .7)); stroke-dasharray: 6 5; animation: mu-flow 1.6s linear infinite; }
    @keyframes mu-flow { to { stroke-dashoffset: -22; } }
    html[data-ui="modern"] .mu-topo__core {
        grid-area: 2 / 2; position: relative; z-index: 1; display: grid; justify-items: center; gap: 2px; width: 172px; height: 172px; align-content: center; border-radius: 50%; text-align: center;
        background: radial-gradient(circle at 50% 40%, rgba(var(--acc), .22), rgba(6, 14, 22, .92) 70%); border: 2px solid rgba(var(--acc), .85);
        box-shadow: 0 0 26px rgba(var(--acc), .55), inset 0 0 26px rgba(var(--acc), .25); animation: mu-core-pulse 3.2s ease-in-out infinite;
    }
    html[data-ui="modern"] .mu-topo__core .ds-icon { color: #e6fffb; margin-bottom: 4px; }
    html[data-ui="modern"] .mu-topo__core strong { font-size: 1.2rem; color: #fff; }
    html[data-ui="modern"] .mu-topo__core > span { font-size: 12.5px; color: #c9d7e3; }
    @keyframes mu-core-pulse { 50% { box-shadow: 0 0 40px rgba(var(--acc), .75), inset 0 0 30px rgba(var(--acc), .32); } }
    html[data-ui="modern"] .mu-topo__state { display: inline-flex; align-items: center; gap: 7px; font-size: 13px; color: #d1fae5; margin-top: 4px; }
    html[data-ui="modern"] .mu-topo__node {
        position: relative; z-index: 1; display: flex; align-items: center; gap: 14px; width: 100%; max-width: 230px; padding: 14px 16px; border-radius: 14px;
        background: rgba(10, 18, 28, .86); border: 1px solid rgba(255, 255, 255, .16); box-shadow: 0 10px 24px rgba(0, 0, 0, .35);
        transition: transform .2s, border-color .2s, box-shadow .2s; animation: mu-node-in .5s cubic-bezier(.2, .8, .2, 1) both;
    }
    html[data-ui="modern"] a.mu-topo__node:hover { transform: translateY(-3px); border-color: rgba(var(--acc), .7); box-shadow: 0 14px 30px rgba(0, 0, 0, .4), 0 0 18px rgba(var(--acc), .25); }
    html[data-ui="modern"] .mu-topo__node .ds-icon { flex: none; color: #e2e8f0; }
    html[data-ui="modern"] .mu-topo__name { display: grid; min-width: 0; }
    html[data-ui="modern"] .mu-topo__name strong { font-size: 15px; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-topo__name .mu-topo__state { margin-top: 2px; color: #cbd5e1; }
    html[data-ui="modern"] .mu-topo__node[data-slot="w"] { grid-area: 2 / 1; }
    html[data-ui="modern"] .mu-topo__node[data-slot="e"] { grid-area: 2 / 3; }
    html[data-ui="modern"] .mu-topo__node[data-slot="s"] { grid-area: 3 / 2; }
    html[data-ui="modern"] .mu-topo__node[data-slot="n"] { grid-area: 1 / 2; }
    html[data-ui="modern"] .mu-topo__node[data-slot="nw"] { grid-area: 1 / 1; }
    html[data-ui="modern"] .mu-topo__node[data-slot="ne"] { grid-area: 1 / 3; }
    html[data-ui="modern"] .mu-topo__node[data-slot="sw"] { grid-area: 3 / 1; }
    html[data-ui="modern"] .mu-topo__node[data-slot="se"] { grid-area: 3 / 3; }
    @for ($i = 1; $i <= 8; $i++)
    html[data-ui="modern"] .mu-topo__node:nth-of-type({{ $i }}) { animation-delay: {{ 80 + $i * 60 }}ms; }
    @endfor
    @keyframes mu-node-in { from { opacity: 0; transform: scale(.9); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-topo__empty { grid-area: 3 / 1 / 4 / 4; margin: 0; font-size: 14px; color: #a9b8c8; }

    {{-- Job activity --}}
    html[data-ui="modern"] .mu-desk__jobs { padding: 18px 22px 14px; }
    html[data-ui="modern"] .mu-linechart { display: block; width: 100%; height: auto; margin-top: 10px; overflow: visible; }
    html[data-ui="modern"] .mu-linechart__grid { stroke: rgba(255, 255, 255, .09); stroke-width: 1; }
    html[data-ui="modern"] .mu-linechart__axis { fill: #a9b8c8; font-size: 12px; }
    html[data-ui="modern"] .mu-linechart__val { fill: #fff; font-size: 13px; font-weight: 600; }
    html[data-ui="modern"] .mu-linechart__line { fill: none; stroke: rgb(var(--acc)); stroke-width: 2.5; filter: drop-shadow(0 0 6px rgba(var(--acc), .7)); stroke-dasharray: 2000; stroke-dashoffset: 2000; animation: mu-draw 1.4s cubic-bezier(.4, 0, .2, 1) forwards .25s; }
    html[data-ui="modern"] .mu-linechart__area { opacity: 0; animation: mu-fade .8s ease forwards .9s; }
    html[data-ui="modern"] .mu-linechart__pt { fill: rgb(var(--acc)); stroke: rgba(6, 14, 22, .9); stroke-width: 2; filter: drop-shadow(0 0 5px rgba(var(--acc), .9)); }
    @keyframes mu-draw { to { stroke-dashoffset: 0; } }
    @keyframes mu-fade { to { opacity: 1; } }

    {{-- Right column: security tabs, attention, tiles --}}
    html[data-ui="modern"] .mu-desk__right { grid-area: right; display: grid; gap: 16px; align-content: start; min-width: 0; }
    html[data-ui="modern"] .mu-desk__sec { padding: 12px 14px 18px; }
    html[data-ui="modern"] .mu-segs { display: flex; gap: 4px; padding-bottom: 12px; border-bottom: 1px solid rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .mu-segs button { display: inline-flex; align-items: center; gap: 9px; padding: 8px 16px; border-radius: 11px; border: 1px solid transparent; background: none; color: #cbd5e1; font: inherit; font-size: 14.5px; cursor: pointer; transition: background .18s, border-color .18s, color .18s; }
    html[data-ui="modern"] .mu-segs button:hover { color: #fff; background: rgba(255, 255, 255, .05); }
    html[data-ui="modern"] .mu-segs button[aria-selected="true"] { color: #fff; background: rgba(var(--acc), .14); border-color: rgba(var(--acc), .75); box-shadow: 0 0 16px rgba(var(--acc), .22); }
    html[data-ui="modern"] .mu-panel { padding-top: 16px; animation: mu-fade-up .3s ease both; }
    html[data-ui="modern"] #mu-panel-sec { display: flex; align-items: center; gap: 22px; }
    html[data-ui="modern"] #mu-panel-sec[hidden] { display: none; }
    @keyframes mu-fade-up { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-ring { position: relative; flex: none; display: grid; place-items: center; width: 150px; height: 150px; }
    html[data-ui="modern"] .mu-ring svg { position: absolute; inset: 0; width: 100%; height: 100%; transform: rotate(135deg); }
    html[data-ui="modern"] .mu-ring circle { fill: none; stroke-width: 10; stroke-linecap: round; }
    html[data-ui="modern"] .mu-ring__track { stroke: rgba(255, 255, 255, .12); stroke-dasharray: 75 100; }
    html[data-ui="modern"] .mu-ring__val { stroke: rgb(var(--acc)); filter: drop-shadow(0 0 6px rgba(var(--acc), .8)); animation: mu-ring-in 1.2s cubic-bezier(.2, .8, .2, 1) both .2s; }
    html[data-ui="modern"] .mu-ring[data-tone="danger"] .mu-ring__val { stroke: #fb7185; filter: drop-shadow(0 0 6px rgba(251, 113, 133, .7)); }
    html[data-ui="modern"] .mu-ring[data-tone="warning"] .mu-ring__val { stroke: #fbbf24; filter: drop-shadow(0 0 6px rgba(251, 191, 36, .6)); }
    @keyframes mu-ring-in { from { stroke-dasharray: 0 100; } }
    html[data-ui="modern"] .mu-ring__mid { position: relative; display: grid; justify-items: center; text-align: center; }
    html[data-ui="modern"] .mu-ring__mid strong { font-size: 2rem; color: #fff; line-height: 1.1; }
    html[data-ui="modern"] .mu-ring__mid span { font-size: 13px; color: #cbd5e1; }
    html[data-ui="modern"] .mu-facts { list-style: none; margin: 0; padding: 0 0 0 20px; border-left: 1px solid rgba(255, 255, 255, .1); display: grid; gap: 16px; min-width: 0; }
    html[data-ui="modern"] .mu-facts li { display: flex; align-items: center; gap: 14px; }
    html[data-ui="modern"] .mu-facts li > .ds-icon { flex: none; color: #e2e8f0; }
    html[data-ui="modern"] .mu-facts li > span { display: grid; font-size: 13.5px; color: #cbd5e1; min-width: 0; }
    html[data-ui="modern"] .mu-facts strong { font-size: 1.05rem; color: #fff; }
    html[data-ui="modern"] .mu-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 4px; }
    html[data-ui="modern"] .mu-list li { display: flex; align-items: center; gap: 12px; padding: 9px 6px; border-bottom: 1px solid rgba(255, 255, 255, .07); font-size: 14px; }
    html[data-ui="modern"] .mu-list__main { display: grid; flex: 1 1 auto; min-width: 0; }
    html[data-ui="modern"] .mu-list__main > :is(a, span) { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #f1f5f9; }
    html[data-ui="modern"] .mu-list__main a:hover { text-decoration: underline; }
    html[data-ui="modern"] .mu-list__meta { font-size: 12.5px; color: #94a3b8; white-space: nowrap; }
    html[data-ui="modern"] .mu-panel__empty { display: flex; align-items: center; gap: 10px; margin: 6px 4px; font-size: 14px; color: #cbd5e1; }
    html[data-ui="modern"] .mu-desk__attn { padding: 16px 14px 10px; }
    html[data-ui="modern"] .mu-desk__attn .mu-desk__head { padding: 0 8px 12px; }
    html[data-ui="modern"] .mu-attn { list-style: none; margin: 0; padding: 0; border-radius: 12px; border: 1px solid rgba(255, 255, 255, .1); overflow: hidden; }
    html[data-ui="modern"] .mu-attn li + li { border-top: 1px solid rgba(255, 255, 255, .09); }
    html[data-ui="modern"] .mu-attn :is(a, .mu-attn__row) { display: flex; align-items: center; gap: 14px; padding: 11px 14px; font-size: 14.5px; color: #eef2f7; transition: background .18s; }
    html[data-ui="modern"] .mu-attn a:hover { background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mu-attn__go { margin-left: auto; color: #cbd5e1; transition: transform .18s; }
    html[data-ui="modern"] .mu-attn a:hover .mu-attn__go { transform: translateX(3px); }
    html[data-ui="modern"] .mu-desk__tiles { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
    html[data-ui="modern"] .mu-tile { display: grid; justify-items: center; gap: 8px; padding: 18px 8px; text-align: center; font-size: 14px; color: #eef2f7; transition: transform .2s, border-color .2s, box-shadow .2s; }
    html[data-ui="modern"] .mu-tile:hover { transform: translateY(-3px); border-color: rgba(var(--acc), .7); box-shadow: 0 16px 34px rgba(0, 0, 0, .4), 0 0 18px rgba(var(--acc), .22); }
    html[data-ui="modern"] .mu-desk__more { grid-area: more; display: flex; align-items: center; justify-content: center; gap: 8px; margin: 4px 0 0; font-size: 13px; color: #cbd5e1; }

    @media (max-width: 1500px) {
        html[data-ui="modern"] .mu-only.mu-desk { grid-template-columns: 230px minmax(0, 1fr); grid-template-areas: "side hello" "side center" "side right" "more more"; }
    }
    @media (max-width: 1100px) {
        html[data-ui="modern"] .mu-only.mu-desk { grid-template-columns: minmax(0, 1fr); grid-template-areas: "hello" "center" "right" "side" "more"; }
        html[data-ui="modern"] .mu-desk .mu-desk__side { position: static; }
        html[data-ui="modern"] .mu-desk__hello-stats { margin-left: 0; }
        html[data-ui="modern"] .mu-topo { grid-template-columns: 1fr; grid-template-rows: none; }
        html[data-ui="modern"] .mu-topo__lines { display: none; }
        html[data-ui="modern"] .mu-topo :is(.mu-topo__core, .mu-topo__node[data-slot], .mu-topo__empty) { grid-area: auto; }
        html[data-ui="modern"] .mu-topo__node { max-width: none; }
        html[data-ui="modern"] #mu-panel-sec { flex-direction: column; align-items: stretch; }
        html[data-ui="modern"] .mu-facts { border-left: 0; padding-left: 0; }
        html[data-ui="modern"] .mu-ring { margin: 0 auto; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk, html[data-ui="modern"] .mu-desk * { animation: none !important; }
        html[data-ui="modern"] .mu-linechart__line { stroke-dashoffset: 0; }
        html[data-ui="modern"] .mu-linechart__area { opacity: 1; }
    }
</style>
