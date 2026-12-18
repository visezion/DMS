@php
    use App\Services\Protection\ProtectionStatus;
    use App\Support\Protection\ProtectionFormat;

    $distribution = $summary['status_distribution'];
    $totalDevices = array_sum($distribution);
    $maintenance = $summary['maintenance_outcomes'];
    $commands = $summary['command_outcomes'];
    $attention = $summary['devices_needing_attention'];
    $trend = $summary['event_trend'];
    $trendMax = max(1, collect($trend)->max(fn ($day) => $day['info'] + $day['warning'] + $day['critical']));
    $statusColors = [
        'protected' => '#10b981', 'unprotected' => '#f97316', 'maintenance' => '#0ea5e9', 'pending_restart' => '#f59e0b',
        'offline' => '#94a3b8', 'unsupported' => '#8b5cf6', 'error' => '#f43f5e', 'unknown' => '#cbd5e1',
    ];
    $ring = [];
    $cursor = 0.0;
    foreach (ProtectionStatus::DISPLAY_STATUSES as $statusKey) {
        $count = (int) ($distribution[$statusKey] ?? 0);
        if ($count === 0 || $totalDevices === 0) { continue; }
        $end = $cursor + ($count / $totalDevices) * 360;
        $ring[] = $statusColors[$statusKey].' '.round($cursor, 2).'deg '.round($end, 2).'deg';
        $cursor = $end;
    }
    $commandStatuses = ['succeeded', 'failed', 'queued', 'sent', 'acked', 'running', 'pending_approval', 'expired', 'cancelled', 'rejected'];
    $presetFrom = fn (int $days) => now()->subDays($days - 1)->format('Y-m-d');
