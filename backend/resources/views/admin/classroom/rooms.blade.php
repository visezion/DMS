<x-classroom.page title="Rooms and PCs" description="Rooms and their PCs" help="A room is a set of PCs. A PC belongs to one room. You can fill a room from an existing device group (for example the Protection group of that lab).">
    @include('partials.modern-desk.classroom-forms')
    @php $pcCount = $links->flatten(1)->count(); @endphp
    <section class="ds-stats" data-rooms-summary>
        <x-ui.stat label="Rooms" :value="$rooms->count()" icon="graduation-cap" no-translate />
        <x-ui.stat label="PCs in rooms" :value="$pcCount" icon="monitor" no-translate />
    </section>
    @forelse ($rooms as $room)
        @php $members = ($links->get($room->id) ?? collect())->keyBy('device_id'); @endphp
        <x-ui.card :title="$room->name" icon="graduation-cap" dataTitle data-room-row data-room-name="{{ $room->name }}">
            <x-slot:actions><x-ui.badge tone="neutral" icon="monitor">{{ $members->count() }} PC(s)</x-ui.badge></x-slot:actions>
            {{-- Modern view only: the seat strip of the room (partials/modern-desk/classroom-roomseats). --}}
            @include('partials.modern-desk.classroom-roomseats')
            @if ($can['manage'])
                @include('admin.classroom.partials.room-form', ['room' => $room, 'members' => $members, 'action' => route('admin.classroom.rooms.update', ['roomId' => $room->id])])
                <div class="mt-4 flex items-center justify-between gap-2 rounded-xl border border-rose-300 p-3 dark:border-rose-400/30">
                    <span class="text-sm">Delete this room? Its PC list is cleared. The PCs themselves stay.</span>
                    <form method="post" action="{{ route('admin.classroom.rooms.delete', ['roomId' => $room->id]) }}" onsubmit="return confirm('Delete this room? Its PC list is cleared. The PCs themselves stay.');">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Delete this room</button></form>
                </div>
            @else
                <p class="text-sm text-slate-600"><span>{{ $members->count() }} {{ $members->count() === 1 ? 'PC.' : 'PCs.' }}</span> <span translate="no">{{ collect([$room->building, $room->site])->filter()->implode(', ') }}</span></p>
            @endif
        </x-ui.card>
    @empty
        <x-ui.empty icon="graduation-cap" title="No rooms yet"><span>Add a room and its PCs below.</span></x-ui.empty>
    @endforelse
    @if ($can['manage'])
        <x-ui.card title="Add a room" icon="plus" data-new-room>
            @include('admin.classroom.partials.room-form', ['room' => null, 'members' => collect(), 'action' => route('admin.classroom.rooms.store')])
        </x-ui.card>
    @endif
</x-classroom.page>
