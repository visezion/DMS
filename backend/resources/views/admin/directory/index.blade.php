<x-admin-layout title="Directory" heading="Directory">
    @include('admin.directory.partials.subnav', ['title' => 'Directory', 'description' => 'The people, groups and computers of your organisation. DMS keeps this itself; connecting a directory server or single sign-on is optional.'])

    <div class="grid gap-4 md:grid-cols-3 mb-4">
        <a href="{{ route('admin.directory.users.index') }}" class="rounded-2xl bg-white border border-slate-200 p-4 block hover:border-slate-300">
            <div class="text-xs uppercase text-slate-500">People</div>
            <div class="text-3xl font-semibold mt-1">{{ $counts['users'] }}</div>
            <div class="text-xs text-slate-600 mt-1">active ({{ $counts['users_inactive'] }} suspended or disabled)</div>
        </a>
        <a href="{{ route('admin.directory.groups.index') }}" class="rounded-2xl bg-white border border-slate-200 p-4 block hover:border-slate-300">
            <div class="text-xs uppercase text-slate-500">Groups</div>
            <div class="text-3xl font-semibold mt-1">{{ $counts['groups'] }}</div>
            <div class="text-xs text-slate-600 mt-1">in {{ $counts['ous'] }} unit(s)</div>
        </a>
        <a href="{{ route('admin.directory.computers.index') }}" class="rounded-2xl bg-white border border-slate-200 p-4 block hover:border-slate-300">
            <div class="text-xs uppercase text-slate-500">Computers</div>
            <div class="text-3xl font-semibold mt-1">{{ $counts['computers'] }}</div>
            <div class="text-xs text-slate-600 mt-1">{{ $counts['computers_linked'] }} linked to an enrolled device</div>
        </a>
        <a href="{{ route('admin.directory.laps.index') }}" class="rounded-2xl bg-white border border-slate-200 p-4 block hover:border-slate-300">
            <div class="text-xs uppercase text-slate-500">Local admin passwords</div>
            <div class="text-3xl font-semibold mt-1">{{ $counts['laps'] }}</div>
            <div class="text-xs text-slate-600 mt-1">accounts with a managed password</div>
        </a>
        <a href="{{ route('admin.directory.access.index') }}" class="rounded-2xl bg-white border border-slate-200 p-4 block hover:border-slate-300">
            <div class="text-xs uppercase text-slate-500">Temporary admin rights</div>
            <div class="text-3xl font-semibold mt-1">{{ $counts['grants_active'] }}</div>
            <div class="text-xs text-slate-600 mt-1">active now, {{ $counts['grants_pending'] }} waiting for approval</div>
        </a>
        <a href="{{ route('admin.account.keys') }}" class="rounded-2xl bg-white border border-slate-200 p-4 block hover:border-slate-300">
            <div class="text-xs uppercase text-slate-500">My sign-in security</div>
            <div class="text-sm font-medium mt-2">Security keys and recovery codes</div>
            <div class="text-xs text-slate-600 mt-1">Add a passkey or hardware key for the console.</div>
        </a>
    </div>

    <div class="rounded-2xl bg-white border border-slate-200 p-4">
        <h3 class="font-semibold mb-2">Connected sources</h3>
        @forelse($sources as $s)
            <div class="flex items-center justify-between border-b border-slate-100 py-2 text-sm">
                <span>{{ $s->name }} <span class="text-xs text-slate-500">({{ $s->connector === 'ldap' ? 'directory server' : 'single sign-on' }})</span></span>
                <span class="text-xs rounded-full px-2 py-0.5 bg-slate-100 text-slate-700">{{ $s->state }}</span>
            </div>
        @empty
            <p class="text-sm text-slate-600">None. DMS works fully without them; people can be added by hand or imported from a CSV file.</p>
        @endforelse
        <a href="{{ route('admin.directory.sources.index') }}" class="inline-block mt-3 rounded bg-slate-100 text-slate-700 px-3 py-2 text-xs">Sources and sign-in</a>
    </div>
</x-admin-layout>
