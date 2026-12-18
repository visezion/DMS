{{--
    Modern view, Assets > Software inventory ("the app drawer"): every installed title is an app tile with a ring for its installs and a
    managed or unmanaged mark; unmanaged titles also sit in a "needs a look" tray, and the devices with the biggest footprint are a ranked
    list. Included by admin/assets/software-inventory.blade.php; reads $softwareRows, $unauthorizedRows, $devicesBySoftwareCount, $metrics
    and $searchQuery from that view. Same search (q) and Open Device links; the classic blocks stay in the page (data-asw-classic) and are
    hidden here.
--}}
@php
    $awMax = max(1, (int) collect($softwareRows)->max('installations'));
    $awFootMax = max(1, (int) collect($devicesBySoftwareCount)->max('software_count'));
@endphp
<section class="mu-only mu-ak mu-asw" data-mu-desk="assets-software" aria-label="Software inventory">
    <header class="mu-asw-head mu-lg" style="--i: 0">
        <div>
            <p class="mu-ak-eyebrow">Software Tracking</p>
            <h2 class="mu-ak-title">Installed software visibility</h2>
            <p class="mu-ak-sub">Detect installed software, identify unmanaged software, and use installation counts for manual license awareness.</p>
        </div>
        <form method="get" action="{{ route('admin.assets.software') }}" class="mu-asw-search" data-mu-search>
            <label><x-icon name="search" :size="16" /><input type="search" name="q" value="{{ $searchQuery }}" placeholder="Search software, publisher, version" aria-label="Search"></label>
            <button class="mu-ak-btn mu-ak-btn--primary" type="submit">Search</button>
        </form>
        <dl class="mu-asw-count" data-mu-metrics>
            <div><dt>Software Titles</dt><dd translate="no">{{ $metrics['software_titles_total'] }}</dd></div>
            <div><dt>Total Installations</dt><dd translate="no">{{ $metrics['software_installations_total'] }}</dd></div>
            <div><dt>Reporting Devices</dt><dd translate="no">{{ $metrics['software_devices_total'] }}</dd></div>
            <div data-s="warn"><dt>Unmanaged Titles</dt><dd translate="no">{{ $metrics['software_unauthorized_total'] }}</dd></div>
        </dl>
    </header>

    <div class="mu-asw-cols">
        <article class="mu-ak-glass mu-lg mu-asw-card" style="--i: 1">
            <h3>Software Installation Counts</h3>
            <p class="mu-ak-sub">Use install counts to compare against purchased licenses (manual process).</p>
            @if (count($softwareRows) === 0)
                <div class="mu-ak-empty"><x-icon name="package" :size="30" /><strong>No software inventory rows found.</strong></div>
            @else
                <ul class="mu-asw-tiles" data-mu-software>
                    @foreach ($softwareRows as $software)
                        @php $awPct = (int) round(100 * (int) $software['installations'] / $awMax); @endphp
                        <li class="mu-asw-tile" data-managed="{{ $software['managed'] ? 1 : 0 }}" style="--k: {{ min($loop->index, 24) }}">
                            <span class="mu-asw-ring" role="img" aria-label="{{ $awPct }}%"><svg viewBox="0 0 44 44" aria-hidden="true"><circle class="t" cx="22" cy="22" r="18" /><circle class="b" cx="22" cy="22" r="18" pathLength="100" stroke-dasharray="{{ $awPct }} 100" /></svg><b translate="no">{{ $software['installations'] }}</b></span>
                            <span class="mu-asw-tile__t">
                                <b translate="no">{{ $software['name'] }}</b>
                                <small translate="no">{{ $software['publisher'] !== '' ? $software['publisher'] : '-' }}</small>
                                <small>@if (! empty($software['versions']))<span translate="no">{{ implode(', ', array_slice($software['versions'], 0, 3)) }}</span>@else<span>Version unknown</span>@endif</small>
                            </span>
                            <span class="mu-asw-tile__m"><span class="mu-ak-pill"><i class="mu-ak-dot" data-s="{{ $software['managed'] ? 'ok' : 'warn' }}"></i> <span>{{ $software['managed'] ? 'Managed' : 'Unmanaged' }}</span></span> <small><b translate="no">{{ $software['devices'] }}</b> <span>Devices</span></small></span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </article>

        <aside class="mu-asw-side">
            <article class="mu-ak-glass mu-lg mu-asw-card" style="--i: 2">
                <h3>Unmanaged Software Signals</h3>
                @if (count($unauthorizedRows) === 0)
                    <div class="mu-ak-empty"><x-icon name="circle-check" :size="30" /><strong>No unmanaged software detected for current filter.</strong></div>
                @else
                    <ul class="mu-ak-group mu-asw-sig">
                        @foreach ($unauthorizedRows as $row)
                            <li><span><b translate="no">{{ $row['name'] }}</b><small><span>Installations</span> <span translate="no">{{ $row['installations'] }}</span> | <span>devices</span> <span translate="no">{{ $row['devices'] }}</span> | @if ($row['publisher'] !== '')<span translate="no">{{ $row['publisher'] }}</span>@else<span>Publisher unknown</span>@endif</small></span><i class="mu-ak-dot" data-s="warn"></i></li>
                        @endforeach
                    </ul>
                @endif
            </article>
        </aside>
    </div>

    <article class="mu-ak-glass mu-lg mu-asw-card" style="--i: 3">
        <h3>Clients with Highest Software Footprint</h3>
        @if (count($devicesBySoftwareCount) === 0)
            <div class="mu-ak-empty"><x-icon name="monitor" :size="30" /><strong>No device software inventory available yet.</strong></div>
        @else
            <ol class="mu-ak-group mu-asw-foot" data-mu-footprint>
                @foreach ($devicesBySoftwareCount as $client)
                    <li style="--k: {{ min($loop->index, 25) }}">
                        <span class="mu-asw-foot__n"><b translate="no">{{ $client->hostname }}</b><small><span>Last seen</span> @if ($client->last_seen_at)<span translate="no">{{ $client->last_seen_at->diffForHumans() }}</span>@else<span>never</span>@endif</small></span>
                        <span class="mu-asw-bar" aria-hidden="true"><i style="--w: {{ round(100 * (int) $client->software_count / $awFootMax) }}%"></i></span>
                        <b class="mu-asw-foot__c" translate="no">{{ $client->software_count }}</b>
                        <small class="mu-asw-foot__s"><span>Inventory Snapshot</span> @if ($client->inventory_updated_at !== '')<span translate="no">{{ $client->inventory_updated_at }}</span>@else<span>n/a</span>@endif</small>
                        <a class="mu-ak-btn mu-ak-btn--sm" href="{{ route('admin.devices.show', $client->id) }}">Open Device</a>
                    </li>
                @endforeach
            </ol>
        @endif
    </article>
