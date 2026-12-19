<x-network.page title="Unknown devices" description="Devices without the DMS agent" help="Devices that were seen on the network but do not run the DMS agent. Decide what each one is.">
    @include('partials.modern-desk.network-unknown')
    <section class="ds-card" style="padding:1.25rem" data-net-classic>
        @if ($unknown->isEmpty())
            <x-ui.empty icon="circle-check" title="Nothing unknown right now." text="Every device seen on the network is known or ignored." />
        @else
            <div class="ds-table-wrap"><table class="ds-table">
                <thead><tr><th>Address</th><th>MAC</th><th>Vendor</th><th>Name</th><th>Last seen</th><th>What to do</th></tr></thead>
                <tbody>
                @foreach ($unknown as $a)
                    <tr data-unknown="{{ $a->ip }}">
                        <td class="py-1.5 pr-3 font-mono">{{ $a->ip }}</td><td class="pr-3 font-mono">{{ $a->mac }}</td><td class="pr-3">{{ $a->vendor ?? 'unknown vendor' }}</td><td class="pr-3" translate="no">{{ $a->hostname }}</td><td class="pr-3">{{ $a->last_seen_at?->diffForHumans() }}</td>
                        <td><div class="flex flex-wrap gap-1">
                            @if ($canEnroll)
                                {{-- Only opens the Enroll Devices page: nothing is sent to the device from here. --}}
                                <a class="ds-btn ds-btn--secondary ds-btn--sm" href="{{ route('admin.enroll-devices', array_filter(['ip' => $a->ip, 'mac' => $a->mac])) }}" title="Opens Enroll Devices: create the install command there and run it on this computer. Nothing is sent to it from here." data-enroll-help>How to enroll</a>
                            @endif
                            @if ($can['manage'])
                                <form method="post" action="{{ route('admin.network.addresses.ignore', ['addressId' => $a->id]) }}">@csrf<x-ui.button type="submit" size="sm">Ignore</x-ui.button></form>
                                @if ($assetsAvailable)
                                    <form method="post" action="{{ route('admin.network.addresses.asset', ['addressId' => $a->id]) }}">@csrf<x-ui.button type="submit" size="sm">Create asset</x-ui.button></form>
                                @endif
                            @endif
                        </div></td>
                    </tr>
                @endforeach
                </tbody></table></div>
            <div class="mt-3">{{ $unknown->links() }}</div>
        @endif
    </section>
    @if ($ignored->isNotEmpty())
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-net-classic>
            <h3 class="font-semibold text-slate-900">Ignored</h3>
            @foreach ($ignored as $a)
                <div class="mt-2 flex items-center justify-between text-sm"><span class="font-mono">{{ $a->ip }} {{ $a->mac }}</span>
                    @if ($can['manage'])<form method="post" action="{{ route('admin.network.addresses.unignore', ['addressId' => $a->id]) }}">@csrf<x-ui.button type="submit" size="sm">List as unknown again</x-ui.button></form>@endif</div>
            @endforeach
        </section>
    @endif
</x-network.page>
