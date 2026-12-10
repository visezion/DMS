@php
    // Input: $device. Agent security snapshot (check-in field agent_security) and recent security events/alerts.
    $agentSecurity = is_array($device->tags['agent_security'] ?? null) ? $device->tags['agent_security'] : null;
    $securityEvents = \App\Models\DeviceSecurityEvent::query()->where('device_id', $device->id)->orderByDesc('occurred_at')->orderByDesc('id')->limit(30)->get();
    $severityClass = ['critical' => 'text-rose-700', 'warning' => 'text-amber-700', 'info' => 'text-slate-600'];
@endphp
<div class="device-detail-panel rounded-2xl bg-white border border-slate-200 p-4 win-panel" id="agent-security-panel">
    <h4 class="font-semibold mb-3 flex items-center gap-2 win-section-title">Agent security</h4>
    @if($agentSecurity)
        <dl class="grid grid-cols-2 gap-x-4 gap-y-1 text-xs mb-3">
            <dt class="text-slate-500">Keyset trust</dt>
            <dd class="font-mono {{ ($agentSecurity['trust_status'] ?? '') === 'pinned' ? '' : 'text-amber-700 font-semibold' }}">{{ $agentSecurity['trust_status'] ?? '-' }} ({{ $agentSecurity['trust_pin_source'] ?? '-' }})</dd>
            <dt class="text-slate-500">Transport</dt><dd class="font-mono">{{ $agentSecurity['transport'] ?? '-' }}</dd>
            <dt class="text-slate-500">Trusted root(s)</dt><dd class="font-mono break-all">{{ implode(', ', $agentSecurity['trust_root_kids'] ?? []) ?: '-' }}</dd>
            <dt class="text-slate-500">Device key storage</dt><dd class="font-mono">{{ $agentSecurity['device_key_storage'] ?? '-' }}</dd>
            <dt class="text-slate-500">Policy version applied</dt><dd class="font-mono">{{ $agentSecurity['policy_version'] ?? '-' }}</dd>
            <dt class="text-slate-500">run_command enabled</dt><dd class="font-mono">{{ !empty($agentSecurity['run_command_enabled']) ? 'yes' : 'no' }}</dd>
            <dt class="text-slate-500">Reported</dt><dd class="font-mono">{{ $agentSecurity['reported_at'] ?? '-' }}</dd>
        </dl>
        @if($trustHint = \App\Support\Admin\AgentTrustHint::forTrustStatus($agentSecurity['trust_status'] ?? null))
            <div class="mb-3 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900" role="alert" data-trust-hint>
                <p>{{ $trustHint }}</p>
                @if(auth()->user()?->hasPermission('platform.admin'))
                    <p class="mt-1"><a class="underline" href="{{ route('admin.settings.certificates.index') }}#trust-root">Check the trust root of this server</a></p>
                @endif
            </div>
        @endif
    @else
        <p class="text-sm text-slate-500 mb-3">This agent has not reported its security status (older agent build).</p>
    @endif
    <div class="space-y-1 max-h-72 overflow-auto">
        @forelse($securityEvents as $event)
            <div class="rounded-lg border border-slate-200 p-2 text-xs">
                <span class="font-semibold {{ $severityClass[$event->severity] ?? '' }}">{{ $event->severity }}</span>
                <span class="font-mono">{{ $event->kind }}</span>
                <span class="text-slate-500">{{ $event->occurred_at }} ({{ $event->source }})</span>
                @if($event->detail)<p class="text-slate-600 break-words">{{ $event->detail }}</p>@endif
            </div>
        @empty
            <p class="device-detail-empty text-sm text-slate-500">No security events.</p>
        @endforelse
    </div>
</div>
@include('admin.partials.agent-policy-panel', ['scopeType' => 'device', 'scopeId' => $device->id, 'scopeLabel' => $device->hostname])
