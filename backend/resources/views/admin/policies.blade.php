<x-admin-layout title="Policies" heading="Policy Enforcement">
    @php
        // Presets are grouped by the first part of their category, so the gallery can be filtered by area.
        $areaOf = function (?string $category): string {
            $top = strtolower(strtok((string) $category, '/') ?: '');
            return in_array($top, ['security', 'education', 'operations', 'update'], true) ? $top : 'custom';
        };
        $areas = [
            'security' => ['label' => 'Security', 'icon' => 'shield'],
            'education' => ['label' => 'Shared and lab PCs', 'icon' => 'monitor'],
            'operations' => ['label' => 'Operations', 'icon' => 'wrench'],
            'update' => ['label' => 'Updates', 'icon' => 'refresh-cw'],
            'custom' => ['label' => 'Your own', 'icon' => 'folder'],
        ];
        $presetCounts = collect($policyCatalog)->countBy(fn ($item) => $areaOf($item['category'] ?? ''));
        $appliesLabel = ['both' => 'Groups and PCs', 'device' => 'Single PCs', 'group' => 'Groups'];
        $hasCreateErrors = $errors->hasAny(['name', 'slug', 'category']) || old('name') !== null;
    @endphp

    <style>
        .pol-row { display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem 1rem; padding: 1rem 1.25rem; border-bottom: 1px solid var(--ds-border); }
        .pol-row:last-child { border-bottom: 0; }
        .pol-row:hover { background: var(--ds-surface-2); }
        .pol-row__icon { display: inline-flex; align-items: center; justify-content: center; width: 2.5rem; height: 2.5rem; flex-shrink: 0; border-radius: 0.75rem; background: var(--ds-accent-soft); color: var(--ds-accent-text); }
        .pol-row__icon[data-area="security"] { background: var(--ds-info-bg); color: var(--ds-info-fg); }
        .pol-row__icon[data-area="education"] { background: var(--ds-success-bg); color: var(--ds-success-fg); }
        .pol-row__icon[data-area="operations"] { background: var(--ds-warning-bg); color: var(--ds-warning-fg); }
        .pol-row__main { flex: 1 1 16rem; min-width: 0; }
        .pol-row__name { font-weight: 650; color: var(--ds-text); text-decoration: none; overflow-wrap: anywhere; }
        .pol-row__name:hover { text-decoration: underline; }
        .pol-row__meta { display: flex; flex-wrap: wrap; align-items: center; gap: 0.375rem; margin-top: 0.375rem; font-size: 0.75rem; }
        .pol-row__reach { flex: 0 1 13rem; min-width: 0; font-size: 0.8125rem; color: var(--ds-text-2); }
        .pol-row__actions { display: flex; align-items: center; gap: 0.5rem; margin-left: auto; }
        .pol-filter[aria-pressed="true"], .pol-area[aria-pressed="true"] { background: var(--ds-accent-strong); border-color: var(--ds-accent-strong); color: var(--ds-on-accent); }
        .pol-filter__n { font-weight: 500; opacity: 0.8; }
        .pol-presets { display: grid; gap: 0.75rem; grid-template-columns: repeat(auto-fill, minmax(15rem, 1fr)); max-height: 26rem; overflow-y: auto; padding: 0.25rem; }
        .pol-preset { display: flex; flex-direction: column; gap: 0.375rem; text-align: left; padding: 0.875rem 1rem; border: 2px solid var(--ds-border); border-radius: var(--ds-radius); background: var(--ds-surface); color: var(--ds-text); cursor: pointer; transition: border-color .15s ease, box-shadow .15s ease; }
        .pol-preset:hover { border-color: var(--ds-border-strong); box-shadow: var(--ds-shadow); }
        .pol-preset[aria-pressed="true"] { border-color: var(--ds-accent-strong); background: var(--ds-accent-soft); }
        .pol-preset:focus-visible { outline: 2px solid var(--ds-focus); outline-offset: 2px; }
        .pol-preset__title { font-weight: 650; font-size: 0.875rem; line-height: 1.3; }
        .pol-preset__text { font-size: 0.8125rem; color: var(--ds-text-2); display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .pol-preset__foot { display: flex; flex-wrap: wrap; gap: 0.375rem; margin-top: auto; padding-top: 0.25rem; font-size: 0.6875rem; color: var(--ds-muted); }
        .pol-picked { border: 1px dashed var(--ds-border-strong); border-radius: var(--ds-radius); padding: 0.875rem 1rem; background: var(--ds-surface-2); }
        /* Filters toggle the hidden class; these components set their own display, so hidden has to win explicitly. */
        .pol-row.hidden, .pol-preset.hidden { display: none; }
        @media (prefers-reduced-motion: reduce) { .pol-preset { transition: none; } }
    </style>

    {{-- Modern view only: the policies as a rules deck (partials/modern-desk/policies-deck); it hides the classic header, numbers and list. --}}
    @include('partials.modern-desk.policies-deck')

    <div data-pol-classic>
    <x-ui.page-header title="Policies" description="Create and manage policies" help="Your policies first: open one to edit its versions and assign it to groups or PCs. Below, start a new policy from a ready-made preset or from scratch." icon="scroll-text">
        <x-ui.button variant="secondary" icon="layers" :href="route('admin.catalog')">Preset library</x-ui.button>
        <x-ui.button variant="primary" icon="plus" href="#create-policy" data-jump-create>New policy</x-ui.button>
    </x-ui.page-header>

    <section class="ds-stats" aria-label="Policy summary">
        <x-ui.stat label="Policies" :value="$totals['all']" icon="scroll-text" />
        <x-ui.stat label="Active" :value="$totals['active']" icon="circle-check" :tone="$totals['active'] > 0 ? 'success' : null" hint="Sent to PCs they are assigned to" />
        <x-ui.stat label="Assigned" :value="$totals['assigned']" icon="users" hint="Reach at least one group or PC" />
        <x-ui.stat label="Privileged" :value="$totals['privileged']" icon="shield-alert" :tone="$totals['privileged'] > 0 ? 'warning' : null" hint="Run as SYSTEM" />
    </section>
    </div>

    <div class="policy-shell space-y-6">
        {{-- Your policies --}}
        <section class="ds-card ds-card--flush" aria-labelledby="policies-title" data-pol-classic>
            <div class="ds-card__header">
                <div class="min-w-0">
                    <h2 id="policies-title" class="ds-card__title"><x-icon name="scroll-text" :size="18" /><span>Your policies</span></h2>
                    <p class="ds-card__desc">Open a policy to edit its versions and assign it.</p>
                </div>
                <span class="ds-chip whitespace-nowrap" id="policy-count" aria-live="polite"><span id="policy-count-all">{{ $policies->total() }} total</span><span id="policy-count-some" class="hidden">{{ $policies->count() }} of {{ $policies->total() }} shown</span></span>
            </div>

            @if ($policies->total() > 0)
                <div style="padding: 0.875rem 1.25rem; border-bottom: 1px solid var(--ds-border)">
                    <div class="flex flex-wrap items-center gap-3">
                        <div class="relative min-w-0 flex-1" style="flex-basis: 16rem">
                            <label for="policy-search" class="sr-only">Search Created Policies</label>
                            <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2" style="color: var(--ds-muted)"><x-icon name="search" :size="16" /></span>
                            <input id="policy-search" type="search" placeholder="Search name, slug, category" class="ds-input w-full" style="padding-left: 2.25rem">
                        </div>
                        <div class="flex flex-wrap gap-2" role="group" aria-label="Show policies by status">
                            @foreach (['all' => 'All', 'active' => 'Active', 'draft' => 'Draft', 'retired' => 'Retired'] as $key => $label)
                                <button type="button" class="ds-chip-btn pol-filter" data-status-filter="{{ $key }}" aria-pressed="{{ $key === 'all' ? 'true' : 'false' }}">{{ $label }}</button>
                            @endforeach
                        </div>
                    </div>
                </div>
            @endif

            <ul class="ds-list" id="policy-card-grid" style="display: block">
                @forelse ($policies as $policy)
                    @php
                        $versions = $versionsByPolicy[$policy->id] ?? collect();
                        $statusRaw = strtolower((string) ($policy->status ?? 'draft'));
                        $statusTone = ['active' => 'success', 'disabled' => 'warning', 'archived' => 'danger'][$statusRaw] ?? 'neutral';
                        $reach = $assignedByPolicy[$policy->id] ?? ['groups' => 0, 'devices' => 0];
                        $area = $areaOf($policy->category);
                    @endphp
                    <li class="pol-row policy-card"
                        data-policy-status="{{ $statusRaw }}"
                        data-policy-search="{{ strtolower(($policy->name ?? '').' '.($policy->slug ?? '').' '.($policy->category ?? '')) }}">
                        <span class="pol-row__icon" data-area="{{ $area }}" aria-hidden="true"><x-icon :name="$areas[$area]['icon']" :size="20" /></span>
                        <div class="pol-row__main">
                            <div class="flex flex-wrap items-center gap-2">
                                <a class="pol-row__name" href="{{ route('admin.policies.show', $policy->id) }}" translate="no">{{ $policy->name }}</a>
                                <x-ui.badge :tone="$statusTone" :label="$policy->status" />
                            </div>
                            <div class="pol-row__meta">
                                <span class="ds-chip" {!! \App\Support\Admin\PolicyCategoryLabel::translateAttribute($policy->category) !!}>{{ \App\Support\Admin\PolicyCategoryLabel::label($policy->category) }}</span>
                                <span class="ds-chip">{{ $versions->count() }} {{ $versions->count() === 1 ? 'version' : 'versions' }}</span>
                                @if (isset($privilegedPolicyIds[$policy->id]))
                                    <x-ui.badge tone="warning" icon="shield-alert" label="Privileged (runs as SYSTEM)" />
                                @endif
                                <span class="font-mono" style="color: var(--ds-muted)" translate="no">{{ $policy->slug }}</span>
                            </div>
                        </div>
                        <div class="pol-row__reach">
                            @if ($reach['groups'] + $reach['devices'] === 0)
                                <x-ui.badge tone="warning" icon="triangle-alert" label="Not assigned yet" />
                            @else
                                <p class="flex items-center gap-1.5"><x-icon name="users" :size="15" /><span>Assigned to</span></p>
                                <p class="mt-0.5 font-medium" style="color: var(--ds-text)">
                                    @if ($reach['groups'] > 0)<span>{{ $reach['groups'] }} {{ $reach['groups'] === 1 ? 'group' : 'groups' }}</span>@endif
                                    @if ($reach['groups'] > 0 && $reach['devices'] > 0)<span aria-hidden="true">·</span>@endif
                                    @if ($reach['devices'] > 0)<span>{{ $reach['devices'] }} {{ $reach['devices'] === 1 ? 'PC' : 'PCs' }}</span>@endif
                                </p>
                            @endif
                            <p class="mt-1 text-xs" style="color: var(--ds-muted)"><span>Updated:</span> <span translate="no">{{ $policy->updated_at?->isoFormat('YYYY-MM-DD HH:mm') }}</span></p>
                        </div>
                        <div class="pol-row__actions">
                            <x-ui.button variant="primary" size="sm" icon="arrow-right" :href="route('admin.policies.show', $policy->id)">Open</x-ui.button>
                            <form method="POST" action="{{ route('admin.policies.delete', $policy->id) }}" data-confirm-delete="{{ $policy->name }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="ds-icon-btn" style="color: var(--ds-danger-fg)" title="Delete" aria-label="Delete"><x-icon name="trash-2" :size="16" /></button>
                            </form>
                        </div>
                    </li>
                @empty
                    <li style="display: block; padding: 0">
                        <x-ui.empty icon="scroll-text" title="No policies yet." text="Pick a preset below and create your first policy.">
                            <x-ui.button variant="primary" icon="plus" href="#create-policy">New policy</x-ui.button>
                        </x-ui.empty>
                    </li>
                @endforelse
            </ul>
            <div id="policy-search-empty" class="hidden" role="status"><x-ui.empty icon="search" title="No policies match this search." /></div>
        </section>

        @if ($policies->hasPages())<div>{{ $policies->links() }}</div>@endif

        {{-- Create a policy --}}
        <x-ui.card id="create-policy" data-perm-form-section title="Create Policy" description="Start from a preset, or type your own." icon="plus" class="scroll-mt-20">
            <ol class="ds-steps">
                <x-ui.step number="1" :state="$hasCreateErrors ? 'done' : 'current'" title="Pick a starting point">
                    <p class="ds-help">Each preset fills in the name, category and rule. You can change everything afterwards.</p>
                    <div class="mt-3 flex flex-wrap items-center gap-3">
                        <div class="relative min-w-0 flex-1" style="flex-basis: 14rem">
                            <label for="preset-search" class="sr-only">Search presets</label>
                            <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2" style="color: var(--ds-muted)"><x-icon name="search" :size="16" /></span>
                            <input id="preset-search" type="search" placeholder="Search presets, for example USB or firewall" class="ds-input w-full" style="padding-left: 2.25rem">
                        </div>
                    </div>
                    <div class="mt-3 flex flex-wrap gap-2" role="group" aria-label="Preset areas">
                        <button type="button" class="ds-chip-btn pol-area" data-area-filter="all" aria-pressed="true"><span>All</span> <span class="pol-filter__n">{{ count($policyCatalog) }}</span></button>
                        @foreach ($areas as $key => $area)
                            @if (($presetCounts[$key] ?? 0) > 0)
                                <button type="button" class="ds-chip-btn pol-area" data-area-filter="{{ $key }}" aria-pressed="false"><x-icon :name="$area['icon']" :size="14" /><span>{{ $area['label'] }}</span> <span class="pol-filter__n">{{ $presetCounts[$key] }}</span></button>
                            @endif
                        @endforeach
                    </div>
                    <div class="pol-presets mt-3" id="preset-grid">
                        <button type="button" class="pol-preset quick-blank-btn" data-area="all" data-preset-search="" aria-pressed="false">
                            <span class="pol-preset__title flex items-center gap-2"><x-icon name="sparkles" :size="16" /><span>Start blank</span></span>
                            <span class="pol-preset__text">Type a name and pick a category; add the rule on the policy page.</span>
                        </button>
                        @foreach ($policyCatalog as $catalogItem)
                            @php $applies = $appliesLabel[$catalogItem['applies_to'] ?? 'both'] ?? $appliesLabel['both']; @endphp
                            <button type="button"
                                class="pol-preset quick-catalog-btn"
                                aria-pressed="false"
                                data-area="{{ $areaOf($catalogItem['category'] ?? '') }}"
                                data-preset-search="{{ strtolower(($catalogItem['label'] ?? '').' '.($catalogItem['description'] ?? '').' '.($catalogItem['category'] ?? '')) }}"
                                data-removable="{{ ! empty($catalogItem['remove_rules']) ? '1' : '0' }}"
                                data-catalog='@json($catalogItem)'>
                                <span class="pol-preset__title">{{ $catalogItem['label'] }}</span>
                                @if (! empty($catalogItem['description']))<span class="pol-preset__text">{{ $catalogItem['description'] }}</span>@endif
                                <span class="pol-preset__foot">
                                    <span {!! \App\Support\Admin\PolicyCategoryLabel::translateAttribute($catalogItem['category'] ?? '') !!}>{{ \App\Support\Admin\PolicyCategoryLabel::label($catalogItem['category'] ?? '') }}</span>
                                    <span aria-hidden="true">·</span>
                                    <span data-preset-applies>{{ $applies }}</span>
                                </span>
                            </button>
                        @endforeach
                    </div>
                    <div id="preset-search-empty" class="hidden mt-3" role="status"><x-ui.empty icon="search" title="No preset matches this search." text="Try another word, or start blank." /></div>
                </x-ui.step>

                <x-ui.step number="2" :state="$hasCreateErrors ? 'current' : 'todo'" title="Name it and create it">
                    <div id="catalog-info" class="pol-picked hidden mb-4" aria-live="polite">
                        <p class="text-xs font-semibold uppercase tracking-wide" style="color: var(--ds-muted)">Selected preset</p>
                        <p class="mt-1 font-semibold" id="catalog-info-label"></p>
                        <p class="mt-1 text-sm" style="color: var(--ds-text-2)" id="catalog-info-description"></p>
                        <div class="mt-2 flex flex-wrap gap-2 text-xs">
                            <span class="ds-chip"><x-icon name="users" :size="13" /><span>For:</span> <span id="catalog-info-applies"></span></span>
                            <span class="hidden" data-removal="1"><span class="ds-chip"><x-icon name="refresh-cw" :size="13" /><span>Removing the policy sets the PCs back</span></span></span>
                            <span class="hidden" data-removal="0"><span class="ds-chip"><x-icon name="triangle-alert" :size="13" /><span>Removing the policy leaves the setting as it is</span></span></span>
                        </div>
                    </div>
                    <form method="POST" action="{{ route('admin.policies.create') }}" class="create-policy-form grid gap-3 lg:grid-cols-12">
                        @csrf
                        {{-- The chosen preset: the new policy opens with its rule filled in. --}}
                        <input type="hidden" name="preset" id="policy-preset" value="{{ old('preset') }}" data-policy-preset>
                        <div class="ds-field lg:col-span-4">
                            <label class="ds-label" for="policy-name">Policy Name</label>
                            <input id="policy-name" name="name" value="{{ old('name') }}" placeholder="Block USB Storage" required class="ds-input {{ $errors->has('name') ? 'border-red-500 is-invalid' : '' }} create-policy-name"/>@error('name')<p class="ds-error" role="alert">{{ $message }}</p>@enderror
                        </div>
                        <div class="ds-field lg:col-span-3">
                            <label class="ds-label" for="policy-slug">Slug</label>
                            <input id="policy-slug" name="slug" value="{{ old('slug') }}" placeholder="security-usb-storage-block" required class="ds-input {{ $errors->has('slug') ? 'border-red-500 is-invalid' : '' }} create-policy-slug"/>@error('slug')<p class="ds-error" role="alert">{{ $message }}</p>@enderror
                            <p class="ds-help">Filled from the name. Lowercase letters, digits and dashes.</p>
                        </div>
                        <div class="ds-field lg:col-span-3">
                            <label class="ds-label" for="policy-category">Category</label>
                            <select id="policy-category" name="category" required class="ds-select {{ $errors->has('category') ? 'border-red-500 is-invalid' : '' }} create-policy-category">
                                <option value="" @selected(old('category') === null) disabled>Select category</option>
                                @foreach(($policyCategories ?? []) as $cat)
                                    <option value="{{ $cat }}" @selected(old('category') === $cat) {!! \App\Support\Admin\PolicyCategoryLabel::translateAttribute($cat) !!}>{{ \App\Support\Admin\PolicyCategoryLabel::label($cat) }}</option>
                                @endforeach
                            </select>
                            @error('category')<p class="ds-error" role="alert">{{ $message }}</p>@enderror
                        </div>
                        <div class="lg:col-span-2 flex items-start lg:pt-6">
                            <x-ui.button variant="primary" type="submit" icon="plus" class="w-full justify-center">Create</x-ui.button>
                        </div>
                    </form>
                </x-ui.step>
            </ol>
        </x-ui.card>
    </div>

    <script>
        (function () {
            // A rejected create form reloads the page at the top: bring the form (and its error) into view.
            @if ($errors->hasAny(['name', 'slug', 'category', 'priority', 'preset']))
            window.addEventListener('load', function () {
                const bad = document.querySelector('.create-policy-form .ds-error, .create-policy-form .is-invalid');
                if (bad && bad.scrollIntoView) bad.scrollIntoView({ block: 'center' });
            });
            @endif
            const nameInput = document.getElementById('policy-name');
            const slugInput = document.getElementById('policy-slug');
            const categoryInput = document.querySelector('.create-policy-category');
            const catalogInfo = document.getElementById('catalog-info');
            const policySearchInput = document.getElementById('policy-search');

            if (nameInput && slugInput) {
                nameInput.addEventListener('input', function () {
                    if (slugInput.dataset.touched === '1') return;
                    slugInput.value = nameInput.value.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
                });
                slugInput.addEventListener('input', function () { slugInput.dataset.touched = '1'; });
            }

            // Delete asks first; the name comes from a data attribute so quotes in it cannot break the script.
            document.querySelectorAll('form[data-confirm-delete]').forEach(function (form) {
                form.addEventListener('submit', function (event) {
                    const text = 'Delete this policy? Delete its versions first.';
                    if (!window.confirm(form.dataset.confirmDelete + '\n\n' + text)) event.preventDefault();
                });
            });

            document.querySelectorAll('[data-jump-create]').forEach(function (link) {
                link.addEventListener('click', function () { setTimeout(function () { document.getElementById('preset-search')?.focus({ preventScroll: true }); }, 300); });
            });

            const presets = Array.from(document.querySelectorAll('.pol-preset'));
            function pick(btn) {
                presets.forEach(function (b) { b.setAttribute('aria-pressed', b === btn ? 'true' : 'false'); });
            }

            document.querySelector('.quick-blank-btn')?.addEventListener('click', function () {
                pick(this);
                if (catalogInfo) catalogInfo.classList.add('hidden');
                if (nameInput) { nameInput.value = ''; nameInput.focus(); }
                if (slugInput) { slugInput.value = ''; delete slugInput.dataset.touched; }
                if (categoryInput) categoryInput.value = '';
                const presetInput = document.getElementById('policy-preset');
                if (presetInput) presetInput.value = '';
            });

            document.querySelectorAll('.quick-catalog-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    let item = null;
                    try { item = JSON.parse(btn.dataset.catalog || '{}'); } catch (e) { item = null; }
                    if (!item) return;
                    pick(btn);
                    const presetInput = document.getElementById('policy-preset');
                    if (presetInput) presetInput.value = item.key || '';
                    if (nameInput) nameInput.value = item.name || '';
                    if (slugInput) slugInput.value = item.slug || '';
                    if (categoryInput) {
                        const nextCategory = item.category || '';
                        if (nextCategory !== '') {
                            const hasOption = Array.from(categoryInput.options || []).some(function (opt) { return opt.value === nextCategory; });
                            if (!hasOption) {
                                const option = document.createElement('option');
                                option.value = nextCategory;
                                option.textContent = nextCategory;
                                categoryInput.appendChild(option);
                            }
                            categoryInput.value = nextCategory;
                        }
                    }
                    if (catalogInfo) {
                        // The texts come from the card itself, so they are already in the page language.
                        document.getElementById('catalog-info-label').textContent = btn.querySelector('.pol-preset__title')?.textContent.trim() || '';
                        document.getElementById('catalog-info-description').textContent = btn.querySelector('.pol-preset__text')?.textContent.trim() || '';
                        document.getElementById('catalog-info-applies').textContent = btn.querySelector('[data-preset-applies]')?.textContent.trim() || '';
                        catalogInfo.querySelectorAll('[data-removal]').forEach(function (chip) { chip.classList.toggle('hidden', chip.dataset.removal !== btn.dataset.removable); });
                        catalogInfo.classList.remove('hidden');
                    }
                    if (nameInput) nameInput.focus({ preventScroll: true });
                    catalogInfo?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                });
            });

            // Preset gallery: area pills and the search box narrow the cards together.
            const presetSearch = document.getElementById('preset-search');
            let area = 'all';
            function filterPresets() {
                const needle = String(presetSearch?.value || '').trim().toLowerCase();
                let visible = 0;
                presets.forEach(function (card) {
                    const isBlank = card.classList.contains('quick-blank-btn');
                    const show = isBlank ? needle === '' : (area === 'all' || card.dataset.area === area) && (needle === '' || (card.dataset.presetSearch || '').includes(needle));
                    card.classList.toggle('hidden', !show);
                    if (show && !isBlank) visible++;
                });
                document.getElementById('preset-search-empty')?.classList.toggle('hidden', visible > 0);
            }
            presetSearch?.addEventListener('input', filterPresets);
            document.querySelectorAll('[data-area-filter]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    area = btn.dataset.areaFilter;
                    document.querySelectorAll('[data-area-filter]').forEach(function (b) { b.setAttribute('aria-pressed', b === btn ? 'true' : 'false'); });
                    filterPresets();
                });
            });

            // Your policies: search and the status pills narrow the rows together.
            let status = 'all';
            function filterPolicies() {
                const needle = String(policySearchInput?.value || '').trim().toLowerCase();
                let visible = 0;
                const cards = document.querySelectorAll('[data-policy-search]');
                cards.forEach(function (card) {
                    const hay = card.getAttribute('data-policy-search') || '';
                    const hide = (needle !== '' && !hay.includes(needle)) || (status !== 'all' && card.dataset.policyStatus !== status);
                    card.classList.toggle('hidden', hide);
                    if (!hide) visible++;
                });
                const filtering = needle !== '' || status !== 'all';
                document.getElementById('policy-search-empty')?.classList.toggle('hidden', !(filtering && cards.length > 0 && visible === 0));
                const countAll = document.getElementById('policy-count-all');
                const countSome = document.getElementById('policy-count-some');
                if (countAll && countSome) {
                    if (!countSome.hasAttribute('data-template')) countSome.setAttribute('data-template', countSome.textContent);
                    countAll.classList.toggle('hidden', filtering);
                    countSome.classList.toggle('hidden', !filtering);
                    // The first number of the text is the number of rows still shown.
                    countSome.textContent = countSome.getAttribute('data-template').replace(/\d+/, String(visible));
                }
            }
            policySearchInput?.addEventListener('input', filterPolicies);
            document.querySelectorAll('[data-status-filter]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    status = btn.dataset.statusFilter;
                    document.querySelectorAll('[data-status-filter]').forEach(function (b) { b.setAttribute('aria-pressed', b === btn ? 'true' : 'false'); });
                    filterPolicies();
                });
            });
        })();
    </script>
</x-admin-layout>
