@php
    $newKey = session('setup_public_key');
    $made = session('setup_script');
@endphp
<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-server-setup>
    <h3 class="font-semibold text-slate-900">Prepare a new print server</h3>
    <p class="mt-1 text-sm text-slate-600">Start from an Ubuntu 22.04 or 24.04 server that you joined to your domain. DMS makes a key so it can manage queues, and a script that you run once on the server. First add the server above ("Add a CUPS server"), then follow the three steps here.</p>
    <details class="mt-2 text-sm text-slate-600" data-server-setup-tls>
        <summary class="cursor-pointer font-medium">About encryption (ipps)</summary>
        <p class="mt-2">DMS cannot issue a certificate for another server: its internal CA only issues the DMS server certificate. CUPS creates its own self-signed certificate, so ipps:// works only on PCs that trust that certificate. Plain ipp:// on your LAN is not encrypted. You choose per print server with the "Use encrypted IPP (ipps)" setting of the connector (it is on by default); leave it on only when your PCs trust the CUPS certificate. The script prints the CUPS certificate at its end: paste it into "CA certificate" of the print server, or install it on the PCs. Otherwise printing over ipps fails; turn "Use encrypted IPP (ipps)" off for a first test on a trusted LAN.</p>
    </details>
    @if (! $can['integrations'])
        <p class="mt-3 text-sm text-slate-600">You need the integrations permission to prepare a print server.</p>
    @elseif ($servers->isEmpty())
        <p class="mt-3 text-sm text-slate-600">No print server yet. Add one above first.</p>
    @else
        @foreach ($servers as $s)
            @php
                $id = $s['instance']->id;
                $cfg = (array) ($s['instance']->config ?? []);
                $hasKey = (bool) $s['has_key'];
                $keyHere = ($newKey['server'] ?? null) === (string) $id ? $newKey['key'] : null;
                $scriptHere = ($made['server'] ?? null) === (string) $id ? $made : null;
            @endphp
            <div class="mt-4 rounded-xl border border-slate-200 p-4" id="setup-{{ $id }}" data-setup-server="{{ $id }}">
                <h4 class="font-medium text-slate-900" @if (! \App\Services\Printing\PrintStatusText::isDefaultServerName($s['instance']->name)) translate="no" @endif>{{ \App\Services\Printing\PrintStatusText::serverName($s['instance']->name) }} @if (trim((string) data_get($s['instance']->config, 'host')) !== '')<span class="font-normal text-slate-600" translate="no">({{ data_get($s['instance']->config, 'host') }})</span>@endif</h4>
                <ol class="mt-2 space-y-4 text-sm">
                    <li>
                        <p class="font-medium">1. Make the DMS key</p>
                        <p class="text-xs text-slate-600">The private key is stored encrypted in this connector and is never shown. DMS shows only the public key.@if ($hasKey) A key already exists for this server.@endif</p>
                        <form method="post" action="{{ route('admin.printing.servers.setup.key', ['serverId' => $id]) }}" class="mt-2 grid gap-2 sm:grid-cols-4" data-setup-key-form>@csrf
                            <label class="text-xs">SSH user on the server<input name="ssh_user" value="{{ old('ssh_user', $cfg['ssh_user'] ?? 'dms-print') }}" required maxlength="32" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                            <label class="text-xs">Your admin password<input type="password" name="admin_password" required autocomplete="current-password" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                            @if ($hasKey)<label class="flex items-end gap-2 text-xs"><input type="checkbox" name="replace" value="1"> Replace the existing key</label>@endif
                            <div class="flex items-end"><x-ui.button size="sm" type="submit" icon="key-round">Make the key</x-ui.button></div>
                        </form>
                        @if ($keyHere)
                            <div class="mt-2" data-public-key>
                                <p class="text-xs font-medium">Public key (safe to share)</p>
                                <textarea readonly rows="2" class="mt-1 w-full rounded border-slate-300 font-mono text-xs" id="pubkey-{{ $id }}">{{ $keyHere }}</textarea>
                                <button type="button" class="ds-btn ds-btn--secondary ds-btn--sm mt-1" data-copy="pubkey-{{ $id }}">Copy</button>
                            </div>
                        @endif
                    </li>
                    <li>
                        <p class="font-medium">2. Get the script and run it on the server</p>
                        <form method="post" action="{{ route('admin.printing.servers.setup.script', ['serverId' => $id]) }}" class="mt-2 grid gap-2 sm:grid-cols-4" data-setup-script-form>@csrf
                            <label class="text-xs">SSH user<input name="ssh_user" value="{{ old('ssh_user', $cfg['ssh_user'] ?? 'dms-print') }}" required maxlength="32" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                            <label class="text-xs">PCs may print from this subnet<input name="subnet" value="{{ old('subnet') }}" required maxlength="20" placeholder="192.168.10.0/24" class="mt-1 w-full rounded border-slate-300 text-sm"><span class="mt-1 block text-slate-500">The network your PCs are in.</span></label>
                            <label class="text-xs">DMS server address (for the connection test and SSH)<input name="dms_host" value="{{ old('dms_host') }}" maxlength="15" placeholder="192.168.1.5" class="mt-1 w-full rounded border-slate-300 text-sm"><span class="mt-1 block text-slate-500">Leave empty only if the DMS server is inside the subnet. Otherwise the connection test fails after setup.</span></label>
                            <label class="flex items-end gap-2 text-xs"><input type="checkbox" name="samba" value="1" @checked(old('samba'))> Also share the queues with Samba (SMB printers)</label>
                            <div class="flex items-end"><x-ui.button size="sm" type="submit" icon="scroll-text">Show the script</x-ui.button></div>
                        </form>
                        @if ($scriptHere)
                            <div class="mt-2" data-setup-script>
                                <p class="text-xs text-slate-600">Save it on the server (for example prepare-print-server.sh), read it, then run: sudo bash prepare-print-server.sh. It changes the CUPS settings so queues are shared only to the subnet you typed, with no remote administration. It does not open anything else.</p>
                                <textarea readonly rows="14" class="mt-1 w-full rounded border-slate-300 font-mono text-xs" id="script-{{ $id }}">{{ $scriptHere['script'] }}</textarea>
                                <button type="button" class="ds-btn ds-btn--secondary ds-btn--sm mt-1" data-copy="script-{{ $id }}">Copy the script</button>
                            </div>
                        @endif
                    </li>
                    <li>
                        <p class="font-medium">3. Pin the server's host key</p>
                        <p class="text-xs text-slate-600">The script ends by printing a fingerprint (SHA256:...). Paste it here so DMS only talks to that server.@if (! empty($cfg['ssh_host_key_sha256'])) A fingerprint is already pinned.@endif</p>
                        <form method="post" action="{{ route('admin.printing.servers.setup.fingerprint', ['serverId' => $id]) }}" class="mt-2 flex flex-wrap items-end gap-2" data-setup-fingerprint-form>@csrf
                            <label class="block w-full min-w-0 text-xs sm:w-auto"><span class="block">Host key fingerprint</span><input name="fingerprint" required maxlength="100" placeholder="SHA256:..." class="mt-1 w-full min-w-0 break-all rounded border-slate-300 font-mono text-sm sm:w-96"></label>
                            <x-ui.button size="sm" type="submit">Pin it</x-ui.button>
                        </form>
                    </li>
                </ol>
            </div>
        @endforeach
        <script>
            document.querySelectorAll('[data-copy]').forEach(function (b) {
                b.addEventListener('click', function () {
                    var el = document.getElementById(b.getAttribute('data-copy'));
                    if (!el) { return; }
                    el.select();
                    if (navigator.clipboard) { navigator.clipboard.writeText(el.value); } else { document.execCommand('copy'); }
                });
            });
        </script>
    @endif
</section>
