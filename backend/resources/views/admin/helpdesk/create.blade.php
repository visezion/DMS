<x-helpdesk.page title="New ticket" description="Open a ticket for a device" help="Link the device or asset so the technician sees its health and can reach the existing actions from the ticket.">
    <form method="post" action="{{ route('admin.helpdesk.store') }}" class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm md:grid-cols-2" data-ticket-form>
        @csrf
        <label class="text-xs text-slate-600 md:col-span-2">Subject<input class="pr-field w-full" name="subject" value="{{ old('subject') }}" required maxlength="255"></label>
        <label class="text-xs text-slate-600">Type<select name="type" class="pr-field w-full">@foreach (\App\Models\Helpdesk\Ticket::TYPES as $k => $l)<option value="{{ $k }}" @selected(old('type', 'incident') === $k)>{{ $l }}</option>@endforeach</select></label>
        <label class="text-xs text-slate-600">Priority<select name="priority" class="pr-field w-full">@foreach (\App\Models\Helpdesk\Ticket::PRIORITIES as $k => $l)<option value="{{ $k }}" @selected(old('priority', 'medium') === $k)>{{ $l }}</option>@endforeach</select></label>
        <label class="text-xs text-slate-600">Requester (a person from the directory, or an e-mail address)<input class="pr-field w-full" name="requester" list="ticket-people" value="{{ old('requester') }}" maxlength="255"></label>
        <datalist id="ticket-people">@foreach ($people as $p)<option value="{{ $p }}"></option>@endforeach</datalist>
        <label class="text-xs text-slate-600">Category<input class="pr-field w-full" name="category" value="{{ old('category') }}" maxlength="120"></label>
        <label class="text-xs text-slate-600">Device<input class="pr-field w-full" name="device_id" value="{{ old('device_id', $device?->id) }}" placeholder="device id">@if ($device)<span class="text-xs text-slate-500">{{ $device->hostname }}</span>@endif</label>
        <label class="text-xs text-slate-600">Asset<input class="pr-field w-full" name="asset_id" value="{{ old('asset_id', $asset?->id) }}" placeholder="asset id">@if ($asset)<span class="text-xs text-slate-500">{{ $asset->asset_tag }}</span>@endif</label>
        <label class="text-xs text-slate-600">Team<input class="pr-field w-full" name="team" value="{{ old('team') }}" maxlength="120"></label>
        <label class="text-xs text-slate-600">Assign to
            <select name="assignee_user_id" class="pr-field w-full"><option value="">Nobody yet</option>
                @foreach ($technicians as $u)@if ($can['manage'] || $u->id === auth()->id())<option value="{{ $u->id }}" @selected((string) old('assignee_user_id') === (string) $u->id)>{{ $u->name }}</option>@endif @endforeach
            </select>
        </label>
        <label class="text-xs text-slate-600 md:col-span-2">Description<textarea class="pr-field w-full" name="description" rows="6" maxlength="20000">{{ old('description') }}</textarea></label>
        <div class="md:col-span-2"><button class="pr-btn" type="submit">Create ticket</button> <a class="pr-btn pr-btn-secondary" href="{{ route('admin.helpdesk.index') }}">Cancel</a></div>
        <p class="text-xs text-slate-500 md:col-span-2">A change ticket also opens an approval request. Work on it can start only after a person with helpdesk.manage approves it by confirming with their password.</p>
    </form>
</x-helpdesk.page>
