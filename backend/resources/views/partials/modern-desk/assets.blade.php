{{--
    Modern view, Inventory and assets > Overview: the "Stockroom". A glass cabinet of drawers. Every kind of inventory (devices, hardware, software,
    deployment, the register, licenses, planning, reports, data freshness) is a drawer: the face shows the count as a row of stacked blocks, and
    pulling it open shows what is inside and the links of the classic page. Included by admin/assets/overview.blade.php, so it reads that view's
    $metrics, $topSoftware, $endpointIntelligenceEnabled, $freshnessThreshold and the ages, and the composer's $assetRegisterSummary (the same
    tenant-scoped data the classic page prints). No extra reads. The register, licenses, planning and reports drawers need assets.view, exactly as
    the classic page. Shown only in the modern view (.mu-only); there it replaces the number row, the intelligence strip, the step cards, the
    register card and the software table (data-assets-classic). The page header and the tabs stay.
--}}
@php
    $muCan = (bool) auth()->user()?->hasPermission('assets.view');
    $muReg = $muCan && isset($assetRegisterSummary) ? $assetRegisterSummary : null;
    $muTotal = (int) $metrics['devices_total'];
    $muTitles = (int) $metrics['software_titles_total'];
    $muUnmanaged = (int) $metrics['software_unauthorized_total'];
    $muEmpty = $muTotal === 0 && (int) $metrics['software_installations_total'] === 0;
    $muBlocks = function (int $part, int $whole): int {
        return $whole <= 0 ? 0 : (int) max($part > 0 ? 1 : 0, min(20, round($part / $whole * 20)));
    };
    $muTop = collect($topSoftware ?? []);
    $muMax = max(1, (int) $muTop->max('installations'));
    $muAges = [
        ['Health Data Age', $healthFreshnessAge ?? 'No data yet'],
        ['Risk Data Age', $riskFreshnessAge ?? 'No data yet'],
        ['Findings Data Age', $findingFreshnessAge ?? 'No active findings'],
    ];
    $muDrawers = [];
    $muDrawers[] = [
        'key' => 'devices', 'icon' => 'monitor', 'title' => 'Devices', 'n' => $muTotal, 'unit' => 'tracked', 'fill' => $muBlocks((int) $metrics['devices_active'], $muTotal),
        'text' => 'See all registered machines and quickly identify active and inactive systems.',
        'facts' => [['Active', (int) $metrics['devices_active'], 'on'], ['Inactive', (int) $metrics['devices_inactive'], 'off']],
        'links' => [[route('admin.assets.clients'), 'Open Client Management', 'arrow-right']],
    ];
    $muDrawers[] = [
        'key' => 'hardware', 'icon' => 'cpu', 'title' => 'Hardware', 'n' => (int) $metrics['hardware_snapshots'], 'unit' => 'snapshots', 'fill' => $muBlocks((int) $metrics['hardware_snapshots_recent'], (int) $metrics['hardware_snapshots']),
        'text' => 'Review CPU, memory, and disk snapshots to spot RAM upgrades, disk changes, and platform drift.',
        'facts' => [['Updated in last 7 days', (int) $metrics['hardware_snapshots_recent'], 'on']],
        'links' => [[route('admin.assets.hardware'), 'Open Hardware Inventory', 'arrow-right']],
    ];
    $muDrawers[] = [
        'key' => 'deployment', 'icon' => 'link', 'title' => 'Deployment', 'n' => (int) $metrics['deployment_linked_assets'], 'unit' => 'linked assets', 'fill' => $muBlocks((int) $metrics['deployment_linked_assets'], $muTotal),
        'text' => 'Assign software to specific assets, deploy updates, and control configurations through existing deployment workflows.',
        'facts' => [],
        'links' => [[route('admin.packages'), 'Software Packages', 'package'], [route('admin.jobs'), 'Jobs & Deployment Queue', 'list-checks'], [route('admin.devices'), 'Devices', 'monitor']],
    ];
    $muDrawers[] = [
        'key' => 'software', 'icon' => 'package', 'title' => 'Software', 'n' => (int) $metrics['software_installations_total'], 'unit' => 'installations', 'fill' => $muBlocks($muTitles - $muUnmanaged, $muTitles), 'wide' => true, 'open' => true,
        'text' => 'Detect installed software across assets and flag software outside managed package catalog coverage.',
        'facts' => [['Titles', $muTitles, 'on'], ['Unmanaged', $muUnmanaged, $muUnmanaged > 0 ? 'warn' : 'off']],
        'links' => [[route('admin.assets.software'), 'Open Software Inventory', 'arrow-right'], [route('admin.assets.software'), 'Review Install Counts', 'list']],
        'shelf' => true,
    ];
    if ($muReg) {
        $muDrawers[] = [
            'key' => 'register', 'icon' => 'clipboard-list', 'title' => 'Asset register', 'n' => (int) $muReg['total'], 'unit' => 'assets', 'fill' => $muBlocks((int) ($muReg['by_status']['deployed'] ?? 0), (int) $muReg['total']),
            'text' => 'Every asset you own, with its owner, place and status.',
            'facts' => [['Managed', (int) $muReg['managed'], 'on'], ['Unmanaged', (int) $muReg['unmanaged'], 'off'], ['Deployed', (int) ($muReg['by_status']['deployed'] ?? 0), 'on'], ['In stock', (int) ($muReg['by_status']['in_stock'] ?? 0), 'off'], ['In repair', (int) ($muReg['by_status']['in_repair'] ?? 0), ((int) ($muReg['by_status']['in_repair'] ?? 0)) > 0 ? 'warn' : 'off']],
            'links' => [[route('admin.assets.register'), 'Asset register', 'arrow-right']],
        ];
    }
    if ($muCan) {
        $muDrawers[] = ['key' => 'licences', 'icon' => 'key-round', 'title' => 'Licenses', 'n' => null, 'text' => 'Use installation counts per software title for manual license comparison and audit readiness.', 'facts' => [], 'links' => [[route('admin.assets.licences'), 'Software licenses', 'arrow-right']]];
        $muDrawers[] = ['key' => 'planning', 'icon' => 'calendar-clock', 'title' => 'Planning', 'n' => null, 'text' => 'Look ahead and decide which machines to replace next.', 'facts' => [], 'links' => [[route('admin.assets.planning'), 'Replacement planning', 'arrow-right']]];
        $muDrawers[] = ['key' => 'reports', 'icon' => 'file-text', 'title' => 'Reports', 'n' => null, 'text' => 'Printable summaries of the whole inventory.', 'facts' => [], 'links' => [[route('admin.assets.reports'), 'Reports', 'arrow-right']]];
    }
    if ($endpointIntelligenceEnabled) {
        $muDrawers[] = [
            'key' => 'freshness', 'icon' => 'heart-pulse', 'title' => 'Data freshness', 'n' => null, 'text' => 'Use this before acting on software or compliance outliers.',
            'facts' => [], 'ages' => $muAges, 'threshold' => $freshnessThreshold,
            'links' => [[route('admin.intelligence.health'), 'Open Health', 'heart-pulse'], [route('admin.intelligence.risk'), 'Open Risk', 'shield-alert']],
        ];
    }
