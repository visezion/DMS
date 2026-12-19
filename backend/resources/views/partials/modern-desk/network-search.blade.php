{{--
    Modern view, Network > Find an address: Spotlight. One big capsule search field; the matches are grouped like Spotlight results (addresses seen on
    the network, then enrolled computers with that name). Same GET form and field name as the classic page. Included by admin/network/search.blade.php;
    reads $term, $results, $devices. Modern view only (.mu-only).
--}}
<section class="mu-only nt-root" data-mu-desk="network-search" aria-label="Find an address">
    <div class="nt-spot">
        <p class="nt-eyebrow"><x-icon name="search" :size="14" /> <span>Network</span></p>
        <h2>Find an address</h2>
        <form method="get" action="{{ route('admin.network.search') }}" class="nt-search nt-glass" role="search">
            <x-icon name="search" :size="20" />
            <input name="q" value="{{ $term }}" placeholder="192.168.10.7, aa:bb:cc, printer, HP" aria-label="Find by IP, MAC, name or vendor" autocomplete="off" @if ($term === '') autofocus @endif>
            <button type="submit" class="nt-capsule" data-primary><span>Search</span></button>
        </form>
        <p class="nt-hint">Searches the addresses seen on the network (IP, MAC, name, vendor) and the names of enrolled computers. An address appears here after a computer or a sweep has reported it.</p>
    </div>

    @if ($term !== '')
        @if ($results->isEmpty() && $devices->isEmpty())
            <div class="nt-empty nt-glass" data-search-empty>
                <x-icon name="search" :size="40" />
                <h3>Nothing found.</h3>
                <p><span>Searched for:</span> <span translate="no">{{ $term }}</span></p>
            </div>
        @endif
        @if ($results->isNotEmpty())
            <div class="nt-group">
                <h3>Addresses</h3>
                <ul class="nt-rows nt-glass" data-search-results>
                    @foreach ($results as $a)
                        <li style="--i: {{ $loop->index }}">
                            <span class="nt-glyph" aria-hidden="true">{{ strtoupper(mb_substr((string) ($a->vendor ?: '?'), 0, 1)) }}</span>
                            <span class="nt-row__main">
                                <strong class="nt-mono" translate="no">{{ $a->ip }}</strong>
                                <span><span class="nt-mono" translate="no">{{ $a->mac }}</span>@if ($a->vendor) &middot; <span translate="no">{{ $a->vendor }}</span>@endif @if ($a->hostname) &middot; <span translate="no">{{ $a->hostname }}</span>@endif</span>
                            </span>
                            <span class="nt-side">
                                <span class="nt-chip" @if ($a->device_id) data-tone="ok" @elseif ($a->status === 'unknown') data-tone="warn" @endif><i></i><span>{{ $a->device_id ? 'enrolled device' : $a->status }}</span></span>
                                <span>{{ $a->last_seen_at?->diffForHumans() }}</span>
                            </span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
        @if ($devices->isNotEmpty())
            <div class="nt-group">
                <h3>Enrolled computers with this name</h3>
                <ul class="nt-rows nt-glass" data-search-devices>
                    @foreach ($devices as $d)
                        <li style="--i: {{ $loop->index }}">
                            <span class="nt-glyph" aria-hidden="true"><x-icon name="monitor" :size="17" /></span>
                            <span class="nt-row__main"><a class="nt-row__link" href="{{ route('admin.devices.show', ['deviceId' => $d->id]) }}" translate="no">{{ $d->hostname }}</a><span>No address seen on the network yet.</span></span>
                            <x-icon name="arrow-right" :size="16" />
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    @endif
</section>
