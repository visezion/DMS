@php
    use App\Support\Protection\ProtectionFormat;

    $trendMax = max(1, collect($trend)->max(fn ($day) => $day['info'] + $day['warning'] + $day['critical']));
    $activeSeverity = $filters['severity'] ?? [];
@endphp
@php
    $sumInfo = (int) collect($trend)->sum('info');
    $sumWarning = (int) collect($trend)->sum('warning');
    $sumCritical = (int) collect($trend)->sum('critical');
@endphp
<x-protection.page title="History" description="What happened on your PCs" help="What happened on your PCs, newest first: restarts, maintenance, warnings and problems. Times use the application time zone.">
    @include('partials.modern-desk.protection-admin-strip', ['stats' => [
        ['label' => 'Critical', 'value' => number_format($sumCritical), 'tone' => $sumCritical > 0 ? 'bad' : 'ok', 'hint' => 'Last 14 days', 'href' => route('admin.protection.events', ['severity' => 'critical'])],
        ['label' => 'Warnings', 'value' => number_format($sumWarning), 'tone' => $sumWarning > 0 ? 'warn' : 'ok', 'hint' => 'Last 14 days', 'href' => route('admin.protection.events', ['severity' => 'warning'])],
        ['label' => 'Information', 'value' => number_format($sumInfo), 'hint' => 'Last 14 days', 'href' => route('admin.protection.events', ['severity' => 'info'])],
    ]])

    <section class="ds-stats" data-x-classic-ev aria-label="Events in the last 14 days" data-events-summary>
        <x-ui.stat label="Critical" :value="number_format($sumCritical)" icon="circle-x" :tone="$sumCritical > 0 ? 'danger' : null" hint="Last 14 days" />
        <x-ui.stat label="Warnings" :value="number_format($sumWarning)" icon="triangle-alert" :tone="$sumWarning > 0 ? 'warning' : null" hint="Last 14 days" />
        <x-ui.stat label="Information" :value="number_format($sumInfo)" icon="info" hint="Last 14 days" />
    </section>

    <section data-x-classic-ev class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Last 14 days</p>
        <div class="mt-3 overflow-x-auto pb-1">
            <div class="pr-trend" role="img" aria-label="Protection events per day, split by severity">
                @foreach ($trend as $day)
                    @php $dayTotal = $day['info'] + $day['warning'] + $day['critical']; @endphp
                    <div class="text-center" title="{{ $day['date'] }}: {{ $dayTotal }} events ({{ $day['critical'] }} critical, {{ $day['warning'] }} warning, {{ $day['info'] }} info)">
                        <div class="flex h-24 flex-col justify-end overflow-hidden rounded-md border border-slate-200 bg-slate-50">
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
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <form method="GET" action="{{ route('admin.protection.events') }}" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            @if (! empty($filters['device_id']))
                <input type="hidden" name="device_id" value="{{ $filters['device_id'] }}">
                <div class="sm:col-span-2 xl:col-span-4 text-sm text-slate-700">Only events of <a href="{{ route('admin.protection.devices.show', ['deviceId' => $filters['device_id']]) }}" class="font-semibold underline">{{ $deviceName ?? $filters['device_id'] }}</a>. <a href="{{ route('admin.protection.events', array_diff_key(request()->query(), ['device_id' => 1, 'page' => 1])) }}" class="underline">Show all devices</a></div>
            @endif
            <div><label for="e-search" class="pr-label">Search type or message</label><input id="e-search" type="text" name="search" value="{{ $filters['search'] ?? '' }}" maxlength="100" class="pr-field"></div>
            <div>
                <label for="e-type" class="pr-label">Event type</label>
                <select id="e-type" name="type" class="pr-field">
                    <option value="">Any type</option>
                    @foreach ($types as $type)<option value="{{ $type }}" @selected(($filters['type'] ?? null) === $type)>{{ ProtectionFormat::eventTypeLabel($type) }}</option>@endforeach
                </select>
            </div>
            <div>
                <label for="e-severity" class="pr-label">Severity</label>
                <select id="e-severity" name="severity" class="pr-field">
                    <option value="">Any severity</option>
                    @foreach ($severities as $severity)<option value="{{ $severity }}" @selected($activeSeverity === [$severity])>{{ $severity }}</option>@endforeach
                </select>
            </div>
            <div>
                <label for="e-source" class="pr-label">Source</label>
                <select id="e-source" name="source" class="pr-field"><option value="">Engine and server</option><option value="engine" @selected(($filters['source'] ?? null) === 'engine')>Engine (on the device)</option><option value="server" @selected(($filters['source'] ?? null) === 'server')>Server</option></select>
            </div>
            <div>
                <label for="e-group" class="pr-label">Group</label>
                <select id="e-group" name="group_id" class="pr-field">
                    <option value="">Any group</option>
                    @foreach ($groups as $group)<option value="{{ $group->id }}" @selected(($filters['group_id'] ?? null) === $group->id)>{{ $group->name }}</option>@endforeach
                </select>
            </div>
            <div><label for="e-from" class="pr-label">From</label><input id="e-from" type="date" name="from" value="{{ $fromInput }}" class="pr-field"></div>
            <div><label for="e-to" class="pr-label">To</label><input id="e-to" type="date" name="to" value="{{ $toInput }}" class="pr-field"></div>
            <div>
                <label for="e-order" class="pr-label">Order</label>
                <select id="e-order" name="order" class="pr-field"><option value="desc">Newest first</option><option value="asc" @selected(($filters['order'] ?? 'desc') === 'asc')>Oldest first</option></select>
            </div>
            <div class="flex items-end gap-2 sm:col-span-2 xl:col-span-4"><button type="submit" class="pr-btn pr-btn-primary">Apply filters</button><a href="{{ route('admin.protection.events') }}" class="pr-btn pr-btn-secondary">Clear</a></div>
        </form>
    </section>

    <section data-x-classic-ev class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <h3 class="flex items-center gap-2 font-semibold text-slate-900"><x-icon name="history" :size="16" /><span>Events</span></h3>
            <p class="text-xs text-slate-500">@if ($events->total() > 0)Showing {{ $events->firstItem() }}-{{ $events->lastItem() }} of {{ number_format($events->total()) }}@else No events to show @endif</p>
        </div>
        @if ($events->total() === 0)
            <x-protection.empty icon="history" title="{{ array_diff_key($filters, ['order' => 1]) === [] && $fromInput === '' && $toInput === '' ? 'No protection event has been recorded yet' : 'No event matches these filters' }}">
                Events arrive with device reports and when the server sees a status change. Old events are pruned after the retention period set in Protection Settings.
            </x-protection.empty>
        @else
            <div class="overflow-x-auto">
                <table class="pr-table min-w-[48rem]">
                    <thead><tr><th>Occurred</th><th>Severity</th><th>Event</th><th>Device</th><th>Source</th><th>Received</th></tr></thead>
                    <tbody>
                        @foreach ($events as $event)
                            <tr data-event-row="{{ $event['id'] }}">
                                <td><x-protection.time :value="$event['occurred_at']" /></td>
                                <td><x-protection.severity :severity="$event['severity']" /></td>
                                <td>
                                    <span class="text-xs font-medium" title="{{ $event['type'] }}">{{ ProtectionFormat::eventTypeLabel($event['type']) }}</span>
                                    @if ($event['message'])<p class="text-xs text-slate-600">{{ $event['message'] }}</p>@endif
                                    @if (! empty($event['details']))<details class="mt-1"><summary class="pr-summary text-[11px] text-slate-500 underline">details</summary><pre class="pr-code mt-1">{{ ProtectionFormat::json($event['details']) }}</pre></details>@endif
                                </td>
                                <td><a href="{{ route('admin.protection.devices.show', ['deviceId' => $event['device_id']]) }}" class="font-medium hover:underline">{{ $event['hostname'] ?? $event['device_id'] }}</a></td>
                                <td class="text-xs text-slate-500">{{ $event['source'] }}</td>
                                <td><x-protection.time :value="$event['received_at']" :relative="false" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-4">{{ $events->links('admin.protection.partials.pagination') }}</div>
        @endif
    </section>
    @include('partials.modern-desk.protection-events')
</x-protection.page>
