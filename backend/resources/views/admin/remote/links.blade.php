<x-remote.page title="Computer links" description="Match remote tools to computers" help="Which entry in the remote tool belongs to which DMS computer. Automatic matches are only suggestions; nobody can connect through one until a person confirms it.">
    @if ($can['start'])
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 class="text-lg font-semibold text-slate-900">Find matches</h3>
            @if ($available === [])
                <p class="mt-1 text-sm text-slate-600">No remote tool is switched on yet. Add one under Settings, Integrations.</p>
            @endif
            <div class="mt-2 flex flex-wrap gap-2">
                @foreach ($available as $id => $a)
                    @if ($id === 'meshcentral')
                        <form method="post" action="{{ route('admin.remote.links.match', ['provider' => $id]) }}">@csrf<button class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm" type="submit">Match MeshCentral devices by name, MAC address and serial number</button></form>
                    @endif
                @endforeach
            </div>
            <p class="mt-2 text-xs text-slate-500">Guacamole and RustDesk links are set on each computer's page (address or RustDesk ID).</p>
        </section>
    @endif
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-remote-links>
        @if ($links->isEmpty())
            <p class="text-sm text-slate-600">No links yet.</p>
        @else
            <table class="min-w-full text-sm">
                <thead><tr class="text-left text-xs uppercase tracking-wide text-slate-500"><th class="py-2 pr-3">Computer</th><th class="pr-3">Tool</th><th class="pr-3">Entry in the tool</th><th class="pr-3">Matched by</th><th class="pr-3">State</th><th></th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($links as $l)
                        <tr data-link-row>
                            <td class="py-2 pr-3"><a class="underline" href="{{ route('admin.devices.show', ['deviceId' => $l->device_id]) }}">{{ $devices[$l->device_id] ?? 'Removed computer' }}</a></td>
                            <td class="pr-3">{{ ucfirst($l->provider) }}</td>
                            <td class="pr-3">{{ $l->external_name ?: $l->external_id }}</td>
                            <td class="pr-3">{{ $l->match_method }}</td>
                            <td class="pr-3">{{ $l->status === 'confirmed' ? 'Confirmed' : 'Suggested, needs your check' }}</td>
                            <td class="flex gap-2 py-2">
                                @if ($can['start'])
                                    @if ($l->status !== 'confirmed')<form method="post" action="{{ route('admin.remote.links.confirm', ['id' => $l->id]) }}">@csrf<button class="rounded border border-emerald-400 px-2 py-1 text-xs text-emerald-800" type="submit">Confirm</button></form>@endif
                                    <form method="post" action="{{ route('admin.remote.links.remove', ['id' => $l->id]) }}">@csrf<button class="rounded border border-slate-300 px-2 py-1 text-xs" type="submit">Remove</button></form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>
</x-remote.page>
