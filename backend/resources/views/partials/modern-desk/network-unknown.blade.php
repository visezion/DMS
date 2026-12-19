{{--
    Modern view, Network > Unknown devices: a radar and an inbox. The radar sweeps while devices are waiting for a decision (blips) and shows a calm
    green rim when nothing is unknown. Every device is a row with the same actions as the classic table (How to enroll, Ignore, Create asset).
    Included by admin/network/unknown.blade.php; reads $unknown, $ignored, $assetsAvailable, $can, $canEnroll. Modern view only (.mu-only).
--}}
<section class="mu-only nt-root" data-mu-desk="network-unknown" aria-label="Unknown devices">
    <div class="nt-head nt-head--radar">
        <span class="nt-radar" aria-hidden="true" @if ($unknown->isEmpty()) data-clear @endif><i style="left: 62%; top: 24%"></i><i style="left: 30%; top: 62%; animation-delay: .7s"></i><i style="left: 70%; top: 66%; animation-delay: 1.3s"></i></span>
        <div>
            <p class="nt-eyebrow"><x-icon name="triangle-alert" :size="14" /> <span>Network</span></p>
            <h2>Unknown devices</h2>
            <p>Devices without the DMS agent</p>
            <p><span class="nt-chip" @if ($unknown->total() > 0) data-tone="warn" @else data-tone="ok" @endif><i></i><span>{{ $unknown->total() }} waiting</span></span></p>
        </div>
    </div>

    @if ($unknown->isEmpty())
        <div class="nt-empty nt-glass">
            <x-icon name="circle-check" :size="40" />
            <h3>Nothing unknown right now.</h3>
            <p>Every device seen on the network is known or ignored.</p>
        </div>
    @else
        <ul class="nt-inbox nt-glass" data-net-unknown>
            @foreach ($unknown as $a)
                <li style="--i: {{ $loop->index }}" data-unknown="{{ $a->ip }}" data-net-row>
                    <span class="nt-glyph" aria-hidden="true">{{ strtoupper(mb_substr((string) ($a->vendor ?: '?'), 0, 1)) }}</span>
                    <span class="nt-row__main">
                        <strong class="nt-mono" translate="no">{{ $a->ip }}</strong>
                        <span><span class="nt-mono" translate="no">{{ $a->mac }}</span> &middot; <span @if ($a->vendor) translate="no" @endif>{{ $a->vendor ?? 'unknown vendor' }}</span>@if ($a->hostname) &middot; <span translate="no">{{ $a->hostname }}</span>@endif &middot; <span>{{ $a->last_seen_at?->diffForHumans() }}</span></span>
                    </span>
                    <span class="nt-row__acts">
                        @if ($canEnroll)
                            <a class="nt-capsule" href="{{ route('admin.enroll-devices', array_filter(['ip' => $a->ip, 'mac' => $a->mac])) }}" title="Opens Enroll Devices: create the install command there and run it on this computer. Nothing is sent to it from here."><span>How to enroll</span></a>
                        @endif
                        @if ($can['manage'])
                            <form method="post" action="{{ route('admin.network.addresses.ignore', ['addressId' => $a->id]) }}">@csrf<button type="submit" class="nt-capsule"><span>Ignore</span></button></form>
                            @if ($assetsAvailable)
                                <form method="post" action="{{ route('admin.network.addresses.asset', ['addressId' => $a->id]) }}">@csrf<button type="submit" class="nt-capsule"><span>Create asset</span></button></form>
                            @endif
                        @endif
                    </span>
                </li>
            @endforeach
        </ul>
        <div>{{ $unknown->links() }}</div>
    @endif

    @if ($ignored->isNotEmpty())
        <details class="nt-fold nt-glass" data-net-ignored>
            <summary><span>Ignored</span><span class="nt-chip">{{ $ignored->count() }}</span></summary>
            <ul class="nt-rows">
                @foreach ($ignored as $a)
                    <li style="--i: {{ $loop->index }}">
                        <span class="nt-glyph" aria-hidden="true"><x-icon name="ban" :size="16" /></span>
                        <span class="nt-row__main"><strong class="nt-mono" translate="no">{{ $a->ip }}</strong><span class="nt-mono" translate="no">{{ $a->mac }}</span></span>
                        @if ($can['manage'])<form method="post" action="{{ route('admin.network.addresses.unignore', ['addressId' => $a->id]) }}">@csrf<button type="submit" class="nt-capsule"><span>List as unknown again</span></button></form>@endif
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
</section>
