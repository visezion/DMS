<x-network.page title="Network settings" description="SNMP, vendors and integrations" help="SNMP credentials, the vendor list and optional integrations.">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h3 class="font-semibold text-slate-900">SNMP credentials</h3>
        <p class="text-sm text-slate-600">Read-only access to switches. They are stored encrypted, sent only to the computer that reads the switch, and never shown again. Use SNMPv3 where the switch supports it: v2c sends its community in clear text on your network.</p>
        @foreach ($credentials as $c)
            <div class="mt-2 flex items-center justify-between text-sm"><span>{{ $c->name }} ({{ $c->version }})</span>
                @if ($can['manage'])<form method="post" action="{{ route('admin.network.credentials.delete', ['credentialId' => $c->id]) }}" onsubmit="return confirm('Remove this SNMP credential?');">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Remove</button></form>@endif</div>
        @endforeach
        @if ($can['manage'])
            <form method="post" action="{{ route('admin.network.credentials.store') }}" class="mt-3 grid gap-2 sm:grid-cols-3" data-credential-form>@csrf
                <label class="text-xs">Name<input name="name" required class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                <label class="text-xs">Version<select name="version" class="mt-1 w-full rounded border-slate-300 text-sm"><option value="v3">SNMPv3 (authentication and encryption)</option><option value="v2c">SNMPv2c (community)</option></select></label>
                <label class="text-xs">Community (v2c)<input name="community" autocomplete="off" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                <label class="text-xs">User (v3)<input name="user" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                <label class="text-xs">Authentication<select name="auth_protocol" class="mt-1 w-full rounded border-slate-300 text-sm"><option>sha256</option><option>sha512</option><option>sha384</option><option>sha1</option></select></label>
                <label class="text-xs">Authentication passphrase (8+)<input name="auth_secret" type="password" autocomplete="new-password" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                <label class="text-xs">Encryption<select name="priv_protocol" class="mt-1 w-full rounded border-slate-300 text-sm"><option>aes128</option><option>aes192</option><option>aes256</option></select></label>
                <label class="text-xs">Encryption passphrase (8+)<input name="priv_secret" type="password" autocomplete="new-password" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                <label class="text-xs">Context (optional)<input name="context" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                <div class="sm:col-span-3"><button class="pr-btn pr-btn-primary pr-btn-sm" type="submit">Save credentials</button></div>
            </form>
        @endif
    </section>
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h3 class="font-semibold text-slate-900">Vendor names (MAC address list)</h3>
        <p class="text-sm text-slate-600">{{ $ouiCount > 0 ? $ouiCount.' vendors loaded.' : 'No list loaded: vendors show as unknown.' }} DMS does not include the IEEE list. Download <code>oui.csv</code> from standards-oui.ieee.org (free) and upload it here.</p>
        @if ($can['manage'])
            <form method="post" action="{{ route('admin.network.oui.import') }}" enctype="multipart/form-data" class="mt-3 flex gap-2">@csrf
                <input type="file" name="oui_file" required class="text-sm"><button class="pr-btn pr-btn-primary pr-btn-sm" type="submit">Import</button>
            </form>
        @endif
    </section>
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h3 class="font-semibold text-slate-900">Integrations</h3>
        <p class="text-sm text-slate-600">Optional. Set them up under <a class="underline" href="{{ route('admin.integrations.index') }}">Settings &gt; Integrations</a>. NetBox can exchange subnets and addresses; LibreNMS and Zabbix are read only.</p>
        @foreach ($integrations as $i)
            <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-sm"><span>{{ $i->name }} ({{ $i->connector }}) &middot; {{ $i->enabled ? 'on' : 'off' }}</span>
                @if ($i->connector === 'netbox' && $i->enabled && $can['manage'])<form method="post" action="{{ route('admin.network.netbox.sync') }}">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Sync with NetBox now</button></form>@endif
                @if (in_array($i->connector, ['librenms', 'zabbix'], true) && $i->enabled)<a class="underline" href="{{ route('admin.network.settings', ['status' => $i->id]) }}">Show device status</a>@endif</div>
        @endforeach
        @if ($shown && $monitoring !== [])
            <table class="mt-3 w-full text-left text-sm" data-monitoring><thead class="text-xs uppercase text-slate-500"><tr><th>Name</th><th>Address</th><th>Status</th></tr></thead>
                <tbody>@foreach ($monitoring as $m)<tr class="border-t border-slate-100"><td class="py-1">{{ $m['name'] }}</td><td class="font-mono">{{ $m['ip'] }}</td><td>{{ $m['status'] }}</td></tr>@endforeach</tbody></table>
        @endif
    </section>
</x-network.page>
