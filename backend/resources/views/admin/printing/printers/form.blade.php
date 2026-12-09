@php
    $editing = $printer->exists;
    $v = fn (string $k, $default = '') => old($k, $printer->{$k} ?? $default);
    $kind = $v('kind', 'ipp');
@endphp
<x-printing.page :title="$editing ? 'Edit printer' : 'Add a printer'" description="Name, kind and where the printer is">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <form method="post" action="{{ $editing ? route('admin.printing.printers.update', ['printerId' => $printer->id]) : route('admin.printing.printers.store') }}" class="grid gap-3 sm:grid-cols-2" data-printer-form>@csrf
            <label class="text-xs">Name (also the printer name on the PC)<input name="name" value="{{ $v('name') }}" required maxlength="64" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
            <label class="text-xs">Kind
                <select name="kind" class="mt-1 w-full rounded border-slate-300 text-sm" data-kind>
                    <option value="ipp" @selected($kind === 'ipp')>IPP (CUPS queue or network printer)</option>
                    <option value="smb" @selected($kind === 'smb')>Shared on a Samba or Windows print server (SMB)</option>
                    <option value="tcpip" @selected($kind === 'tcpip')>Direct TCP/IP printer</option>
                </select>
            </label>
            <fieldset class="sm:col-span-2 grid gap-3 sm:grid-cols-2 rounded-lg border border-slate-200 p-3" data-kind-section="ipp">
                <legend class="px-1 text-xs font-semibold">IPP printer</legend>
                <label class="text-xs">CUPS print server (optional)
                    <select name="connector_instance_id" class="mt-1 w-full rounded border-slate-300 text-sm" @if ($kind !== 'ipp') disabled @endif>
                        <option value="">None: type the IPP address</option>
                        @foreach ($cupsServers as $s)<option value="{{ $s->id }}" @selected($v('connector_instance_id') === $s->id)>{{ $s->name }}</option>@endforeach
                    </select></label>
                <label class="text-xs">Queue name on the CUPS server<input name="queue_name" value="{{ $kind === 'ipp' ? $v('queue_name') : '' }}" maxlength="80" class="mt-1 w-full rounded border-slate-300 text-sm" @if ($kind !== 'ipp') disabled @endif></label>
                <label class="text-xs sm:col-span-2">IPP address (when no CUPS server is chosen)<input name="ipp_url" value="{{ $v('ipp_url') }}" placeholder="ipps://print.example.org:631/printers/lab1" class="mt-1 w-full rounded border-slate-300 text-sm" @if ($kind !== 'ipp') disabled @endif></label>
            </fieldset>
            <fieldset class="sm:col-span-2 grid gap-3 sm:grid-cols-2 rounded-lg border border-slate-200 p-3" data-kind-section="smb">
                <legend class="px-1 text-xs font-semibold">Shared printer</legend>
                <label class="text-xs">Print server
                    <select name="connector_instance_id" class="mt-1 w-full rounded border-slate-300 text-sm" @if ($kind !== 'smb') disabled @endif>
                        <option value="">Choose...</option>
                        @foreach ($smbServers as $s)<option value="{{ $s->id }}" @selected($v('connector_instance_id') === $s->id)>{{ $s->name }}</option>@endforeach
                    </select></label>
                <label class="text-xs">Share name<input name="queue_name" value="{{ $kind === 'smb' ? $v('queue_name') : '' }}" maxlength="80" class="mt-1 w-full rounded border-slate-300 text-sm" @if ($kind !== 'smb') disabled @endif></label>
            </fieldset>
            <fieldset class="sm:col-span-2 grid gap-3 sm:grid-cols-4 rounded-lg border border-slate-200 p-3" data-kind-section="tcpip">
                <legend class="px-1 text-xs font-semibold">Direct TCP/IP printer</legend>
                <label class="text-xs">Host name or IPv4 address<input name="host" value="{{ $v('host') }}" maxlength="253" class="mt-1 w-full rounded border-slate-300 text-sm" @if ($kind !== 'tcpip') disabled @endif></label>
                <label class="text-xs">Port<input name="port" value="{{ $v('port', 9100) }}" inputmode="numeric" class="mt-1 w-full rounded border-slate-300 text-sm" @if ($kind !== 'tcpip') disabled @endif></label>
                <label class="text-xs">Protocol
                    <select name="protocol" class="mt-1 w-full rounded border-slate-300 text-sm" @if ($kind !== 'tcpip') disabled @endif>
                        <option value="raw" @selected($v('protocol', 'raw') === 'raw')>Raw (port 9100)</option>
                        <option value="lpr" @selected($v('protocol', 'raw') === 'lpr')>LPR</option>
                    </select></label>
                <label class="text-xs">LPR queue (LPR only)<input name="lpr_queue" value="{{ $v('lpr_queue') }}" maxlength="80" class="mt-1 w-full rounded border-slate-300 text-sm" @if ($kind !== 'tcpip') disabled @endif></label>
            </fieldset>
            <label class="text-xs">Driver name (must already be installed on the PC)<input name="driver_name" value="{{ $v('driver_name') }}" maxlength="200" class="mt-1 w-full rounded border-slate-300 text-sm"><span class="mt-1 block text-slate-500">Needed for a direct TCP/IP printer. DMS never installs a driver from a file.</span></label>
            <label class="text-xs">Package that installs the driver (optional)
                <select name="driver_package_version_id" class="mt-1 w-full rounded border-slate-300 text-sm">
                    <option value="">None</option>
                    @foreach ($packageVersions as $pv)<option value="{{ $pv['id'] }}" @selected($v('driver_package_version_id') === $pv['id'])>{{ $pv['label'] }}</option>@endforeach
                </select></label>
            <label class="text-xs">Location<input name="location" value="{{ $v('location') }}" maxlength="190" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
            <label class="text-xs">Comment<input name="comment" value="{{ $v('comment') }}" maxlength="190" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
            <label class="flex items-center gap-2 text-sm sm:col-span-2"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked((bool) $v('enabled', true))> Turned on (a turned off printer is removed from PCs at their next sync)</label>
            <div class="sm:col-span-2 flex gap-2">
                <x-ui.button variant="primary" type="submit">Save</x-ui.button>
                <x-ui.button variant="ghost" :href="route('admin.printing.printers.index')">Back to printers</x-ui.button>
            </div>
        </form>
        <script>
            (function () {
                var form = document.querySelector('[data-printer-form]');
                if (!form) { return; }
                var kind = form.querySelector('[data-kind]');
                function sync() {
                    form.querySelectorAll('[data-kind-section]').forEach(function (s) {
                        var on = s.getAttribute('data-kind-section') === kind.value;
                        s.classList.toggle('hidden', !on);
                        s.querySelectorAll('input,select').forEach(function (el) { el.disabled = !on; });
                    });
                }
                kind.addEventListener('change', sync);
                sync();
            })();
        </script>
    </section>

    @if ($editing)
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-printer-assignments>
            <h3 class="font-semibold text-slate-900">Who gets this printer</h3>
            <p class="mt-1 text-sm text-slate-600" data-blast-radius>This printer reaches {{ $affected }} PC(s) now.</p>
            <ul class="mt-3 space-y-1 text-sm">
                @forelse ($assignments as $a)
                    <li class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 px-3 py-2">
                        <span>{{ $a->target_type === 'group' ? 'Group' : 'PC' }}: {{ $targetNames[$a->target_type][$a->target_id] ?? $a->target_id }}</span>
                        @if ($can['deploy'])
                            <form method="post" action="{{ route('admin.printing.printers.unassign', ['printerId' => $printer->id, 'assignmentId' => $a->id]) }}" onsubmit="return confirm('Stop sending this printer to these PCs? It is removed from them at their next sync.');">@csrf<button class="ds-btn ds-btn--secondary ds-btn--sm" type="submit">Remove</button></form>
                        @endif
                    </li>
                @empty
                    <li class="text-slate-600">Not assigned to any PC or group yet.</li>
                @endforelse
            </ul>
            @if ($can['deploy'])
                <form method="post" action="{{ route('admin.printing.printers.assign', ['printerId' => $printer->id]) }}" class="mt-3 grid gap-2 sm:grid-cols-3" data-assign-group>@csrf
                    <input type="hidden" name="target_type" value="group">
                    <label class="text-xs sm:col-span-2">Add a group<select name="target_id" class="mt-1 w-full rounded border-slate-300 text-sm">@foreach ($allGroups as $g)<option value="{{ $g->id }}">{{ $g->name }}</option>@endforeach</select></label>
                    <div class="flex items-end"><x-ui.button size="sm" type="submit">Add group</x-ui.button></div>
                </form>
                <form method="post" action="{{ route('admin.printing.printers.assign', ['printerId' => $printer->id]) }}" class="mt-2 grid gap-2 sm:grid-cols-3" data-assign-device>@csrf
                    <input type="hidden" name="target_type" value="device">
                    <label class="text-xs sm:col-span-2">Add a PC<select name="target_id" class="mt-1 w-full rounded border-slate-300 text-sm">@foreach ($allDevices as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select></label>
                    <div class="flex items-end"><x-ui.button size="sm" type="submit">Add PC</x-ui.button></div>
                </form>
            @endif
        </section>
        @if ($can['manage'])
            <section class="rounded-2xl border border-rose-200 bg-white p-5 shadow-sm">
                <h3 class="font-semibold text-rose-900">Delete this printer</h3>
                <p class="mt-1 text-sm text-slate-600">It is removed from the {{ $affected }} PC(s) it reaches, at their next sync.</p>
                <form method="post" action="{{ route('admin.printing.printers.delete', ['printerId' => $printer->id]) }}" class="mt-2" onsubmit="return confirm('Delete this printer and remove it from every PC that has it?');">@csrf<x-ui.button variant="danger" type="submit" icon="trash-2">Delete printer</x-ui.button></form>
            </section>
        @endif
    @endif
</x-printing.page>
