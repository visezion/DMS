@php
    // Inputs: $scopeType ('group'|'device'), $scopeId, $scopeLabel. Minimal form for the signed set_agent_policy job.
    $policyService = app(\App\Services\AgentPolicy\AgentPolicyService::class);
    $activePolicy = $policyService->activeFor($scopeType, $scopeId);
    $pendingPolicies = \App\Models\AgentPolicy::query()->where('scope_type', $scopeType)->where('scope_id', $scopeId)->where('status', 'pending')->latest()->get();
    $current = $activePolicy?->settings ?? [];
    $rootReady = app(\App\Services\Trust\TrustRootService::class)->isInitialised();
    $viewer = auth()->user();
    $canWrite = $viewer && $viewer->hasPermission('jobs.write');
    $canApprove = $viewer && $viewer->hasPermission('remediation.approve');
@endphp
<section class="rounded-2xl bg-white border border-slate-200 p-4 mb-4" id="agent-policy-panel">
    <h4 class="font-semibold mb-1">Agent policy (<span>{{ $scopeType }}</span>: <span translate="no">{{ $scopeLabel }}</span>)</h4>
    <p class="text-xs text-slate-500 mb-3">
        Sent to agents as a signed <code>set_agent_policy</code> job. Agents start with <code>run_command</code> off and only download from this server;
        nothing here is active on a device until the job has been delivered and applied (see the job list). Package signatures
        @if($rootReady) are made with the trust root. @else <strong>cannot be required yet: no trust root (php artisan dms:trust-root init).</strong> @endif
    </p>

    @if($errors->has('agent_policy'))
        <p class="text-sm text-rose-700 mb-2">{{ $errors->first('agent_policy') }}</p>
    @endif

    @foreach($pendingPolicies as $pending)
        <div class="rounded-xl border border-amber-300 bg-amber-50 p-3 mb-3 text-xs">
            <p class="font-semibold">Waiting for confirmation (enables run_command{{ !empty($pending->settings['run_command_allowlist_sha256']) ? ' with '.count($pending->settings['run_command_allowlist_sha256']).' allowlisted hash(es)' : ' without an allowlist' }}). Requested {{ $pending->created_at }}.</p>
            @if($canApprove)
                <form method="POST" action="{{ route('admin.agent-policies.approve', $pending->id) }}" class="mt-2 flex flex-wrap items-end gap-2">@csrf
                    <x-ui.confirm-password />
                    <button class="rounded-lg bg-emerald-600 text-white px-3 py-1">Confirm and send</button>
                </form>
                <form method="POST" action="{{ route('admin.agent-policies.reject', $pending->id) }}" class="inline">@csrf<button class="mt-2 rounded-lg border border-slate-300 px-3 py-1">Reject</button></form>
            @endif
        </div>
    @endforeach

    @if($activePolicy)
        <p class="text-xs text-slate-600 mb-2">
            Active definition since {{ $activePolicy->decided_at }}; last sent {{ $activePolicy->published_at ?? 'never' }} (revision {{ $activePolicy->last_revision ?? '-' }}).
            @if($canWrite)
                <form method="POST" action="{{ route('admin.agent-policies.publish', $activePolicy->id) }}" class="inline">@csrf<button class="underline">Send again to {{ $scopeType === 'group' ? 'all members' : 'this device' }}</button></form>
            @endif
        </p>
    @else
        <p class="text-xs text-slate-600 mb-2">No definition for this {{ $scopeType }}: agents keep their own closed default (or the policy of their group).</p>
    @endif

    @if($canWrite)
        <form method="POST" action="{{ route('admin.agent-policies.store') }}" class="grid gap-3 md:grid-cols-2 text-sm">
            @csrf
            <input type="hidden" name="scope_type" value="{{ $scopeType }}">
            <input type="hidden" name="scope_id" value="{{ $scopeId }}">
            <label class="flex items-center gap-2"><input type="checkbox" name="run_command_enabled" value="1" @checked(old('run_command_enabled', $current['run_command_enabled'] ?? false))> Allow <code>run_command</code> (confirm with your password below)</label>
            <label class="flex items-center gap-2"><input type="checkbox" name="require_package_signature" value="1" @checked(old('require_package_signature', $current['require_package_signature'] ?? false)) @disabled(! $rootReady)> Require package signatures</label>
            <label class="block md:col-span-2">run_command allowlist (SHA-256 of the script, one per line; empty = any script)
                <textarea name="run_command_allowlist_sha256" rows="3" class="w-full rounded-lg border border-slate-300 p-2 font-mono text-xs">{{ old('run_command_allowlist_sha256', implode("\n", $current['run_command_allowlist_sha256'] ?? [])) }}</textarea>
            </label>
            <label class="block md:col-span-2">Extra download origins (https://host[:port], one per line)
                <textarea name="download_origins" rows="2" class="w-full rounded-lg border border-slate-300 p-2 font-mono text-xs">{{ old('download_origins', implode("\n", $current['download_origins'] ?? [])) }}</textarea>
            </label>
            <label class="block">Full inventory every (minutes, 15-1440)
                <input type="number" name="inventory_full_interval_minutes" min="15" max="1440" value="{{ old('inventory_full_interval_minutes', $current['inventory_full_interval_minutes'] ?? '') }}" class="w-full rounded-lg border border-slate-300 p-2">
            </label>
            <label class="block">Inventory compare every (seconds, 60-3600)
                <input type="number" name="inventory_collect_interval_seconds" min="60" max="3600" value="{{ old('inventory_collect_interval_seconds', $current['inventory_collect_interval_seconds'] ?? '') }}" class="w-full rounded-lg border border-slate-300 p-2">
            </label>
            <label class="block md:col-span-2">Confirm with your password (needed only when this enables or widens <code>run_command</code>)
                <input type="password" name="confirm_password" autocomplete="current-password" class="w-full rounded-lg border border-slate-300 p-2">
                @error('confirm_password')<span class="block text-xs text-rose-700">{{ $message }}</span>@enderror
            </label>
            <div class="md:col-span-2"><button class="rounded-lg bg-slate-900 text-white px-4 py-2">Save and send policy</button></div>
        </form>
    @endif
</section>
