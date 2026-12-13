@php
    $imported = session('queues_import');
    $manageable = $servers->filter(fn ($s) => $s['reason'] === 'ok');
    $notManageable = $servers->filter(fn ($s) => $s['reason'] !== 'ok');
    $importGroups = $can['manage'] && ($can['deploy'] ?? false) && $manageable->isNotEmpty() ? \App\Models\DeviceGroup::query()->orderBy('name')->limit(\App\Http\Controllers\Web\Printing\PrinterController::GROUP_PICKER_LIMIT)->get(['id', 'name']) : collect();
@endphp
<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-queues>
    <h3 class="font-semibold text-slate-900">Queues on the print server</h3>
    <p class="mt-1 text-sm text-slate-600">DMS can read the queues of a CUPS print server and turn them into printers in one click. Creating and removing a queue changes the server, so DMS asks for your password again and records the change.</p>
    @if ($manageable->isEmpty())
        <p class="mt-3 text-sm text-slate-600" data-queues-off>No print server can import queues yet. Follow the fix next to the server, use "Prepare a new print server" below, or turn on "Manage queues over SSH" in the print server settings.</p>
    @endif
    @if ($notManageable->isNotEmpty())
        <ul class="mt-3 space-y-1 text-sm text-slate-700" data-queues-cannot>
            @foreach ($notManageable as $s)
                <li data-queues-cannot-server="{{ $s['instance']->id }}"><span class="font-medium" translate="no">{{ \App\Services\Printing\PrintStatusText::serverName($s['instance']->name) }}</span>: @include('admin.printing.partials.queue-reason', ['s' => $s, 'can' => $can])</li>
            @endforeach
        </ul>
    @endif
    @foreach ($manageable as $s)
        @php
            $id = $s['instance']->id;
            $mine = ($imported['server'] ?? null) === (string) $id ? ($imported['queues'] ?? []) : null;
            $have = $queueNames[$id] ?? [];
            $recent = $changes->where('connector_instance_id', $id);
        @endphp
        <div class="mt-4 rounded-xl border border-slate-200 p-4" data-queues-server="{{ $id }}">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h4 class="font-medium text-slate-900" @if (! \App\Services\Printing\PrintStatusText::isDefaultServerName($s['instance']->name)) translate="no" @endif>{{ \App\Services\Printing\PrintStatusText::serverName($s['instance']->name) }} @if (trim((string) data_get($s['instance']->config, 'host')) !== '')<span class="font-normal text-slate-600" translate="no">({{ data_get($s['instance']->config, 'host') }})</span>@endif</h4>
                @if ($can['manage'])
                    <form method="post" action="{{ route('admin.printing.servers.queues.import', ['serverId' => $id]) }}">@csrf<x-ui.button size="sm" type="submit" icon="download">Import queues</x-ui.button></form>
                @endif
            </div>
            @if ($mine !== null)
                @if ($mine === [])
                    <p class="mt-2 text-sm text-slate-600">This print server has no queue yet. Create one below.</p>
                @else
                    <form method="post" action="{{ route('admin.printing.servers.queues.add', ['serverId' => $id]) }}" data-queues-list>@csrf
                        <div class="mt-3 overflow-x-auto"><table class="min-w-full text-sm">
                            <thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3"></th><th class="py-2 pr-3">Queue</th><th class="py-2 pr-3">Device</th><th class="py-2 pr-3">In DMS</th></tr></thead>
                            <tbody>
                            @foreach ($mine as $queue => $uri)
                                @php $isPrinter = in_array($queue, $have, true); @endphp
                                <tr class="border-t border-slate-100" data-queue="{{ $queue }}">
                                    <td class="py-2 pr-3">@if ($can['manage'] && ! $isPrinter)<input type="checkbox" name="queues[]" value="{{ $queue }}" aria-label="Select this queue">@endif</td>
                                    <td class="py-2 pr-3 font-medium" translate="no">{{ $queue }}</td>
                                    <td class="py-2 pr-3 break-all" translate="no">{{ $uri }}</td>
                                    <td class="py-2 pr-3">@if ($isPrinter)<x-ui.badge tone="success" label="Is a printer" />@elseif ($can['manage'])<button type="submit" name="queues[]" value="{{ $queue }}" class="ds-btn ds-btn--secondary ds-btn--sm" data-add-printer>Add as printer</button>@endif</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table></div>
                        @if ($can['manage'])
                            @if ($importGroups->isNotEmpty())
                                <div class="mt-3 flex flex-wrap items-end gap-2" data-import-group>
                                    <label class="text-xs">Give the new printers to this group (optional)<select name="group_id" class="mt-1 block w-56 rounded border-slate-300 text-sm" translate="no"><option value="">Nobody yet</option>@foreach ($importGroups as $g)<option value="{{ $g->id }}">{{ $g->name }}</option>@endforeach</select></label>
                                    <label class="text-xs">Your password (only for groups of more than {{ \App\Services\Printing\PrinterService::BIG_REACH }} PCs)<input type="password" name="admin_password" autocomplete="current-password" class="mt-1 block w-56 rounded border-slate-300 text-sm"></label>
                                </div>
                            @endif
                            <div class="mt-2 flex flex-wrap gap-2">
                                <x-ui.button size="sm" type="submit">Add the chosen queues as printers</x-ui.button>
                                <button type="submit" name="all" value="1" class="ds-btn ds-btn--secondary ds-btn--sm" data-add-all>Add all queues as printers</button>
                            </div>
                        @endif
                    </form>
                @endif
            @endif
            @if ($can['manage'])
                <div class="mt-4 grid gap-4 lg:grid-cols-2">
                    <form method="post" action="{{ route('admin.printing.servers.queues.create', ['serverId' => $id]) }}" class="grid gap-2 rounded-lg border border-slate-200 p-3" data-queue-create>@csrf
                        <p class="text-sm font-semibold">Create a queue</p>
                        <label class="text-xs">Queue name<input name="queue" value="{{ old('queue') }}" required maxlength="80" class="mt-1 w-full rounded border-slate-300 text-sm" placeholder="lab1-laser"></label>
                        <label class="text-xs">Printer address<input name="device_uri" value="{{ old('device_uri') }}" required maxlength="300" class="mt-1 w-full rounded border-slate-300 text-sm" placeholder="ipp://printer.example.org/ipp/print or socket://printer.example.org:9100"></label>
                        <label class="text-xs">Description (optional)<input name="description" value="{{ old('description') }}" maxlength="120" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                        <label class="text-xs">Location (optional)<input name="location" value="{{ old('location') }}" maxlength="120" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                        <label class="text-xs">Your admin password<input type="password" name="admin_password" required autocomplete="current-password" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                        <div><x-ui.button size="sm" type="submit" icon="plus">Create queue</x-ui.button></div>
                    </form>
                    <form method="post" action="{{ route('admin.printing.servers.queues.remove', ['serverId' => $id]) }}" class="grid gap-2 rounded-lg border border-rose-200 p-3" data-queue-remove onsubmit="return confirm('Remove this queue from the print server? PCs that print through it can no longer print.');">@csrf
                        <p class="text-sm font-semibold text-rose-900">Remove a queue</p>
                        <label class="text-xs">Queue name<input name="queue" required maxlength="80" list="queue-names-{{ $id }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                        <datalist id="queue-names-{{ $id }}">@foreach (array_keys($mine ?? []) as $q)<option value="{{ $q }}">@endforeach</datalist>
                        <label class="text-xs">Your admin password<input type="password" name="admin_password" required autocomplete="current-password" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                        <p class="text-xs text-slate-500">A queue that a DMS printer still uses cannot be removed here.</p>
                        <div><x-ui.button size="sm" variant="danger" type="submit" icon="trash-2">Remove queue</x-ui.button></div>
                    </form>
                </div>
            @endif
            @if ($recent->isNotEmpty())
                <div class="mt-4" data-queue-changes>
                    <p class="text-sm font-semibold">Recent changes</p>
                    <ul class="mt-1 space-y-1 text-xs text-slate-600">
                        @foreach ($recent as $c)
                            <li>{{ $c->created_at?->format('Y-m-d H:i') }}: {{ ['import' => 'Import', 'create_queue' => 'Create queue', 'remove_queue' => 'Remove queue'][$c->action] ?? $c->action }}@if ($c->queue_name) {{ $c->queue_name }}@endif, {{ $c->status === 'ok' ? 'done' : 'failed' }}@if ($c->status !== 'ok' && $c->error): {{ $c->error }}@endif</li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
    @endforeach
</section>
