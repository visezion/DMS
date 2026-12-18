{{--
    Modern view, Group Policy objects: "The shelf". Every GPO is a document tile (state dot, name, versions, links, PCs that applied it, conflicts and
    "changed outside DMS" marks) on a searchable shelf with a segmented filter (All, Linked, Not linked, Conflicts); creating and importing a GPO live in
    two sheets that open from the toolbar and keep the classic forms (same routes and field names). Reads the view's $gpos, $linkCounts, $applied,
    $conflicts, $cached, $canWrite. No extra queries beyond the page's own. Modern view only (.mu-only).
--}}
@include('partials.modern-desk.gl-kit')
@php
    $glTotal = count($gpos);
    $glLinked = count(array_filter($gpos, fn ($g) => ($linkCounts[$g->guid] ?? 0) > 0));
    $glConf = (int) array_sum($conflicts);
    $glReporting = \App\Models\GroupPolicy\GpoDeviceReport::query()->count();
    $glConfGpos = count(array_filter($gpos, fn ($g) => ($conflicts[$g->guid] ?? 0) > 0));
@endphp
<section class="mu-only gl-app gl-shelf" data-mu-desk="gpo-index" aria-label="Group Policy objects">
    <ul class="gl-shelf__stats gl-rise" style="--i: 1">
        <li><b translate="no">{{ number_format($glTotal) }}</b><span>Group Policy objects</span></li>
        <li><b translate="no">{{ number_format($glLinked) }}</b><span>Linked</span></li>
        <li><b translate="no">{{ number_format($glReporting) }}</b><span>PCs reporting</span></li>
        <li @if ($glConf > 0) data-tone="warn" @endif><b translate="no">{{ number_format($glConf) }}</b><span>Conflicts with DMS policies</span></li>
    </ul>

    <div class="gl-shelf__bar gl-rise" style="--i: 2">
        <label class="gl-search"><span class="sr-only">Search Group Policy objects</span><input type="search" placeholder="Search Group Policy objects" data-gl-find autocomplete="off"></label>
        <div class="gl-seg" role="group" aria-label="Filter Group Policy objects">
            <button type="button" data-gl-filter="all" aria-pressed="true">All <span class="gl-n" translate="no">{{ $glTotal }}</span></button>
            <button type="button" data-gl-filter="linked" aria-pressed="false">Linked <span class="gl-n" translate="no">{{ $glLinked }}</span></button>
            <button type="button" data-gl-filter="unlinked" aria-pressed="false">Not linked <span class="gl-n" translate="no">{{ $glTotal - $glLinked }}</span></button>
            <button type="button" data-gl-filter="conflict" aria-pressed="false">Conflicts <span class="gl-n" translate="no">{{ $glConfGpos }}</span></button>
        </div>
        @if ($canWrite)
            <div class="gl-shelf__add">
                <button type="button" class="gl-btn" data-primary data-gl-sheet="create" aria-expanded="false"><x-icon name="plus" :size="16" /><span>Create</span></button>
                <button type="button" class="gl-btn" data-gl-sheet="import" aria-expanded="false"><x-icon name="upload" :size="16" /><span>Import</span></button>
            </div>
        @endif
    </div>

    @if ($canWrite)
        <section class="gl-card mu-lg gl-sheet" data-gl-sheet-body="create" hidden aria-label="Create a Group Policy object">
            <div class="gl-card__head"><h2>Create a Group Policy object</h2></div>
            <p class="gl-card__sub">It starts empty and linked nowhere, so it affects no PC until you link it to an OU.</p>
            <form method="POST" action="{{ route('admin.gpo.store') }}" class="gl-form gl-form--row" data-gl-create>@csrf
                <label class="gl-field">Name<input id="gl-gpo-name" name="name" required maxlength="200" value="{{ old('name') }}" placeholder="Users - Lab lockdown"></label>
                <button type="submit" class="gl-btn" data-primary><x-icon name="plus" :size="16" /><span>Create</span></button>
            </form>
        </section>
        <section class="gl-card mu-lg gl-sheet" data-gl-sheet-body="import" hidden aria-label="Import a Group Policy object">
            <div class="gl-card__head"><h2>Import a Group Policy object</h2></div>
            <p class="gl-card__sub">A new GPO from a DMS export file, or from the Registry.pol file of a Windows GPMC backup (DomainSysvol\GPO\Machine or \User). It is not linked anywhere until you link it. Settings DMS cannot write are skipped and counted.</p>
            <form method="POST" action="{{ route('admin.gpo.import') }}" enctype="multipart/form-data" class="gl-form gl-form--grid" data-gl-import>@csrf
                <label class="gl-field">Name of the new GPO<input name="name" required maxlength="200"></label>
                <label class="gl-field">File<input type="file" name="file" required></label>
                <label class="gl-field">Kind of file<select name="kind"><option value="dms">DMS export (.dms-gpo.json)</option><option value="registry_pol">Registry.pol from a GPMC backup</option></select></label>
                <label class="gl-field">Registry.pol holds<select name="class"><option value="MACHINE">Computer settings (Machine folder)</option><option value="USER">User settings (User folder)</option></select></label>
                <label class="gl-check"><input type="checkbox" name="with_filters" value="1"><span>Also apply the security filtering and WMI filter of a DMS export (only groups and filters this domain has; a missing WMI filter is created)</span></label>
                <div><button type="submit" class="gl-btn" data-primary><x-icon name="upload" :size="16" /><span>Import</span></button></div>
            </form>
        </section>
    @endif

    @if ($glTotal === 0)
        <section class="gl-card mu-lg gl-rise" style="--i: 3"><div class="gl-empty"><x-icon name="scroll-text" :size="28" /><strong>No Group Policy objects found</strong><span>The domain has none yet, or DMS could not read them.</span></div></section>
    @else
        <ul class="gl-shelf__grid" data-gl-grid>
            @foreach ($gpos as $gpo)
                @php
                    $glLinks = (int) ($linkCounts[$gpo->guid] ?? 0);
                    $glC = (int) ($conflicts[$gpo->guid] ?? 0);
                    $glBoth = $gpo->computerEnabled() && $gpo->userEnabled();
                    $glNone = ! $gpo->computerEnabled() && ! $gpo->userEnabled();
                    $glOutside = isset($cached[$gpo->guid]) && (int) $cached[$gpo->guid] !== $gpo->versionNumber;
                @endphp
                <li data-gl-gpo="{{ $gpo->guid }}" data-gl-links="{{ $glLinks > 0 ? 'linked' : 'unlinked' }}" data-gl-conflict="{{ $glC > 0 ? 1 : 0 }}" data-gl-name="{{ strtolower($gpo->name) }}" style="--i: {{ min($loop->index, 14) }}">
                    <a class="gl-doc" href="{{ route('admin.gpo.show', trim($gpo->guid, '{}')) }}">
                        <span class="gl-doc__fold" aria-hidden="true"></span>
                        <span class="gl-doc__top">
                            <span class="gl-pill" data-tone="{{ $glBoth ? 'ok' : ($glNone ? '' : 'warn') }}">{{ $glBoth ? 'On' : ($glNone ? 'Off' : ($gpo->computerEnabled() ? 'User part off' : 'Computer part off')) }}</span>
                            @if ($gpo->isProtected())<span class="gl-pill gl-pill--plain">Built in</span>@endif
                        </span>
                        <strong class="gl-doc__name" translate="no">{{ $gpo->name }}</strong>
                        <code class="gl-doc__guid">{{ $gpo->guid }}</code>
                        <span class="gl-doc__marks">
                            @if ($glC > 0)<span class="gl-pill" data-tone="warn">{{ $glC }} conflict(s)</span>@endif
                            @if ($glOutside)<span class="gl-pill" data-tone="warn">Changed outside DMS</span>@endif
                        </span>
                        <dl class="gl-doc__meta">
                            <div><dt>Version (computer / user)</dt><dd translate="no">{{ $gpo->computerVersion() }} / {{ $gpo->userVersion() }}</dd></div>
                            <div><dt>Links</dt><dd translate="no">{{ $glLinks }}</dd></div>
                            <div><dt>Applied on</dt><dd><span translate="no">{{ (int) ($applied[$gpo->guid] ?? 0) }}</span> PC(s)</dd></div>
                        </dl>
                        <span class="gl-doc__foot"><small translate="no">{{ $gpo->changed?->setTimezone(config('app.timezone'))->format('Y-m-d H:i') ?? '-' }}</small><span class="gl-doc__open">Open <x-icon name="arrow-right" :size="14" /></span></span>
                    </a>
                </li>
            @endforeach
        </ul>
        <p class="gl-empty gl-card mu-lg" data-gl-none hidden><strong>No Group Policy object matches</strong></p>
    @endif
