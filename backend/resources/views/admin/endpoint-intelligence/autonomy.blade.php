<x-admin-layout title="Autonomy Policy Settings" heading="Autonomy Policy Settings">
    @php
        $policiesTotal = (int) ($metrics['policies_total'] ?? 0);
        $activePolicies = (int) ($metrics['active_policies'] ?? 0);
        $globalPolicies = (int) ($metrics['global_policies'] ?? 0);
        $queuedRemediation = (int) ($metrics['queued_remediation'] ?? 0);
        $heroActions = [
            ['href' => route('admin.intelligence.remediation'), 'label' => 'Open Remediation'],
            ['href' => route('admin.intelligence.approvals'), 'label' => 'Open Approvals'],
            ['href' => route('admin.intelligence.actions'), 'label' => 'Open Action History'],
            ['href' => route('admin.intelligence.assistant'), 'label' => 'Ask AI Assistant'],
        ];
        $summaryCards = [
            ['label' => 'Policies Total', 'value' => $policiesTotal, 'icon' => 'sliders-horizontal', 'description' => 'All autonomy policies currently stored.'],
            ['label' => 'Active Policies', 'value' => $activePolicies, 'icon' => 'circle-check', 'tone' => 'success', 'description' => 'Policies that allow DMS to act on its own.'],
            ['label' => 'Global Policies', 'value' => $globalPolicies, 'icon' => 'layers', 'description' => 'Default rules that apply broadly across the platform.'],
            ['label' => 'Queued Remediation', 'value' => $queuedRemediation, 'icon' => 'wrench', 'tone' => 'info', 'description' => 'Currently executing remediation that autonomy may influence.'],
        ];
        $heroTone = $activePolicies > 0 ? 'accent' : 'neutral';
        $heroState = $activePolicies > 0
            ? ['tone' => 'info', 'label' => 'Automation is allowed by at least one policy']
            : ['tone' => 'neutral', 'label' => 'No active policy: nothing runs on its own'];
        $levels = [
            ['value' => 'off', 'title' => 'Off', 'icon' => 'ban', 'text' => 'No autonomous action.'],
            ['value' => 'advisory', 'title' => 'Advisory', 'icon' => 'eye', 'text' => 'Recommend only, operator decides.'],
            ['value' => 'semi_auto', 'title' => 'Semi Auto', 'icon' => 'user-check', 'text' => 'Some actions can progress with tighter controls.'],
            ['value' => 'auto', 'title' => 'Auto', 'icon' => 'bot', 'text' => 'The platform can act automatically within policy boundaries.'],
        ];
    @endphp

    <div class="endpoint-intelligence-shell space-y-5">
        @include('admin.endpoint-intelligence.partials.overview-hero', [
            'heroIcon' => 'sliders-horizontal',
            'experimental' => true,
            'heroTone' => $heroTone,
            'heroState' => $heroState,
            'eyebrow' => 'Autonomy',
            'title' => 'Control how much the platform can act on its own',
            'short' => 'Limits for automation (experimental)',
            'description' => 'Autonomy policies define where automation is allowed, how aggressive it can be, and how many actions can run at the same time. Use this page to keep automation useful but controlled.',
            'actions' => $heroActions,
        ])
        @include('admin.endpoint-intelligence.partials.smart-nav')

        @include('admin.endpoint-intelligence.partials.overview-stats', [
            'cards' => $summaryCards,
        ])

        <section class="grid gap-5 xl:grid-cols-[0.9fr,1.1fr]">
            <x-ui.card title="Set clear automation boundaries" description="Use global for broad defaults, or target a tenant, group, or device when you need tighter control." icon="sliders-horizontal">
                <form id="autonomy-form" method="POST" action="{{ route('admin.intelligence.autonomy.policies.save') }}" class="space-y-4">
                    @csrf
                    <div class="grid gap-3 md:grid-cols-2">
                        <div class="ds-field">
                            <label for="autonomy-scope_type" class="ds-label">Scope Type</label>
                            <select id="autonomy-scope_type" name="scope_type" class="ds-select">
                                <option value="global" @selected(old('scope_type', 'global') === 'global')>Global</option>
                                <option value="tenant" @selected(old('scope_type', 'global') === 'tenant')>Tenant</option>
                                <option value="group" @selected(old('scope_type', 'global') === 'group')>Group</option>
                                <option value="device" @selected(old('scope_type', 'global') === 'device')>Device</option>
                            </select>
                            @error('scope_type')<p class="ds-error" role="alert" data-field-error>{{ $message }}</p>@enderror
                        </div>
                        <div class="ds-field">
                            <label for="autonomy-scope_id" class="ds-label">Scope ID</label>
                            <input id="autonomy-scope_id" name="scope_id" value="{{ old('scope_id') }}" class="ds-input" placeholder="Leave blank for global">
                            @error('scope_id')<p class="ds-error" role="alert" data-field-error>{{ $message }}</p>@enderror
                        </div>
                    </div>

                    <fieldset id="autonomy-autonomy_level" class="space-y-2">
                        <legend class="ds-label">Autonomy Level</legend>
                        <div class="grid gap-2 sm:grid-cols-2">
                            @foreach ($levels as $level)
                                <x-ui.choice name="autonomy_level" :value="$level['value']" :checked="old('autonomy_level', 'advisory') === $level['value']" :title="$level['title']" :text="$level['text']" :icon="$level['icon']" id="autonomy-autonomy_level-{{ $level['value'] }}" />
                            @endforeach
                        </div>
                        @error('autonomy_level')<p class="ds-error" role="alert" data-field-error>{{ $message }}</p>@enderror
                    </fieldset>

                    <div class="ds-field">
                        <label for="autonomy-max_parallel_actions" class="ds-label">Maximum parallel actions</label>
                        <input id="autonomy-max_parallel_actions" name="max_parallel_actions" type="number" min="1" max="100" value="{{ old('max_parallel_actions', 5) }}" class="ds-input" style="max-width:10rem">
                        @error('max_parallel_actions')<p class="ds-error" role="alert" data-field-error>{{ $message }}</p>@enderror
                    </div>

                    <x-ui.button type="submit" variant="primary" icon="check">Save Policy</x-ui.button>
                </form>
            </x-ui.card>

            <x-ui.card title="Active autonomy boundaries" description="These are the rules currently shaping autonomous behavior." icon="shield-check">
                @if ($policies->isEmpty())
                    <x-ui.empty title="No autonomy policies found yet." text="Without a policy, nothing runs on its own. Save a policy to set the first boundary." icon="sliders-horizontal" />
                @else
                <div class="space-y-3">
                    @foreach ($policies as $policy)
                        <div class="ds-stat">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="font-semibold">@php $scopeKey = 'validation.values.scope_type.'.$policy->scope_type; $scopeLabel = \Illuminate\Support\Facades\Lang::has($scopeKey) ? __($scopeKey) : \Illuminate\Support\Str::headline((string) $policy->scope_type); @endphp<span translate="no">{{ mb_strtoupper(mb_substr($scopeLabel, 0, 1)).mb_substr($scopeLabel, 1) }}</span>@if ($policy->scope_id && $policy->scope_type !== 'global') <span translate="no">{{ $policy->scope_id }}</span>@endif</p>
                                    <span class="ds-chip">{{ \Illuminate\Support\Str::headline((string) $policy->autonomy_level) }}</span>
                                    <x-ui.badge :tone="$policy->active ? 'success' : 'neutral'" :label="$policy->active ? 'Active' : 'Inactive'" />
                                </div>
                                <p class="ds-stat__hint"><span>Maximum parallel actions</span>: <span translate="no">{{ $policy->max_parallel_actions }}</span></p>
                                @if (!empty($policy->updated_at))
                                    <p class="ds-stat__hint"><span>Updated</span> <span translate="no">{{ optional($policy->updated_at)->diffForHumans() }}</span></p>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
                @endif
            </x-ui.card>
        </section>
    </div>

</x-admin-layout>
