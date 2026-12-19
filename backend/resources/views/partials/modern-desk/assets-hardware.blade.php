{{--
    Modern view, Assets > Hardware inventory ("spec plates"): every device is a glass plate with the three things you compare before an
    upgrade: processor, memory and storage, each with a bar scaled against the largest machine on the page, and the snapshot age at the foot.
    Included by admin/assets/hardware-inventory.blade.php; reads $devices, $searchQuery and the $fmtBytes closure from that view. Same search
    form (q) and Open Device links; the classic block stays in the page (data-ahw-classic) and is hidden here.
--}}
@php
    $ahList = collect(method_exists($devices, 'items') ? $devices->items() : $devices);
    $ahMem = max(1, (int) $ahList->max('memory_total_bytes'));
    $ahDisk = max(1, (int) $ahList->max('disk_total_bytes'));
@endphp
<section class="mu-only mu-ak mu-ahw" data-mu-desk="assets-hardware" aria-label="Hardware inventory">
    <header class="mu-ahw-head" style="--i: 0">
        <div>
            <p class="mu-ak-eyebrow">Hardware Tracking</p>
            <h2 class="mu-ak-title">CPU, RAM, and storage inventory</h2>
            <p class="mu-ak-sub">Use this view to monitor endpoint hardware posture and spot recent changes in reported hardware profiles.</p>
        </div>
        <form method="get" action="{{ route('admin.assets.hardware') }}" class="mu-ahw-search" data-mu-search>
            <label><x-icon name="search" :size="16" /><input type="search" name="q" value="{{ $searchQuery }}" placeholder="Search host, serial, OS" aria-label="Search"></label>
            <button class="mu-ak-btn mu-ak-btn--primary" type="submit">Search</button>
        </form>
    </header>

    @if ($ahList->isEmpty())
        <div class="mu-ak-empty mu-lg" style="--i: 1"><x-icon name="cpu" :size="34" /><strong>No devices found for this filter.</strong></div>
    @else
        <ul class="mu-ahw-grid" data-mu-hardware>
            @foreach ($ahList as $device)
                @php $ahPresence = \App\Models\Device::presenceOf($device->status ?? null, $device->last_seen_at ?? null); @endphp
                <li class="mu-ahw-plate mu-lg" style="--i: {{ min($loop->index, 12) + 1 }}">
                    <div class="mu-ahw-plate__h">
                        <div>
                            <h3 translate="no">{{ $device->hostname }}</h3>
                            <p class="mu-ak-sub"><span translate="no">{{ $device->os_name }} {{ $device->os_version }}</span> <i aria-hidden="true">/</i> <span>SN:</span> <span translate="no">{{ $device->serial_number ?: 'n/a' }}</span></p>
                        </div>
                        <span class="mu-ak-pill"><i class="mu-ak-dot" data-s="{{ $ahPresence === 'online' ? 'ok' : ($ahPresence === 'pending' ? 'warn' : '') }}"></i> <span>{{ ucfirst((string) $ahPresence) }}</span></span>
                    </div>
                    <div class="mu-ahw-row">
                        <x-icon name="cpu" :size="18" />
                        <div>@if ($device->cpu_model !== '')<b translate="no">{{ $device->cpu_model }}</b>@else<b>Not reported</b>@endif
                            <small>{{ $device->cpu_cores > 0 ? $device->cpu_cores.' cores' : 'Core count unknown' }}</small></div>
                    </div>
                    <div class="mu-ahw-row">
                        <x-icon name="activity" :size="18" />
                        <div><b translate="no">{{ $fmtBytes($device->memory_total_bytes) }}</b><small>Total physical memory</small>
                            <span class="mu-ahw-bar" aria-hidden="true"><i style="--w: {{ round(100 * (int) $device->memory_total_bytes / $ahMem) }}%"></i></span></div>
                    </div>
                    <div class="mu-ahw-row">
                        <x-icon name="hard-drive" :size="18" />
                        <div><b><span translate="no">{{ $device->disk_count }}</span> <span>disk(s)</span></b><small><span translate="no">{{ $fmtBytes($device->disk_total_bytes) }}</span> <span>total capacity</span></small>
                            <span class="mu-ahw-bar" aria-hidden="true"><i style="--w: {{ round(100 * (int) $device->disk_total_bytes / $ahDisk) }}%"></i></span></div>
                    </div>
                    <div class="mu-ahw-foot">
                        <span>@if ($device->has_inventory)@if ($device->inventory_updated_at !== '')<b translate="no">{{ $device->inventory_updated_at }}</b>@else<b>reported</b>@endif <small>Last inventory sync</small>@else<b>No hardware snapshot</b>@endif
                            <small><span>Last seen</span> @if ($device->last_seen_at)<span translate="no">{{ $device->last_seen_at->diffForHumans() }}</span>@else<span>never</span>@endif</small></span>
                        <a class="mu-ak-btn mu-ak-btn--sm" href="{{ route('admin.devices.show', $device->id) }}"><span>Open Device</span> <x-icon name="arrow-right" :size="13" /></a>
                    </div>
                </li>
            @endforeach
        </ul>
        @if (method_exists($devices, 'links'))<div class="mu-ak-pager" style="--i: 2">{{ $devices->links() }}</div>@endif
    @endif
