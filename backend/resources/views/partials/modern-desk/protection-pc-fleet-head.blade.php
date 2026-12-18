{{--
    Modern view, Workstation Protection > Computers: the "Fleet shelf" header. Same status links as the classic tabs and stat tiles
    (which are hidden in the modern view); the filter form below stays the classic one, re-skinned. Needs the page's $statusCounts,
    $totalAll, $activeStatus, $attentionList, $attentionCount, $tabUrl, $devices, $sort, $direction.
--}}
@php
    use App\Services\Protection\ProtectionStatus;
    use App\Support\Protection\ProtectionFormat;

    $pdTone = ['protected' => 'ok', 'maintenance' => 'maint', 'pending_restart' => 'warn', 'unprotected' => 'warn', 'error' => 'bad', 'offline' => 'off', 'unsupported' => 'na', 'unknown' => 'na'];
    $pdSort = $sort ?? 'hostname';
    $pdDir = $direction ?? 'asc';
    $pdSortLink = function (string $column) use ($pdSort, $pdDir) {
        $next = $pdSort === $column && $pdDir === 'asc' ? 'desc' : 'asc';

        return request()->fullUrlWithQuery(['sort' => $column, 'direction' => $next, 'page' => null]);
    };
    $pdSorts = ['hostname' => 'Name', 'display_status' => 'Status', 'last_seen_at' => 'Last seen', 'overlay_used_percent' => 'Overlay'];
@endphp
@include('partials.modern-desk.protection-pc-base')

<section class="mu-only mu-pd mu-pd-fleet" data-mu-pd="devices" aria-label="Computers by state">
    <div class="mu-pd-hero mu-lg">
        <div class="mu-pd-between">
            <div>
                <p class="mu-pd-eyebrow">Workstation Protection</p>
                <h1 class="mu-pd-title">Computers</h1>
                <p class="mu-pd-sub">Every enrolled PC and its status</p>
            </div>
            <div class="mu-pd-count" aria-label="Computers"><b translate="no">{{ number_format($totalAll) }}</b><span>{{ \Illuminate\Support\Str::plural('PC', $totalAll) }}</span></div>
        </div>

        @if ($totalAll > 0)
            <div class="mu-pd-fleetbar" role="group" aria-label="Computers by state">
                @foreach (ProtectionStatus::DISPLAY_STATUSES as $statusKey)
                    @php $n = (int) ($statusCounts[$statusKey] ?? 0); @endphp
                    @if ($n > 0)
                        <a href="{{ $tabUrl($statusKey) }}" class="{{ $n / max(1, $totalAll) < .1 ? 'is-thin' : '' }}" data-state="{{ $pdTone[$statusKey] ?? 'na' }}" data-pd-seg="{{ $statusKey }}" style="flex-grow: {{ $n }}; --i: {{ $loop->index }}" title="{{ ProtectionFormat::statusLabel($statusKey) }}: {{ number_format($n) }}"><span>{{ ProtectionFormat::statusLabel($statusKey) }}</span><em translate="no">{{ number_format($n) }}</em></a>
                    @endif
                @endforeach
            </div>
        @endif

        <nav class="mu-pd-seg mu-pd-tabs" aria-label="Filter by status">
            <a href="{{ $tabUrl(null) }}" class="{{ $activeStatus === [] ? 'is-on' : '' }}" data-pd-tab="all">All <small translate="no">{{ number_format($totalAll) }}</small></a>
            <a href="{{ $tabUrl(implode(',', $attentionList)) }}" class="{{ $activeStatus === $attentionList ? 'is-on' : '' }}" data-pd-tab="attention">Needs attention <small translate="no">{{ number_format($attentionCount) }}</small></a>
            @foreach (ProtectionStatus::DISPLAY_STATUSES as $statusKey)
                <a href="{{ $tabUrl($statusKey) }}" class="{{ $activeStatus === [$statusKey] ? 'is-on' : '' }}" data-pd-tab="{{ $statusKey }}">{{ ProtectionFormat::statusLabel($statusKey) }} <small translate="no">{{ number_format($statusCounts[$statusKey] ?? 0) }}</small></a>
            @endforeach
        </nav>
    </div>

    @if ($devices->total() > 0)
        <div class="mu-pd-row mu-pd-sortline">
            <span class="mu-pd-eyebrow" style="margin: 0">Sort</span>
            <nav class="mu-pd-seg" aria-label="Sort">
                @foreach ($pdSorts as $column => $label)
                    <a href="{{ $pdSortLink($column) }}" class="{{ $pdSort === $column ? 'is-on' : '' }}" @if ($pdSort === $column) aria-current="true" @endif data-pd-sort="{{ $column }}">{{ $label }}@if ($pdSort === $column) <small>{{ $pdDir === 'asc' ? '▲' : '▼' }}</small>@endif</a>
                @endforeach
            </nav>
            <span class="mu-pd-showing">Showing {{ $devices->firstItem() }}-{{ $devices->lastItem() }} of {{ number_format($devices->total()) }}</span>
        </div>
    @endif
