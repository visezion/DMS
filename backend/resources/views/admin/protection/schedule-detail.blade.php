@php
    use App\Services\Protection\ProtectionTime;
    use App\Support\Protection\ProtectionFormat;

    $next = ProtectionTime::parse($schedule['next_run_at']);
    $overdue = $schedule['enabled'] && $next !== null && $next->lt(now()->subMinutes(5));
    $summary = $schedule['execution_summary'] ?? [];
@endphp
<x-protection.page :title="$schedule['name']" description="Maintenance schedule" :help="$schedule['description'] ?: 'Maintenance schedule and its run history.'">
    <x-slot:actions>
        <a href="{{ route('admin.protection.schedules') }}" class="pr-btn pr-btn-secondary">All schedules</a>
        @if ($can['manage'])
            <form method="POST" action="{{ route('admin.protection.schedules.toggle', ['scheduleId' => $schedule['id']]) }}">@csrf<button class="pr-btn pr-btn-secondary">{{ $schedule['enabled'] ? 'Pause' : 'Enable' }}</button></form>
            <a href="{{ route('admin.protection.schedules.edit', ['scheduleId' => $schedule['id']]) }}" class="pr-btn pr-btn-primary">Edit</a>
            <form method="POST" action="{{ route('admin.protection.schedules.destroy', ['scheduleId' => $schedule['id']]) }}" onsubmit="return confirm('Delete this schedule? Its run history is kept; runs that have not started are skipped.');">@csrf @method('DELETE')<button class="pr-btn pr-btn-danger" data-schedule-delete>Delete</button></form>
        @endif
    </x-slot:actions>

    @include('partials.modern-desk.protection-admin-strip', ['stats' => [
        ['label' => 'State', 'value' => $schedule['enabled'] ? 'Enabled' : 'Paused', 'tone' => $schedule['enabled'] ? 'ok' : 'warn'],
        ['label' => 'Next run', 'value' => ($schedule['enabled'] && $next) ? $next->setTimezone(config('app.timezone', 'UTC'))->locale(app()->getLocale())->translatedFormat('j M, H:i') : 'None', 'tone' => $overdue ? 'bad' : null, 'hint' => $overdue ? 'Overdue: is the scheduler running?' : null],
        ['label' => 'Window', 'value' => ProtectionFormat::minutes($schedule['duration_minutes'])],
        ['label' => 'Tasks', 'value' => number_format(count($taskLines))],
    ]])
    @include('partials.modern-desk.protection-schedule-detail')
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-psd-classic>
        <dl class="grid gap-4 text-sm sm:grid-cols-2 xl:grid-cols-4">
            <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">State</dt><dd class="mt-1"><x-protection.badge :tone="$schedule['enabled'] ? 'emerald' : 'amber'">{{ $schedule['enabled'] ? 'enabled' : 'paused' }}</x-protection.badge></dd></div>
            <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Target</dt><dd class="font-medium">{{ $schedule['target']['name'] ?? 'Unknown target' }} <span class="text-xs font-normal text-slate-500">({{ $schedule['target']['type'] }})</span></dd></div>
            <div class="sm:col-span-2"><dt class="text-[11px] uppercase tracking-wide text-slate-500">When</dt><dd class="font-medium">{{ ProtectionFormat::recurrence($schedule) }}, {{ ProtectionFormat::minutes($schedule['duration_minutes']) }} window</dd></div>
            <div>
                <dt class="text-[11px] uppercase tracking-wide text-slate-500">Next run</dt>
                <dd>@if ($schedule['enabled'] && $next)<x-protection.time :value="$schedule['next_run_at']" />@if ($overdue)<x-protection.badge tone="rose" class="mt-1">overdue: is the scheduler running?</x-protection.badge>@endif @else<span class="text-slate-400">{{ $schedule['enabled'] ? 'no further run' : 'paused' }}</span>@endif</dd>
            </div>
            <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Last run</dt><dd><x-protection.time :value="$schedule['last_run_at']" />@if ($schedule['last_run_status'])<x-protection.badge class="mt-1">{{ $schedule['last_run_status'] }}</x-protection.badge>@endif</dd></div>
            <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Options</dt><dd class="text-xs text-slate-700">{{ $schedule['require_no_users'] ? 'only when nobody is signed in' : 'starts even with users signed in' }} · restart delay {{ $schedule['restart_delay_seconds'] }} s · {{ $schedule['max_concurrency'] }} devices at once</dd></div>
            <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Lock users</dt><dd class="text-xs text-slate-700">@if ($schedule['lock_users'])requested, but this engine build refuses it. Saving the schedule switches it off.@else not requested @endif</dd></div>
        </dl>

        <div class="mt-5">
            <p class="text-[11px] uppercase tracking-wide text-slate-500">Tasks</p>
            <ol class="mt-2 list-decimal space-y-1 pl-5 text-sm text-slate-800">
                @foreach ($taskLines as $line)<li>{{ $line }}</li>@endforeach
            </ol>
        </div>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm psd-history">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <h3 class="font-semibold text-slate-900">Run history</h3>
            <form method="GET" action="{{ route('admin.protection.schedules.show', ['scheduleId' => $schedule['id']]) }}" class="flex items-end gap-2">
                <div>
                    <label for="sd-status" class="pr-label">Status</label>
                    <select id="sd-status" name="status" class="pr-field">
                        <option value="">Any status</option>
                        @foreach ($statuses as $status)<option value="{{ $status }}" @selected($statusFilter === [$status])>{{ \App\Support\Protection\ProtectionFormat::humanize($status) }}{{ isset($summary[$status]) ? ' ('.$summary[$status].')' : '' }}</option>@endforeach
                    </select>
                </div>
                <button type="submit" class="pr-btn pr-btn-secondary">Filter</button>
            </form>
        </div>
        <div class="mt-3">
            @include('admin.protection.partials.executions-table', ['executions' => $executions, 'showSchedule' => false])
        </div>
    </section>
</x-protection.page>
