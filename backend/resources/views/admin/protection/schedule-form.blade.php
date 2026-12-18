@php
    $editing = $schedule !== null;
    $weekdayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
    $selectedDays = array_map('intval', (array) ($v['weekdays'] ?? []));
@endphp
<x-protection.page :title="$editing ? 'Edit schedule' : 'Create schedule'" description="Set up a maintenance window" help="A schedule opens a maintenance window at a wall-clock time in a time zone: each device is thawed, runs the tasks and is frozen again.">
    <x-slot:actions>
        <a href="{{ $editing ? route('admin.protection.schedules.show', ['scheduleId' => $schedule['id']]) : route('admin.protection.schedules') }}" class="pr-btn pr-btn-secondary">Cancel</a>
    </x-slot:actions>

    <form method="POST" action="{{ $editing ? route('admin.protection.schedules.update', ['scheduleId' => $schedule['id']]) : route('admin.protection.schedules.store') }}" class="space-y-5 ps-form" id="schedule-form" data-ps-form>
        @csrf
        @if ($editing) @method('PUT') @endif

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm ps-sec" data-ps-sec>
            <x-ui.section title="Basics" icon="settings" />
            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <label for="sf-name" class="pr-label">Name</label>
                    <input id="sf-name" type="text" name="name" value="{{ $v['name'] }}" maxlength="160" class="pr-field" required>
                    @error('name')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="sf-description" class="pr-label">Description (optional)</label>
                    <input id="sf-description" type="text" name="description" value="{{ $v['description'] }}" maxlength="2000" class="pr-field">
                    @error('description')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <label class="flex items-center gap-2 text-sm ps-switch"><input type="checkbox" name="enabled" value="1" class="rounded border-slate-300 mu-switch" @checked(! empty($v['enabled']))> Enabled (a paused schedule never opens a window)</label>
            </div>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm ps-sec" data-ps-sec>
            <x-ui.section title="Which devices" icon="monitor" />
            <div class="mt-3 grid gap-3 sm:grid-cols-3">
                <div>
                    <label for="sf-target-type" class="pr-label">Target</label>
                    <select id="sf-target-type" name="target_type" class="pr-field">
                        @foreach (['all' => 'All devices', 'group' => 'A group', 'device' => 'One device'] as $value => $text)
                            <option value="{{ $value }}" @selected($v['target_type'] === $value)>{{ $text }}</option>
                        @endforeach
                    </select>
                    @error('target_type')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="sf-target-group" class="pr-label">Group (when "A group")</label>
                    <select id="sf-target-group" name="target_group_id" class="pr-field">
                        <option value="">Choose a group...</option>
                        @foreach ($groups as $group)
                            <option value="{{ $group->id }}" @selected($v['target_group_id'] === $group->id)>{{ $group->name }}</option>
                        @endforeach
                    </select>
                    @error('target_group_id')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="sf-target-device" class="pr-label">Device (when "One device"): hostname or id</label>
                    <input id="sf-target-device" type="text" name="target_device" value="{{ $v['target_device'] }}" class="pr-field" autocomplete="off">
                    @error('target_device')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm ps-sec" data-ps-sec>
            <x-ui.section title="When" icon="calendar-clock" />
            <p class="mt-1 text-xs text-slate-500">The start is a wall-clock time in the zone you pick, so a window keeps its local time across daylight-saving changes. The duration is in absolute minutes.</p>
            <div class="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <div>
                    <label for="sf-type" class="pr-label">Repeats</label>
                    <select id="sf-type" name="recurrence_type" class="pr-field">
                        @foreach (['once' => 'Once', 'daily' => 'Every N days', 'weekly' => 'Every N weeks on chosen days', 'monthly' => 'Every N months on a day'] as $value => $text)
                            <option value="{{ $value }}" @selected($v['recurrence_type'] === $value)>{{ $text }}</option>
                        @endforeach
                    </select>
                    @error('recurrence_type')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div data-ps-for="daily weekly monthly">
                    <label for="sf-interval" class="pr-label">Every N (once: 1, days 1-365, weeks 1-52, months 1-12)</label>
                    <input id="sf-interval" type="number" name="recurrence_interval" min="1" max="365" value="{{ $v['recurrence_interval'] }}" class="pr-field">
                    @error('recurrence_interval')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="sf-start-date" class="pr-label">Start date</label>
                    <input id="sf-start-date" type="date" name="start_date" value="{{ $v['start_date'] }}" class="pr-field" required>
                    @error('start_date')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div data-ps-for="daily weekly monthly">
                    <label for="sf-end-date" class="pr-label">End date (optional, inclusive)</label>
                    <input id="sf-end-date" type="date" name="end_date" value="{{ $v['end_date'] }}" class="pr-field">
                    @error('end_date')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="sf-time" class="pr-label">Start time</label>
                    <input id="sf-time" type="time" name="local_start_time" value="{{ $v['local_start_time'] }}" class="pr-field" required>
                    @error('local_start_time')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="sf-zone" class="pr-label">Time zone</label>
                    <input id="sf-zone" type="text" name="timezone" list="pr-timezones" value="{{ $v['timezone'] }}" class="pr-field" autocomplete="off" required>
                    @error('timezone')<p class="pr-error">{{ $message }}</p>@enderror
                    <datalist id="pr-timezones">@foreach ($timezones as $zone)<option value="{{ $zone }}"></option>@endforeach</datalist>
                </div>
                <div>
                    <label for="sf-duration" class="pr-label">Window length, minutes (15-1440)</label>
                    <input id="sf-duration" type="number" name="duration_minutes" min="15" max="1440" value="{{ $v['duration_minutes'] }}" class="pr-field" required>
                    @error('duration_minutes')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div data-ps-for="monthly">
                    <label for="sf-dom" class="pr-label">Day of month (monthly only)</label>
                    <input id="sf-dom" type="number" name="day_of_month" min="1" max="31" value="{{ $v['day_of_month'] }}" class="pr-field">
                    @error('day_of_month')<p class="pr-error">{{ $message }}</p>@enderror
                    <p class="pr-hint">Months with fewer days run on their last day.</p>
                </div>
            </div>
            <fieldset class="mt-3 ps-days" data-ps-for="weekly" data-ps-days>
                <legend class="pr-label">Days of the week (weekly only)</legend>
                <div class="flex flex-wrap gap-3">
                    @foreach ($weekdayNames as $number => $name)
                        <label class="flex items-center gap-1.5 text-sm"><input type="checkbox" name="weekdays[]" value="{{ $number }}" class="rounded border-slate-300" @checked(in_array($number, $selectedDays, true))> {{ $name }}</label>
                    @endforeach
                </div>
                @error('weekdays')<p class="pr-error">{{ $message }}</p>@enderror
            </fieldset>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm ps-sec" data-ps-sec>
            <x-ui.section title="How each device is handled" icon="wrench" />
            <div class="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <div>
                    <label for="sf-restart-delay" class="pr-label">Restart delay, seconds (0-3600)</label>
                    <input id="sf-restart-delay" type="number" name="restart_delay_seconds" min="0" max="3600" value="{{ $v['restart_delay_seconds'] }}" class="pr-field">
                    @error('restart_delay_seconds')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="sf-concurrency" class="pr-label">Devices at once (1-500)</label>
                    <input id="sf-concurrency" type="number" name="max_concurrency" min="1" max="500" value="{{ $v['max_concurrency'] }}" class="pr-field">
                    @error('max_concurrency')<p class="pr-error">{{ $message }}</p>@enderror
                    <p class="pr-hint">The fleet-wide limit in Protection Settings also applies.</p>
                </div>
                <div class="sm:col-span-2">
                    <label class="flex items-start gap-2 text-sm ps-switch"><input type="checkbox" name="require_no_users" value="1" class="mt-1 rounded border-slate-300 mu-switch" @checked(! empty($v['require_no_users']))><span>Only start on a device when nobody is signed in</span></label>
                    <label class="mt-2 flex items-start gap-2 text-sm text-slate-400"><input type="checkbox" disabled class="mt-1 rounded border-slate-300"><span>Lock users out during maintenance: not supported in this engine build, so it is never requested.</span></label>
                </div>
                <div class="sm:col-span-2">
                    <label for="sf-notify-title" class="pr-label">Message title shown before the restart (optional)</label>
                    <input id="sf-notify-title" type="text" name="notify_title" value="{{ $v['notify_title'] }}" maxlength="120" class="pr-field">
                    @error('notify_title')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="sf-notify-message" class="pr-label">Message text (optional)</label>
                    <input id="sf-notify-message" type="text" name="notify_message" value="{{ $v['notify_message'] }}" maxlength="500" class="pr-field">
                    @error('notify_message')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <div class="ps-sec" data-ps-sec>@include('admin.protection.partials.maintenance-tasks', ['v' => $v, 'packageOptions' => $packageOptions])</div>

        <div class="flex flex-col gap-5 ps-rail">
        @include('partials.modern-desk.protection-schedule-window', ['weekdayNames' => $weekdayNames])
        @if (! empty($preview))
            <section class="rounded-2xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-950" data-schedule-preview>
                <p class="font-semibold">The next {{ count($preview) }} windows with these settings</p>
                <ul class="mt-2 space-y-1 text-xs">
                    @foreach ($preview as $row)
                        <li><span class="pr-mono">{{ $row['local_start'] }}</span> <span class="text-sky-800">(window ends {{ \App\Support\Protection\ProtectionFormat::dateTime($row['ends_at']) }})</span></li>
                    @endforeach
                </ul>
            </section>
        @endif

        <div class="flex flex-wrap gap-3 ps-actions">
            <button type="submit" class="pr-btn pr-btn-primary">{{ $editing ? 'Save schedule' : 'Create schedule' }}</button>
            <button type="submit" formaction="{{ route('admin.protection.schedules.preview') }}" class="pr-btn pr-btn-secondary">Preview the next 5 windows</button>
            <a href="{{ $editing ? route('admin.protection.schedules.show', ['scheduleId' => $schedule['id']]) : route('admin.protection.schedules') }}" class="pr-btn pr-btn-secondary" data-form-cancel>Cancel</a>
        </div>
        </div>
    </form>
</x-protection.page>
