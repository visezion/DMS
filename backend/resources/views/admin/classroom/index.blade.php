<x-classroom.page title="Rooms now" description="Rooms and who is hosting" help="Every room, which session is running in it and how many PCs are online. A host can open a room only while one of their own sessions is running in it.">
    @php
        $roomCount = $rooms->count();
        $runningCount = $rooms->filter(fn ($r) => $active->get($r->id))->count();
        $strictCount = $rooms->filter(fn ($r) => $active->get($r->id)?->exam_mode)->count();
        $pcTotal = $rooms->sum(fn ($r) => $deviceIdsByRoom->get($r->id, collect())->count());
        $pcOnline = $rooms->sum(fn ($r) => $deviceIdsByRoom->get($r->id, collect())->filter(fn ($l) => $onlineIds->has($l->device_id))->count());
    @endphp
    {{-- Modern view only: the Floor plan (room blocks with seat dots, host and doors). It replaces the number row and the room cards there. --}}
    @include('partials.modern-desk.rooms')
    @if ($roomCount > 0)
        <section class="ds-stats" data-room-summary>
            <x-ui.stat label="Rooms" :value="$roomCount" icon="graduation-cap" no-translate />
            <x-ui.stat label="Sessions running" :value="$runningCount" icon="play" :tone="$runningCount > 0 ? 'warning' : null" no-translate />
            <x-ui.stat label="Strict sessions" :value="$strictCount" icon="shield-check" no-translate />
            <x-ui.stat label="PCs online" :value="$pcOnline.' / '.$pcTotal" icon="monitor" no-translate />
        </section>
    @endif
    @if (count($suggestions))
        <x-ui.alert tone="warning" data-suggestions>
            <p class="font-semibold">Suggestions (nothing is done automatically)</p>
            <ul class="mt-1 list-disc pl-5">@foreach ($suggestions as $s)<li>{{ $s }}</li>@endforeach</ul>
        </x-ui.alert>
    @endif
    @if ($mine->isNotEmpty())
        <x-ui.card title="My sessions" icon="calendar-clock" data-my-classes>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($mine as $run)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <span><strong translate="no">{{ $run->title }}</strong> <span translate="no">{{ $roomsById[$run->room_id]->name ?? '' }}</span>, <span translate="no">{{ $run->starts_at->timezone(config('app.timezone'))->format('Y-m-d H:i') }}</span> <span>to</span> {{ $run->ends_at->timezone(config('app.timezone'))->format('H:i') }}</span>
                        @if ($run->state === 'active' && isset($roomsById[$run->room_id]))
                            <a class="pr-btn pr-btn-primary pr-btn-sm" href="{{ route('admin.classroom.room', ['roomId' => $run->room_id]) }}">Open room</a>
                        @else
                            <span class="text-xs text-slate-500">opens when the session starts</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-ui.card>
    @endif
    <section class="grid gap-4 md:grid-cols-2 xl:grid-cols-3" data-room-grid>
        @forelse ($rooms as $room)
            @php
                $links = $deviceIdsByRoom->get($room->id, collect());
                $onlineCount = $links->filter(fn ($l) => $onlineIds->has($l->device_id))->count();
                $run = $active->get($room->id);
                $nextRun = $next->get($room->id);
                $canOpen = $control->canControl($user, $room) || $can['view'];
                $pct = $links->count() > 0 ? (int) round($onlineCount * 100 / $links->count()) : 0;
            @endphp
            <article class="ds-card" data-room-card data-room-name="{{ $room->name }}">
                <div class="ds-card__body space-y-3">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <h3 class="text-base font-semibold" translate="no">{{ $room->name }}</h3>
                            <p class="text-xs text-slate-500">@if (collect([$room->building, $room->site])->filter()->isNotEmpty())<span translate="no">{{ collect([$room->building, $room->site])->filter()->implode(', ') }}</span>@else<span>No building set</span>@endif @if ($room->capacity)&middot; <span>{{ $room->capacity }} seats</span>@endif</p>
                        </div>
                        <x-protection.badge :tone="$run ? ($run->exam_mode ? 'amber' : 'emerald') : 'slate'">{{ $run ? ($run->exam_mode ? 'strict session running' : 'session running') : 'free' }}</x-protection.badge>
                    </div>
                    <div>
                        <p class="flex items-center gap-1.5 text-sm"><x-icon name="monitor" :size="16" /> <span>{{ $onlineCount }} of {{ $links->count() }} PC(s) online</span></p>
                        <x-ui.progress class="mt-1.5" :value="$onlineCount" :max="max(1, $links->count())" label="PCs online" :tone="$links->count() > 0 && $onlineCount === 0 ? 'warning' : 'success'" />
                    </div>
                    @if ($run)
                        <p class="flex items-center gap-1.5 text-sm"><x-icon name="clock" :size="16" /> <span><strong translate="no">{{ $run->title }}</strong> <span>until</span> <span data-utc="{{ $run->ends_at->utc()->toIso8601String() }}" data-fmt="time">{{ $run->ends_at->timezone(config('app.timezone'))->format('H:i') }}</span></span></p>
                    @elseif ($nextRun)
                        <p class="flex items-center gap-1.5 text-sm text-slate-600"><x-icon name="calendar-clock" :size="16" /> <span><span>Next:</span> <span translate="no">{{ $nextRun->title }}, <span data-utc="{{ $nextRun->starts_at->utc()->toIso8601String() }}" data-fmt="datetime">{{ $nextRun->starts_at->timezone(config('app.timezone'))->format('Y-m-d H:i') }}</span></span></span></p>
                    @endif
                    <div>
                        @if ($canOpen)
                            <a class="pr-btn {{ $run ? 'pr-btn-primary' : 'pr-btn-secondary' }} pr-btn-sm" href="{{ route('admin.classroom.room', ['roomId' => $room->id]) }}">Open room</a>
                        @else
                            <span class="text-xs text-slate-500">Available to you while your session is running.</span>
                        @endif
                    </div>
                </div>
            </article>
        @empty
            <div class="md:col-span-2 xl:col-span-3">
                <x-ui.empty icon="graduation-cap" title="No rooms yet">
                    <span>Add a room and its PCs under Rooms and PCs.</span>
                    @if ($can['manage'] ?? false)
                        <div class="mt-3"><x-ui.button variant="primary" icon="plus" :href="route('admin.classroom.rooms')">Rooms and PCs</x-ui.button></div>
                    @endif
                </x-ui.empty>
            </div>
        @endforelse
    </section>
@unless ($orgTz ?? false)
    <script>
        (function () {
            // Same as the Bookings page: without an organization time zone, times are shown in the time zone of the browser.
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
