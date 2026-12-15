@php
    use App\Services\Protection\ProtectionStatus;
    use App\Support\Protection\PlainStatus;
    use App\Support\Protection\ProtectionFormat;

    $metrics = $overview['metrics'];
    $byStatus = $metrics['by_status'];
    $total = (int) $metrics['total_enrolled'];
    $versions = $overview['engine_versions'];
    $statusColors = [
        'protected' => '#10b981', 'unprotected' => '#f97316', 'maintenance' => '#0ea5e9', 'pending_restart' => '#f59e0b',
        'offline' => '#94a3b8', 'unsupported' => '#8b5cf6', 'error' => '#f43f5e', 'unknown' => '#cbd5e1',
    ];

    // Donut: one conic-gradient stop per display status, sized by its share of the enrolled devices.
    $ring = [];
    $cursor = 0.0;
    foreach (ProtectionStatus::DISPLAY_STATUSES as $statusKey) {
        $count = (int) ($byStatus[$statusKey] ?? 0);
        if ($count === 0 || $total === 0) {
            continue;
        }
        $end = $cursor + ($count / $total) * 360;
        $ring[] = $statusColors[$statusKey].' '.round($cursor, 2).'deg '.round($end, 2).'deg';
        $cursor = $end;
    }
    $ringStyle = 'background: conic-gradient('.implode(', ', $ring).');';
    $versionMax = max(1, collect($versions['versions'])->max('count') ?? 1);
    $trendMax = max(1, collect($trend)->max(fn ($day) => $day['info'] + $day['warning'] + $day['critical']));
