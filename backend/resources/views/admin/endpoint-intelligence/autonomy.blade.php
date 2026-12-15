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
            ['label' => 'Policies Total', 'value' => $policiesTotal, 'description' => 'All autonomy policies currently stored.'],
            ['class' => 'rounded-2xl border border-emerald-200 bg-emerald-50 p-4 shadow-sm', 'label_class' => 'text-xs uppercase tracking-[0.18em] text-emerald-700', 'value_class' => 'mt-2 text-3xl font-semibold text-emerald-900', 'description_class' => 'mt-1 text-sm text-emerald-800', 'label' => 'Active Policies', 'value' => $activePolicies, 'description' => 'Policies that allow DMS to act on its own.'],
            ['label' => 'Global Policies', 'value' => $globalPolicies, 'description' => 'Default rules that apply broadly across the platform.'],
            ['class' => 'rounded-2xl border border-blue-200 bg-blue-50 p-4 shadow-sm', 'label_class' => 'text-xs uppercase tracking-[0.18em] text-blue-700', 'value_class' => 'mt-2 text-3xl font-semibold text-blue-900', 'description_class' => 'mt-1 text-sm text-blue-800', 'label' => 'Queued Remediation', 'value' => $queuedRemediation, 'description' => 'Currently executing remediation that autonomy may influence.'],
        ];
    @endphp

    <div class="endpoint-intelligence-shell space-y-5">
        @include('admin.endpoint-intelligence.partials.overview-hero', [
            'heroIcon' => 'sliders-horizontal',
            'experimental' => true,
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
            <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div>
                    <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Create Or Update Policy</p>
                    <h3 class="mt-1 text-lg font-semibold text-slate-900">Set clear automation boundaries</h3>
                    <p class="mt-1 text-sm text-slate-500">Use global for broad defaults, or target a tenant, group, or device when you need tighter control.</p>
                </div>

                <form id="autonomy-form" method="POST" action="{{ route('admin.intelligence.autonomy.policies.save') }}" class="mt-4 space-y-4">
                    @csrf
                    <div class="grid gap-3 md:grid-cols-2">
                        <div>
                            <label for="autonomy-scope_type" class="mb-1 block text-xs font-medium text-slate-600">Scope Type</label>
                            <select id="autonomy-scope_type" name="scope_type" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm">
                                <option value="global" @selected(old('scope_type', 'global') === 'global')>Global</option>
                                <option value="tenant" @selected(old('scope_type', 'global') === 'tenant')>Tenant</option>
                                <option value="group" @selected(old('scope_type', 'global') === 'group')>Group</option>
                                <option value="device" @selected(old('scope_type', 'global') === 'device')>Device</option>
                            </select>
                            @error('scope_type')<p class="mt-1 text-xs text-rose-700" role="alert" data-field-error>{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="autonomy-autonomy_level" class="mb-1 block text-xs font-medium text-slate-600">Autonomy Level</label>
                            <select id="autonomy-autonomy_level" name="autonomy_level" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm">
                                <option value="off" @selected(old('autonomy_level', 'advisory') === 'off')>Off</option>
                                <option value="advisory" @selected(old('autonomy_level', 'advisory') === 'advisory')>Advisory</option>
                                <option value="semi_auto" @selected(old('autonomy_level', 'advisory') === 'semi_auto')>Semi Auto</option>
                                <option value="auto" @selected(old('autonomy_level', 'advisory') === 'auto')>Auto</option>
                            </select>
                            @error('autonomy_level')<p class="mt-1 text-xs text-rose-700" role="alert" data-field-error>{{ $message }}</p>@enderror
                        </div>
                    </div>

                    <div class="grid gap-3 md:grid-cols-2">
                        <div>
                            <label for="autonomy-scope_id" class="mb-1 block text-xs font-medium text-slate-600">Scope ID</label>
                            <input id="autonomy-scope_id" name="scope_id" value="{{ old('scope_id') }}" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm" placeholder="Leave blank for global">
                            @error('scope_id')<p class="mt-1 text-xs text-rose-700" role="alert" data-field-error>{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="autonomy-max_parallel_actions" class="mb-1 block text-xs font-medium text-slate-600">Maximum parallel actions</label>
                            <input id="autonomy-max_parallel_actions" name="max_parallel_actions" type="number" min="1" max="100" value="{{ old('max_parallel_actions', 5) }}" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm">
                            @error('max_parallel_actions')<p class="mt-1 text-xs text-rose-700" role="alert" data-field-error>{{ $message }}</p>@enderror
                        </div>
                    </div>

                    <div class="rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700">
                        <p class="font-medium text-slate-900">Level guide</p>
                        <div class="mt-2 space-y-2">
                            <p><strong>Off:</strong> no autonomous action.</p>
                            <p><strong>Advisory:</strong> recommend only, operator decides.</p>
                            <p><strong>Semi Auto:</strong> some actions can progress with tighter controls.</p>
                            <p><strong>Auto:</strong> the platform can act automatically within policy boundaries.</p>
                        </div>
                    </div>

                    <button class="ei-button-primary rounded-xl border px-4 py-2 text-sm font-medium">Save Policy</button>
                </form>

            </article>

            <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div>
                    <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Current Policies</p>
                    <h3 class="mt-1 text-lg font-semibold text-slate-900">Active autonomy boundaries</h3>
                    <p class="mt-1 text-sm text-slate-500">These are the rules currently shaping autonomous behavior.</p>
                </div>
                <div class="mt-4 space-y-3">
                    @forelse ($policies as $policy)
                        <article class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                            <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <p class="text-sm font-semibold text-slate-900">@php $scopeKey = 'validation.values.scope_type.'.$policy->scope_type; $scopeLabel = \Illuminate\Support\Facades\Lang::has($scopeKey) ? __($scopeKey) : \Illuminate\Support\Str::headline((string) $policy->scope_type); @endphp<span translate="no">{{ mb_strtoupper(mb_substr($scopeLabel, 0, 1)).mb_substr($scopeLabel, 1) }}</span>@if ($policy->scope_id && $policy->scope_type !== 'global') <span translate="no">{{ $policy->scope_id }}</span>@endif</p>
                                        <span class="rounded-full border border-slate-200 bg-white px-2 py-0.5 text-xs text-slate-600">{{ \Illuminate\Support\Str::headline((string) $policy->autonomy_level) }}</span>
                                        <span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $policy->active ? 'border border-emerald-300 bg-emerald-50 text-emerald-700' : 'border border-slate-200 bg-white text-slate-500' }}">
                                            {{ $policy->active ? 'Active' : 'Inactive' }}
                                        </span>
                                    </div>
                                    <p class="mt-2 text-xs text-slate-500"><span>Maximum parallel actions</span>: <span translate="no">{{ $policy->max_parallel_actions }}</span></p>
                                    @if (!empty($policy->updated_at))
                                        <p class="mt-1 text-xs text-slate-500"><span>Updated</span> <span translate="no">{{ optional($policy->updated_at)->diffForHumans() }}</span></p>
                                    @endif
                                </div>
                            </div>
                        </article>
                    @empty
                        <div class="rounded-xl border border-slate-200 bg-slate-50 p-6 text-sm text-slate-500">
                            No autonomy policies found yet.
                        </div>
                    @endforelse
                </div>
            </article>
        </section>
    </div>

</x-admin-layout>
