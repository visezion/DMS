<x-admin-layout title="Computers" heading="Directory">
    @php $inputClass = 'mt-1 w-full rounded border border-slate-300 px-3 py-2 text-sm'; @endphp
    @include('admin.directory.partials.subnav', ['title' => 'Computers', 'description' => 'Computers in your organisation', 'help' => 'Computer objects of your organisation. Linking one to an enrolled device ties the directory entry to the managed machine.'])

    <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4 flex flex-wrap items-end gap-3">
        <form method="GET" class="flex gap-2" role="search"><input name="q" value="{{ $q }}" placeholder="Search computers" class="{{ $inputClass }}" aria-label="Search computers"><button class="rounded bg-skyline text-white px-4 py-2 text-sm">Search</button></form>
        @if($canManage)<form method="POST" action="{{ route('admin.directory.computers.auto-link') }}">@csrf<button class="rounded bg-slate-100 text-slate-800 px-3 py-2 text-xs">Link by host name</button></form>@endif
    </div>

    <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4 overflow-x-auto">
        <table class="w-full text-sm"><thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3">Computer</th><th class="pr-3">Unit</th><th class="pr-3">Status</th><th class="pr-3">Linked device</th><th>From</th></tr></thead><tbody>
        @forelse($computers as $c)
            <tr class="border-t border-slate-100">
                <td class="py-2 pr-3">{{ $c->name }}<span class="block text-xs text-slate-500">{{ $c->os }}</span></td>
                <td class="pr-3 text-xs text-slate-600">{{ $ouPaths[$c->ou_id] ?? '' }}</td><td class="pr-3">{{ $c->state }}</td>
                <td class="pr-3">
                    @if($canManage)
                        <form method="POST" action="{{ route('admin.directory.computers.link', $c->id) }}" class="flex gap-1">@csrf
                            <select name="device_id" class="rounded border border-slate-300 px-2 py-1 text-xs" aria-label="Device for {{ $c->name }}"><option value="">(none)</option>@foreach($allDevices as $d)<option value="{{ $d->id }}" @selected($c->device_id === $d->id)>{{ $d->hostname }}</option>@endforeach</select>
                            <button class="rounded bg-slate-100 px-2 py-1 text-xs">Save</button></form>
                    @else{{ $devices[$c->device_id]->hostname ?? '-' }}@endif
                </td>
                <td class="text-xs text-slate-600">{{ $c->source === 'local' ? 'DMS' : 'Directory server' }}</td>
            </tr>
        @empty<tr><td colspan="5" class="py-4 text-slate-600">No computers yet.</td></tr>@endforelse
        </tbody></table>
        <div class="mt-3">{{ $computers->links() }}</div>
    </div>

    @if($canManage)
        <form method="POST" action="{{ route('admin.directory.computers.store') }}" class="rounded-2xl bg-white border border-slate-200 p-4 grid gap-3 md:grid-cols-4">
            @csrf
            <h3 class="font-semibold md:col-span-4">Add a computer</h3>
            <div><label class="text-xs uppercase text-slate-500">Name *</label><input name="name" required maxlength="190" class="{{ $inputClass }}"></div>
            <div><label class="text-xs uppercase text-slate-500">Linked device</label><select name="device_id" class="{{ $inputClass }}"><option value="">(none)</option>@foreach($allDevices as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select></div>
            <div><label class="text-xs uppercase text-slate-500">Unit</label><select name="ou_id" class="{{ $inputClass }}"><option value="">(none)</option>@foreach($ous as $ou)<option value="{{ $ou->id }}">{{ $ou->path }}</option>@endforeach</select></div>
            <div class="flex items-end"><button class="rounded bg-skyline text-white px-4 py-2 text-sm">Add computer</button></div>
        </form>
    @endif
</x-admin-layout>