</section>

<style>
    html[data-ui="modern"] [data-asw-classic] { display: none !important; }
    html[data-ui="modern"] .mu-asw-head { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 16px 24px; align-items: end; padding: 24px 28px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .mu-asw-head > div:first-child { display: grid; gap: 6px; }
    html[data-ui="modern"] .mu-asw-search { display: flex; gap: 8px; flex-wrap: wrap; }
    html[data-ui="modern"] .mu-asw-search label { display: flex; align-items: center; gap: 8px; padding: 0 14px; min-height: 38px; border-radius: 99px; background: rgba(0, 0, 0, .3); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-asw-search input { background: none; border: 0; outline: none; color: var(--lg-text); font: 500 14px var(--lg-font); width: 250px; max-width: 100%; }
    html[data-ui="modern"] .mu-asw-count { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; grid-column: 1 / -1; }
    html[data-ui="modern"] .mu-asw-count > div { padding: 12px 16px; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .25); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-asw-count dt { font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-asw-count dd { font-size: 28px; font-weight: 700; letter-spacing: -.035em; }
    html[data-ui="modern"] .mu-asw-count [data-s="warn"] dd { color: var(--lg-warn); }
    html[data-ui="modern"] .mu-asw-cols { display: grid; grid-template-columns: minmax(0, 2fr) minmax(260px, 1fr); gap: 16px; align-items: start; }
    html[data-ui="modern"] .mu-asw-side { display: grid; gap: 16px; }
    html[data-ui="modern"] .mu-asw-card { display: grid; gap: 12px; align-content: start; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .mu-asw-card h3 { font-size: 19px; font-weight: 700; letter-spacing: -.025em; }
    html[data-ui="modern"] .mu-asw-tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 10px; max-height: 620px; overflow: auto; padding: 2px; }
    html[data-ui="modern"] .mu-asw-tile { display: grid; grid-template-columns: 52px minmax(0, 1fr); gap: 12px; align-items: center; padding: 12px; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .22); border: 1px solid var(--lg-sep); transition: transform .4s var(--lg-spring), background .2s; animation: mu-ak-rise .5s var(--lg-spring) backwards; animation-delay: calc(var(--k, 0) * 28ms); }
    html[data-ui="modern"] .mu-asw-tile:hover { transform: scale(1.025); background: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .mu-asw-tile[data-managed="0"] { border-color: rgba(251, 191, 36, .35); }
    html[data-ui="modern"] .mu-asw-ring { position: relative; width: 52px; height: 52px; }
    html[data-ui="modern"] .mu-asw-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); fill: none; stroke-width: 4; stroke-linecap: round; }
    html[data-ui="modern"] .mu-asw-ring .t { stroke: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mu-asw-ring .b { stroke: #f4f4f5; animation: mu-asw-arc 1s var(--lg-spring) .3s backwards; }
    @keyframes mu-asw-arc { from { stroke-dasharray: 0 100; } }
    html[data-ui="modern"] .mu-asw-ring b { position: absolute; inset: 0; display: grid; place-items: center; font-size: 13px; }
    html[data-ui="modern"] .mu-asw-tile__t { display: grid; gap: 1px; min-width: 0; }
    html[data-ui="modern"] .mu-asw-tile__t b { font-size: 14px; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-asw-tile small, html[data-ui="modern"] .mu-asw-sig small, html[data-ui="modern"] .mu-asw-foot small { font-size: 11.5px; color: var(--lg-text-3); overflow-wrap: anywhere; display: block; }
    html[data-ui="modern"] .mu-asw-tile__m { grid-column: 1 / -1; display: flex; justify-content: space-between; align-items: center; gap: 8px; }
    html[data-ui="modern"] .mu-asw-tile__m small { display: inline; }
    html[data-ui="modern"] .mu-asw-sig > li { align-items: flex-start; }
    html[data-ui="modern"] .mu-asw-sig > li > span { display: grid; gap: 2px; min-width: 0; }
    html[data-ui="modern"] .mu-asw-foot > li { display: grid; grid-template-columns: minmax(0, 2fr) minmax(60px, 1.5fr) 40px minmax(0, 1.4fr) auto; gap: 12px; }
    html[data-ui="modern"] .mu-asw-foot__n { display: grid; min-width: 0; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-asw-foot__c { text-align: right; }
    html[data-ui="modern"] .mu-asw-bar { height: 6px; border-radius: 99px; background: rgba(255, 255, 255, .1); overflow: hidden; }
    html[data-ui="modern"] .mu-asw-bar i { display: block; height: 100%; width: var(--w); background: #d4d4d8; border-radius: inherit; transform-origin: 0 50%; animation: mu-ak-fill .9s var(--lg-spring) backwards; animation-delay: calc(.3s + var(--k, 0) * 30ms); }
    @media (max-width: 980px) { html[data-ui="modern"] .mu-asw-cols { grid-template-columns: minmax(0, 1fr); } html[data-ui="modern"] .mu-asw-count { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 720px) {
        html[data-ui="modern"] .mu-asw-head { padding: 18px; grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-asw-foot > li { grid-template-columns: minmax(0, 1fr) 36px; }
        html[data-ui="modern"] .mu-asw-foot__s { display: none; }
        html[data-ui="modern"] .mu-asw-foot .mu-asw-bar { grid-column: 1 / -1; order: 5; }
    }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mu-asw * { animation: none !important; } html[data-ui="modern"] .mu-asw-tile { animation: none; transition: none; } }
</style>
