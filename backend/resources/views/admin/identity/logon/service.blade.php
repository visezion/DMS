<x-admin-layout title="Windows sign-in service" heading="Windows sign-in">
    <div class="space-y-5" data-logon-service>
        @include('admin.identity.logon.partials.subnav', ['title' => 'Windows sign-in service', 'description' => 'The built-in service and its health', 'icon' => 'server'])

        <div class="grid gap-3 md:grid-cols-4">
            <x-ui.stat label="Service" :value="$enabled ? 'Enabled' : 'Disabled'" :tone="$enabled ? null : 'warning'" />
            <x-ui.stat label="Version" :value="$svc?->version ?: '-'" />
            <x-ui.stat label="Last seen" :value="$svc?->last_seen_at ? $svc->last_seen_at->diffForHumans() : 'never'" :tone="$enabled && $stale ? 'warning' : null" />
            <x-ui.stat label="Token written" :value="$svc?->token_rotated_at ? $svc->token_rotated_at->diffForHumans() : '-'" />
        </div>

        <x-ui.card title="Directory health" description="Reported by the service every minute. Passwords are never part of it.">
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

        <x-ui.card title="Join a computer to the domain" icon="monitor" description="The University sign-in tile only works on computers joined to the domain. This command is built from the Samba AD settings." data-domain-join-card>
            @if ($domainJoin)
                @include('admin.identity.logon.partials.domain-join', ['domainJoin' => $domainJoin])
            @else
                <p class="text-sm">Choose the Samba AD connection (with its realm) in the Windows sign-in settings, and the command appears here.</p>
            @endif
        </x-ui.card>

        @if ($canManage)
            <x-ui.card title="Service token" description="The service on this server reads its local token from a file. The token is never shown.">
                <p class="text-sm">Token file: <code>{{ $tokenFile }}</code></p>
                <form method="POST" action="{{ route('admin.identity.logon.service.rotate') }}" class="mt-2">@csrf<x-ui.button type="submit" size="sm" :disabled="! $enabled">Create a new token</x-ui.button></form>
            </x-ui.card>

            <x-ui.card title="Package for computers" description="The Windows files (sign-in tile and service) that the agent installs. The fingerprint is computed here.">
                @if ($package)<p class="text-sm" data-active-package>Active: version <strong>{{ $package->version }}</strong>, {{ number_format($package->size_bytes / 1048576, 1) }} MB, SHA-256 <code class="break-all">{{ $package->sha256 }}</code></p>@else<p class="text-sm">No package uploaded yet.</p>@endif
                <form method="POST" action="{{ route('admin.identity.logon.service.packages.store') }}" enctype="multipart/form-data" class="grid gap-3 md:grid-cols-3 mt-3">@csrf
                    <x-ui.field label="Package file (.zip or .msi)"><input class="ds-input" type="file" name="package" required></x-ui.field>
                    <x-ui.field label="Version"><input class="ds-input" name="version" required maxlength="64" placeholder="1.0.0"></x-ui.field>
                    <x-ui.field label="Signature (optional)"><input class="ds-input" name="signature" maxlength="4000"></x-ui.field>
                    <div class="md:col-span-3"><x-ui.button type="submit" variant="primary">Store package</x-ui.button></div>
                </form>
            </x-ui.card>

            <x-ui.card title="Send to computers" description="Install, configure, remove or check the sign-in tile on chosen computers. Test on a lab computer first.">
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
</x-admin-layout>
