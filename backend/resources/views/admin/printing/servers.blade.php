<x-printing.page title="Print servers" description="Your CUPS and Samba print servers">
    <section class="min-w-0 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="font-semibold text-slate-900">Servers</h3>
            @if ($can['integrations'])
                <div class="flex flex-wrap gap-2">
                    <x-ui.button size="sm" icon="plus" aria-label="Add a CUPS server" title="Add a CUPS server" :href="route('admin.integrations.create', ['connector' => 'cups', 'return' => 'printing-servers'])">Add a CUPS server</x-ui.button>
                    <x-ui.button size="sm" icon="plus" aria-label="Add a Samba or Windows print server" title="Add a Samba or Windows print server" :href="route('admin.integrations.create', ['connector' => 'smb_print_server', 'return' => 'printing-servers'])">Add a Samba or Windows print server</x-ui.button>
                </div>
            @endif
        </div>
        @if ($servers->isEmpty())
            <p class="mt-3 text-sm text-slate-600">No print server yet. DMS does not install one: connect the CUPS or Samba server your organization already runs.@if ($noServer) You said you only use direct network printers.@endif</p>
        @else
            <div class="mt-3 overflow-x-auto"><table class="min-w-full text-sm">
                <thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3">Name</th><th class="py-2 pr-3">Kind</th><th class="py-2 pr-3">Address</th><th class="py-2 pr-3">Can DMS import queues?</th><th class="py-2 pr-3">Printers</th><th class="py-2 pr-3">State</th><th></th></tr></thead>
                <tbody>
                @foreach ($servers as $s)
                    <tr class="border-t border-slate-100" data-server="{{ $s['instance']->id }}">
                        <td class="py-2 pr-3 font-medium" @if (! \App\Services\Printing\PrintStatusText::isDefaultServerName($s['instance']->name)) translate="no" @endif>{{ \App\Services\Printing\PrintStatusText::serverName($s['instance']->name) }}</td>
                        <td class="py-2 pr-3">{{ $s['instance']->connector === 'cups' ? 'CUPS' : 'Samba or Windows' }}</td>
                        <td class="py-2 pr-3" translate="no">{{ $s['host'] }}</td>
                        <td class="py-2 pr-3" data-queue-reason="{{ $s['reason'] }}">@include('admin.printing.partials.queue-reason', ['s' => $s, 'can' => $can])</td>
                        <td class="py-2 pr-3">{{ $s['printers'] }}</td>
                        <td class="py-2 pr-3" id="server-{{ $s['instance']->id }}">
                            @if (! $s['instance']->enabled)
                                <x-ui.badge tone="neutral" label="Turned off" />
                                <div class="mt-1 text-xs text-slate-600" data-server-off>
                                    <span>Turned off: test it, then turn it on.</span>
                                    @if ($can['integrations'])<a class="underline" href="{{ route('admin.integrations.edit', ['id' => $s['instance']->id, 'return' => 'printing-servers']) }}">Open it to test the connection</a>@endif
                                </div>
                            @elseif ($s['answers'])
                                <x-ui.badge tone="success" label="Answers" />
                            @else
                                <x-ui.badge tone="danger" label="Does not answer" />
                                @if ($s['error'] !== '')@php $srvErr = \App\Support\IntegrationErrorText::explain((string) $s['error']); @endphp<div class="mt-1 text-xs text-slate-600"><span>{{ $srvErr['plain'] }}</span>@if ($srvErr['detail'] && $srvErr['detail'] !== $srvErr['plain'])<details class="mt-1"><summary class="cursor-pointer">Technical detail</summary><code translate="no" class="break-all">{{ $srvErr['detail'] }}</code></details>@endif</div>@endif
                                @if ($can['integrations'])<a class="text-xs underline" href="{{ route('admin.integrations.edit', ['id' => $s['instance']->id, 'return' => 'printing-servers']) }}">Test the connection</a>@endif
                            @endif
                        </td>
                        <td class="py-2 text-right">@if ($can['integrations'])<a class="underline" href="{{ route('admin.integrations.edit', ['id' => $s['instance']->id, 'return' => 'printing-servers']) }}">Edit</a>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
        <p class="mt-3 text-xs text-slate-500">Turning a server off or removing it never removes printers from PCs. A server that printers still use cannot be deleted.</p>
    </section>
    @include('admin.printing.partials.queues')
    @include('admin.printing.partials.server-setup')
    @include('admin.printing.partials.windows-shares')
</x-printing.page>
