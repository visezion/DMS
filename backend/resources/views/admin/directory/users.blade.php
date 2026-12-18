<x-admin-layout title="People" heading="Directory">
    @php
        $tones = ['active' => 'success', 'suspended' => 'warning', 'disabled' => 'neutral', 'deleted' => 'danger'];
    @endphp
    @include('admin.directory.partials.subnav', ['title' => 'People', 'description' => 'End users of your organization', 'help' => 'End users of your organization. They are separate from console administrators; link a person to an administrator account on their page if needed.'])
    @include('partials.modern-desk.directory-kit')
    @include('partials.modern-desk.directory-users')

    <div class="space-y-6" data-dir-classic>
        <x-ui.card>
            <form method="GET" class="grid gap-3 md:grid-cols-5" role="search">
                <div class="md:col-span-2"><label class="ds-label" for="q">Search</label>
                    <input id="q" name="q" value="{{ $filters['q'] }}" placeholder="Name, user name, email, employee id, department" class="ds-input"></div>
                <div><label class="ds-label" for="state">Status</label>
                    <select id="state" name="state" class="ds-input">
                        @foreach(['live' => 'All except deleted', 'active' => 'Active', 'suspended' => 'Suspended', 'disabled' => 'Disabled', 'deleted' => 'Deleted', 'all' => 'Everything'] as $v => $l)
                            <option value="{{ $v }}" @selected($filters['state'] === $v)>{{ $l }}</option>
                        @endforeach
                    </select></div>
                <div><label class="ds-label" for="source">Where from</label>
                    <select id="source" name="source" class="ds-input">
                        <option value="">Anywhere</option><option value="local" @selected($filters['source'] === 'local')>Added in DMS</option><option value="directory" @selected($filters['source'] === 'directory')>From a directory server</option>
                    </select></div>
                <div class="flex flex-wrap items-end gap-2"><x-ui.button type="submit" variant="primary" icon="search">Search</x-ui.button>
                    <x-ui.button :href="route('admin.directory.users.export')" icon="download">Export CSV</x-ui.button></div>
            </form>
        </x-ui.card>

        <x-ui.card title="People" icon="users" flush>
            @if($users->count() === 0)
                <x-ui.empty icon="users" title="No people found." text="Add a person below, or import people from a CSV file.">
                    @if($canManage)<x-ui.button size="sm" :href="route('admin.directory.users.import')" icon="upload">Import from CSV</x-ui.button>@endif
                </x-ui.empty>
            @else
                <div class="ds-table-wrap">
                    <table class="ds-table">
                        <thead><tr><th>User name</th><th>Name</th><th>Department</th><th>Unit</th><th>Status</th><th>From</th></tr></thead>
                        <tbody>
                        @foreach($users as $u)
                            <tr>
                                <td><a class="text-skyline underline" translate="no" href="{{ route('admin.directory.users.show', $u->id) }}">{{ $u->username }}</a></td>
                                <td translate="no">{{ $u->display_name }}</td><td translate="no">{{ $u->department }}</td>
                                <td class="text-xs text-slate-600">{{ $ouPaths[$u->ou_id] ?? '' }}</td>
                                <td><x-ui.badge :tone="$tones[$u->state] ?? 'neutral'" :label="ucfirst($u->state)" /></td>
                                <td class="text-xs text-slate-600">{{ $u->source === 'local' ? 'DMS' : 'Directory server' }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="p-4">{{ $users->links() }}</div>
            @endif
        </x-ui.card>

        @if($canManage)
            <div class="ds-grid-2">
                <x-ui.card title="Add a person" icon="plus">
                    <form method="POST" action="{{ route('admin.directory.users.store') }}" class="grid gap-3 md:grid-cols-2">
                        @csrf
                        <div><label class="ds-label">User name *</label><input name="username" value="{{ old('username') }}" required maxlength="190" class="ds-input">@error('username')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                        <div><label class="ds-label">Full name</label><input name="display_name" value="{{ old('display_name') }}" maxlength="255" class="ds-input">@error('display_name')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                        <div><label class="ds-label">Email</label><input name="email" value="{{ old('email') }}" type="email" maxlength="255" class="ds-input">@error('email')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                        <div><label class="ds-label">Employee id</label><input name="employee_id" value="{{ old('employee_id') }}" maxlength="120" class="ds-input">@error('employee_id')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                        <div><label class="ds-label">Department</label><input name="department" value="{{ old('department') }}" maxlength="190" class="ds-input">@error('department')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                        <div><label class="ds-label">Job title</label><input name="title" value="{{ old('title') }}" maxlength="190" class="ds-input">@error('title')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                        <div><label class="ds-label">Location</label><input name="location" value="{{ old('location') }}" maxlength="190" class="ds-input">@error('location')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                        <div><label class="ds-label">Unit</label>
                            <select name="ou_id" class="ds-input"><option value="">(none)</option>@foreach($ous as $ou)<option value="{{ $ou->id }}" @selected(old('ou_id') === $ou->id)>{{ $ou->path }}</option>@endforeach</select></div>
                        <div class="md:col-span-2 flex flex-wrap items-center gap-3"><x-ui.button type="submit" variant="primary" icon="plus">Add person</x-ui.button>
                            <x-ui.button :href="route('admin.directory.users.import')" icon="upload">Import from CSV</x-ui.button></div>
                    </form>
                </x-ui.card>

                <x-ui.card title="Units" icon="layers">
                    <p class="text-xs text-slate-600 mb-3">Units are folders for people, groups and computers, for example by site or lab. They can be nested.</p>
                    <ul class="text-sm mb-3">
                        @forelse($ous as $ou)
                            <li class="flex items-center justify-between border-b py-1" style="border-color: var(--ds-border)">
                                <a class="text-skyline underline" href="{{ route('admin.directory.users.index', ['ou' => $ou->id]) }}">{{ $ou->path }}</a>
                                @if($ou->source === 'local')
                                    <form method="POST" action="{{ route('admin.directory.ous.delete', $ou->id) }}" onsubmit="return confirm('Delete this unit?')">@csrf<button class="text-xs text-red-700">Delete</button></form>
                                @else<span class="text-xs text-slate-500">from directory server</span>@endif
                            </li>
                        @empty<li class="text-slate-600">No units yet.</li>@endforelse
                    </ul>
                    <form method="POST" action="{{ route('admin.directory.ous.store') }}" class="grid gap-2 md:grid-cols-3">
                        @csrf
                        <input name="name" required maxlength="190" placeholder="New unit name" value="{{ old('name') }}" class="ds-input">
                        <select name="parent_id" class="ds-input"><option value="">(top level)</option>@foreach($ous as $ou)<option value="{{ $ou->id }}" @selected((string) old('parent_id') === (string) $ou->id)>@if(app()->getLocale() === 'tr'){{ $ou->path }} içinde @else inside {{ $ou->path }}@endif</option>@endforeach</select>
                        <x-ui.button type="submit" icon="plus">Create unit</x-ui.button>
                    </form>
                </x-ui.card>
            </div>
        @endif
    </div>
</x-admin-layout>
