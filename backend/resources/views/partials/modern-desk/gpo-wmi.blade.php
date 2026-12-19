{{--
    Modern view, Group Policy WMI filters: "The filter library". Each filter is a query card: its name and description, every WQL query on a dark
    "console" strip with its namespace, the GPOs that use it as links, and Delete (only for an unused filter, same route and confirmation). A search
    over the library sits above. The create form stays the page's own form, restyled as a composer by the rules at the end of this file. Reads
    $filters, $gpoNames, $canWrite. Modern view only (.mu-only).
--}}
@include('partials.modern-desk.gl-kit')
@php
    $glUsed = count(array_filter($filters, fn ($f) => $f['used_by'] !== []));
@endphp
<section class="mu-only gl-app gl-library" data-mu-desk="gpo-wmi" aria-label="WMI filter library">
    <div class="gl-lib__bar gl-rise" style="--i: 1">
        <label class="gl-search"><span class="sr-only">Search the filters</span><input type="search" placeholder="Search the filters" data-gl-find autocomplete="off"></label>
        <div class="gl-seg" role="group" aria-label="Filter the WMI filters">
            <button type="button" data-gl-filter="all" aria-pressed="true">All <span class="gl-n" translate="no">{{ count($filters) }}</span></button>
            <button type="button" data-gl-filter="used" aria-pressed="false">Used by a GPO <span class="gl-n" translate="no">{{ $glUsed }}</span></button>
            <button type="button" data-gl-filter="unused" aria-pressed="false">Not used <span class="gl-n" translate="no">{{ count($filters) - $glUsed }}</span></button>
        </div>
    </div>
    <p class="gl-sub gl-rise" style="--i: 1; margin: -6px 6px 0">Each PC runs the queries of the filter linked to a GPO; when they find nothing, the PC skips that GPO. Link a filter on the GPO page (Filtering). A filter that GPOs still use cannot be deleted.</p>

    @if ($filters === [])
        <section class="gl-card mu-lg gl-rise" style="--i: 2"><div class="gl-empty"><x-icon name="sliders-horizontal" :size="28" /><strong>No WMI filters yet</strong><span>Create one below, for example Windows 11 only.</span></div></section>
    @else
        <div class="gl-lib__grid" data-gl-grid>
            @foreach ($filters as $f)
                @php $glFilterUsed = $f['used_by'] !== []; @endphp
                <article class="gl-qcard mu-lg gl-rise" style="--i: {{ min($loop->index + 2, 8) }}" data-gl-item data-gl-wmi="{{ $f['id'] }}" data-gl-state="{{ $glFilterUsed ? 'used' : 'unused' }}" data-gl-text="{{ mb_strtolower($f['name'].' '.$f['description'].' '.implode(' ', array_map(fn ($q) => $q['query'], $f['queries']))) }}">
                    <div class="gl-qcard__head">
                        <div class="min-w-0">
                            <h2 translate="no">{{ $f['name'] }}</h2>
                            @if ($f['description'])<p translate="no">{{ $f['description'] }}</p>@endif
                        </div>
                        <span class="gl-pill" data-tone="{{ $glFilterUsed ? 'ok' : 'warn' }}">@if ($glFilterUsed)<span translate="no">{{ count($f['used_by']) }}</span>&nbsp;GPO(s)@else Not used @endif</span>
                    </div>
                    <div class="gl-qcard__console" role="group" aria-label="Queries">
                        @foreach ($f['queries'] as $q)
                            <div class="gl-q"><span class="gl-q__ns" translate="no">{{ $q['namespace'] }}</span><code translate="no">{{ $q['query'] }}</code></div>
                        @endforeach
                    </div>
                    <div class="gl-qcard__foot">
                        <div class="gl-qcard__use">
                            @forelse ($f['used_by'] as $g)<a class="gl-pill gl-pill--plain" href="{{ route('admin.gpo.show', trim($g, '{}')).'?tab=filtering' }}" translate="no">{{ $gpoNames[$g] ?? $g }}</a>@empty<span class="gl-qcard__none">no GPO</span>@endforelse
                        </div>
                        @if ($canWrite && ! $glFilterUsed)
                            <form method="POST" action="{{ route('admin.gpo.wmi.destroy', trim($f['id'], '{}')) }}" onsubmit="return confirm('Delete this WMI filter?')">@csrf<button type="submit" class="gl-btn" data-sm data-danger><x-icon name="trash-2" :size="14" /><span>Delete</span></button></form>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
        <div class="gl-card mu-lg gl-empty" data-gl-none hidden><x-icon name="search" :size="26" /><strong>No WMI filter matches</strong></div>
    @endif
