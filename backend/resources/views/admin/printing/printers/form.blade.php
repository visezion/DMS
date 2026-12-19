@php
    $editing = $printer->exists;
    $v = fn (string $k, $default = '') => old($k, $printer->{$k} ?? $default);
    $kind = $v('kind', 'ipp');
    $bc = fn (string $k): string => $errors->has($k) ? 'border-rose-500' : 'border-slate-300';
@endphp
<x-printing.page :title="$editing ? 'Edit printer' : 'Add a printer'" description="Give the printer a name and tell DMS where it is.">
    <section class="ds-card p-5">
        <form method="post" action="{{ $editing ? route('admin.printing.printers.update', ['printerId' => $printer->id]) : route('admin.printing.printers.store') }}" class="grid gap-3 sm:grid-cols-2" data-printer-form>@csrf
            @include('partials.modern-desk.printing-printer-form')
            <label class="text-xs">Name (also the printer name on the PC)<input name="name" value="{{ $v('name') }}" required maxlength="64" class="mt-1 w-full rounded {{ $bc('name') }} text-sm"><x-printing.field-error name="name" /></label>
            <label class="text-xs" data-pk-kind-field>Kind
                <select name="kind" class="mt-1 w-full rounded border-slate-300 text-sm" data-kind>
                    <option value="ipp" @selected($kind === 'ipp')>IPP (CUPS queue or network printer)</option>
                    <option value="smb" @selected($kind === 'smb')>Shared on a Samba or Windows print server (SMB)</option>
                    <option value="tcpip" @selected($kind === 'tcpip')>Direct TCP/IP printer</option>
                </select>
            </label>
            <fieldset class="sm:col-span-2 grid gap-3 sm:grid-cols-2 rounded-lg border border-slate-200 p-3" data-kind-section="ipp">
                <legend class="px-1 text-xs font-semibold">IPP printer</legend>
                <p class="sm:col-span-2 text-xs text-slate-600" data-kind-help="ipp">Recommended. The PC adds the printer by its network address and needs no driver file: Windows uses its built-in IPP driver. Choose your CUPS print server and the queue name, or type the IPP address. If you choose a CUPS server, its address is used and the IPP address below is ignored.</p>
                @if ($cupsServers->isEmpty())
                    <p class="sm:col-span-2 text-xs text-amber-800" data-empty-cups>There is no CUPS print server yet, so type the IPP address. To print through CUPS, add a print server first. <a class="underline" href="{{ route('admin.printing.servers') }}">Go to Print servers</a></p>
                @endif
                <label class="text-xs">CUPS print server (optional)
                    <select name="connector_instance_id" class="mt-1 w-full rounded {{ $bc('connector_instance_id') }} text-sm" @if ($kind !== 'ipp') disabled @endif>
                        <option value="">None: type the IPP address</option>
                        @foreach ($cupsServers as $s)<option value="{{ $s->id }}" translate="no" @selected($v('connector_instance_id') === $s->id)>{{ \App\Services\Printing\PrintStatusText::serverChoice($s->name, data_get($s->config, 'host')) }}</option>@endforeach
                    </select><x-printing.field-error name="connector_instance_id" /></label>
                <label class="text-xs">Queue name<input name="queue_name" value="{{ $kind === 'ipp' ? $v('queue_name') : '' }}" maxlength="80" list="queue-names-list" autocomplete="off" class="mt-1 w-full rounded {{ $bc('queue_name') }} text-sm" @if ($kind !== 'ipp') disabled @endif>
                    <span class="mt-1 block text-slate-500">The name of the queue on the CUPS server, for example lab1. Only used when a CUPS print server is chosen.</span><x-printing.field-error name="queue_name" /></label>
                <label class="text-xs sm:col-span-2">IPP address (when no CUPS server is chosen)<input name="ipp_url" value="{{ $v('ipp_url') }}" placeholder="ipps://print.example.org:631/printers/lab1" class="mt-1 w-full rounded {{ $bc('ipp_url') }} text-sm" @if ($kind !== 'ipp') disabled @endif><span class="mt-1 block text-slate-500">You can also paste an http:// or https:// address, for example http://print.example.org:631/printers/lab1. DMS turns http:// into ipp:// and https:// into ipps:// when it saves the printer.</span><x-printing.field-error name="ipp_url" /></label>
            </fieldset>
            <fieldset class="sm:col-span-2 grid gap-3 sm:grid-cols-2 rounded-lg border border-slate-200 p-3" data-kind-section="smb">
                <legend class="px-1 text-xs font-semibold">Shared printer</legend>
                <p class="sm:col-span-2 text-xs text-slate-600" data-kind-help="smb">The PC connects to the printer shared on the print server. The printer appears at the next sign-in of the user, not at once. Use the share name that the print server publishes.</p>
                @if ($smbServers->isEmpty())
                    <p class="sm:col-span-2 text-xs text-amber-800" data-empty-smb>There is no Samba or Windows print server yet, so a shared printer cannot be saved. Add a print server first, or choose another kind. <a class="underline" href="{{ route('admin.printing.servers') }}">Go to Print servers</a></p>
                @endif
                <label class="text-xs">Print server
                    <select name="connector_instance_id" class="mt-1 w-full rounded {{ $bc('connector_instance_id') }} text-sm" @if ($kind !== 'smb') disabled @endif>
                        <option value="">Choose...</option>
                        @foreach ($smbServers as $s)<option value="{{ $s->id }}" translate="no" @selected($v('connector_instance_id') === $s->id)>{{ \App\Services\Printing\PrintStatusText::serverChoice($s->name, data_get($s->config, 'host')) }}</option>@endforeach
                    </select><x-printing.field-error name="connector_instance_id" /></label>
                <label class="text-xs">Share name<input name="queue_name" value="{{ $kind === 'smb' ? $v('queue_name') : '' }}" maxlength="80" list="queue-names-list" autocomplete="off" class="mt-1 w-full rounded {{ $bc('queue_name') }} text-sm" @if ($kind !== 'smb') disabled @endif>
                    <span class="mt-1 block text-slate-500">The name the print server shares the printer as (the part after the server name in the shared address).</span><x-printing.field-error name="queue_name" /></label>
            </fieldset>
            <fieldset class="sm:col-span-2 grid gap-3 sm:grid-cols-4 rounded-lg border border-slate-200 p-3" data-kind-section="tcpip">
                <legend class="px-1 text-xs font-semibold">Direct TCP/IP printer</legend>
                <p class="sm:col-span-4 text-xs text-slate-600" data-kind-help="tcpip">The PC talks to the printer itself (port 9100 for raw). It needs a driver that is already installed on the PC, or a driver package chosen below. DMS never installs a driver from a file on its own.</p>
                <label class="text-xs">Host name or IPv4 address<input name="host" value="{{ $v('host') }}" maxlength="253" class="mt-1 w-full rounded {{ $bc('host') }} text-sm" @if ($kind !== 'tcpip') disabled @endif><x-printing.field-error name="host" /></label>
                <label class="text-xs">Port<input name="port" value="{{ $v('port', 9100) }}" inputmode="numeric" class="mt-1 w-full rounded {{ $bc('port') }} text-sm" @if ($kind !== 'tcpip') disabled @endif><x-printing.field-error name="port" /></label>
                <label class="text-xs">Protocol
                    <select name="protocol" class="mt-1 w-full rounded {{ $bc('protocol') }} text-sm" @if ($kind !== 'tcpip') disabled @endif>
                        <option value="raw" @selected($v('protocol', 'raw') === 'raw')>Raw</option>
                        <option value="lpr" @selected($v('protocol', 'raw') === 'lpr')>LPR</option>
                    </select><x-printing.field-error name="protocol" /></label>
                <label class="text-xs">LPR queue (LPR only)<input name="lpr_queue" value="{{ $v('lpr_queue') }}" maxlength="80" class="mt-1 w-full rounded {{ $bc('lpr_queue') }} text-sm" @if ($kind !== 'tcpip') disabled @endif><x-printing.field-error name="lpr_queue" /></label>
            </fieldset>
            <div class="sm:col-span-2 grid gap-3 sm:grid-cols-2" data-driver-fields data-kind-only="tcpip smb">
                <label class="text-xs">Driver name (must already be installed on the PC)<input name="driver_name" value="{{ $v('driver_name') }}" maxlength="200" class="mt-1 w-full rounded {{ $bc('driver_name') }} text-sm"><span class="mt-1 block text-slate-500" data-driver-hint>Needed for a direct TCP/IP printer. DMS never installs a driver from a file.</span><x-printing.field-error name="driver_name" /></label>
                <label class="text-xs">Package that installs the driver (optional)
                    <span class="mt-1 block text-slate-500">DMS cannot tell driver packages from other packages, so the list shows every package. Choose the one that installs your printer driver.</span>
                    <select name="driver_package_version_id" class="mt-1 w-full rounded {{ $bc('driver_package_version_id') }} text-sm">
                        <option value="">None</option>
                        @foreach ($packageVersions as $pv)<option value="{{ $pv['id'] }}" @selected($v('driver_package_version_id') === $pv['id'])>{{ $pv['label'] }}</option>@endforeach
                    </select><x-printing.field-error name="driver_package_version_id" /></label>
            </div>
            <div class="sm:col-span-2 flex flex-wrap items-center gap-2 text-xs text-slate-600 hidden" data-queue-loader>
                <datalist id="queue-names-list"></datalist>
                <button type="button" class="ds-btn ds-btn--secondary ds-btn--sm" data-load-queues>Load queue names</button>
                <span data-queue-loader-note>DMS can read the queue names from this print server. You can still type any name.</span>
            </div>
            <label class="text-xs">Location<input name="location" value="{{ $v('location') }}" maxlength="190" class="mt-1 w-full rounded {{ $bc('location') }} text-sm"><x-printing.field-error name="location" /></label>
            <label class="text-xs">Comment<input name="comment" value="{{ $v('comment') }}" maxlength="190" class="mt-1 w-full rounded {{ $bc('comment') }} text-sm"><x-printing.field-error name="comment" /></label>
            <label class="flex items-center gap-2 text-sm sm:col-span-2"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked((bool) $v('enabled', true))> Turned on (a turned off printer is removed from PCs at their next sync)</label>
            <div class="sm:col-span-2 rounded-lg border border-sky-200 bg-sky-50 p-3 text-sm text-sky-950" data-printer-preview aria-live="polite">
                <p class="font-semibold">What the PC will receive</p>
                <p class="mt-1" data-preview-text></p>
                @unless ($editing)<p class="mt-1 text-xs" data-preview-reach>It reaches no PC until you choose a group or a PC after saving.</p>@endunless
            </div>
            <div class="sm:col-span-2 flex gap-2">
                <x-ui.button variant="primary" type="submit" data-save>Save</x-ui.button>
                <x-ui.button variant="ghost" :href="route('admin.printing.printers.index')">Back to printers</x-ui.button>
            </div>
        </form>
        <script type="application/json" id="printer-queue-servers">@json($queueServers, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP)</script>
        <script type="application/json" id="printer-server-bases">@json($serverBases, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP)</script>
        <script>
            (function () {
                var form = document.querySelector('[data-printer-form]');
                if (!form) { return; }
                var kind = form.querySelector('[data-kind]');
                var noSmb = form.querySelector('[data-empty-smb]') !== null;
                var save = form.querySelector('[data-save]');
                function sync() {
                    form.querySelectorAll('[data-kind-section]').forEach(function (s) {
                        var on = s.getAttribute('data-kind-section') === kind.value;
                        s.classList.toggle('hidden', !on);
                        s.querySelectorAll('input,select').forEach(function (el) { el.disabled = !on; });
                    });
                    // The driver fields only matter for a direct or shared printer; they stay in the form (kept) but are hidden for IPP.
                    form.querySelectorAll('[data-kind-only]').forEach(function (d) {
                        d.classList.toggle('hidden', d.getAttribute('data-kind-only').split(' ').indexOf(kind.value) === -1);
                    });
                    if (save) { save.disabled = kind.value === 'smb' && noSmb; }
                    // A chosen CUPS server wins over the typed IPP address.
                    var ippSection = form.querySelector('[data-kind-section="ipp"]');
                    var chosen = ippSection.querySelector('[name="connector_instance_id"]');
                    var url = ippSection.querySelector('[name="ipp_url"]');
                    if (kind.value === 'ipp' && chosen && url) { url.disabled = chosen.value !== ''; }
                }
                var bases = JSON.parse(document.getElementById('printer-server-bases').textContent || '{}');
                function val(name) { var el = form.querySelector('[data-kind-section]:not(.hidden) [name="' + name + '"]') || form.querySelector('[name="' + name + '"]'); return el ? el.value.trim() : ''; }
                // Whole phrases (the page translator translates a script string that is a whole known phrase); %s is replaced by a value.
                var T = {
                    ipp: 'Printer "%s" at %s',
                    smb: 'Printer "%s" shared as %s, which appears at the next sign-in',
                    tcp: 'Printer "%s" at %s, driver: %s',
                    encrypted: 'The connection is encrypted.',
                    plain: 'The connection is not encrypted.',
                    name: '(printer name)', queue: '(queue name)', ippAddress: '(IPP address)', share: '(share name)', server: '(print server)',
                    loaded: 'Queue names loaded. Pick one or type your own.', readFail: 'DMS could not read the queues.',
                    host: '(host name)', driver: '(driver name needed)', raw: 'Raw', lpr: 'LPR', badTcp: 'Enter a valid host name or IPv4 address and a port from 1 to 65535 to see what the PC will receive.'
                };
                function fill(t) { var a = Array.prototype.slice.call(arguments, 1), i = 0; return t.replace(/%s/g, function () { return a[i++]; }); }
                function preview() {
                    var k = kind.value, name = val('name') || T.name, text, enc = '';
                    if (k === 'ipp') {
                        var srv = val('connector_instance_id'), q = val('queue_name'), target;
                        if (srv && bases[srv]) { target = bases[srv].ipp + (q || T.queue); } else { target = (val('ipp_url') || T.ippAddress).replace(/^https:/i, 'ipps:').replace(/^http:/i, 'ipp:'); }
                        text = fill(T.ipp, name, target);
                        enc = /^ipps:/i.test(target) ? T.encrypted : (/^ipp:/i.test(target) ? T.plain : '');
                    } else if (k === 'smb') {
                        var s2 = val('connector_instance_id'), sh = val('queue_name');
                        text = fill(T.smb, name, (s2 && bases[s2] ? bases[s2].smb : '\\\\' + T.server + '\\') + (sh || T.share));
                    } else {
                        var hostV = val('host'), portV = val('port') || '9100', portN = /^[0-9]{1,5}$/.test(portV) ? parseInt(portV, 10) : 0;
                        var hostOk = hostV === '' || /^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/.test(hostV);
                        if (!hostOk || portN < 1 || portN > 65535) {
                            form.querySelector('[data-preview-text]').textContent = T.badTcp;
                            return;
                        }
                        text = fill(T.tcp, name, (hostV || T.host) + ':' + portN + ' (' + (val('protocol') === 'lpr' ? T.lpr : T.raw) + ')', val('driver_name') || T.driver);
                    }
                    form.querySelector('[data-preview-text]').textContent = text + '.' + (enc ? ' ' + enc : '');
                }
                // Queue names for the chosen print server: only the names read lately (cache) or when the button is pressed. No SSH call on page load.
                var queueServers = JSON.parse(document.getElementById('printer-queue-servers').textContent || '{}');
                var loader = form.querySelector('[data-queue-loader]');
                var list = document.getElementById('queue-names-list');
                var note = form.querySelector('[data-queue-loader-note]');
                var loadBtn = form.querySelector('[data-load-queues]');
                function fillNames(names) {
                    list.innerHTML = '';
                    (names || []).forEach(function (n) { var o = document.createElement('option'); o.value = n; list.appendChild(o); });
                }
                function queueSync() {
                    var srv = (kind.value === 'ipp' || kind.value === 'smb') ? val('connector_instance_id') : '';
                    var known = srv && Object.prototype.hasOwnProperty.call(queueServers, srv);
                    loader.classList.toggle('hidden', !known);
                    fillNames(known ? queueServers[srv] : []);
                }
                if (loadBtn) {
                    loadBtn.addEventListener('click', function () {
                        var srv = val('connector_instance_id');
                        if (!srv) { return; }
                        loadBtn.disabled = true;
                        var body = new URLSearchParams(); body.set('server_id', srv); body.set('_token', form.querySelector('[name="_token"]').value);
                        fetch(@json(route('admin.printing.printers.queue-names')), { method: 'POST', body: body, headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
                            .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
                            .then(function (res) {
                                if (res.ok && res.j.queues) { queueServers[srv] = res.j.queues; fillNames(res.j.queues); note.textContent = T.loaded; }
                                else { note.textContent = (res.j && res.j.error) || (res.j && res.j.message) || T.readFail; }
                            })
                            .catch(function () { note.textContent = T.readFail; })
                            .then(function () { loadBtn.disabled = false; });
                    });
                }
                form.addEventListener('change', queueSync);
                kind.addEventListener('change', function () { sync(); defaults(); preview(); queueSync(); });
                form.addEventListener('input', preview);
                form.addEventListener('change', sync);
                function defaults() {
                    var port = form.querySelector('[data-kind-section="tcpip"] [name="port"]');
                    if (kind.value === 'tcpip' && port && port.value === '') { port.value = '9100'; }
                }
                sync();
                preview();
                queueSync();
            })();
        </script>
    </section>

    @if ($editing)
        <section class="ds-card p-5" id="who-gets-it" data-printer-assignments>
            <h3 class="ds-card__title"><x-icon name="users" :size="16" /><span>Who gets this printer</span></h3>
            <p class="mt-1 text-sm text-slate-600" data-blast-radius><span>This printer reaches {{ $affected }} PC(s) now.</span> @if ($blocked > 0)<span>Of these, {{ $blocked }} cannot get it yet because their agent is too old or they do not run Windows.</span>@endif</p>
            <ul class="mt-3 space-y-1 text-sm">
                @forelse ($assignments as $a)
                    <li class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 px-3 py-2">
                        <span><span>{{ $a->target_type === 'group' ? 'Group' : 'PC' }}:</span> <span translate="no">{{ $targetNames[$a->target_type][$a->target_id] ?? $a->target_id }}</span></span>
                        @if ($can['deploy'])
                            <form method="post" action="{{ route('admin.printing.printers.unassign', ['printerId' => $printer->id, 'assignmentId' => $a->id]) }}" onsubmit="return confirm('Stop sending this printer to these PCs? It is removed from them at their next sync.');">@csrf<button class="ds-btn ds-btn--secondary ds-btn--sm" type="submit">Remove</button></form>
                        @endif
                    </li>
                @empty
                    @if (count($profilesUsing) === 0)<li class="text-slate-600">Not assigned to any PC or group yet.</li>@else<li class="text-slate-600" data-no-direct>Not assigned to a PC or group directly.</li>@endif
                @endforelse
            </ul>
            @if (count($profilesUsing) > 0)
                <p class="mt-3 text-sm" data-through-profiles><span class="font-medium">Through print profiles:</span>
                    @foreach ($profilesUsing as $up)<a class="underline" href="{{ route('admin.printing.profiles.show', ['profileId' => $up['id']]) }}" translate="no">{{ $up['name'] }}</a>@if ($up['default']) <span class="text-xs text-slate-500">(default printer)</span>@endif @if (! $loop->last)<span>,</span>@endif @endforeach
                </p>
                <p class="mt-1 text-xs text-slate-600">The PCs that get one of these print profiles get this printer too. Change who gets a profile on the profile's page.</p>
            @endif
            @if ($can['deploy'])
                @if (count($allGroups) === 0 && $assignments->where('target_type', 'group')->isNotEmpty())<p class="mt-3 text-sm text-slate-600">Every group already gets this printer.</p>@elseif (count($allGroups) === 0)<p class="mt-3 text-sm text-slate-600" data-no-groups>No groups yet. Create a group to send this printer to many PCs at once. <a class="underline" href="{{ route('admin.groups') }}">Go to Groups</a></p>@endif
                @if (count($allGroups) > 0)
                <form method="post" action="{{ route('admin.printing.printers.assign', ['printerId' => $printer->id]) }}" class="mt-3 grid gap-2 sm:grid-cols-3" data-assign-group>@csrf
                    <input type="hidden" name="target_type" value="group">
                    <label class="text-xs sm:col-span-2">Add a group<select name="target_id" class="mt-1 w-full rounded border-slate-300 text-sm" translate="no">@foreach ($allGroups as $g)<option value="{{ $g->id }}">{{ $g->name }}</option>@endforeach</select></label>
                    <div class="flex items-end"><x-ui.button size="sm" type="submit">Add group</x-ui.button></div>
                </form>
                @endif
                @if (count($allDevices) === 0)<p class="mt-2 text-sm text-slate-600" data-no-devices>No PCs are enrolled yet. Enrol a PC first. <a class="underline" href="{{ route('admin.enroll-devices') }}">Enrol a PC</a></p>@endif
                @if (count($allDevices) > 0)
                <form method="post" action="{{ route('admin.printing.printers.assign', ['printerId' => $printer->id]) }}" class="mt-2 grid gap-2 sm:grid-cols-3" data-assign-device>@csrf
                    <input type="hidden" name="target_type" value="device">
                    <label class="text-xs sm:col-span-2">Add a PC<select name="target_id" class="mt-1 w-full rounded border-slate-300 text-sm" translate="no">@foreach ($allDevices as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select></label>
                    <div class="flex items-end"><x-ui.button size="sm" type="submit">Add PC</x-ui.button></div>
                </form>
                @endif
            @endif
        </section>
        @if ($can['manage'])
            <section class="ds-card p-5" style="border-color: var(--ds-danger-bd)">
                <h3 class="ds-card__title"><x-icon name="trash-2" :size="16" /><span>Delete this printer</span></h3>
                <p class="mt-1 text-sm text-slate-600">It is removed from the {{ $affected }} PC(s) it reaches, at their next sync.</p>
                @php
                    $listNames = fn (array $list): string => addslashes(str_replace('"', "'", implode(', ', array_slice(array_column($list, 'name'), 0, 8))));
                    $loseIt = $profilesUsing;
                    $wasDefault = array_values(array_filter($profilesUsing, fn ($u) => $u['default']));
                    $emptied = array_values(array_filter($profilesUsing, fn ($u) => $u['printers'] <= 1));
                    $confirmText = 'Delete this printer? It is removed from '.$affected.' PC(s) that have it.';
                    if ($loseIt !== []) { $confirmText .= ' These print profiles lose it: "'.$listNames($loseIt).'".'; }
                    if ($wasDefault !== []) { $confirmText .= ' It is the default printer of: "'.$listNames($wasDefault).'". They will have no default printer.'; }
                    if ($emptied !== []) { $confirmText .= ' These print profiles are left with no printers: "'.$listNames($emptied).'".'; }
                @endphp
                @if (count($profilesUsing) > 0)
                    <div class="mt-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950" data-delete-profiles>
                        <p class="font-medium">These print profiles contain this printer and lose it:</p>
                        <ul class="mt-1 list-disc pl-5">
                            @foreach ($profilesUsing as $up)
                                <li><span translate="no">{{ $up['name'] }}</span>@if ($up['default']) <span>(this is its default printer: it will have no default printer)</span>@endif @if ($up['printers'] <= 1)<span>(it will have no printers left)</span>@endif</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                <form method="post" action="{{ route('admin.printing.printers.delete', ['printerId' => $printer->id]) }}" class="mt-2" onsubmit="return confirm('{{ $confirmText }}');">@csrf<x-ui.button variant="danger" type="submit" icon="trash-2">Delete printer</x-ui.button></form>
            </section>
        @endif
    @endif
</x-printing.page>
