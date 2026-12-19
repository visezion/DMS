<x-admin-layout title="Policy Categories" heading="Policy Categories">
    @php
        $categoryRows = collect($categoryStats ?? []);
        $totalCategories = $categoryRows->count();
        $totalPolicies = (int) $categoryRows->sum(fn ($row) => (int) ($row['policy_count'] ?? 0));
        $totalPresets = (int) $categoryRows->sum(fn ($row) => (int) ($row['preset_count'] ?? 0));
        $inUseCount = $categoryRows->filter(fn ($row) => ((int) ($row['policy_count'] ?? 0) + (int) ($row['preset_count'] ?? 0)) > 0)->count();
    @endphp
    {{-- Modern view only: the categories as an inset grouped list (partials/modern-desk/policies-categories); it hides the classic layout. --}}
    @include('partials.modern-desk.policies-categories')

<div class="policy-cat-shell space-y-4" data-pcat-classic>
        <x-ui.page-header title="Policy Categories" description="Organize policies by category" help="Organize policies and catalog presets under stable category paths, then rename or retire them safely." icon="layers">
            <x-ui.button variant="ghost" icon="arrow-left" :href="route('admin.policies')">Back to Policies</x-ui.button>
        </x-ui.page-header>

        <section class="ds-stats" aria-label="Category summary">
            <x-ui.stat label="Categories" :value="$totalCategories" icon="layers" />
            <x-ui.stat label="Policies" :value="$totalPolicies" icon="scroll-text" />
            <x-ui.stat label="Presets" :value="$totalPresets" icon="library" />
            <x-ui.stat label="In use" :value="$inUseCount" icon="circle-check" />
        </section>

        <section class="grid gap-4 xl:grid-cols-[0.95fr,1.45fr]">
            <x-ui.card title="Add Category" icon="plus" class="self-start">
                <p class="ds-help">Use clear, reusable paths such as <span class="mono">security/device_control</span> or <span class="mono">operations/update_management</span>.</p>

                <form method="POST" action="{{ route('admin.policies.categories.create') }}" class="mt-4 space-y-4">
                    @csrf
                    <div class="ds-field">
                        <label class="ds-label" for="policy-category-path">Category Path</label>
                        <input id="policy-category-path" name="category" placeholder="new/category" required class="field mono text-sm" />
                    </div>
                    <x-ui.alert tone="info">Categories are used across policies and catalog presets. Keep naming stable so assignments remain easy to understand over time.</x-ui.alert>
                    <div class="flex justify-end">
                        <x-ui.button variant="primary" type="submit" icon="plus">Add Category</x-ui.button>
                    </div>
                </form>
            </x-ui.card>

            <div class="space-y-4">
                <x-ui.card title="Category Directory" description="Usage counts help you decide when it is safe to rename or remove a category." icon="layers">
                    <x-slot:actions>
                        <input id="policy-category-filter" type="text" placeholder="Search categories" aria-label="Search categories" class="field max-w-xs" />
                    </x-slot:actions>
                    @if($categoryRows->isEmpty())
                        <x-ui.empty icon="layers" title="No categories found." text="Add your first category with the form." />
                    @else
                        <p class="ds-help">Policy usage and preset dependency are shown below before rename or deletion.</p>
                    @endif
                </x-ui.card>

                <div class="cat-list space-y-3">
                    @foreach($categoryRows as $row)
                        @php
                            $policyCount = (int) ($row['policy_count'] ?? 0);
                            $presetCount = (int) ($row['preset_count'] ?? 0);
                            $usageTotal = $policyCount + $presetCount;
                            $usageTone = $usageTotal === 0 ? 'neutral' : ($usageTotal >= 5 ? 'warning' : 'success');
                            $usageIcon = $usageTotal === 0 ? 'circle-dashed' : ($usageTotal >= 5 ? 'activity' : 'circle-check');
                            $name = (string) ($row['name'] ?? '');
                        @endphp
                        <article class="policy-category-card ds-card" data-filter="{{ strtolower($name) }}">
                          <div class="ds-card__body">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="text-sm font-semibold break-all" {!! \App\Support\Admin\PolicyCategoryLabel::translateAttribute($name) !!}>{{ \App\Support\Admin\PolicyCategoryLabel::label($name) }}</p>
                                    <p class="mono mt-1 text-xs break-all" style="color: var(--ds-muted)" translate="no">{{ $name }}</p>
                                </div>
                                <x-ui.badge :tone="$usageTone" :icon="$usageIcon" :label="$usageTotal === 0 ? 'unused' : ($usageTotal >= 5 ? 'active' : 'light use')" />
                            </div>

                            <div class="mt-4 grid grid-cols-2 gap-2">
                                <x-ui.stat label="Policies" :value="$policyCount" icon="scroll-text" />
                                <x-ui.stat label="Presets" :value="$presetCount" icon="library" />
                            </div>

                            <details class="mt-4 rounded-2xl border border-slate-200 bg-slate-50 p-4">
                                <summary class="cursor-pointer text-sm font-medium text-slate-700">Rename category</summary>
                                <form method="POST" action="{{ route('admin.policies.categories.update') }}" class="mt-4 space-y-3">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="current_category" value="{{ $name }}">
                                    <div class="ds-field">
                                        <label class="ds-label">New Name</label>
                                        <input name="new_category" value="{{ $name }}" required class="field mono text-sm" />
                                    </div>
                                    <div class="flex justify-end">
                                        <x-ui.button variant="primary" type="submit" icon="pencil">Rename</x-ui.button>
                                    </div>
                                </form>
                            </details>

                            <details class="mt-3 rounded-2xl p-4" style="border: 1px solid var(--ds-danger-bd); background: var(--ds-danger-bg)">
                                <summary class="cursor-pointer text-sm font-medium" style="color: var(--ds-danger-fg)">Delete or replace category</summary>
                                <form method="POST" action="{{ route('admin.policies.categories.delete') }}" class="mt-4 space-y-3">
                                    @csrf
                                    @method('DELETE')
                                    <input type="hidden" name="category" value="{{ $name }}">
                                    <div class="ds-field">
                                        <label class="ds-label">Replace With</label>
                                        <select name="replace_with" class="field">
                                            <option value="">Delete without replacement</option>
                                            @foreach(($policyCategories ?? []) as $opt)
                                                @if($opt !== $name)
                                                    <option value="{{ $opt }}">{{ $opt }}</option>
                                                @endif
                                            @endforeach
                                        </select>
                                        <p class="ds-help">Choose a replacement if the category is currently in use by policies or presets.</p>
                                    </div>
                                    <div class="flex justify-end">
                                        <x-ui.button variant="danger" type="submit" icon="trash-2">Delete Category</x-ui.button>
                                    </div>
                                </form>
                            </details>
                          </div>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>
    </div>

    <script>
        (function () {
            const filterInput = document.getElementById('policy-category-filter');
            const cards = Array.from(document.querySelectorAll('.policy-category-card'));

            if (!filterInput || cards.length === 0) return;

            filterInput.addEventListener('input', function () {
                const q = filterInput.value.trim().toLowerCase();
                cards.forEach(function (card) {
                    const hay = card.getAttribute('data-filter') || '';
                    card.classList.toggle('hidden', q !== '' && !hay.includes(q));
                });
            });
        })();
    </script>
</x-admin-layout>
