<x-classroom.page title="Rooms now" description="Rooms and who is hosting" help="Every room, which session is running in it and how many PCs are online. A host can open a room only while one of their own sessions is running in it.">
    @if (count($suggestions))
        <section class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950" data-suggestions>
            <p class="font-semibold">Suggestions (nothing is done automatically)</p>
            <ul class="mt-1 list-disc pl-5">@foreach ($suggestions as $s)<li>{{ $s }}</li>@endforeach</ul>
        </section>
    @endif
    @if ($mine->isNotEmpty())
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-my-classes>
            <h3 class="text-lg font-semibold text-slate-900">My sessions</h3>
            <ul class="mt-2 divide-y divide-slate-100 text-sm">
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
        </section>
    @endif
    <section class="grid gap-4 md:grid-cols-2 xl:grid-cols-3" data-room-grid>
        @forelse ($rooms as $room)
            @php
                $links = $deviceIdsByRoom->get($room->id, collect());
                $onlineCount = $links->filter(fn ($l) => $onlineIds->has($l->device_id))->count();
                $run = $active->get($room->id);
                $nextRun = $next->get($room->id);
                $canOpen = $control->canControl($user, $room) || $can['view'];
            @endphp
            <article class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm" data-room-card data-room-name="{{ $room->name }}">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900" translate="no">{{ $room->name }}</h3>
                        <p class="text-xs text-slate-500">@if (collect([$room->building, $room->site])->filter()->isNotEmpty())<span translate="no">{{ collect([$room->building, $room->site])->filter()->implode(', ') }}</span>@else<span>No building set</span>@endif @if ($room->capacity)&middot; <span>{{ $room->capacity }} seats</span>@endif</p>
                    </div>
                    <x-protection.badge :tone="$run ? 'emerald' : 'slate'">{{ $run ? ($run->exam_mode ? 'strict session running' : 'session running') : 'free' }}</x-protection.badge>
                </div>
                <p class="mt-2 text-sm text-slate-700">{{ $onlineCount }} of {{ $links->count() }} PC(s) online</p>
                @if ($run)
                    <p class="mt-1 text-sm text-slate-700"><strong translate="no">{{ $run->title }}</strong> <span>until</span> {{ $run->ends_at->timezone(config('app.timezone'))->format('H:i') }}</p>
                @elseif ($nextRun)
                    <p class="mt-1 text-sm text-slate-600"><span>Next:</span> <span translate="no">{{ $nextRun->title }}, {{ $nextRun->starts_at->timezone(config('app.timezone'))->format('Y-m-d H:i') }}</span></p>
                @endif
                <div class="mt-3">
                    @if ($canOpen)
                        <a class="pr-btn pr-btn-secondary pr-btn-sm" href="{{ route('admin.classroom.room', ['roomId' => $room->id]) }}">Open room</a>
                    @else
                        <span class="text-xs text-slate-500">Available to you while your session is running.</span>
                    @endif
                </div>
            </article>
        @empty
            <x-protection.empty title="No rooms yet">Add a room and its PCs under Rooms and PCs.</x-protection.empty>
        @endforelse
    </section>
</x-classroom.page>
