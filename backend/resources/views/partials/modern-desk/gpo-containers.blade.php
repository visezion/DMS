{{--
    Modern view, Group Policy Organization: "The column browser". The domain's OUs as a Finder-style column view (one column per level along the
    path to the open OU, plus a column for the OUs inside it), a find-an-OU search that lists every OU with its path, and the open OU as an
    inspector below (the page's own forms, restyled in glass by the rules at the end of this file: header, actions, PCs, links, OUs inside). The
    classic tree stays in the page for the classic view. Reads $tree, $selected, $root, $unplacedCount. Modern view only (.mu-only).
--}}
@include('partials.modern-desk.gl-kit')
@php
    $glPath = $selected === 'unplaced' ? [] : $tree->path($selected);
    $glCols = [];
    if ($root !== null) {
        $glCols[] = ['title' => null, 'keys' => [$root]];
        foreach ($glPath as $p) {
            $glCols[] = ['title' => $p->name, 'keys' => $tree->children(\App\Services\GroupPolicy\OuTree::key($p->dn))];
        }
        if ($selected === 'unplaced') {
            $glCols[] = ['title' => null, 'keys' => $tree->children($root)];
        }
    }
    $glCols = array_values(array_filter($glCols, fn ($c) => $c['keys'] !== []));
    $glOnPath = array_map(fn ($p) => \App\Services\GroupPolicy\OuTree::key($p->dn), $glPath);
@endphp
<section class="mu-only gl-app gl-colbrowser" data-mu-desk="gpo-containers" aria-label="OU browser">
    <div class="gl-cb__bar gl-rise" style="--i: 1">
        <label class="gl-search"><span class="sr-only">Find an OU</span><input type="search" placeholder="Find an OU" data-gl-ou-find autocomplete="off"></label>
        <div class="gl-seg" role="group" aria-label="OU view">
            <button type="button" data-gl-ou-all aria-pressed="false">All OUs <span class="gl-n" translate="no">{{ count($tree->ordered()) }}</span></button>
            @if ($unplacedCount > 0)<a href="{{ route('admin.gpo.containers', ['ou' => 'unplaced']) }}" @if ($selected === 'unplaced') aria-current="page" @endif>Computers in no OU <span class="gl-n" translate="no">{{ $unplacedCount }}</span></a>@endif
        </div>
    </div>

    @if ($root !== null)
        <div class="gl-cb__browser mu-lg gl-rise" style="--i: 2" data-gl-cols>
            @foreach ($glCols as $col)
                <section class="gl-cb__col" aria-label="{{ $col['title'] ?? 'Domain' }}" style="--c: {{ $loop->index }}">
                    @if ($col['title'])<h2 class="gl-cb__ch" translate="no">{{ $col['title'] }}</h2>@endif
                    <ul>
                        @foreach ($col['keys'] as $k)
                            @php
                                $kc = $tree->container($k);
                                $kk = $tree->children($k);
                                $on = $k === $selected;
                                $path = in_array($k, $glOnPath, true);
                                $tot = $tree->total($k);
                            @endphp
                            <li>
                                <a href="{{ route('admin.gpo.containers', ['ou' => $kc->dn]) }}" class="gl-cb__row" @if ($on) aria-current="page" data-on @elseif ($path) data-path @endif>
                                    <x-icon :name="$kc->type === 'domain' ? 'server' : ($on || $path ? 'folder-open' : 'folder')" :size="18" />
                                    <span class="gl-cb__name" translate="no">{{ $kc->name }}</span>
                                    @if ($kc->blocksInheritance)<x-icon name="shield-off" :size="14" label="Blocks inheritance" />@endif
                                    @if ($tot > 0)<span class="gl-cb__chip" title="PCs here and in the OUs inside"><x-icon name="monitor" :size="11" /><span translate="no">{{ $tot }}</span></span>@endif
                                    @if ($kc->links !== [])<span class="gl-cb__chip" title="GPOs linked here"><x-icon name="scroll-text" :size="11" /><span translate="no">{{ count($kc->links) }}</span></span>@endif
                                    @if ($kk !== [])<x-icon name="chevron-right" :size="14" class="gl-cb__go" />@endif
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
            @if ($selected !== 'unplaced' && $tree->children($selected) === [])
                <section class="gl-cb__col gl-cb__col--empty" style="--c: {{ count($glCols) }}"><p><x-icon name="folder" :size="22" /><span>No OUs inside.</span></p></section>
            @endif
        </div>

        <div class="gl-cb__results mu-lg" data-gl-ou-results hidden>
            <ul>
                @foreach ($tree->ordered() as $k)
                    @php $oc = $tree->container($k); @endphp
                    <li data-gl-ou="{{ mb_strtolower($oc->name.' '.$oc->dn) }}">
                        <a href="{{ route('admin.gpo.containers', ['ou' => $oc->dn]) }}" class="gl-cb__row">
                            <x-icon :name="$oc->type === 'domain' ? 'server' : 'folder'" :size="18" />
                            <span class="gl-cb__name"><b translate="no">{{ $oc->name }}</b> <small translate="no">{{ implode(' / ', array_map(fn ($p) => $p->name, $tree->path($k))) }}</small></span>
                            @if ($tree->total($k) > 0)<span class="gl-cb__chip"><x-icon name="monitor" :size="11" /><span translate="no">{{ $tree->total($k) }}</span></span>@endif
                        </a>
                    </li>
                @endforeach
            </ul>
            <p class="gl-cb__none" data-gl-ou-none hidden>No OU matches.</p>
        </div>
    @endif