</section>

<script>
(function () {
    var root = document.querySelector('[data-mu-desk="gpo-wmi"]');
    if (!root) { return; }
    var input = root.querySelector('[data-gl-find]');
    var items = Array.prototype.slice.call(root.querySelectorAll('[data-gl-item]'));
    var none = root.querySelector('[data-gl-none]');
    var kind = 'all';
    function run() {
        var q = input.value.trim().toLowerCase(), n = 0;
        items.forEach(function (el) {
            var ok = (q === '' || el.getAttribute('data-gl-text').indexOf(q) !== -1) && (kind === 'all' || el.getAttribute('data-gl-state') === kind);
            el.hidden = !ok; if (ok) { n++; }
        });
        if (none) { none.hidden = n > 0 || items.length === 0; }
    }
    input.addEventListener('input', run);
    root.querySelectorAll('[data-gl-filter]').forEach(function (b) {
        b.addEventListener('click', function () { kind = b.getAttribute('data-gl-filter'); root.querySelectorAll('[data-gl-filter]').forEach(function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); }); run(); });
    });
})();
</script>

<style>
    html[data-ui="modern"] .gl-library .gl-lib__bar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 14px; }
    html[data-ui="modern"] .gl-library .gl-lib__bar .gl-search { flex: 1 1 260px; max-width: 420px; }
    html[data-ui="modern"] .gl-lib__grid { display: grid; gap: 16px; grid-template-columns: repeat(auto-fill, minmax(min(100%, 420px), 1fr)); }
    html[data-ui="modern"] .gl-qcard { display: grid; gap: 14px; padding: 18px 20px; border-radius: var(--lg-r-xl); align-content: start; min-width: 0; transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .gl-qcard:hover { transform: translateY(-3px); }
    html[data-ui="modern"] .gl-qcard[hidden] { display: none !important; }
    html[data-ui="modern"] .gl-qcard__head { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; }
    html[data-ui="modern"] .gl-qcard__head h2 { font-size: 1.15rem; font-weight: 650; letter-spacing: -.02em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-qcard__head p { font-size: 13px; color: var(--lg-text-2); margin-top: 3px; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-qcard__console { display: grid; gap: 1px; border-radius: 14px; background: rgba(0, 0, 0, .34); border: 1px solid rgba(255, 255, 255, .1); overflow: hidden; }
    html[data-ui="modern"] .gl-q { display: grid; gap: 3px; padding: 10px 14px; }
    html[data-ui="modern"] .gl-q + .gl-q { border-top: 1px dashed rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .gl-q__ns { font: 600 10.5px var(--lg-font); letter-spacing: .06em; color: var(--lg-text-3); }
    html[data-ui="modern"] .gl-q code { background: transparent !important; padding: 0 !important; border: 0 !important; color: #f4f4f5; font-size: 12.5px; line-height: 1.5; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-q code::before { content: "> "; color: var(--lg-text-3); }
    html[data-ui="modern"] .gl-qcard__foot { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 12px; }
    html[data-ui="modern"] .gl-qcard__use { display: flex; flex-wrap: wrap; gap: 6px; min-width: 0; }
    html[data-ui="modern"] .gl-qcard__use a.gl-pill:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .gl-qcard__none { font-size: 12.5px; color: var(--lg-text-3); }

    {{-- The create form as a composer: query inputs in monospace, on a console tint --}}
    html[data-ui="modern"] [data-wmi-create] { gap: 14px; }
    html[data-ui="modern"] [data-wmi-create] input[name="query[]"], html[data-ui="modern"] [data-wmi-create] input[name="namespace[]"] { font-family: ui-monospace, "SF Mono", Consolas, monospace !important; font-size: 13px !important; background: rgba(0, 0, 0, .3) !important; }
</style>
