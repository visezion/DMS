<x-printing.page title="PaperCut client" description="Put the PaperCut client on your PCs in three steps">
    <x-printing.papercut-health />
    @include('partials.modern-desk.printing-papercut')
    <div class="space-y-5" data-pk-classic>

    <section class="ds-card p-5" data-papercut-client-upload>
        <h3 class="ds-card__title"><x-icon name="upload" :size="16" /><span>1. Upload the PaperCut client</span></h3>
        <p class="mt-2 text-sm text-slate-600">DMS uses the client files of your own PaperCut server and ships nothing of PaperCut.</p>
        <ol class="mt-2 list-decimal space-y-1 pl-5 text-sm text-slate-700">
            <li><span>Open the client folder of your PaperCut server. Your PaperCut server shares it on the network as:</span> <code translate="no">\\papercut-server\PCClient\win</code><br><span>A PC where PaperCut's own installer put the client has the same files in its client folder, for example:</span> <code translate="no">C:\Program Files (x86)\PaperCut MF Client</code></li>
            <li>Zip the whole folder: right-click it, Send to, Compressed (zipped) folder.</li>
            <li>Upload the ZIP here. DMS checks that the MSI and all the files it needs are in it, reads the version and the server address, and makes the software package.</li>
        </ol>
        @if ($version !== null && $package !== null)
            <p class="mt-3 text-sm text-emerald-900" data-papercut-client-ready>
                <span>Ready:</span> <strong translate="no">{{ $package->name }} {{ $version->version }}</strong>.
                <a class="underline" href="{{ route('admin.packages.show', ['packageId' => $package->id]) }}">Open the package</a>
            </p>
            @unless ($madeHere)
                <p class="mt-1 text-sm text-amber-900" data-papercut-client-legacy>This package was not made on this page. Upload the client folder here so that DMS can install it.</p>
            @endunless
        @else
            <p class="mt-3 text-sm text-slate-600" data-papercut-client-none>No PaperCut client is uploaded yet.</p>
        @endif
        @if ($can['upload'])
            <form method="post" action="{{ route('admin.printing.papercut-client.upload') }}" enctype="multipart/form-data" class="mt-3 flex flex-wrap items-end gap-3">@csrf
                <label class="text-sm">ZIP of the client folder<input type="file" name="client_zip" accept=".zip" required class="mt-1 block rounded border {{ $errors->has('client_zip') ? 'border-rose-500' : 'border-transparent' }} text-sm"><x-printing.field-error name="client_zip" /></label>
                <x-ui.button variant="primary" type="submit" icon="upload">Upload and check</x-ui.button>
            </form>
        @endif
    </section>

    <section id="server" class="ds-card p-5" data-papercut-client-server>
        <h3 class="ds-card__title"><x-icon name="server" :size="16" /><span>2. The PaperCut server the client connects to</span></h3>
        <p class="mt-2 text-sm text-slate-600">Read from the ZIP. Change it only if the PCs must reach PaperCut at another address.</p>
        @if ($server === null && $serverFromConnector !== '')
            <p class="mt-1 text-sm text-slate-600"><span>Not set here: the address of the PaperCut connection is used:</span> <strong translate="no">{{ $serverFromConnector }}</strong></p>
        @endif
        <form method="post" action="{{ route('admin.printing.papercut-client.server') }}" class="mt-3 grid gap-3 sm:grid-cols-4">@csrf
            <label class="text-sm">Server name<input name="server_name" value="{{ old('server_name', $server['server-name'] ?? '') }}" maxlength="253" class="mt-1 block w-full rounded {{ $errors->has('server_name') ? 'border-rose-500' : 'border-slate-300' }} text-sm" placeholder="papercut.example.org" @disabled(! $can['manage'])><x-printing.field-error name="server_name" /></label>
            <label class="text-sm">IP address<input name="server_ip" value="{{ old('server_ip', $server['server-ip'] ?? '') }}" maxlength="253" class="mt-1 block w-full rounded {{ $errors->has('server_ip') ? 'border-rose-500' : 'border-slate-300' }} text-sm" placeholder="10.0.0.10" @disabled(! $can['manage'])><x-printing.field-error name="server_ip" /></label>
            <label class="text-sm">Port<input name="server_port" type="number" min="1" max="65535" value="{{ old('server_port', $server['server-port'] ?? '9191') }}" class="mt-1 block w-full rounded {{ $errors->has('server_port') ? 'border-rose-500' : 'border-slate-300' }} text-sm" @disabled(! $can['manage'])><x-printing.field-error name="server_port" /></label>
            @if ($can['manage'])<div class="flex items-end"><x-ui.button type="submit">Save</x-ui.button></div>@endif
        </form>
        <p class="mt-2 text-xs text-slate-500"><span>The ZIP already contains these values, so a fresh install uses them. When printing is turned on, DMS also keeps them in the client's config.properties on each PC (agent 1.10.0 or newer).</span>@unless ($printingOn) <span>Printing is turned off now.</span>@endunless</p>
    </section>

    <section id="groups" class="ds-card p-5" data-papercut-client-deploy>
        <h3 class="ds-card__title"><x-icon name="monitor" :size="16" /><span>3. Install on PCs</span></h3>
        <p class="mt-2 text-sm text-slate-600">Tick the groups. Every PC in them gets the client, and PCs that join these groups later get it too. The client then starts for every user who signs in.</p>
        @if ($version === null || ! $madeHere)
            <p class="mt-2 text-sm text-slate-600">Upload the client first (step 1).</p>
        @elseif (count($groups) === 0)
            <p class="mt-2 text-sm text-slate-600">There are no groups yet. <a class="underline" href="{{ route('admin.groups.create-page') }}">Create a group</a></p>
        @else
            <form method="post" action="{{ route('admin.printing.papercut-client.deploy') }}" class="mt-3 space-y-3">@csrf
                <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($groups as $g)
                        <label class="flex items-center gap-2 text-sm" data-papercut-client-group="{{ $g['id'] }}">
                            <input type="checkbox" name="group_ids[]" value="{{ $g['id'] }}" @disabled($g['assigned'] || ! $can['install'])>
                            <span translate="no">{{ $g['name'] }}</span>
                            <span class="text-xs text-slate-500">{{ $g['members'] }} PC(s)</span>
                            @if ($g['assigned'])<x-ui.badge tone="success" label="Has it" />@endif
                        </label>
                    @endforeach
                </div>
                <x-printing.field-error name="group_ids" />
                @if ($can['install'])<x-ui.button variant="primary" type="submit" icon="download">Install on the ticked groups</x-ui.button>@endif
            </form>
        @endif

        @if (count($status) > 0)
            <div class="mt-4 overflow-x-auto"><table class="min-w-full text-sm" data-papercut-client-status>
                <thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3">Group</th><th class="py-2 pr-3">Installed</th><th class="py-2 pr-3">Failed</th><th class="py-2 pr-3">Waiting</th><th class="py-2 pr-3">Why it failed</th></tr></thead>
                <tbody>
                @foreach ($status as $row)
                    <tr class="border-t border-slate-100">
                        <td class="py-2 pr-3"><a class="underline" translate="no" href="{{ route('admin.groups.show', ['groupId' => $row['group']->id]) }}">{{ $row['group']->name }}</a></td>
                        <td class="py-2 pr-3">{{ $row['installed'] }}</td>
                        <td class="py-2 pr-3">{{ $row['failed'] }}</td>
                        <td class="py-2 pr-3">{{ $row['waiting'] }}</td>
                        <td class="py-2 pr-3 text-xs text-slate-600">@foreach ($row['failures'] as $f)<div translate="no">{{ $f }}</div>@endforeach</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <p class="mt-2 text-xs text-slate-500">To take the client off the PCs of a group, open the group and remove the package there: DMS then uninstalls it.</p>
        @endif
    </section>
    </div>
</x-printing.page>
