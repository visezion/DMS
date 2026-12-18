{{--
    Modern view, Software and updates > Policy categories: "Settings list". Categories sit in inset grouped lists, one group per area
    (security, shared and lab PCs, operations, updates, your own), like the rows of a phone settings screen. Adding is one row at the top;
    Rename and Delete open inline inside the row, so nothing leaves the list. Included by admin/policy-categories.blade.php, which passes
    $categoryRows (name, policy_count, preset_count) and $policyCategories; no extra queries. Shown only in the modern view (.mu-only);
    there it replaces the classic header, number cards and two-column layout (data-pcat-classic).
--}}
@php
    $muAreaOf = function (string $name): string {
        $top = strtolower(strtok($name, '/') ?: '');

        return in_array($top, ['security', 'education', 'operations', 'update'], true) ? $top : 'custom';
    };
    $muAreas = [
        'security' => ['label' => 'Security', 'icon' => 'shield'],
        'education' => ['label' => 'Shared and lab PCs', 'icon' => 'monitor'],
        'operations' => ['label' => 'Operations', 'icon' => 'wrench'],
        'update' => ['label' => 'Updates', 'icon' => 'refresh-cw'],
        'custom' => ['label' => 'Your own', 'icon' => 'folder'],
    ];
    $muGroups = $categoryRows->groupBy(fn ($row) => $muAreaOf((string) ($row['name'] ?? '')));
    $muDeleteText = app(\App\Support\UiTextLocalizer::class);
    $muOpenCat = old('current_category') ?? old('category');
@endphp

