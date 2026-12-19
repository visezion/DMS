<x-admin-layout title="Authentication activity" heading="Windows sign-in">
    @php
        $series = $stats['series'];
        $max = max(1, collect($series)->map(fn ($p) => $p['ok'] + $p['failed'])->max() ?? 1);
        $n = max(1, count($series));
        $w = 720; $h = 160; $pad = 4; $slot = ($w - 2 * $pad) / $n; $bar = max(1, $slot - 2);
        $successResults = \App\Services\Identity\Logon\LogonEventService::SUCCESS_RESULTS;
        $fmt = fn (?int $ms) => $ms === null ? '-' : $ms.' ms';
    @endphp
    <div class="space-y-5" data-logon-activity>
        @include('admin.identity.logon.partials.subnav', ['title' => 'Authentication activity', 'description' => 'Windows sign-ins, successes and failures', 'icon' => 'activity'])

        @include('partials.modern-desk.directory-kit')
        @include('partials.modern-desk.logon-activity')

        <div class="space-y-5" data-dir-classic>
        @if (! empty($filterErrors))
            <div class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert" data-logon-filter-errors>
                @foreach ($filterErrors as $filterError)<p>{{ $filterError }}</p>@endforeach
            </div>
        @endif

        <x-ui.card title="Filters" icon="sliders-horizontal">
            <form method="GET" action="{{ route('admin.identity.logon.activity') }}" class="grid gap-3 md:grid-cols-3 lg:grid-cols-6 items-end">
                <x-ui.field label="Time window"><select class="ds-select" name="window">@foreach (['1h' => 'Last hour', '24h' => 'Last 24 hours', '7d' => 'Last 7 days', '30d' => 'Last 30 days'] as $k => $label)<option value="{{ $k }}" @selected($filters['window'] === $k)>{{ $label }}</option>@endforeach</select></x-ui.field>
                <x-ui.field label="Result"><select class="ds-select" name="result"><option value="">All</option><option value="success" @selected(($filters['result'] ?? '') === 'success')>Successful</option><option value="failed" @selected(($filters['result'] ?? '') === 'failed')>Failed</option></select></x-ui.field>
                <x-ui.field label="User"><input class="ds-input" name="user" value="{{ $filters['user'] ?? '' }}" maxlength="190"></x-ui.field>
                <x-ui.field label="Computer"><input class="ds-input" name="computer" value="{{ $filters['computer'] ?? '' }}" maxlength="190"></x-ui.field>
                <x-ui.field label="From (optional)"><input class="ds-input" type="datetime-local" name="from" value="{{ is_string(request()->query('from')) ? request()->query('from') : '' }}"></x-ui.field>
                <x-ui.field label="To (optional)"><input class="ds-input" type="datetime-local" name="to" value="{{ is_string(request()->query('to')) ? request()->query('to') : '' }}"></x-ui.field>
                <div class="md:col-span-3 lg:col-span-6"><x-ui.button type="submit" variant="primary" icon="search">Apply</x-ui.button></div>
            </form>
        </x-ui.card>

        <div class="grid gap-3 md:grid-cols-4">
            <x-ui.stat label="Successful" :value="$stats['successful']" icon="circle-check" data-kpi="successful" />
            <x-ui.stat label="Failed" :value="$stats['failed']" icon="circle-x" :tone="$stats['failed'] > 0 ? 'warning' : null" data-kpi="failed" />
            <x-ui.stat label="Average latency" :value="$fmt($stats['avg_latency_ms'])" data-kpi="avg" />
            <x-ui.stat label="95th percentile latency" :value="$fmt($stats['p95_latency_ms'])" data-kpi="p95" />
        </div>

        <x-ui.card icon="activity" :title="$stats['hourly'] ? 'Sign-ins per hour' : 'Sign-ins per day'" description="Successful (accent) and failed (red) sign-ins.">
            <svg viewBox="0 0 {{ $w }} {{ $h + 22 }}" role="img" aria-label="Sign-ins over time" style="width:100%;height:auto" data-activity-chart>
                @foreach ($series as $i => $p)
                    @php
                        $x = $pad + $i * $slot;
                        $hOk = $p['ok'] / $max * $h; $hFail = $p['failed'] / $max * $h;
                    @endphp
                    <g><title>{{ $p['label'] }}: {{ $p['ok'] }} successful, {{ $p['failed'] }} failed</title>
                        <rect x="{{ round($x, 1) }}" y="{{ round($h - $hOk, 1) }}" width="{{ round($bar, 1) }}" height="{{ round($hOk, 1) }}" style="fill:var(--ds-accent)" />
                        <rect x="{{ round($x, 1) }}" y="{{ round($h - $hOk - $hFail, 1) }}" width="{{ round($bar, 1) }}" height="{{ round($hFail, 1) }}" style="fill:var(--ds-danger-fg)" />
                    </g>
                @endforeach
                <line x1="0" y1="{{ $h }}" x2="{{ $w }}" y2="{{ $h }}" style="stroke:var(--ds-border-strong)" />
                <text x="{{ $pad }}" y="{{ $h + 16 }}" font-size="11" style="fill:var(--ds-muted)">{{ $series[0]['label'] ?? '' }}</text>
                <text x="{{ $w - $pad }}" y="{{ $h + 16 }}" font-size="11" text-anchor="end" style="fill:var(--ds-muted)">{{ $series[count($series) - 1]['label'] ?? '' }}</text>
                <text x="{{ $w - $pad }}" y="12" font-size="11" text-anchor="end" style="fill:var(--ds-muted)">max {{ $max }}</text>
            </svg>
        </x-ui.card>

        <x-ui.card title="Sign-in attempts" icon="list-checks" flush>
            <div class="ds-table-wrap">
                <table class="ds-table" data-activity-table>
                    <thead><tr><th>Time</th><th>User</th><th>Computer</th><th>Action</th><th>Result</th><th>Reason</th><th>Latency</th></tr></thead>
                    <tbody>
                        @forelse ($rows as $e)
                            <tr>
                                <td>{{ $e->at->format('Y-m-d H:i:s') }}</td>
                                <td>{{ $e->username }}</td>
                                <td>@if ($e->device_id && $canDevices)<a href="{{ route('admin.devices.show', $e->device_id) }}">{{ $e->computer ?: ($devices[$e->device_id] ?? $e->device_id) }}</a>@else{{ $e->computer ?: '-' }}@endif</td>
                                <td>{{ str_replace('_', ' ', $e->op) }}</td>
                                <td><x-ui.badge :tone="in_array($e->result, $successResults, true) ? 'success' : 'danger'" :label="str_replace('_', ' ', $e->result)" /></td>
                                <td>{{ $e->reason ?: '-' }}</td>
                                <td>{{ $e->latency_ms !== null ? $e->latency_ms.' ms' : '-' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7"><x-ui.empty icon="activity" title="No sign-in attempts in this period." text="Try a longer time window or clear the filters." /></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="p-3">{{ $rows->links() }}</div>
        </x-ui.card>
        </div>
    </div>
</x-admin-layout>
