<x-admin-layout title="Autonomous Response Policies" heading="Endpoint Intelligence">
    @include('admin.endpoint-intelligence.autonomous.partials.subnav', [
        'title' => 'Autonomous Response Policies',
        'short' => 'When automation may act',
        'help' => 'Define confidence, scope, and execution mode for self-healing decisions.',
    ])

    <section class="grid gap-5 xl:grid-cols-[0.95fr,1.05fr]">
        <x-ui.card title="Create Policy" icon="plus" class="min-w-0">
            <form method="POST" action="{{ route('admin.intelligence.autonomous.policies.store') }}" class="space-y-4">
                @csrf
                @if($errors->any())
                    <div class="ds-alert" data-tone="danger" role="alert" data-policy-errors>
                        @foreach($errors->all() as $message)<p>{{ $message }}</p>@endforeach
                    </div>
                @endif
                <div class="grid gap-4 md:grid-cols-2">
                    <div class="md:col-span-2">
                        <label for="policy-name" class="ds-label">Name</label>
                        <input id="policy-name" name="name" value="{{ old('name') }}" class="ds-input" required>
                    </div>
                    <div>
                        <label for="policy-scope_type" class="ds-label">Scope Type</label>
                        <select id="policy-scope_type" name="scope_type" class="ds-select">
                            @foreach(['global', 'tenant', 'group', 'device', 'incident_type', 'finding_type'] as $scope)
                                <option value="{{ $scope }}" @selected(old('scope_type', 'global') === $scope)>{{ \Illuminate\Support\Str::headline($scope) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="policy-scope_id" class="ds-label">Scope Id</label>
                        <input id="policy-scope_id" name="scope_id" value="{{ old('scope_id') }}" class="ds-input" placeholder="optional">
                        <p class="ds-help">A group or a device scope needs the ID of an existing group or device.</p>
                    </div>
                    <div>
                        <label for="policy-trigger_type" class="ds-label">Trigger Type</label>
                        <input id="policy-trigger_type" name="trigger_type" class="ds-input" value="{{ old('trigger_type', 'any') }}" required>
                    </div>
                    <div>
                        <label for="policy-autonomy_mode" class="ds-label">Autonomy Mode</label>
                        <select id="policy-autonomy_mode" name="autonomy_mode" class="ds-select">
                            @foreach(['recommend_only', 'approval_required', 'auto_execute'] as $mode)
                                <option value="{{ $mode }}" @selected(old('autonomy_mode', 'recommend_only') === $mode)>{{ \Illuminate\Support\Str::headline(str_replace('_', ' ', $mode)) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="policy-minimum_risk_score" class="ds-label">Minimum Risk Score</label>
                        <input type="number" id="policy-minimum_risk_score" name="minimum_risk_score" min="0" max="100" value="{{ old('minimum_risk_score', 0) }}" class="ds-input">
                    </div>
                    <div>
                        <label for="policy-minimum_confidence" class="ds-label">Minimum Confidence</label>
                        <input type="number" id="policy-minimum_confidence" name="minimum_confidence" min="0" max="100" value="{{ old('minimum_confidence', 70) }}" class="ds-input">
                    </div>
                    <div>
                        <label for="policy-max_actions_per_hour" class="ds-label">Max Actions / Hour</label>
                        <input type="number" id="policy-max_actions_per_hour" name="max_actions_per_hour" min="1" max="100" value="{{ old('max_actions_per_hour', 4) }}" class="ds-input">
                    </div>
                    <div>
                        <label for="policy-cooldown_minutes" class="ds-label">Cooldown Minutes</label>
                        <input type="number" id="policy-cooldown_minutes" name="cooldown_minutes" min="0" max="1440" value="{{ old('cooldown_minutes', 30) }}" class="ds-input">
                    </div>
                </div>

                <div class="grid gap-4 md:grid-cols-2">
                    <div>
                        <label for="policy-allowed_actions" class="ds-label">Allowed Actions</label>
                        <select id="policy-allowed_actions" name="allowed_actions[]" multiple class="ds-select" style="height:14rem">
                            @foreach($catalog as $entry)
                                <option value="{{ $entry['key'] }}" @selected(in_array($entry['key'], (array) old('allowed_actions', []), true))>{{ $entry['display_name'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="policy-blocked_actions" class="ds-label">Blocked Actions</label>
                        <select id="policy-blocked_actions" name="blocked_actions[]" multiple class="ds-select" style="height:14rem">
                            @foreach($catalog as $entry)
                                <option value="{{ $entry['key'] }}" @selected(in_array($entry['key'], (array) old('blocked_actions', []), true))>{{ $entry['display_name'] }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <label class="inline-flex items-center gap-3 rounded-xl border px-4 py-3 text-sm" style="border-color:var(--ds-border);background:var(--ds-surface-2)">
                    <input type="checkbox" name="requires_rollback_plan" value="1" @checked(old('requires_rollback_plan')) class="rounded border-slate-300">
                    Require rollback plan for eligible actions
                </label>

                <label class="inline-flex items-center gap-3 rounded-xl border px-4 py-3 text-sm" style="border-color:var(--ds-border);background:var(--ds-surface-2)">
                    <input type="checkbox" name="enabled" value="1" @checked(old('_token') === null || old('enabled')) class="rounded border-slate-300">
                    Enabled
                </label>

                <button class="ds-btn ds-btn--primary">Save Policy</button>
            </form>
        </x-ui.card>

        <x-ui.card title="Current Policies" icon="shield-check" class="min-w-0">
            <div class="space-y-4">
                @forelse($policies as $policy)
                    <form method="POST" action="{{ route('admin.intelligence.autonomous.policies.update', $policy->id) }}" class="rounded-2xl border border-slate-200 bg-slate-50 p-4">
                        @csrf
                        @method('PATCH')
                        <div class="grid gap-4 md:grid-cols-2">
                            <div class="md:col-span-2">
                                <input name="name" value="{{ $policy->name }}" class="ds-input font-medium">
                            </div>
                            <div>
                                <label class="ds-label">Scope</label>
                                <select name="scope_type" class="ds-select">
                                    @foreach(['global', 'tenant', 'group', 'device', 'incident_type', 'finding_type'] as $scope)
                                        <option value="{{ $scope }}" @selected($policy->scope_type === $scope)>{{ \Illuminate\Support\Str::headline($scope) }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="ds-label">Scope Id</label>
                                <input name="scope_id" value="{{ $policy->scope_id }}" class="ds-input">
                            </div>
                            <div>
                                <label class="ds-label">Trigger</label>
                                <input name="trigger_type" value="{{ $policy->trigger_type }}" class="ds-input">
                                <p class="ds-help">Write any to match every trigger.</p>
                            </div>
                            <div>
                                <label class="ds-label">Mode</label>
                                <select name="autonomy_mode" class="ds-select">
                                    @foreach(['recommend_only', 'approval_required', 'auto_execute'] as $mode)
                                        <option value="{{ $mode }}" @selected($policy->autonomy_mode === $mode)>{{ \Illuminate\Support\Str::headline(str_replace('_', ' ', $mode)) }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="mt-3 grid gap-3 md:grid-cols-4">
                            <label class="block min-w-0"><span class="ds-label">Minimum Risk Score</span><input type="number" name="minimum_risk_score" value="{{ $policy->minimum_risk_score }}" class="ds-input" placeholder="Min risk"></label>
                            <label class="block min-w-0"><span class="ds-label">Minimum Confidence</span><input type="number" name="minimum_confidence" value="{{ $policy->minimum_confidence }}" class="ds-input" placeholder="Min confidence"></label>
                            <label class="block min-w-0"><span class="ds-label">Max Actions / Hour</span><input type="number" name="max_actions_per_hour" value="{{ $policy->max_actions_per_hour }}" class="ds-input" placeholder="Max / hour"></label>
                            <label class="block min-w-0"><span class="ds-label">Cooldown Minutes</span><input type="number" name="cooldown_minutes" value="{{ $policy->cooldown_minutes }}" class="ds-input" placeholder="Cooldown"></label>
                        </div>
                        @foreach($policy->allowed_actions ?? [] as $allowedAction)
                            <input type="hidden" name="allowed_actions[]" value="{{ $allowedAction }}">
                        @endforeach
                        @foreach($policy->blocked_actions ?? [] as $blockedAction)
                            <input type="hidden" name="blocked_actions[]" value="{{ $blockedAction }}">
                        @endforeach
                        <div class="mt-3 flex flex-wrap gap-2 text-xs">
                            @foreach($policy->allowed_actions ?? [] as $allowedAction)
                                <span class="ds-chip" data-tone="success"><x-icon name="circle-check" :size="14" /><span>Allowed</span>: <span>{{ \App\Support\EnumLabel::action($allowedAction) }}</span></span>
                            @endforeach
                            @foreach($policy->blocked_actions ?? [] as $blockedAction)
                                <span class="ds-chip" data-tone="danger"><x-icon name="ban" :size="14" /><span>Blocked</span>: <span>{{ \App\Support\EnumLabel::action($blockedAction) }}</span></span>
                            @endforeach
                        </div>
                        <div class="mt-4 flex flex-wrap items-center gap-4">
                            <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                                <input type="checkbox" name="requires_rollback_plan" value="1" @checked($policy->requires_rollback_plan) class="rounded border-slate-300">
                                Require rollback
                            </label>
                            <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                                <input type="checkbox" name="enabled" value="1" @checked($policy->enabled) class="rounded border-slate-300">
                                Enabled
                            </label>
                            <button class="ds-btn ds-btn--primary">Update</button>
                        </div>
                    </form>
                @empty
                    <x-ui.empty title="No autonomous response policies yet." text="Without a policy, decisions stay recommendations. Create one to set when automation may act." icon="shield-check" />
                @endforelse
            </div>
        </x-ui.card>
    </section>
</x-admin-layout>
