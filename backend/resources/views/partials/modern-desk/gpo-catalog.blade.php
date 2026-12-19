{{--
    Modern view, Group Policy settings list: "The settings finder". A searchable catalog like System Settings search: a big search field, a segmented
    filter (All, Computer, User, Your own), a category sidebar with counts and the settings as inset rows (label, registry value, who it applies to).
    Your own settings carry Edit and Delete (same routes, same confirmation); the ADMX import and the add or edit form stay below as the page's own
    forms, restyled in glass. Reads $custom, $builtIn, $categories, $templates, $canManage. No extra queries. Modern view only (.mu-only).
--}}
@include('partials.modern-desk.gl-kit')
@php
    $glGroups = [];
    foreach ($builtIn as $b) {
        $glGroups[$b['category']][] = $b;
    }
    $glTotal = count($builtIn) + $custom->count();
@endphp
<section class="mu-only gl-app gl-finder" data-mu-desk="gpo-catalog" aria-label="Settings finder">
    <div class="gl-fd__search gl-rise" style="--i: 1">
        <label class="gl-search gl-fd__field"><x-icon name="search" :size="20" /><span class="sr-only">Search the settings</span><input type="search" placeholder="Search the settings" data-gl-find autocomplete="off"></label>
        <div class="gl-seg" role="group" aria-label="Filter the settings">
            <button type="button" data-gl-filter="all" aria-pressed="true">All <span class="gl-n" translate="no">{{ $glTotal }}</span></button>
            <button type="button" data-gl-filter="MACHINE" aria-pressed="false">Computer</button>
            <button type="button" data-gl-filter="USER" aria-pressed="false">User</button>
            <button type="button" data-gl-filter="own" aria-pressed="false">Your own <span class="gl-n" translate="no">{{ $custom->count() }}</span></button>
        </div>
    </div>

    <div class="gl-fd__body">
        <nav class="gl-fd__side mu-lg gl-rise" style="--i: 2" aria-label="Setting groups">
            <button type="button" data-gl-cat="" aria-pressed="true"><x-icon name="list-checks" :size="16" /><span>All settings</span></button>
            @if ($custom->isNotEmpty())<button type="button" data-gl-cat="own" aria-pressed="false"><x-icon name="pencil" :size="16" /><span>Your own settings</span><b translate="no">{{ $custom->count() }}</b></button>@endif
            @foreach ($glGroups as $cat => $rows)
                <button type="button" data-gl-cat="{{ $cat }}" aria-pressed="false"><x-icon name="sliders-horizontal" :size="16" /><span>{{ $categories[$cat] ?? $cat }}</span><b translate="no">{{ count($rows) }}</b></button>
            @endforeach
        </nav>

        <div class="gl-fd__results gl-rise" style="--i: 3">
            <p class="gl-sub gl-fd__count" aria-live="polite"><span data-gl-count translate="no">{{ $glTotal }}</span> <span>settings</span></p>

            @if ($custom->isNotEmpty())
                <section class="gl-fd__group" data-gl-group="own" data-gpo-custom-modern>
                    <h2 class="gl-fd__gh">Your own settings</h2>
                    <ul class="gl-list mu-lg">
                        @foreach ($custom as $c)
                            <li class="gl-row gl-fd__item" data-gl-item data-gl-class="{{ $c->class }}" data-gl-own="1" data-gl-text="{{ mb_strtolower($c->label.' '.$c->keyname.' '.$c->valuename.' '.$c->help) }}">
                                <span class="gl-fd__ico"><x-icon :name="$c->class === 'USER' ? 'user' : 'monitor'" :size="18" /></span>
                                <div class="gl-row__main">
                                    <strong>{{ $c->label }}</strong>
                                    <small>@if ($c->help){{ $c->help }} @endif<code class="gl-wrap" translate="no">{{ $c->keyname }}\{{ $c->valuename }}</code></small>
                                    <small>{{ $c->type }}: @if (is_array($c->options) && $c->options !== []){{ collect($c->options)->map(fn ($l, $v) => $v.' = '.$l)->implode(', ') }}@elseif ($c->range_min !== null){{ $c->range_min }} to {{ $c->range_max }}@else any @endif</small>
                                </div>
                                <span class="gl-pill gl-pill--plain">{{ $c->class === 'USER' ? 'User' : 'Computer' }}</span>
                                @if ($canManage)
                                    <a class="gl-btn" data-sm href="{{ route('admin.gpo.catalog').'?edit='.$c->id }}#gl-catalog-form"><x-icon name="pencil" :size="14" /><span>Edit</span></a>
                                    <form method="POST" action="{{ route('admin.gpo.catalog.destroy', $c->id) }}" onsubmit="return confirm('Remove this setting from the list? GPOs that set it keep the value.')">@csrf<button type="submit" class="gl-btn" data-sm data-danger><x-icon name="trash-2" :size="14" /><span>Delete</span></button></form>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @foreach ($glGroups as $cat => $rows)
                <section class="gl-fd__group" data-gl-group="{{ $cat }}">
                    <h2 class="gl-fd__gh">{{ $categories[$cat] ?? $cat }}</h2>
                    <ul class="gl-list mu-lg">
                        @foreach ($rows as $b)
                            <li class="gl-row gl-row--flat gl-fd__item" data-gl-item data-gl-class="{{ $b['class'] }}" data-gl-text="{{ mb_strtolower($b['label'].' '.$b['keyname'].' '.$b['valuename'].' '.($categories[$cat] ?? $cat)) }}">
                                <span class="gl-fd__ico"><x-icon :name="$b['class'] === 'USER' ? 'user' : 'monitor'" :size="18" /></span>
                                <div class="gl-row__main"><strong>{{ $b['label'] }}</strong><small><code class="gl-wrap" translate="no">{{ $b['keyname'] }}\{{ $b['valuename'] }}</code></small></div>
                                <span class="gl-pill gl-pill--plain">{{ $b['class'] === 'USER' ? 'User' : 'Computer' }}</span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach

            <div class="gl-card mu-lg gl-empty" data-gl-none hidden><x-icon name="search" :size="26" /><strong>No setting matches</strong><span>Try another word, or add your own setting below.</span></div>
        </div>
    </div>
