{{--
    Modern view, Assets > Asset register ("the tag shelf"): every asset is a hanging luggage tag on a glass shelf, with a punched hole, its tag
    number, the state dot and who has it. A segmented status filter sits on top, with the search and the actions. Included by
    admin/assets/register/index.blade.php, reads $assets (paginator), $q, $status, $kind and $can; no extra queries. The classic filter form and
    table stay in the page (data-areg-classic) and are hidden here. Same routes and field names (q, status, kind).
--}}
@php
    $arKinds = \App\Models\Assets\Asset::KINDS;
    $arStatuses = \App\Models\Assets\Asset::STATUSES;
    $arBase = array_filter(['q' => $q, 'kind' => $kind], fn ($v) => $v !== '' && $v !== null);
    $arTone = fn ($s) => match ($s) { 'deployed' => 'ok', 'in_repair' => 'warn', 'retired', 'disposed' => 'off', default => 'idle' };
    $arFiltered = $q !== '' || $status !== '' || $kind !== '';
@endphp
<section class="mu-only mu-ak mu-areg" data-mu-desk="assets-register" aria-label="Asset register">
    <header class="mu-areg-head" style="--i: 0">
        <div>
            <p class="mu-ak-eyebrow">Asset register</p>
            <h2 class="mu-ak-title">The tag shelf</h2>
            <p class="mu-ak-sub">Every device and piece of equipment, hung on its tag.</p>
        </div>
        <div class="mu-areg-actions">
            @if ($can['manage'])
                <a class="mu-ak-btn mu-ak-btn--primary" href="{{ route('admin.assets.register.create') }}"><x-icon name="plus" :size="15" /> <span>Add asset</span></a>
                <a class="mu-ak-btn" href="{{ route('admin.assets.register.import') }}"><x-icon name="upload" :size="15" /> <span>Import CSV</span></a>
                <form method="post" action="{{ route('admin.assets.register.sync') }}">@csrf<button class="mu-ak-btn" type="submit" title="Creates an asset for every enrolled device that has none yet"><x-icon name="refresh-cw" :size="15" /> <span>Sync from inventory</span></button></form>
            @endif
            <a class="mu-ak-btn" href="{{ route('admin.assets.register.export') }}"><x-icon name="download" :size="15" /> <span>Export CSV</span></a>
            <a class="mu-ak-btn" href="{{ route('admin.assets.register.labels', array_filter(['status' => $status])) }}" target="_blank" rel="noopener"><x-icon name="printer" :size="15" /> <span>Print labels</span></a>
        </div>
    </header>

    <form method="get" class="mu-areg-bar mu-lg" style="--i: 1" data-mu-asset-filter>
        <label class="mu-areg-search"><x-icon name="search" :size="16" /><input type="search" name="q" value="{{ $q }}" placeholder="Tag, name, serial" maxlength="100" aria-label="Search"></label>
        <label class="mu-areg-kind mu-ak-field"><select name="kind" aria-label="Kind" onchange="this.form.requestSubmit()"><option value="">Any</option>@foreach ($arKinds as $k => $l)<option value="{{ $k }}" @selected($kind === $k)>{{ $l }}</option>@endforeach</select></label>
        @if ($status !== '')<input type="hidden" name="status" value="{{ $status }}">@endif
        <button class="mu-ak-btn mu-ak-btn--primary mu-ak-btn--sm" type="submit">Filter</button>
        <nav class="mu-ak-seg mu-areg-seg" aria-label="Status">
            <a href="{{ route('admin.assets.register', $arBase) }}" @if ($status === '') aria-current="true" @endif>Any</a>
            @foreach ($arStatuses as $k => $l)<a href="{{ route('admin.assets.register', $arBase + ['status' => $k]) }}" @if ($status === $k) aria-current="true" @endif>{{ $l }}</a>@endforeach
        </nav>
    </form>

    @if ($assets->isEmpty())
        <div class="mu-ak-empty mu-lg" style="--i: 2">
            <x-icon name="boxes" :size="34" />
            @if ($arFiltered)
                <strong>No asset matches this filter</strong>
                <p>Clear the search or choose another status or kind.</p>
                <a class="mu-ak-btn mu-ak-btn--sm" href="{{ route('admin.assets.register') }}">Any</a>
            @else
                <strong>No assets yet</strong>
                <p>Enrolled devices appear after their first inventory report, or use Sync from inventory. Monitors, printers and other equipment can be added by hand or imported from CSV.</p>
            @endif
        </div>
    @else
        <ul class="mu-areg-shelf" data-mu-asset-shelf>
            @foreach ($assets as $a)
                @php $arWarn = $a->warranty_end ? ($a->warranty_end->isPast() ? 'bad' : ($a->warranty_end->lte(now()->addDays(60)) ? 'warn' : 'ok')) : null; @endphp
                <li style="--i: {{ min($loop->index, 14) + 2 }}">
                    <a class="mu-areg-tag mu-lg" href="{{ route('admin.assets.register.show', ['assetId' => $a->id]) }}" data-asset-row data-state="{{ $arTone($a->status) }}">
                        <span class="mu-areg-hole" aria-hidden="true"></span>
                        <span class="mu-areg-top">
                            <strong class="mu-areg-no" translate="no">{{ $a->asset_tag }}</strong>
                            @if ($a->device_id)<span class="mu-ak-pill" title="Managed"><x-icon name="monitor" :size="12" /> <span>managed</span></span>@endif
                        </span>
                        <span class="mu-areg-name" translate="no">{{ $a->name ?: '-' }}</span>
                        <span class="mu-areg-model"><span>{{ $arKinds[$a->kind] ?? $a->kind }}</span>@if (trim($a->manufacturer.' '.$a->model) !== '') <i aria-hidden="true">/</i> <span translate="no">{{ trim($a->manufacturer.' '.$a->model) }}</span>@endif</span>
                        <span class="mu-areg-meta">
                            <span class="mu-ak-pill"><i class="mu-ak-dot" data-s="{{ $arTone($a->status) === 'ok' ? 'ok' : ($arTone($a->status) === 'warn' ? 'warn' : '') }}"></i> <span>{{ $arStatuses[$a->status] ?? $a->status }}</span></span>
                            @if ($a->assigned_label)<span class="mu-areg-who"><x-icon name="user" :size="12" /> <span translate="no">{{ $a->assigned_label }}</span></span>@endif
                            @if ($a->locationLabel())<span class="mu-areg-who"><x-icon name="building-2" :size="12" /> <span translate="no">{{ $a->locationLabel() }}</span></span>@endif
                        </span>
                        <span class="mu-areg-foot">
                            <span class="mu-areg-serial" translate="no">{{ $a->serial_number }}</span>
                            @if ($arWarn)<span class="mu-areg-war" data-s="{{ $arWarn }}"><i class="mu-ak-dot" data-s="{{ $arWarn }}"></i> <span>Warranty ends</span> <b translate="no">{{ $a->warranty_end->toDateString() }}</b></span>@endif
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
        <div class="mu-ak-pager" style="--i: 3">{{ $assets->links() }}</div>
    @endif
