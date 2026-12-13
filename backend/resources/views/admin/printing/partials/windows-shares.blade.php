@php
    $smbServers = \App\Models\ConnectorInstance::query()->where('connector', 'smb_print_server')->where('enabled', true)->orderBy('name')->get();
@endphp
<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-windows-shares-card>
    <h3 class="font-semibold text-slate-900">Shared printers of Windows and Samba print servers</h3>
    <p class="mt-1 text-sm text-slate-600">DMS can read the shared printers of a print server and add the ones you tick, so you do not type share names. This only reads; nothing is changed on the server. A Windows print server usually needs an account: add a username and password in the server settings.</p>
    @if ($smbServers->isEmpty())
        <p class="mt-3 text-sm text-slate-600" data-windows-shares-none>No Samba or Windows print server is connected yet.</p>
    @endif
    @foreach ($smbServers as $smb)
        <div class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 p-3" data-windows-shares-server="{{ $smb->id }}">
            <span class="font-medium text-slate-900" @if (! \App\Services\Printing\PrintStatusText::isDefaultServerName($smb->name)) translate="no" @endif>{{ \App\Services\Printing\PrintStatusText::serverName($smb->name) }} @if (trim((string) data_get($smb->config, 'host')) !== '')<span class="font-normal text-slate-600" translate="no">({{ data_get($smb->config, 'host') }})</span>@endif</span>
            @if ($can['manage'] ?? false)
                <x-ui.button size="sm" icon="list" :href="route('admin.printing.windows-shares', ['serverId' => $smb->id])">List shared printers</x-ui.button>
            @endif
        </div>
    @endforeach
</section>
