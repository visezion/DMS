<x-admin-layout title="Windows sign-in service" heading="Windows sign-in">
    <div class="space-y-5" data-logon-service>
        @include('admin.identity.logon.partials.subnav', ['title' => 'Windows sign-in service', 'description' => 'The built-in service and its health', 'icon' => 'server'])

        @include('partials.modern-desk.directory-kit')
        @include('partials.modern-desk.logon-service')

        <div class="space-y-5" data-dir-classic>
        <div class="grid gap-3 md:grid-cols-4">
            <x-ui.stat label="Service" icon="server" :value="$enabled ? 'Enabled' : 'Disabled'" :tone="$enabled ? null : 'warning'" />
            <x-ui.stat label="Version" icon="list-checks" :value="$svc?->version ?: '-'" />
            <x-ui.stat label="Last seen" icon="clock" :value="$svc?->last_seen_at ? $svc->last_seen_at->diffForHumans() : 'never'" :tone="$enabled && $stale ? 'warning' : null" />
            <x-ui.stat label="Token written" icon="key-round" :value="$svc?->token_rotated_at ? $svc->token_rotated_at->diffForHumans() : '-'" />
        </div>

        <x-ui.card title="Directory health" icon="activity" description="Reported by the service every minute. Passwords are never part of it.">
            @if ($health)
                <div class="grid gap-4 md:grid-cols-2">
                    <div>
                        <p class="ds-section-title">OpenLDAP</p>
                        <ul class="ds-list">@forelse ($health['ldap'] ?? [] as $h)<li data-health-ldap><span>{{ $h['host'] }}</span> <x-ui.badge :tone="! empty($h['ok']) ? 'success' : 'danger'" :label="! empty($h['ok']) ? 'Reachable' : 'Failed'" /> @if (isset($h['ms']))<span class="text-xs">{{ $h['ms'] }} ms</span>@endif</li>@empty<li>No report yet.</li>@endforelse</ul>
                    </div>
                    <div>
                        <p class="ds-section-title">Samba AD domain controllers</p>
                        <ul class="ds-list">@forelse ($health['dcs'] ?? [] as $h)<li data-health-dc><span>{{ $h['host'] }}</span> <x-ui.badge :tone="! empty($h['ok']) ? 'success' : 'danger'" :label="! empty($h['ok']) ? 'Reachable' : 'Failed'" /> @if (isset($h['ms']))<span class="text-xs">{{ $h['ms'] }} ms</span>@endif @if (array_key_exists('replication_ok', $h) && $h['replication_ok'] === false)<x-ui.badge tone="warning" label="Replication problem" />@endif</li>@empty<li>No report yet.</li>@endforelse</ul>
                    </div>
                </div>
                <p class="text-xs mt-2">Report from {{ $svc->health_at?->diffForHumans() }}.</p>
            @else
                <x-ui.empty icon="server" title="No health report yet" text="The service reports here once it is running and the settings are saved." />
            @endif
        </x-ui.card>

        <x-ui.card title="Join a computer to the domain" icon="monitor" description="The Organization sign-in tile only works on computers joined to the domain. Join an enrolled computer from here, or run the command on the computer." data-domain-join-card>
            @if ($canManage)
                <div class="space-y-2" data-remote-join>
                    <h3 class="text-sm font-semibold">From DMS, without going to the computer</h3>
                    @if ($joinUnavailable !== null)
                        <p class="text-sm" data-remote-join-unavailable><span>Not available:</span> <span>{{ $joinUnavailable }}</span></p>
                    @elseif ($joinDevices === [])
                        <p class="text-sm">Every enrolled computer is already joined to the domain.</p>
                    @else
                        <p class="text-xs">The domain controller prepares the join for the computer's name and DMS sends it encrypted to that computer only. The agent joins and restarts the computer about a minute later. No domain password reaches the computer. After the restart the computer must find the domain through its DNS servers.</p>
                        <form method="POST" action="{{ route('admin.identity.logon.service.join') }}" class="grid gap-3 sm:grid-cols-3 items-end" data-remote-join-form
                            onsubmit="return confirm('Join this computer to the domain? It restarts about a minute after it receives the job.');">
                            @csrf
                            <div class="ds-field">
                                <label for="join-device" class="ds-label">Computer</label>
                                <select id="join-device" name="device_id" class="ds-select" required>
                                    <option value="">Choose a computer</option>
                                    @foreach ($joinDevices as $joinDevice)
                                        <option value="{{ $joinDevice['id'] }}" translate="no" @disabled($joinDevice['refusal'] !== null) @selected(old('device_id') === $joinDevice['id'])>{{ $joinDevice['hostname'] }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="ds-field">
                                <label for="join-ou" class="ds-label">OU for a new computer account</label>
                                <select id="join-ou" name="ou" class="ds-select">
                                    <option value="">Default (Computers container)</option>
                                    @foreach ($joinOus as $joinOu)
                                        <option value="{{ $joinOu['dn'] }}" translate="no" @selected(old('ou') === $joinOu['dn'])>{{ str_repeat('- ', max(0, $joinOu['depth'] - 1)) }}{{ $joinOu['name'] }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div><x-ui.button type="submit" variant="primary" icon="building-2">Join to the domain</x-ui.button></div>
                        </form>
                        <p class="text-xs">A computer that already has an account in the domain keeps it, in its OU. A computer protected by DMS Freeze must be thawed first.</p>
                        @php($joinBlocked = collect($joinDevices)->whereNotNull('refusal')->values())
                        @if ($joinBlocked->isNotEmpty())
                            <details class="text-xs" data-remote-join-blocked>
                                <summary>Computers that cannot be joined from DMS now ({{ $joinBlocked->count() }})</summary>
                                <ul class="mt-1 space-y-1 pl-4 list-disc">
                                    @foreach ($joinBlocked as $blocked)
                                        <li><strong translate="no">{{ $blocked['hostname'] }}</strong>: <span>{{ $blocked['refusal'] }}</span></li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif
                    @endif
                </div>
            @endif
            <div class="space-y-2 @if ($canManage) mt-5 pt-4 border-t border-slate-200 @endif" data-manual-join>
                <h3 class="text-sm font-semibold">On the computer</h3>
                @if ($domainJoin)
                    @include('admin.identity.logon.partials.domain-join', ['domainJoin' => $domainJoin])
                @else
                    <p class="text-sm">Choose the Samba AD connection (with its realm) in the Windows sign-in settings, and the command appears here.</p>
                @endif
            </div>
        </x-ui.card>

        @if ($svc?->allow_legacy_unsealed)
            <x-ui.alert tone="warning" data-legacy-warning>
                <p><strong>Legacy unsealed delivery is on.</strong> A sign-in service that has not registered a key still receives the directory account passwords in clear text over this server's loopback address. Update the service, wait until it shows a registered key below, then switch this off.@if ($svc->legacy_last_served_at) <span>The unsealed form was last served</span> <span>{{ $svc->legacy_last_served_at->diffForHumans() }}</span>.@endif</p>
            </x-ui.alert>
        @endif

        @if ($canManage)
            <x-ui.card title="Service token" icon="key-round" description="The service on this server reads its local token from a file. The token is never shown.">
                <p class="text-sm">Token file: <code translate="no">{{ basename((string) $tokenFile) }}</code></p>
                <form method="POST" action="{{ route('admin.identity.logon.service.rotate') }}" class="mt-2">@csrf<input type="hidden" name="what" value="token"><x-ui.button type="submit" size="sm" :disabled="! $enabled">Create a new token</x-ui.button></form>
                <p class="text-xs mt-2">The running service picks up the new token by itself. The old token keeps working for <span>{{ $grace }}</span> minutes so nothing is interrupted.</p>
            </x-ui.card>

            <x-ui.card title="Sealed secret delivery" icon="shield-check" description="The directory account passwords reach the service encrypted to a key that only the service holds." data-sealed-card>
                @if ($svc?->key_id)
                    <p class="text-sm">Registered key fingerprint (SHA-256): <code data-key-fingerprint>{{ $keyFingerprint }}</code>
                        <x-ui.badge :tone="$svc->key_confirmed_at ? 'success' : 'warning'" :label="$svc->key_confirmed_at ? 'Fingerprint confirmed' : 'Not confirmed yet'" /></p>
                    <p class="text-xs mt-1"><span>Registered</span> <span>{{ $svc->key_registered_at?->diffForHumans() }}</span>. @if ($svc->sealed_last_served_at)<span>Sealed settings last delivered</span> <span>{{ $svc->sealed_last_served_at->diffForHumans() }}</span>. @endif @if ($svc->key_rotation_until?->isFuture())<span>A key rotation is waiting for the service until</span> <span>{{ $svc->key_rotation_until->format('H:i') }}</span>.@endif</p>
                    <p class="text-xs mt-1">Compare the fingerprint with the one in the service log on the server (line "Sealed delivery key"), then confirm it.</p>
                @else
                    <p class="text-sm">The service has not registered a key yet. It does this by itself the first time it starts with this version.</p>
                @endif
                <div class="flex flex-wrap gap-2 mt-3">
                    @if ($svc?->key_id && ! $svc->key_confirmed_at)
                        <form method="POST" action="{{ route('admin.identity.logon.service.key.confirm') }}">@csrf<x-ui.button type="submit" size="sm" variant="primary">Confirm fingerprint</x-ui.button></form>
                    @endif
                    <form method="POST" action="{{ route('admin.identity.logon.service.rotate') }}">@csrf<input type="hidden" name="what" value="key"><x-ui.button type="submit" size="sm" :disabled="! $enabled">Rotate the key</x-ui.button></form>
                    <form method="POST" action="{{ route('admin.identity.logon.service.rotate') }}">@csrf<input type="hidden" name="what" value="both"><x-ui.button type="submit" size="sm" :disabled="! $enabled">Rotate token and key</x-ui.button></form>
                    <form method="POST" action="{{ route('admin.identity.logon.service.revoke') }}" onsubmit="return confirm('Stop delivering settings to the sign-in service now?')">@csrf<x-ui.button type="submit" size="sm" variant="danger" :disabled="! $svc">Revoke delivery</x-ui.button></form>
                </div>
                @if ($svc)
                    <form method="POST" action="{{ route('admin.identity.logon.service.legacy') }}" class="mt-3 flex items-center gap-2" data-legacy-form>@csrf
                        <input type="hidden" name="allow" value="{{ $svc->allow_legacy_unsealed ? 0 : 1 }}">
                        <span class="text-sm">Allow legacy unsealed delivery: <strong>{{ $svc->allow_legacy_unsealed ? 'On' : 'Off' }}</strong></span>
                        <x-ui.button type="submit" size="sm">{{ $svc->allow_legacy_unsealed ? 'Switch off' : 'Switch on' }}</x-ui.button>
                    </form>
                    <p class="text-xs mt-1">On lets an old service that cannot register a key keep working; it then receives the passwords unsealed. New installs start with it off.</p>
                @endif
            </x-ui.card>

            <x-ui.card title="Package for computers" icon="upload" description="The Windows files (sign-in tile and service) that the agent installs. The fingerprint is computed here.">
                @if ($package)<p class="text-sm" data-active-package>Active: version <strong>{{ $package->version }}</strong>, {{ number_format($package->size_bytes / 1048576, 1) }} MB, SHA-256 <code class="break-all">{{ $package->sha256 }}</code></p>@else<x-ui.empty icon="upload" title="No package uploaded yet." />@endif
                <form method="POST" action="{{ route('admin.identity.logon.service.packages.store') }}" enctype="multipart/form-data" class="grid gap-3 md:grid-cols-3 mt-3">@csrf
                    <x-ui.field label="Package file (.zip or .msi)"><input class="ds-input" type="file" name="package" required></x-ui.field>
                    <x-ui.field label="Version"><input class="ds-input" name="version" required maxlength="64" placeholder="1.0.0"></x-ui.field>
                    <x-ui.field label="Signature (optional)"><input class="ds-input" name="signature" maxlength="4000"></x-ui.field>
                    <div class="md:col-span-3"><x-ui.button type="submit" variant="primary">Store package</x-ui.button></div>
                </form>
            </x-ui.card>

            <x-ui.card title="Send to computers" icon="play" description="Install, configure, remove or check the sign-in tile on chosen computers. Test on a lab computer first.">
                <form method="POST" action="{{ route('admin.identity.logon.service.deploy') }}" class="grid gap-3 md:grid-cols-2">@csrf
                    <x-ui.field label="Action">
                        <select class="ds-select" name="action">
                            <option value="configure">Configure (send settings)</option>
                            <option value="install">Install the package</option>
                            <option value="status">Report status now</option>
                            <option value="uninstall">Remove</option>
                        </select>
                    </x-ui.field>
                    <x-ui.field label="Address of this DMS server that computers use" help="Used for the service address and the package link."><input class="ds-input" name="public_base_url" value="{{ $publicBase }}"></x-ui.field>
                    <x-ui.field label="Computers"><select class="ds-select" name="device_ids[]" multiple size="8" required>@foreach ($devices as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select></x-ui.field>
                    <x-ui.field label="Reason (for Remove)"><input class="ds-input" name="reason" maxlength="200"></x-ui.field>
                    <div class="md:col-span-2"><x-ui.button type="submit" variant="primary">Queue</x-ui.button></div>
                </form>
            </x-ui.card>
        @endif
        </div>
    </div>
</x-admin-layout>