</section>

<style>
    html[data-ui="modern"] .mu-pd-fleet .mu-pd-hero { display: grid; gap: 18px; }
    html[data-ui="modern"] .mu-pd-count { display: grid; justify-items: end; line-height: 1; }
    html[data-ui="modern"] .mu-pd-count b { font-size: clamp(2.4rem, 5vw, 3.6rem); font-weight: 760; letter-spacing: -.045em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pd-count span { margin-top: 4px; font-size: 12px; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pd-fleetbar { display: flex; gap: 4px; height: 46px; padding: 4px; border-radius: 999px; background: rgba(0, 0, 0, .3); border: 1px solid var(--lg-sep); overflow: hidden; }
    html[data-ui="modern"] .mu-pd-fleetbar > a {
        flex-basis: 0; min-width: 14px; display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 0 14px; border-radius: 999px; overflow: hidden; text-decoration: none; white-space: nowrap;
        background: color-mix(in srgb, var(--pd-c) 30%, rgba(255, 255, 255, .06)); border: 1px solid color-mix(in srgb, var(--pd-c) 55%, transparent); color: var(--lg-text);
        transform-origin: left; animation: mu-pd-grow .8s var(--lg-spring) both; animation-delay: calc(var(--i, 0) * 70ms + 150ms);
        transition: filter .2s, transform .25s var(--lg-spring);
    }
    html[data-ui="modern"] .mu-pd-fleetbar > a:hover { filter: brightness(1.25); transform: translateY(-1px); }
    html[data-ui="modern"] .mu-pd-fleetbar > a.is-thin { min-width: 46px; justify-content: center; padding: 0 8px; }
    html[data-ui="modern"] .mu-pd-fleetbar > a.is-thin span { display: none; }
    html[data-ui="modern"] .mu-pd-fleetbar > a span { font-size: 12.5px; font-weight: 600; overflow: hidden; text-overflow: ellipsis; }
    html[data-ui="modern"] .mu-pd-fleetbar > a em { font-style: normal; font-size: 13px; font-weight: 700; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pd-sortline { justify-content: space-between; padding: 0 4px; }
    html[data-ui="modern"] .mu-pd-showing { font-size: 13px; color: var(--lg-text-3); margin-left: auto; }
    html[data-ui="modern"] .pd-bulk { display: flex; flex-direction: column; gap: 14px; }
    html[data-ui="modern"] .pd-bulk > * { margin: 0 !important; }
    html[data-ui="modern"] .pd-dock { order: 5; position: sticky; bottom: 14px; z-index: 20; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page .pd-dock > div:is(.rounded-xl, .bg-slate-50) {
        padding: 12px 16px; border-radius: var(--lg-r-lg); background: var(--lg-fill), rgba(14, 14, 18, .86) !important; background-color: rgba(14, 14, 18, .86) !important; -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur);
        border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), 0 18px 44px rgba(0, 0, 0, .45); color: var(--lg-text);
    }
    html[data-ui="modern"] .pd-dock > div p, html[data-ui="modern"] .pd-dock > div label:not(.pr-label) { color: var(--lg-text-2) !important; }
    html[data-ui="modern"] .pd-dock button[type="submit"] { min-width: 110px; }
    html[data-ui="modern"] .pd-dock button[type="submit"]:disabled { opacity: .45; }
    html[data-ui="modern"] [data-pd-filters] { padding: 16px 18px !important; }
    html[data-ui="modern"] [data-pd-filters] .pd-filter-form { margin-top: 0 !important; }
    html[data-ui="modern"] [data-pd-filters] details > summary { display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; border-radius: 999px; background: var(--lg-control); border: 1px solid var(--lg-border); font-size: 13px; font-weight: 600; color: var(--lg-text) !important; cursor: pointer; list-style: none; }
    html[data-ui="modern"] [data-pd-filters] details > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] [data-pd-task-hint], html[data-ui="modern"] [data-task-hint] { border-radius: var(--lg-r-md); }
    @media (max-width: 700px) {
        html[data-ui="modern"] .pd-dock { position: static; }
        html[data-ui="modern"] .mu-pd-fleetbar > a.is-thin { min-width: 46px; justify-content: center; padding: 0 8px; }
    html[data-ui="modern"] .mu-pd-fleetbar > a.is-thin span { display: none; }
    html[data-ui="modern"] .mu-pd-fleetbar > a span { display: none; }
        html[data-ui="modern"] .mu-pd-fleetbar > a { justify-content: center; padding: 0 6px; }
        html[data-ui="modern"] .mu-pd-count { justify-items: start; }
    }
</style>