</section>

<style>
    html[data-ui="modern"] [data-areg-classic] { display: none !important; }
    html[data-ui="modern"] .mu-areg-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px; }
    html[data-ui="modern"] .mu-areg-actions { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-areg-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 12px 14px; border-radius: 99px; }
    html[data-ui="modern"] .mu-areg-search { flex: 1 1 240px; display: flex; align-items: center; gap: 9px; padding: 0 14px; min-height: 38px; border-radius: 99px; background: rgba(0, 0, 0, .3); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-areg-search input { flex: 1; min-width: 0; background: none; border: 0; color: var(--lg-text); font: 500 14px var(--lg-font); outline: none; padding: 8px 0; }
    html[data-ui="modern"] .mu-areg-kind select { min-height: 38px; border-radius: 99px; }
    html[data-ui="modern"] .mu-areg-seg { margin-left: auto; }
    html[data-ui="modern"] .mu-areg-shelf { display: grid; grid-template-columns: repeat(auto-fill, minmax(262px, 1fr)); gap: 16px; padding-top: 6px; }
    html[data-ui="modern"] .mu-areg-shelf > li { animation: mu-ak-rise .6s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 45ms); transform-origin: 50% 0; }
    html[data-ui="modern"] .mu-areg-tag { position: relative; display: grid; gap: 9px; padding: 38px 18px 16px; height: 100%; border-radius: var(--lg-r-lg) var(--lg-r-lg) var(--lg-r-md) var(--lg-r-md);
        transition: transform .5s var(--lg-spring), box-shadow .3s; transform-origin: 50% 0; }
    html[data-ui="modern"] .mu-areg-tag:hover { transform: rotate(-1.4deg) translateY(2px); box-shadow: var(--lg-edge), 0 26px 50px rgba(0, 0, 0, .4); }
    html[data-ui="modern"] .mu-areg-tag:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-areg-hole { position: absolute; top: 12px; left: 50%; width: 16px; height: 16px; margin-left: -8px; border-radius: 50%; background: rgba(0, 0, 0, .55); box-shadow: inset 0 2px 3px rgba(0, 0, 0, .6), 0 1px 0 rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .mu-areg-top { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
    html[data-ui="modern"] .mu-areg-no { font: 700 13px ui-monospace, "SF Mono", Consolas, monospace; letter-spacing: .04em; padding: 3px 9px; border-radius: 8px; background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .mu-areg-name { font-size: 18px; font-weight: 700; letter-spacing: -.02em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-areg-model { font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-areg-model i { opacity: .5; font-style: normal; }
    html[data-ui="modern"] .mu-areg-meta { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
    html[data-ui="modern"] .mu-areg-who { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; color: var(--lg-text-2); max-width: 100%; }
    html[data-ui="modern"] .mu-areg-foot { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 6px; padding-top: 9px; border-top: 1px dashed var(--lg-sep); font-size: 11.5px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-areg-serial { font-family: ui-monospace, Consolas, monospace; }
    html[data-ui="modern"] .mu-areg-war { display: inline-flex; align-items: center; gap: 5px; }
    html[data-ui="modern"] .mu-areg-war b { color: var(--lg-text); font-weight: 600; }
    html[data-ui="modern"] .mu-areg-tag[data-state="off"] { opacity: .66; }
    @media (max-width: 720px) {
        html[data-ui="modern"] .mu-areg-bar { border-radius: var(--lg-r-lg); }
        html[data-ui="modern"] .mu-areg-seg { margin-left: 0; max-width: 100%; overflow-x: auto; flex-wrap: nowrap; }
        html[data-ui="modern"] .mu-areg-shelf { grid-template-columns: 1fr; }
    }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mu-areg-tag { transition: none; } html[data-ui="modern"] .mu-areg-tag:hover { transform: none; } }
</style>
