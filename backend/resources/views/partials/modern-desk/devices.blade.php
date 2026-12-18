{{--
    Modern view, Devices: the "Fleet wall", a mission-control wall. Included by admin/devices.blade.php, so it reads that view's
    $devices (the current page), $fleetTotal, $statusFilter. Real data only: every tile is a device of this page, colored by
    Device::presence(). The capsules link to the page's own status filter (?status=), the tiles to the device page, like the cards below.
    Shown only in the modern view (.mu-only). The classic number row is hidden there because the ring and capsules show the same numbers;
    the search, filters, bulk actions, cards, list and pagination stay.
--}}
@php
    $muPage = $devices->getCollection();
    $muTones = ['online' => 'online', 'offline' => 'offline', 'pending' => 'pending', 'quarantined' => 'quarantined'];
    $muCounts = ['online' => 0, 'offline' => 0, 'pending' => 0, 'quarantined' => 0];
    foreach ($muPage as $muD) {
        $muS = $muD->presence();
        $muCounts[$muS] = ($muCounts[$muS] ?? 0) + 1;
    }
    $muPageN = $muPage->count();
    $muPct = $muPageN > 0 ? (int) round($muCounts['online'] * 100 / $muPageN) : 0;
    $muKeep = array_filter(request()->only(['q', 'sort', 'dir']), fn ($v) => is_string($v) && $v !== '');
    $muActive = (string) ($statusFilter ?? '');
    $muSegs = [];
    $muStart = 0.0;
    foreach ($muCounts as $muKey => $muN) {
        if ($muN > 0 && $muPageN > 0) {
            $muLen = $muN * 100 / $muPageN;
            $muSegs[] = ['tone' => $muKey, 'len' => round(max(0.5, $muLen - ($muPageN > $muN ? 1.4 : 0)), 2), 'start' => round($muStart, 2)];
            $muStart += $muLen;
        }
    }
@endphp

