<x-classroom.page title="Timetable" description="Classes by room and time" help="Classes by room and time. When a class starts, its lab profile is applied to the room's PCs; when it ends, the profile is taken off and the PCs are cleaned up. Times are in {{ $tz }}.">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-upcoming-runs>
        <h3 class="text-lg font-semibold text-slate-900">Coming up</h3>
        <ul class="mt-2 divide-y divide-slate-100 text-sm">
            @forelse ($runs as $run)
                <li class="flex flex-wrap items-center justify-between gap-2 py-2" data-run-row>
                    <span><strong>{{ $run->title }}</strong>, {{ $rooms[$run->room_id]->name ?? 'room' }}, {{ $run->starts_at->timezone($tz)->format('D j M H:i') }} to {{ $run->ends_at->timezone($tz)->format('H:i') }} <x-protection.badge :tone="$run->state === 'active' ? 'emerald' : 'slate'">{{ $run->state }}</x-protection.badge>@if ($run->exam_mode) <x-protection.badge tone="amber">exam</x-protection.badge>@endif</span>
                    @if ($can['manage'])<form method="post" action="{{ route('admin.classroom.runs.cancel', ['runId' => $run->id]) }}" data-confirm-form>@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">{{ $run->state === 'active' ? 'End now' : 'Cancel this one' }}</button></form>@endif
                </li>
            @empty
                <li class="py-2 text-slate-500">Nothing scheduled.</li>
            @endforelse
        </ul>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-sessions>
        <h3 class="text-lg font-semibold text-slate-900">Scheduled classes</h3>
        <ul class="mt-2 divide-y divide-slate-100 text-sm">
            @forelse ($sessions as $s)
                <li class="flex flex-wrap items-center justify-between gap-2 py-2" data-session-row>
                    <span><strong>{{ $s->title }}</strong>@if ($s->course_code) ({{ $s->course_code }})@endif, {{ $rooms[$s->room_id]->name ?? 'room' }}, {{ $s->first_starts_at->timezone($tz)->format('D j M Y H:i') }}, {{ $s->duration_minutes }} min, {{ $s->recurrence === 'none' ? 'once' : $s->recurrence.' until '.$s->recurrence_until?->format('j M Y') }}</span>
                    @if ($can['manage'])<form method="post" action="{{ route('admin.classroom.timetable.cancel', ['sessionId' => $s->id]) }}">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Cancel series</button></form>@endif
                </li>
            @empty
                <li class="py-2 text-slate-500">No classes yet.</li>
            @endforelse
        </ul>
    </section>

    @if ($can['manage'])
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-new-session>
            <h3 class="text-lg font-semibold text-slate-900">Add a class</h3>
            <form method="post" action="{{ route('admin.classroom.timetable.store') }}" class="mt-3 grid gap-3 md:grid-cols-2">
                @csrf
                <label class="text-xs text-slate-600">Course or class title<input class="pr-field w-full" name="title" required maxlength="190" value="{{ old('title') }}"></label>
                <label class="text-xs text-slate-600">Course code<input class="pr-field w-full" name="course_code" maxlength="60" value="{{ old('course_code') }}"></label>
                <label class="text-xs text-slate-600">Room<select name="room_id" class="pr-field w-full" required>@foreach ($rooms as $r)<option value="{{ $r->id }}" @selected(old('room_id') === $r->id)>{{ $r->name }}</option>@endforeach</select></label>
                <label class="text-xs text-slate-600">Lab profile<select name="profile_id" class="pr-field w-full"><option value="">None (no restrictions)</option>@foreach ($profiles as $p)<option value="{{ $p->id }}" @selected(old('profile_id') === $p->id)>{{ $p->name }}{{ $p->exam_mode ? ' (exam)' : '' }}</option>@endforeach</select></label>
                <label class="text-xs text-slate-600">Lecturer (a person from the directory, linked to a console account to teach from it)<select name="lecturer_id" class="pr-field w-full"><option value="">Nobody yet</option>@foreach ($lecturers as $l)<option value="{{ $l->id }}" @selected(old('lecturer_id') === $l->id)>{{ $l->display_name ?: $l->username }}</option>@endforeach</select></label>
                <label class="text-xs text-slate-600">Student group<select name="student_group_id" class="pr-field w-full"><option value="">Not set</option>@foreach ($groups as $g)<option value="{{ $g->id }}" @selected(old('student_group_id') === $g->id)>{{ $g->name }}</option>@endforeach</select></label>
                <label class="text-xs text-slate-600"><span>Starts</span> <span translate="no">({{ $tz }})</span><input class="pr-field w-full" type="datetime-local" name="starts_at" required value="{{ old('starts_at') }}"></label>
                <label class="text-xs text-slate-600">Length (minutes)<input class="pr-field w-full" type="number" name="duration_minutes" min="5" max="720" required value="{{ old('duration_minutes', 90) }}"></label>
                <label class="text-xs text-slate-600">Repeats<select name="recurrence" class="pr-field w-full">@foreach (['none' => 'Once', 'daily' => 'Every day', 'weekly' => 'Every week'] as $v => $l)<option value="{{ $v }}" @selected(old('recurrence', 'none') === $v)>{{ $l }}</option>@endforeach</select></label>
                <label class="text-xs text-slate-600">Repeats until<input class="pr-field w-full" type="date" name="recurrence_until" value="{{ old('recurrence_until') }}"></label>
                <div class="md:col-span-2"><button class="pr-btn pr-btn-primary" type="submit">Add to timetable</button></div>
            </form>
        </section>
    @endif
</x-classroom.page>
