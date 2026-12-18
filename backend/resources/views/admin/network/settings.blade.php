<x-network.page title="Network settings" description="SNMP, vendors and integrations" help="SNMP credentials, the vendor list and optional integrations.">
    <div class="nts-split" style="display:contents">
    @include('partials.modern-desk.network-settings')
    <div class="nts-panes space-y-5" style="display:contents">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm nts-pane" data-net-sheet data-nts-pane="snmp">
        <h3 class="font-semibold text-slate-900">SNMP credentials</h3>
        <p class="text-sm text-slate-600">Read-only access to switches. They are stored encrypted, sent only to the computer that reads the switch, and never shown again. Use SNMPv3 where the switch supports it: v2c sends its community in clear text on your network.</p>
        @foreach ($credentials as $c)
            <div class="mt-2 flex items-center justify-between text-sm nts-row"><span>{{ $c->name }} ({{ $c->version }})</span>
                @if ($can['manage'])<form method="post" action="{{ route('admin.network.credentials.delete', ['credentialId' => $c->id]) }}" onsubmit="return confirm('Remove this SNMP credential?');">@csrf<x-ui.button type="submit" size="sm">Remove</x-ui.button></form>@endif</div>
        @endforeach
        @if ($can['manage'])
            <form method="post" action="{{ route('admin.network.credentials.store') }}" class="mt-3 grid gap-3 sm:grid-cols-3" data-credential-form>@csrf
                <div class="ds-field"><label class="ds-label">Name</label><input name="name" required value="{{ old('name') }}" class="ds-input @error('name') is-invalid @enderror"><x-ui.field-error name="name" /></div>
                <div class="ds-field"><label class="ds-label">Version</label><select name="version" class="ds-select"><option value="v3">SNMPv3 (authentication and encryption)</option><option value="v2c">SNMPv2c (community)</option></select></div>
                <div class="ds-field"><label class="ds-label">Community (v2c)</label><input name="community" autocomplete="off" class="ds-input @error('community') is-invalid @enderror"><x-ui.field-error name="community" /></div>
                <div class="ds-field"><label class="ds-label">User (v3)</label><input name="user" value="{{ old('user') }}" class="ds-input @error('user') is-invalid @enderror"><x-ui.field-error name="user" /></div>
                <div class="ds-field"><label class="ds-label">Authentication</label><select name="auth_protocol" class="ds-select"><option value="sha256">sha256</option><option value="sha512">sha512</option><option value="sha384">sha384</option><option value="sha1">sha1</option></select></div>
                <div class="ds-field"><label class="ds-label">Authentication passphrase (8+)</label><input name="auth_secret" type="password" autocomplete="new-password" class="ds-input @error('auth_secret') is-invalid @enderror"><x-ui.field-error name="auth_secret" /></div>
                <div class="ds-field"><label class="ds-label">Encryption</label><select name="priv_protocol" class="ds-select"><option value="aes128">aes128</option><option value="aes192">aes192</option><option value="aes256">aes256</option></select></div>
                <div class="ds-field"><label class="ds-label">Encryption passphrase (8+)</label><input name="priv_secret" type="password" autocomplete="new-password" class="ds-input @error('priv_secret') is-invalid @enderror"><x-ui.field-error name="priv_secret" /></div>
                <div class="ds-field"><label class="ds-label">Context (optional)</label><input name="context" value="{{ old('context') }}" class="ds-input"></div>
                <div class="sm:col-span-3"><x-ui.button type="submit" variant="primary" size="sm">Save credentials</x-ui.button></div>
            </form>
        @endif
    </section>
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm nts-pane" data-net-sheet data-nts-pane="oui">
        <h3 class="font-semibold text-slate-900">Vendor names (MAC address list)</h3>
        <p class="text-sm text-slate-600">{{ $ouiCount > 0 ? $ouiCount.' vendors loaded.' : 'No list loaded: vendors show as unknown.' }} DMS does not include the IEEE list. Download <code>oui.csv</code> from standards-oui.ieee.org (free) and upload it here.</p>
        @if ($can['manage'])
            <form method="post" action="{{ route('admin.network.oui.import') }}" enctype="multipart/form-data" class="mt-3 flex flex-wrap items-center gap-2">@csrf
                <input type="file" name="oui_file" required class="ds-input" aria-label="oui.csv"><x-ui.button type="submit" variant="primary" size="sm">Import</x-ui.button>
            </form>
        @endif
    </section>
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm nts-pane" data-net-sheet data-nts-pane="integrations">
        <h3 class="font-semibold text-slate-900">Integrations</h3>
        <p class="text-sm text-slate-600">Optional. Set them up under <a class="underline" href="{{ route('admin.integrations.index') }}">Settings &gt; Integrations</a>. NetBox can exchange subnets and addresses; LibreNMS and Zabbix are read only.</p>
        @foreach ($integrations as $i)
            <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-sm nts-row"><span>{{ $i->name }} ({{ $i->connector }}) &middot; {{ $i->enabled ? 'on' : 'off' }}</span>
                @if ($i->connector === 'netbox' && $i->enabled && $can['manage'])<form method="post" action="{{ route('admin.network.netbox.sync') }}">@csrf<x-ui.button type="submit" size="sm">Sync with NetBox now</x-ui.button></form>@endif
                @if (in_array($i->connector, ['librenms', 'zabbix'], true) && $i->enabled)<a class="underline" href="{{ route('admin.network.settings', ['status' => $i->id]) }}">Show device status</a>@endif</div>
        @endforeach
        @if ($shown && $monitoring !== [])
            <table class="mt-3 w-full text-left text-sm" data-monitoring><thead class="text-xs uppercase text-slate-500"><tr><th>Name</th><th>Address</th><th>Status</th></tr></thead>
                <tbody>@foreach ($monitoring as $m)<tr class="border-t border-slate-100"><td class="py-1">{{ $m['name'] }}</td><td class="font-mono">{{ $m['ip'] }}</td><td>{{ $m['status'] }}</td></tr>@endforeach</tbody></table>
        @endif
    </section>
    </div>
    </div>
</x-network.page>
