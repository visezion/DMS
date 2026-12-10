<x-printing.page title="Printers" description="Printers DMS puts on your PCs">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="font-semibold text-slate-900">All printers</h3>
            @if ($can['manage'])<x-ui.button variant="primary" size="sm" icon="plus" :href="route('admin.printing.printers.create')">Add a printer</x-ui.button>@endif
        </div>
        @if ($printers->isEmpty())
            <div class="mt-3 text-sm text-slate-600" data-no-printers>
                <p>No printers yet.</p>
                <p class="mt-1">Add a printer yourself, or import the queues your print server already has.</p>
                <p class="mt-2 flex flex-wrap gap-2">
                    @if ($can['manage'])<x-ui.button variant="primary" size="sm" icon="plus" :href="route('admin.printing.printers.create')">Add a printer</x-ui.button>@endif
                    <x-ui.button size="sm" :href="route('admin.printing.servers')">Go to Print servers</x-ui.button>
                </p>
            </div>
        @else
            <div class="mt-3 overflow-x-auto"><table class="min-w-full text-sm">
                <thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3">Name</th><th class="py-2 pr-3">Kind</th><th class="py-2 pr-3">Address</th><th class="py-2 pr-3">Location</th><th class="py-2 pr-3">Assigned to</th><th class="py-2 pr-3">State</th><th></th></tr></thead>
                <tbody>
                @foreach ($printers as $p)
                    <tr class="border-t border-slate-100" data-printer="{{ $p->id }}">
                        <td class="py-2 pr-3 font-medium" translate="no">{{ $p->name }}</td>
                        <td class="py-2 pr-3">{{ \App\Services\Printing\PrintStatusText::kind($p->kind) }}</td>
                        <td class="py-2 pr-3" translate="no">{{ $p->kind === 'tcpip' ? $p->host.':'.$p->port : ($p->kind === 'smb' ? ($servers[$p->connector_instance_id] ?? '').' / '.$p->queue_name : $p->ipp_url) }}</td>
                        <td class="py-2 pr-3" translate="no">{{ $p->location }}</td>
                        <td class="py-2 pr-3">{{ (int) ($counts[$p->id] ?? 0) }}</td>
                        <td class="py-2 pr-3"><x-ui.badge :tone="$p->enabled ? 'success' : 'neutral'" :label="$p->enabled ? 'Turned on' : 'Turned off'" /></td>
                        <td class="py-2 text-right">@if ($can['manage'])<a class="underline" href="{{ route('admin.printing.printers.edit', ['printerId' => $p->id]) }}">Edit</a>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </section>
</x-printing.page>