<section class="mu-only mu-desk-pcat" data-mu-desk="policy-categories" aria-label="Policy Categories">
    <header class="mu-pcat-head">
        <a class="mu-pcat-back" href="{{ route('admin.policies') }}"><x-icon name="arrow-left" :size="16" /> <span>Back to Policies</span></a>
        <h2>Policy Categories</h2>
        <p>Every policy and preset lives in a category. Add, rename or retire them here without leaving the list.</p>
        <ul class="mu-pcat-tally" aria-label="Category summary">
            <li><strong translate="no">{{ $totalCategories }}</strong> <span>Categories</span></li>
            <li><strong translate="no">{{ $totalPolicies }}</strong> <span>Policies</span></li>
            <li><strong translate="no">{{ $totalPresets }}</strong> <span>Presets</span></li>
            <li><span class="mu-pcat-lamp" data-n="{{ $inUseCount }}" aria-hidden="true"></span> <strong translate="no">{{ $inUseCount }}</strong> <span>In use</span></li>
        </ul>
    </header>

    @if ($errors->any())
        <div class="mu-pcat-alert" role="alert">
            @foreach ($errors->all() as $muError)<p>{{ $muError }}</p>@endforeach
        </div>
    @endif

    <div class="mu-pcat-sheet">
        <p class="mu-pcat-label">Add Category</p>
        <form method="POST" action="{{ route('admin.policies.categories.create') }}" class="mu-pcat-add">
            @csrf
            <label class="sr-only" for="mu-pcat-path">Category Path</label>
            <input id="mu-pcat-path" name="category" placeholder="new/category" required autocomplete="off" spellcheck="false" />
            <button type="submit" class="mu-pcat-btn mu-pcat-btn--primary"><x-icon name="plus" :size="16" /> <span>Add Category</span></button>
        </form>
        <p class="mu-pcat-hint">Use clear, reusable paths. Keep naming stable so assignments stay easy to understand.</p>
        <p class="mu-pcat-hint"><span>Example:</span> <code translate="no">security/device_control</code> <code translate="no">operations/update_management</code></p>

        @if ($categoryRows->isEmpty())
            <div class="mu-pcat-empty"><x-icon name="layers" :size="26" /> <p>No categories found.</p> <p class="mu-pcat-hint">Add your first category with the form.</p></div>
        @else
            <label class="mu-pcat-search"><x-icon name="search" :size="16" /><span class="sr-only">Search categories</span><input id="mu-pcat-q" type="search" placeholder="Search categories" autocomplete="off" /></label>

            @foreach ($muAreas as $muKey => $muArea)
                @continue(! $muGroups->has($muKey))
                <div class="mu-pcat-group" data-mu-pcat-group>
                    <p class="mu-pcat-label"><x-icon :name="$muArea['icon']" :size="14" /> <span>{{ $muArea['label'] }}</span></p>
                    <ul class="mu-pcat-list">
                        @foreach ($muGroups[$muKey] as $row)
                            @php
                                $muName = (string) ($row['name'] ?? '');
                                $muPol = (int) ($row['policy_count'] ?? 0);
                                $muPre = (int) ($row['preset_count'] ?? 0);
                                $muUse = $muPol + $muPre;
                                $muRowId = 'mu-pcat-'.substr(md5($muName), 0, 10);
                                $muOpen = $muOpenCat === $muName ? 'rename' : null;
                            @endphp
                            <li class="mu-pcat-row" data-mu-pcat-row data-filter="{{ mb_strtolower($muName) }}" data-open="{{ $muOpen }}" style="--i: {{ $loop->index }}">
                                <div class="mu-pcat-row__line">
                                    <span class="mu-pcat-lamp" data-n="{{ $muUse }}" aria-hidden="true"></span>
                                    <div class="mu-pcat-row__name">
                                        <p {!! \App\Support\Admin\PolicyCategoryLabel::translateAttribute($muName) !!}>{{ \App\Support\Admin\PolicyCategoryLabel::label($muName) }}</p>
                                        <code translate="no">{{ $muName }}</code>
                                    </div>
                                    <p class="mu-pcat-row__use" data-n="{{ $muUse }}">
                                        @if ($muUse === 0)
                                            <span>unused</span>
                                        @else
                                            <span><strong translate="no">{{ $muPol }}</strong> {{ $muPol === 1 ? 'policy' : 'policies' }}</span>
                                            <span aria-hidden="true">·</span>
                                            <span><strong translate="no">{{ $muPre }}</strong> {{ $muPre === 1 ? 'preset' : 'presets' }}</span>
                                        @endif
                                    </p>
                                    <div class="mu-pcat-row__acts">
                                        <button type="button" class="mu-pcat-btn" data-mu-pcat-toggle="rename" aria-expanded="{{ $muOpen ? 'true' : 'false' }}" aria-controls="{{ $muRowId }}-rename"><x-icon name="pencil" :size="14" /> <span>Rename</span></button>
                                        <button type="button" class="mu-pcat-btn mu-pcat-btn--icon is-danger" data-mu-pcat-toggle="delete" aria-expanded="false" aria-controls="{{ $muRowId }}-delete" title="{{ \App\Support\Admin\UiText::t('Delete or replace category') }}"><x-icon name="trash-2" :size="15" /><span class="sr-only">Delete or replace category</span></button>
                                    </div>
                                </div>

                                <form id="{{ $muRowId }}-rename" class="mu-pcat-panel" data-mu-pcat-panel="rename" method="POST" action="{{ route('admin.policies.categories.update') }}" @if ($muOpen !== 'rename') hidden @endif>
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="current_category" value="{{ $muName }}">
                                    <label for="{{ $muRowId }}-new">New Name</label>
                                    <input id="{{ $muRowId }}-new" name="new_category" value="{{ $muOpen ? old('new_category', $muName) : $muName }}" required autocomplete="off" spellcheck="false" />
                                    <button type="submit" class="mu-pcat-btn mu-pcat-btn--primary"><x-icon name="pencil" :size="15" /> <span>Rename</span></button>
                                    <button type="button" class="mu-pcat-btn" data-mu-pcat-close><span>Cancel</span></button>
                                </form>

                                <form id="{{ $muRowId }}-delete" class="mu-pcat-panel mu-pcat-panel--danger" data-mu-pcat-panel="delete" method="POST" action="{{ route('admin.policies.categories.delete') }}" data-confirm-message="{{ $muDeleteText->translatePlain('Delete this category? Policies and presets that use it move to the replacement, if you chose one.', app()->getLocale())['text'] }}" hidden>
                                    @csrf
                                    @method('DELETE')
                                    <input type="hidden" name="category" value="{{ $muName }}">
                                    <label for="{{ $muRowId }}-repl">Replace With</label>
                                    <select id="{{ $muRowId }}-repl" name="replace_with">
                                        <option value="">Delete without replacement</option>
                                        @foreach (($policyCategories ?? []) as $opt)
                                            @if ($opt !== $muName)
                                                <option value="{{ $opt }}">{{ $opt }}</option>
                                            @endif
                                        @endforeach
                                    </select>
                                    <button type="submit" class="mu-pcat-btn mu-pcat-btn--danger"><x-icon name="trash-2" :size="15" /> <span>Delete Category</span></button>
                                    <button type="button" class="mu-pcat-btn" data-mu-pcat-close><span>Cancel</span></button>
                                    <p class="mu-pcat-hint">Choose a replacement if the category is currently in use by policies or presets.</p>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
            <p class="mu-pcat-none" data-mu-pcat-none hidden role="status">No categories match your search</p>
        @endif
    </div>