</section>

<script>
(function () {
    var root = document.querySelector('[data-mu-desk="gpo-catalog"]');
    if (!root) { return; }
    var input = root.querySelector('[data-gl-find]');
    var items = Array.prototype.slice.call(root.querySelectorAll('[data-gl-item]'));
    var groups = Array.prototype.slice.call(root.querySelectorAll('[data-gl-group]'));
    var count = root.querySelector('[data-gl-count]');
    var none = root.querySelector('[data-gl-none]');
    var kind = 'all', cat = '';
    function run() {
        var q = input.value.trim().toLowerCase(), n = 0;
        items.forEach(function (li) {
            var g = li.closest('[data-gl-group]').getAttribute('data-gl-group');
            var ok = (q === '' || li.getAttribute('data-gl-text').indexOf(q) !== -1)
                && (kind === 'all' || (kind === 'own' ? li.hasAttribute('data-gl-own') : li.getAttribute('data-gl-class') === kind))
                && (cat === '' || g === cat);
            li.hidden = !ok; if (ok) { n++; }
        });
        groups.forEach(function (g) { g.hidden = !g.querySelector('[data-gl-item]:not([hidden])'); });
        if (count) { count.textContent = n; }
        if (none) { none.hidden = n > 0; }
    }
    input.addEventListener('input', run);
    root.querySelectorAll('[data-gl-filter]').forEach(function (b) {
        b.addEventListener('click', function () { kind = b.getAttribute('data-gl-filter'); root.querySelectorAll('[data-gl-filter]').forEach(function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); }); run(); });
    });
    root.querySelectorAll('[data-gl-cat]').forEach(function (b) {
        b.addEventListener('click', function () { cat = b.getAttribute('data-gl-cat'); root.querySelectorAll('[data-gl-cat]').forEach(function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); }); run(); });
    });
})();
</script>

