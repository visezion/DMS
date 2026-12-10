<x-classroom.page title="Rooms and PCs" description="Rooms and their PCs" help="A room is a set of PCs. A PC belongs to one room. You can fill a room from an existing device group (for example the Protection group of that lab).">
    @foreach ($rooms as $room)
        @php $members = ($links->get($room->id) ?? collect())->keyBy('device_id'); @endphp
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-room-row data-room-name="{{ $room->name }}">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-lg font-semibold text-slate-900" translate="no">{{ $room->name }}</h3>
                <x-protection.badge tone="slate">{{ $members->count() }} PC(s)</x-protection.badge>
            </div>
            @if ($can['manage'])
                @include('admin.classroom.partials.room-form', ['room' => $room, 'members' => $members, 'action' => route('admin.classroom.rooms.update', ['roomId' => $room->id])])
                <form method="post" action="{{ route('admin.classroom.rooms.delete', ['roomId' => $room->id]) }}" class="mt-2" onsubmit="return confirm('Delete this room? Its PC list is cleared. The PCs themselves stay.');">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Delete this room</button></form>
            @else
                <p class="mt-2 text-sm text-slate-600"><span>{{ $members->count() }} PC(s).</span> <span translate="no">{{ collect([$room->building, $room->site])->filter()->implode(', ') }}</span></p>
            @endif
        </section>
    @endforeach
    @if ($can['manage'])
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-new-room>
            <h3 class="text-lg font-semibold text-slate-900">Add a room</h3>
            @include('admin.classroom.partials.room-form', ['room' => null, 'members' => collect(), 'action' => route('admin.classroom.rooms.store')])
        </section>
    @endif
</x-classroom.page>