</section>

<script>
(function () {
    var root = document.querySelector('[data-mu-desk="gpo-containers"]');
    if (!root) { return; }
    var cols = root.querySelector('[data-gl-cols]');
    if (cols) { cols.scrollLeft = cols.scrollWidth; }
    var box = root.querySelector('[data-gl-ou-results]');
    var input = root.querySelector('[data-gl-ou-find]');
    var all = root.querySelector('[data-gl-ou-all]');
    var items = box ? Array.prototype.slice.call(box.querySelectorAll('[data-gl-ou]')) : [];
    var none = root.querySelector('[data-gl-ou-none]');
    function run() {
        var q = input.value.trim().toLowerCase();
        var open = q !== '' || all.getAttribute('aria-pressed') === 'true';
        box.hidden = !open;
        if (cols) { cols.hidden = open; }
        var n = 0;
        items.forEach(function (li) { var hit = q === '' || li.getAttribute('data-gl-ou').indexOf(q) !== -1; li.hidden = !hit; if (hit) { n++; } });
        if (none) { none.hidden = n > 0; }
    }
    if (input && box) { input.addEventListener('input', run); }
    if (all && box) { all.addEventListener('click', function () { all.setAttribute('aria-pressed', all.getAttribute('aria-pressed') === 'true' ? 'false' : 'true'); run(); }); }
})();
</script>