<style>
    html[data-ui="modern"] .gl-finder .gl-fd__search { display: grid; justify-items: center; gap: 14px; padding: 6px 0 4px; }
    html[data-ui="modern"] .gl-finder .gl-fd__field { width: min(680px, 100%); }
    html[data-ui="modern"] .gl-finder .gl-fd__field > .ds-icon, html[data-ui="modern"] .gl-finder .gl-fd__field > svg { position: absolute; left: 18px; top: 50%; transform: translateY(-50%); color: var(--lg-text-3); pointer-events: none; }
    html[data-ui="modern"] .gl-finder .gl-fd__field input { padding: 15px 20px 15px 50px; font-size: 17px; border-radius: 99px; }
    html[data-ui="modern"] .gl-finder .gl-fd__body { display: grid; gap: 16px; align-items: start; }
    @media (min-width: 900px) { html[data-ui="modern"] .gl-finder .gl-fd__body { grid-template-columns: 250px minmax(0, 1fr); } html[data-ui="modern"] .gl-finder .gl-fd__side { position: sticky; top: 12px; } }
    html[data-ui="modern"] .gl-fd__side { display: grid; gap: 2px; padding: 8px; border-radius: var(--lg-r-lg); max-height: calc(100vh - 140px); overflow: auto; }
    html[data-ui="modern"] .gl-fd__side button { display: flex; align-items: center; gap: 9px; padding: 8px 11px; border: 0; border-radius: 11px; background: transparent; color: var(--lg-text-2); font: 550 13.5px var(--lg-font); text-align: left; cursor: pointer; transition: background .2s, color .2s, transform .25s var(--lg-spring); }
    html[data-ui="modern"] .gl-fd__side button > span { flex: 1; min-width: 0; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-fd__side button:hover { background: rgba(255, 255, 255, .1); color: #fff; }
    html[data-ui="modern"] .gl-fd__side button:active { transform: scale(.97); }
    html[data-ui="modern"] .gl-fd__side button[aria-pressed="true"] { background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .gl-fd__side b { font-size: 11px; opacity: .7; font-variant-numeric: tabular-nums; }
    @media (max-width: 899px) { html[data-ui="modern"] .gl-fd__side { display: flex; overflow-x: auto; max-height: none; } html[data-ui="modern"] .gl-fd__side button { flex: none; white-space: nowrap; } }
    html[data-ui="modern"] .gl-fd__results { display: grid; gap: 14px; min-width: 0; }
    html[data-ui="modern"] .gl-fd__group[hidden], html[data-ui="modern"] .gl-fd__item[hidden] { display: none !important; }
    html[data-ui="modern"] .gl-fd__count { margin: 0 6px !important; font-size: 12.5px; }
    html[data-ui="modern"] .gl-fd__gh { font-size: 12px !important; font-weight: 600 !important; letter-spacing: .1em; text-transform: uppercase !important; color: var(--lg-text-3) !important; margin: 0 0 8px 8px !important; }
    html[data-ui="modern"] .gl-fd__ico { display: grid; place-items: center; width: 34px; height: 34px; border-radius: 10px; background: rgba(255, 255, 255, .12); color: #fff; flex: none; }
    html[data-ui="modern"] .gl-fd__item .gl-row__main { flex-basis: 260px; }
    html[data-ui="modern"] .gl-fd__item .gl-row__main small code { color: var(--lg-text-2); }

    {{-- The classic tables are replaced; the ADMX card and the add form follow as glass sections --}}
    html[data-ui="modern"] [data-gpo-catalog] #gl-catalog-form { scroll-margin-top: 80px; }
    html[data-ui="modern"] [data-gpo-catalog] [data-gpo-admx-templates] .ds-input[type="file"] { padding: 8px 12px; }
    html[data-ui="modern"] [data-gpo-catalog] [data-gpo-catalog-form] { gap: 14px; }
</style>
