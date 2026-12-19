<x-admin-layout title="Windows sign-in" heading="Windows sign-in">
    <div class="space-y-5" data-logon-settings>
        @include('admin.identity.logon.partials.subnav', ['title' => 'Windows sign-in', 'description' => 'Sign in to Windows with directory accounts'])

        @include('partials.modern-desk.directory-kit')
        @include('partials.modern-desk.logon-settings')

        <div class="space-y-5" data-dir-classic>
        @php
            $ldapChosen = ! empty($s['ldap_connector_id']);
            $sambaChosen = ! empty($s['samba_connector_id']);
            $heroTone = ! $serviceEnabled ? 'neutral' : (($ldapChosen && $sambaChosen) ? 'success' : 'warning');
        @endphp
        <x-ui.hero :tone="$heroTone" icon="key-round" title="Windows sign-in" text="People sign in to Windows with their directory account.">
            <div class="flex flex-wrap gap-2">
                <x-ui.badge :tone="$serviceEnabled ? 'success' : 'neutral'" :label="$serviceEnabled ? 'Enabled' : 'Disabled'" />
                <x-ui.badge :tone="$ldapChosen ? 'success' : 'warning'" :label="$ldapChosen ? 'OpenLDAP chosen' : 'OpenLDAP not chosen'" />
                <x-ui.badge :tone="$sambaChosen ? 'success' : 'warning'" :label="$sambaChosen ? 'Samba AD chosen' : 'Samba AD not chosen'" />
            </div>
        </x-ui.hero>

        <form method="POST" action="{{ route('admin.identity.logon.settings.update') }}" class="space-y-5">
            @csrf
            <x-ui.card title="Service" icon="server" description="The sign-in service is part of DMS and runs on this server. Turn it on when the connections below are ready.">
                <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="service_enabled" value="1" @checked($serviceEnabled) @disabled(! $canManage) class="mt-1"> Windows sign-in service: enabled</label>
                <div class="grid gap-3 md:grid-cols-2 mt-3">
                    <x-ui.field label="Service port" help="The HTTPS port computers use on this DMS server."><input class="ds-input" type="number" name="service_port" min="1024" max="65535" value="{{ old('service_port', $s['service_port']) }}" @disabled(! $canManage)></x-ui.field>
                </div>
            </x-ui.card>

            <x-ui.card title="Directory connections" icon="plug" description="Passwords of the service accounts are kept in Integrations, never here.">
                <div class="grid gap-3 md:grid-cols-2">
                    <x-ui.field label="OpenLDAP (where people sign in today)" help="Choose a directory server (LDAP) connection.">
                        <select class="ds-select" name="ldap_connector_id" @disabled(! $canManage)>
                            <option value="">Not chosen</option>
                            @foreach ($ldapInstances as $i)<option value="{{ $i->id }}" @selected(old('ldap_connector_id', $s['ldap_connector_id']) === $i->id) translate="no">{{ $i->name }} ({{ app(\App\Support\UiTextLocalizer::class)->translatePlain(\App\Models\ConnectorInstance::stateLabel($i->state), app()->getLocale())['text'] }})</option>@endforeach
                        </select>
                    </x-ui.field>
                    <x-ui.field label="Samba AD (what Windows signs in to)" help="Choose a Samba AD connection.">
                        <select class="ds-select" name="samba_connector_id" @disabled(! $canManage)>
                            <option value="">Not chosen</option>
                            @foreach ($sambaInstances as $i)<option value="{{ $i->id }}" @selected(old('samba_connector_id', $s['samba_connector_id']) === $i->id) translate="no">{{ $i->name }} ({{ app(\App\Support\UiTextLocalizer::class)->translatePlain(\App\Models\ConnectorInstance::stateLabel($i->state), app()->getLocale())['text'] }})</option>@endforeach
                        </select>
                    </x-ui.field>
                </div>
                @if ($canIntegrations)
                    <p class="mt-3 flex flex-wrap gap-2">
                        <x-ui.button size="sm" :href="route('admin.integrations.create', 'samba_ad')">Add a Samba AD connection</x-ui.button>
                        <x-ui.button size="sm" variant="ghost" :href="route('admin.integrations.index')">All integrations</x-ui.button>
                    </p>
                @endif
            </x-ui.card>

            <x-ui.card title="People and accounts" icon="users">
                <div class="grid gap-3 md:grid-cols-2">
                    <x-ui.field label="User name attribute" help="The OpenLDAP attribute people sign in with, usually uid."><input class="ds-input" name="username_attribute" required value="{{ old('username_attribute', $s['username_attribute']) }}" @disabled(! $canManage)></x-ui.field>
                    <x-ui.field label="Attribute map" help="One line per attribute: directory attribute = LDAP attribute, for example sAMAccountName=uid."><textarea class="ds-textarea font-mono" name="attribute_map" rows="5" @disabled(! $canManage)>{{ old('attribute_map', collect($s['attribute_map'])->map(fn ($v, $k) => $k.'='.$v)->implode("\n")) }}</textarea></x-ui.field>
                </div>
                <label class="flex items-start gap-2 text-sm mt-3"><input type="checkbox" name="auto_provisioning" value="1" @checked(old('auto_provisioning', $s['auto_provisioning'])) @disabled(! $canManage) class="mt-1"> Create the Samba AD account automatically on first sign-in (managed OU only)</label>
            </x-ui.card>

            <x-ui.card title="Limits and fallback" icon="shield-alert">
                <div class="grid gap-3 md:grid-cols-2 lg:grid-cols-4">
                    <x-ui.field label="Attempts per user per minute"><input class="ds-input" type="number" name="rate_limit_user_per_min" min="1" max="600" value="{{ old('rate_limit_user_per_min', $s['rate_limit_user_per_min']) }}" @disabled(! $canManage)></x-ui.field>
                    <x-ui.field label="Attempts per computer per minute"><input class="ds-input" type="number" name="rate_limit_device_per_min" min="1" max="6000" value="{{ old('rate_limit_device_per_min', $s['rate_limit_device_per_min']) }}" @disabled(! $canManage)></x-ui.field>
                    <x-ui.field label="Service timeout (ms)"><input class="ds-input" type="number" name="bridge_timeout_ms" min="500" max="30000" value="{{ old('bridge_timeout_ms', $s['bridge_timeout_ms']) }}" @disabled(! $canManage)></x-ui.field>
                    <x-ui.field label="If the service is unreachable" help="Deny (recommended): nobody signs in with this tile and the tile says the service is unavailable. Offline grace: only people DMS verified on this computer recently can still sign in. Native: legacy, insecure.">
                        <select class="ds-select" name="on_bridge_unavailable" data-availability @disabled(! $canManage)>
                            <option value="deny" @selected(old('on_bridge_unavailable', $s['on_bridge_unavailable']) === 'deny')>Deny (strict online, recommended)</option>
                            <option value="offline_grace" @selected(old('on_bridge_unavailable', $s['on_bridge_unavailable']) === 'offline_grace')>Offline grace (controlled offline)</option>
                            <option value="native" @selected(old('on_bridge_unavailable', $s['on_bridge_unavailable']) === 'native')>Native sign-in (insecure, legacy)</option>
                        </select>
                    </x-ui.field>
                </div>
                <div class="grid gap-3 md:grid-cols-2 mt-3">
                    <x-ui.field label="Offline grace (hours)" help="Only for Offline grace: how long after a successful DMS sign-in on this computer the same person may sign in without DMS. 1 to 720, default 24."><input class="ds-input" type="number" name="offline_grace_hours" min="1" max="720" value="{{ old('offline_grace_hours', $s['offline_grace_hours']) }}" @disabled(! $canManage)></x-ui.field>
                </div>
                <label class="flex items-start gap-2 text-sm mt-3"><input type="checkbox" name="confirm_insecure_native" value="1" @checked(old('confirm_insecure_native')) @disabled(! $canManage) class="mt-1"> <span><strong>Insecure: I understand the native fallback.</strong><br><span class="ds-help">Required to choose Native sign-in. When DMS cannot be reached, Windows then signs people in without any OpenLDAP check, using the older password copy in the domain or cached credentials. A person whose OpenLDAP password was changed or who was disabled can still sign in.</span></span></label>
                @error('confirm_insecure_native')<p class="text-sm text-red-600 mt-1">{{ $message }}</p>@enderror
                @if (($s['on_bridge_unavailable'] ?? '') === 'native')
                    <p class="mt-3 text-sm text-amber-700">This installation currently uses the insecure native fallback. Choose Deny or Offline grace and send the settings to the computers again.</p>
                @endif
                <p class="ds-help mt-3">Local accounts (.\name or COMPUTERNAME\name, for example the DMS-managed administrator) always sign in through Windows itself, in every mode. Windows can still accept cached domain logons through its own sign-in option unless "Organization sign-in only" hides it; the "Interactive logon: Number of previous logons to cache" Group Policy (CachedLogonsCount) controls that. Send the settings to the computers (Configure) after changing this.</p>
            </x-ui.card>

            <x-ui.card title="Sign-in screen and records" icon="monitor">
                <div class="grid gap-3 md:grid-cols-2">
                    <x-ui.field label="Tile label"><input class="ds-input" name="tile_label" required maxlength="60" value="{{ old('tile_label', $s['tile_label']) }}" @disabled(! $canManage)></x-ui.field>
                    <x-ui.field label="Help text under the tile (optional)"><input class="ds-input" name="tile_help" maxlength="300" value="{{ old('tile_help', $s['tile_help']) }}" @disabled(! $canManage)></x-ui.field>
                    <x-ui.field label="Keep sign-in records for (days)" help="Records contain user names, so they are deleted after this time."><input class="ds-input" type="number" name="event_retention_days" min="1" max="3650" value="{{ old('event_retention_days', $s['event_retention_days']) }}" @disabled(! $canManage)></x-ui.field>
                </div>
                <label class="flex items-start gap-2 text-sm mt-3"><input type="checkbox" name="university_only" value="1" @checked(old('university_only', $s['university_only'])) @disabled(! $canManage) class="mt-1"> <span><strong>Organization sign-in only</strong><br><span class="ds-help">Hide every other Windows sign-in option (password, PIN) on managed computers, so people can only sign in with the Organization sign-in tile. Local accounts can still sign in by typing .\name. Safe Mode and Remote Desktop are not affected. Send the settings to the computers again (Configure) after changing this.</span></span></label>
            </x-ui.card>

            @if ($canManage)
                <div><x-ui.button variant="primary" type="submit" icon="check">Save settings</x-ui.button></div>
            @endif
        </form>
        </div>
    </div>
</x-admin-layout>
