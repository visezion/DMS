<x-network.page title="Unknown devices" description="Devices without the DMS agent" help="Devices that were seen on the network but do not run the DMS agent. Decide what each one is.">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        @if ($unknown->isEmpty())
            <p class="text-sm text-slate-600">Nothing unknown right now.</p>
        @else
            <div class="overflow-x-auto"><table class="w-full text-left text-sm">
                <thead class="text-xs uppercase tracking-wide text-slate-500"><tr><th class="py-1 pr-3">Address</th><th class="pr-3">MAC</th><th class="pr-3">Vendor</th><th class="pr-3">Name</th><th class="pr-3">Last seen</th><th>What to do</th></tr></thead>
                <tbody>
                @foreach ($unknown as $a)
                    <tr class="border-t border-slate-100" data-unknown="{{ $a->ip }}">
                        <td class="py-1.5 pr-3 font-mono">{{ $a->ip }}</td><td class="pr-3 font-mono">{{ $a->mac }}</td><td class="pr-3">{{ $a->vendor ?? 'unknown vendor' }}</td><td class="pr-3" translate="no">{{ $a->hostname }}</td><td class="pr-3">{{ $a->last_seen_at?->diffForHumans() }}</td>
                        <td class="flex flex-wrap gap-1 py-1">
                            @if ($canEnroll)
                                {{-- Only opens the Enroll Devices page: nothing is sent to the device from here. --}}
                                <a class="pr-btn pr-btn-secondary pr-btn-sm" href="{{ route('admin.enroll-devices', array_filter(['ip' => $a->ip, 'mac' => $a->mac])) }}" title="Opens Enroll Devices: create the install command there and run it on this computer. Nothing is sent to it from here." data-enroll-help>How to enroll</a>
                            @endif
                            @if ($can['manage'])
                                <form method="post" action="{{ route('admin.network.addresses.ignore', ['addressId' => $a->id]) }}">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Ignore</button></form>
                                @if ($assetsAvailable)
                                    <form method="post" action="{{ route('admin.network.addresses.asset', ['addressId' => $a->id]) }}">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Create asset</button></form>
                                @endif
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody></table></div>
            <div class="mt-3">{{ $unknown->links() }}</div>
        @endif
    </section>
    @if ($ignored->isNotEmpty())
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 class="font-semibold text-slate-900">Ignored</h3>
            @foreach ($ignored as $a)
                <div class="mt-2 flex items-center justify-between text-sm"><span class="font-mono">{{ $a->ip }} {{ $a->mac }}</span>
                    @if ($can['manage'])<form method="post" action="{{ route('admin.network.addresses.unignore', ['addressId' => $a->id]) }}">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">List as unknown again</button></form>@endif</div>
            @endforeach
        </section>
    @endif
</x-network.page>