@endphp
<x-protection.page title="Reports" description="Maintenance and command results" help="How maintenance and commands went in a date range, and the PCs that need attention now. Status figures describe your PCs right now, not the range.">
    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <form method="GET" action="{{ route('admin.protection.reports') }}" class="flex flex-wrap items-end gap-3">
            <div><label for="rp-from" class="pr-label">From</label><input id="rp-from" type="date" name="from" value="{{ $from }}" class="pr-field"></div>
            <div><label for="rp-to" class="pr-label">To (inclusive)</label><input id="rp-to" type="date" name="to" value="{{ $to }}" class="pr-field"></div>
            <button type="submit" class="pr-btn pr-btn-primary">Show range</button>
            <span class="flex flex-wrap gap-2 text-xs">
                @foreach ([7, 30, 90] as $days)
                    <a href="{{ route('admin.protection.reports', ['from' => $presetFrom($days), 'to' => now()->format('Y-m-d')]) }}" class="pr-btn pr-btn-secondary pr-btn-sm">Last {{ $days }} days</a>
                @endforeach
            </span>
        </form>
        @if ($invalidRange)<p class="pr-error">That date range was not valid, so the default range (the last 30 days) is shown.</p>@endif
    </section>


    @include('partials.modern-desk.protection-admin-strip', ['stats' => [
        ['label' => 'In error', 'value' => number_format($attention['error']), 'tone' => $attention['error'] > 0 ? 'bad' : 'ok', 'hint' => 'Engine or provider failed', 'href' => route('admin.protection.devices', ['status' => 'error'])],
        ['label' => 'Restart pending', 'value' => number_format($attention['pending_restart']), 'tone' => $attention['pending_restart'] > 0 ? 'warn' : 'ok', 'hint' => 'Current and next session differ', 'href' => route('admin.protection.devices', ['restart_required' => 1])],
        ['label' => 'Overlay critical or full', 'value' => number_format($attention['overlay_critical_or_exhausted']), 'tone' => $attention['overlay_critical_or_exhausted'] > 0 ? 'bad' : 'ok', 'hint' => 'Needs a restart soon', 'href' => route('admin.protection.devices', ['overlay_status' => 'critical'])],
        ['label' => 'Silent for 24 h', 'value' => number_format($attention['not_reporting_24h']), 'tone' => $attention['not_reporting_24h'] > 0 ? 'warn' : 'ok', 'hint' => 'Reported before, not since'],
        ['label' => 'Critical events, 24 h', 'value' => number_format($attention['critical_events_24h']), 'tone' => $attention['critical_events_24h'] > 0 ? 'bad' : 'ok', 'href' => route('admin.protection.events', ['severity' => 'critical'])],
    ]])
    <section data-x-classic-rp class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5" aria-label="Devices needing attention">
        <x-protection.metric label="In error" :value="number_format($attention['error'])" hint="Engine or provider failed" :tone="$attention['error'] > 0 ? 'rose' : 'slate'" :href="route('admin.protection.devices', ['status' => 'error'])" />
        <x-protection.metric label="Restart pending" :value="number_format($attention['pending_restart'])" hint="Current and next session differ" :tone="$attention['pending_restart'] > 0 ? 'amber' : 'slate'" :href="route('admin.protection.devices', ['restart_required' => 1])" />
        <x-protection.metric label="Overlay critical or full" :value="number_format($attention['overlay_critical_or_exhausted'])" hint="Needs a restart soon" :tone="$attention['overlay_critical_or_exhausted'] > 0 ? 'rose' : 'slate'" :href="route('admin.protection.devices', ['overlay_status' => 'critical'])" />
        <x-protection.metric label="Silent for 24 h" :value="number_format($attention['not_reporting_24h'])" hint="Reported before, not since" :tone="$attention['not_reporting_24h'] > 0 ? 'amber' : 'slate'" />
        <x-protection.metric label="Critical events, 24 h" :value="number_format($attention['critical_events_24h'])" :tone="$attention['critical_events_24h'] > 0 ? 'rose' : 'slate'" :href="route('admin.protection.events', ['severity' => 'critical'])" />
    </section>

    <section class="grid gap-5 xl:grid-cols-2">
        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Right now</p>
            <h3 class="mt-1 text-lg font-semibold text-slate-900">Status distribution</h3>
            @if ($totalDevices === 0)
                <x-protection.empty title="No devices are enrolled" class="mt-4" />
            @else
                <div class="mt-4 grid items-center gap-5 sm:grid-cols-[10rem,1fr]">
                    <div class="mx-auto"><div class="pr-ring h-36 w-36" style="background: conic-gradient({{ implode(', ', $ring) }});" role="img" aria-label="Status distribution of {{ $totalDevices }} devices"></div></div>
                    <ul class="space-y-1">
                        @foreach (ProtectionStatus::DISPLAY_STATUSES as $statusKey)
                            <li class="flex items-center justify-between gap-3 text-sm"><span class="flex items-center gap-2 text-slate-700"><span class="h-2.5 w-2.5 rounded-full" style="background: {{ $statusColors[$statusKey] }}"></span>{{ ProtectionFormat::statusLabel($statusKey) }}</span><span class="font-semibold">{{ number_format($distribution[$statusKey] ?? 0) }}</span></li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </article>

        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">{{ $from }} to {{ $to }}</p>
            <h3 class="mt-1 text-lg font-semibold text-slate-900">Maintenance outcomes</h3>
            @if ($maintenance['total'] === 0)
                <x-protection.empty title="No maintenance ran in this range" class="mt-4" />
            @else
                <p class="mt-3 text-sm text-slate-700">{{ number_format($maintenance['total']) }} runs · success rate <strong>{{ ProtectionFormat::percent($maintenance['success_rate_percent']) }}</strong> <span class="text-xs text-slate-500">(completed of all finished runs; skipped and unfinished runs are not counted)</span></p>
                <ul class="mt-3 space-y-2">
                    @foreach ($maintenance['by_status'] as $status => $count)
                        <li>
                            <div class="flex items-center justify-between text-sm"><x-protection.badge :tone="ProtectionFormat::executionTone($status)">{{ $status }}</x-protection.badge><span class="font-semibold">{{ number_format($count) }}</span></div>
                            <x-protection.bar :percent="$count / $maintenance['total'] * 100" :tone="in_array($status, ['completed'], true) ? 'emerald' : (in_array($status, ['failed', 'timed_out'], true) ? 'rose' : 'slate')" />
                        </li>
                    @endforeach
                </ul>
                <a href="{{ route('admin.protection.schedules', ['tab' => 'history', 'from' => $from, 'to' => $to]) }}" class="mt-3 inline-block text-xs underline">Open the run history for this range</a>
            @endif
        </article>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <p class="text-xs uppercase tracking-[0.18em] text-slate-500">{{ $from }} to {{ $to }}</p>
        <h3 class="mt-1 text-lg font-semibold text-slate-900">Command outcomes</h3>
        @if ($commands['total'] === 0)
            <x-protection.empty title="No command was created in this range" class="mt-4" />
        @else
            <p class="mt-3 text-sm text-slate-700">{{ number_format($commands['total']) }} commands · success rate <strong>{{ ProtectionFormat::percent($commands['success_rate_percent']) }}</strong> <span class="text-xs text-slate-500">(succeeded of succeeded plus failed)</span></p>
            <div class="mt-3 overflow-x-auto">
                <table class="pr-table min-w-[40rem]">
                    <thead><tr><th>Action</th>@foreach ($commandStatuses as $status)<th>{{ ProtectionFormat::commandStatusLabel($status) }}</th>@endforeach</tr></thead>
                    <tbody>
                        @foreach ($commands['by_action'] as $action => $byStatus)
                            <tr>
                                <td>{{ ProtectionFormat::actionLabel($action) }}</td>
                                @foreach ($commandStatuses as $status)<td class="{{ ($byStatus[$status] ?? 0) === 0 ? 'text-slate-300' : 'font-semibold' }}">{{ $byStatus[$status] ?? 0 }}</td>@endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if (! empty($commands['top_errors']))
                <div class="mt-4">
                    <p class="text-sm font-semibold text-slate-800">Most common failures</p>
                    <ul class="mt-2 space-y-1 text-sm">
                        @foreach ($commands['top_errors'] as $error)
                            <li><span class="pr-mono text-xs">{{ $error['error_code'] }}</span> <span class="font-semibold">{{ $error['count'] }}x</span> <span class="text-xs text-slate-500">{{ ProtectionFormat::errorHint($error['error_code']) }}</span></li>
                        @endforeach
                    </ul>
                </div>
            @endif
        @endif
    </section>

    <section class="grid gap-5 xl:grid-cols-2">
        @include('admin.protection.partials.provider-fleet', ['providerFleet' => $summary['provider_fleet']])
        @include('admin.protection.partials.native-fleet', ['nativeFleet' => $summary['native_driver']])
    </section>

    <section class="grid gap-5 xl:grid-cols-2">
        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Right now</p>
            <h3 class="mt-1 text-lg font-semibold text-slate-900">Fullest overlays</h3>
            @if (empty($summary['top_overlay_usage']))
                <x-protection.empty title="No device reports overlay usage" class="mt-4" />
            @else
                <div class="mt-3 overflow-x-auto">
                    <table class="pr-table min-w-[26rem]">
                        <thead><tr><th>Device</th><th>Used</th><th>State</th></tr></thead>
                        <tbody>
                            @foreach ($summary['top_overlay_usage'] as $row)
                                @php $tone = match ($row['status']) { 'critical', 'exhausted' => 'rose', 'warning' => 'amber', default => 'sky' }; @endphp
                                <tr>
                                    <td><a href="{{ route('admin.protection.devices.show', ['deviceId' => $row['device_id']]) }}" class="font-medium hover:underline">{{ $row['hostname'] ?? $row['device_id'] }}</a></td>
                                    <td><x-protection.bar :percent="$row['used_percent']" :tone="$tone" :label="ProtectionFormat::megabytes($row['used_mb']).' of '.ProtectionFormat::megabytes($row['max_mb']).' ('.ProtectionFormat::percent($row['used_percent']).')'" /></td>
                                    <td><x-protection.badge :tone="$tone">{{ $row['status'] ?? 'unknown' }}</x-protection.badge></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </article>

        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Last {{ count($trend) }} {{ \Illuminate\Support\Str::plural('day', count($trend)) }}, up to {{ $to }}</p>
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
                            <p class="mt-1 text-[10px] text-slate-500">{{ substr($day['date'], 5) }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
            <p class="mt-2 flex flex-wrap items-center gap-3 text-[11px] text-slate-500"><span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-sky-500"></span>info</span><span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-amber-500"></span>warning</span><span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-rose-500"></span>critical</span></p>
        </article>
    </section>
</x-protection.page>
