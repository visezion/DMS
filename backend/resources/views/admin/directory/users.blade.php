<x-admin-layout title="People" heading="Directory">
    @php
        $inputClass = 'mt-1 w-full rounded border border-slate-300 px-3 py-2 text-sm';
        $badge = ['active' => 'bg-green-100 text-green-800', 'suspended' => 'bg-amber-100 text-amber-800', 'disabled' => 'bg-slate-200 text-slate-700', 'deleted' => 'bg-red-100 text-red-800'];
    @endphp
    @include('admin.directory.partials.subnav', ['title' => 'People', 'description' => 'End users of your organisation', 'help' => 'End users of your organisation. They are separate from console administrators; link a person to an administrator account on their page if needed.'])

    <form method="GET" class="rounded-2xl bg-white border border-slate-200 p-4 mb-4 grid gap-3 md:grid-cols-5" role="search">
        <div class="md:col-span-2"><label class="text-xs uppercase text-slate-500" for="q">Search</label>
            <input id="q" name="q" value="{{ $filters['q'] }}" placeholder="Name, user name, email, employee id, department" class="{{ $inputClass }}"></div>
        <div><label class="text-xs uppercase text-slate-500" for="state">Status</label>
            <select id="state" name="state" class="{{ $inputClass }}">
                @foreach(['live' => 'All except deleted', 'active' => 'Active', 'suspended' => 'Suspended', 'disabled' => 'Disabled', 'deleted' => 'Deleted', 'all' => 'Everything'] as $v => $l)
                    <option value="{{ $v }}" @selected($filters['state'] === $v)>{{ $l }}</option>
                @endforeach
            </select></div>
        <div><label class="text-xs uppercase text-slate-500" for="source">Where from</label>
            <select id="source" name="source" class="{{ $inputClass }}">
                <option value="">Anywhere</option><option value="local" @selected($filters['source'] === 'local')>Added in DMS</option><option value="directory" @selected($filters['source'] === 'directory')>From a directory server</option>
            </select></div>
        <div class="flex items-end gap-2"><button class="rounded bg-skyline text-white px-4 py-2 text-sm">Search</button>
            <a href="{{ route('admin.directory.users.export') }}" class="rounded bg-slate-100 text-slate-700 px-3 py-2 text-xs">Export CSV</a></div>
    </form>

    <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4 overflow-x-auto">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3">User name</th><th class="pr-3">Name</th><th class="pr-3">Department</th><th class="pr-3">Unit</th><th class="pr-3">Status</th><th>From</th></tr></thead>
            <tbody>
            @forelse($users as $u)
                <tr class="border-t border-slate-100">
                    <td class="py-2 pr-3"><a class="text-skyline underline" href="{{ route('admin.directory.users.show', $u->id) }}">{{ $u->username }}</a></td>
                    <td class="pr-3">{{ $u->display_name }}</td><td class="pr-3">{{ $u->department }}</td>
                    <td class="pr-3 text-xs text-slate-600">{{ $ouPaths[$u->ou_id] ?? '' }}</td>
                    <td class="pr-3"><span class="rounded-full px-2 py-0.5 text-xs {{ $badge[$u->state] ?? '' }}">{{ ucfirst($u->state) }}</span></td>
                    <td class="text-xs text-slate-600">{{ $u->source === 'local' ? 'DMS' : 'Directory server' }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-4 text-slate-600">No people found.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-3">{{ $users->links() }}</div>
    </div>

    @if($canManage)
        <div class="grid gap-4 md:grid-cols-2">
            <form method="POST" action="{{ route('admin.directory.users.store') }}" class="rounded-2xl bg-white border border-slate-200 p-4 grid gap-3 md:grid-cols-2">
                @csrf
                <h3 class="font-semibold md:col-span-2">Add a person</h3>
                <div><label class="text-xs uppercase text-slate-500">User name *</label><input name="username" value="{{ old('username') }}" required maxlength="190" class="{{ $inputClass }}">@error('username')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                <div><label class="text-xs uppercase text-slate-500">Full name</label><input name="display_name" value="{{ old('display_name') }}" maxlength="255" class="{{ $inputClass }}">@error('display_name')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                <div><label class="text-xs uppercase text-slate-500">Email</label><input name="email" value="{{ old('email') }}" type="email" maxlength="255" class="{{ $inputClass }}">@error('email')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                <div><label class="text-xs uppercase text-slate-500">Employee id</label><input name="employee_id" value="{{ old('employee_id') }}" maxlength="120" class="{{ $inputClass }}">@error('employee_id')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                <div><label class="text-xs uppercase text-slate-500">Department</label><input name="department" value="{{ old('department') }}" maxlength="190" class="{{ $inputClass }}">@error('department')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                <div><label class="text-xs uppercase text-slate-500">Job title</label><input name="title" value="{{ old('title') }}" maxlength="190" class="{{ $inputClass }}">@error('title')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                <div><label class="text-xs uppercase text-slate-500">Location</label><input name="location" value="{{ old('location') }}" maxlength="190" class="{{ $inputClass }}">@error('location')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                <div><label class="text-xs uppercase text-slate-500">Unit</label>
                    <select name="ou_id" class="{{ $inputClass }}"><option value="">(none)</option>@foreach($ous as $ou)<option value="{{ $ou->id }}" @selected(old('ou_id') === $ou->id)>{{ $ou->path }}</option>@endforeach</select></div>
                <div class="md:col-span-2 flex items-center gap-3"><button class="rounded bg-skyline text-white px-4 py-2 text-sm">Add person</button>
                    <a href="{{ route('admin.directory.users.import') }}" class="rounded bg-slate-100 text-slate-700 px-3 py-2 text-xs">Import from CSV</a></div>
            </form>

            <div class="rounded-2xl bg-white border border-slate-200 p-4">
                <h3 class="font-semibold mb-2">Units</h3>
                <p class="text-xs text-slate-600 mb-3">Units are folders for people, groups and computers, for example by campus or lab. They can be nested.</p>
                <ul class="text-sm mb-3">
                    @forelse($ous as $ou)
                        <li class="flex items-center justify-between border-b border-slate-100 py-1">
                            <a class="text-skyline underline" href="{{ route('admin.directory.users.index', ['ou' => $ou->id]) }}">{{ $ou->path }}</a>
                            @if($ou->source === 'local')
                                <form method="POST" action="{{ route('admin.directory.ous.delete', $ou->id) }}" onsubmit="return confirm('Delete this unit?')">@csrf<button class="text-xs text-red-700">Delete</button></form>
                            @else<span class="text-xs text-slate-500">from directory server</span>@endif
                        </li>
                    @empty<li class="text-slate-600">No units yet.</li>@endforelse
                </ul>
                <form method="POST" action="{{ route('admin.directory.ous.store') }}" class="grid gap-2 md:grid-cols-3">
                    @csrf
                    <input name="name" required maxlength="190" placeholder="New unit name" value="{{ old('name') }}" class="{{ $inputClass }}">
                    <select name="parent_id" class="{{ $inputClass }}"><option value="">(top level)</option>@foreach($ous as $ou)<option value="{{ $ou->id }}" @selected((string) old('parent_id') === (string) $ou->id)>@if(app()->getLocale() === 'tr'){{ $ou->path }} içinde @else inside {{ $ou->path }}@endif</option>@endforeach</select>
                    <button class="rounded bg-slate-100 text-slate-800 px-3 py-2 text-sm">Create unit</button>
                </form>
            </div>
        </div>
    @endif
</x-admin-layout>
