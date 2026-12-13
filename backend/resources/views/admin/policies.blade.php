<x-admin-layout title="Policies" heading="Policy Enforcement">
    <x-ui.page-header title="Policies" description="Create and manage policies" help="Create policies from presets, then manage the policies you have created." icon="scroll-text">
        <x-ui.button variant="secondary" icon="layers" :href="route('admin.catalog')">Preset library</x-ui.button>
    </x-ui.page-header>
<section class="rounded-2xl bg-white border border-slate-200 p-4 space-y-4 policy-shell">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-semibold flex items-center gap-2">
                <svg class="h-4 w-4 text-sky-600" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <path d="M12 2l8 4v6c0 5-3.4 9.7-8 11-4.6-1.3-8-6-8-11V6l8-4z"/>
                </svg>
                Policy Catalog
            </h2>
            <p class="text-xs text-slate-500">One-click fill, create policy, then manage created policies below.</p>
        </div>

        <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
            <p class="text-xs text-slate-600 mb-2">One-Click Fill</p>
            <div class="flex flex-wrap gap-2">
                @foreach($policyCatalog as $catalogItem)
                    <button
                        type="button"
                        class="rounded-full border border-slate-300 bg-white px-3 py-1 text-xs quick-catalog-btn hover:border-sky-300 hover:text-sky-700"
                        title="{{ $catalogItem['description'] ?? '' }}"
                        data-catalog='@json($catalogItem)'>{{ $catalogItem['label'] }}</button>
                @endforeach
            </div>
        </div>
        <div id="catalog-info" class="hidden rounded-lg border border-sky-200 bg-sky-50 p-3 text-xs">
            <p class="font-semibold text-sky-900" id="catalog-info-label"></p>
            <p class="text-sky-800 mt-1" id="catalog-info-description"></p>
            <p class="text-sky-700 mt-1">Applies to: <span id="catalog-info-applies"></span></p>
            <p class="text-sky-700 mt-1">Remove policy: <span id="catalog-info-remove"></span></p>
        </div>

        <div class="rounded-xl border border-slate-200 bg-white p-3">
            <h2 class="font-semibold mb-3 flex items-center gap-2">
                <svg class="h-4 w-4 text-sky-600" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <path d="M11 5a1 1 0 112 0v6h6a1 1 0 110 2h-6v6a1 1 0 11-2 0v-6H5a1 1 0 010-2h6V5z"/>
                </svg>
                Create Policy
            </h2>
            <form method="POST" action="{{ route('admin.policies.create') }}" class="create-policy-form grid gap-2 lg:grid-cols-12">
                @csrf
                <div class="lg:col-span-4">
                    <label class="text-xs text-slate-500">Policy Name</label>
                    <input id="policy-name" name="name" value="{{ old('name') }}" placeholder="Block USB Storage" required class="mt-1 w-full rounded-lg border {{ $errors->has('name') ? 'border-red-500' : 'border-slate-300' }} px-3 py-2 create-policy-name"/>@error('name')<p class="mt-1 text-xs text-red-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div class="lg:col-span-4">
                    <label class="text-xs text-slate-500">Slug</label>
                    <input id="policy-slug" name="slug" value="{{ old('slug') }}" placeholder="security-usb-storage-block" required class="mt-1 w-full rounded-lg border {{ $errors->has('slug') ? 'border-red-500' : 'border-slate-300' }} px-3 py-2 create-policy-slug"/>@error('slug')<p class="mt-1 text-xs text-red-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div class="lg:col-span-3">
                    <label class="text-xs text-slate-500">Category</label>
                    <select name="category" required class="mt-1 w-full rounded-lg border {{ $errors->has('category') ? 'border-red-500' : 'border-slate-300' }} px-3 py-2 create-policy-category bg-white">
                        <option value="" @selected(old('category') === null) disabled>Select category</option>
                        @foreach(($policyCategories ?? []) as $cat)
                            <option value="{{ $cat }}" @selected(old('category') === $cat) {!! \App\Support\Admin\PolicyCategoryLabel::translateAttribute($cat) !!}>{{ \App\Support\Admin\PolicyCategoryLabel::label($cat) }}</option>
                        @endforeach
                    </select>
                    @error('category')<p class="mt-1 text-xs text-red-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div class="lg:col-span-1 flex items-end">
                    <button class="rounded-lg bg-skyline text-white px-4 py-2 text-sm w-full">Create</button>
                </div>
            </form>
        </div>

        <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
            <label for="policy-search" class="text-xs text-slate-600">Search Created Policies</label>
            <div class="mt-1 flex items-center gap-2">
                <input id="policy-search" type="text" placeholder="Search name, slug, category" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                <span class="whitespace-nowrap rounded-md border border-slate-300 bg-white px-2 py-1 text-xs text-slate-600" id="policy-count" aria-live="polite"><span id="policy-count-all">{{ $policies->total() }} total</span><span id="policy-count-some" class="hidden">{{ $policies->count() }} of {{ $policies->total() }} shown</span></span>
            </div>
        </div>

        <div id="policy-card-grid" class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                @forelse($policies as $policy)
                    @php
                        $versions = $versionsByPolicy[$policy->id] ?? collect();
                        $statusRaw = strtolower((string) ($policy->status ?? 'draft'));
                        $statusClass = 'bg-slate-100 text-slate-700';
                        $statusTone = 'neutral';
                        if ($statusRaw === 'active') {
                            $statusClass = 'bg-emerald-100 text-emerald-700';
                            $statusTone = 'success';
                        } elseif ($statusRaw === 'disabled') {
                            $statusClass = 'bg-amber-100 text-amber-700';
                            $statusTone = 'warning';
                        } elseif ($statusRaw === 'archived') {
                            $statusClass = 'bg-rose-100 text-rose-700';
                            $statusTone = 'danger';
                        }
                    @endphp
                    <article
                        class="policy-card rounded-xl p-4 space-y-3"
                        data-policy-search="{{ strtolower(($policy->name ?? '').' '.($policy->slug ?? '').' '.($policy->category ?? '')) }}">
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <h3 class="font-semibold text-slate-900 leading-tight" translate="no">{{ $policy->name }}</h3>
                                <p class="font-mono text-[11px] text-slate-500 mt-1 break-all">{{ $policy->slug }}</p>
                            </div>
                            <svg class="h-5 w-5 text-sky-600 shrink-0" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                <path d="M7 2h10a2 2 0 012 2v6h-2V4H7v16h10v-6h2v6a2 2 0 01-2 2H7a2 2 0 01-2-2V4a2 2 0 012-2zm7.59 7L13.17 7.59 17.76 3l1.41 1.41L14.59 9H22v2h-7.41l4.58 4.59L17.76 17l-4.59-4.59L14.59 11H9V9h5.59z"/>
                            </svg>
                        </div>

                        <div class="flex flex-wrap items-center gap-2 text-xs">
                            <x-ui.badge :tone="$statusTone" :label="$policy->status" />
                            <span class="policy-pill rounded-full px-2 py-1 text-slate-700" {!! \App\Support\Admin\PolicyCategoryLabel::translateAttribute($policy->category) !!}>{{ \App\Support\Admin\PolicyCategoryLabel::label($policy->category) }}</span>
                            <span class="policy-pill rounded-full px-2 py-1 text-slate-700">{{ $versions->count() }} {{ $versions->count() === 1 ? 'version' : 'versions' }}</span>
                            @if(isset($privilegedPolicyIds[$policy->id]))
                                <span class="rounded-full border border-amber-400 bg-amber-100 px-2 py-1 font-semibold text-amber-950">Privileged (runs as SYSTEM)</span>
                            @endif
                        </div>

                        <div class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs text-slate-600">
                            <p><span>Updated:</span> {{ $policy->updated_at?->isoFormat('YYYY-MM-DD HH:mm') }}</p>
                        </div>

                        <div class="flex items-center gap-2 pt-1">
                            <a href="{{ route('admin.policies.show', $policy->id) }}" class="rounded-lg bg-skyline text-white px-3 py-1.5 text-xs">Open</a>
                            <form method="POST" action="{{ route('admin.policies.delete', $policy->id) }}" onsubmit="return confirm('Delete policy {{ $policy->name }}? Delete versions first.');">
                                @csrf
                                @method('DELETE')
                                <button class="rounded-lg bg-red-600 text-white px-3 py-1.5 text-xs">Delete</button>
                            </form>
                        </div>
                    </article>
                @empty
                    <div class="md:col-span-2 xl:col-span-3 rounded-xl border border-dashed border-slate-300 bg-white p-8 text-center text-slate-500">
                        No policies yet.
                    </div>
                @endforelse
        </div>
        <p id="policy-search-empty" class="hidden rounded-xl border border-dashed border-slate-300 bg-white p-6 text-center text-sm text-slate-500" role="status">No policies match this search.</p>

        <div class="mt-4">{{ $policies->links() }}</div>
    </section>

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