</section>

<style>
    html[data-ui="modern"] .gl-shelf .gl-shelf__stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); border-radius: var(--lg-r-xl); overflow: hidden; background: var(--lg-fill), var(--lg-tint); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); }
    html[data-ui="modern"] .gl-shelf .gl-shelf__stats li { display: grid; gap: 2px; padding: 18px 22px; border-radius: 0; border: 0; box-shadow: none; background: none; -webkit-backdrop-filter: none; backdrop-filter: none; }
    html[data-ui="modern"] .gl-shelf .gl-shelf__stats li + li { box-shadow: inset 1px 0 0 var(--lg-sep); }
    html[data-ui="modern"] .gl-shelf .gl-shelf__stats li::before { display: none; }
    html[data-ui="modern"] .gl-shelf .gl-shelf__stats b { font-size: 2.3rem; font-weight: 250; letter-spacing: -.05em; line-height: 1; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .gl-shelf .gl-shelf__stats li[data-tone="warn"] b { color: var(--lg-warn); }
    html[data-ui="modern"] .gl-shelf .gl-shelf__stats span { font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-shelf .gl-shelf__bar { display: flex; flex-wrap: wrap; gap: 10px 12px; align-items: center; }
    html[data-ui="modern"] .gl-shelf .gl-shelf__bar .gl-search { flex: 1 1 240px; }
    html[data-ui="modern"] .gl-shelf .gl-shelf__add { display: flex; gap: 8px; margin-left: auto; }
    html[data-ui="modern"] .gl-shelf .gl-btn[aria-expanded="true"] { background: rgba(255, 255, 255, .26); }
    html[data-ui="modern"] .gl-shelf .gl-btn[data-primary][aria-expanded="true"] { background: #fff; }
    html[data-ui="modern"] .gl-shelf .gl-sheet { animation: gl-sheet .45s var(--lg-spring); transform-origin: top; }
    @keyframes gl-sheet { from { opacity: 0; transform: translateY(-10px) scale(.985); } }
    html[data-ui="modern"] .gl-shelf .gl-form { display: grid; gap: 12px; margin-top: 14px; }
    html[data-ui="modern"] .gl-shelf .gl-form--row { grid-template-columns: minmax(0, 420px) auto; align-items: end; }
    html[data-ui="modern"] .gl-shelf .gl-form--grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    html[data-ui="modern"] .gl-shelf .gl-form--grid > :is(.gl-check, div) { grid-column: 1 / -1; }
    html[data-ui="modern"] .gl-shelf .gl-check { display: flex; gap: 10px; align-items: flex-start; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-shelf .gl-shelf__grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 14px; }
    html[data-ui="modern"] .gl-shelf .gl-shelf__grid > li { min-width: 0; animation: gl-rise .6s var(--lg-spring) backwards; animation-delay: calc(.25s + var(--i, 0) * 55ms); }
    html[data-ui="modern"] .gl-shelf .gl-doc { position: relative; display: grid; gap: 8px; height: 100%; padding: 18px 20px 14px; border-radius: var(--lg-r-lg); overflow: hidden; background: var(--lg-fill), var(--lg-tint); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); transition: transform .45s var(--lg-spring), box-shadow .3s; }
    html[data-ui="modern"] .gl-shelf .gl-doc:hover { transform: translateY(-5px) rotate(-.3deg); box-shadow: var(--lg-edge), 0 26px 50px rgba(0, 0, 0, .4); }
    html[data-ui="modern"] .gl-shelf .gl-doc:active { transform: scale(.98); }
    html[data-ui="modern"] .gl-shelf .gl-doc__fold { position: absolute; top: 0; right: 0; width: 38px; height: 38px; background: linear-gradient(225deg, rgba(255, 255, 255, .22) 50%, transparent 50%); border-bottom-left-radius: 14px; pointer-events: none; }
    html[data-ui="modern"] .gl-shelf .gl-doc__top { display: flex; flex-wrap: wrap; gap: 6px; padding-right: 30px; }
    html[data-ui="modern"] .gl-shelf .gl-doc__name { color: #fff; font-size: 1.12rem; font-weight: 650; letter-spacing: -.02em; line-height: 1.2; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-shelf .gl-doc__guid { font-size: 11px; color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-shelf .gl-doc__marks { display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .gl-shelf .gl-doc__marks:empty { display: none; }
    html[data-ui="modern"] .gl-shelf .gl-doc__meta { display: grid; grid-template-columns: 1.4fr .6fr 1fr; gap: 8px; margin: 4px 0 0; padding-top: 10px; border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .gl-shelf .gl-doc__meta dt { font-size: 10.5px; letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .gl-shelf .gl-doc__meta dd { font-size: 13.5px; color: #fff; font-weight: 600; }
    html[data-ui="modern"] .gl-shelf .gl-doc__foot { display: flex; align-items: center; justify-content: space-between; gap: 8px; color: var(--lg-text-3); font-size: 12px; }
    html[data-ui="modern"] .gl-shelf .gl-doc__open { display: inline-flex; align-items: center; gap: 5px; color: #fff; font-weight: 600; transition: gap .3s var(--lg-spring); }
    html[data-ui="modern"] .gl-shelf .gl-doc:hover .gl-doc__open { gap: 9px; }
    @media (max-width: 900px) {
        html[data-ui="modern"] .gl-shelf .gl-shelf__stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        html[data-ui="modern"] .gl-shelf .gl-shelf__stats li:nth-child(3) { box-shadow: none; }
        html[data-ui="modern"] .gl-shelf .gl-shelf__stats li:nth-child(n+3) { box-shadow: inset 0 1px 0 var(--lg-sep); }
        html[data-ui="modern"] .gl-shelf .gl-shelf__stats li:nth-child(4) { box-shadow: inset 0 1px 0 var(--lg-sep), inset 1px 0 0 var(--lg-sep); }
    }
    @media (max-width: 640px) {
        html[data-ui="modern"] .gl-shelf .gl-form--row, html[data-ui="modern"] .gl-shelf .gl-form--grid { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .gl-shelf .gl-shelf__add { margin-left: 0; }
        html[data-ui="modern"] .gl-shelf .gl-shelf__grid { grid-template-columns: minmax(0, 1fr); }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .gl-shelf :is(.gl-shelf__grid > li, .gl-sheet) { animation: none !important; }
        html[data-ui="modern"] .gl-shelf .gl-doc { transition: none !important; }
    }
</style>

<script>
    (function () {
        var root = document.querySelector('[data-mu-desk="gpo-index"]');
        if (!root) return;
        var find = root.querySelector('[data-gl-find]');
        var items = [].slice.call(root.querySelectorAll('[data-gl-gpo]'));
        var none = root.querySelector('[data-gl-none]');
        var mode = 'all';
        function apply() {
            var q = find ? find.value.trim().toLowerCase() : '';
            var shown = 0;
            items.forEach(function (li) {
                var ok = (mode === 'all' || (mode === 'conflict' ? li.getAttribute('data-gl-conflict') === '1' : li.getAttribute('data-gl-links') === mode)) && (q === '' || li.getAttribute('data-gl-name').indexOf(q) !== -1 || li.getAttribute('data-gl-gpo').toLowerCase().indexOf(q) !== -1);
                li.hidden = !ok;
                if (ok) shown++;
            });
            if (none) none.hidden = shown !== 0;
        }
        if (find) find.addEventListener('input', apply);
        [].forEach.call(root.querySelectorAll('[data-gl-filter]'), function (b) {
            b.addEventListener('click', function () {
                mode = b.getAttribute('data-gl-filter');
                [].forEach.call(root.querySelectorAll('[data-gl-filter]'), function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); });
                apply();
            });
        });
        var sheets = [].slice.call(root.querySelectorAll('[data-gl-sheet]'));
        sheets.forEach(function (b) {
            b.addEventListener('click', function () {
                var want = b.getAttribute('data-gl-sheet');
                sheets.forEach(function (o) {
                    var body = root.querySelector('[data-gl-sheet-body="' + o.getAttribute('data-gl-sheet') + '"]');
                    var open = o === b && body.hidden;
                    body.hidden = !open;
                    o.setAttribute('aria-expanded', open ? 'true' : 'false');
                    if (open) { var f = body.querySelector('input'); if (f) f.focus(); }
                });
            });
        });
    })();
</script>
