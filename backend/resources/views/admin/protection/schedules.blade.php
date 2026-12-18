@php
    use App\Support\Protection\ProtectionFormat;
    use App\Services\Protection\ProtectionTime;

    $tabs = ['schedules' => 'Schedules', 'history' => 'Run history', 'blackouts' => 'Blackout periods', 'now' => 'Run maintenance now'];
    $appZone = (string) config('app.timezone', 'UTC');
    $localInput = fn ($iso) => ($t = ProtectionTime::parse($iso)) ? $t->setTimezone($appZone)->format('Y-m-d\TH:i') : '';
@endphp
<x-protection.page title="Scheduled maintenance" description="Maintenance windows" help="Changes on a protected PC are erased at restart, unless they happen in a maintenance window. A window unfreezes the PC, runs its tasks and refreezes it.">
    <x-slot:actions>
        @if ($can['manage'])
            <a href="{{ route('admin.protection.schedules.create') }}" class="pr-btn pr-btn-primary">Create schedule</a>
        @endif
    </x-slot:actions>

    <section class="rounded-2xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950" data-scheduler-notice>
        <p class="font-semibold">Schedules only fire while the Laravel scheduler is running.</p>
        <p class="mt-1">A cron job (Linux) or Task Scheduler entry (Windows) must run <span class="pr-mono">php artisan schedule:run</span> every minute. Without it no window opens, and a window the scheduler misses is recorded as missed, never run late. This engine build also cannot lock users out during maintenance, so schedules never request it.</p>
    </section>

    @php
        $muStats = [];
        if ($tab === 'schedules') {
            $muRows = collect($schedules->items());
            $muOn = $muRows->where('enabled', true)->count();
            $muLate = $muRows->filter(fn ($r) => $r['enabled'] && ($t = ProtectionTime::parse($r['next_run_at'])) !== null && $t->lt(now()->subMinutes(5)))->count();
            $muSoon = $muRows->filter(fn ($r) => $r['enabled'] && ProtectionTime::parse($r['next_run_at']) !== null)->sortBy(fn ($r) => ProtectionTime::parse($r['next_run_at'])->getTimestamp())->first();
            $muSoonAt = $muSoon ? ProtectionTime::parse($muSoon['next_run_at']) : null;
            $muStats = [
                ['label' => 'Schedules', 'value' => number_format($schedules->total())],
                ['label' => 'Enabled', 'value' => number_format($muOn), 'tone' => $muOn > 0 ? 'ok' : null, 'hint' => 'On this page'],
                ['label' => 'Overdue', 'value' => number_format($muLate), 'tone' => $muLate > 0 ? 'bad' : 'ok', 'hint' => $muLate > 0 ? 'Is the scheduler running?' : null],
                ['label' => 'Next run', 'value' => $muSoonAt ? $muSoonAt->setTimezone($appZone)->locale(app()->getLocale())->translatedFormat('j M, H:i') : 'None', 'hint' => $muSoon['name'] ?? null],
            ];
        } elseif ($tab === 'history') {
            $muStats = [['label' => 'Runs', 'value' => number_format($executions->total())]];
        } elseif ($tab === 'blackouts') {
            $muStats = [['label' => 'Blackout periods', 'value' => number_format($blackouts->total())]];
        }
    @endphp
    @include('partials.modern-desk.protection-admin-strip', ['stats' => $muStats])

    <nav class="flex flex-wrap gap-2" aria-label="Maintenance sections">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('admin.protection.schedules', ['tab' => $key]) }}" class="pr-tab {{ $tab === $key ? 'is-active' : '' }}" data-tab="{{ $key }}">{{ $label }}</a>
        @endforeach
    </nav>

    @if ($tab === 'schedules')
        <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            <form method="GET" action="{{ route('admin.protection.schedules') }}" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <div><label for="sc-search" class="pr-label">Search by name</label><input id="sc-search" type="text" name="search" value="{{ $filters['search'] ?? '' }}" maxlength="100" class="pr-field"></div>
                <div>
                    <label for="sc-enabled" class="pr-label">State</label>
                    <select id="sc-enabled" name="enabled" class="pr-field">
                        <option value="">Any</option>
                        <option value="1" @selected(($filters['enabled'] ?? null) === '1')>Enabled</option>
                        <option value="0" @selected(($filters['enabled'] ?? null) === '0')>Paused</option>
                    </select>
                </div>
                <div>
                    <label for="sc-target" class="pr-label">Target</label>
                    <select id="sc-target" name="target_type" class="pr-field">
                        <option value="">Any</option>
                        @foreach (['all' => 'All devices', 'group' => 'A group', 'device' => 'One device'] as $value => $text)
                            <option value="{{ $value }}" @selected(($filters['target_type'] ?? null) === $value)>{{ $text }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="flex items-end gap-2"><button type="submit" class="pr-btn pr-btn-primary">Apply filters</button><a href="{{ route('admin.protection.schedules') }}" class="pr-btn pr-btn-secondary">Clear</a></div>
            </form>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            @if ($schedules->total() === 0)
                <x-protection.empty title="{{ $filters === [] ? 'No maintenance schedule exists yet' : 'No schedule matches these filters' }}">
                    @if ($filters === [])@if ($can['manage'])Create one to keep software up to date on protected devices without leaving them thawed.@else Someone with the protection.manage permission can create one.@endif @else Clear the filters to see every schedule.@endif
                </x-protection.empty>
            @else
                <div class="overflow-x-auto">
                    <table class="pr-table min-w-[62rem]">
                        <thead><tr><th>Schedule</th><th>Target</th><th>When</th><th>Next run</th><th>Last run</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($schedules as $schedule)
                                @php
                                    $next = ProtectionTime::parse($schedule['next_run_at']);
                                    $overdue = $schedule['enabled'] && $next !== null && $next->lt(now()->subMinutes(5));
                                @endphp
                                <tr data-schedule-row="{{ $schedule['id'] }}">
                                    <td>
                                        <a href="{{ route('admin.protection.schedules.show', ['scheduleId' => $schedule['id']]) }}" class="font-semibold text-slate-900 hover:underline">{{ $schedule['name'] }}</a>
                                        <p class="text-[11px] text-slate-500">{{ ProtectionFormat::minutes($schedule['duration_minutes']) }} window · {{ count($schedule['tasks'] ?? []) }} {{ \Illuminate\Support\Str::plural('task', count($schedule['tasks'] ?? [])) }}</p>
                                        @unless ($schedule['enabled'])<x-protection.badge tone="amber">paused</x-protection.badge>@endunless
                                    </td>
                                    <td>{{ $schedule['target']['name'] ?? 'Unknown target' }}<p class="text-[11px] text-slate-500">{{ $schedule['target']['type'] }}</p></td>
                                    <td class="text-xs text-slate-700">{{ ProtectionFormat::recurrence($schedule) }}</td>
                                    <td>
                                        @if ($schedule['enabled'] && $next)
                                            <x-protection.time :value="$schedule['next_run_at']" />
                                            @if ($overdue)<x-protection.badge tone="rose" class="mt-1">overdue: is the scheduler running?</x-protection.badge>@endif
                                        @else
                                            <span class="text-slate-400">{{ $schedule['enabled'] ? 'no further run' : ProtectionFormat::EMPTY }}</span>
                                        @endif
                                    </td>
                                    <td>
                                        <x-protection.time :value="$schedule['last_run_at']" />
                                        @if ($schedule['last_run_status'])<x-protection.badge class="mt-1">{{ $schedule['last_run_status'] }}</x-protection.badge>@endif
                                    </td>
                                    <td>
                                        <div class="flex flex-wrap gap-1">
                                            @if ($can['manage'])
                                                <form method="POST" action="{{ route('admin.protection.schedules.toggle', ['scheduleId' => $schedule['id']]) }}">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm">{{ $schedule['enabled'] ? 'Pause' : 'Enable' }}</button></form>
                                                <a href="{{ route('admin.protection.schedules.edit', ['scheduleId' => $schedule['id']]) }}" class="pr-btn pr-btn-secondary pr-btn-sm">Edit</a>
                                                <form method="POST" action="{{ route('admin.protection.schedules.destroy', ['scheduleId' => $schedule['id']]) }}" onsubmit="return confirm('Delete this schedule? Its run history is kept; runs that have not started are skipped.');">@csrf @method('DELETE')<button class="pr-btn pr-btn-danger pr-btn-sm">Delete</button></form>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="mt-4">{{ $schedules->links('admin.protection.partials.pagination') }}</div>
            @endif
        </section>

    @elseif ($tab === 'history')
        <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            <form method="GET" action="{{ route('admin.protection.schedules') }}" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <input type="hidden" name="tab" value="history">
                @if (! empty($filters['device_id']))<input type="hidden" name="device_id" value="{{ $filters['device_id'] }}">@endif
                <div>
                    <label for="h-status" class="pr-label">Status</label>
                    <select id="h-status" name="status" class="pr-field">
                        <option value="">Any status</option>
                        @foreach ($statuses as $status)
                            <option value="{{ $status }}" @selected($statusFilter === [$status])>{{ \App\Support\Protection\ProtectionFormat::humanize($status) }}</option>
                        @endforeach
                    </select>
                </div>
                <div><label for="h-from" class="pr-label">From (window start)</label><input id="h-from" type="date" name="from" value="{{ $fromInput }}" class="pr-field"></div>
                <div><label for="h-to" class="pr-label">To</label><input id="h-to" type="date" name="to" value="{{ $toInput }}" class="pr-field"></div>
                <div class="flex items-end gap-2"><button type="submit" class="pr-btn pr-btn-primary">Apply filters</button><a href="{{ route('admin.protection.schedules', ['tab' => 'history']) }}" class="pr-btn pr-btn-secondary">Clear</a></div>
            </form>
        </section>
        <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            @include('admin.protection.partials.executions-table', ['executions' => $executions, 'showSchedule' => true])
        </section>

    @elseif ($tab === 'blackouts')
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <x-ui.section title="What a blackout does" icon="info" />
            <p class="mt-1 text-sm text-slate-600">No maintenance may start or run inside a blackout (for example busy periods). The check happens when a window opens and again when the command is dispatched, so a blackout added in between still blocks the run. Times below are in <span class="pr-mono">{{ $appZone }}</span> unless you choose another zone.</p>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            <form method="GET" action="{{ route('admin.protection.schedules') }}" class="flex flex-wrap items-end gap-3">
                <input type="hidden" name="tab" value="blackouts">
                <div>
                    <label for="b-active" class="pr-label">Show</label>
                    <select id="b-active" name="active" class="pr-field"><option value="">All</option><option value="1" @selected(($filters['active'] ?? null) === '1')>Active now</option><option value="0" @selected(($filters['active'] ?? null) === '0')>Not active now</option></select>
                </div>
                <button type="submit" class="pr-btn pr-btn-primary">Apply</button>
            </form>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            @if ($blackouts->total() === 0)
                <x-protection.empty title="{{ $filters === [] ? 'No blackout period exists' : 'No blackout matches this filter' }}">Blackouts keep maintenance away from devices during the periods you define.</x-protection.empty>
            @else
                <div class="space-y-3">
                    @foreach ($blackouts as $blackout)
                        @php
                            $start = ProtectionTime::parse($blackout['starts_at']);
                            $end = ProtectionTime::parse($blackout['ends_at']);
                            $activeNow = $blackout['enabled'] && $start && $end && $start->lte(now()) && $end->gt(now());
                        @endphp
                        <article class="rounded-xl border border-slate-200 bg-slate-50 p-4" data-blackout-row="{{ $blackout['id'] }}">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="font-semibold text-slate-900"><span translate="no">{{ $blackout['name'] }}</span>
                                        @if ($activeNow)<x-protection.badge tone="rose">active now</x-protection.badge>@endif
                                        @unless ($blackout['enabled'])<x-protection.badge tone="amber">disabled</x-protection.badge>@endunless</p>
                                    <p class="text-xs text-slate-600"><span>{{ ProtectionFormat::dateTime($blackout['starts_at']) }}</span> <span aria-hidden="true">&ndash;</span> <span>{{ ProtectionFormat::dateTime($blackout['ends_at']) }}</span> · @if (($blackout['target']['type'] ?? '') === 'all')<span>All devices</span>@elseif (($blackout['target']['type'] ?? '') === 'group')<span>Group</span> <span translate="no">{{ $blackout['target']['name'] ?? '' }}</span>@elseif (($blackout['target']['type'] ?? '') === 'device')<span>Device</span> <span translate="no">{{ $blackout['target']['name'] ?? '' }}</span>@else<span>Unknown target</span>@endif</p>
                                    @if ($blackout['reason'])<p class="mt-1 text-xs italic text-slate-500"><span translate="no">"{{ $blackout['reason'] }}"</span></p>@endif
                                </div>
                                @if ($can['manage'])
                                    <form method="POST" action="{{ route('admin.protection.blackouts.destroy', ['blackoutId' => $blackout['id']]) }}" onsubmit="return confirm('Delete this blackout period?');">@csrf @method('DELETE')<button class="pr-btn pr-btn-danger pr-btn-sm">Delete</button></form>
                                @endif
                            </div>
                            @if ($can['manage'])
                                @php $scoped = session('protection_error_scope') === $blackout['id']; @endphp
                                <details class="mt-3 rounded-lg border border-slate-200 bg-white p-3" @if ($scoped) open @endif>
                                    <summary class="pr-summary text-xs font-semibold text-slate-700">Edit</summary>
                                    <form method="POST" action="{{ route('admin.protection.blackouts.update', ['blackoutId' => $blackout['id']]) }}" class="mt-3 space-y-3">
                                        @csrf @method('PUT')
                                        @include('admin.protection.partials.blackout-fields', ['showErrors' => $scoped, 'b' => ['name' => $scoped ? old('name', $blackout['name']) : $blackout['name'], 'starts_at' => $scoped ? old('starts_at', $localInput($blackout['starts_at'])) : $localInput($blackout['starts_at']), 'ends_at' => $scoped ? old('ends_at', $localInput($blackout['ends_at'])) : $localInput($blackout['ends_at']), 'timezone' => $scoped ? old('timezone', $appZone) : $appZone, 'target_type' => $blackout['target']['type'], 'target_group_id' => $blackout['target']['type'] === 'group' ? $blackout['target']['id'] : '', 'target_device' => $blackout['target']['type'] === 'device' ? $blackout['target']['id'] : '', 'reason' => $scoped ? old('reason', $blackout['reason']) : $blackout['reason'], 'enabled' => $blackout['enabled']], 'idPrefix' => 'be-'.$blackout['id']])
                                        <button type="submit" class="pr-btn pr-btn-primary">Save changes</button>
                                    </form>
                                </details>
                            @endif
                        </article>
                    @endforeach
                </div>
                <div class="mt-4">{{ $blackouts->links('admin.protection.partials.pagination') }}</div>
            @endif
        </section>

        <datalist id="pr-timezones">@foreach ($timezones as $zone)<option value="{{ $zone }}"></option>@endforeach</datalist>

        @if ($can['manage'])
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <x-ui.section title="Add a blackout period" icon="calendar-clock" />
                <form method="POST" action="{{ route('admin.protection.blackouts.store') }}" class="mt-3 space-y-3">
                    @csrf
                    @include('admin.protection.partials.blackout-fields', ['showErrors' => session('protection_error_scope') === null, 'b' => ['name' => old('name', ''), 'starts_at' => old('starts_at', ''), 'ends_at' => old('ends_at', ''), 'timezone' => old('timezone', $appZone), 'target_type' => old('target_type', 'all'), 'target_group_id' => old('target_group_id', ''), 'target_device' => old('target_device', ''), 'reason' => old('reason', ''), 'enabled' => true], 'idPrefix' => 'bn'])
                    <button type="submit" class="pr-btn pr-btn-primary">Add blackout period</button>
                </form>
            </section>
        @endif

    @else
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <x-ui.section title="Run maintenance now" icon="play" />
            @if (! $can['manage'])
                <x-protection.empty title="Starting maintenance needs the protection.manage permission" class="mt-3" />
            @else
                <p class="mt-1 text-sm text-slate-600">Starts one maintenance session on the devices you choose, outside any schedule. Choose the devices here; you pick the tasks, the window length and give a reason on the next step, and review the exact device count before anything is sent.</p>
                <form method="POST" action="{{ route('admin.protection.actions.start') }}" class="mt-4 max-w-3xl space-y-3">
                    @csrf
                    <input type="hidden" name="op" value="maintenance_now">
                    <input type="hidden" name="return_to" value="{{ url()->full() }}">
                    @include('admin.protection.partials.target-picker', ['pickerId' => 'mn', 'groups' => $groups])
                    <button type="submit" class="pr-btn pr-btn-caution">Continue to tasks and review</button>
                </form>
            @endif
        </section>
    @endif
</x-protection.page>