<section class="mu-only mu-desk-devices" data-mu-desk="devices" aria-label="Fleet wall">
    <header class="mu-devices-head">
        <span class="mu-devices-head__icon"><x-icon name="activity" :size="22" /></span>
        <div class="mu-devices-head__text">
            <h2>Fleet wall</h2>
            <p>Every PC on this page, live. Hover a screen for details, click to open it.</p>
        </div>
        <span class="mu-devices-live"><span class="mu-devices-live__dot"></span> <span>Live</span></span>
        <a class="mu-devices-enroll" href="{{ route('admin.enroll-devices') }}"><x-icon name="plus" :size="15" /> <span>Enroll New Device</span></a>
    </header>

    <aside class="mu-devices-side">
        <div class="mu-devices-ring" role="img" aria-label="Status ring">
            <svg viewBox="0 0 120 120" aria-hidden="true" focusable="false">
                <circle class="mu-devices-ring__track" cx="60" cy="60" r="48" pathLength="100" />
                @foreach ($muSegs as $seg)
                    <circle class="mu-devices-ring__seg" data-tone="{{ $seg['tone'] }}" cx="60" cy="60" r="48" pathLength="100" stroke-dasharray="{{ $seg['len'] }} 100" stroke-dashoffset="-{{ $seg['start'] }}" style="--mu-d: {{ $loop->index }}" />
                @endforeach
            </svg>
            <span class="mu-devices-ring__mid"><strong translate="no">{{ $muPct }}%</strong><span>Online</span></span>
        </div>
        <ul class="mu-devices-total">
            <li><span>On this page</span> <strong translate="no">{{ $muPageN }}</strong></li>
            <li><span>Total Fleet</span> <strong translate="no">{{ $fleetTotal ?? $devices->total() }}</strong></li>
        </ul>
    </aside>

    <div class="mu-devices-main">
        <nav class="mu-devices-caps" aria-label="Status filters">
            <a class="mu-devices-cap" data-tone="all" href="{{ route('admin.devices', $muKeep) }}" @if ($muActive === '') aria-current="true" @endif><span class="mu-devices-cap__dot"></span> <span>All statuses</span> <strong translate="no">{{ $muPageN }}</strong></a>
            @foreach (['online' => 'Online', 'offline' => 'Offline', 'pending' => 'Pending', 'quarantined' => 'Quarantined'] as $capKey => $capLabel)
                <a class="mu-devices-cap" data-tone="{{ $capKey }}" href="{{ route('admin.devices', $muKeep + ['status' => $capKey]) }}" @if ($muActive === $capKey) aria-current="true" @endif><span class="mu-devices-cap__dot"></span> <span>{{ $capLabel }}</span> <strong translate="no">{{ $muCounts[$capKey] }}</strong></a>
            @endforeach
        </nav>

        <div class="mu-devices-wall" data-mu-devices-wall>
            <span class="mu-devices-wall__bg" aria-hidden="true"><span class="mu-devices-wall__sweep"></span></span>
            @forelse ($muPage as $muDev)
                @php
                    $muSt = $muDev->presence();
                    $muOs = trim($muDev->os_name.' '.$muDev->os_version);
                @endphp
                <a class="mu-devices-tile" data-tone="{{ $muSt }}" href="{{ route('admin.devices.show', $muDev->id) }}" style="--i: {{ $loop->index }}">
                    <span class="mu-devices-tile__screen"><x-icon name="monitor" :size="22" /></span>
                    <span class="mu-devices-tile__stand" aria-hidden="true"></span>
                    <strong class="mu-devices-tile__name" translate="no">{{ $muDev->hostname }}</strong>
                    <span class="mu-devices-tip" role="tooltip">
                        <strong translate="no">{{ $muDev->hostname }}</strong>
                        <span class="mu-devices-tip__row"><span class="mu-devices-cap__dot" data-tone="{{ $muSt }}"></span> <span>{{ \App\Support\Admin\JobTypeLabel::statusLabel($muSt) }}</span></span>
                        @if ($muOs !== '')<span class="mu-devices-tip__row" translate="no">{{ $muOs }}</span>@endif
                        <span class="mu-devices-tip__row"><span>Last Check-in</span>: <span>{{ $muDev->last_seen_at ? $muDev->last_seen_at->diffForHumans() : 'never' }}</span></span>
                    </span>
                </a>
            @empty
                <p class="mu-devices-wall__empty"><x-icon name="activity" :size="20" /> <span>No devices on this page</span></p>
            @endforelse
        </div>
    </div>
</section>

<script>
    (function () {
        // Tooltips that would run off the wall open towards the inside.
        document.querySelectorAll('[data-mu-devices-wall]').forEach(function (wall) {
            if (wall.dataset.muReady) return;
            wall.dataset.muReady = '1';
            var place = function (e) {
                var tile = e.target.closest ? e.target.closest('.mu-devices-tile') : null;
                if (!tile) return;
                var w = wall.getBoundingClientRect(), t = tile.getBoundingClientRect();
                tile.dataset.edge = t.left - w.left < 110 ? 'left' : (w.right - t.right < 110 ? 'right' : '');
                tile.dataset.vert = t.top - w.top < 120 ? 'down' : '';
            };
            wall.addEventListener('pointerover', place);
            wall.addEventListener('focusin', place);
        });
    })();
</script>