<style>
    {{-- The column browser --}}
    html[data-ui="modern"] .gl-colbrowser .gl-cb__bar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 14px; }
    html[data-ui="modern"] .gl-colbrowser .gl-cb__bar .gl-search { flex: 1 1 260px; max-width: 420px; }
    html[data-ui="modern"] .gl-cb__browser { display: flex; overflow-x: auto; overscroll-behavior-x: contain; scroll-snap-type: x proximity; border-radius: var(--lg-r-xl); padding: 0; min-height: 190px; max-height: 330px; }
    html[data-ui="modern"] .gl-cb__browser[hidden], html[data-ui="modern"] .gl-cb__results[hidden] { display: none !important; }
    html[data-ui="modern"] .gl-cb__col { flex: 0 0 268px; min-width: 0; padding: 8px; overflow-y: auto; scroll-snap-align: start; border-right: 1px solid var(--lg-sep); animation: gl-col .55s var(--lg-spring) backwards; animation-delay: calc(var(--c, 0) * 90ms); }
    @keyframes gl-col { from { opacity: 0; transform: translateX(26px); } }
    html[data-ui="modern"] .gl-cb__col:last-child { border-right: 0; flex-grow: 1; }
    html[data-ui="modern"] .gl-cb__col ul, html[data-ui="modern"] .gl-cb__results ul { display: grid; gap: 2px; }
    html[data-ui="modern"] .gl-cb__ch { padding: 6px 10px 6px; font-size: 11px !important; font-weight: 600 !important; letter-spacing: .1em; text-transform: uppercase !important; color: var(--lg-text-3) !important; position: sticky; top: -8px; margin: -8px -8px 4px !important; background: rgba(12, 12, 16, .35); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); z-index: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .gl-cb__row { display: flex; align-items: center; gap: 9px; padding: 8px 10px; border-radius: 11px; color: var(--lg-text-2); font-size: 14px; font-weight: 550; transition: background .2s, color .2s, transform .25s var(--lg-spring); min-width: 0; }
    html[data-ui="modern"] .gl-cb__row:hover { background: rgba(255, 255, 255, .1); color: #fff; }
    html[data-ui="modern"] .gl-cb__row:active { transform: scale(.98); }
    html[data-ui="modern"] .gl-cb__row[data-path] { background: rgba(255, 255, 255, .1); color: #fff; }
    html[data-ui="modern"] .gl-cb__row[data-on] { background: var(--lg-control-on); color: var(--lg-on-light) !important; }
    html[data-ui="modern"] .gl-cb__row[data-on] .gl-cb__chip { color: #27272a; background: rgba(0, 0, 0, .1); }
    html[data-ui="modern"] .gl-cb__name { flex: 1 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .gl-cb__name small { color: var(--lg-text-3); font-size: 11.5px; margin-left: 6px; }
    html[data-ui="modern"] .gl-cb__chip { display: inline-flex; align-items: center; gap: 3px; padding: 1px 7px; border-radius: 99px; font-size: 11px; font-weight: 650; background: rgba(255, 255, 255, .12); color: var(--lg-text-2); font-variant-numeric: tabular-nums; flex: none; }
    html[data-ui="modern"] .gl-cb__go { flex: none; opacity: .55; }
    html[data-ui="modern"] .gl-cb__col--empty { display: grid; place-items: center; color: var(--lg-text-3); font-size: 13px; }
    html[data-ui="modern"] .gl-cb__col--empty p { display: grid; justify-items: center; gap: 6px; }
    html[data-ui="modern"] .gl-cb__results { padding: 8px; border-radius: var(--lg-r-xl); max-height: 340px; overflow: auto; }
    html[data-ui="modern"] .gl-cb__results li[hidden] { display: none; }
    html[data-ui="modern"] .gl-cb__none { padding: 14px; color: var(--lg-text-2); font-size: 13.5px; }

    {{-- The classic tree is replaced; the open OU becomes the inspector under the browser --}}
    html[data-ui="modern"] [data-gpo-containers] .ou-tree-card { display: none !important; }
    html[data-ui="modern"] [data-gpo-containers] .ou-layout { display: block; }
    html[data-ui="modern"] [data-gpo-containers] .ou-detail { display: grid; gap: 16px; }
    html[data-ui="modern"] [data-gpo-containers] .ou-head { padding: 22px 26px; gap: 16px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] [data-gpo-containers] .ou-crumbs { font-size: 12px; letter-spacing: .04em; color: var(--lg-text-3); }
    html[data-ui="modern"] [data-gpo-containers] .ou-crumbs a { color: var(--lg-text-2); }
    html[data-ui="modern"] [data-gpo-containers] .ou-head-icon { width: 52px; height: 52px; border-radius: 16px; background: var(--lg-control); color: #fff; border: 1px solid var(--lg-border); }
    html[data-ui="modern"] [data-gpo-containers] .ou-head-title { font-family: var(--lg-font); font-size: clamp(1.4rem, 2.4vw, 2rem); letter-spacing: -.035em; color: #fff; }
    html[data-ui="modern"] [data-gpo-containers] .ou-head-dn { color: var(--lg-text-3); }
    html[data-ui="modern"] [data-gpo-containers] .ou-stats { gap: 0; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .1); overflow: hidden; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); }
    html[data-ui="modern"] [data-gpo-containers] .ou-stat { background: transparent; border: 0; border-radius: 0; border-right: 1px solid var(--lg-sep); padding: 12px 16px; }
    html[data-ui="modern"] [data-gpo-containers] .ou-stat:last-child { border-right: 0; }
    html[data-ui="modern"] [data-gpo-containers] .ou-stat-value { color: #fff; font-size: 1.6rem; letter-spacing: -.03em; }
    html[data-ui="modern"] [data-gpo-containers] .ou-stat-label { color: var(--lg-text-3); }
    html[data-ui="modern"] [data-gpo-containers] .ou-actions { border-top-color: var(--lg-sep); gap: 8px; }
    html[data-ui="modern"] [data-gpo-containers] .ou-pop-body { background: rgba(24, 24, 28, .82); border: 1px solid var(--lg-border); border-radius: var(--lg-r-md); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-shadow); }
    html[data-ui="modern"] [data-gpo-containers] .ou-add-body, html[data-ui="modern"] [data-gpo-containers] .ou-gpo-add { background: rgba(255, 255, 255, .06); border-color: rgba(255, 255, 255, .1); border-radius: var(--lg-r-md); }
    html[data-ui="modern"] [data-gpo-containers] .ou-pick { background: rgba(0, 0, 0, .18); border-color: rgba(255, 255, 255, .1); border-radius: 14px; }
    html[data-ui="modern"] [data-gpo-containers] :is(.ou-pick li, .ou-gpos > li, .ou-effective > li, .ou-summary > li) { border-bottom-color: var(--lg-sep); }
    html[data-ui="modern"] [data-gpo-containers] .ou-pick label:hover { background: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] [data-gpo-containers] .ou-chip { background: rgba(255, 255, 255, .12); color: var(--lg-text-2); }
    html[data-ui="modern"] [data-gpo-containers] .ou-order { background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] [data-gpo-containers] :is(.ou-gpo-name, .ou-summary a, .ou-pc) { color: #fff; }
    html[data-ui="modern"] [data-gpo-containers] .ou-panels { grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr); gap: 16px; align-items: start; }
    html[data-ui="modern"] [data-gpo-containers] .ou-panels > :nth-child(1) { grid-column: 1; grid-row: 1 / span 2; }
    html[data-ui="modern"] [data-gpo-containers] .ou-panels > :nth-child(2) { grid-column: 2; grid-row: 1; }
    html[data-ui="modern"] [data-gpo-containers] .ou-panels > :nth-child(3) { grid-column: 2; grid-row: 2; }
    @media (max-width: 1100px) {
        html[data-ui="modern"] [data-gpo-containers] .ou-panels { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] [data-gpo-containers] .ou-panels > :nth-child(n) { grid-column: 1; grid-row: auto; }
    }
    @media (max-width: 640px) {
        html[data-ui="modern"] .gl-cb__col { flex-basis: 78%; }
        html[data-ui="modern"] [data-gpo-containers] .ou-head { padding: 16px; }
    }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .gl-cb__col { animation: none !important; } }
</style>