@endphp

<section class="mu-only mu-desk-assets" data-mu-desk="assets" aria-label="Inventory">
    <header class="mu-st-head">
        <div class="mu-st-head__title">
            <h2>The stockroom</h2>
            <p>Every kind of inventory has its own drawer. Pull one open to see what is inside.</p>
        </div>
        <button type="button" class="mu-st-all" data-mu-st-all aria-pressed="false">
            <x-icon name="package-open" :size="16" />
            <span data-mu-st-all-open>Open all drawers</span>
            <span data-mu-st-all-close hidden>Close all drawers</span>
        </button>
        <ul class="mu-st-chips">
            <li><x-icon name="monitor" :size="15" /> <strong translate="no">{{ $muTotal }}</strong> <span>Devices</span></li>
            <li data-on="{{ (int) $metrics['devices_active'] > 0 ? 1 : 0 }}"><span class="mu-st-dot" aria-hidden="true"></span> <strong translate="no">{{ $metrics['devices_active'] }}</strong> <span>active now</span></li>
            <li><x-icon name="package" :size="15" /> <strong translate="no">{{ $muTitles }}</strong> <span>Software titles</span></li>
            <li data-warn="{{ $muUnmanaged > 0 ? 1 : 0 }}"><span class="mu-st-dot mu-st-dot--warn" aria-hidden="true"></span> <strong translate="no">{{ $muUnmanaged }}</strong> <span>Unmanaged</span></li>
        </ul>
    </header>

    @if ($muEmpty)
        <div class="mu-st-empty">
            <x-icon name="package-open" :size="30" />
            <div>
                <h3>The stockroom is empty</h3>
                <p>Once PCs report their hardware and software, the drawers fill up here.</p>
            </div>
            <a class="mu-st-link" href="{{ route('admin.devices') }}"><span>Devices</span> <x-icon name="arrow-right" :size="15" /></a>
        </div>
    @endif

    <div class="mu-st-cabinet" data-mu-st>
        @foreach ($muDrawers as $muD)
            <article class="mu-st-drawer {{ ! empty($muD['wide']) ? 'is-wide' : '' }} {{ $muD['n'] === null ? 'is-slim' : '' }}" data-mu-drawer="{{ $muD['key'] }}" data-open="{{ ! empty($muD['open']) ? 1 : 0 }}" style="--i: {{ $loop->index }}">
                <button type="button" class="mu-st-face" aria-expanded="{{ ! empty($muD['open']) ? 'true' : 'false' }}" aria-controls="mu-st-tray-{{ $muD['key'] }}">
                    <span class="mu-st-plate"><x-icon :name="$muD['icon']" :size="16" /> <span>{{ $muD['title'] }}</span></span>
                    @if ($muD['n'] !== null)
                        <span class="mu-st-count"><strong translate="no">{{ $muD['n'] }}</strong> <span>{{ $muD['unit'] }}</span></span>
                        <span class="mu-st-blocks" aria-hidden="true">
                            @for ($muB = 0; $muB < 20; $muB++)
                                <i class="{{ $muB < $muD['fill'] ? 'is-full' : '' }}" style="--b: {{ $muB }}"></i>
                            @endfor
                        </span>
                    @else
                        <span class="mu-st-count mu-st-count--icon"><x-icon :name="$muD['icon']" :size="28" /></span>
                    @endif
                    <span class="mu-st-handle" aria-hidden="true"><x-icon name="chevron-down" :size="16" /></span>
                </button>
                <div class="mu-st-tray" id="mu-st-tray-{{ $muD['key'] }}">
                    <div class="mu-st-tray__in">
                        <div class="mu-st-inside">
                            <p class="mu-st-text">{{ $muD['text'] }}</p>
                            @if (isset($muD['threshold']))
                                <p class="mu-st-text mu-st-text--sub"><span>Stale threshold</span> <strong translate="no">{{ $muD['threshold'] }}</strong> <span>minutes</span></p>
                            @endif
                            @if ($muD['facts'] !== [])
                                <ul class="mu-st-facts">
                                    @foreach ($muD['facts'] as [$muLabel, $muNum, $muTone])
                                        <li data-tone="{{ $muTone }}"><span class="mu-st-dot mu-st-dot--{{ $muTone }}" aria-hidden="true"></span> <strong translate="no">{{ $muNum }}</strong> <span>{{ $muLabel }}</span></li>
                                    @endforeach
                                </ul>
                            @endif
                            @if (! empty($muD['ages']))
                                <ul class="mu-st-ages">
                                    @foreach ($muD['ages'] as [$muLabel, $muAge])
                                        <li><span>{{ $muLabel }}</span> <strong>{{ $muAge }}</strong></li>
                                    @endforeach
                                </ul>
                            @endif
                            @if (! empty($muD['shelf']))
                                <ul class="mu-st-shelf">
                                    @forelse ($muTop as $muSw)
                                        <li class="mu-st-crate" style="--w: {{ round($muSw['installations'] / $muMax * 100) }}%; --c: {{ $loop->index }}">
                                            <span class="mu-st-crate__name" translate="no">{{ $muSw['name'] }}</span>
                                            @if ($muSw['publisher'] !== '')
                                                <span class="mu-st-crate__pub" translate="no">{{ $muSw['publisher'] }}</span>
                                            @else
                                                <span class="mu-st-crate__pub">Publisher unknown</span>
                                            @endif
                                            <span class="mu-st-crate__bar" aria-hidden="true"><i></i></span>
                                            <span class="mu-st-crate__nums"><strong translate="no">{{ $muSw['installations'] }}</strong> <span>Installations</span> <strong translate="no">{{ $muSw['devices'] }}</strong> <span>Devices</span></span>
                                            <span class="mu-st-crate__tag" data-managed="{{ $muSw['managed'] ? 1 : 0 }}"><span class="mu-st-dot mu-st-dot--{{ $muSw['managed'] ? 'on' : 'warn' }}" aria-hidden="true"></span> <span>{{ $muSw['managed'] ? 'Managed' : 'Unmanaged' }}</span></span>
                                        </li>
                                    @empty
                                        <li class="mu-st-crate mu-st-crate--none"><span>No software inventory reported yet.</span></li>
                                    @endforelse
                                </ul>
                            @endif
                            <div class="mu-st-links">
                                @foreach ($muD['links'] as [$muUrl, $muLabel, $muIcon])
                                    <a class="mu-st-link" href="{{ $muUrl }}"><x-icon :name="$muIcon" :size="15" /> <span>{{ $muLabel }}</span></a>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>
            </article>
        @endforeach
    </div>
