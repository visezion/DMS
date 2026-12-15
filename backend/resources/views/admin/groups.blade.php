<x-admin-layout title="Groups" heading="Device Groups">
    @php
        $memberCounts = $memberCounts ?? collect();
        $policyCounts = $policyCounts ?? collect();
        $packageCounts = $packageCounts ?? collect();
        $totals = $totals ?? ['members' => 0, 'policies' => 0, 'packages' => 0];
        $UiText = \App\Support\Admin\UiText::class;

        $groupRows = collect($groups->items())->map(fn ($group) => [
            'model' => $group,
            'members' => (int) ($memberCounts[$group->id] ?? 0),
            'policies' => (int) ($policyCounts[$group->id] ?? 0),
            'packages' => (int) ($packageCounts[$group->id] ?? 0),
        ]);

        // The other pages of the Devices section, as tabs; the same permission check as the sidebar.
        $navContext = \App\Support\Navigation\NavContext::forRequest();
        $deviceSection = collect(\App\Support\Navigation\AdminNavigation::visible($navContext->canClosure(), $navContext->flags()))->firstWhere('key', 'devices');
        $sectionTabs = collect($deviceSection['items'] ?? [])->map(fn ($i) => [
            'label' => $i['label'], 'url' => route($i['route']), 'icon' => $i['icon'], 'active' => $i['key'] === 'groups',
        ])->values()->all();
    @endphp
    <style>
        .gr-stat { --t: #2563eb; position: relative; display: flex; align-items: center; gap: 1rem; min-width: 0; padding: 1.1rem 1.25rem; border: 1px solid color-mix(in srgb, var(--t) 20%, var(--ds-border)); border-radius: var(--ds-radius-xl); box-shadow: var(--ds-shadow);
            background: linear-gradient(135deg, color-mix(in srgb, var(--t) 10%, var(--ds-surface)) 0%, var(--ds-surface) 90%); }
        .gr-stat--green { --t: #16a34a; } .gr-stat--purple { --t: #7c3aed; } .gr-stat--orange { --t: #ea580c; }
        .gr-stat--first { box-shadow: inset 0 -3px 0 var(--t), var(--ds-shadow); }
        .gr-stat__icon { display: flex; flex-shrink: 0; align-items: center; justify-content: center; width: 3.5rem; height: 3.5rem; border-radius: 1rem; color: var(--t); background: color-mix(in srgb, var(--t) 14%, var(--ds-surface)); }
        html[data-theme="dark"] .gr-stat__icon { color: color-mix(in srgb, var(--t) 60%, #fff); }
        .gr-stat__value { font-size: 1.85rem; line-height: 1.1; font-weight: 700; color: var(--ds-text); font-variant-numeric: tabular-nums; }
        .gr-stat__label { font-size: 1rem; font-weight: 600; color: var(--ds-text); }
        .gr-stat__hint { font-size: .8125rem; color: var(--ds-text-2); }

        .gr-tabsrow { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; border-bottom: 1px solid var(--ds-border); padding-bottom: .75rem; }
        .gr-tabsrow .ds-tabs { border-bottom: 0; flex: 1 1 auto; min-width: 0; }
        .gr-tabsrow .ds-tab { border-radius: .6rem; border-bottom: 0; }
        .gr-tabsrow .ds-tab.is-active { background: var(--ds-accent-strong); color: var(--ds-on-accent); box-shadow: 0 4px 12px -4px color-mix(in srgb, var(--ds-accent-strong) 70%, transparent); }
        .gr-tabsrow .ds-tab.is-active::after { display: none; }

        .gr-tools { display: grid; gap: .75rem; grid-template-columns: minmax(0, 1fr); }
        @media (min-width: 900px) { .gr-tools { grid-template-columns: minmax(0, 1fr) 13rem 13rem auto; align-items: center; } }
        .gr-field { position: relative; display: block; }
        .gr-field > .ds-icon { position: absolute; left: .8rem; top: 50%; transform: translateY(-50%); color: var(--ds-muted); pointer-events: none; }
        .gr-field > .ds-input, .gr-field > .ds-select { padding-left: 2.4rem; width: 100%; min-height: 2.75rem; }
        .gr-view { display: inline-flex; gap: .35rem; }
        .gr-view button { display: flex; align-items: center; justify-content: center; width: 2.75rem; height: 2.75rem; border-radius: .6rem; border: 1px solid var(--ds-border); background: var(--ds-surface); color: var(--ds-text-2); }
        .gr-view button[aria-pressed="true"] { border-color: var(--ds-accent); background: var(--ds-accent-soft); color: var(--ds-accent-text); }

        .gr-box { border: 1px solid var(--ds-border); border-radius: var(--ds-radius-xl); background: var(--ds-surface); box-shadow: var(--ds-shadow); padding: 1rem; }
        .gr-cols { display: grid; align-items: center; gap: 1rem; grid-template-columns: minmax(0, 2.6fr) repeat(3, minmax(0, .8fr)) minmax(0, 1.2fr) auto; }
        .gr-head { padding: .7rem 1.25rem; border-radius: .6rem; background: var(--ds-surface-2); font-size: .875rem; font-weight: 600; color: var(--ds-text); }
        .gr-head > :last-child { text-align: right; }
        .gr-row { position: relative; padding: .9rem 1.25rem; border-bottom: 1px solid var(--ds-border); }
        .gr-row:last-child { border-bottom: 0; }
        .gr-row::before { content: ""; position: absolute; left: 0; top: .75rem; bottom: .75rem; width: 3px; border-radius: 3px; background: var(--ds-accent); }
        .gr-row:hover { background: color-mix(in srgb, var(--ds-accent) 3%, var(--ds-surface)); }
        .gr-name { display: flex; align-items: center; gap: .9rem; min-width: 0; }
        .gr-name__icon { display: flex; flex-shrink: 0; align-items: center; justify-content: center; width: 3rem; height: 3rem; border-radius: .85rem; color: var(--ds-accent-text); background: var(--ds-accent-soft); }
        .gr-name__title { font-size: 1.05rem; font-weight: 700; color: var(--ds-text); }
        .gr-name__desc { font-size: .875rem; color: var(--ds-text-2); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .gr-count { display: inline-flex; align-items: center; gap: .55rem; color: var(--ds-text); }
        .gr-count b { display: inline-flex; min-width: 2rem; justify-content: center; padding: .15rem .6rem; border-radius: 999px; background: var(--ds-surface-2); font-weight: 600; font-variant-numeric: tabular-nums; }
        .gr-count__label { display: none; }
        .gr-actions { display: flex; align-items: center; justify-content: flex-end; gap: .5rem; }
        .gr-menu { position: relative; }
        .gr-menu > summary { list-style: none; display: flex; align-items: center; justify-content: center; width: 2.4rem; height: 2.4rem; border: 1px solid var(--ds-border); border-radius: .6rem; cursor: pointer; color: var(--ds-text-2); background: var(--ds-surface); }
        .gr-menu > summary::-webkit-details-marker { display: none; }
        .gr-menu > summary:hover, .gr-menu[open] > summary { background: var(--ds-hover); color: var(--ds-text); }
        .gr-menu__list { position: absolute; right: 0; top: calc(100% + .25rem); z-index: 30; min-width: 11rem; padding: .3rem; border: 1px solid var(--ds-border); border-radius: var(--ds-radius); background: var(--ds-surface); box-shadow: var(--ds-shadow-hover); }
        .gr-menu__list a, .gr-menu__list button { display: flex; width: 100%; align-items: center; gap: .5rem; padding: .45rem .6rem; border-radius: .4rem; font-size: .875rem; color: var(--ds-text); text-align: left; }
        .gr-menu__list a:hover, .gr-menu__list button:hover { background: var(--ds-hover); }
        .gr-menu__list .is-danger { color: var(--ds-danger-fg); }

        /* Cards: the grid view button, and every phone or narrow screen. */
        .gr-list.is-grid .gr-head { display: none; }
        .gr-list.is-grid .gr-body { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fill, minmax(min(100%, 19rem), 1fr)); }
        .gr-list.is-grid .gr-row { display: flex; flex-direction: column; align-items: stretch; gap: .75rem; border: 1px solid var(--ds-border); border-radius: var(--ds-radius); }
        .gr-list.is-grid .gr-row:last-child { border-bottom: 1px solid var(--ds-border); }
        .gr-list.is-grid .gr-count__label { display: inline; font-size: .8125rem; color: var(--ds-text-2); }
        .gr-list.is-grid .gr-counts { display: flex; flex-wrap: wrap; gap: .75rem 1.25rem; }
        .gr-list.is-grid .gr-actions { justify-content: flex-start; margin-top: auto; }
        .gr-counts { display: contents; }
        @media (max-width: 1023px) {
            .gr-head { display: none; }
            .gr-row { display: flex; flex-direction: column; align-items: stretch; gap: .75rem; }
            .gr-counts { display: flex; flex-wrap: wrap; gap: .75rem 1.25rem; }
            .gr-count__label { display: inline; font-size: .8125rem; color: var(--ds-text-2); }
            .gr-actions { justify-content: flex-start; }
            .gr-view { display: none; }
        }
    </style>

    <div class="space-y-5">
        <x-ui.page-header title="Groups" description="Organize devices into groups" help="Organize devices into groups. Open a group to manage its members, policies and packages." icon="layers" />

        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Group summary" data-groups-totals>
            <div class="gr-stat gr-stat--first">
                <span class="gr-stat__icon"><x-icon name="users" :size="28" /></span>
                <div class="min-w-0"><p class="gr-stat__value" translate="no">{{ $groups->total() }}</p><p class="gr-stat__label">Groups</p><p class="gr-stat__hint">In your organization</p></div>
            </div>
            <div class="gr-stat gr-stat--green">
                <span class="gr-stat__icon"><x-icon name="laptop" :size="28" /></span>
                <div class="min-w-0"><p class="gr-stat__value" translate="no">{{ $totals['members'] }}</p><p class="gr-stat__label">Members</p><p class="gr-stat__hint">Devices in groups</p></div>
            </div>
            <div class="gr-stat gr-stat--purple">
                <span class="gr-stat__icon"><x-icon name="shield-check" :size="28" /></span>
                <div class="min-w-0"><p class="gr-stat__value" translate="no">{{ $totals['policies'] }}</p><p class="gr-stat__label">Policies</p><p class="gr-stat__hint">Assigned to groups</p></div>
            </div>
            <div class="gr-stat gr-stat--orange">
                <span class="gr-stat__icon"><x-icon name="package" :size="28" /></span>
                <div class="min-w-0"><p class="gr-stat__value" translate="no">{{ $totals['packages'] }}</p><p class="gr-stat__label">Packages</p><p class="gr-stat__hint">Installs sent to groups</p></div>
            </div>
        </section>

        <div class="gr-tabsrow">
            @if (count($sectionTabs) > 1)<x-ui.tabs :items="$sectionTabs" label="Devices" />@else<span></span>@endif
            <x-ui.button variant="primary" icon="plus" :href="route('admin.groups.create-page')">Create Group</x-ui.button>
        </div>

        @if ($groupRows->isNotEmpty())
            <div class="gr-tools">
                <label class="gr-field"><span class="sr-only">Search groups</span><x-icon name="search" :size="18" /><input id="groups-search" type="search" placeholder="Search groups by name or description" class="ds-input" data-placeholder /></label>
                <label class="gr-field"><span class="sr-only">Show</span><x-icon name="list-checks" :size="18" />
                    <select class="ds-select" id="groups-filter">
                        <option value="all">All groups</option>
                        <option value="members">With members</option>
                        <option value="empty">Without members</option>
                        <option value="policies">With policies</option>
                    </select>
                </label>
                <label class="gr-field"><span class="sr-only">Sort</span><x-icon name="sliders-horizontal" :size="18" />
                    <select class="ds-select" id="groups-sort">
                        <option value="newest">Sort: newest first</option>
                        <option value="oldest">Sort: oldest first</option>
                        <option value="name">Sort: name A to Z</option>
                        <option value="members">Sort: most members</option>
                    </select>
                </label>
                <div class="gr-view" role="group" aria-label="{{ $UiText::t('View') }}">
                    <button type="button" aria-pressed="true" data-view="list"><x-icon name="menu" :size="18" /><span class="sr-only">List</span></button>
                    <button type="button" aria-pressed="false" data-view="grid"><x-icon name="layout-grid" :size="18" /><span class="sr-only">Cards</span></button>
                </div>
            </div>
        @endif

        @if ($groupRows->isEmpty())
            <x-ui.card>
                <x-ui.empty icon="users" title="No groups found" text="Your group catalog is empty. Create a structured rollout ring, department cohort, or policy target set to start organizing devices at scale.">
                    <x-ui.button variant="primary" icon="plus" :href="route('admin.groups.create-page')">Create First Group</x-ui.button>
                </x-ui.empty>
            </x-ui.card>
        @else
            <section class="gr-box">
                <div class="gr-list" id="groups-grid">
                    <div class="gr-head gr-cols" aria-hidden="true">
                        <span class="pl-[3.9rem]">Group name</span><span>Members</span><span>Policies</span><span>Packages</span><span>Updated</span><span>Actions</span>
                    </div>
                    <div class="gr-body" data-groups-body>
                        @foreach ($groupRows as $i => $entry)
                            @php
                                $group = $entry['model'];
                                $description = $group->description ?: 'No description provided.';
                                $searchText = mb_strtolower(trim($group->name.' '.($group->description ?? '')));
                            @endphp
                            <article class="gr-row gr-cols" data-group-card data-search="{{ $searchText }}" data-name="{{ mb_strtolower($group->name) }}" data-order="{{ $i }}" data-members="{{ $entry['members'] }}" data-policies="{{ $entry['policies'] }}">
                                <div class="gr-name">
                                    <span class="gr-name__icon"><x-icon name="users" :size="22" /></span>
                                    <div class="min-w-0">
                                        <a class="gr-name__title hover:underline" href="{{ route('admin.groups.show', $group->id) }}" translate="no">{{ $group->name }}</a>
                                        <p class="gr-name__desc" @if ($group->description) translate="no" @endif title="{{ $group->description }}">{{ $description }}</p>
                                    </div>
                                </div>
                                <div class="gr-counts">
                                    <span class="gr-count"><x-icon name="monitor" :size="18" /><span class="gr-count__label">Members</span><b translate="no">{{ $entry['members'] }}</b></span>
                                    <span class="gr-count"><x-icon name="shield-check" :size="18" /><span class="gr-count__label">Policies</span><b translate="no">{{ $entry['policies'] }}</b></span>
                                    <span class="gr-count"><x-icon name="package" :size="18" /><span class="gr-count__label">Packages</span><b translate="no">{{ $entry['packages'] }}</b></span>
                                </div>
                                <span class="inline-flex items-center gap-2 text-sm" style="color: var(--ds-text-2)"><x-icon name="calendar" :size="16" /><span class="gr-count__label">Updated</span><span translate="no">{{ $group->updated_at?->isoFormat('YYYY-MM-DD HH:mm') }}</span></span>
                                <div class="gr-actions">
                                    <x-ui.button size="sm" icon="external-link" :href="route('admin.groups.show', $group->id)">Open</x-ui.button>
                                    <details class="gr-menu" data-group-menu>
                                        <summary><x-icon name="ellipsis-vertical" :size="18" class="rotate-90" /><span class="sr-only"><span>Actions</span> <span translate="no">{{ $group->name }}</span></span></summary>
                                        <div class="gr-menu__list">
                                            <a href="{{ route('admin.groups.show', $group->id) }}"><x-icon name="pencil" :size="16" /><span>Manage members</span></a>
                                            <form method="POST" action="{{ route('admin.groups.delete', $group->id) }}" data-confirm-message="{{ app(\App\Support\UiTextLocalizer::class)->translatePlain('Delete group "'.$group->name.'"? Members will be detached and cleanup jobs will be queued.', app()->getLocale())['text'] }}">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="is-danger"><x-icon name="trash-2" :size="16" /><span>Delete</span></button>
                                            </form>
                                        </div>
                                    </details>
                                </div>
                            </article>
                        @endforeach
                    </div>
                </div>

                <div id="groups-empty-state" hidden>
                    <x-ui.empty icon="search" title="No groups match your search" text="Try a different keyword or clear the search box to see the full group catalog again." />
                </div>
            </section>
        @endif

        @if ($groups->hasPages())
            <div>{{ $groups->links() }}</div>
        @endif
    </div>

    <script>
        (function () {
            var search = document.getElementById('groups-search'), filter = document.getElementById('groups-filter'), sort = document.getElementById('groups-sort');
            var body = document.querySelector('[data-groups-body]'), list = document.getElementById('groups-grid'), emptyState = document.getElementById('groups-empty-state');
            if (!body) { return; }
            var rows = Array.prototype.slice.call(body.querySelectorAll('[data-group-card]'));
            var num = function (el, key) { return parseInt(el.getAttribute('data-' + key) || '0', 10); };

            function apply() {
                var q = search ? search.value.trim().toLowerCase() : '', f = filter ? filter.value : 'all', s = sort ? sort.value : 'newest';
                var visible = 0;
                rows.forEach(function (row) {
                    var show = (q === '' || (row.getAttribute('data-search') || '').indexOf(q) !== -1)
                        && (f === 'all' || (f === 'members' && num(row, 'members') > 0) || (f === 'empty' && num(row, 'members') === 0) || (f === 'policies' && num(row, 'policies') > 0));
                    // An inline style: the row's own display rule beats the "hidden" class.
                    row.style.display = show ? '' : 'none';
                    if (show) { visible++; }
                });
                rows.slice().sort(function (a, b) {
                    if (s === 'oldest') { return num(b, 'order') - num(a, 'order'); }
                    if (s === 'name') { return (a.getAttribute('data-name') || '').localeCompare(b.getAttribute('data-name') || ''); }
                    if (s === 'members') { return num(b, 'members') - num(a, 'members') || num(a, 'order') - num(b, 'order'); }
                    return num(a, 'order') - num(b, 'order');
                }).forEach(function (row) { body.appendChild(row); });
                if (emptyState) { emptyState.hidden = visible !== 0; }
            }
            [search, filter, sort].forEach(function (el) { if (el) { el.addEventListener(el === search ? 'input' : 'change', apply); } });

            // List or cards; the choice is remembered in this browser.
            var buttons = document.querySelectorAll('[data-view]');
            function setView(v) {
                list.classList.toggle('is-grid', v === 'grid');
                buttons.forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-view') === v ? 'true' : 'false'); });
                try { localStorage.setItem('dms.groups.view', v); } catch (e) {}
            }
            buttons.forEach(function (b) { b.addEventListener('click', function () { setView(b.getAttribute('data-view')); }); });
            try { if (localStorage.getItem('dms.groups.view') === 'grid') { setView('grid'); } } catch (e) {}

            // One actions menu open at a time; a click elsewhere or Escape closes it.
            document.addEventListener('click', function (e) { document.querySelectorAll('[data-group-menu][open]').forEach(function (m) { if (!m.contains(e.target)) { m.removeAttribute('open'); } }); });
            document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { document.querySelectorAll('[data-group-menu][open]').forEach(function (m) { m.removeAttribute('open'); }); } });
        })();
    </script>
</x-admin-layout>
