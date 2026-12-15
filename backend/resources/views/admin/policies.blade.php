<x-admin-layout title="Policies" heading="Policy Enforcement">
    @php
        $policyRows = collect($policies->items());
        $activeOnPage = $policyRows->filter(fn ($p) => strtolower((string) ($p->status ?? '')) === 'active')->count();
        $privilegedOnPage = $policyRows->filter(fn ($p) => isset($privilegedPolicyIds[$p->id]))->count();
    @endphp
    <x-ui.page-header title="Policies" description="Create and manage policies" help="Create policies from presets, then manage the policies you have created." icon="scroll-text">
        <x-ui.button variant="secondary" icon="layers" :href="route('admin.catalog')">Preset library</x-ui.button>
    </x-ui.page-header>

    <section class="ds-stats" aria-label="Policy summary">
        <x-ui.stat label="Policies" :value="$policies->total()" icon="scroll-text" />
        <x-ui.stat label="Active on this page" :value="$activeOnPage" icon="circle-check" />
        <x-ui.stat label="Privileged on this page" :value="$privilegedOnPage" icon="shield-alert" :tone="$privilegedOnPage > 0 ? 'warning' : null" hint="Run as SYSTEM" />
        <x-ui.stat label="Presets" :value="count($policyCatalog)" icon="library" />
    </section>

    <div class="policy-shell space-y-4">
        <x-ui.card title="Create Policy" description="Start from a preset, or type your own." icon="plus">
            <ol class="ds-steps">
                <x-ui.step number="1" state="current" title="One-Click Fill">
                    <div class="flex flex-wrap gap-2">
                        @foreach($policyCatalog as $catalogItem)
                            <button
                                type="button"
                                class="ds-chip-btn quick-catalog-btn"
                                title="{{ $catalogItem['description'] ?? '' }}"
                                data-catalog='@json($catalogItem)'>{{ $catalogItem['label'] }}</button>
                        @endforeach
                    </div>
                    <div id="catalog-info" class="hidden mt-3"><x-ui.alert tone="info">
                        <p class="font-semibold" id="catalog-info-label"></p>
                        <p class="mt-1" id="catalog-info-description"></p>
                        <p class="mt-1">Applies to: <span id="catalog-info-applies"></span></p>
                        <p class="mt-1">Remove policy: <span id="catalog-info-remove"></span></p>
                    </x-ui.alert></div>
                </x-ui.step>
                <x-ui.step number="2" title="Name it and create it">
                    <form method="POST" action="{{ route('admin.policies.create') }}" class="create-policy-form grid gap-3 lg:grid-cols-12">
                        @csrf
                        <div class="ds-field lg:col-span-4">
                            <label class="ds-label" for="policy-name">Policy Name</label>
                            <input id="policy-name" name="name" value="{{ old('name') }}" placeholder="Block USB Storage" required class="ds-input {{ $errors->has('name') ? 'border-red-500 is-invalid' : '' }} create-policy-name"/>@error('name')<p class="ds-error" role="alert">{{ $message }}</p>@enderror
                        </div>
                        <div class="ds-field lg:col-span-4">
                            <label class="ds-label" for="policy-slug">Slug</label>
                            <input id="policy-slug" name="slug" value="{{ old('slug') }}" placeholder="security-usb-storage-block" required class="ds-input {{ $errors->has('slug') ? 'border-red-500 is-invalid' : '' }} create-policy-slug"/>@error('slug')<p class="ds-error" role="alert">{{ $message }}</p>@enderror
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
                        <div class="lg:col-span-1 flex items-end">
                            <x-ui.button variant="primary" type="submit" icon="plus" class="w-full justify-center">Create</x-ui.button>
                        </div>
                    </form>
                </x-ui.step>
            </ol>
        </x-ui.card>

        <x-ui.section title="Created policies" text="Open a policy to edit its versions and assign it." icon="scroll-text" />

        <div class="ds-card">
            <div class="ds-card__body">
                <label for="policy-search" class="ds-label">Search Created Policies</label>
                <div class="mt-1 flex flex-wrap items-center gap-2">
                    <input id="policy-search" type="text" placeholder="Search name, slug, category" class="ds-input min-w-0 flex-1">
                    <span class="ds-chip whitespace-nowrap" id="policy-count" aria-live="polite"><span id="policy-count-all">{{ $policies->total() }} total</span><span id="policy-count-some" class="hidden">{{ $policies->count() }} of {{ $policies->total() }} shown</span></span>
                </div>
            </div>
        </div>

        <div id="policy-card-grid" class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                @forelse($policies as $policy)
                    @php
                        $versions = $versionsByPolicy[$policy->id] ?? collect();
                        $statusRaw = strtolower((string) ($policy->status ?? 'draft'));
                        $statusTone = 'neutral';
                        if ($statusRaw === 'active') {
                            $statusTone = 'success';
                        } elseif ($statusRaw === 'disabled') {
                            $statusTone = 'warning';
                        } elseif ($statusRaw === 'archived') {
                            $statusTone = 'danger';
                        }
                    @endphp
                    <article
                        class="policy-card ds-card flex flex-col"
                        data-policy-search="{{ strtolower(($policy->name ?? '').' '.($policy->slug ?? '').' '.($policy->category ?? '')) }}">
                        <div class="ds-card__body flex flex-1 flex-col gap-3">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <h3 class="font-semibold leading-tight" translate="no">{{ $policy->name }}</h3>
                                    <p class="font-mono text-[11px] mt-1 break-all" style="color: var(--ds-muted)" translate="no">{{ $policy->slug }}</p>
                                </div>
                                <x-ui.badge :tone="$statusTone" :label="$policy->status" />
                            </div>

                            <div class="flex flex-wrap items-center gap-2 text-xs">
                                <span class="ds-chip" {!! \App\Support\Admin\PolicyCategoryLabel::translateAttribute($policy->category) !!}>{{ \App\Support\Admin\PolicyCategoryLabel::label($policy->category) }}</span>
                                <span class="ds-chip">{{ $versions->count() }} {{ $versions->count() === 1 ? 'version' : 'versions' }}</span>
                                @if(isset($privilegedPolicyIds[$policy->id]))
                                    <x-ui.badge tone="warning" icon="shield-alert" label="Privileged (runs as SYSTEM)" />
                                @endif
                            </div>

                            <p class="text-xs" style="color: var(--ds-muted)"><span>Updated:</span> <span translate="no">{{ $policy->updated_at?->isoFormat('YYYY-MM-DD HH:mm') }}</span></p>

                            <div class="mt-auto flex items-center gap-2 pt-1">
                                <x-ui.button variant="primary" size="sm" icon="arrow-right" :href="route('admin.policies.show', $policy->id)">Open</x-ui.button>
                                <form method="POST" action="{{ route('admin.policies.delete', $policy->id) }}" onsubmit="return confirm('Delete policy {{ $policy->name }}? Delete versions first.');">
                                    @csrf
                                    @method('DELETE')
                                    <x-ui.button variant="danger" size="sm" icon="trash-2" type="submit">Delete</x-ui.button>
                                </form>
                            </div>
                        </div>
                    </article>
                @empty
                    <div class="md:col-span-2 xl:col-span-3">
                        <x-ui.empty icon="scroll-text" title="No policies yet." text="Pick a preset above and create your first policy.">
                            <x-ui.button variant="secondary" icon="layers" :href="route('admin.catalog')">Preset library</x-ui.button>
                        </x-ui.empty>
                    </div>
                @endforelse
        </div>
        <div id="policy-search-empty" class="hidden" role="status"><x-ui.empty icon="search" title="No policies match this search." /></div>

        <div class="mt-4">{{ $policies->links() }}</div>
    </div>

    <script>
        (function () {
            const nameInput = document.getElementById('policy-name');
            const slugInput = document.getElementById('policy-slug');
            const categoryInput = document.querySelector('.create-policy-category');
            const catalogInfo = document.getElementById('catalog-info');
            const catalogInfoLabel = document.getElementById('catalog-info-label');
            const catalogInfoDescription = document.getElementById('catalog-info-description');
            const catalogInfoApplies = document.getElementById('catalog-info-applies');
            const catalogInfoRemove = document.getElementById('catalog-info-remove');
            const policySearchInput = document.getElementById('policy-search');
            if (nameInput && slugInput) {
                nameInput.addEventListener('input', function () {
                    if (slugInput.dataset.touched === '1') return;
                    slugInput.value = nameInput.value
                        .toLowerCase()
                        .trim()
                        .replace(/[^a-z0-9]+/g, '-')
                        .replace(/^-+|-+$/g, '');
                });

                slugInput.addEventListener('input', function () {
                    slugInput.dataset.touched = '1';
                });
            }

            document.querySelectorAll('.quick-catalog-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    let item = null;
                    try {
                        item = JSON.parse(btn.dataset.catalog || '{}');
                    } catch (e) {
                        item = null;
                    }
                    if (!item) {
                        return;
                    }
                    if (nameInput) nameInput.value = item.name || '';
                    if (slugInput) slugInput.value = item.slug || '';
                    if (categoryInput) {
                        const nextCategory = item.category || '';
                        if (nextCategory !== '') {
                            const hasOption = Array.from(categoryInput.options || []).some(function (opt) {
                                return opt.value === nextCategory;
                            });
                            if (!hasOption) {
                                const option = document.createElement('option');
                                option.value = nextCategory;
                                option.textContent = nextCategory;
                                categoryInput.appendChild(option);
                            }
                            categoryInput.value = nextCategory;
                        }
                    }
                    if (catalogInfo && catalogInfoLabel && catalogInfoDescription && catalogInfoApplies && catalogInfoRemove) {
                        catalogInfoLabel.textContent = item.label || 'Catalog preset';
                        catalogInfoDescription.textContent = item.description || 'No description';
                        catalogInfoApplies.textContent = item.applies_to || 'both';
                        const removeRules = Array.isArray(item.remove_rules) ? item.remove_rules : [];
                        const removeType = (removeRules[0] && removeRules[0].type) ? removeRules[0].type : '-';
                        catalogInfoRemove.textContent = `${item.remove_mode || 'auto'} | ${removeType}`;
                        catalogInfo.classList.remove('hidden');
                    }
                });
            });

            if (policySearchInput) {
                policySearchInput.addEventListener('input', function () {
                    const needle = String(policySearchInput.value || '').trim().toLowerCase();
                    let visible = 0;
                    const cards = document.querySelectorAll('[data-policy-search]');
                    cards.forEach(function (card) {
                        const hay = card.getAttribute('data-policy-search') || '';
                        const hide = needle !== '' && !hay.includes(needle);
                        card.classList.toggle('hidden', hide);
                        if (!hide) visible++;
                    });
                    const emptyMsg = document.getElementById('policy-search-empty');
                    const countAll = document.getElementById('policy-count-all');
                    const countSome = document.getElementById('policy-count-some');
                    if (emptyMsg) emptyMsg.classList.toggle('hidden', !(needle !== '' && cards.length > 0 && visible === 0));
                    if (countAll && countSome) {
                        if (!countSome.hasAttribute('data-template')) countSome.setAttribute('data-template', countSome.textContent);
                        const filtering = needle !== '';
                        countAll.classList.toggle('hidden', filtering);
                        countSome.classList.toggle('hidden', !filtering);
                        // The first number of the text is the number of cards still shown.
                        countSome.textContent = countSome.getAttribute('data-template').replace(/\d+/, String(visible));
                    }
                });
            }
        })();
    </script>
</x-admin-layout>
