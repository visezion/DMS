{{--
    Maintenance executions (ProtectionPresenter::execution rows). Inputs: $executions (paginator), $showSchedule (bool).
--}}
@php
    use App\Support\Protection\ProtectionFormat;
    $showSchedule = $showSchedule ?? true;
@endphp
@if ($executions->total() === 0)
    <x-protection.empty title="No maintenance run recorded" >A run appears here for every device when a schedule opens a window, or when an operator starts maintenance.</x-protection.empty>
@else
    <div class="overflow-x-auto">
        <table class="pr-table min-w-[56rem]">
            <thead><tr><th>Window</th>@if ($showSchedule)<th>Schedule</th>@endif<th>Device</th><th>Status</th><th>What happened</th><th>Started</th><th>Finished</th></tr></thead>
            <tbody>
                @foreach ($executions as $execution)
                    <tr data-execution-row="{{ $execution['id'] }}">
                        <td><x-protection.time :value="$execution['window_start']" :relative="false" /><p class="text-[11px] text-slate-500">until {{ ProtectionFormat::dateTime($execution['window_end']) }}</p></td>
                        @if ($showSchedule)
                            <td>@if ($execution['schedule_id'])<a href="{{ route('admin.protection.schedules.show', ['scheduleId' => $execution['schedule_id']]) }}" class="hover:underline">{{ $execution['schedule_name'] ?? 'Schedule' }}</a>@else<span class="text-slate-500">{{ $execution['schedule_name'] ?? 'started by an operator' }}</span>@endif</td>
                        @endif
                        <td><a href="{{ route('admin.protection.devices.show', ['deviceId' => $execution['device_id']]) }}" class="font-medium hover:underline">{{ $execution['hostname'] ?? $execution['device_id'] }}</a></td>
                        <td><x-protection.badge :tone="ProtectionFormat::executionTone($execution['status'])">{{ $execution['status'] }}</x-protection.badge>@if ($execution['phase'])<p class="mt-1 text-[11px] text-slate-500">phase {{ $execution['phase'] }}</p>@endif</td>
                        <td class="text-xs text-slate-600">
                            @if ($execution['outcome'])
                                <span class="pr-mono">{{ $execution['outcome'] }}</span>
                                @if (ProtectionFormat::maintenanceOutcome($execution['outcome']))<p class="text-[11px] text-slate-500">{{ ProtectionFormat::maintenanceOutcome($execution['outcome']) }}</p>@endif
                            @else
                                {{ ProtectionFormat::EMPTY }}
                            @endif
                            @if (! empty($execution['details']))
                                <details class="mt-1"><summary class="pr-summary text-[11px] text-slate-500 underline">log</summary><pre class="pr-code mt-1">{{ ProtectionFormat::json($execution['details']) }}</pre></details>
                            @endif
                        </td>
                        <td><x-protection.time :value="$execution['started_at']" :relative="false" /></td>
                        <td><x-protection.time :value="$execution['finished_at']" :relative="false" /></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $executions->links('admin.protection.partials.pagination') }}</div>
@endif
