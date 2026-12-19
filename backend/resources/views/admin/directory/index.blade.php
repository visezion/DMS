<x-admin-layout title="Directory" heading="Directory">
    @include('admin.directory.partials.subnav', ['title' => 'Directory', 'description' => 'People, groups and computers', 'help' => 'The people, groups and computers of your organization. DMS keeps this itself; connecting a directory server or single sign-on is optional.'])
    @include('partials.modern-desk.directory-kit')
    @include('partials.modern-desk.directory-index')

    <div class="space-y-6" data-dir-classic>
        <x-ui.hero tone="{{ $sources->isEmpty() ? 'neutral' : 'success' }}" icon="contact" title="Your directory" text="Everyone and everything DMS knows about in your organization.">
            <div class="flex flex-wrap gap-2">
                <x-ui.button variant="primary" icon="users" :href="route('admin.directory.users.index')">People</x-ui.button>
                <x-ui.button icon="users-round" :href="route('admin.directory.groups.index')">Groups</x-ui.button>
                <x-ui.button icon="plug" :href="route('admin.directory.sources.index')">Sources and sign-in</x-ui.button>
            </div>
        </x-ui.hero>

        <section class="ds-stats">
            <x-ui.stat label="People" :value="$counts['users']" :hint="'active ('.$counts['users_inactive'].' suspended or disabled)'" icon="users" :href="route('admin.directory.users.index')" />
            <x-ui.stat label="Groups" :value="$counts['groups']" :hint="'in '.$counts['ous'].' unit(s)'" icon="users-round" :href="route('admin.directory.groups.index')" />
            <x-ui.stat label="Computers" :value="$counts['computers']" :hint="$counts['computers_linked'].' linked to an enrolled device'" icon="monitor" :href="route('admin.directory.computers.index')" />
            <x-ui.stat label="Local admin passwords" :value="$counts['laps']" hint="accounts with a managed password" icon="key-round" :href="route('admin.directory.laps.index')" />
            <x-ui.stat label="Temporary admin rights" :value="$counts['grants_active']" :hint="'active now, '.$counts['grants_pending'].' waiting for approval'" icon="clock" :href="route('admin.directory.access.index')" />
        </section>

        <div class="ds-grid-2">
            <x-ui.card title="Connected sources" icon="plug">
                <x-slot:actions><x-ui.button size="sm" :href="route('admin.directory.sources.index')">Sources and sign-in</x-ui.button></x-slot:actions>
                @forelse($sources as $s)
                    <div class="flex items-center justify-between gap-3 border-b py-2 text-sm" style="border-color: var(--ds-border)">
                        <span>{{ $s->name }} <span class="text-xs text-slate-500">({{ $s->connector === 'ldap' ? 'directory server' : 'single sign-on' }})</span></span>
                        <x-ui.badge tone="neutral" :label="\App\Models\ConnectorInstance::stateLabel($s->state)" />
                    </div>
                @empty
                    <x-ui.empty icon="plug" title="No sources connected" text="None. DMS works fully without them; people can be added by hand or imported from a CSV file.">
                        <x-ui.button size="sm" :href="route('admin.directory.sources.index')">Sources and sign-in</x-ui.button>
                    </x-ui.empty>
                @endforelse
            </x-ui.card>

            <x-ui.card title="My sign-in security" icon="shield-check">
                <p class="text-sm"><a href="{{ route('admin.account.keys') }}" class="underline">My sign-in security: security keys and recovery codes</a>. Add a passkey or hardware key for the console.</p>
            </x-ui.card>
        </div>
    </div>
</x-admin-layout>