</section>

<style>
    {{-- The stockroom replaces the classic number row, intelligence strip, step cards, register card and software table. --}}
    html[data-ui="modern"] [data-assets-classic], html[data-ui="modern"] .ds-page-header:has(~ .mu-desk-assets) { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-assets { display: grid !important; gap: 20px; margin-bottom: 16px; color: #f1f3f6; }
    html[data-ui="modern"] .mu-desk-assets h2, html[data-ui="modern"] .mu-desk-assets h3 { margin: 0; color: #fff; letter-spacing: -.02em; }
    html[data-ui="modern"] .mu-desk-assets a:is(:link, :visited) { color: inherit; text-decoration: none; }

    {{-- Head --}}
    html[data-ui="modern"] .mu-st-head { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 14px 20px; align-items: end; padding: 6px 4px 0; animation: mu-st-rise .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] .mu-st-head__title h2 { font-size: clamp(2rem, 3.2vw, 2.9rem); font-weight: 700; line-height: 1.05; }
    html[data-ui="modern"] .mu-st-head__title p { margin: 8px 0 0; font-size: 14.5px; color: rgba(255, 255, 255, .72); }
    html[data-ui="modern"] .mu-st-chips { grid-column: 1 / -1; list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-st-chips li { display: inline-flex; align-items: center; gap: 7px; padding: 6px 13px; border-radius: 99px; font-size: 13px; color: rgba(255, 255, 255, .86); border: 1px solid rgba(255, 255, 255, .15); border-top-color: rgba(255, 255, 255, .3); background: var(--mu-panel-fill); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); }
    html[data-ui="modern"] .mu-st-chips strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-st-dot { width: 8px; height: 8px; border-radius: 50%; flex: none; background: rgba(255, 255, 255, .3); display: inline-block; }
    html[data-ui="modern"] .mu-st-dot--on { background: #6ee7b7; box-shadow: 0 0 8px rgba(110, 231, 183, .7); }
    html[data-ui="modern"] .mu-st-dot--warn { background: #fcd34d; box-shadow: 0 0 8px rgba(252, 211, 77, .6); }
    html[data-ui="modern"] .mu-st-dot--off { background: rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .mu-st-chips li:not([data-on="1"]):not([data-warn="1"]) .mu-st-dot { background: rgba(255, 255, 255, .3); box-shadow: none; }
    html[data-ui="modern"] .mu-st-chips li[data-on="1"] .mu-st-dot { background: #6ee7b7; box-shadow: 0 0 10px rgba(110, 231, 183, .8); animation: mu-st-beat 2.4s ease-in-out infinite; }
    @keyframes mu-st-beat { 50% { box-shadow: 0 0 2px rgba(110, 231, 183, .4); } }
    html[data-ui="modern"] .mu-st-all { display: inline-flex; align-items: center; gap: 8px; padding: 9px 18px; border-radius: 99px; font-size: 13.5px; font-weight: 600; color: #fff; cursor: pointer; background: rgba(255, 255, 255, .16); border: 1px solid rgba(255, 255, 255, .32); border-top-color: rgba(255, 255, 255, .6); transition: transform .2s cubic-bezier(.3, 1.4, .5, 1), background .2s; }
    html[data-ui="modern"] .mu-st-all:hover { transform: translateY(-2px); background: rgba(255, 255, 255, .26); }
    html[data-ui="modern"] .mu-st-all [hidden] { display: none; }

    {{-- Cabinet: a glass frame with recessed slots, one per drawer --}}
    html[data-ui="modern"] .mu-st-cabinet {
        position: relative; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); grid-auto-flow: dense; gap: 12px; align-items: start; padding: 14px; border-radius: 30px;
        border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(255, 255, 255, .36); background: var(--mu-panel-fill);
        -webkit-backdrop-filter: blur(18px); backdrop-filter: blur(18px); box-shadow: 0 22px 54px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .16), inset 0 -18px 40px rgba(0, 0, 0, .12);
        animation: mu-st-rise .7s cubic-bezier(.2, .8, .2, 1) backwards .08s;
    }
    html[data-ui="modern"] .mu-st-drawer { position: relative; min-width: 0; border-radius: 20px; padding: 5px; background: rgba(0, 0, 0, .18); box-shadow: inset 0 3px 10px rgba(0, 0, 0, .3), inset 0 -1px 0 rgba(255, 255, 255, .06);
        animation: mu-st-push .75s cubic-bezier(.2, .9, .25, 1) backwards; animation-delay: calc(.2s + var(--i, 0) * 90ms); }
    html[data-ui="modern"] .mu-st-drawer.is-wide { grid-column: span 2; }
    @keyframes mu-st-push { from { opacity: 0; transform: translateY(18px) scale(.96); } }
    @keyframes mu-st-rise { from { opacity: 0; transform: translateY(16px); } }

    html[data-ui="modern"] .mu-st-face {
        position: relative; z-index: 2; display: grid; grid-template-columns: minmax(0, 1fr) auto; grid-template-rows: auto auto auto; gap: 8px 12px; width: 100%; padding: 14px 16px 12px; border-radius: 16px; cursor: pointer; text-align: left; color: #fff;
        border: 1px solid rgba(255, 255, 255, .22); border-top-color: rgba(255, 255, 255, .5); background: linear-gradient(180deg, rgba(255, 255, 255, .2), rgba(255, 255, 255, .1));
        box-shadow: 0 10px 22px rgba(0, 0, 0, .28), inset 0 1px 0 rgba(255, 255, 255, .35); transition: transform .3s cubic-bezier(.3, 1.4, .5, 1), box-shadow .3s, background .25s;
    }
    html[data-ui="modern"] .mu-st-face:hover { transform: translateY(-4px); background: linear-gradient(180deg, rgba(255, 255, 255, .28), rgba(255, 255, 255, .14)); box-shadow: 0 18px 32px rgba(0, 0, 0, .34), inset 0 1px 0 rgba(255, 255, 255, .45); }
    html[data-ui="modern"] .mu-st-face:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] .mu-st-drawer[data-open="1"] .mu-st-face { transform: translateY(-3px); }
    html[data-ui="modern"] .mu-st-plate { grid-column: 1; display: inline-flex; align-items: center; gap: 8px; justify-self: start; padding: 4px 12px; border-radius: 8px; font-size: 12.5px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: #fff; border: 1px solid rgba(255, 255, 255, .3); background: rgba(255, 255, 255, .12); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .mu-st-handle { grid-column: 2; grid-row: 1; align-self: center; display: grid; place-items: center; width: 44px; height: 22px; border-radius: 99px; background: rgba(0, 0, 0, .22); border: 1px solid rgba(255, 255, 255, .24); box-shadow: inset 0 2px 4px rgba(0, 0, 0, .3); transition: background .25s; }
    html[data-ui="modern"] .mu-st-handle .ds-icon { transition: transform .35s cubic-bezier(.3, 1.4, .5, 1); }
    html[data-ui="modern"] .mu-st-face:hover .mu-st-handle { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .mu-st-drawer[data-open="1"] .mu-st-handle .ds-icon { transform: rotate(180deg); }
    html[data-ui="modern"] .mu-st-count { grid-column: 1 / -1; display: flex; align-items: baseline; gap: 8px; }
    html[data-ui="modern"] .mu-st-count strong { font-size: 2.3rem; line-height: 1; font-weight: 700; font-variant-numeric: tabular-nums; letter-spacing: -.03em; }
    html[data-ui="modern"] .mu-st-count span { font-size: 13.5px; color: rgba(255, 255, 255, .75); }
    html[data-ui="modern"] .mu-st-count--icon { color: rgba(255, 255, 255, .85); }
    html[data-ui="modern"] .mu-st-drawer.is-slim .mu-st-face { grid-template-rows: auto auto; padding-bottom: 10px; }

    {{-- Stacked blocks: the filled ones are the share that is active, recent, managed or deployed; a soft wave runs over them --}}
    html[data-ui="modern"] .mu-st-blocks { grid-column: 1 / -1; display: grid; grid-template-columns: repeat(20, minmax(0, 1fr)); gap: 3px; }
    html[data-ui="modern"] .mu-st-blocks i { display: block; height: 14px; border-radius: 3px; border: 1px solid rgba(255, 255, 255, .28); background: rgba(255, 255, 255, .04); transform-origin: bottom; animation: mu-st-stack .5s cubic-bezier(.3, 1.6, .5, 1) backwards; animation-delay: calc(.5s + var(--i, 0) * 90ms + var(--b, 0) * 24ms); }
    html[data-ui="modern"] .mu-st-blocks i.is-full { border-color: rgba(255, 255, 255, .85); background: rgba(255, 255, 255, .8); box-shadow: 0 0 8px rgba(255, 255, 255, .35); }
    html[data-ui="modern"] .mu-st-blocks i.is-full::after { content: ""; display: block; height: 100%; border-radius: 2px; background: rgba(255, 255, 255, .9); opacity: 0; animation: mu-st-wave 5s ease-in-out infinite; animation-delay: calc(var(--b, 0) * 110ms + var(--i, 0) * 300ms); }
    @keyframes mu-st-stack { from { opacity: 0; transform: scaleY(0); } }
    @keyframes mu-st-wave { 0%, 12%, 100% { opacity: 0; } 5% { opacity: 1; } }
    html[data-ui="modern"] .mu-st-face:hover .mu-st-blocks i.is-full { transform: translateY(-2px); transition: transform .25s calc(var(--b, 0) * 12ms); }

    {{-- The tray slides out under the face --}}
    html[data-ui="modern"] .mu-st-tray { display: grid; grid-template-rows: 0fr; visibility: hidden; margin-top: -10px; transition: grid-template-rows .45s cubic-bezier(.3, 1.1, .4, 1), visibility 0s .45s; }
    html[data-ui="modern"] .mu-st-drawer[data-open="1"] .mu-st-tray { grid-template-rows: 1fr; visibility: visible; transition: grid-template-rows .45s cubic-bezier(.3, 1.1, .4, 1), visibility 0s; }
    html[data-ui="modern"] .mu-st-tray__in { overflow: hidden; min-height: 0; }
    html[data-ui="modern"] .mu-st-inside { display: grid; gap: 12px; margin: 0 6px 4px; padding: 22px 12px 12px; border-radius: 0 0 14px 14px; background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .1); border-top: 0; }
    html[data-ui="modern"] .mu-st-text { margin: 0; font-size: 13.5px; line-height: 1.5; color: rgba(255, 255, 255, .8); }
    html[data-ui="modern"] .mu-st-text--sub { margin-top: -6px; font-size: 12.5px; color: rgba(255, 255, 255, .62); }
    html[data-ui="modern"] .mu-st-text strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-st-facts, html[data-ui="modern"] .mu-st-ages { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .mu-st-facts li, html[data-ui="modern"] .mu-st-ages li { display: inline-flex; align-items: center; gap: 7px; padding: 3px 11px; border-radius: 99px; font-size: 12.5px; color: rgba(255, 255, 255, .8); border: 1px solid rgba(255, 255, 255, .14); background: rgba(255, 255, 255, .05); }
    html[data-ui="modern"] .mu-st-facts strong, html[data-ui="modern"] .mu-st-ages strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-st-links { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-st-link { display: inline-flex; align-items: center; gap: 7px; padding: 7px 15px; border-radius: 99px; font-size: 13px; font-weight: 600; color: #fff !important; background: rgba(255, 255, 255, .16); border: 1px solid rgba(255, 255, 255, .3); border-top-color: rgba(255, 255, 255, .55); transition: gap .25s, background .2s, transform .2s; }
    html[data-ui="modern"] .mu-st-link:hover { gap: 10px; background: rgba(255, 255, 255, .27); transform: translateY(-1px); }

    {{-- Software crates: one per title, a bar for how many installations it holds --}}
    html[data-ui="modern"] .mu-st-shelf { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 280px), 1fr)); gap: 8px; }
    html[data-ui="modern"] .mu-st-crate { display: grid; gap: 4px; padding: 10px 12px; border-radius: 10px; min-width: 0; border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(255, 255, 255, .3); background: rgba(255, 255, 255, .07); animation: mu-st-slide .5s cubic-bezier(.2, .9, .25, 1) backwards; animation-delay: calc(.1s + var(--c, 0) * 50ms); transition: transform .25s, background .25s; }
    html[data-ui="modern"] .mu-st-crate:hover { transform: translateY(-3px); background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mu-st-crate--none { grid-column: 1 / -1; font-size: 13px; color: rgba(255, 255, 255, .7); }
    @keyframes mu-st-slide { from { opacity: 0; transform: translateX(-14px); } }
    html[data-ui="modern"] .mu-st-crate__name { font-size: 14px; font-weight: 600; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-st-crate__pub { font-size: 12px; color: rgba(255, 255, 255, .6); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-st-crate__bar { display: block; height: 5px; border-radius: 99px; background: rgba(255, 255, 255, .1); overflow: hidden; }
    html[data-ui="modern"] .mu-st-crate__bar i { display: block; height: 100%; width: var(--w, 0%); border-radius: 99px; background: rgba(255, 255, 255, .85); transform-origin: left; animation: mu-st-grow .9s cubic-bezier(.2, .9, .25, 1) backwards; animation-delay: calc(.2s + var(--c, 0) * 50ms); }
    @keyframes mu-st-grow { from { transform: scaleX(0); } }
    html[data-ui="modern"] .mu-st-crate__nums { display: flex; flex-wrap: wrap; gap: 4px 6px; font-size: 12px; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .mu-st-crate__nums strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-st-crate__nums strong:not(:first-child) { margin-left: 6px; }
    html[data-ui="modern"] .mu-st-crate__tag { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; color: rgba(255, 255, 255, .8); }

    {{-- Empty --}}
    html[data-ui="modern"] .mu-st-empty { display: flex; flex-wrap: wrap; align-items: center; gap: 16px; padding: 18px 22px; border-radius: 22px; border: 1px dashed rgba(255, 255, 255, .3); background: var(--mu-panel-fill); color: rgba(255, 255, 255, .85); animation: mu-st-rise .6s cubic-bezier(.2, .8, .2, 1) backwards .05s; }
    html[data-ui="modern"] .mu-st-empty > div { flex: 1 1 240px; }
    html[data-ui="modern"] .mu-st-empty p { margin: 4px 0 0; font-size: 14px; color: rgba(255, 255, 255, .72); }
    html[data-ui="modern"] .mu-st-empty ~ .mu-st-cabinet .mu-st-blocks i { opacity: .55; }

    @media (max-width: 1000px) {
        html[data-ui="modern"] .mu-st-cabinet { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (max-width: 640px) {
        html[data-ui="modern"] .mu-st-head { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-st-cabinet { grid-template-columns: minmax(0, 1fr); padding: 8px; border-radius: 22px; }
        html[data-ui="modern"] .mu-st-drawer.is-wide { grid-column: auto; }
        html[data-ui="modern"] .mu-st-count strong { font-size: 1.9rem; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-assets, html[data-ui="modern"] .mu-desk-assets * { animation: none !important; transition: none !important; }
    }
</style>

<script>
    (function () {
        var cab = document.querySelector('[data-mu-st]');
        if (!cab) { return; }
        var drawers = Array.prototype.slice.call(cab.querySelectorAll('[data-mu-drawer]'));
        var all = document.querySelector('[data-mu-st-all]');
        function set(d, open) {
            d.setAttribute('data-open', open ? '1' : '0');
            var f = d.querySelector('.mu-st-face');
            if (f) { f.setAttribute('aria-expanded', open ? 'true' : 'false'); }
        }
        function sync() {
            if (!all) { return; }
            var every = drawers.every(function (d) { return d.getAttribute('data-open') === '1'; });
            all.setAttribute('aria-pressed', every ? 'true' : 'false');
            all.querySelector('[data-mu-st-all-open]').hidden = every;
            all.querySelector('[data-mu-st-all-close]').hidden = !every;
        }
        drawers.forEach(function (d) {
            var f = d.querySelector('.mu-st-face');
            if (f) { f.addEventListener('click', function () { set(d, d.getAttribute('data-open') !== '1'); sync(); }); }
        });
        if (all) {
            all.addEventListener('click', function () {
                var open = all.getAttribute('aria-pressed') !== 'true';
                drawers.forEach(function (d) { set(d, open); });
                sync();
            });
        }
        sync();
    })();
</script>
