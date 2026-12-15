@php
    $hourPx = 48;
    $first = $layout['first_hour'];
    $last = $layout['last_hour'];
    $hours = range($first, $last - 1);
    $gridHeight = count($hours) * $hourPx;
    $weekKey = $weekStart->format('Y-m-d');
    $prev = $weekStart->subDays(7)->format('Y-m-d');
    $next = $weekStart->addDays(7)->format('Y-m-d');
    $thisWeek = $weekStart->format('Y-m-d') === $now->startOfWeek(\Carbon\CarbonInterface::MONDAY)->format('Y-m-d');
    $roomQuery = $selected === 'all' ? [] : ['room' => $selected];
    $today = $now->format('Y-m-d');
    $fmt = fn ($d) => $d->setTimezone($tz)->format('H:i');
@endphp
<x-classroom.page title="Calendar" description="Every room's week at a glance" help="Every room's week at a glance. Book a session in under a minute; strict mode then starts and stops by itself at the booked times. Times are in the organization's time zone.">
    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm" data-room-status>
        <h3 class="text-sm font-semibold text-slate-900">Rooms right now</h3>
        <ul class="mt-2 grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
            @forelse ($rooms as $room)
                @php $st = $status[$room->id] ?? ['now' => null, 'next' => null]; @endphp
                <li class="rounded-xl border px-3 py-2 text-sm {{ $st['now'] ? ($st['now']['exam'] ? 'border-amber-300 bg-amber-50' : 'border-emerald-200 bg-emerald-50') : 'border-slate-200 bg-slate-50' }}" data-room-status-row data-room-name="{{ $room->name }}">
                    <p class="font-semibold text-slate-900" translate="no">{{ $room->name }}</p>
                    @if ($st['now'])
                        <p class="text-slate-800"><span>Now:</span> <strong translate="no">{{ $st['now']['title'] }}</strong> <span>until</span> <span translate="no">{{ $st['now']['end']->setTimezone($tz)->format($st['now']['end']->setTimezone($tz)->format('Y-m-d') === $today ? 'H:i' : 'Y-m-d H:i') }}</span>@if ($st['now']['exam']) <x-protection.badge tone="amber">Strict</x-protection.badge>@endif</p>
                    @elseif ($st['next'])
                        <p class="text-slate-700"><span>Free until</span> <span translate="no">{{ $st['next']['start']->setTimezone($tz)->format($st['next']['start']->setTimezone($tz)->format('Y-m-d') === $today ? 'H:i' : 'Y-m-d H:i') }}</span></p>
                    @else
                        <p class="text-slate-700">Free, nothing booked in the next two weeks</p>
                    @endif
                </li>
            @empty
                <li class="text-sm text-slate-500">No rooms yet. Add a room and its PCs under Rooms and PCs.</li>
            @endforelse
        </ul>
    </section>

    @if (count($conflicts))
        <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert" data-booking-conflicts>
            <p class="font-semibold">Already booked in this room at that time:</p>
            <ul class="mt-1 list-disc pl-5">@foreach ($conflicts as $c)<li translate="no">{{ $c }}</li>@endforeach</ul>
            <p class="mt-1">Choose another time, or tick Book anyway to book over it.</p>
        </section>
    @endif
    @if (count($warnings))
        <section class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950" role="status" data-booking-warnings>
            <p class="font-semibold">Heads up: maintenance is planned for PCs of this room during the booking.</p>
            <ul class="mt-1 list-disc pl-5">@foreach ($warnings as $w)<li translate="no">{{ $w }}</li>@endforeach</ul>
            <p class="mt-1">The booking was made. Move the maintenance window if the PCs must stay available.</p>
        </section>
    @endif

    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm" data-calendar>
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h3 class="text-lg font-semibold text-slate-900"><span>Week of</span> <span translate="no" data-week-start>{{ $weekKey }}</span></h3>
                <p class="text-xs text-slate-500"><span>Times are shown in the time zone</span> <span translate="no">{{ $tz }}</span></p>
            </div>
            <div class="flex flex-wrap items-end gap-2">
                <a class="pr-btn pr-btn-secondary pr-btn-sm" href="{{ route('admin.classroom.calendar', $roomQuery + ['week' => $prev]) }}" data-prev-week>Previous week</a>
                <a class="pr-btn {{ $thisWeek ? 'pr-btn-primary' : 'pr-btn-secondary' }} pr-btn-sm" href="{{ route('admin.classroom.calendar', $roomQuery) }}" data-this-week>This week</a>
                <a class="pr-btn pr-btn-secondary pr-btn-sm" href="{{ route('admin.classroom.calendar', $roomQuery + ['week' => $next]) }}" data-next-week>Next week</a>
                <form method="get" action="{{ route('admin.classroom.calendar') }}" class="flex items-end gap-2">
                    <input type="hidden" name="week" value="{{ $weekKey }}">
                    <label class="text-xs text-slate-600">Room<select name="room" class="pr-field"><option value="all" @selected($selected === 'all')>All rooms</option>@foreach ($rooms as $r)<option value="{{ $r->id }}" translate="no" @selected($selected === $r->id)>{{ $r->name }}</option>@endforeach</select></label>
                    <button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Show</button>
                </form>
            </div>
        </div>

        <p class="mt-3 flex flex-wrap items-center gap-2 text-xs text-slate-600" data-legend>
            <span class="inline-flex items-center gap-1"><span class="inline-block h-3 w-3 rounded border-l-4 border-sky-500 bg-sky-100"></span> <span>Session</span></span>
            <span class="inline-flex items-center gap-1"><span class="inline-block h-3 w-3 rounded border-l-4 border-dashed border-amber-600 bg-amber-100"></span> <span>Strict session (strict mode on)</span></span>
            <span class="inline-flex items-center gap-1"><span class="inline-block h-3 w-3 rounded ring-2 ring-emerald-500"></span> <span>Running now</span></span>
        </p>

        <div class="mt-3 hidden overflow-x-auto lg:block" data-week-grid>
            <div class="grid min-w-[56rem]" style="grid-template-columns: 3.5rem repeat(7, minmax(0, 1fr));">
                <div></div>
                @foreach ($layout['days'] as $day)
                    <div class="border-b border-slate-200 px-1 pb-1 text-center text-xs {{ $day['date']->format('Y-m-d') === $today ? 'font-bold text-sky-800' : 'text-slate-700' }}" data-day-head>
                        <span class="font-semibold">{{ $day['date']->format('l') }}</span> <span translate="no">{{ $day['date']->format('m-d') }}</span>
                    </div>
                @endforeach
                <div class="relative text-right text-[11px] text-slate-500" style="height: {{ $gridHeight }}px">
                    @foreach ($hours as $h)
                        <span class="absolute right-1" style="top: {{ ($h - $first) * $hourPx }}px" translate="no">{{ sprintf('%02d:00', $h) }}</span>
                    @endforeach
                </div>
                @foreach ($layout['days'] as $day)
                    @php $dateKey = $day['date']->format('Y-m-d'); @endphp
                    <div class="relative border-l border-slate-200" style="height: {{ $gridHeight }}px" data-day="{{ $dateKey }}">
                        @foreach ($hours as $h)
                            @if ($can['manage'])
                                <a class="absolute inset-x-0 block border-t border-slate-100 hover:bg-sky-50 focus:bg-sky-100" style="top: {{ ($h - $first) * $hourPx }}px; height: {{ $hourPx }}px" href="{{ route('admin.classroom.calendar', ['week' => $weekKey, 'room' => $selected === 'all' ? null : $selected, 'book_room' => $selected === 'all' ? null : $selected, 'date' => $dateKey, 'start' => sprintf('%02d:00', $h)]) }}#book" data-empty-slot><span class="sr-only"><span>Book</span> <span>{{ $day['date']->format('l') }}</span> <span translate="no">{{ sprintf('%02d:00', $h) }}</span></span></a>
                            @else
                                <div class="absolute inset-x-0 border-t border-slate-100" style="top: {{ ($h - $first) * $hourPx }}px; height: {{ $hourPx }}px"></div>
                            @endif
                        @endforeach
                        @foreach ($day['segments'] as $seg)
                            @php
                                $top = ($seg['from'] - $first * 60) / 60 * $hourPx;
                                $height = max(22, ($seg['to'] - $seg['from']) / 60 * $hourPx);
                                $width = 100 / $seg['lanes'];
                                $tone = $seg['exam'] ? 'border-l-4 border-dashed border-amber-600 bg-amber-100 text-amber-950' : 'border-l-4 border-sky-500 bg-sky-100 text-sky-950';
                            @endphp
                            <div class="absolute overflow-hidden rounded-md px-1.5 py-0.5 text-[11px] leading-tight shadow-sm {{ $tone }} {{ $seg['running'] ? 'ring-2 ring-emerald-500' : '' }}" style="top: {{ $top }}px; height: {{ $height }}px; left: calc({{ $seg['lane'] * $width }}% + 1px); width: calc({{ $width }}% - 2px)" data-block data-session="{{ $seg['session_id'] }}" @if ($seg['exam']) data-exam @endif @if ($seg['running']) data-running @endif>
                                <p class="font-semibold" translate="no">{{ $seg['title'] }}</p>
                                <p translate="no">{{ $roomsById[$seg['room_id']]->name ?? '' }}</p>
                                <p translate="no">{{ $fmt($seg['start']) }}-{{ $fmt($seg['end']) }}</p>
                                <p translate="no">{{ $seg['profile_name'] ?? '' }}</p>
                                @if ($seg['exam'])<x-protection.badge tone="amber">Strict</x-protection.badge>@endif
                                @if ($seg['running'])<x-protection.badge tone="emerald">Running now</x-protection.badge>@endif
                            </div>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </div>

        <div class="mt-4" data-week-list>
            <h4 class="text-sm font-semibold text-slate-900">The week as a list</h4>
            @foreach ($layout['days'] as $day)
                @php $dayItems = collect($day['segments'])->sortBy(fn ($s) => [$s['from'], $s['title']])->values(); @endphp
                <section class="mt-2" data-day-list="{{ $day['date']->format('Y-m-d') }}">
                    <h5 class="text-xs font-semibold uppercase tracking-wide text-slate-600"><span>{{ $day['date']->format('l') }}</span> <span translate="no">{{ $day['date']->format('Y-m-d') }}</span></h5>
                    <ul class="divide-y divide-slate-100 text-sm">
                        @forelse ($dayItems as $seg)
                            <li class="flex flex-wrap items-center gap-x-2 py-1.5" data-list-item>
                                <span translate="no">{{ $fmt($seg['start']) }}-{{ $fmt($seg['end']) }}</span>
                                <strong translate="no">{{ $seg['title'] }}</strong>
                                <span translate="no">{{ $roomsById[$seg['room_id']]->name ?? '' }}</span>
                                @if ($seg['profile_name'])<span translate="no">{{ $seg['profile_name'] }}</span>@endif
                                @if ($seg['exam'])<x-protection.badge tone="amber">Strict</x-protection.badge>@endif
                                @if ($seg['running'])<x-protection.badge tone="emerald">Running now</x-protection.badge>@endif
                                @if ($seg['continues_from_before'])<span class="text-xs text-slate-500">continued from the day before</span>@endif
                                @if ($seg['continues_after'])<span class="text-xs text-slate-500">continues the next day</span>@endif
                            </li>
                        @empty
                            <li class="py-1.5 text-slate-500">Nothing booked.</li>
                        @endforelse
                    </ul>
                </section>
            @endforeach
        </div>

        <div class="mt-4 text-sm" data-ics>
            @if ($selected !== 'all')
                <a class="pr-btn pr-btn-secondary pr-btn-sm" href="{{ route('admin.classroom.calendar.ics', ['roomId' => $selected, 'week' => $weekKey]) }}" data-ics-link>Download this week as an iCalendar file (.ics)</a>
            @else
                <details>
                    <summary class="cursor-pointer text-slate-700">Download this week of one room as an iCalendar file (.ics)</summary>
                    <ul class="mt-1 list-disc pl-5">@foreach ($rooms as $r)<li><a class="text-sky-800 underline" href="{{ route('admin.classroom.calendar.ics', ['roomId' => $r->id, 'week' => $weekKey]) }}" data-ics-link translate="no">{{ $r->name }}</a></li>@endforeach</ul>
                </details>
            @endif
        </div>
    </section>

    @if ($can['manage'])
        <section id="book" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-book>
            <h3 class="text-lg font-semibold text-slate-900">Book a session</h3>
            <p class="text-xs text-slate-500">The booking becomes a one-time session. At the start time its room profile is applied to the room's PCs (strict mode included) and at the end time it is taken off again.</p>
            <form method="post" action="{{ route('admin.classroom.calendar.book') }}" class="mt-3 grid gap-3 md:grid-cols-2">
                @csrf
                <fieldset class="md:col-span-2 flex flex-wrap gap-4 text-sm">
                    <legend class="text-xs text-slate-600">What are you booking?</legend>
                    <label class="inline-flex items-center gap-1"><input type="radio" name="kind" value="exam" @checked($form['kind'] === 'exam')> <span>Strict session</span></label>
                    <label class="inline-flex items-center gap-1"><input type="radio" name="kind" value="class" @checked($form['kind'] === 'class')> <span>Session</span></label>
                </fieldset>
                <label class="text-xs text-slate-600">Room<select name="room_id" class="pr-field w-full" required><option value="">Choose a room</option>@foreach ($rooms as $r)<option value="{{ $r->id }}" translate="no" @selected($form['room'] === $r->id)>{{ $r->name }}</option>@endforeach</select></label>
                <label class="text-xs text-slate-600">Date<input class="pr-field w-full" type="date" name="date" required value="{{ $form['date'] }}"></label>
                <label class="text-xs text-slate-600">Starts<input class="pr-field w-full" type="time" name="start" required value="{{ $form['start'] }}"></label>
                <label class="text-xs text-slate-600">Ends<input class="pr-field w-full" type="time" name="end" required value="{{ $form['end'] }}"></label>
                <label class="text-xs text-slate-600">Room profile
                    <select name="profile_id" class="pr-field w-full">
                        <option value="">None (no restrictions)</option>
                        @if ($examProfiles->isNotEmpty())
                            <optgroup label="Strict profiles">@foreach ($examProfiles as $p)<option value="{{ $p->id }}" translate="no" @selected(old('profile_id') === $p->id || (old('profile_id') === null && $loop->first && $form['kind'] === 'exam'))>{{ $p->name }}</option>@endforeach</optgroup>
                        @endif
                        @if ($otherProfiles->isNotEmpty())
                            <optgroup label="Other profiles">@foreach ($otherProfiles as $p)<option value="{{ $p->id }}" translate="no" @selected(old('profile_id') === $p->id)>{{ $p->name }}</option>@endforeach</optgroup>
                        @endif
                    </select>
                </label>
                <label class="text-xs text-slate-600">Name (optional)<input class="pr-field w-full" name="title" maxlength="190" value="{{ old('title') }}"></label>
                @if ($examProfiles->isEmpty())
                    <div class="md:col-span-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950" data-no-exam-profile>
                        <p>There is no profile with strict mode yet. A strict session needs a room profile with strict mode.</p>
                        <button class="pr-btn pr-btn-secondary pr-btn-sm mt-2" type="submit" formaction="{{ route('admin.classroom.calendar.exam-profile') }}" formnovalidate data-create-exam-profile>Create a standard strict profile</button>
                        <p class="mt-1 text-xs">It turns on strict mode, blocks USB storage and messaging, blocks remote control and chat programs, and logs users off when the session ends. Edit it under Room profiles to limit websites.</p>
                    </div>
                @endif
                <label class="md:col-span-2 inline-flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" name="force" value="1" @checked(old('force'))> <span>Book anyway, even if the room is already booked then</span></label>
                <div class="md:col-span-2"><button class="pr-btn pr-btn-primary" type="submit" data-book-submit>Book</button></div>
            </form>
        </section>
    @endif
</x-classroom.page>