@endphp
<x-protection.page title="Overview" description="Are your computers protected?" help="Are your computers protected? Counts come from what each PC last reported; a PC that has not checked in recently is shown as Offline, never as Protected.">
    @php
        $groupCounts = PlainStatus::groupCounts($byStatus);
        $groupLinks = [
            PlainStatus::GROUP_PROTECTED => route('admin.protection.devices', ['status' => 'protected']),
            PlainStatus::GROUP_MAINTENANCE => route('admin.protection.devices', ['status' => 'maintenance']),
            PlainStatus::GROUP_ATTENTION => route('admin.protection.devices', ['status' => PlainStatus::attentionFilter()]),
            PlainStatus::GROUP_OFFLINE => route('admin.protection.devices', ['status' => 'offline']),
        ];
        $tasks = array_values(array_filter([
            ($can['operate'] ?? false) ? ['label' => 'Restart PCs', 'hint' => 'One PC, a room or all of them', 'href' => route('admin.protection.devices', ['task' => 'restart']), 'icon' => '<path d="M20 12a8 8 0 1 1-2.5-5.8"/><path d="M20 4v5h-5"/>'] : null,
            ($can['operate'] ?? false) ? ['label' => 'Start maintenance', 'hint' => 'Install software or updates', 'href' => route('admin.protection.devices', ['task' => 'maintenance_now']), 'icon' => '<path d="m14.5 6.5 3 3L8 19H5v-3l9.5-9.5Z"/><path d="m13 8 3 3"/>'] : null,
            ($can['operate'] ?? false) ? ['label' => 'Refreeze', 'hint' => 'Protect PCs again after maintenance', 'href' => route('admin.protection.devices', ['task' => 'freeze_now']), 'icon' => '<path d="M12 3 5 6v6c0 4.5 3 7.7 7 9 4-1.3 7-4.5 7-9V6l-7-3Z"/><path d="m9.5 12 1.8 1.8L14.5 10"/>'] : null,
            ($can['manage'] ?? false) ? ['label' => 'Install protection on a PC', 'hint' => 'Check a new PC, then install', 'href' => route('admin.protection.devices', ['task' => 'install']), 'icon' => '<path d="M12 4v11"/><path d="m7.5 11 4.5 4.5 4.5-4.5"/><path d="M5 20h14"/>'] : null,
            ($can['recovery'] ?? false) ? ['label' => 'Get a recovery code', 'hint' => 'For someone locked out at a PC', 'href' => route('admin.protection.recovery'), 'icon' => '<circle cx="8" cy="15" r="4"/><path d="m10.8 12.2 8.2-8.2M16 7l3 3M14 9l2 2"/>'] : null,
        ]));
    @endphp

    @if ($total === 0)
        <x-protection.empty title="No computers are enrolled yet" icon="monitor">
            Enroll a PC first. Once its agent sends a protection report it shows up here with a status.
            @if (auth()->user()?->hasPermission('devices.write'))<p class="mt-3"><a href="{{ route('admin.enroll-devices') }}"class="ds-btn ds-btn--primary">Enroll devices</a></p>@endif
        </x-protection.empty>
    @else
        @php
            $protectedNow = (int) $groupCounts[PlainStatus::GROUP_PROTECTED];
            $attentionNow = (int) $groupCounts[PlainStatus::GROUP_ATTENTION];
            $offlineNow = (int) $groupCounts[PlainStatus::GROUP_OFFLINE];
            $heroTone = $attentionNow > 0 ? 'warning' : ($offlineNow > 0 ? 'neutral' : 'success');
            $heroIcon = $attentionNow > 0 ? 'triangle-alert' : ($offlineNow > 0 ? 'power' : 'shield-check');
            $heroTitle = $attentionNow > 0 ? 'Some computers need attention' : ($offlineNow > 0 ? 'Offline computers cannot be confirmed' : 'All computers are protected');
        @endphp
        <x-ui.hero :tone="$heroTone" :icon="$heroIcon" eyebrow="Protection status" :title="$heroTitle" data-overview-hero="{{ $heroTone }}">
            <p class="text-sm text-slate-600"><span>{{ $protectedNow }} of {{ $total }} computers are protected</span></p>
            <div class="mt-3 flex flex-wrap items-center gap-2">
                <a href="{{ $groupLinks[PlainStatus::GROUP_ATTENTION] }}" class="ds-btn ds-btn--primary">Needs attention</a>
                <a href="{{ route('admin.protection.devices') }}" class="ds-btn ds-btn--secondary">All computers</a>
            </div>
            <x-slot:aside>
                <div class="flex items-center justify-center sm:justify-end">
                    <x-ui.progress ring :value="$protectedNow" :max="$total" :tone="$heroTone === 'success' ? 'success' : ($attentionNow > 0 ? 'warning' : null)" label="Computers confirmed protected" sub="protected" />
                </div>
            </x-slot:aside>
        </x-ui.hero>

        <section aria-label="How many computers are in each state">
            <p class="mb-2 text-sm text-slate-600">{{ number_format($total) }} {{ \Illuminate\Support\Str::plural('computer', $total) }} in total. Select a box to see which ones.</p>
            <div class="grid gap-3 grid-cols-2 xl:grid-cols-4">
                @foreach (PlainStatus::GROUP_LABELS as $group => $groupLabel)
                    <x-protection.metric :label="$groupLabel" :value="number_format($groupCounts[$group])" :hint="PlainStatus::GROUP_HINTS[$group]" :tone="$groupCounts[$group] === 0 && $group === PlainStatus::GROUP_ATTENTION ? 'slate' : PlainStatus::GROUP_TONES[$group]" :href="$groupLinks[$group]" data-count-group="{{ $group }}" />
                @endforeach
            </div>
        </section>
    @endif

    @if ($tasks !== [])
        <section aria-labelledby="tasks-heading">
            <div class="mb-3"><x-ui.section title="What do you want to do?" icon="play" id="tasks-heading" /></div>
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3" data-overview-tasks>
                @foreach ($tasks as $task)
                    <a href="{{ $task['href'] }}" class="pr-big-btn">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="h-6 w-6 shrink-0" aria-hidden="true" style="color: var(--brand-primary, #0ea5e9)">{!! $task['icon'] !!}</svg>
                        <span class="min-w-0">{{ $task['label'] }}<small>{{ $task['hint'] }}</small></span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    @if ($pendingApprovals > 0)
        <section class="rounded-2xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950" data-overview-approvals>
            <p><span class="font-semibold">{{ number_format($pendingApprovals) }} {{ \Illuminate\Support\Str::plural('request', $pendingApprovals) }} waiting for approval.</span>
                Nothing happens on the PC until an admin confirms with their password. <a href="{{ route('admin.protection.recovery') }}#approvals" class="font-semibold underline">Review approvals</a></p>
        </section>
    @endif

    @if ($total > 0)
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-needs-attention>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <x-ui.section title="Needs attention" icon="triangle-alert" text="Fix these first. Each one has a button for the next step." />
                @if ($groupCounts[PlainStatus::GROUP_ATTENTION] > count($attention))
                    <a href="{{ $groupLinks[PlainStatus::GROUP_ATTENTION] }}" class="pr-btn pr-btn-secondary pr-btn-sm">See all {{ number_format($groupCounts[PlainStatus::GROUP_ATTENTION]) }}</a>
                @endif
            </div>
            @if ($attention === [])
                <p class="mt-3 flex flex-wrap items-center gap-2 text-sm text-slate-600"><x-ui.badge tone="success" icon="circle-check" label="All clear" /><span>Nothing needs attention right now.</span>@if ($groupCounts[PlainStatus::GROUP_OFFLINE] > 0) @if ($groupCounts[PlainStatus::GROUP_OFFLINE] === 1)<span>1 PC is offline, so its protection cannot be confirmed.</span>@else<span>{{ number_format($groupCounts[PlainStatus::GROUP_OFFLINE]) }} PCs are offline, so their protection cannot be confirmed.</span>@endif @endif</p>
            @else
                <ul class="mt-3 divide-y divide-slate-200">
                    @foreach ($attention as $row)
                        @php $rowStatus = $row['display_status']; @endphp
                        <li class="flex flex-wrap items-center justify-between gap-3 py-3" data-attention-row="{{ $row['device_id'] }}">
                            <div class="min-w-0">
                                <a href="{{ route('admin.protection.devices.show', ['deviceId' => $row['device_id']]) }}" class="font-semibold text-slate-900 hover:underline">{{ $row['hostname'] }}</a>
                                <p class="mt-0.5 flex flex-wrap items-center gap-2 text-sm text-slate-600"><x-protection.status :status="$rowStatus" /> <span>{{ PlainStatus::headline($rowStatus) }}</span></p>
                                @if (isset($waiting[$row['device_id']]))
                                    <p class="mt-1 text-xs text-amber-800" data-attention-waiting="{{ $waiting[$row['device_id']]['reason'] }}"><x-protection.badge tone="amber">{{ $waiting[$row['device_id']]['title'] }}</x-protection.badge> {{ $waiting[$row['device_id']]['text'] }}</p>
                                @endif
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                @if (isset($waiting[$row['device_id']]) && $rowStatus !== 'offline')
                                    @include('admin.protection.partials.quick-action', ['op' => 'restart', 'label' => 'Restart now', 'deviceId' => $row['device_id'], 'class' => 'pr-btn pr-btn-primary', 'force' => true])
                                @elseif ($rowStatus === 'unprotected')
                                    @include('admin.protection.partials.quick-action', ['op' => 'freeze_now', 'label' => 'Refreeze', 'deviceId' => $row['device_id'], 'class' => 'pr-btn pr-btn-primary'])
                                @elseif ($rowStatus === 'pending_restart')
                                    @include('admin.protection.partials.quick-action', ['op' => 'restart', 'label' => 'Restart', 'deviceId' => $row['device_id'], 'class' => 'pr-btn pr-btn-primary'])
                                @elseif ($rowStatus === 'error')
                                    @include('admin.protection.partials.quick-action', ['op' => 'status', 'label' => 'Refresh status', 'deviceId' => $row['device_id'], 'class' => 'pr-btn pr-btn-primary'])
                                @endif
                                <a href="{{ route('admin.protection.devices.show', ['deviceId' => $row['device_id']]) }}" class="pr-btn pr-btn-secondary">{{ in_array($rowStatus, ['unprotected', 'pending_restart', 'error'], true) ? 'Open' : 'Open and fix' }}</a>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif

    <p class="text-xs text-slate-500" data-experimental-line>DMS Native Protection is experimental: test it on a spare lab PC with a full disk backup first.</p>

    <details class="pr-tech rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-overview-details>
        <summary class="text-base font-semibold text-slate-900">More details: versions, protection types, commands and events</summary>
        <div class="mt-5 space-y-5">
    <section class="grid gap-3 sm:grid-cols-2 xl:grid-cols-6" aria-label="Fleet counts">
        <x-protection.metric label="Enrolled devices" :value="number_format($total)" hint="Counted in exactly one status" :href="route('admin.protection.devices')" />
        <x-protection.metric label="Protection capable" :value="number_format($metrics['protection_capable'])" :hint="'of '.number_format($metrics['reported']).' that reported'" />
        <x-protection.metric label="Engine installed" :value="number_format($metrics['engine_installed'])" hint="Reported by the device" :href="route('admin.protection.devices', ['engine_installed' => 1])" />
        <x-protection.metric label="Never reported" :value="number_format($versions['never_reported'])" hint="No protection report yet" />
        <x-protection.metric label="Overlay warnings" :value="number_format($metrics['overlay_warnings'])" hint="Warning, critical or full" :tone="$metrics['overlay_warnings'] > 0 ? 'amber' : 'slate'" />
        <x-protection.metric label="Approvals waiting" :value="number_format($pendingApprovals)" hint="Uninstall and recovery requests" :tone="$pendingApprovals > 0 ? 'amber' : 'slate'" :href="route('admin.protection.recovery')" />
    </section>

    <section class="grid gap-5 xl:grid-cols-[1.1fr,0.9fr]">
        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Status</p>
            <h3 class="mt-1 text-lg font-semibold text-slate-900">Devices by protection status</h3>
            @if ($total === 0)
                <x-protection.empty title="No devices are enrolled yet" class="mt-4">Enroll devices first. Once their agent sends a protection report they appear here with a status.</x-protection.empty>
            @else
                <div class="mt-4 grid items-center gap-5 sm:grid-cols-[11rem,1fr]">
                    <div class="mx-auto">
                        <div class="pr-ring h-40 w-40" style="{{ $ringStyle }}" role="img" aria-label="Status distribution of {{ $total }} devices"></div>
                    </div>
                    <ul class="space-y-1.5">
                        @foreach (ProtectionStatus::DISPLAY_STATUSES as $statusKey)
                            @php $count = (int) ($byStatus[$statusKey] ?? 0); @endphp
                            <li>
                                <a href="{{ route('admin.protection.devices', ['status' => $statusKey]) }}" class="flex items-center justify-between gap-3 rounded-lg px-2 py-1.5 hover:bg-slate-50" data-status-row="{{ $statusKey }}">
                                    <span class="flex items-center gap-2 text-sm text-slate-700"><span class="h-2.5 w-2.5 rounded-full" style="background: {{ $statusColors[$statusKey] }}"></span>{{ ProtectionFormat::statusLabel($statusKey) }}</span>
                                    <span class="text-sm font-semibold text-slate-900">{{ number_format($count) }} <span class="text-xs font-normal text-slate-500">{{ $total > 0 ? ProtectionFormat::percent(round($count / $total * 100, 1)) : '' }}</span></span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </div>
                <p class="mt-4 text-xs text-slate-500">A device counts as Protected only when its engine confirmed that protection is active in the current session. A device that has not checked in recently is Offline whatever it last reported; one that never reported is Unknown.</p>
            @endif
        </article>

        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Engine</p>
                    <h3 class="mt-1 text-lg font-semibold text-slate-900">Installed engine versions</h3>
                </div>
                <a href="{{ route('admin.protection.releases') }}" class="pr-btn pr-btn-secondary pr-btn-sm">Releases</a>
            </div>
            @if (empty($versions['versions']))
                <x-protection.empty title="No engine is reported as installed" class="mt-4">Register an engine release and deploy it from Engine &amp; Driver Releases.</x-protection.empty>
            @else
                <ul class="mt-4 space-y-2">
                    @foreach ($versions['versions'] as $row)
                        <li>
                            <div class="flex items-center justify-between text-sm"><span class="pr-mono text-xs">{{ $row['version'] }}</span><span class="font-semibold">{{ number_format($row['count']) }}</span></div>
                            <x-protection.bar :percent="$row['count'] / $versionMax * 100" tone="sky" />
                        </li>
                    @endforeach
                </ul>
            @endif
            <dl class="mt-4 grid grid-cols-3 gap-3 text-sm">
                <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Not installed</dt><dd class="font-semibold">{{ number_format($versions['not_installed']) }}</dd></div>
                <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Never reported</dt><dd class="font-semibold">{{ number_format($versions['never_reported']) }}</dd></div>
                <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Differ from active</dt><dd class="font-semibold">{{ number_format($versions['outdated']) }}</dd></div>
            </dl>
            @if ($versions['active_release'])
                <p class="mt-3 text-xs text-slate-500">Active release: <span class="pr-mono">{{ $versions['active_release']['version'] }}</span> ({{ $versions['active_release']['channel'] }})</p>
            @else
                <p class="mt-3 text-xs text-slate-500">No release is active. Activate one to make it the version "update to latest" would install.</p>
            @endif
        </article>
    </section>

    <section class="grid gap-5 xl:grid-cols-2">
        @include('admin.protection.partials.provider-fleet', ['providerFleet' => $overview['provider_fleet']])
        @include('admin.protection.partials.native-fleet', ['nativeFleet' => $overview['native_driver']])
    </section>

    <section class="grid gap-5 xl:grid-cols-2">
        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Maintenance</p>
                    <h3 class="mt-1 text-lg font-semibold text-slate-900">Upcoming windows</h3>
                </div>
                <a href="{{ route('admin.protection.schedules') }}" class="pr-btn pr-btn-secondary pr-btn-sm">Schedules</a>
            </div>
            @forelse ($overview['upcoming_schedules'] as $schedule)
                <div class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3">
                    <div class="min-w-0">
                        <a href="{{ route('admin.protection.schedules.show', ['scheduleId' => $schedule['id']]) }}" class="font-semibold text-slate-900 hover:underline">{{ $schedule['name'] }}</a>
                        <p class="text-xs text-slate-500">{{ $schedule['target']['name'] ?? 'Unknown target' }} · {{ ProtectionFormat::minutes($schedule['duration_minutes']) }} · {{ $schedule['task_count'] }} {{ \Illuminate\Support\Str::plural('task', $schedule['task_count']) }}</p>
                    </div>
                    <x-protection.time :value="$schedule['next_run_at']" class="text-right text-xs text-slate-700" />
                </div>
            @empty
                <x-protection.empty title="No maintenance is scheduled" class="mt-4">Devices only receive changes that survive a restart inside a maintenance window. Create a schedule on the Maintenance Schedules page.</x-protection.empty>
            @endforelse
        </article>

        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Releases</p>
                    <h3 class="mt-1 text-lg font-semibold text-slate-900">Active engine releases</h3>
                </div>
            </div>
            @forelse ($activeReleases as $release)
                <div class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3">
                    <div>
                        <p class="font-semibold text-slate-900"><span class="pr-mono">{{ $release['version'] }}</span> <x-protection.badge tone="emerald">{{ $release['channel'] }}</x-protection.badge> <x-protection.badge>{{ $release['platform'] }}</x-protection.badge></p>
                        <p class="text-xs text-slate-500">{{ $release['file_name'] }} · {{ ProtectionFormat::bytes($release['size_bytes']) }}</p>
                    </div>
                    <p class="text-sm text-slate-700">{{ number_format($release['installed_devices']) }} {{ \Illuminate\Support\Str::plural('device', $release['installed_devices']) }} on this version</p>
                </div>
            @empty
                <x-protection.empty title="No engine release is active" class="mt-4">The native kernel driver (test-signed, lab only) ships inside engine releases; see Engine &amp; Driver Releases.</x-protection.empty>
            @endforelse
        </article>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex items-start justify-between gap-3">
            <div>
                <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Commands</p>
                <h3 class="mt-1 text-lg font-semibold text-slate-900">Recent commands</h3>
            </div>
        </div>
        @if (empty($recentCommands))
            <x-protection.empty title="No commands have been sent yet" class="mt-4">Commands created from Protected Devices, Groups, Policies or Maintenance Schedules show up here.</x-protection.empty>
        @else
            <div class="mt-3 overflow-x-auto">
                <table class="pr-table min-w-[40rem]">
                    <thead><tr><th>Action</th><th>Device</th><th>Status</th><th>Created</th></tr></thead>
                    <tbody>
                        @foreach ($recentCommands as $command)
                            <tr>
                                <td>{{ ProtectionFormat::actionLabel($command['action']) }}<p class="text-[11px] text-slate-500">{{ ProtectionFormat::paramSummary($command['action'], $command['params']) }}</p></td>
                                <td><a href="{{ route('admin.protection.devices.show', ['deviceId' => $command['device_id']]) }}" class="hover:underline">{{ $command['hostname'] ?? $command['device_id'] }}</a></td>
                                <td><x-protection.command-badge :command="$command" />@if ($command['error_code'])<p class="mt-1 text-[11px] text-slate-500 pr-mono">{{ $command['error_code'] }}</p>@endif</td>
                                <td>
                                    <x-protection.time :value="$command['created_at']" />
                                    @if ($command['batch_id'])<a href="{{ route('admin.protection.batches.show', ['batchId' => $command['batch_id']]) }}" class="text-[11px] text-slate-500 underline">batch</a>@endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="grid gap-5 xl:grid-cols-[1.2fr,0.8fr]">
        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Events</p>
                    <h3 class="mt-1 text-lg font-semibold text-slate-900">Latest protection events</h3>
                </div>
                <a href="{{ route('admin.protection.events') }}" class="pr-btn pr-btn-secondary pr-btn-sm">All events</a>
            </div>
            @forelse ($overview['recent_events'] as $event)
                <div class="mt-2 flex flex-wrap items-start justify-between gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm">
                    <div class="min-w-0">
                        <p class="flex flex-wrap items-center gap-2"><x-protection.severity :severity="$event['severity']" /> <span class="text-xs font-medium" title="{{ $event['type'] }}">{{ \App\Support\Protection\ProtectionFormat::eventTypeLabel($event['type']) }}</span> <a href="{{ route('admin.protection.devices.show', ['deviceId' => $event['device_id']]) }}" class="font-medium hover:underline">{{ $event['hostname'] ?? $event['device_id'] }}</a></p>
                        @if ($event['message'])<p class="mt-1 text-xs text-slate-600">{{ $event['message'] }}</p>@endif
                    </div>
                    <x-protection.time :value="$event['occurred_at']" class="text-right text-xs text-slate-600" />
                </div>
            @empty
                <x-protection.empty title="No protection events yet" class="mt-4">Engine events and server-side status transitions are recorded here as devices report.</x-protection.empty>
            @endforelse
        </article>

        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Last 14 days</p>
            <h3 class="mt-1 text-lg font-semibold text-slate-900">Events per day</h3>
            <div class="mt-4 overflow-x-auto pb-2">
                <div class="pr-trend" role="img" aria-label="Protection events per day, split by severity">
                    @foreach ($trend as $day)
                        @php $dayTotal = $day['info'] + $day['warning'] + $day['critical']; @endphp
                        <div class="text-center" title="{{ $day['date'] }}: {{ $dayTotal }} events">
                            <div class="flex h-28 flex-col justify-end overflow-hidden rounded-md border border-slate-200 bg-slate-50">
                                @if ($day['critical'] > 0)<div class="bg-rose-500" style="height: {{ max(6, $day['critical'] / $trendMax * 100) }}%"></div>@endif
                                @if ($day['warning'] > 0)<div class="bg-amber-500" style="height: {{ max(6, $day['warning'] / $trendMax * 100) }}%"></div>@endif
                                @if ($day['info'] > 0)<div class="bg-sky-500" style="height: {{ max(6, $day['info'] / $trendMax * 100) }}%"></div>@endif
                            </div>
                            <p class="mt-1 text-[10px] text-slate-500">{{ substr($day['date'], 8, 2) }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
            <p class="mt-2 flex flex-wrap items-center gap-3 text-[11px] text-slate-500"><span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-sky-500"></span>info</span><span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-amber-500"></span>warning</span><span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-rose-500"></span>critical</span></p>
        </article>
    </section>
        </div>
    </details>
</x-protection.page>