</section>

<style>
    html[data-ui="modern"] [data-pcat-classic] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-pcat { display: grid !important; gap: 18px; max-width: 880px; margin: 0 auto 18px; color: var(--lg-text); font-family: var(--lg-font); }
    html[data-ui="modern"] .mu-desk-pcat h2 { margin: 0; color: #fff; font-size: clamp(2.1rem, 3.4vw, 3rem); font-weight: 800; letter-spacing: -.035em; line-height: 1.04; }
    html[data-ui="modern"] .mu-desk-pcat a:is(:link, :visited) { color: inherit; text-decoration: none; }
    html[data-ui="modern"] .mu-desk-pcat :focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page .mu-desk-pcat :not(pre) > code { padding: 0; background: none; border: 0; box-shadow: none; font: 12px/1.3 ui-monospace, Consolas, monospace; color: var(--lg-text-3); overflow-wrap: anywhere; }

    html[data-ui="modern"] .mu-pcat-head { display: grid; gap: 10px; animation: mu-pcat-rise .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] .mu-pcat-head > p { margin: 0; font-size: 15px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-pcat-back { justify-self: start; display: inline-flex; align-items: center; gap: 6px; font-size: 14px; font-weight: 500; color: var(--lg-text-2) !important; transition: color .2s, gap .2s; }
    html[data-ui="modern"] .mu-pcat-back:hover { color: #fff !important; gap: 9px; }
    html[data-ui="modern"] .mu-pcat-tally { list-style: none; margin: 4px 0 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-pcat-tally li { display: inline-flex; align-items: center; gap: 7px; padding: 7px 14px; border-radius: 99px; font-size: 13px; color: var(--lg-text-2); border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge); }
    html[data-ui="modern"] .mu-pcat-tally strong { color: #fff; font-variant-numeric: tabular-nums; }
    @keyframes mu-pcat-rise { from { opacity: 0; transform: translateY(14px); } }

    html[data-ui="modern"] .mu-pcat-lamp { width: 9px; height: 9px; flex: none; border-radius: 50%; border: 1.5px solid var(--lg-text-3); }
    html[data-ui="modern"] .mu-pcat-lamp:not([data-n="0"]) { border-color: var(--lg-ok); background: var(--lg-ok); }

    html[data-ui="modern"] .mu-pcat-alert { padding: 12px 18px; border-radius: var(--lg-r-md); border: 1px solid rgba(251, 113, 133, .5); background: rgba(251, 113, 133, .12); color: #fff; font-size: 14px; }
    html[data-ui="modern"] .mu-pcat-alert p { margin: 0; }

    html[data-ui="modern"] .mu-pcat-sheet { display: grid; gap: 14px; animation: mu-pcat-rise .6s cubic-bezier(.2, .8, .2, 1) backwards .08s; }
    html[data-ui="modern"] .mu-pcat-label { display: flex; align-items: center; gap: 7px; margin: 0 0 -6px 18px; font-size: 12px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pcat-hint { margin: 0 18px; font-size: 12.5px; line-height: 1.5; color: var(--lg-text-3); }

    {{-- Buttons --}}
    html[data-ui="modern"] .mu-pcat-btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 8px 15px; border-radius: 99px; font: 600 13px/1.2 var(--lg-font); color: var(--lg-text); background: var(--lg-control); border: 0; cursor: pointer; transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .mu-pcat-btn:hover { background: rgba(255, 255, 255, .26); }
    html[data-ui="modern"] .mu-pcat-btn:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-pcat-btn--primary { color: var(--lg-on-light); background: var(--lg-control-on); }
    html[data-ui="modern"] .mu-pcat-btn--primary:hover { background: var(--lg-control-on); filter: brightness(1.06); }
    html[data-ui="modern"] .mu-pcat-btn--icon { padding: 8px; }
    html[data-ui="modern"] .mu-pcat-btn.is-danger:hover, html[data-ui="modern"] .mu-pcat-btn--danger { color: var(--lg-bad); }
    html[data-ui="modern"] .mu-pcat-btn--danger { background: rgba(251, 113, 133, .16); }
    html[data-ui="modern"] .mu-pcat-btn--danger:hover { background: rgba(251, 113, 133, .28); }

    {{-- Add row --}}
    html[data-ui="modern"] .mu-pcat-add { display: flex; gap: 8px; align-items: center; padding: 8px 8px 8px 18px; border-radius: var(--lg-r-lg); border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"] .mu-pcat-add input { flex: 1; min-width: 0; height: 40px; border: 0; outline: 0; background: transparent; color: var(--lg-text); font: 15px ui-monospace, Consolas, monospace; }
    html[data-ui="modern"] .mu-pcat-add input::placeholder { color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pcat-add:focus-within { border-color: rgba(255, 255, 255, .55); }
    html[data-ui="modern"] .mu-pcat-add .mu-pcat-btn { height: 40px; padding: 0 18px; white-space: nowrap; }

    html[data-ui="modern"] .mu-pcat-search { position: relative; display: flex; align-items: center; margin-top: 6px; }
    html[data-ui="modern"] .mu-pcat-search > .ds-icon { position: absolute; left: 15px; color: var(--lg-text-2); pointer-events: none; }
    html[data-ui="modern"] .mu-pcat-search input { width: 100%; height: 42px; padding: 0 16px 0 40px; border-radius: 99px; font-size: 14px; color: var(--lg-text); border: 1px solid var(--lg-border); background: var(--lg-control); outline: none; }
    html[data-ui="modern"] .mu-pcat-search input::placeholder { color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pcat-search input:focus { border-color: rgba(255, 255, 255, .55); }

    {{-- Inset grouped list --}}
    html[data-ui="modern"] .mu-pcat-group { display: grid; gap: 8px; }
    html[data-ui="modern"] .mu-pcat-group[hidden] { display: none; }
    html[data-ui="modern"] .mu-pcat-list { list-style: none; margin: 0; padding: 0; border-radius: var(--lg-r-lg); border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); overflow: hidden; }
    html[data-ui="modern"] .mu-pcat-row { position: relative; animation: mu-pcat-rise .5s cubic-bezier(.2, .8, .2, 1) backwards; animation-delay: calc(.12s + var(--i, 0) * 45ms); transition: background .25s; }
    html[data-ui="modern"] .mu-pcat-row[hidden] { display: none; }
    html[data-ui="modern"] .mu-pcat-row + .mu-pcat-row::before { content: ""; position: absolute; top: 0; left: 40px; right: 0; border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-pcat-row__line { display: grid; grid-template-columns: auto minmax(0, 1fr) auto auto; gap: 14px; align-items: center; padding: 13px 14px 13px 18px; }
    html[data-ui="modern"] .mu-pcat-row[data-open] .mu-pcat-row__line, html[data-ui="modern"] .mu-pcat-row:hover .mu-pcat-row__line { background: rgba(255, 255, 255, .04); }
    html[data-ui="modern"] .mu-pcat-row__name { min-width: 0; display: grid; gap: 2px; }
    html[data-ui="modern"] .mu-pcat-row__name p { margin: 0; font-size: 15.5px; font-weight: 600; letter-spacing: -.01em; color: var(--lg-text); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-pcat-row__use { margin: 0; display: inline-flex; flex-wrap: wrap; gap: 5px; font-size: 12.5px; color: var(--lg-text-2); white-space: nowrap; }
    html[data-ui="modern"] .mu-pcat-row__use[data-n="0"] { color: var(--lg-text-3); font-style: italic; }
    html[data-ui="modern"] .mu-pcat-row__use strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pcat-row__acts { display: flex; gap: 6px; }

    {{-- Inline edit panel --}}
    html[data-ui="modern"] .mu-pcat-panel { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 10px; margin: 0; padding: 12px 14px 14px 40px; background: rgba(0, 0, 0, .18); border-top: 1px solid var(--lg-sep); animation: mu-pcat-open .3s var(--lg-spring); }
    html[data-ui="modern"] .mu-pcat-panel[hidden] { display: none; }
    html[data-ui="modern"] .mu-pcat-panel label { font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-pcat-panel :is(input:not([type="hidden"]), select) { flex: 1 1 200px; min-width: 0; height: 38px; padding: 0 14px; border-radius: 99px; border: 1px solid var(--lg-border); background-color: var(--lg-control); color: var(--lg-text); font: 14px ui-monospace, Consolas, monospace; outline: none; }
    html[data-ui="modern"] .mu-pcat-panel select { font-family: var(--lg-font); }
    html[data-ui="modern"] .mu-pcat-panel select option { color: #111; }
    html[data-ui="modern"] .mu-pcat-panel :is(input, select):focus { border-color: rgba(255, 255, 255, .55); }
    html[data-ui="modern"] .mu-pcat-panel .mu-pcat-hint { flex-basis: 100%; margin: 0; }
    html[data-ui="modern"] .mu-pcat-panel--danger { background: rgba(251, 113, 133, .08); }
    @keyframes mu-pcat-open { from { opacity: 0; transform: translateY(-6px); } }

    html[data-ui="modern"] .mu-pcat-empty { display: grid; justify-items: center; gap: 6px; padding: 34px; text-align: center; border-radius: var(--lg-r-lg); border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint); }
    html[data-ui="modern"] .mu-pcat-empty p { margin: 0; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-pcat-none { margin: 0; padding: 24px; text-align: center; font-size: 14px; color: var(--lg-text-2); }

    @media (max-width: 640px) {
        html[data-ui="modern"] .mu-pcat-row__line { grid-template-columns: auto minmax(0, 1fr) auto; row-gap: 8px; }
        html[data-ui="modern"] .mu-pcat-row__use { grid-column: 2 / -1; grid-row: 2; white-space: normal; }
        html[data-ui="modern"] .mu-pcat-panel { padding-left: 18px; }
        html[data-ui="modern"] .mu-pcat-add { flex-wrap: wrap; padding-right: 12px; }
        html[data-ui="modern"] .mu-pcat-add .mu-pcat-btn { width: 100%; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-pcat, html[data-ui="modern"] .mu-desk-pcat * { animation: none !important; transition: none !important; }
    }
</style>

<script>
    (function () {
        var root = document.querySelector('.mu-desk-pcat');
        if (!root) { return; }
        function setOpen(row, which) {
            row.querySelectorAll('[data-mu-pcat-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-mu-pcat-panel') !== which; });
            row.querySelectorAll('[data-mu-pcat-toggle]').forEach(function (b) { b.setAttribute('aria-expanded', b.getAttribute('data-mu-pcat-toggle') === which ? 'true' : 'false'); });
            if (which) { row.setAttribute('data-open', which); } else { row.removeAttribute('data-open'); }
        }
        root.addEventListener('click', function (e) {
            var row = e.target.closest('[data-mu-pcat-row]');
            if (!row) { return; }
            var t = e.target.closest('[data-mu-pcat-toggle]');
            if (t) {
                var which = t.getAttribute('data-mu-pcat-toggle');
                root.querySelectorAll('[data-mu-pcat-row][data-open]').forEach(function (r) { if (r !== row) { setOpen(r, null); } });
                setOpen(row, row.getAttribute('data-open') === which ? null : which);
                var input = row.querySelector('[data-mu-pcat-panel="' + which + '"]:not([hidden]) input:not([type="hidden"]), [data-mu-pcat-panel="' + which + '"]:not([hidden]) select');
                if (input) { input.focus(); if (input.select) { input.select(); } }
                return;
            }
            if (e.target.closest('[data-mu-pcat-close]')) { setOpen(row, null); }
        });
        root.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') { return; }
            var row = e.target.closest('[data-mu-pcat-row][data-open]');
            if (row) { setOpen(row, null); }
        });
        root.querySelectorAll('[data-mu-pcat-row][data-open="rename"]').forEach(function (r) { setOpen(r, 'rename'); });

        var q = document.getElementById('mu-pcat-q'), none = root.querySelector('[data-mu-pcat-none]');
        if (q) {
            q.addEventListener('input', function () {
                var text = q.value.trim().toLowerCase(), shown = 0;
                root.querySelectorAll('[data-mu-pcat-group]').forEach(function (g) {
                    var any = 0;
                    g.querySelectorAll('[data-mu-pcat-row]').forEach(function (r) {
                        var ok = text === '' || (r.getAttribute('data-filter') || '').indexOf(text) !== -1;
                        r.hidden = !ok;
                        if (ok) { any++; }
                    });
                    g.hidden = any === 0;
                    shown += any;
                });
                if (none) { none.hidden = shown !== 0; }
            });
        }
    })();
</script>