</section>

<style>
    html[data-ui="modern"] [data-ahw-classic] { display: none !important; }
    html[data-ui="modern"] .mu-ahw-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px; }
    html[data-ui="modern"] .mu-ahw-head > div { display: grid; gap: 6px; max-width: 700px; }
    html[data-ui="modern"] .mu-ahw-search { display: flex; gap: 8px; flex-wrap: wrap; }
    html[data-ui="modern"] .mu-ahw-search label { display: flex; align-items: center; gap: 8px; padding: 0 14px; min-height: 38px; border-radius: 99px; background: rgba(0, 0, 0, .3); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-ahw-search input { background: none; border: 0; outline: none; color: var(--lg-text); font: 500 14px var(--lg-font); width: 220px; max-width: 100%; }
    html[data-ui="modern"] .mu-ahw-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(330px, 1fr)); gap: 16px; }
    html[data-ui="modern"] .mu-ahw-plate { display: grid; gap: 14px; padding: 18px 20px; border-radius: var(--lg-r-xl); align-content: start; animation: mu-ak-rise .6s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 60ms); transition: transform .45s var(--lg-spring); }
    html[data-ui="modern"] .mu-ahw-plate:hover { transform: translateY(-4px); }
    html[data-ui="modern"] .mu-ahw-plate__h { display: flex; justify-content: space-between; gap: 10px; align-items: flex-start; }
    html[data-ui="modern"] .mu-ahw-plate__h h3 { font-size: 19px; font-weight: 700; letter-spacing: -.025em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-ahw-plate__h p { font-size: 12px; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-ahw-plate__h p i { opacity: .5; font-style: normal; }
    html[data-ui="modern"] .mu-ahw-row { display: flex; gap: 12px; align-items: flex-start; }
    html[data-ui="modern"] .mu-ahw-row > svg { flex: none; margin-top: 3px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-ahw-row > div { display: grid; gap: 3px; min-width: 0; flex: 1; }
    html[data-ui="modern"] .mu-ahw-row b { font-size: 15px; letter-spacing: -.01em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-ahw-row small, html[data-ui="modern"] .mu-ahw-foot small { font-size: 12px; color: var(--lg-text-3); display: block; }
    html[data-ui="modern"] .mu-ahw-bar { display: block; height: 5px; margin-top: 4px; border-radius: 99px; background: rgba(255, 255, 255, .1); overflow: hidden; }
    html[data-ui="modern"] .mu-ahw-bar i { display: block; height: 100%; width: var(--w); min-width: 3px; background: #e4e4e7; border-radius: inherit; transform-origin: 0 50%; animation: mu-ak-fill .9s var(--lg-spring) .3s backwards; }
    html[data-ui="modern"] .mu-ahw-foot { display: flex; justify-content: space-between; align-items: flex-end; gap: 10px; padding-top: 12px; border-top: 1px dashed var(--lg-sep); font-size: 13px; }
    @media (max-width: 560px) { html[data-ui="modern"] .mu-ahw-grid { grid-template-columns: minmax(0, 1fr); } }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mu-ahw-plate { animation: none; transition: none; } html[data-ui="modern"] .mu-ahw * { animation: none !important; } }
</style>
