<x-classroom.page title="Bookings" description="Sessions by room and time" help="Sessions by room and time. When a session starts, its room profile is applied to the room's PCs; when it ends, the profile is taken off and the PCs are cleaned up. Times are in the organization's time zone, or in your browser's when none is set.">
    {{-- Modern view only: the agenda (partials/modern-desk/classroom-timetable); it hides the classic number cards and lists. --}}
    @include('partials.modern-desk.classroom-timetable')
    <section class="ds-stats" data-bookings-summary>
        <x-ui.stat label="Coming up" :value="$runs->count()" icon="calendar-clock" no-translate />
        <x-ui.stat label="Running now" :value="$runs->where('state', 'active')->count()" icon="play" no-translate />
        <x-ui.stat label="Scheduled sessions" :value="$sessions->count()" icon="list-checks" no-translate />
    </section>
    <x-ui.card title="Coming up" icon="calendar-clock" data-upcoming-runs>
        <p class="text-xs text-slate-500">@if ($orgTz)<span>Times are shown in the time zone</span> <span translate="no">{{ $tz }}</span>@else<span>Times are shown in the time zone of your browser:</span> <span translate="no" data-browser-zone>{{ $tz }}</span>@endif</p>
        <ul class="mt-2 divide-y divide-slate-100 text-sm">
            @forelse ($runs as $run)
                <li class="flex flex-wrap items-center justify-between gap-2 py-2" data-run-row>
                    <span><strong translate="no">{{ $run->title }}</strong>, <span translate="no">{{ $rooms[$run->room_id]->name ?? '' }}, <span data-utc="{{ $run->starts_at->utc()->toIso8601String() }}" data-fmt="datetime">{{ $run->starts_at->timezone($tz)->format('Y-m-d H:i') }}</span></span> <span>to</span> <span data-utc="{{ $run->ends_at->utc()->toIso8601String() }}" data-fmt="time">{{ $run->ends_at->timezone($tz)->format('H:i') }}</span> <x-protection.badge :tone="$run->state === 'active' ? 'emerald' : 'slate'">{{ $run->state }}</x-protection.badge>@if ($run->exam_mode) <x-protection.badge tone="amber">strict session</x-protection.badge>@endif</span>
                    @if ($can['manage'])<form method="post" action="{{ route('admin.classroom.runs.cancel', ['runId' => $run->id]) }}" onsubmit="return confirm('{{ $run->state === 'active' ? 'End this session now?' : 'Cancel this session?' }}');">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">{{ $run->state === 'active' ? 'End now' : 'Cancel this one' }}</button></form>@endif
                </li>
            @empty
                <li class="py-2 text-slate-500">Nothing scheduled.</li>
            @endforelse
        </ul>
    </x-ui.card>

    <x-ui.card title="Scheduled sessions" icon="list-checks" data-sessions>
        <ul class="mt-2 divide-y divide-slate-100 text-sm">
            @forelse ($sessions as $s)
                <li class="flex flex-wrap items-center justify-between gap-2 py-2" data-session-row>
                    <span><strong translate="no">{{ $s->title }}</strong>@if ($s->course_code) <span translate="no">({{ $s->course_code }})</span>@endif, <span translate="no">{{ $rooms[$s->room_id]->name ?? '' }}, <span data-utc="{{ $s->first_starts_at->utc()->toIso8601String() }}" data-fmt="datetime">{{ $s->first_starts_at->timezone($tz)->format('Y-m-d H:i') }}</span></span>, <span>{{ $s->duration_minutes }} min</span>, @if ($s->recurrence === 'none')<span>once</span>@else<span>{{ $s->recurrence }} until {{ $s->recurrence_until?->format('Y-m-d') }}</span>@endif</span>
                    @if ($can['manage'])<form method="post" action="{{ route('admin.classroom.timetable.cancel', ['sessionId' => $s->id]) }}" onsubmit="return confirm('Cancel this whole session series? Every coming session of it is canceled.');">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Cancel series</button></form>@endif
                </li>
            @empty
                <li class="py-2"><x-ui.empty icon="calendar-clock" title="No sessions yet"><span>Add a session below, or book one in the calendar.</span></x-ui.empty></li>
            @endforelse
        </ul>
    </x-ui.card>

    @if ($can['manage'])
        <x-ui.card title="Add a session" icon="plus" data-new-session>
            <form method="post" action="{{ route('admin.classroom.timetable.store') }}" class="mt-3 grid gap-3 md:grid-cols-2">
                @csrf
                <label class="text-xs text-slate-600">Session title<input class="pr-field w-full" name="title" required maxlength="190" value="{{ old('title') }}"></label>
                <label class="text-xs text-slate-600">Session code<input class="pr-field w-full" name="course_code" maxlength="60" value="{{ old('course_code') }}"></label>
                <label class="text-xs text-slate-600">Room<select name="room_id" class="pr-field w-full" required>@foreach ($rooms as $r)<option value="{{ $r->id }}" translate="no" @selected(old('room_id') === $r->id)>{{ $r->name }}</option>@endforeach</select></label>
                <label class="text-xs text-slate-600">Room profile<select name="profile_id" class="pr-field w-full"><option value="">None (no restrictions)</option>@foreach ($profiles as $p)<option value="{{ $p->id }}" translate="no" @selected(old('profile_id') === $p->id)>{{ $p->name }}{{ $p->exam_mode ? ' · '.app(\App\Support\UiTextLocalizer::class)->translatePlain('strict session', app()->getLocale())['text'] : '' }}</option>@endforeach</select></label>
                <label class="text-xs text-slate-600">Host (a person from the directory, linked to a console account to host from it)<select name="lecturer_id" class="pr-field w-full"><option value="">Nobody yet</option>@foreach ($lecturers as $l)<option value="{{ $l->id }}" @selected(old('lecturer_id') === $l->id)>{{ $l->display_name ?: $l->username }}</option>@endforeach</select></label>
                <label class="text-xs text-slate-600">Participant group<select name="student_group_id" class="pr-field w-full"><option value="">Not set</option>@foreach ($groups as $g)<option value="{{ $g->id }}" @selected(old('student_group_id') === $g->id)>{{ $g->name }}</option>@endforeach</select></label>
                <label class="text-xs text-slate-600"><span>Starts</span> @if ($orgTz)<span translate="no">({{ $tz }})</span>@else<span>(time zone of your browser)</span> <span translate="no" data-browser-zone></span>@endif<input class="pr-field w-full @error('starts_at') border-rose-500 @enderror" type="datetime-local" name="starts_at" required value="{{ old('starts_at') }}">@error('starts_at')<span class="mt-1 block text-rose-800" role="alert">{{ $message }}</span>@enderror</label>
                @unless ($orgTz)<input type="hidden" name="browser_timezone" value="" data-browser-tz-field><p class="text-xs text-amber-800" data-org-tz-hint><span>Repeating sessions keep the same UTC time, so their local time moves by an hour when daylight saving time starts or ends. Set the organization time zone under Settings to keep them at their local time.</span></p>@endunless
                <label class="text-xs text-slate-600">Length (minutes)<input class="pr-field w-full" type="number" name="duration_minutes" min="5" max="720" required value="{{ old('duration_minutes', 90) }}"></label>
                <label class="text-xs text-slate-600">Repeats<select name="recurrence" class="pr-field w-full">@foreach (['none' => 'Once', 'daily' => 'Every day', 'weekly' => 'Every week'] as $v => $l)<option value="{{ $v }}" @selected(old('recurrence', 'none') === $v)>{{ $l }}</option>@endforeach</select></label>
                <label class="text-xs text-slate-600">Repeats until<input class="pr-field w-full" type="date" name="recurrence_until" value="{{ old('recurrence_until') }}"></label>
                <div class="md:col-span-2"><button class="pr-btn pr-btn-primary" type="submit">Add to bookings</button></div>
            </form>
        </x-ui.card>
    @endif
@unless ($orgTz)
    <script>
        (function () {
            var zone = ''; try { zone = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}
            if (!zone) { return; }
            document.querySelectorAll('[data-browser-tz-field]').forEach(function (n) { n.value = zone; });
            document.querySelectorAll('[data-browser-zone]').forEach(function (n) { n.textContent = zone; });
            function p(v) { return (v < 10 ? '0' : '') + v; }
            document.querySelectorAll('[data-utc]').forEach(function (n) {
                var d = new Date(n.getAttribute('data-utc')); if (isNaN(d)) { return; }
                var t = p(d.getHours()) + ':' + p(d.getMinutes());
                n.textContent = n.getAttribute('data-fmt') === 'time' ? t : d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + t;
            });
        })();
    </script>
    @endunless
</x-classroom.page>
