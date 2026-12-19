<x-remote.page title="Computer links" description="Match remote tools to computers" help="Which entry in the remote tool belongs to which DMS computer. Automatic matches are only suggestions; nobody can connect through one until a person confirms it.">
    @php
        $confirmedCount = $links->where('status', 'confirmed')->count();
        $suggestedCount = $links->count() - $confirmedCount;
    @endphp
    @include('partials.modern-desk.remote-links')
    <section class="ds-stats" data-rm-classic>
        <x-ui.stat label="Computer links" :value="$links->count()" icon="link" noTranslate />
        <x-ui.stat label="Confirmed" :value="$confirmedCount" icon="circle-check" noTranslate />
        <x-ui.stat label="Suggested, needs your check" :value="$suggestedCount" icon="triangle-alert" :tone="$suggestedCount > 0 ? 'warning' : null" noTranslate />
    </section>

    @if ($can['start'])
        <x-ui.card title="Find matches" icon="search">
            @if ($available === [])
                <p class="text-sm text-slate-600">No remote tool is switched on yet. Add one under Settings, Integrations.</p>
                <div class="mt-3"><x-ui.button variant="primary" icon="plug" :href="route('admin.integrations.index')">Integrations</x-ui.button></div>
            @endif
            <div class="flex flex-wrap gap-2">
                @foreach ($available as $id => $a)
                    @if ($id === 'meshcentral')
                        <form method="post" action="{{ route('admin.remote.links.match', ['provider' => $id]) }}">@csrf<button class="ds-btn ds-btn--primary" type="submit">Match MeshCentral devices by name, MAC address and serial number</button></form>
                    @endif
                @endforeach
            </div>
            <p class="mt-2 text-xs text-slate-500">Guacamole and RustDesk links are set on each computer's page (address or RustDesk ID).</p>
        </x-ui.card>
    @endif

    <x-ui.card title="Computer links" icon="link" flush data-remote-links data-rm-classic>
        @if ($links->isEmpty())
            <x-ui.empty icon="link" title="No links yet" text="Match a remote tool to your computers, or set a link on a computer's page." />
        @else
            <div class="ds-table-wrap">
                <table class="ds-table">
                    <thead><tr><th>Computer</th><th>Tool</th><th>Entry in the tool</th><th>Matched by</th><th>State</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($links as $l)
                            <tr data-link-row>
                                <td><a class="underline" href="{{ route('admin.devices.show', ['deviceId' => $l->device_id]) }}">{{ $devices[$l->device_id] ?? 'Removed computer' }}</a></td>
                                <td><span translate="no">{{ ucfirst($l->provider) }}</span></td>
                                <td><span translate="no">{{ $l->external_name ?: $l->external_id }}</span></td>
                                <td>{{ $l->match_method }}</td>
                                <td>
                                    @if ($l->status === 'confirmed')<x-ui.badge tone="success" label="Confirmed" />@else<x-ui.badge tone="warning" label="Suggested, needs your check" />@endif
                                </td>
                                <td>
                                    <div class="flex flex-wrap gap-2">
                                    @if ($can['start'])
                                        @if ($l->status !== 'confirmed')<form method="post" action="{{ route('admin.remote.links.confirm', ['id' => $l->id]) }}">@csrf<button class="ds-btn ds-btn--primary ds-btn--sm" type="submit">Confirm</button></form>@endif
                                        <form method="post" action="{{ route('admin.remote.links.remove', ['id' => $l->id]) }}">@csrf<button class="ds-btn ds-btn--secondary ds-btn--sm" type="submit">Remove</button></form>
                                    @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-ui.card>
</x-remote.page>
