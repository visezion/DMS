<x-helpdesk.page title="New ticket" description="Open a ticket for a device" help="Link the device or asset so the technician sees its health and can reach the existing actions from the ticket.">
        {{-- Modern view only: the restyle of this sheet (partials/modern-desk/helpdesk-forms). --}}
    @include('partials.modern-desk.helpdesk-forms')
    <form method="post" action="{{ route('admin.helpdesk.store') }}" class="space-y-5" data-ticket-form>
        @csrf
        <x-ui.card title="What happened" icon="ticket"><div class="grid gap-3 md:grid-cols-2">
        <label class="text-xs text-slate-600 md:col-span-2">Subject<input class="pr-field w-full" name="subject" value="{{ old('subject') }}" required maxlength="255"></label>
        <label class="text-xs text-slate-600">Type<select name="type" class="pr-field w-full">@foreach (\App\Models\Helpdesk\Ticket::TYPES as $k => $l)<option value="{{ $k }}" @selected(old('type', 'incident') === $k)>{{ $l }}</option>@endforeach</select></label>
        <label class="text-xs text-slate-600">Priority<select name="priority" class="pr-field w-full">@foreach (\App\Models\Helpdesk\Ticket::PRIORITIES as $k => $l)<option value="{{ $k }}" @selected(old('priority', 'medium') === $k)>{{ $l }}</option>@endforeach</select></label>
        <label class="text-xs text-slate-600">Requester (a person from the directory, or an e-mail address)<input class="pr-field w-full" name="requester" list="ticket-people" value="{{ old('requester') }}" maxlength="255" @error('requester') aria-invalid="true" @enderror>@error('requester')<span class="mt-1 block text-xs text-rose-700" role="alert" data-field-error>{{ $message }}</span>@enderror</label>
        <datalist id="ticket-people">@foreach ($people as $p)<option value="{{ $p }}"></option>@endforeach</datalist>
        <label class="text-xs text-slate-600">Category<input class="pr-field w-full" name="category" value="{{ old('category') }}" maxlength="120"></label>
        <label class="text-xs text-slate-600 md:col-span-2">Description<textarea class="pr-field w-full" name="description" rows="6" maxlength="20000">{{ old('description') }}</textarea></label>
        </div></x-ui.card>
        <x-ui.card title="Device and owner" icon="monitor"><div class="grid gap-3 md:grid-cols-2">
        <label class="text-xs text-slate-600">Device
            <select name="device_id" class="pr-field w-full"><option value="">No device</option>
                @if ($device && ! $devices->contains('id', $device->id))<option value="{{ $device->id }}" selected translate="no">{{ $device->hostname }}</option>@endif
                @foreach ($devices as $d)<option value="{{ $d->id }}" @selected((string) old('device_id', $device?->id) === (string) $d->id) translate="no">{{ $d->hostname }}</option>@endforeach
            </select>
        </label>
        <label class="text-xs text-slate-600">Asset
            <select name="asset_id" class="pr-field w-full"><option value="">No asset</option>
                @if ($asset && ! $assets->contains('id', $asset->id))<option value="{{ $asset->id }}" selected translate="no">{{ $asset->asset_tag }} - {{ $asset->name }}</option>@endif
                @foreach ($assets as $a)<option value="{{ $a->id }}" @selected((string) old('asset_id', $asset?->id) === (string) $a->id) translate="no">{{ $a->asset_tag }} - {{ $a->name }}</option>@endforeach
            </select>
        </label>
        <label class="text-xs text-slate-600">Team<input class="pr-field w-full" name="team" value="{{ old('team') }}" maxlength="120"></label>
        <label class="text-xs text-slate-600">Assign to
            <select name="assignee_user_id" class="pr-field w-full"><option value="">Nobody yet</option>
                @foreach ($technicians as $u)@if ($can['manage'] || $u->id === auth()->id())<option value="{{ $u->id }}" @selected((string) old('assignee_user_id') === (string) $u->id)>{{ $u->name }}</option>@endif @endforeach
            </select>
        </label>
        </div></x-ui.card>
        <x-ui.alert tone="info">A change ticket also opens an approval request. Work on it can start only after a person who manages the helpdesk approves it by confirming with their password.</x-ui.alert>
        <div class="flex flex-wrap gap-2"><x-ui.button variant="primary" type="submit" icon="plus">Create ticket</x-ui.button> <x-ui.button :href="route('admin.helpdesk.index')">Cancel</x-ui.button></div>
    </form>
</x-helpdesk.page>
