<x-admin-layout title="Catalog" heading="Policy Catalog">
    @php
        $defaultRuleJson = json_encode(['path' => 'HKLM\SYSTEM\CurrentControlSet\Services\USBSTOR', 'name' => 'Start', 'type' => 'DWORD', 'value' => 4], JSON_UNESCAPED_SLASHES);
        $catalogItems = collect($policyCatalog ?? [])->map(function ($item) {
            $isCustom = (($item['source'] ?? 'default') === 'custom');
            $ruleJsonPretty = json_encode(\App\Services\Policies\PolicyCommandRedactor::redactDeep($item['rule_json'] ?? []), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            $removeRules = is_array($item['remove_rules'] ?? null) ? $item['remove_rules'] : [];
            $removeMode = (string) ($item['remove_mode'] ?? ($removeRules !== [] ? 'json' : 'auto'));
            $removeFirst = is_array($removeRules[0] ?? null) ? $removeRules[0] : [];
            $removeType = (string) ($removeFirst['type'] ?? 'registry');
            $removeConfig = is_array($removeFirst['config'] ?? null) ? $removeFirst['config'] : [];
            $removeJsonPretty = json_encode($removeConfig, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            $removeCommand = (string) ($removeConfig['command'] ?? '');
            $filterText = strtolower(trim(
                ($item['label'] ?? '').' '.
                ($item['category'] ?? '').' '.
                ($item['rule_type'] ?? '').' '.
                ($item['description'] ?? '').' '.
                ($item['applies_to'] ?? '').' '.
                $removeMode
            ));

            return [
                'item' => $item,
                'is_custom' => $isCustom,
                'rule_json_pretty' => $ruleJsonPretty ?: '{}',
                'remove_mode' => $removeMode,
                'remove_type' => $removeType,
                'remove_json_pretty' => $removeJsonPretty ?: '{}',
                'remove_command' => $removeCommand,
                'filter_text' => $filterText,
            ];
        });

        $totalCatalog = $catalogItems->count();
        $customCount = $catalogItems->where('is_custom', true)->count();
        $defaultCount = $totalCatalog - $customCount;
        $ruleTypes = $catalogItems->pluck('item.rule_type')->filter()->unique()->count();
        $createRemoveMode = old('remove_mode', 'auto');
        // The edit form's fields have no label; name each one for the eye and for screen readers.
        $fieldHint = fn (string $text): string => 'aria-label="'.e(\App\Support\Admin\UiText::t($text)).'" placeholder="'.e(\App\Support\Admin\UiText::t($text)).'"';
    @endphp
<div class="catalog-shell swp-page space-y-4">
        {{-- Modern view: the preset shelf (its own title, counters and "New preset"; the classic header and counters are hidden there). --}}
        @include('partials.modern-desk.software-policy-catalog')
        <x-ui.page-header title="Policy Catalog" description="Reusable policy templates" help="Create reusable rule templates for faster policy authoring, then maintain them in one place." icon="library">
            <x-ui.button variant="ghost" icon="arrow-left" :href="route('admin.policies')">Back to Policies</x-ui.button>
        </x-ui.page-header>

        <section class="ds-stats" aria-label="Catalog summary">
            <x-ui.stat label="Total presets" :value="$totalCatalog" icon="library" />
            <x-ui.stat label="Custom" :value="$customCount" icon="plus" />
            <x-ui.stat label="Rule types" :value="$ruleTypes" icon="layers" hint="Used by the presets below" />
        </section>

        <section class="grid gap-4 lg:grid-cols-[1.05fr,1.45fr]">
            <x-ui.card title="Create Catalog Preset" description="Build a reusable one-click policy template with apply and remove behavior." icon="plus" class="self-start swp-create">
                <form method="POST" action="{{ route('admin.policies.catalog.create') }}" class="space-y-4">
                    @csrf

                    <ol class="ds-steps">
                        <x-ui.step number="1" state="current" title="Describe the preset">
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <label class="ds-label mb-1 block">Label</label>
                                    <input name="label" value="{{ old('label') }}" placeholder="e.g. Disable USB Write" required class="field" />
                                </div>
                                <div>
                                    <label class="ds-label mb-1 block">Policy Name</label>
                                    <input name="name" value="{{ old('name') }}" placeholder="e.g. USB Storage Lockdown" required class="field" />
                                </div>
                                <div>
                                    <label class="ds-label mb-1 block">Slug</label>
                                    <input name="slug" value="{{ old('slug') }}" placeholder="e.g. usb-storage-lockdown" required class="field" />
                                </div>
                                <div>
                                    <label class="ds-label mb-1 block">Category</label>
                                    <input name="category" value="{{ old('category') }}" list="policy-category-options" placeholder="e.g. security/device_control" required class="field" />
                                </div>
                            </div>
                            <div class="mt-3">
                                <label class="ds-label mb-1 block">Description</label>
                                <input name="description" value="{{ old('description') }}" placeholder="e.g. Short note for admins using this preset" class="field" />
                            </div>
                        </x-ui.step>

                        <x-ui.step number="2" title="Apply rule">
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <label class="ds-label mb-1 block">Applies To</label>
                                    <select name="applies_to" class="field">
                                        <option value="both" @selected(old('applies_to', 'both') === 'both')>Device and group</option>
                                        <option value="device" @selected(old('applies_to') === 'device')>Device only</option>
                                        <option value="group" @selected(old('applies_to') === 'group')>Group only</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="ds-label mb-1 block">Rule Type</label>
                                    <select id="catalog-create-rule-type" name="rule_type" class="field">
                                        @foreach(['registry','firewall','remote_desktop','dns','network_adapter','time','bitlocker','local_group','windows_update','scheduled_task','command','baseline_profile','reboot_restore_mode','uwf'] as $ruleType)
                                            <option value="{{ $ruleType }}" @selected(old('rule_type') === $ruleType)>{{ \App\Support\Admin\RuleTypeLabel::label($ruleType) }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            <div class="mt-3">
                                <div class="flex items-center justify-between gap-2">
                                    <label class="ds-label block">Apply Rule JSON</label>
                                    <button type="button" id="catalog-fill-rule-json" class="ds-btn ds-btn--secondary ds-btn--sm">Use sample</button>
                                </div>
                                <textarea id="catalog-create-rule-json" name="rule_json" class="field mono mt-2 min-h-36 text-xs" required>{{ old('rule_json', $defaultRuleJson) }}</textarea>
                            </div>
                        </x-ui.step>

                        <x-ui.step number="3" title="Remove Behavior">
                            <p class="ds-help mb-2">What should happen when policy is removed</p>
                            <fieldset>
                                <legend class="ds-label mb-1">Remove Mode</legend>
                                <div class="grid gap-2 sm:grid-cols-3">
                                    <x-ui.choice name="remove_mode" value="auto" :checked="$createRemoveMode === 'auto'" icon="rotate-ccw" :title="\App\Support\Admin\RuleTypeLabel::removeModeLabel('auto')" />
                                    <x-ui.choice name="remove_mode" value="json" :checked="$createRemoveMode === 'json'" icon="file-text" :title="\App\Support\Admin\RuleTypeLabel::removeModeLabel('json')" />
                                    <x-ui.choice name="remove_mode" value="command" :checked="$createRemoveMode === 'command'" icon="wrench" :title="\App\Support\Admin\RuleTypeLabel::removeModeLabel('command')" />
                                </div>
                            </fieldset>
                            <div class="mt-3">
                                <label class="ds-label mb-1 block">Remove Rule Type</label>
                                <select name="remove_rule_type" class="field">
                                    <option value="" @selected(old('remove_rule_type', '') === '')>Same as the rule type</option>
                                    @foreach(['registry','scheduled_task','command','firewall','remote_desktop','dns','network_adapter','time','bitlocker','local_group','windows_update','baseline_profile','reboot_restore_mode','uwf'] as $ruleType)
                                        <option value="{{ $ruleType }}" @selected(old('remove_rule_type') === $ruleType)>{{ \App\Support\Admin\RuleTypeLabel::label($ruleType) }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="mt-3 space-y-3">
                                <textarea name="remove_rule_json" translate="no" class="field mono min-h-28 text-xs" placeholder='{"path":"HKLM\\...","name":"NoDrives","type":"DWORD","ensure":"absent"}'>{{ old('remove_rule_json') }}</textarea>
                                <textarea name="remove_command" translate="no" class="field mono min-h-24 text-xs" placeholder="reg delete HKLM\\... /v NoDrives /f">{{ old('remove_command') }}</textarea>
                            </div>
                        </x-ui.step>
                    </ol>

                    <div class="flex justify-end">
                        <x-ui.button variant="primary" type="submit" icon="plus">Create Preset</x-ui.button>
                    </div>
                </form>
            </x-ui.card>

            <div class="space-y-4">
                <x-ui.card title="Catalog Presets" description="Browse default and custom presets, search quickly, and expand any card to edit or inspect removal behavior." icon="library">
                    <x-slot:actions>
                        <x-ui.badge tone="neutral" icon="layers" label="Default + custom" />
                    </x-slot:actions>
                    <input id="catalog-filter" type="text" placeholder="Filter by label, category, rule type, or applies-to..." class="field" />
                </x-ui.card>

                <div class="catalog-list">
                    @forelse($catalogItems as $entry)
                        @php
                            $item = $entry['item'];
                            $isCustom = $entry['is_custom'];
                        @endphp
                        <article class="catalog-item ds-card" data-filter="{{ $entry['filter_text'] }}">
                          <div class="ds-card__body">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <h3 class="text-lg font-semibold">{{ $item['label'] ?? '-' }}</h3>
                                        <x-ui.badge :tone="$isCustom ? 'info' : 'neutral'" :icon="$isCustom ? 'pencil' : 'lock'" :label="$isCustom ? 'custom' : 'default'" />
                                    </div>
                                    <p class="mt-1 text-sm" style="color: var(--ds-text-2)">{{ $item['description'] ?? 'No description provided.' }}</p>
                                    <div class="mt-3 flex flex-wrap gap-2 text-[11px]">
                                        <span class="ds-chip">{{ ($item['rule_type'] ?? '') !== '' ? \App\Support\Admin\RuleTypeLabel::label($item['rule_type']) : '-' }}</span>
                                        <span class="ds-chip" {!! \App\Support\Admin\PolicyCategoryLabel::translateAttribute($item['category'] ?? '') !!}>{{ ($item['category'] ?? '') !== '' ? \App\Support\Admin\PolicyCategoryLabel::label($item['category']) : '-' }}</span>
                                        <span class="ds-chip"><span>Applies:</span> <span>{{ \App\Support\Admin\RuleTypeLabel::appliesToLabel($item['applies_to'] ?? 'both') }}</span></span>
                                        <span class="ds-chip"><span>Remove:</span> <span>{{ \App\Support\Admin\RuleTypeLabel::removeModeLabel($entry['remove_mode']) }}</span>@if($entry['remove_type'] !== '' && $entry['remove_mode'] !== 'auto') / <span>{{ \App\Support\Admin\RuleTypeLabel::label($entry['remove_type']) }}</span>@endif</span>
                                    </div>
                                    <p class="mono mt-3 text-[11px]" style="color: var(--ds-muted)" translate="no">{{ $item['slug'] ?? '-' }}</p>
                                </div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <button
                                        type="button"
                                        onclick="const d=this.closest('.catalog-item')?.querySelector('.catalog-edit-shell'); if(d){d.open=!d.open;}"
                                        class="ds-btn ds-btn--secondary ds-btn--sm" data-preset-edit title="{{ \App\Support\Admin\UiText::t('Edit') }}" aria-label="{{ \App\Support\Admin\UiText::t('Edit') }}"
                                    >
                                        <x-icon name="pencil" :size="16" /><span>Edit</span>
                                    </button>
                                    @if($isCustom)
                                        <form method="POST" action="{{ route('admin.policies.catalog.delete', $item['key'] ?? '') }}" onsubmit="return confirm('Remove this catalog preset?')">
                                            @csrf
                                            @method('DELETE')
                                            <x-ui.button variant="danger" size="sm" icon="trash-2" type="submit" title="{{ \App\Support\Admin\UiText::t('Delete') }}" aria-label="{{ \App\Support\Admin\UiText::t('Delete') }}">Delete</x-ui.button>
                                        </form>
                                    @endif
                                </div>
                            </div>

                            <details class="mt-4 catalog-edit-shell rounded-2xl border border-slate-200 bg-slate-50 p-4">
                                <summary class="cursor-pointer text-sm font-medium text-slate-700">Edit preset</summary>
                                <form method="POST" action="{{ route('admin.policies.catalog.update', $item['key'] ?? '') }}" class="mt-4 space-y-4">
                                    @csrf
                                    @method('PATCH')

                                    <div class="grid gap-3 sm:grid-cols-2">
                                        <input name="label" value="{{ $item['label'] ?? '' }}" required class="field" {!! $fieldHint('Label') !!} />
                                        <input name="name" value="{{ $item['name'] ?? '' }}" required class="field" {!! $fieldHint('Policy Name') !!} />
                                    </div>

                                    <div class="grid gap-3 sm:grid-cols-2">
                                        <input name="slug" value="{{ $item['slug'] ?? '' }}" required class="field mono text-xs" {!! $fieldHint('Slug') !!} />
                                        <input name="category" list="policy-category-options" value="{{ $item['category'] ?? '' }}" required class="field" {!! $fieldHint('Category') !!} />
                                    </div>

                                    <input name="description" value="{{ $item['description'] ?? '' }}" class="field" {!! $fieldHint('Description') !!} />

                                    <div class="grid gap-3 sm:grid-cols-2">
                                        <select name="applies_to" class="field">
                                            <option value="both" {{ ($item['applies_to'] ?? 'both') === 'both' ? 'selected' : '' }}>Applies to both</option>
                                            <option value="device" {{ ($item['applies_to'] ?? '') === 'device' ? 'selected' : '' }}>Applies to device</option>
                                            <option value="group" {{ ($item['applies_to'] ?? '') === 'group' ? 'selected' : '' }}>Applies to group</option>
                                        </select>
                                        <select name="rule_type" class="field">
                                            @foreach(['registry','firewall','remote_desktop','dns','network_adapter','time','bitlocker','local_group','windows_update','scheduled_task','command','baseline_profile','reboot_restore_mode','uwf'] as $ruleType)
                                                <option value="{{ $ruleType }}" {{ ($item['rule_type'] ?? '') === $ruleType ? 'selected' : '' }}>{{ \App\Support\Admin\RuleTypeLabel::label($ruleType) }}</option>
                                            @endforeach
                                        </select>
                                    </div>

                                    <textarea name="rule_json" required class="field mono min-h-32 text-xs">{{ $entry['rule_json_pretty'] }}</textarea>

                                    <div class="grid gap-3 sm:grid-cols-2">
                                        <select name="remove_mode" class="field">
                                            <option value="auto" {{ $entry['remove_mode'] === 'auto' ? 'selected' : '' }}>Remove mode: Automatic</option>
                                            <option value="json" {{ $entry['remove_mode'] === 'json' ? 'selected' : '' }}>Remove mode: JSON rule</option>
                                            <option value="command" {{ $entry['remove_mode'] === 'command' ? 'selected' : '' }}>Remove mode: Command</option>
                                        </select>
                                        <select name="remove_rule_type" class="field">
                                            <option value="" {{ ($entry['remove_type'] ?? '') === '' ? 'selected' : '' }}>Same as the rule type</option>
                                            @foreach(['registry','scheduled_task','command','firewall','remote_desktop','dns','network_adapter','time','bitlocker','local_group','windows_update','baseline_profile','reboot_restore_mode','uwf'] as $ruleType)
                                                <option value="{{ $ruleType }}" {{ $entry['remove_type'] === $ruleType ? 'selected' : '' }}>{{ \App\Support\Admin\RuleTypeLabel::label($ruleType) }}</option>
                                            @endforeach
                                        </select>
                                    </div>

                                    <textarea name="remove_rule_json" translate="no" class="field mono min-h-28 text-xs">{{ $entry['remove_json_pretty'] }}</textarea>
                                    <textarea name="remove_command" translate="no" class="field mono min-h-24 text-xs">{{ $entry['remove_command'] }}</textarea>

                                    <div class="flex justify-end">
                                        <x-ui.button variant="primary" type="submit" icon="save">Save Changes</x-ui.button>
                                    </div>
                                </form>
                            </details>
                          </div>
                        </article>
                    @empty
                        <x-ui.empty icon="library" title="No catalog presets found." text="Create your first preset with the form.">
                        </x-ui.empty>
                    @endforelse
                </div>
            </div>
        </section>
    </div>

    <datalist id="policy-category-options">
        @foreach(($policyCategories ?? []) as $cat)
            <option value="{{ $cat }}"></option>
        @endforeach
    </datalist>

    <script>
        (function () {
            const input = document.getElementById('catalog-filter');
            const ruleType = document.getElementById('catalog-create-rule-type');
            const ruleJson = document.getElementById('catalog-create-rule-json');
            const fillBtn = document.getElementById('catalog-fill-rule-json');
            const presets = @json($rulePresetJson ?? []);

            if (input) {
                input.addEventListener('input', function () {
                    const q = input.value.toLowerCase().trim();
                    document.querySelectorAll('.catalog-item').forEach(function (item) {
                        const hay = (item.dataset.filter || '').toLowerCase();
                        item.style.display = q === '' || hay.includes(q) ? '' : 'none';
                    });
                });
            }

            function fillRuleJson() {
                if (!ruleType || !ruleJson) return;
                const selected = ruleType.value;
                const preset = presets[selected];
                if (!preset) return;
                ruleJson.value = JSON.stringify(preset, null, 2);
            }

            if (fillBtn) {
                fillBtn.addEventListener('click', fillRuleJson);
            }
        })();
    </script>
</x-admin-layout>
