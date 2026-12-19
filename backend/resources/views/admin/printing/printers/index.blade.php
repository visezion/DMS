<x-printing.page title="Printers" description="Printers DMS puts on your PCs" :inline-errors="['address', 'printer_name']">
    @if ($can['manage'])
        <x-ui.card title="Paste a printer address" icon="link" data-add-by-address>
            <p class="text-sm text-slate-600">The fastest way to add a printer: paste the address you copied from the print server or a PC. DMS works out the rest.</p>
            <form method="post" action="{{ route('admin.printing.printers.by-address') }}" class="mt-3 grid gap-2 sm:grid-cols-6" data-by-address-form>@csrf
                <label class="text-xs sm:col-span-3">Printer address<input name="address" value="{{ old('address') }}" required maxlength="450" class="mt-1 w-full rounded {{ $errors->has('address') ? 'border-rose-500' : 'border-slate-300' }} text-sm" placeholder="https://print.example.org:631/printers/lab1" autocomplete="off"><x-printing.field-error name="address" /></label>
                <label class="text-xs sm:col-span-2">Name (optional)<input name="printer_name" value="{{ old('printer_name') }}" maxlength="64" class="mt-1 w-full rounded {{ $errors->has('printer_name') ? 'border-rose-500' : 'border-slate-300' }} text-sm"><x-printing.field-error name="printer_name" /></label>
                <div class="flex items-end"><x-ui.button variant="primary" size="sm" type="submit" icon="plus">Add printer</x-ui.button></div>
            </form>
            <p class="mt-2 text-xs text-slate-500">Examples: http://print.example.org:631/printers/lab1, ipps://print.example.org/printers/lab1 or \\print.example.org\lab1 (the print server must be connected in DMS first).</p>
        </x-ui.card>
    @endif
    <x-ui.card title="All printers" icon="printer">
        <x-slot:actions>
            @if ($can['manage'])<x-ui.button variant="primary" size="sm" icon="plus" :href="route('admin.printing.printers.create')">Add a printer</x-ui.button>@endif
        </x-slot:actions>
        @if ($printers->isEmpty())
            <div data-no-printers>
                <x-ui.empty icon="printer" title="No printers yet." text="Add a printer yourself, or import the queues your print server already has.">
                    @if ($can['manage'])<x-ui.button variant="primary" size="sm" icon="plus" :href="route('admin.printing.printers.create')">Add a printer</x-ui.button>@endif
                    <x-ui.button size="sm" :href="route('admin.printing.servers')">Go to Print servers</x-ui.button>
                </x-ui.empty>
            </div>
        @else
            <form method="post" action="{{ route('admin.printing.printers.assign-bulk') }}" data-bulk-form>@csrf
            @if ($can['deploy'])
                <div class="mt-3 flex flex-wrap items-end gap-2 rounded-xl border border-sky-200 bg-sky-50 p-3" data-bulk-bar>
                    <p class="w-full text-sm font-semibold text-sky-950">Give the ticked printers to a group</p>
                    @if ($allGroups->isEmpty())
                        <p class="text-sm text-slate-700" data-bulk-no-groups>No groups yet. Create a group first, then give printers to all its PCs at once. <a class="underline" href="{{ route('admin.groups') }}">Go to Groups</a></p>
                    @else
                        <label class="text-xs">Group<select name="group_id" required class="mt-1 block w-56 rounded border-slate-300 text-sm" translate="no">@foreach ($allGroups as $g)<option value="{{ $g->id }}">{{ $g->name }}</option>@endforeach</select></label>
                        @if (($groupsTotal ?? 0) > $allGroups->count())<p class="text-xs text-slate-500 sm:basis-full"><span>Only the first</span> <span>{{ $allGroups->count() }}</span> <span>groups are listed. For another group, open the printer and use Who gets this printer.</span></p>@endif
                        <label class="text-xs">Your password (only for groups of more than {{ $bigReach }} PCs)<input type="password" name="admin_password" autocomplete="current-password" class="mt-1 block w-56 rounded border-slate-300 text-sm"></label>
                        <x-ui.button size="sm" variant="primary" type="submit" data-bulk-submit>Give to group</x-ui.button>
                        <span class="text-xs text-slate-600"><span data-bulk-count>0</span> <span>ticked</span></span>
                    @endif
                </div>
            @endif
            <div class="ds-table-wrap mt-3"><table class="ds-table">
                <thead><tr>
                    @if ($can['deploy'] && $allGroups->isNotEmpty())<th class="py-2 pr-3"><input type="checkbox" data-select-all aria-label="Select all"></th>@endif
                    <th class="py-2 pr-3">Name</th><th class="py-2 pr-3">Kind</th><th class="py-2 pr-3">Address</th><th class="py-2 pr-3">Location</th><th class="py-2 pr-3">Assigned to</th><th class="py-2 pr-3">State</th><th></th></tr></thead>
                <tbody>
                @foreach ($printers as $p)
                    @php
                        $names = $targets[$p->id] ?? [];
                        $total = (int) ($counts[$p->id] ?? 0);
                        $isNew = in_array((string) $p->id, $highlight, true);
                    @endphp
                    <tr class="border-t border-slate-100 {{ $isNew ? 'bg-emerald-50' : '' }}" data-state="{{ $p->enabled ? 'on' : 'off' }}" data-printer="{{ $p->id }}" @if ($isNew) data-printer-new @endif>
                        @if ($can['deploy'] && $allGroups->isNotEmpty())<td class="py-2 pr-3" data-cell="pick"><input type="checkbox" name="printer_ids[]" value="{{ $p->id }}" data-pick aria-label="Select this printer"></td>@endif
                        <td class="py-2 pr-3 font-medium" data-cell="name" translate="no">{{ $p->name }}</td>
                        <td class="py-2 pr-3">{{ \App\Services\Printing\PrintStatusText::kind($p->kind) }}</td>
                        <td class="py-2 pr-3" translate="no">{{ $p->kind === 'tcpip' ? $p->host.':'.$p->port : ($p->kind === 'smb' ? ($servers[$p->connector_instance_id] ?? '').' / '.$p->queue_name : $p->ipp_url) }}</td>
                        <td class="py-2 pr-3" translate="no">{{ $p->location }}</td>
                        <td class="py-2 pr-3" data-cell="more" data-assigned>
                            @php $viaProfiles = $profilesBy[(string) $p->id] ?? []; @endphp
                            @if ($total === 0 && $viaProfiles === [])
                                <span class="text-slate-500">Nobody yet</span>
                            @endif
                            @if ($total > 0)
                                <span translate="no">{{ implode(', ', array_slice($names, 0, 3)) }}</span>@if ($total > 3) <span>and {{ $total - 3 }} more</span>@endif
                            @endif
                            @if ($viaProfiles !== [])
                                <div class="text-xs text-slate-600" data-through-profiles><span>Through print profiles:</span> @foreach (array_slice($viaProfiles, 0, 3) as $vp)<a class="underline" href="{{ route('admin.printing.profiles.show', ['profileId' => $vp['id']]) }}" translate="no">{{ $vp['name'] }}</a>@if (! $loop->last)<span>,</span> @endif @endforeach @if (count($viaProfiles) > 3) <span>and {{ count($viaProfiles) - 3 }} more</span>@endif</div>
                            @endif
                        </td>
                        <td class="py-2 pr-3"><x-ui.badge :tone="$p->enabled ? 'success' : 'neutral'" :label="$p->enabled ? 'Turned on' : 'Turned off'" /></td>
                        <td class="py-2 text-right">@if ($can['manage'])<a class="underline" href="{{ route('admin.printing.printers.edit', ['printerId' => $p->id]) }}">Edit</a>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            </form>
            <script>
                (function () {
                    var form = document.querySelector('[data-bulk-form]');
                    if (!form) { return; }
                    var all = form.querySelector('[data-select-all]');
                    var picks = form.querySelectorAll('[data-pick]');
                    var count = form.querySelector('[data-bulk-count]');
                    var submit = form.querySelector('[data-bulk-submit]');
                    function update() {
                        var n = form.querySelectorAll('[data-pick]:checked').length;
                        if (count) { count.textContent = String(n); }
                        if (submit) { submit.disabled = n === 0; }
                    }
                    if (all) { all.addEventListener('change', function () { picks.forEach(function (c) { c.checked = all.checked; }); update(); }); }
                    picks.forEach(function (c) { c.addEventListener('change', update); });
                    update();
                })();
            </script>
        @endif
    </x-ui.card>
</x-printing.page>
