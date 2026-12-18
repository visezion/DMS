<x-admin-layout title="Domain connection" heading="Group Policy">
    <div class="space-y-5" data-gpo-setup>
        @include('admin.group-policy.partials.subnav', ['title' => 'Domain connection', 'description' => 'How DMS works in the Samba AD domain', 'icon' => 'network'])

        <div class="gl-net">
        @include('partials.modern-desk.gpo-setup')
        <div class="gl-net__main space-y-5">
        <div class="grid gap-3 md:grid-cols-4" data-gl-classic>
            <x-ui.stat label="samba-tool runs" :value="$channel === 'ssh' ? 'Over SSH' : 'On this server'" icon="terminal" />
            <x-ui.stat label="Changes" :value="$capability->available ? 'Possible' : 'Not yet'" :tone="$capability->available ? 'success' : 'warning'" :icon="$capability->available ? 'circle-check' : 'triangle-alert'" />
            <x-ui.stat label="Windows sign-in account" :value="$signinAccount !== '' ? 'Set' : 'Not set'" :tone="$signinAccount !== '' ? 'success' : 'warning'" icon="user-round" />
            <x-ui.stat label="Group Policy account" :value="$gpoAccount !== '' ? $gpoAccount : 'Not set'" :tone="$gpoAccount !== '' ? 'success' : 'warning'" icon="key-round" />
        </div>
        @if ($version)<p class="text-xs text-slate-500" data-gl-classic>samba-tool: {{ $version }}</p>@endif

        @if ($channel === 'ssh')
            <x-ui.card title="SSH host" icon="shield" description="DMS runs samba-tool on this Linux host with an SSH login you already have. Its host key is pinned, so DMS refuses any other machine at that address.">
                <p class="text-sm">Host: <code>{{ $sshHost }}</code>. Pinned key: @if ($pinned !== '')<code data-gpo-pinned>{{ $pinned }}</code>@else<strong>none yet</strong>@endif</p>
                @if ($canSetup)
                    @if ($presented)
                        <div class="mt-3 rounded border border-slate-200 p-3" data-gpo-presented>
                            <p class="text-sm">The host presents <code>{{ $presented }}</code>.</p>
                            <p class="text-xs text-slate-500">If you are on the network you trust, or can compare it with what the host's administrator gives you, trust it.</p>
                            <form method="POST" action="{{ route('admin.gpo.setup.trust') }}" class="mt-2">@csrf<input type="hidden" name="fingerprint" value="{{ $presented }}"><x-ui.button type="submit" variant="primary" icon="circle-check">Trust this host key</x-ui.button></form>
                        </div>
                    @else
                        <form method="POST" action="{{ route('admin.gpo.setup.host-key') }}" class="mt-3">@csrf<x-ui.button type="submit" icon="download">{{ $pinned === '' ? 'Read the host key' : 'Read the host key again' }}</x-ui.button></form>
                    @endif
                @endif
            </x-ui.card>
        @endif

        <x-ui.card title="Set up automatically" icon="settings" description="DMS creates its own accounts in the domain and gives them only the rights they need. Nobody has to log in to a domain controller.">
            @if ($log)
                <ol class="ds-timeline mb-4 text-sm" data-gpo-setup-log>
                    @foreach ($log as $s)
                        <x-ui.timeline-item :tone="$s['ok'] ? 'success' : 'danger'" data-setup-step="{{ $s['ok'] ? 'ok' : 'failed' }}">@if ($s['ok'])<x-ui.badge tone="success" label="Done" />@else<x-ui.badge tone="danger" label="Failed" />@endif <strong>{{ $s['step'] }}</strong>@if ($s['detail'] !== '') <span class="text-slate-600">{{ $s['detail'] }}</span>@endif</x-ui.timeline-item>
                    @endforeach
                </ol>
            @endif
            @if ($canSetup)
                <form method="POST" action="{{ route('admin.gpo.setup.run') }}" class="grid gap-3 md:grid-cols-2" autocomplete="off" data-gpo-setup-form data-gl-setup-form>@csrf
                    <x-ui.field label="Built-in domain Administrator" for="s-user" help="The domain's Administrator account."><input id="s-user" class="ds-input" name="admin_user" required maxlength="104" value="{{ old('admin_user', 'Administrator') }}"></x-ui.field>
                    <x-ui.field label="Password" for="s-pass" help="Kept (encrypted) only when Group Policy is ticked; never logged."><input id="s-pass" type="password" class="ds-input" name="admin_password" required autocomplete="new-password"></x-ui.field>
                    <div class="md:col-span-2 space-y-2 text-sm">
                        <label class="block"><input type="checkbox" role="switch" name="gpo" value="1" checked> <strong>Group Policy</strong>: DMS keeps this Administrator login (encrypted, never shown, every use audited) to create, link, change and delete Group Policy objects. Samba writes GPO files correctly only for the built-in Administrator, so no smaller account can do this.</label>
                        <label class="block pl-5"><input type="checkbox" role="switch" name="gpo_per_session" value="1" @checked(old('gpo_per_session'))> <strong>Do not store the password: unlock per session</strong>: <span>DMS keeps only the user name. Whoever makes Group Policy changes types the Administrator password on the Group Policy pages; it is kept in that person's session for a few minutes and never stored. Re-imaging PCs (domain rejoin) then does not work.</span></label>
                        <label class="block"><input type="checkbox" role="switch" name="signin" value="1" @checked($signinAccount === '')> <strong>Windows sign-in account</strong> (<code>{{ \App\Services\GroupPolicy\Setup\SambaSetupService::SIGNIN_ACCOUNT }}</code>): @if ($managedOu)<span>creates users and resets passwords only in this OU:</span> <code>{{ $managedOu }}</code>.@else<span>creates users and resets passwords only in the managed OU.</span>@endif @if ($signinAccount !== '')<span class="text-amber-700">One is already set; running this replaces it.</span>@endif</label>
                        <label class="block"><input type="checkbox" role="switch" name="lifecycle" value="1" @checked($syncAccount === '')> <strong>Account lifecycle account</strong> (<code>{{ \App\Services\GroupPolicy\Setup\SambaSetupService::SYNC_ACCOUNT }}</code>): <span>disables, enables and moves the accounts of people who lose or regain access in OpenLDAP, only in the managed OU, and keeps the members of the role-rule groups in OU=DMS Groups. It cannot set passwords.</span> @if ($syncAccount !== '')<span class="text-amber-700">One is already set; running this replaces it.</span>@endif</label>
                        <label class="block"><input type="checkbox" role="switch" name="password_policy" value="1" @checked($policyGroup === '')> <strong>Password policy for people who sign in with DMS</strong>: <span>a fine-grained password policy, for their group only, turns complexity, history and age off, so every password OpenLDAP accepts also works in Windows. Lockout stays on and the domain's own rules do not change.</span></label>
                        <label class="block"><input type="checkbox" role="switch" name="restore_password_rules" value="1"> <strong>Restore the domain's default password rules</strong>: <span>older DMS versions turned complexity, history and age off for the whole domain. This turns them back on (complexity, history 24, minimum length 7, minimum age 1 day). Set up the password policy above first, or Organization sign-in can refuse passwords.</span></label>
                    </div>
                    <div class="md:col-span-2"><x-ui.button type="submit" variant="primary" icon="settings">Set up</x-ui.button> <span class="text-xs text-slate-500">Running it again repairs the rights and replaces the account passwords.</span></div>
                </form>
            @else
                <p class="text-sm text-slate-500">Needs the Group Policy manage and settings manage permissions.</p>
            @endif
        </x-ui.card>

        @if ($gpoAccount !== '')
            <x-ui.card class="border-rose-300 dark:border-rose-400/30" title="Administrator password" icon="key-round" data-gpo-password-mode="{{ $perSession ? 'per_session' : 'stored' }}">
                @if ($perSession)
                    <p class="text-sm">Not stored. Group Policy changes are unlocked with the password per session, for {{ $unlockMinutes }} minutes at a time.</p>
                @else
                    <p class="text-sm">Stored encrypted for Group Policy changes. To keep it out of the database, remove it and unlock per session instead.</p>
                    @if ($canSetup)
                        <form method="POST" action="{{ route('admin.gpo.setup.forget') }}" class="mt-2 flex flex-wrap items-end gap-2" data-gpo-forget>
                            @csrf
                            <x-ui.field label="Type FORGET to confirm"><input class="ds-input" name="confirm" required maxlength="10" autocomplete="off"></x-ui.field>
                            <x-ui.button type="submit" variant="danger" icon="trash-2">Remove the stored password</x-ui.button>
                        </form>
                    @endif
                @endif
            </x-ui.card>
        @endif

        @if ($integrationUrl)
            <p class="text-sm">Domain controllers, realm, the SSH login and the other connection settings are in the <a class="underline" href="{{ $integrationUrl }}">Samba AD connection</a>.</p>
        @endif
        </div>
        </div>
    </div>
</x-admin-layout>