<style>
    {{-- The ring and the capsules show the number row of the classic page, so only that row is hidden. --}}
    html[data-ui="modern"] body.admin-layout-shell[data-mu-app="devices"] .ds-stats { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-devices {
        --mu-on: 52, 211, 153; --mu-off: 124, 141, 163; --mu-pen: 251, 191, 36; --mu-qua: 251, 113, 133;
        display: grid !important; gap: 14px 18px; margin-bottom: 20px; color: #f1f3f6; position: relative;
        grid-template-columns: 220px minmax(0, 1fr); grid-template-areas: "head head" "side main";
        padding: 18px; border-radius: 20px; border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(255, 255, 255, .38);
        background: rgba(34, 38, 48, .42); -webkit-backdrop-filter: blur(22px) saturate(1.2); backdrop-filter: blur(22px) saturate(1.2);
        box-shadow: 0 24px 60px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .18);
        animation: mu-devices-boot .6s cubic-bezier(.2, .8, .2, 1) backwards;
    }
    @keyframes mu-devices-boot { from { opacity: 0; transform: translateY(16px) scale(.985); clip-path: inset(0 0 100% 0 round 20px); } to { opacity: 1; transform: none; clip-path: inset(-80px -80px -80px -80px round 20px); } }
    html[data-ui="modern"] .mu-desk-devices h2 { margin: 0; font-size: 1.35rem; font-weight: 650; color: #f8fafc; letter-spacing: -.01em; }
    html[data-ui="modern"] .mu-desk-devices a:is(:link, :visited) { color: inherit !important; text-decoration: none; }

    {{-- Head --}}
    html[data-ui="modern"] .mu-devices-head { grid-area: head; display: flex; align-items: center; gap: 14px; flex-wrap: wrap; }
    html[data-ui="modern"] .mu-devices-head__icon { display: grid; place-items: center; width: 46px; height: 46px; border-radius: 13px; color: #fff; background: rgba(255, 255, 255, .12); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .4), inset 0 0 0 1px rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mu-devices-head__text p { margin: 2px 0 0; font-size: 13.5px; color: rgba(255, 255, 255, .68); }
    html[data-ui="modern"] .mu-devices-live { margin-left: auto; display: inline-flex; align-items: center; gap: 8px; padding: 5px 13px; border-radius: 99px; font-size: 13px; color: rgba(255, 255, 255, .88); border: 1px solid rgba(255, 255, 255, .18); background: rgba(255, 255, 255, .07); }
    html[data-ui="modern"] .mu-devices-live__dot { width: 8px; height: 8px; border-radius: 50%; background: rgb(var(--mu-on)); animation: mu-devices-blink 1.4s ease-in-out infinite; }
    @keyframes mu-devices-blink { 50% { opacity: .3; transform: scale(.7); } }
    html[data-ui="modern"] .mu-devices-enroll { display: inline-flex; align-items: center; gap: 7px; padding: 7px 14px; border-radius: 99px; font-size: 13px; font-weight: 600; color: #fff !important; background: rgba(255, 255, 255, .16); border: 1px solid rgba(255, 255, 255, .34); border-top-color: rgba(255, 255, 255, .6); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .3); transition: transform .18s, background .18s; }
    html[data-ui="modern"] .mu-devices-enroll:hover { transform: translateY(-2px); background: rgba(255, 255, 255, .26); }

    {{-- Ring --}}
    html[data-ui="modern"] .mu-devices-side { grid-area: side; display: grid; gap: 16px; align-content: start; justify-items: center; padding: 16px 12px; border-radius: 16px; background: rgba(255, 255, 255, .05); border: 1px solid rgba(255, 255, 255, .12); border-top-color: rgba(255, 255, 255, .24); }
    html[data-ui="modern"] .mu-devices-ring { position: relative; display: grid; place-items: center; width: 170px; height: 170px; }
    html[data-ui="modern"] .mu-devices-ring svg { position: absolute; inset: 0; width: 100%; height: 100%; transform: rotate(-90deg); }
    html[data-ui="modern"] .mu-devices-ring circle { fill: none; stroke-width: 9; stroke-linecap: butt; }
    html[data-ui="modern"] .mu-devices-ring__track { stroke: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .mu-devices-ring__seg { animation: mu-devices-ring-in 1.1s cubic-bezier(.2, .8, .2, 1) both; animation-delay: calc(.2s + var(--mu-d, 0) * .18s); }
    html[data-ui="modern"] .mu-devices-ring__seg[data-tone="online"] { stroke: rgba(255, 255, 255, .95); }
    html[data-ui="modern"] .mu-devices-ring__seg[data-tone="offline"] { stroke: rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .mu-devices-ring__seg[data-tone="pending"] { stroke: rgba(255, 255, 255, .62); }
    html[data-ui="modern"] .mu-devices-ring__seg[data-tone="quarantined"] { stroke: rgba(255, 255, 255, .42); }
    @keyframes mu-devices-ring-in { from { stroke-dasharray: 0 100; } }
    html[data-ui="modern"] .mu-devices-ring__mid { position: relative; display: grid; justify-items: center; }
    html[data-ui="modern"] .mu-devices-ring__mid strong { font-size: 2.1rem; line-height: 1.1; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-devices-ring__mid span { font-size: 13px; color: rgba(255, 255, 255, .68); }
    html[data-ui="modern"] .mu-devices-total { list-style: none; margin: 0; padding: 0; width: 100%; display: grid; gap: 8px; }
    html[data-ui="modern"] .mu-devices-total li { display: flex; justify-content: space-between; font-size: 13.5px; color: rgba(255, 255, 255, .8); padding: 7px 10px; border-radius: 10px; background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mu-devices-total strong { color: #fff; font-variant-numeric: tabular-nums; }

    {{-- Capsules --}}
    html[data-ui="modern"] .mu-devices-main { grid-area: main; display: grid; gap: 12px; min-width: 0; align-content: start; }
    html[data-ui="modern"] .mu-devices-caps { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-devices-cap { display: inline-flex; align-items: center; gap: 8px; padding: 6px 14px; border-radius: 99px; font-size: 13.5px; color: rgba(255, 255, 255, .88); border: 1px solid rgba(255, 255, 255, .16); background: rgba(255, 255, 255, .04); transition: transform .18s, border-color .18s, background .18s, box-shadow .18s; }
    html[data-ui="modern"] .mu-devices-cap strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-devices-cap:hover { transform: translateY(-2px); background: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .mu-devices-cap[aria-current="true"] { color: #fff; border-color: rgba(255, 255, 255, .4); border-top-color: rgba(255, 255, 255, .7); background: rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mu-devices-cap__dot { display: inline-block; flex: none; width: 9px; height: 9px; border-radius: 50%; background: rgba(255, 255, 255, .85); }
    html[data-ui="modern"] .mu-desk-devices [data-tone="online"].mu-devices-cap__dot, html[data-ui="modern"] .mu-devices-cap[data-tone="online"] .mu-devices-cap__dot { background: rgb(var(--mu-on)); }
    html[data-ui="modern"] .mu-desk-devices [data-tone="offline"].mu-devices-cap__dot, html[data-ui="modern"] .mu-devices-cap[data-tone="offline"] .mu-devices-cap__dot { background: rgb(var(--mu-off)); box-shadow: none; }
    html[data-ui="modern"] .mu-desk-devices [data-tone="pending"].mu-devices-cap__dot, html[data-ui="modern"] .mu-devices-cap[data-tone="pending"] .mu-devices-cap__dot { background: rgb(var(--mu-pen)); }
    html[data-ui="modern"] .mu-desk-devices [data-tone="quarantined"].mu-devices-cap__dot, html[data-ui="modern"] .mu-devices-cap[data-tone="quarantined"] .mu-devices-cap__dot { background: rgb(var(--mu-qua)); }

    {{-- The wall --}}
    html[data-ui="modern"] .mu-devices-wall {
        position: relative; display: grid; grid-template-columns: repeat(auto-fill, minmax(104px, 1fr)); gap: 14px 10px; padding: 18px 14px 20px;
        border-radius: 16px; border: 1px solid rgba(255, 255, 255, .14); border-top-color: rgba(255, 255, 255, .28); background: rgba(255, 255, 255, .05); min-height: 150px;
        animation: mu-devices-wall-in .9s ease backwards .15s;
    }
    @keyframes mu-devices-wall-in { from { clip-path: inset(0 100% 0 0); } to { clip-path: inset(-60px -60px -60px -60px); } }
    html[data-ui="modern"] .mu-devices-wall__bg { position: absolute; inset: 0; border-radius: inherit; overflow: hidden; pointer-events: none;
        background: repeating-linear-gradient(0deg, rgba(255, 255, 255, .05) 0 1px, transparent 1px 34px), repeating-linear-gradient(90deg, rgba(255, 255, 255, .05) 0 1px, transparent 1px 34px); }
    html[data-ui="modern"] .mu-devices-wall__sweep { position: absolute; left: 50%; top: 50%; width: 220%; aspect-ratio: 1; margin: -110% 0 0 -110%; border-radius: 50%;
        background: conic-gradient(from 0deg, rgba(255, 255, 255, 0) 0deg, rgba(255, 255, 255, 0) 300deg, rgba(255, 255, 255, .06) 350deg, rgba(255, 255, 255, .14) 360deg); animation: mu-devices-spin 9s linear infinite; }
    @keyframes mu-devices-spin { to { transform: rotate(360deg); } }
    html[data-ui="modern"] .mu-devices-wall__empty { grid-column: 1 / -1; align-self: center; justify-self: center; display: flex; align-items: center; gap: 10px; margin: 0; color: rgba(255, 255, 255, .68); font-size: 14px; position: relative; }

    {{-- A tile is a small screen on a stand --}}
    html[data-ui="modern"] .mu-devices-tile { position: relative; display: grid; justify-items: center; gap: 0; padding: 4px 2px; border-radius: 12px; outline: none; --t: var(--mu-off);
        animation: mu-devices-pop .5s cubic-bezier(.2, 1.3, .3, 1) both; animation-delay: calc(.35s + var(--i, 0) * 28ms); transition: transform .2s; }
    html[data-ui="modern"] .mu-devices-tile[data-tone="online"] { --t: var(--mu-on); }
    html[data-ui="modern"] .mu-devices-tile[data-tone="pending"] { --t: var(--mu-pen); }
    html[data-ui="modern"] .mu-devices-tile[data-tone="quarantined"] { --t: var(--mu-qua); }
    @keyframes mu-devices-pop { from { opacity: 0; transform: scale(.4) translateY(8px); filter: brightness(2.2); } 60% { filter: brightness(1.6); } to { opacity: 1; transform: none; filter: none; } }
    html[data-ui="modern"] .mu-devices-tile__screen { display: grid; place-items: center; width: 74px; height: 50px; border-radius: 8px; color: rgba(255, 255, 255, .92); position: relative; overflow: hidden;
        border: 1.5px solid rgba(var(--t), .75); background: rgba(255, 255, 255, .09);
        box-shadow: 0 4px 12px rgba(0, 0, 0, .22), inset 0 1px 0 rgba(255, 255, 255, .25); transition: box-shadow .2s, border-color .2s; }
    html[data-ui="modern"] .mu-devices-tile__screen::after { content: ""; position: absolute; inset: 0; background: repeating-linear-gradient(0deg, rgba(0, 0, 0, .1) 0 1px, transparent 1px 3px); pointer-events: none; }
    html[data-ui="modern"] .mu-devices-tile[data-tone="online"] .mu-devices-tile__screen { animation: mu-devices-breathe 3.4s ease-in-out infinite; animation-delay: calc(var(--i, 0) * -230ms); }
    @keyframes mu-devices-breathe { 50% { box-shadow: 0 4px 12px rgba(0, 0, 0, .22), 0 0 14px rgba(255, 255, 255, .22), inset 0 1px 0 rgba(255, 255, 255, .25); } }
    html[data-ui="modern"] .mu-devices-tile[data-tone="offline"] .mu-devices-tile__screen { opacity: .55; box-shadow: none; }
    html[data-ui="modern"] .mu-devices-tile[data-tone="quarantined"] .mu-devices-tile__screen { animation: mu-devices-alarm 1.2s ease-in-out infinite; }
    html[data-ui="modern"] .mu-devices-tile[data-tone="pending"] .mu-devices-tile__screen { animation: mu-devices-breathe 1.8s ease-in-out infinite; }
    @keyframes mu-devices-alarm { 50% { box-shadow: 0 4px 12px rgba(0, 0, 0, .22), 0 0 12px rgba(255, 255, 255, .25); border-color: rgb(var(--t)); } }
    html[data-ui="modern"] .mu-devices-tile__stand { width: 18px; height: 6px; background: rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .mu-devices-tile__stand::after { content: ""; display: block; width: 34px; height: 3px; margin: 6px 0 0 -8px; border-radius: 3px; background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .mu-devices-tile__name { margin-top: 9px; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 12px; font-weight: 600; color: rgba(255, 255, 255, .88); }
    html[data-ui="modern"] .mu-devices-tile:is(:hover, :focus-visible) { transform: translateY(-4px) scale(1.06); z-index: 5; }
    html[data-ui="modern"] .mu-devices-tile:is(:hover, :focus-visible) .mu-devices-tile__screen { border-color: rgb(var(--t)); box-shadow: 0 8px 20px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .4); background: rgba(255, 255, 255, .16); opacity: 1; }
    html[data-ui="modern"] .mu-devices-tile:focus-visible { outline: 2px solid rgb(var(--acc)); outline-offset: 2px; }

    {{-- Hover card --}}
    html[data-ui="modern"] .mu-devices-tip { position: absolute; bottom: calc(100% + 6px); left: 50%; z-index: 20; display: grid; gap: 3px; width: 210px; padding: 10px 12px; border-radius: 12px; text-align: left; pointer-events: none;
        background: rgba(40, 44, 54, .72); -webkit-backdrop-filter: blur(20px); backdrop-filter: blur(20px); border: 1px solid rgba(255, 255, 255, .2); border-top-color: rgba(255, 255, 255, .4); box-shadow: 0 14px 34px rgba(0, 0, 0, .4);
        opacity: 0; transform: translate(-50%, 6px) scale(.96); transition: opacity .16s, transform .16s; }
    html[data-ui="modern"] .mu-devices-tip > strong { font-size: 13.5px; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-devices-tip__row { display: flex; align-items: center; gap: 6px; font-size: 12px; color: rgba(255, 255, 255, .72); }
    html[data-ui="modern"] .mu-devices-tile:is(:hover, :focus-visible) .mu-devices-tip { opacity: 1; transform: translate(-50%, 0) scale(1); }
    html[data-ui="modern"] .mu-devices-tile[data-edge="left"] .mu-devices-tip { left: 0; transform: translate(0, 6px) scale(.96); }
    html[data-ui="modern"] .mu-devices-tile[data-edge="left"]:is(:hover, :focus-visible) .mu-devices-tip { transform: none; }
    html[data-ui="modern"] .mu-devices-tile[data-edge="right"] .mu-devices-tip { left: auto; right: 0; transform: translate(0, 6px) scale(.96); }
    html[data-ui="modern"] .mu-devices-tile[data-edge="right"]:is(:hover, :focus-visible) .mu-devices-tip { transform: none; }
    html[data-ui="modern"] .mu-devices-tile[data-vert="down"] .mu-devices-tip { bottom: auto; top: calc(100% + 6px); }

    @media (max-width: 1000px) {
        html[data-ui="modern"] .mu-only.mu-desk-devices { grid-template-columns: minmax(0, 1fr); grid-template-areas: "head" "side" "main"; }
        html[data-ui="modern"] .mu-devices-side { grid-template-columns: auto 1fr; align-items: center; justify-items: stretch; }
        html[data-ui="modern"] .mu-devices-ring { width: 130px; height: 130px; justify-self: center; }
    }
    @media (max-width: 560px) {
        html[data-ui="modern"] .mu-only.mu-desk-devices { padding: 12px; }
        html[data-ui="modern"] .mu-devices-live { margin-left: 0; }
        html[data-ui="modern"] .mu-devices-wall { grid-template-columns: repeat(auto-fill, minmax(86px, 1fr)); padding: 14px 8px; }
        html[data-ui="modern"] .mu-devices-tile__screen { width: 62px; height: 42px; }
        html[data-ui="modern"] .mu-devices-tip { width: 180px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-devices, html[data-ui="modern"] .mu-desk-devices * { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .mu-devices-wall { clip-path: none; }
    }
</style>
