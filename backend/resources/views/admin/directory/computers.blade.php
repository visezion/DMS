<x-admin-layout title="Computers" heading="Directory">
    @include('admin.directory.partials.subnav', ['title' => 'Computers', 'description' => 'Computers in your organization', 'help' => 'Computer objects of your organization. Linking one to an enrolled device ties the directory entry to the managed machine.'])

    @include('partials.modern-desk.directory-kit')
    @include('partials.modern-desk.directory-computers')

    <div class="space-y-6" data-dir-classic>
        <x-ui.card>
            <div class="flex flex-wrap items-end justify-between gap-3">
                <form method="GET" class="flex flex-wrap gap-2" role="search">
                    <input name="q" value="{{ $q }}" placeholder="Search computers" class="ds-input" aria-label="Search computers">
                    <x-ui.button type="submit" variant="primary" icon="search">Search</x-ui.button>
                </form>
                @if($canManage)<form method="POST" action="{{ route('admin.directory.computers.auto-link') }}">@csrf<x-ui.button type="submit" icon="link">Link by host name</x-ui.button></form>@endif
            </div>
        </x-ui.card>

        <x-ui.card title="Computers" icon="monitor" flush>
            @if($computers->count() === 0)
                <x-ui.empty icon="monitor" title="No computers yet." text="Add a computer below, or link them by host name once devices are enrolled." />
            @else
                <div class="ds-table-wrap">
                    <table class="ds-table"><thead><tr><th>Computer</th><th>Unit</th><th>Status</th><th>Linked device</th><th>From</th></tr></thead><tbody>
                    @foreach($computers as $c)
                        <tr>
                            <td>{{ $c->name }}<span class="block text-xs text-slate-500">{{ $c->os }}</span></td>
                            <td class="text-xs text-slate-600">{{ $ouPaths[$c->ou_id] ?? '' }}</td>
                            <td>{{ $c->state }}</td>
                            <td>
                                @if($canManage)
                                    <form method="POST" action="{{ route('admin.directory.computers.link', $c->id) }}" class="flex flex-wrap gap-1">@csrf
                                        <select name="device_id" class="ds-input" aria-label="Linked device"><option value="">(none)</option>@foreach($allDevices as $d)<option value="{{ $d->id }}" @selected($c->device_id === $d->id)>{{ $d->hostname }}</option>@endforeach</select>
                                        <x-ui.button type="submit" size="sm">Save</x-ui.button></form>
                                @else{{ $devices[$c->device_id]->hostname ?? '-' }}@endif
                            </td>
                            <td class="text-xs text-slate-600">{{ $c->source === 'local' ? 'DMS' : 'Directory server' }}</td>
                        </tr>
                    @endforeach
                    </tbody></table>
                </div>
                <div class="p-4">{{ $computers->links() }}</div>
            @endif
        </x-ui.card>

        @if($canManage)
            <x-ui.card title="Add a computer" icon="plus">
                <form method="POST" action="{{ route('admin.directory.computers.store') }}" class="grid gap-3 md:grid-cols-4">
                    @csrf
                    <x-ui.field label="Name *"><input name="name" required maxlength="190" class="ds-input"></x-ui.field>
                    <x-ui.field label="Linked device"><select name="device_id" class="ds-input"><option value="">(none)</option>@foreach($allDevices as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select></x-ui.field>
                    <x-ui.field label="Unit"><select name="ou_id" class="ds-input"><option value="">(none)</option>@foreach($ous as $ou)<option value="{{ $ou->id }}">{{ $ou->path }}</option>@endforeach</select></x-ui.field>
                    <div class="flex items-end"><x-ui.button type="submit" variant="primary" icon="plus">Add computer</x-ui.button></div>
                </form>
            </x-ui.card>
        @endif
    </div>
</x-admin-layout>
