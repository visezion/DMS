<form method="post" action="{{ $action }}" class="mt-3 grid gap-3 md:grid-cols-2" data-room-form>
    @csrf
    <label class="text-xs text-slate-600">Name<input class="pr-field w-full" name="name" value="{{ $room->name ?? '' }}" required maxlength="190"></label>
    <label class="text-xs text-slate-600">Building<input class="pr-field w-full" name="building" value="{{ $room->building ?? '' }}" maxlength="190"></label>
    <label class="text-xs text-slate-600">Site<input class="pr-field w-full" name="site" value="{{ $room->site ?? '' }}" maxlength="190"></label>
    <label class="text-xs text-slate-600">Seats<input class="pr-field w-full" type="number" name="capacity" value="{{ $room->capacity ?? '' }}" min="0" max="5000"></label>
    <label class="text-xs text-slate-600 md:col-span-2">Add all PCs of a device group
        <select name="device_group_id" class="pr-field w-full"><option value="">None</option>@foreach ($groups as $g)<option value="{{ $g->id }}" @selected(($room->device_group_id ?? null) === $g->id)>{{ $g->name }}</option>@endforeach</select>
    </label>
    <fieldset class="rounded-xl border border-slate-200 p-3 text-sm md:col-span-2">
        <legend class="px-1 text-xs font-semibold text-slate-600">PCs in this room (a PC already in another room is left there)</legend>
        <div class="grid max-h-56 gap-1 overflow-y-auto sm:grid-cols-2">
            @foreach ($devices as $d)
                @php $in = $members->has($d->id); $elsewhere = isset($taken[$d->id]) && ($room === null || $taken[$d->id] !== $room->id); @endphp
                <label class="flex items-center gap-2 {{ $elsewhere ? 'text-slate-400' : 'text-slate-700' }}">
                    <input type="checkbox" name="device_ids[]" value="{{ $d->id }}" @checked($in) @disabled($elsewhere)>
                    <span>{{ $d->hostname }}</span>
                    <input class="pr-field w-20" name="seats[{{ $d->id }}]" value="{{ $members->get($d->id)->seat ?? '' }}" placeholder="seat" maxlength="40" @disabled($elsewhere)>
                </label>
            @endforeach
        </div>
    </fieldset>
    <label class="text-xs text-slate-600 md:col-span-2">Notes<textarea class="pr-field w-full" name="notes" rows="2" maxlength="2000">{{ $room->notes ?? '' }}</textarea></label>
    <div class="md:col-span-2"><button class="pr-btn pr-btn-primary" type="submit">Save room</button></div>
</form>
