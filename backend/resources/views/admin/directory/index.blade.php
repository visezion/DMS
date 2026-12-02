<x-admin-layout title="Directory" heading="Directory">
    @include('admin.directory.partials.subnav', ['title' => 'Directory', 'description' => 'People, groups and computers', 'help' => 'The people, groups and computers of your organisation. DMS keeps this itself; connecting a directory server or single sign-on is optional.'])

    <section class="ds-stats">
        <x-ui.stat label="People" :value="$counts['users']" :hint="'active ('.$counts['users_inactive'].' suspended or disabled)'" icon="users" :href="route('admin.directory.users.index')" />
        <x-ui.stat label="Groups" :value="$counts['groups']" :hint="'in '.$counts['ous'].' unit(s)'" icon="users-round" :href="route('admin.directory.groups.index')" />
        <x-ui.stat label="Computers" :value="$counts['computers']" :hint="$counts['computers_linked'].' linked to an enrolled device'" icon="monitor" :href="route('admin.directory.computers.index')" />
        <x-ui.stat label="Local admin passwords" :value="$counts['laps']" hint="accounts with a managed password" icon="key-round" :href="route('admin.directory.laps.index')" />
        <x-ui.stat label="Temporary admin rights" :value="$counts['grants_active']" :hint="'active now, '.$counts['grants_pending'].' waiting for approval'" icon="clock" :href="route('admin.directory.access.index')" />
    </section>
    <p class="mb-4 text-sm"><a href="{{ route('admin.account.keys') }}" class="underline">My sign-in security: security keys and recovery codes</a>. Add a passkey or hardware key for the console.</p>

    <div class="rounded-2xl bg-white border border-slate-200 p-4">
        <h3 class="font-semibold mb-2">Connected sources</h3>
        @forelse($sources as $s)
            <div class="flex items-center justify-between border-b border-slate-100 py-2 text-sm">
                <span>{{ $s->name }} <span class="text-xs text-slate-500">({{ $s->connector === 'ldap' ? 'directory server' : 'single sign-on' }})</span></span>
                <x-ui.badge tone="neutral" :label="$s->state" />
            </div>
        @empty
            <p class="text-sm text-slate-600">None. DMS works fully without them; people can be added by hand or imported from a CSV file.</p>
        @endforelse
        <a href="{{ route('admin.directory.sources.index') }}" class="inline-block mt-3 rounded bg-slate-100 text-slate-700 px-3 py-2 text-xs">Sources and sign-in</a>
    </div>
</x-admin-layout>
